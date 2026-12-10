<?php
/**
 * Schema + CRUD for `{$wpdb->prefix}njilga_dues_invoices` (spec §5.1) —
 * one row per INVOICE per dues year. In the default firm billing mode
 * that is one row per firm; the individual / split-assessment modes
 * (spec §3.4) produce several rows per firm, told apart by
 * `invoice_kind` + `bill_to_contact_id`.
 *
 * The row's `roster_snapshot` (see MyNJILGA_Dues_Snapshot for the shape)
 * is the frozen roster/price list every later step reads — the Stripe
 * invoice, the payment hook, the downgrade sweep, the Company Note — so the
 * roster billed and the roster credited on payment are always the same
 * fixed list.
 *
 * Statuses:
 *   draft → approved → created → sent → paid
 *                                  ↘ processing (ACH in flight — Stripe webhook only)
 *                                  ↘ downgraded (sweep, never paid)
 *                                  ↘ voided / uncollectible (Stripe webhook only)
 *   excluded  (no Owner / no members / nothing to bill — never invoiced)
 *
 * Schema history:
 *   1.0.0  firm-level rows, UNIQUE (company, year)
 *   1.1.0  + bill_to_contact_id, billing_mode, invoice_kind, last_error,
 *            queued_at; UNIQUE (company, year, invoice_kind, bill_to)
 *   1.2.0  Stripe migration: the three pre-Stripe id columns dropped in
 *            favour of gateway_customer_id/gateway_invoice_id/
 *            gateway_invoice_number (VARCHAR — Stripe ids are strings,
 *            never numeric); + gateway,
 *            livemode, hosted_invoice_url, invoice_pdf_url,
 *            amount_paid_cents, amount_due_cents, amount_refunded_cents,
 *            paid_off_stripe_cents, primary_method, due_date,
 *            finalized_at, processing_at, voided_at, last_synced_at,
 *            stripe_status; UNIQUE (company, year, invoice_kind, bill_to,
 *            livemode) — a test-mode and a live-mode row for the same
 *            firm/year must not collide.
 *   1.3.0  + receipt_sent_at — when the payment receipt was last emailed
 *            to the bill-to contact (MyNJILGA_Payment_Receipt).
 */
class MyNJILGA_Dues_Invoice_Table {

    const OPTION_DB_VERSION = 'njilga_dues_db_version';
    const DB_VERSION        = '1.3.0';

    const STATUS_DRAFT         = 'draft';
    const STATUS_APPROVED      = 'approved';
    const STATUS_CREATED       = 'created';
    const STATUS_SENT          = 'sent';
    // ACH-in-flight (spec: Stripe migration phase 3) — set only by the
    // payment_intent.processing webhook event; never settles membership.
    const STATUS_PROCESSING    = 'processing';
    const STATUS_PAID          = 'paid';
    const STATUS_DOWNGRADED    = 'downgraded';
    // Terminal, Stripe-driven outcomes (spec: Stripe migration phase 3) —
    // set only by the invoice.voided / invoice.marked_uncollectible
    // webhook events.
    const STATUS_VOIDED        = 'voided';
    const STATUS_UNCOLLECTIBLE = 'uncollectible';
    const STATUS_EXCLUDED      = 'excluded';

    const ALL_STATUSES = [
        self::STATUS_EXCLUDED,
        self::STATUS_DRAFT,
        self::STATUS_APPROVED,
        self::STATUS_CREATED,
        self::STATUS_SENT,
        self::STATUS_PROCESSING,
        self::STATUS_PAID,
        self::STATUS_DOWNGRADED,
        self::STATUS_VOIDED,
        self::STATUS_UNCOLLECTIBLE,
    ];

    public static function table_name(): string {
        global $wpdb;
        return $wpdb->prefix . 'njilga_dues_invoices';
    }

    /**
     * Creates/upgrades the table if the stored schema version is behind.
     * Called on `admin_init` (already-active sites picking this up via an
     * auto-update never fire the activation hook) and on activation.
     */
    public static function maybe_upgrade(): void {
        $current = (string) get_option( self::OPTION_DB_VERSION, '' );
        if ( $current === self::DB_VERSION ) {
            return;
        }
        self::create_or_upgrade_table( $current );
        update_option( self::OPTION_DB_VERSION, self::DB_VERSION );
    }

