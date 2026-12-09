<?php
/**
 * "Record check": staff received a check for an open dues invoice, so they
 * record it on the Invoicing page instead of marking it paid in the Stripe
 * Dashboard. The invoice then goes through exactly the paid outcome an online
 * payment gets — MyNJILGA_Payment_Listener::settle(): year and evergreen paid
 * tags, the category Member tag, the WordPress role, the Company note and the
 * stats refresh — and the bill-to contact is emailed a receipt
 * (MyNJILGA_Payment_Receipt).
 *
 * Why the order of steps is what it is:
 *   1. The payment goes into the ledger FIRST (method `check`, the check number
 *      as its reference, who recorded it, the date it arrived), keyed on the
 *      invoice id — the key Stripe's own out-of-band event uses.
 *   2. Stripe is asked to close the invoice out ("paid out of band"), so it can't
 *      also be paid online. If Stripe refuses, the ledger row is taken straight
 *      back out and nothing has changed.
 *   3. The invoice is settled here, directly, not left to the webhook. When
 *      Stripe's invoice.paid event arrives it finds the ledger row from step 1 and
 *      books no second payment (MyNJILGA_Stripe_Webhook::handle_invoice_paid(), and
 *      the daily reconciler, check MyNJILGA_Dues_Payments_Table::find_payment()),
 *      so the check never counts twice and never reads as "other".
 *   4. The receipt goes out last; a receipt that can't be sent never undoes a
 *      payment that is already booked.
 *
 * The whole invoice only: Stripe's close-out settles the full balance, so a
 * partial check has nowhere to be recorded — leave the invoice open until the
 * rest arrives.
 */
class MyNJILGA_Check_Payment {

    const METHOD = 'check';

    /** The ledger's `reference` column is VARCHAR(64); a check number never needs that. */
    const MAX_REFERENCE = 40;

    /** How long a per-invoice recording lock is believed (a dead request's lock expires). */
    const LOCK_TTL = 300;

    // -------------------------------------------------------------------------
    // PURE — what may be recorded, and what a form may say
    // -------------------------------------------------------------------------

    /**
     * Why a check can't be recorded against an invoice in this state ('' = it can).
     *
     * @param int $balanceCents what is still owed on it
     */
    public static function refusal_for( string $status, string $kind, string $invoiceId, int $balanceCents ): string {
        if ( $kind === MyNJILGA_Dues_Snapshot::KIND_JOIN ) {
            return 'An online join is paid at checkout, so there is no check to record.';
        }
        if ( $status === MyNJILGA_Dues_Invoice_Table::STATUS_PAID ) {
            return 'This invoice is already paid.';
        }
        if ( $status === MyNJILGA_Dues_Invoice_Table::STATUS_PROCESSING ) {
            return 'A bank payment on this invoice is still clearing. Wait for it to settle (or fail) before recording a check.';
        }
        if ( ! in_array( $status, [ MyNJILGA_Dues_Invoice_Table::STATUS_CREATED, MyNJILGA_Dues_Invoice_Table::STATUS_SENT ], true ) ) {
            return 'Only an invoice that has been created and not yet paid can have a check recorded.';
        }
        if ( $invoiceId === '' ) {
            return 'This invoice has no Stripe invoice on file.';
        }
        if ( $balanceCents <= 0 ) {
            return 'There is nothing owed on this invoice.';
        }
        return '';
    }

    /** What is still owed: the balance Stripe last reported, else the invoice total. */
    public static function balance_cents( object $row ): int {
        $due = (int) ( $row->amount_due_cents ?? 0 );
        return $due > 0 ? $due : (int) ( $row->total_amount_cents ?? 0 );
    }

    /**
     * Validate what staff typed. Pure: $today is passed in (Y-m-d, the site's date).
     *
     * @param array<string,mixed> $raw check_number, received_on (blank = today)
     * @return array{ok:bool,error:string,check_number:string,received_on:string}
     */
    public static function clean_input( array $raw, string $today ): array {
        $fail = static function ( string $error ): array {
            return [ 'ok' => false, 'error' => $error, 'check_number' => '', 'received_on' => '' ];
        };

        $number = strip_tags( (string) ( $raw['check_number'] ?? '' ) );
        $number = trim( (string) preg_replace( '/\s+/', ' ', $number ) );
        if ( $number === '' ) {
            return $fail( 'Enter the check number — it is the reference on the payment record and in the receipt.' );
        }
        if ( ! preg_match( '/^[A-Za-z0-9 #.\/-]+$/', $number ) ) {
            return $fail( 'The check number can use letters, numbers, spaces and - . / # only.' );
        }
        if ( strlen( $number ) > self::MAX_REFERENCE ) {
            return $fail( sprintf( 'The check number is too long (at most %d characters).', self::MAX_REFERENCE ) );
        }

        $on = trim( (string) ( $raw['received_on'] ?? '' ) );
        if ( $on === '' ) {
            $on = $today;
        }
        if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $on, $m ) || ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) || (int) $m[1] < 2000 ) {
            return $fail( 'Enter the date the check arrived as a real date.' );
        }
        if ( $on > $today ) {
            return $fail( 'The date received can\'t be in the future.' );
        }

        return [ 'ok' => true, 'error' => '', 'check_number' => $number, 'received_on' => $on ];
    }

    /**
     * Whether Stripe's own record shows the invoice paid OUT OF BAND — the proof that a close-out
     * this plugin asked for went through even though the answer to it was lost. A card or bank
     * payment that landed meanwhile (paid, but not out of band) does not count: the check must
     * not be booked against money that arrived another way.
     *
     * @param array<string,mixed>|null $fetched gateway->fetch_invoice()'s result
     */
    public static function paid_out_of_band_in_stripe( ?array $fetched ): bool {
        return is_array( $fetched )
            && (string) ( $fetched['stripe_status'] ?? $fetched['status'] ?? '' ) === 'paid'
            && ! empty( $fetched['paid_out_of_band'] );
    }

    /**
     * What the paid row offers for a receipt: 'Email receipt' (never sent), 'Resend receipt' (sent
     * before), or '' (none). Only an invoice that was settled OFF Stripe is offered one — a card or
     * ACH payer already has Stripe's own receipt.
     */
    public static function receipt_action_label( object $row ): string {
        if ( (string) $row->status !== MyNJILGA_Dues_Invoice_Table::STATUS_PAID
            || (string) $row->invoice_kind === MyNJILGA_Dues_Snapshot::KIND_JOIN
            || (int) ( $row->paid_off_stripe_cents ?? 0 ) <= 0 ) {
            return '';
        }
        $sent = (string) ( $row->receipt_sent_at ?? '' );
        return ( $sent === '' || strpos( $sent, '0000' ) === 0 ) ? 'Email receipt' : 'Resend receipt';
    }

    // -------------------------------------------------------------------------
    // WordPress — the checks that need the site
    // -------------------------------------------------------------------------

    /** Whether Stripe is in live mode — the mode a firm's real mail and a real payment belong to. */
    private static function live_mode(): bool {
        return MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE;
    }

    /** '' when a check can be recorded against this row right now, else why not. */
    public static function refusal( object $row ): string {
        if ( (bool) $row->livemode !== self::live_mode() ) {
            return 'This invoice belongs to the other Stripe mode (Test or Live). Switch modes to work on it.';
        }
        return self::refusal_for( (string) $row->status, (string) $row->invoice_kind, (string) ( $row->gateway_invoice_id ?? '' ), self::balance_cents( $row ) );
    }

    // -------------------------------------------------------------------------
    // Recording
    // -------------------------------------------------------------------------

    /**
     * Record a check against an invoice row, settle it and (optionally) email the receipt.
     *
     * @param array<string,mixed> $raw         check_number, received_on
     * @param bool                $sendReceipt staff's choice on the form
     * @return array{ok:bool,error:string,warning:string,year:int,receipt:string,to:string,amount_cents:int}
     *   receipt: 'sent' | 'failed' | 'declined' (staff turned it off) | 'test' (Test mode never emails) | 'none' (nothing recorded)
     */
    public static function record( int $rowId, array $raw, bool $sendReceipt, int $userId ): array {
        $first = $rowId > 0 ? MyNJILGA_Dues_Invoice_Table::get( $rowId ) : null;
        $year  = $first ? (int) $first->dues_year : 0;
        $out   = static function ( bool $ok, string $error, string $warning = '', string $receipt = 'none', string $to = '', int $cents = 0 ) use ( $year ): array {
            return [ 'ok' => $ok, 'error' => $error, 'warning' => $warning, 'year' => $year, 'receipt' => $receipt, 'to' => $to, 'amount_cents' => $cents ];
        };
        if ( ! $first ) {
            return $out( false, 'That invoice was not found.' );
        }

        // Once Stripe has the invoice as paid there is no going back, and what follows (settling a
        // roster, an email) can be slow: don't let a closed tab or a short time limit cut it short.
        if ( function_exists( 'ignore_user_abort' ) ) {
            ignore_user_abort( true );
        }
        if ( function_exists( 'set_time_limit' ) ) {
            @set_time_limit( 300 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors
        }

        // One recording per invoice at a time: a double-clicked button must not book the check twice.
        $lock = self::acquire_lock( $rowId );
        if ( $lock === '' ) {
            return $out( false, 'This invoice is being recorded right now. Reload the page to see where it stands.' );
        }
        register_shutdown_function( static function () use ( $lock, $rowId ) { MyNJILGA_Check_Payment::release_lock( $rowId, $lock ); } );
        try {
            // Read AFTER the lock, so a second click sees the invoice the first one paid.
            $row = MyNJILGA_Dues_Invoice_Table::get( $rowId );
            if ( ! $row ) {
                return $out( false, 'That invoice was not found.' );
            }
            $why = self::refusal( $row );
            if ( $why !== '' ) {
                return $out( false, $why );
            }
            $in = self::clean_input( $raw, (string) current_time( 'Y-m-d' ) );
            if ( ! $in['ok'] ) {
                return $out( false, $in['error'] );
            }
            return self::run( $row, $in, $sendReceipt, $userId, $out );
        } catch ( \Throwable $e ) {
            return $out( false, 'Recording the check stopped unexpectedly (' . $e->getMessage() . '). Check the invoice on the Invoicing page and run Sync with Stripe before doing anything else.' );
        } finally {
            self::release_lock( $rowId, $lock );
        }
    }

    /**
     * The steps, after every check has passed.
     *
     * @param array{ok:bool,error:string,check_number:string,received_on:string} $in
     */
    private static function run( object $row, array $in, bool $sendReceipt, int $userId, callable $out ): array {
        $rowId     = (int) $row->id;
        $invoiceId = (string) $row->gateway_invoice_id;
        $balance   = self::balance_cents( $row );

        // A payment already ledgered under this invoice (Stripe's "Mark as paid" whose webhook
        // hasn't been processed yet, or an earlier attempt cut short): don't stack a second one
        // on it. Sync reads Stripe's side and settles the row.
        if ( MyNJILGA_Dues_Payments_Table::find_payment( $invoiceId ) ) {
            return $out( false, 'A payment is already recorded against this invoice (it may have been marked paid in Stripe). Run Sync with Stripe to bring this row up to date instead of recording a check on top of it.' );
        }

        // 1. The ledger entry, before Stripe is asked, so the invoice.paid event that follows finds it.
        $actor    = $userId > 0 ? get_userdata( $userId ) : false;
        $actorTxt = ( $actor && $actor->display_name !== '' ) ? $actor->display_name : 'a staff member';
        $ledgerId = MyNJILGA_Dues_Payments_Table::record( [
            'invoice_row_id'      => $rowId,
            'livemode'            => (bool) $row->livemode,
            'stripe_object_id'    => $invoiceId,
            'kind'                => MyNJILGA_Dues_Payments_Table::KIND_PAYMENT,
            'method'              => self::METHOD,
            'amount_cents'        => $balance,
            'status'              => 'succeeded',
            'occurred_at'         => $in['received_on'] . ' 12:00:00',
            'recorded_by_user_id' => $userId > 0 ? $userId : null,
            'reference'           => $in['check_number'],
            'raw'                 => wp_json_encode( [ 'recorded_in' => 'MyNJILGA_Check_Payment', 'at' => current_time( 'mysql' ) ] ),
        ] );
        if ( ! $ledgerId ) {
            return $out( false, 'The payment could not be written to the payment ledger, so nothing was changed.' );
        }

        // 2. Close the invoice out in Stripe.
        $closed = MyNJILGA_Invoicing::gateway()->mark_paid_out_of_band( $invoiceId );
        if ( empty( $closed['ok'] ) ) {
            // A failure is not always a refusal: a timeout or server error can come back after
            // Stripe already accepted the close-out. Ask Stripe where the invoice stands before
            // throwing the check's details away — if it IS paid out of band, the check is real.
            if ( ! self::paid_out_of_band_in_stripe( MyNJILGA_Invoicing::gateway()->fetch_invoice( $invoiceId ) ) ) {
                MyNJILGA_Dues_Payments_Table::delete( (int) $ledgerId );
                return $out( false, sprintf(
                    '%s would not mark the invoice paid, so nothing was recorded: %s If the invoice was already paid there, run Sync with Stripe.',
                    MyNJILGA_Invoicing::gateway()->name(),
                    (string) ( $closed['error'] ?? 'unknown error.' )
                ) );
            }
        }

        // 3. Settle it here — unless the webhook beat us to it. From here on the check is real money
        //    in Stripe's books, so a failure is reported as a warning, never as "nothing happened".
        $warnings = [];
        $fresh    = MyNJILGA_Dues_Invoice_Table::get( $rowId ) ?: $row;
        if ( (string) $fresh->status !== MyNJILGA_Dues_Invoice_Table::STATUS_PAID ) {
            try {
                MyNJILGA_Payment_Listener::settle(
                    $fresh,
                    sprintf( 'check #%s received %s, recorded by %s', ltrim( $in['check_number'], '#' ), MyNJILGA_Payment_Receipt::format_date( $in['received_on'] ), $actorTxt )
                );
            } catch ( \Throwable $e ) {
                MyNJILGA_Dues_Invoice_Table::set_error( $rowId, 'Paid by check, but post-payment processing failed: ' . $e->getMessage() );
                $warnings[] = 'The check is recorded and the invoice is paid, but granting the tags and roles failed (' . $e->getMessage() . '). Open the firm\'s row for details.';
            }
        }

        // The row's money, from what it held BEFORE this payment (the webhook may have written
        // Stripe's own figures meanwhile; these are absolute, so neither order double-counts).
        MyNJILGA_Dues_Invoice_Table::update_gateway_fields( $rowId, [
            'amount_paid_cents'     => (int) ( $row->amount_paid_cents ?? 0 ) + $balance,
            'amount_due_cents'      => 0,
            'paid_off_stripe_cents' => (int) ( $row->paid_off_stripe_cents ?? 0 ) + $balance,
            'primary_method'        => self::METHOD,
            'stripe_status'         => 'paid',
            'last_synced_at'        => current_time( 'mysql' ),
        ] );

        // 4. The receipt.
        $receipt = 'declined';
        $to      = '';
        if ( $sendReceipt ) {
            if ( ! self::live_mode() ) {
                $receipt = 'test'; // Nothing is emailed to firms in Test mode.
            } else {
                $sent = MyNJILGA_Payment_Receipt::send(
                    MyNJILGA_Dues_Invoice_Table::get( $rowId ) ?: $fresh,
                    [ 'method' => self::METHOD, 'reference' => $in['check_number'], 'amount_cents' => $balance, 'occurred_at' => $in['received_on'] . ' 12:00:00' ]
                );
                $to      = (string) ( $sent['to'] ?? '' );
                $receipt = ! empty( $sent['ok'] ) ? 'sent' : 'failed';
                if ( ! empty( $sent['warning'] ) ) {
                    $warnings[] = (string) $sent['warning'];
                }
                if ( empty( $sent['ok'] ) ) {
                    $warnings[] = 'The check is recorded, but the receipt was not emailed: ' . (string) ( $sent['error'] ?? 'unknown error.' ) . ' Use "Email receipt" on the paid invoice to try again.';
                }
            }
        }

        return $out( true, '', implode( ' ', $warnings ), $receipt, $to, $balance );
    }

    /**
     * "Email receipt" / "Resend receipt" on a paid invoice that was settled off Stripe.
     *
     * @return array{ok:bool,error:string,year:int,to:string}
     */
    public static function resend_receipt( int $rowId ): array {
        $row  = $rowId > 0 ? MyNJILGA_Dues_Invoice_Table::get( $rowId ) : null;
        $year = $row ? (int) $row->dues_year : 0;
        if ( ! $row ) {
            return [ 'ok' => false, 'error' => 'That invoice was not found.', 'year' => 0, 'to' => '' ];
        }
        if ( self::receipt_action_label( $row ) === '' ) {
            return [ 'ok' => false, 'error' => 'A receipt is emailed from here only for an invoice that was paid outside Stripe. Card and bank payers get Stripe\'s own receipt.', 'year' => $year, 'to' => '' ];
        }
        if ( ! self::live_mode() || ! (bool) $row->livemode ) {
            return [ 'ok' => false, 'error' => 'Nothing is emailed to firms in Test mode.', 'year' => $year, 'to' => '' ];
        }
        $sent = MyNJILGA_Payment_Receipt::send( $row );
        return [ 'ok' => ! empty( $sent['ok'] ), 'error' => (string) ( $sent['error'] ?? '' ), 'year' => $year, 'to' => (string) ( $sent['to'] ?? '' ) ];
    }

    // -------------------------------------------------------------------------
    // The per-invoice lock (an options-table row: INSERT IGNORE is atomic)
    // -------------------------------------------------------------------------

    private static function lock_name( int $rowId ): string {
        return 'njilga_check_lock_' . $rowId;
    }

    private static function acquire_lock( int $rowId ): string {
        global $wpdb;
        $name = self::lock_name( $rowId );
        $now  = time();
        try {
            $token = $now . ':' . bin2hex( random_bytes( 6 ) );
        } catch ( \Throwable $e ) {
            $token = $now . ':' . mt_rand();
        }
        for ( $attempt = 0; $attempt < 2; $attempt++ ) {
            if ( (int) $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO {$wpdb->options} ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $name, $token ) ) === 1 ) { // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
                return $token;
            }
            $held = (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
            if ( $held === '' ) {
                continue;
            }
            if ( (int) $held > 0 && $now - (int) $held < self::LOCK_TTL ) {
                return '';
            }
            // A dead request's lock: take it over only if it is still exactly what we saw.
            return (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $token, $name, $held ) ) === 1 ? $token : ''; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        }
        return '';
    }

    /** Public only so the shutdown function can reach it; releases only OUR token. */
    public static function release_lock( int $rowId, string $token ): void {
        global $wpdb;
        if ( $token === '' ) {
            return;
        }
        $wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", self::lock_name( $rowId ), $token ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }
}