    private static function create_or_upgrade_table( string $fromVersion ): void {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';

        $table           = self::table_name();
        $charset_collate = $wpdb->get_charset_collate();

        // dbDelta adds columns and indexes but never drops an index, so the
        // 1.0.0 UNIQUE (company, year) — which would block the multi-row
        // billing modes — has to go explicitly before the new key lands.
        if ( $fromVersion !== '' && version_compare( $fromVersion, '1.1.0', '<' ) ) {
            $hasOld = $wpdb->get_var( $wpdb->prepare(
                "SELECT COUNT(1) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s",
                $table,
                'firm_year'
            ) );
            if ( (int) $hasOld > 0 ) {
                $wpdb->query( "ALTER TABLE $table DROP INDEX firm_year" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            }
        }

        // 1.2.0 (Stripe migration): same reasoning, twice over — the old
        // 4-column UNIQUE would collide a test-mode and a live-mode row for
        // the same firm/year, and the old order_id KEY names a column
        // dropped below. dbDelta only ever ADDS a missing index; a
        // same-named index that already exists (even with different
        // columns) is left alone, so both have to be dropped explicitly
        // before dbDelta can lay the new ones down under those names.
        // Column renames (dbDelta cannot rename or retype a column) are
        // guarded the same way, on the OLD column name's presence, so a
        // second run of this block is a safe no-op.
        if ( $fromVersion !== '' && version_compare( $fromVersion, '1.2.0', '<' ) ) {
            foreach ( [ 'firm_year_kind_billto', 'order_id' ] as $oldIndex ) {
                $hasOldIndex = $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(1) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = %s AND index_name = %s",
                    $table,
                    $oldIndex
                ) );
                if ( (int) $hasOldIndex > 0 ) {
                    $wpdb->query( "ALTER TABLE $table DROP INDEX $oldIndex" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                }
            }

            // The three pre-Stripe id columns are dropped outright rather
            // than renamed: nothing carries over from before the Stripe
            // migration, and dbDelta lays down the new gateway_* columns
            // below. Guarded on the old column's presence so a second run
            // is a no-op (dbDelta itself never drops a column).
            foreach ( [ 'fluentcart_customer_id', 'fluentcart_order_id', 'fluentcart_order_uuid' ] as $oldColumn ) {
                $hasOldColumn = $wpdb->get_var( $wpdb->prepare(
                    "SELECT COUNT(1) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = %s AND column_name = %s",
                    $table,
                    $oldColumn
                ) );
                if ( (int) $hasOldColumn > 0 ) {
                    $wpdb->query( "ALTER TABLE $table DROP COLUMN $oldColumn" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                }
            }
        }

        $sql = "CREATE TABLE $table (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            dues_year SMALLINT UNSIGNED NOT NULL,
            fluentcrm_company_id BIGINT UNSIGNED NOT NULL,
            fluentcrm_owner_contact_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            bill_to_contact_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            billing_mode VARCHAR(20) NOT NULL DEFAULT 'firm',
            invoice_kind VARCHAR(20) NOT NULL DEFAULT 'combined',
            gateway VARCHAR(20) NOT NULL DEFAULT 'stripe',
            livemode TINYINT(1) NOT NULL DEFAULT 1,
            gateway_customer_id VARCHAR(64) NULL,
            gateway_invoice_id VARCHAR(64) NULL,
            gateway_invoice_number VARCHAR(64) NULL,
            hosted_invoice_url VARCHAR(512) NULL,
            invoice_pdf_url VARCHAR(512) NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'draft',
            total_amount_cents INT UNSIGNED NOT NULL DEFAULT 0,
            amount_paid_cents INT UNSIGNED NOT NULL DEFAULT 0,
            amount_due_cents INT UNSIGNED NOT NULL DEFAULT 0,
            amount_refunded_cents INT UNSIGNED NOT NULL DEFAULT 0,
            paid_off_stripe_cents INT UNSIGNED NOT NULL DEFAULT 0,
            primary_method VARCHAR(24) NULL,
            stripe_status VARCHAR(24) NULL,
            roster_snapshot LONGTEXT NOT NULL,
            last_error TEXT NULL,
            created_at DATETIME NOT NULL,
            approved_at DATETIME NULL,
            queued_at DATETIME NULL,
            sent_at DATETIME NULL,
            due_date DATE NULL,
            finalized_at DATETIME NULL,
            processing_at DATETIME NULL,
            paid_at DATETIME NULL,
            downgraded_at DATETIME NULL,
            voided_at DATETIME NULL,
            last_synced_at DATETIME NULL,
            receipt_sent_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY firm_year_kind_billto (fluentcrm_company_id, dues_year, invoice_kind, bill_to_contact_id, livemode),
            KEY gateway_invoice (gateway_invoice_id),
            KEY year_status (dues_year, status),
            KEY year_mode_status (dues_year, livemode, status)
        ) $charset_collate;";

        dbDelta( $sql );

        // 1.0.0 rows: the firm invoice was billed to the Owner.
        if ( $fromVersion !== '' && version_compare( $fromVersion, '1.1.0', '<' ) ) {
            $wpdb->query( "UPDATE $table SET bill_to_contact_id = fluentcrm_owner_contact_id WHERE bill_to_contact_id = 0" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }

        // 1.2.0 backfill: every pre-migration row predates the test/live
        // split, so pin them to live explicitly rather than relying only
        // on the column default. `gateway` keeps its 'stripe' default —
        // Stripe is the only gateway this plugin has ever shipped against.
        if ( $fromVersion !== '' && version_compare( $fromVersion, '1.2.0', '<' ) ) {
            $wpdb->query( "UPDATE $table SET livemode = 1" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
    }

    // -------------------------------------------------------------------------
    // Reads
    // -------------------------------------------------------------------------

    public static function get( int $id ) {
        global $wpdb;
        $table = self::table_name();
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE id = %d", $id ) ); // phpcs:ignore
    }

    public static function get_by_order_id( string $invoiceId ) {
        global $wpdb;
        $table = self::table_name();
        return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $table WHERE gateway_invoice_id = %s", $invoiceId ) ); // phpcs:ignore
    }

    /**
     * @return object|null
     */
    public static function find_row( int $companyId, int $duesYear, string $invoiceKind, int $billToContactId, bool $livemode ) {
        global $wpdb;
        $table = self::table_name();
        return $wpdb->get_row( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE fluentcrm_company_id = %d AND dues_year = %d AND invoice_kind = %s AND bill_to_contact_id = %d AND livemode = %d",
            $companyId,
            $duesYear,
            $invoiceKind,
            $billToContactId,
            $livemode ? 1 : 0
        ) );
    }

    /**
     * $livemode null = every row for the year regardless of mode (only
     * ever correct for a caller that post-filters itself, e.g. the
     * reconciler and the Payments ledger, which already scope explicitly
     * per row) — every OTHER caller must pass the active mode so a
     * test-mode row can never leak into a live-mode read, or vice versa.
     *
     * @param array<int,string> $statuses Optional status filter (empty = all).
     * @return array<int,object>
     */
    public static function get_by_year( int $duesYear, array $statuses = [], ?bool $livemode = null ): array {
        global $wpdb;
        $table = self::table_name();

        $where  = [ 'dues_year = %d' ];
        $params = [ $duesYear ];
        if ( ! empty( $statuses ) ) {
            $where[]  = 'status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')';
            $params   = array_merge( $params, $statuses );
        }
        if ( $livemode !== null ) {
            $where[]  = 'livemode = %d';
            $params[] = $livemode ? 1 : 0;
        }

        $query = "SELECT * FROM $table WHERE " . implode( ' AND ', $where ) . ' ORDER BY id ASC';
        return (array) $wpdb->get_results( $wpdb->prepare( $query, $params ) ); // phpcs:ignore
    }

    /**
     * Every invoice row, any year, for the given companies — newest year
     * first. Backs the member-facing firm status page.
     *
     * $livemode is REQUIRED, and not defaulted, for the same reason
     * find_row() requires it: this is the one read that faces MEMBERS
     * rather than staff, so a forgotten mode filter would show a firm its
     * test-mode invoice — complete with a test-mode "Pay this invoice"
     * link that can never actually collect money. The UNIQUE key
     * deliberately permits a test row and a live row for the same
     * firm/year, so both really can be sitting there at once.
     *
     * @param array<int,int> $companyIds
     * @return array<int,object>
     */
    public static function get_for_companies( array $companyIds, bool $livemode ): array {
        global $wpdb;
        $companyIds = array_values( array_filter( array_map( 'intval', $companyIds ) ) );
        if ( empty( $companyIds ) ) {
            return [];
        }
        $table        = self::table_name();
        $placeholders = implode( ',', array_fill( 0, count( $companyIds ), '%d' ) );
        $args         = $companyIds;
        $args[]       = $livemode ? 1 : 0;
        return (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE fluentcrm_company_id IN ($placeholders) AND livemode = %d ORDER BY dues_year DESC, id ASC",
            $args
        ) );
    }

    /**
     * Rows still owed for the year that would settle MEMBERSHIP if paid —
     * anything not yet paid / downgraded / excluded, excluding
     * assessment-only invoices (an unpaid dinner assessment doesn't lapse
     * a membership). Used by the downgrade sweep.
     *
     * Online-join rows (kind 'join') are excluded outright, whatever their
     * status: the payment was confirmed before the row was written.
     *
     * Also excludes STATUS_VOIDED and STATUS_UNCOLLECTIBLE (staff already
     * closed these out — sweeping them again is meaningless) and
     * STATUS_PROCESSING (an ACH payment in flight is not an unpaid firm;
     * it settles, or doesn't, on the eventual invoice.paid/payment_failed
     * outcome, never by lapsing mid-clearing).
     *
     * $livemode is required, not optional — this sweep tags real FluentCRM
     * contacts and can remove real WordPress roles; it must never act on a
     * stale row from the other Stripe mode.
     *
     * @return array<int,object>
     */
    public static function get_unpaid_for_sweep( int $duesYear, bool $livemode ): array {
        global $wpdb;
        $table = self::table_name();
        return (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE dues_year = %d AND livemode = %d AND status NOT IN (%s, %s, %s, %s, %s, %s) AND invoice_kind NOT IN (%s, %s) ORDER BY id ASC",
            $duesYear,
            $livemode ? 1 : 0,
            self::STATUS_PAID,
            self::STATUS_DOWNGRADED,
            self::STATUS_EXCLUDED,
            self::STATUS_VOIDED,
            self::STATUS_UNCOLLECTIBLE,
            self::STATUS_PROCESSING,
            MyNJILGA_Dues_Snapshot::KIND_ASSESSMENT,
            // An online join's row is backed by money Stripe already
            // confirmed before the row existed — never "unpaid".
            MyNJILGA_Dues_Snapshot::KIND_JOIN
        ) );
    }

    /**
     * Open, dues-settling invoices for the year whose frozen roster names
     * this contact — so an online join never charges someone their firm's
     * invoice already covers. "Open" includes draft and approved rows, not
     * only created/sent/clearing ones: Create Invoice bills the snapshot
     * exactly as it was frozen, without re-pricing, so a person on a draft
     * is as good as billed.
     *
     * @return array<int,object>
     */
    public static function open_rows_listing_contact( int $contactId, int $duesYear, bool $livemode ): array {
        return self::rows_listing_member( $contactId, $duesYear, $livemode, [
            self::STATUS_DRAFT,
            self::STATUS_APPROVED,
            self::STATUS_CREATED,
            self::STATUS_SENT,
            self::STATUS_PROCESSING,
        ] );
    }

    /**
     * Dues-settling rows for the year and mode, in any of $statuses, whose
     * frozen roster lists this contact as a MEMBER — the people paying the
     * invoice covers. Assessment-only rows never count (they settle no
     * dues); online-join rows only with $withJoins.
     *
     * Every snapshot also names its Owner and bill-to as
     * {"contact_id":N,...}, and a firm's Owner needn't be on its roster —
     * matching those would tell an Owner who isn't a member that the
     * firm's invoice covers them. So the LIKE only narrows what is
     * fetched, and each row is decoded and its members[] checked.
     *
     * @param array<int,string> $statuses
     * @return array<int,object>
     */
    public static function rows_listing_member( int $contactId, int $duesYear, bool $livemode, array $statuses, bool $withJoins = false ): array {
        global $wpdb;
        $statuses = array_values( array_filter( array_map( 'strval', $statuses ) ) );
        if ( $contactId <= 0 || ! $statuses ) {
            return [];
        }
        $table = self::table_name();
        $kinds = $withJoins
            ? [ MyNJILGA_Dues_Snapshot::KIND_ASSESSMENT ]
            : [ MyNJILGA_Dues_Snapshot::KIND_ASSESSMENT, MyNJILGA_Dues_Snapshot::KIND_JOIN ];
        // roster_snapshot is wp_json_encode() output: an integer id is
        // written bare and followed by a comma, so this can't match 1234
        // when looking for 123.
        $like  = '%' . $wpdb->esc_like( '"contact_id":' . $contactId . ',' ) . '%';
        $query = "SELECT * FROM $table WHERE dues_year = %d AND livemode = %d"
            . ' AND status IN (' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ')'
            . ' AND invoice_kind NOT IN (' . implode( ', ', array_fill( 0, count( $kinds ), '%s' ) ) . ')'
            . ' AND roster_snapshot LIKE %s ORDER BY id ASC';
        $rows  = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            $query,
            array_merge( [ $duesYear, $livemode ? 1 : 0 ], $statuses, $kinds, [ $like ] )
        ) );
        return array_values( array_filter( $rows, static function ( $row ) use ( $contactId ) {
            return self::listed_member( $row, $contactId ) !== null;
        } ) );
    }

    /**
     * Every invoice row — any year, kind or status — whose frozen roster
     * lists this contact as a MEMBER, newest year first. Backs the
     * member-facing My Membership view, which needs a person's whole fee
     * history even where it isn't filed under a firm they belong to now
     * (an online join before they were linked to a firm, a former firm).
     *
     * Same narrowing as rows_listing_member(): the LIKE only limits what
     * is fetched, and each row is decoded and its members[] checked, so an
     * Owner or bill-to who isn't on the roster never matches. $livemode is
     * required for the reason get_for_companies() gives — this read faces
     * members, and must never show them a test-mode invoice.
     *
     * @return array<int,object>
     */
    public static function rows_listing_contact( int $contactId, bool $livemode ): array {
        global $wpdb;
        if ( $contactId <= 0 ) {
            return [];
        }
        $table = self::table_name();
        $like  = '%' . $wpdb->esc_like( '"contact_id":' . $contactId . ',' ) . '%';
        $rows  = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE livemode = %d AND roster_snapshot LIKE %s ORDER BY dues_year DESC, id ASC",
            $livemode ? 1 : 0,
            $like
        ) );
        return array_values( array_filter( $rows, static function ( $row ) use ( $contactId ) {
            return self::listed_member( $row, $contactId ) !== null;
        } ) );
    }

    /**
     * Every row, any year, kind or status, that NAMES this contact — as a
     * member of the frozen roster, as the person it is billed to, or as
     * the firm's Owner — newest year first. Backs the Dues History tab on
     * a FluentCRM contact, which (unlike the member-facing My Membership
     * view) also wants the firm invoices the contact pays or owns without
     * being a member of.
     *
     * The LIKE only narrows what is fetched (it matches a member entry,
     * and the owner/bill-to objects, which also carry "contact_id"); the
     * billing columns catch the rest. $livemode is required, as for every
     * other read here.
     *
     * @return array<int,object>
     */
    public static function rows_involving_contact( int $contactId, bool $livemode ): array {
        global $wpdb;
        if ( $contactId <= 0 ) {
            return [];
        }
        $table = self::table_name();
        $like  = '%' . $wpdb->esc_like( '"contact_id":' . $contactId . ',' ) . '%';
        $rows  = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE livemode = %d AND ( bill_to_contact_id = %d OR fluentcrm_owner_contact_id = %d OR roster_snapshot LIKE %s ) ORDER BY dues_year DESC, id ASC",
            $livemode ? 1 : 0,
            $contactId,
            $contactId,
            $like
        ) );
        // A LIKE hit can be a person who merely shares an id prefix inside
        // some other field; keep only rows that really name the contact.
        return array_values( array_filter( $rows, static function ( $row ) use ( $contactId ) {
            return (int) $row->bill_to_contact_id === $contactId
                || (int) $row->fluentcrm_owner_contact_id === $contactId
                || self::listed_member( $row, $contactId ) !== null;
        } ) );
    }

    /**
     * Invoices a firm could pay right now: issued (created or sent), with
     * a hosted payment page, in the given mode. Backs the public Firm
     * Renewal Lookup. ACH-in-flight rows are returned too (the caller
     * tells the visitor a payment is already on its way, rather than
     * offering a second one); drafts, approved rows, paid, voided and
     * downgraded rows never are.
     *
     * @return array<int,object>
     */
    public static function get_open_issued( bool $livemode ): array {
        global $wpdb;
        $table = self::table_name();
        return (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE livemode = %d AND status IN (%s, %s, %s) AND fluentcrm_company_id > 0 ORDER BY dues_year ASC, id ASC",
            $livemode ? 1 : 0,
            self::STATUS_CREATED,
            self::STATUS_SENT,
            self::STATUS_PROCESSING
        ) );
    }

    /**
     * This contact's entry in a row's frozen members[] — null when the
     * snapshot doesn't list them as a member (being its Owner or bill-to
     * doesn't count). Pure — tested directly.
     *
     * @param object|string $rowOrJson
     * @return array<string,mixed>|null
     */
    public static function listed_member( $rowOrJson, int $contactId ): ?array {
        if ( $contactId <= 0 ) {
            return null;
        }
        foreach ( MyNJILGA_Dues_Snapshot::members( $rowOrJson ) as $m ) {
            if ( is_array( $m ) && (int) ( $m['contact_id'] ?? 0 ) === $contactId ) {
                return $m;
            }
        }
        return null;
    }

    /**
     * Everyone whose dues for the year are already paid through an online
     * join in this Stripe mode — contact id => the join row's id. Read
     * straight off the paid kind 'join' rows' frozen rosters, the same
     * rows MyNJILGA_Dues_Preview prices as "paid via online join".
     *
     * @return array<int,int>
     */
    public static function join_paid_contacts( int $duesYear, bool $livemode ): array {
        global $wpdb;
        $table = self::table_name();
        $rows  = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE dues_year = %d AND livemode = %d AND status = %s AND invoice_kind = %s ORDER BY id ASC",
            $duesYear,
            $livemode ? 1 : 0,
            self::STATUS_PAID,
            MyNJILGA_Dues_Snapshot::KIND_JOIN
        ) );
        $out = [];
        foreach ( $rows as $row ) {
            foreach ( MyNJILGA_Dues_Snapshot::members( $row ) as $m ) {
                $cid = (int) ( $m['contact_id'] ?? 0 );
                if ( $cid > 0 && ! isset( $out[ $cid ] ) ) {
                    $out[ $cid ] = (int) $row->id;
                }
            }
        }
        return $out;
    }

    /**
     * Several rows by id in one query — id => row. Unknown ids are simply
     * absent from the result.
     *
     * @param array<int,int> $ids
     * @return array<int,object>
     */
    public static function get_many( array $ids ): array {
        global $wpdb;
        $ids = array_values( array_unique( array_filter( array_map( 'intval', $ids ), static function ( $id ) { return $id > 0; } ) ) );
        if ( empty( $ids ) ) {
            return [];
        }
        $table        = self::table_name();
        $placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
        $out          = [];
        foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $table WHERE id IN ($placeholders)", $ids ) ) as $row ) { // phpcs:ignore
            $out[ (int) $row->id ] = $row;
        }
        return $out;
    }

    /**
     * @return array<string,int> status => count (only statuses present).
     */
    public static function counts_by_status( int $duesYear, ?bool $livemode = null ): array {
        global $wpdb;
        $table  = self::table_name();
        $where  = [ 'dues_year = %d' ];
        $params = [ $duesYear ];
        if ( $livemode !== null ) {
            $where[]  = 'livemode = %d';
            $params[] = $livemode ? 1 : 0;
        }
        $rows = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            'SELECT status, COUNT(*) AS c FROM ' . $table . ' WHERE ' . implode( ' AND ', $where ) . ' GROUP BY status',
            $params
        ) );

        $counts = [];
        foreach ( $rows as $row ) {
            $counts[ $row->status ] = (int) $row->c;
        }
        return $counts;
    }

    /**
     * Batch totals for the year, in cents, by status.
     *
     * @return array<string,int> status => sum(total_amount_cents)
     */
    public static function totals_by_status( int $duesYear, ?bool $livemode = null ): array {
        global $wpdb;
        $table  = self::table_name();
        $where  = [ 'dues_year = %d' ];
        $params = [ $duesYear ];
        if ( $livemode !== null ) {
            $where[]  = 'livemode = %d';
            $params[] = $livemode ? 1 : 0;
        }
        $rows = (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            'SELECT status, SUM(total_amount_cents) AS t FROM ' . $table . ' WHERE ' . implode( ' AND ', $where ) . ' GROUP BY status',
            $params
        ) );
        $totals = [];
        foreach ( $rows as $row ) {
            $totals[ $row->status ] = (int) $row->t;
        }
        return $totals;
    }

    /**
     * Every row, across every dues year, in the given mode, carrying a
     * last_error and not excluded — the Setup page's Stripe reconciliation
     * "Needs attention" panel. Not scoped to one
     * dues year: a payment-event or reconciler flag belongs on that list
     * regardless of which year or stage the row is in.
     *
     * @return array<int,object>
     */
    public static function get_flagged( bool $livemode ): array {
        global $wpdb;
        $table = self::table_name();
        return (array) $wpdb->get_results( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE livemode = %d AND status <> %s AND last_error IS NOT NULL AND last_error <> '' ORDER BY dues_year DESC, id ASC",
            $livemode ? 1 : 0,
            self::STATUS_EXCLUDED
        ) );
    }

    /**
     * @return array<int,int> Distinct dues years present, newest first.
     */
    public static function years(): array {
        global $wpdb;
        $table = self::table_name();
        return array_map( 'intval', (array) $wpdb->get_col( "SELECT DISTINCT dues_year FROM $table ORDER BY dues_year DESC" ) ); // phpcs:ignore
    }

    /**
     * Distinct dues years, newest first, that have at least one row in the
     * given statuses and mode — e.g. "which years still have anything
     * non-terminal in Stripe's active mode". Used by the reconciler's
     * daily sweep (MyNJILGA_Stripe_Reconciler::run_daily()) to know which
     * years are even worth checking, without re-fetching every paid/
     * terminal row every day.
     *
     * @param array<int,string> $statuses
     * @return array<int,int>
     */
    public static function years_with_status( array $statuses, bool $livemode ): array {
        global $wpdb;
        if ( empty( $statuses ) ) {
            return [];
        }
        $table        = self::table_name();
        $placeholders = implode( ',', array_fill( 0, count( $statuses ), '%s' ) );
        $query        = "SELECT DISTINCT dues_year FROM $table WHERE livemode = %d AND status IN ($placeholders) ORDER BY dues_year DESC";
        return array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( // phpcs:ignore
            $query,
            array_merge( [ $livemode ? 1 : 0 ], $statuses )
        ) ) );
    }

    // -------------------------------------------------------------------------
    // Writes
    // -------------------------------------------------------------------------

    /**
     * Insert a fresh draft/excluded row, or — if one exists for the same
     * (company, year, kind, bill-to, livemode) and is STILL draft/excluded
     * — refresh it with the newly computed snapshot. Rows past draft are
     * left untouched: re-running "Generate Preview" can never clobber a
     * roster that's already been approved or billed.
     *
     * $data['livemode'] fixes which Stripe mode this row belongs to for
     * its whole lifetime, from the moment the draft is generated — a
     * preview run in Test mode and one in Live mode for the same firm/year
     * are two distinct rows (the UNIQUE KEY includes livemode precisely so
     * they don't collide); find_row() below only ever looks up a row in
     * the SAME mode, so switching modes and re-running Generate Preview
     * inserts a fresh row rather than reusing the other mode's.
     *
     * @param array{dues_year:int,fluentcrm_company_id:int,fluentcrm_owner_contact_id:int,bill_to_contact_id:int,billing_mode:string,invoice_kind:string,status:string,total_amount_cents:int,roster_snapshot:string,livemode:bool} $data
     * @return int|null The row id, or null if an existing non-draft row blocked the refresh.
     */
    public static function upsert_draft( array $data ): ?int {
        global $wpdb;
        $table    = self::table_name();
        $livemode = (bool) ( $data['livemode'] ?? true );
        $existing = self::find_row(
            (int) $data['fluentcrm_company_id'],
            (int) $data['dues_year'],
            (string) $data['invoice_kind'],
            (int) $data['bill_to_contact_id'],
            $livemode
        );

        if ( $existing ) {
            if ( ! in_array( $existing->status, [ self::STATUS_DRAFT, self::STATUS_EXCLUDED ], true ) ) {
                return null;
            }
            $wpdb->update(
                $table,
                [
                    'fluentcrm_owner_contact_id' => (int) $data['fluentcrm_owner_contact_id'],
                    'billing_mode'               => (string) $data['billing_mode'],
                    'status'                     => (string) $data['status'],
                    'total_amount_cents'         => (int) $data['total_amount_cents'],
                    'roster_snapshot'            => (string) $data['roster_snapshot'],
                    'last_error'                 => null,
                ],
                [ 'id' => $existing->id ],
                [ '%d', '%s', '%s', '%d', '%s', '%s' ],
                [ '%d' ]
            );
            return (int) $existing->id;
        }

        $wpdb->insert(
            $table,
            [
                'dues_year'                  => (int) $data['dues_year'],
                'fluentcrm_company_id'       => (int) $data['fluentcrm_company_id'],
                'fluentcrm_owner_contact_id' => (int) $data['fluentcrm_owner_contact_id'],
                'bill_to_contact_id'         => (int) $data['bill_to_contact_id'],
                'billing_mode'               => (string) $data['billing_mode'],
                'invoice_kind'               => (string) $data['invoice_kind'],
                'status'                     => (string) $data['status'],
                'total_amount_cents'         => (int) $data['total_amount_cents'],
                'roster_snapshot'            => (string) $data['roster_snapshot'],
                'livemode'                   => $livemode ? 1 : 0,
                'created_at'                 => current_time( 'mysql' ),
            ],
            [ '%d', '%d', '%d', '%d', '%s', '%s', '%s', '%d', '%s', '%d', '%s' ]
        );
        return (int) $wpdb->insert_id;
    }

    /**
     * After a preview run, drop draft/excluded rows for (company, year)
     * that the run did NOT produce — e.g. the firm's billing mode changed
     * from individual back to firm, so last time's per-member drafts are
     * now stale. Never touches approved-or-later rows.
     *
     * @param array<int,int> $keepIds
     * @return int Rows deleted.
     */
    public static function delete_stale_drafts( int $companyId, int $duesYear, array $keepIds, bool $livemode ): int {
        global $wpdb;
        $table   = self::table_name();
        $keepIds = array_values( array_filter( array_map( 'intval', $keepIds ) ) );

        // Scoped to $livemode: a preview run in one mode must never delete
        // the OTHER mode's stale drafts for this firm/year — they weren't
        // (and can't be) reproduced by this run's $keepIds at all.
        $sql  = "DELETE FROM $table WHERE fluentcrm_company_id = %d AND dues_year = %d AND livemode = %d AND status IN (%s, %s)";
        $args = [ $companyId, $duesYear, $livemode ? 1 : 0, self::STATUS_DRAFT, self::STATUS_EXCLUDED ];
        if ( $keepIds ) {
            $sql   .= ' AND id NOT IN (' . implode( ',', array_fill( 0, count( $keepIds ), '%d' ) ) . ')';
            $args   = array_merge( $args, $keepIds );
        }
        return (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore
    }

    /**
     * PURE: whether an invoice exists in the payment system and has not been emailed — created, and
     * not an online join (those are paid at Checkout and have nothing to send). It includes one that
     * is waiting in a scheduled send or an email run: it has not been emailed yet.
     *
     * @param object|array<string,mixed> $row
     */
    public static function is_unemailed( $row ): bool {
        $row = (array) $row;
        return (string) ( $row['status'] ?? '' ) === self::STATUS_CREATED
            && (string) ( $row['invoice_kind'] ?? '' ) !== MyNJILGA_Dues_Snapshot::KIND_JOIN;
    }

    /**
     * PURE: whether an invoice's email was tried and failed — not emailed, with the error the failed
     * attempt left on the row (a send that succeeds clears it).
     *
     * @param object|array<string,mixed> $row
     */
    public static function email_failed( $row ): bool {
        return self::is_unemailed( $row ) && trim( (string) ( ( (array) $row )['last_error'] ?? '' ) ) !== '';
    }

    /**
     * Delete a member's own draft invoices (MyNJILGA_Individual_Invoicing) — exactly these rows,
     * and only while each is still such a draft: one approved or created between the caller's read
     * and this delete is left alone.
     *
     * @param array<int,int> $ids
     * @return int Rows deleted.
     */
    public static function delete_individual_drafts( array $ids, int $duesYear, bool $livemode ): int {
        global $wpdb;
        $ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
        if ( ! $ids ) {
            return 0;
        }
        $table = self::table_name();
        $sql   = "DELETE FROM $table WHERE dues_year = %d AND livemode = %d AND fluentcrm_company_id = %d AND billing_mode = %s AND invoice_kind = %s"
            . ' AND status IN (%s, %s)'
            . ' AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
        $args  = array_merge( [ $duesYear, $livemode ? 1 : 0, 0, MyNJILGA_Dues_Settings::MODE_INDIVIDUAL, MyNJILGA_Dues_Snapshot::KIND_COMBINED, self::STATUS_DRAFT, self::STATUS_EXCLUDED ], $ids );
        return (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore
    }

    /**
     * Delete rows for MyNJILGA_Year_Wipe. Belt and braces on top of the
     * ids: only that year, only that mode, never an online join, and only
     * in a status with nothing collectable behind it — a row voided in
     * Stripe a moment ago is 'voided' by now; one paid in the meantime is
     * not, and stays.
     *
     * @param array<int,int> $ids
     * @return int Rows deleted.
     */
    public static function delete_wiped( array $ids, int $duesYear, bool $livemode ): int {
        global $wpdb;
        $ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
        if ( ! $ids ) {
            return 0;
        }
        $table    = self::table_name();
        $statuses = [ self::STATUS_DRAFT, self::STATUS_EXCLUDED, self::STATUS_APPROVED, self::STATUS_VOIDED ];
        $sql      = "DELETE FROM $table WHERE dues_year = %d AND livemode = %d AND invoice_kind <> %s"
            . ' AND status IN (' . implode( ',', array_fill( 0, count( $statuses ), '%s' ) ) . ')'
            . ' AND id IN (' . implode( ',', array_fill( 0, count( $ids ), '%d' ) ) . ')';
        $args     = array_merge( [ $duesYear, $livemode ? 1 : 0, MyNJILGA_Dues_Snapshot::KIND_JOIN ], $statuses, $ids );
        return (int) $wpdb->query( $wpdb->prepare( $sql, $args ) ); // phpcs:ignore
    }

    /**
     * Move a PAID row to another dues year (MyNJILGA_Paid_Year_Move).
     * Conditional on it still being that: paid, of that kind, in $fromYear.
     *
     * @return bool Whether the row moved.
     */
    public static function move_paid_year( int $id, int $fromYear, int $toYear, string $kind, string $snapshotJson ): bool {
        global $wpdb;
        $table = self::table_name();
        return (bool) $wpdb->query( $wpdb->prepare( // phpcs:ignore
            "UPDATE $table SET dues_year = %d, roster_snapshot = %s WHERE id = %d AND dues_year = %d AND invoice_kind = %s AND status = %s",
            $toYear,
            $snapshotJson,
            $id,
            $fromYear,
            $kind,
            self::STATUS_PAID
        ) );
    }

    /**
     * @param array<int,int> $ids
     * @return int Rows actually moved to approved (only drafts qualify).
     */
    public static function mark_approved( array $ids ): int {
        return self::bulk_set_status( $ids, self::STATUS_APPROVED, 'approved_at', [ self::STATUS_DRAFT ] );
    }

    /**
     * Send an approved row that was never created back to draft, so the
     * next Generate Preview / Refresh Firms re-prices it (upsert_draft()
     * only ever refreshes draft rows). Conditional on the row still being
     * approved, so a row another request has since created is never
     * touched.
     */
    public static function return_to_draft( int $id ): bool {
        global $wpdb;
        $table = self::table_name();
        return (bool) $wpdb->query( $wpdb->prepare( // phpcs:ignore
            "UPDATE $table SET status = %s, approved_at = NULL, queued_at = NULL WHERE id = %d AND status = %s",
            self::STATUS_DRAFT,
            $id,
            self::STATUS_APPROVED
        ) );
    }

    /**
     * Stamp a row as created against the gateway. The base fields
     * (customer/invoice id+number, status, cleared error/queued_at) are
     * always written; $extra optionally carries whatever of these the
     * gateway's create_order() response provided — each written only
     * when the KEY is present in $extra (array_key_exists, not just
     * truthy), so omitting a key never clobbers that column with null:
     *   'hosted_invoice_url' => string
     *   'invoice_pdf_url'    => string
     *   'due_date'           => string ('Y-m-d', or '' for NULL)
     *   'finalized_at'       => string (mysql datetime)
     *   'stripe_status'      => string
     *   'amount_due_cents'   => int
     *   'gateway'            => string (defaults to 'stripe' when absent
     *                            — a row only reaches mark_created()
     *                            through an active gateway's create_order())
     *
     * @param array<string,mixed> $extra
     */
    public static function mark_created( int $id, ?string $customerId, string $invoiceId, string $invoiceNumber, array $extra = [] ): void {
        global $wpdb;

        $data = [
            'gateway_customer_id'    => $customerId,
            'gateway_invoice_id'     => $invoiceId,
            'gateway_invoice_number' => $invoiceNumber,
            'status'                 => self::STATUS_CREATED,
            'last_error'             => null,
            'queued_at'              => null,
            'gateway'                => array_key_exists( 'gateway', $extra ) ? (string) $extra['gateway'] : 'stripe',
        ];
        $format = [ '%s', '%s', '%s', '%s', '%s', '%s', '%s' ];

        $optional = [
            'hosted_invoice_url' => '%s',
            'invoice_pdf_url'    => '%s',
            'due_date'           => '%s',
            'finalized_at'       => '%s',
            'stripe_status'      => '%s',
            'amount_due_cents'   => '%d',
        ];
        foreach ( $optional as $key => $fmt ) {
            if ( ! array_key_exists( $key, $extra ) ) {
                continue;
            }
            if ( $key === 'due_date' ) {
                // '' means "no due date" (NULL), not the literal string.
                $data[ $key ] = ( (string) $extra[ $key ] === '' ) ? null : (string) $extra[ $key ];
            } elseif ( $fmt === '%d' ) {
                $data[ $key ] = (int) $extra[ $key ];
            } else {
                $data[ $key ] = (string) $extra[ $key ];
            }
            $format[] = $fmt;
        }

        $wpdb->update(
            self::table_name(),
            $data,
            [ 'id' => $id ],
            $format,
            [ '%d' ]
        );
    }

    /**
     * PURE: an invoice voided before it was ever emailed — withdrawn
     * before it reached the firm (a stray or mistaken one), so the
     * member-facing pages leave it out entirely rather than list a
     * "Voided" invoice nobody was ever sent. Stripe never emails these
     * itself (auto_advance is always off); mark_sent() is the only thing
     * that stamps sent_at.
     */
    public static function withdrawn_unsent( object $row ): bool {
        return (string) ( $row->status ?? '' ) === self::STATUS_VOIDED && empty( $row->sent_at );
    }

    /**
     * @param array<int,int> $ids
     */
    public static function mark_sent( array $ids ): int {
        return self::bulk_set_status( $ids, self::STATUS_SENT, 'sent_at', [ self::STATUS_CREATED, self::STATUS_SENT ] );
    }

    public static function mark_paid( int $id ): void {
        self::bulk_set_status( [ $id ], self::STATUS_PAID, 'paid_at', [] );
    }

    /**
     * @param array<int,int> $ids
     */
    public static function mark_downgraded( array $ids ): int {
        return self::bulk_set_status( $ids, self::STATUS_DOWNGRADED, 'downgraded_at', [] );
    }

    /**
     * Flag rows as queued for background creation.
     *
     * @param array<int,int> $ids
     */
    public static function mark_queued( array $ids ): void {
        global $wpdb;
        $table = self::table_name();
        $now   = current_time( 'mysql' );
        foreach ( array_filter( array_map( 'intval', $ids ) ) as $id ) {
            $wpdb->update( $table, [ 'queued_at' => $now, 'last_error' => null ], [ 'id' => $id ], [ '%s', '%s' ], [ '%d' ] );
        }
    }

    /**
     * Claim an invoice for emailing — atomically, so two senders (two
     * background jobs, a job and the Launch Wizard, two browser tabs) can
     * never both email it. A compare-and-set on what the caller read:
     * a not-yet-emailed invoice moves created → sent; one already emailed
     * (a resend) has its sent_at moved on from the value read. Exactly one
     * UPDATE matches; everyone else gets null and must not send.
     *
     * The claim marks the invoice emailed BEFORE the email goes, so a
     * crash mid-send can leave one marked emailed that wasn't — the safe
     * way round; a duplicate email can't be taken back.
     *
     * @param string|null $now Site time; defaults to now (injectable for tests).
     * @return string|null The sent_at stamp it was claimed with, or null when another sender has it / it changed.
     * @throws \RuntimeException When the database could not be asked at all.
     */
    public static function claim_for_email( object $row, ?string $now = null ): ?string {
        global $wpdb;
        $table  = self::table_name();
        $now    = $now ?? current_time( 'mysql' );
        $id     = (int) $row->id;
        $status = (string) ( $row->status ?? '' );

        // The claim also leaves a marker that only a confirmed send removes:
        // a process that dies mid-send (a host timeout, a worker restart)
        // leaves the invoice saying so, never silently "emailed".
        $marker = self::claim_marker( $now );
        if ( $status === self::STATUS_CREATED ) {
            $n = $wpdb->query( $wpdb->prepare( "UPDATE $table SET status = %s, sent_at = %s, last_error = %s WHERE id = %d AND status = %s", self::STATUS_SENT, $now, $marker, $id, self::STATUS_CREATED ) ); // phpcs:ignore
        } elseif ( $status === self::STATUS_SENT ) {
            $prev = (string) ( $row->sent_at ?? '' );
            $n    = $prev === ''
                ? $wpdb->query( $wpdb->prepare( "UPDATE $table SET sent_at = %s, last_error = %s WHERE id = %d AND status = %s AND sent_at IS NULL", $now, $marker, $id, self::STATUS_SENT ) ) // phpcs:ignore
                : $wpdb->query( $wpdb->prepare( "UPDATE $table SET sent_at = %s, last_error = %s WHERE id = %d AND status = %s AND sent_at = %s", $now, $marker, $id, self::STATUS_SENT, $prev ) ); // phpcs:ignore
        } else {
            return null;
        }
        // A failed query (deadlock, lock timeout, lost connection) is not
        // "someone else has it": nobody claimed the invoice and it was not
        // emailed, so it must surface as an error, never as a quiet skip.
        if ( $n === false ) {
            throw new \RuntimeException( 'Database error while claiming the invoice for its email' . ( ! empty( $wpdb->last_error ) ? ': ' . $wpdb->last_error : '' ) . ' — it was not emailed.' );
        }
        return (int) $n === 1 ? $now : null;
    }

    /** Option: Stripe invoice ids retired by a reissue — events for them belong to no row. */
    const OPTION_RETIRED = 'njilga_retired_invoice_ids';

    /** Option: [ Stripe invoice id or number => retired_entry() ] — so a retired invoice can still be traced. */
    const OPTION_RETIRED_ROWS = 'njilga_retired_invoice_rows';

    /** How many retired invoices are remembered. */
    const RETIRED_KEEP = 500;

    /**
     * Put a VOIDED annual invoice row back to draft, cleared of everything
     * its Stripe invoice gave it, so it can be priced and created again —
     * a voided Stripe invoice can never be reopened. Only a voided,
     * non-join row with nothing paid against it.
     *
     * @return bool Whether the row was reopened.
     */
    /**
     * Another invoice that already stands for this firm's ONE invoice for the year: a row of the
     * same firm, year, kind and mode that is not voided or excluded (so a draft, an approved, a
     * created, an emailed, a paid one…). Null for an invoice that is not the firm's single one —
     * individual billing and assessment invoices are per person, so several are normal.
     *
     * Issuing a voided firm-wide invoice again while another stands would bill the firm twice.
     */
    public static function firm_sibling_invoice( object $row ): ?object {
        if ( ! MyNJILGA_Dues_Snapshot::is_firm_wide( (string) ( $row->billing_mode ?? '' ), (string) ( $row->invoice_kind ?? '' ) ) ) {
            return null;
        }
        global $wpdb;
        $table = self::table_name();
        $found = $wpdb->get_row( $wpdb->prepare( // phpcs:ignore
            "SELECT * FROM $table WHERE fluentcrm_company_id = %d AND dues_year = %d AND invoice_kind = %s AND livemode = %d AND id <> %d AND status NOT IN (%s, %s) LIMIT 1",
            (int) $row->fluentcrm_company_id,
            (int) $row->dues_year,
            (string) $row->invoice_kind,
            ! empty( $row->livemode ) ? 1 : 0,
            (int) $row->id,
            self::STATUS_VOIDED,
            self::STATUS_EXCLUDED
        ) );
        return $found ? $found : null;
    }

    public static function reopen_voided( int $id ): bool {
        global $wpdb;
        $table = self::table_name();
        $sql   = "UPDATE $table SET status = %s, gateway_invoice_id = NULL, gateway_invoice_number = NULL, hosted_invoice_url = NULL, invoice_pdf_url = NULL,"
            . ' stripe_status = NULL, primary_method = NULL, amount_paid_cents = 0, amount_due_cents = 0, amount_refunded_cents = 0, paid_off_stripe_cents = 0,'
            . ' last_error = NULL, approved_at = NULL, queued_at = NULL, sent_at = NULL, due_date = NULL, finalized_at = NULL, processing_at = NULL, voided_at = NULL, last_synced_at = NULL'
            . ' WHERE id = %d AND status = %s AND invoice_kind <> %s AND amount_paid_cents = 0 AND paid_off_stripe_cents = 0';
        return (bool) $wpdb->query( $wpdb->prepare( $sql, self::STATUS_DRAFT, $id, self::STATUS_VOIDED, MyNJILGA_Dues_Snapshot::KIND_JOIN ) ); // phpcs:ignore
    }

    /**
     * Remember a Stripe invoice a reissue has left behind (the last
     * RETIRED_KEEP): its id, so webhook events for it belong to no row,
     * and its id and number → the row it belonged to (with that row's
     * firm, year and mode, and when it was retired), so it can still be
     * traced — the row itself no longer carries them.
     */
    public static function retire_invoice_id( string $invoiceId, string $invoiceNumber = '', ?object $row = null ): void {
        if ( $invoiceId === '' ) {
            return;
        }
        $ids   = get_option( self::OPTION_RETIRED, [] );
        $ids   = is_array( $ids ) ? $ids : [];
        $ids[] = $invoiceId;
        update_option( self::OPTION_RETIRED, array_slice( array_values( array_unique( $ids ) ), -self::RETIRED_KEEP ), false );

        if ( $row && (int) ( $row->id ?? 0 ) > 0 ) {
            $map = get_option( self::OPTION_RETIRED_ROWS, [] );
            update_option( self::OPTION_RETIRED_ROWS, self::retired_map_add( is_array( $map ) ? $map : [], $invoiceId, $invoiceNumber, self::retired_entry( $row, current_time( 'mysql' ) ) ), false );
        }
    }

    /**
     * PURE: what the retired map keeps about the row a retired invoice
     * belonged to — enough to tell later whether a row with that id is
     * still the same firm's invoice for the same year, and which of the
     * firm's invoices took its place if it is gone.
     *
     * @return array{row:int,company:int,year:int,live:int,kind:string,bill_to:int,mode:string,at:string}
     */
    public static function retired_entry( object $row, string $at ): array {
        return [
            'row'     => (int) ( $row->id ?? 0 ),
            'company' => (int) ( $row->fluentcrm_company_id ?? 0 ),
            'year'    => (int) ( $row->dues_year ?? 0 ),
            'live'    => empty( $row->livemode ) ? 0 : 1,
            'kind'    => (string) ( $row->invoice_kind ?? '' ),
            'bill_to' => (int) ( $row->bill_to_contact_id ?? 0 ),
            'mode'    => (string) ( $row->billing_mode ?? '' ),
            'at'      => $at,
        ];
    }

    /**
     * PURE: add a retired invoice's id (and number) → its entry to the
     * map, keeping the newest RETIRED_KEEP references.
     *
     * @param array<string,mixed> $map
     * @param array<string,mixed> $entry
     * @return array<string,mixed>
     */
    public static function retired_map_add( array $map, string $invoiceId, string $invoiceNumber, array $entry ): array {
        foreach ( [ $invoiceId, $invoiceNumber ] as $ref ) {
            if ( $ref !== '' ) {
                unset( $map[ $ref ] ); // re-adding moves it to the newest end
                $map[ $ref ] = $entry;
            }
        }
        return count( $map ) > self::RETIRED_KEEP ? array_slice( $map, -self::RETIRED_KEEP, null, true ) : $map;
    }

    /**
     * What the retired map holds for a Stripe invoice id or number, or
     * null. (3.25.2 stored a bare row id with nothing to check it
     * against; those entries are ignored — the id is still in
     * OPTION_RETIRED, so the webhook history can trace it instead.)
     *
     * @return array<string,mixed>|null
     */
    public static function retired_trace( string $ref ): ?array {
        if ( $ref === '' || ! function_exists( 'get_option' ) ) {
            return null;
        }
        $map   = get_option( self::OPTION_RETIRED_ROWS, [] );
        $entry = is_array( $map ) ? ( $map[ $ref ] ?? null ) : null;
        return is_array( $entry ) && (int) ( $entry['row'] ?? 0 ) > 0 ? $entry : null;
    }

    public static function is_retired_invoice_id( string $invoiceId ): bool {
        if ( $invoiceId === '' || ! function_exists( 'get_option' ) ) {
            return false;
        }
        $ids = get_option( self::OPTION_RETIRED, [] );
        return is_array( $ids ) && in_array( $invoiceId, $ids, true );
    }

    /** Start of the marker claim_for_email() leaves until the send is confirmed. */
    const CLAIM_MARKER = 'Email started';

    public static function claim_marker( string $stamp ): string {
        return self::CLAIM_MARKER . ' ' . $stamp . ' but not confirmed sent — check the firm got it before sending again.';
    }

    /**
     * Undo claim_for_email() when the email could not be sent: back to the
     * status and sent_at the caller read — only if nothing has moved the
     * row on since the claim (a payment, say).
     */
    public static function release_email_claim( object $row, string $stamp ): void {
        global $wpdb;
        $table = self::table_name();
        $prev  = (string) ( $row->sent_at ?? '' );
        $sql   = $prev === ''
            ? $wpdb->prepare( "UPDATE $table SET status = %s, sent_at = NULL WHERE id = %d AND status = %s AND sent_at = %s", (string) $row->status, (int) $row->id, self::STATUS_SENT, $stamp ) // phpcs:ignore
            : $wpdb->prepare( "UPDATE $table SET status = %s, sent_at = %s WHERE id = %d AND status = %s AND sent_at = %s", (string) $row->status, $prev, (int) $row->id, self::STATUS_SENT, $stamp ); // phpcs:ignore
        $wpdb->query( $sql ); // phpcs:ignore
    }

    /** A background job is done with this row: it is no longer queued. */
    public static function clear_queued( int $id ): void {
        global $wpdb;
        $wpdb->update( self::table_name(), [ 'queued_at' => null ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
    }

    public static function set_error( int $id, string $message ): void {
        global $wpdb;
        $wpdb->update(
            self::table_name(),
            [ 'last_error' => mb_substr( $message, 0, 2000 ), 'queued_at' => null ],
            [ 'id' => $id ],
            [ '%s', '%s' ],
            [ '%d' ]
        );
    }

    public static function clear_error( int $id ): void {
        global $wpdb;
        $wpdb->update( self::table_name(), [ 'last_error' => null ], [ 'id' => $id ], [ '%s' ], [ '%d' ] );
    }

    /**
     * Move an online join's invoice row, written as an individual
     * membership while its payer waited for staff, onto the firm staff
     * confirmed them at. Only a join's own row, and only from "no firm":
     * annual rows are never re-filed. False when nothing moved, including
     * a UNIQUE-key collision with a row already at that firm.
     */
    public static function refile_join_row( int $id, int $companyId, string $rosterSnapshot ): bool {
        global $wpdb;
        if ( $id <= 0 || $companyId <= 0 ) {
            return false;
        }
        $table   = self::table_name();
        $updated = $wpdb->query( $wpdb->prepare( // phpcs:ignore
            "UPDATE $table SET fluentcrm_company_id = %d, roster_snapshot = %s WHERE id = %d AND invoice_kind = %s AND fluentcrm_company_id = 0",
            $companyId,
            $rosterSnapshot,
            $id,
            MyNJILGA_Dues_Snapshot::KIND_JOIN
        ) );
        return $updated === 1;
    }

    /**
     * Generic partial-field update over a fixed whitelist of columns —
     * this class owns all SQL against this table, so a caller (the
     * Stripe webhook receiver's several event handlers, a later phase's
     * reconciler) that needs to refresh a handful of gateway-driven
     * fields at once (status, stripe_status/last_synced_at, amounts,
     * timestamps, ...) comes through here rather than hand-rolling its
     * own $wpdb call. Only whitelisted keys in $fields are written; an
     * unrecognized key is silently ignored (a caller bug, not user
     * input needing to be guarded against) and an empty/all-unrecognized
     * $fields is a no-op.
     *
     * @param array<string,mixed> $fields
     */
    public static function update_gateway_fields( int $id, array $fields ): void {
        global $wpdb;

        $allowed = [
            'status'                 => '%s',
            'primary_method'         => '%s',
            'stripe_status'          => '%s',
            'last_synced_at'         => '%s',
            'amount_paid_cents'      => '%d',
            'amount_due_cents'       => '%d',
            'amount_refunded_cents'  => '%d',
            'paid_off_stripe_cents'  => '%d',
            'hosted_invoice_url'     => '%s',
            'invoice_pdf_url'        => '%s',
            'gateway_invoice_number' => '%s',
            'gateway_invoice_id'     => '%s',
            'gateway_customer_id'    => '%s',
            'processing_at'          => '%s',
            'voided_at'              => '%s',
            'finalized_at'           => '%s',
            'last_error'             => '%s',
            'due_date'               => '%s',
            'receipt_sent_at'        => '%s',
        ];

        $data   = [];
        $format = [];
        foreach ( $fields as $key => $value ) {
            if ( ! array_key_exists( $key, $allowed ) ) {
                continue;
            }
            $data[ $key ] = ( $allowed[ $key ] === '%d' ) ? (int) $value : $value;
            $format[]     = $allowed[ $key ];
        }

        if ( empty( $data ) ) {
            return;
        }

        $wpdb->update( self::table_name(), $data, [ 'id' => $id ], $format, [ '%d' ] );
    }

    /**
     * @param array<int,int>    $ids
     * @param array<int,string> $onlyFrom Restrict to rows currently in these statuses (empty = any).
     * @return int Rows updated.
     */
    private static function bulk_set_status( array $ids, string $status, string $timestamp_column, array $onlyFrom ): int {
        global $wpdb;
        $ids = array_values( array_filter( array_map( 'intval', $ids ) ) );
        if ( empty( $ids ) ) {
            return 0;
        }
        $table   = self::table_name();
        $now     = current_time( 'mysql' );
        $updated = 0;

        foreach ( $ids as $id ) {
            $where = [ 'id' => $id ];
            if ( $onlyFrom ) {
                $row = self::get( $id );
                if ( ! $row || ! in_array( $row->status, $onlyFrom, true ) ) {
                    continue;
                }
            }
            $r = $wpdb->update(
                $table,
                [ 'status' => $status, $timestamp_column => $now ],
                $where,
                [ '%s', '%s' ],
                [ '%d' ]
            );
            if ( $r ) {
                $updated++;
            }
        }
        return $updated;
    }
}
