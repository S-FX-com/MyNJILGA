<?php
/**
 * Invoicing — annual dues invoicing by firm (spec §7). Generates the
 * per-firm roster/price preview across every FluentCRM Company, lets an
 * admin review and create invoices for the selected year — one firm at a
 * time or in bulk — sends payment links, and (behind a confirmation
 * screen) runs the end-of-year downgrade sweep.
 *
 * The screen is a single firm-focused workspace: one "Law Firms" table
 * with tabs (All / Ready / Created / Needs Attention), search, a status
 * filter and bulk selection, styled after shadcn/ui element styles. The
 * firms that can't be billed yet — no Owner, no members, individuals —
 * are still called out (Needs Attention), just not the main event.
 *
 * "Create Invoice" is one click: a draft is approved and its order
 * created in a single action (review happens in the inline preview). The
 * staged draft→approved→created→sent→paid model underneath is unchanged;
 * only the presentation and the approve+create shortcut are new.
 *
 * Server-rendered PHP posting to admin-post.php, with a small inline
 * stylesheet and vanilla JS (tabs / search / filter / paginate / expand)
 * — no build step, no external dependency.
 */
class MyNJILGA_Page_Invoicing {

    const ACTION_PREVIEW   = 'my_njilga_dues_preview';
    const ACTION_APPROVE   = 'my_njilga_dues_approve';
    const ACTION_CREATE    = 'my_njilga_dues_create';
    const ACTION_SEND      = 'my_njilga_dues_send';
    const ACTION_DOWNGRADE = 'my_njilga_dues_downgrade';
    const ACTION_SYNC      = 'my_njilga_dues_stripe_sync';
    const ACTION_VOID      = 'my_njilga_dues_void';
    const ACTION_WIPE      = 'my_njilga_dues_wipe';
    const ACTION_MOVE_JOIN = 'my_njilga_dues_move_join';
    const ACTION_EMAIL_PICK = 'my_njilga_dues_email_pick';
    const ACTION_EMAIL_TEST = 'my_njilga_dues_email_test';
    const ACTION_EMAIL_SEND = 'my_njilga_dues_email_send';
    const ACTION_EMAIL_SCHEDULE = 'my_njilga_dues_email_schedule';
    const ACTION_REISSUE    = 'my_njilga_dues_reissue';
    const ACTION_UPDATE     = 'my_njilga_dues_update';
    const ACTION_INDIVIDUAL = 'my_njilga_dues_individual';
    const ACTION_CHECK      = 'my_njilga_dues_check';
    const ACTION_RECEIPT    = 'my_njilga_dues_receipt';

    /** How long a "Generate emails" selection waits for staff on the review screen. */
    const EMAIL_BATCH_TTL = 6 * HOUR_IN_SECONDS;

    const FORM_ID      = 'njilga-inv-form';
    const SYNC_FORM_ID = 'njilga-inv-sync';

    /**
     * Statuses where a balance is genuinely outstanding — Mark Paid and
     * Void both apply consistently across these three.
     *
     * @return array<int,string>
     */
    private static function outstanding_statuses(): array {
        return [
            MyNJILGA_Dues_Invoice_Table::STATUS_CREATED,
            MyNJILGA_Dues_Invoice_Table::STATUS_SENT,
            MyNJILGA_Dues_Invoice_Table::STATUS_PROCESSING,
        ];
    }

    // -------------------------------------------------------------------------
    // Render
    // -------------------------------------------------------------------------

    public static function render(): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Access denied.' );
        }

        MyNJILGA_Dues_Invoice_Table::maybe_upgrade();

        $duesYear = self::selected_year();
        $view     = isset( $_GET['view'] ) ? sanitize_key( $_GET['view'] ) : '';

        $liveMode = ( MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE );

        MyNJILGA_Admin_UI::styles();
        echo '<div class="wrap njilga-ui">';

        if ( ! $liveMode ) {
            MyNJILGA_Admin_UI::callout( esc_html( 'Test mode — these invoices are not real and are hidden from Live.' ), 'warning' );
        }

        if ( MyNJILGA_Admin_Menu::require_fluentcrm() ) {
            echo '</div>';
            return;
        }
        if ( ! MyNJILGA_Members_Data::companies_module_active() ) {
            echo '<div class="njilga-callout njilga-callout-warning"><p>The FluentCRM <strong>Companies</strong> module is not active on this site. Enable it under FluentCRM → Settings → Modules.</p></div></div>';
            return;
        }

        if ( $view === 'downgrade' ) {
            self::render_downgrade_confirm( $duesYear );
            echo '</div>';
            return;
        }
        if ( $view === 'wipe' ) {
            self::render_wipe_confirm( $duesYear, $liveMode );
            echo '</div>';
            return;
        }
        if ( $view === 'email' ) {
            self::render_email_review( $duesYear, $liveMode );
            echo '</div>';
            return;
        }
        if ( $view === 'checks' ) {
            self::render_checks_view( $duesYear );
            echo '</div>';
            return;
        }
        if ( $view === 'update' ) {
            self::render_update_review( $duesYear );
            echo '</div>';
            return;
        }
        if ( $view === 'check' ) {
            self::render_check_review( $duesYear, $liveMode );
            echo '</div>';
            return;
        }
        if ( $view === 'nofirm' ) {
            self::render_nofirm_view( $duesYear, $liveMode );
            echo '</div>';
            return;
        }

        self::render_notice();
        self::render_gateway_notices();

        $rows   = MyNJILGA_Dues_Invoice_Table::get_by_year( $duesYear, [], $liveMode );

        // Classify every row once — the summary, the tabs and the rows all
        // read the same verdict.
        $views = [];
        foreach ( $rows as $row ) {
            $views[] = [ 'row' => $row, 'c' => self::classify( $row ) ];
        }

        $gateway   = MyNJILGA_Invoicing::gateway();
        $canCreate = $gateway->is_available() && empty( $gateway->readiness_errors() );

        $tally = self::tally( $views );

        self::render_header( $duesYear, $tally, $canCreate );
        // Always present once the header is — the header's own "Sync with
        // Stripe" button targets this form by id regardless of whether
        // the year has any rows yet.
        self::render_sync_form( $duesYear );

        // Online joins are paid before their row exists and are nobody's
        // annual invoice: a year with only those (people joining for next
        // year after the cutover) still hasn't had its batch generated.
        if ( count( $views ) === $tally['joins'] ) {
            if ( ! MyNJILGA_Invoicing::year_is_open( $duesYear, false, MyNJILGA_Year_Wipe::was_wiped( $duesYear, $liveMode ) ) ) {
                self::render_closed_year( $duesYear, $liveMode );
                echo '</div>';
                return;
            }
            self::render_empty_state( $duesYear, $tally['joins'] );
            self::render_nofirm_entry( $duesYear );
            echo '</div>';
            return;
        }

        self::render_summary( $tally, self::annual_totals( $views ) );

        MyNJILGA_Create_Progress::render( $duesYear, $liveMode, self::page_url( $duesYear ) );
        MyNJILGA_Email_Run::render( $duesYear, $liveMode, self::page_url( $duesYear ) );
        self::render_scheduled_send( $duesYear );

        self::render_workspace( $duesYear, $views, $canCreate, $liveMode );
        self::render_nofirm_entry( $duesYear );
        self::render_email_pick_form( $duesYear );
        self::render_downgrade_entry( $duesYear );
        self::render_wipe_entry( $duesYear, $liveMode );

        self::scripts();
        echo '</div>';
    }

    private static function selected_year(): int {
        $year = isset( $_GET['dues_year'] ) ? (int) $_GET['dues_year'] : 0;
        return ( $year >= 2000 && $year <= 2100 ) ? $year : MyNJILGA_Invoicing::default_dues_year();
    }

    // -------------------------------------------------------------------------
    // Header / summary
    // -------------------------------------------------------------------------

    /**
     * @param array<string,int> $t tally
     */
    private static function render_header( int $duesYear, array $t, bool $canCreate ): void {
        $ready       = $t['none'];
        $canBulk     = $canCreate && $ready > 0;
        $settingsUrl = MyNJILGA_Admin_Menu::url( MyNJILGA_Admin_Menu::SLUG_SETTINGS );

        echo '<div class="njilga-header">';
        echo '<div class="njilga-header-text">';
        echo '<h1 class="njilga-title">Generate Annual Dues Invoices</h1>';
        echo '<p class="njilga-subtitle">Each firm moves left to right: no invoice &rarr; invoice created &rarr; email sent &rarr; paid. Create invoices, email them, and watch the payments come in, all from here.</p>';
        echo '</div>';

        echo '<div class="njilga-header-actions">';
        self::render_year_form( $duesYear );
        printf(
            '<a class="njilga-btn njilga-btn-outline" href="%s">%s Manage Dues Rules</a>',
            esc_url( $settingsUrl ),
            self::icon( 'sliders' )
        );
        printf(
            '<button type="submit" form="%s" class="njilga-btn njilga-btn-outline" title="Check every created/sent invoice for this year against Stripe">%s Sync with Stripe</button>',
            esc_attr( self::SYNC_FORM_ID ),
            self::icon( 'refresh' )
        );
        printf(
            '<button type="submit" %s name="all" value="1" class="njilga-btn njilga-btn-primary"%s>%s Create Ready Invoices</button>',
            $canBulk ? 'form="' . esc_attr( self::FORM_ID ) . '"' : '',
            $canBulk ? '' : ' disabled',
            self::icon( 'file' )
        );
        echo '</div>';
        echo '</div>';

        echo '<p class="njilga-header-note">Dues are calculated from active member tags for the selected year.</p>';
    }

    private static function render_year_form( int $duesYear ): void {
        // Years with rows, plus the selected one and next year (the
        // default). Not the current year unless it already has rows: a
        // late batch for a year in progress (a "last call" in January) is
        // reachable because its rows put it in years(), while a year this
        // plugin never billed isn't offered at all — see year_is_open().
        $years = array_merge(
            MyNJILGA_Dues_Invoice_Table::years(),
            [ $duesYear, MyNJILGA_Invoicing::default_dues_year() ]
        );
        $years = array_values( array_unique( array_map( 'intval', $years ) ) );
        sort( $years );

        $options = '';
        foreach ( $years as $y ) {
            $options .= sprintf(
                '<option value="%d"%s>%d</option>',
                $y,
                $y === $duesYear ? ' selected' : '',
                $y
            );
        }

        printf(
            '<form method="get" action="%s" class="njilga-year">
                <input type="hidden" name="page" value="%s">
                <span class="njilga-year-label">%s Dues Year</span>
                <select name="dues_year" class="njilga-select" onchange="this.form.submit()">%s</select>
                <noscript><button type="submit" class="njilga-btn njilga-btn-outline njilga-btn-sm">Go</button></noscript>
             </form>',
            esc_url( admin_url( 'admin.php' ) ),
            esc_attr( MyNJILGA_Admin_Menu::SLUG_INVOICING ),
            self::icon( 'calendar' ),
            $options
        );
    }

    /**
     * @param array<string,int> $t tally
     * @param array<string,int> $totals status => cents
     */
    private static function render_summary( array $t, array $totals ): void {
        MyNJILGA_Admin_UI::stat_cards( [
            [ 'label' => 'No Invoice',      'value' => $t['none'],      'variant' => 'default', 'icon' => 'users' ],
            [ 'label' => 'Invoice Created', 'value' => $t['created'],   'variant' => 'info',    'icon' => 'file' ],
            [ 'label' => 'Email Sent',      'value' => $t['sent'],      'variant' => 'info',    'icon' => 'inbox' ],
            [ 'label' => 'Paid',            'value' => $t['paid'],      'variant' => 'success', 'icon' => 'check-circle' ],
            [ 'label' => 'Needs Attention', 'value' => $t['attention'], 'variant' => $t['attention'] > 0 ? 'warning' : 'default', 'icon' => 'alert' ],
        ] );

        $T           = MyNJILGA_Dues_Invoice_Table::class;
        $eligible    = $t['eligible'];
        $invoiced    = $t['invoiced'];
        $pct         = $eligible > 0 ? (int) round( ( $invoiced / $eligible ) * 100 ) : 0;
        $batchTotal  = (int) ( $totals[ $T::STATUS_DRAFT ] ?? 0 ) + (int) ( $totals[ $T::STATUS_APPROVED ] ?? 0 ) + (int) ( $totals[ $T::STATUS_CREATED ] ?? 0 ) + (int) ( $totals[ $T::STATUS_SENT ] ?? 0 ) + (int) ( $totals[ $T::STATUS_PAID ] ?? 0 ) + (int) ( $totals[ $T::STATUS_DOWNGRADED ] ?? 0 );
        $collected   = (int) ( $totals[ $T::STATUS_PAID ] ?? 0 );
        $outstanding = (int) ( $totals[ $T::STATUS_CREATED ] ?? 0 ) + (int) ( $totals[ $T::STATUS_SENT ] ?? 0 );

        echo '<div class="njilga-progress-wrap">';
        printf(
            '<div class="njilga-progress-top"><span class="njilga-progress-label">%d of %d eligible firms invoiced</span><span class="njilga-money-line">Batch %s · Collected %s · Outstanding %s</span></div>',
            $invoiced,
            $eligible,
            esc_html( MyNJILGA_Invoicing::money( $batchTotal ) ),
            esc_html( MyNJILGA_Invoicing::money( $collected ) ),
            esc_html( MyNJILGA_Invoicing::money( $outstanding ) )
        );
        printf( '<div class="njilga-progress"><div class="njilga-progress-bar" style="width:%d%%"></div></div>', $pct );
        echo '</div>';
    }

    // -------------------------------------------------------------------------
    // Workspace (the one table)
    // -------------------------------------------------------------------------

    /**
     * @param array<int,array{row:object,c:array<string,mixed>}> $views
     */
    private static function render_workspace( int $duesYear, array $views, bool $canCreate, bool $live ): void {
        $t = self::tally( $views );

        echo '<div class="njilga-card njilga-workspace">';

        // Card header + the pipeline, in the order a firm moves through it.
        echo '<div class="njilga-card-head"><h2 class="njilga-card-title">Law Firms</h2></div>';
        echo '<div class="njilga-tabs" role="tablist">';
        self::tab( 'all',       'All',             count( $views ) );
        self::tab( 'none',      'No Invoice',      $t['tabs']['none'] );
        self::tab( 'attention', 'Needs Attention', $t['tabs']['attention'] );
        self::tab( 'created',   'Invoice Created', $t['tabs']['created'] );
        self::tab( 'sent',      'Email Sent',      $t['tabs']['sent'] );
        self::tab( 'paid',      'Paid',            $t['tabs']['paid'] );
        echo '</div>';

        self::render_stage_notes( $duesYear, $views, $live );

        // Toolbar: search + status filter + refresh.
        echo '<div class="njilga-toolbar">';
        printf(
            '<div class="njilga-search">%s<input type="text" id="njilga-search" placeholder="Search law firms or people…" autocomplete="off"></div>',
            self::icon( 'search' )
        );
        // The options are built in the page's script from the tab being looked at (see buildStatusOptions()): each tab
        // is the preliminary filter, and this narrows within it. Only the labels and their order come from here.
        printf(
            '<select id="njilga-status" class="njilga-select" aria-label="Filter this tab by status" data-labels="%s"><option value="all">All statuses</option></select>',
            esc_attr( (string) wp_json_encode( self::status_labels() ) )
        );
        echo '<div class="njilga-toolbar-spacer"></div>';
        self::render_generate_form( $duesYear, 'Refresh Firms', 'outline' );
        echo '</div>';

        // The create form is EMPTY and sits outside the table: the
        // checkboxes, the bulk button and each row's Create button join it
        // through form="…". It must never wrap the table — each row's Void
        // and "Count toward" buttons are forms of their own, and a form
        // inside a form is dropped by the HTML parser, its fields
        // (action=…void, row_id, nonce) folding into this one. Clicking
        // Create then posted a Void for the first invoice in the table.
        printf(
            '<form id="%s" method="post" action="%s">
                <input type="hidden" name="action" value="%s">
                <input type="hidden" name="dues_year" value="%d">
                %s</form>',
            esc_attr( self::FORM_ID ),
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_CREATE ),
            $duesYear,
            wp_nonce_field( self::ACTION_CREATE, '_wpnonce', true, false )
        );

        echo '<div class="njilga-bulkbar" id="njilga-bulkbar" hidden>
                <label class="njilga-bulkbar-check"><input type="checkbox" id="njilga-all"> <span id="njilga-selcount">0</span> selected</label>
                <span class="njilga-bulkbar-sep"></span>
                <span class="njilga-bulkbar-total">Total <strong id="njilga-seltotal">$0.00</strong></span>
                <span class="njilga-bulkbar-actions">
                  <button type="button" class="njilga-btn njilga-btn-outline njilga-btn-sm" id="njilga-bulkemail" hidden>Generate Emails</button>
                  <button type="submit" form="' . esc_attr( self::FORM_ID ) . '" class="njilga-btn njilga-btn-primary njilga-btn-sm" id="njilga-bulkcreate" hidden>Create Invoices</button>
                </span>
              </div>';

        echo '<div class="njilga-tablewrap"><table class="njilga-table" id="njilga-table"><thead><tr>';
        echo '<th class="njilga-col-check"><input type="checkbox" id="njilga-all-head" aria-label="Select all ready firms"></th>';
        echo '<th>Law Firm</th>';
        echo '<th class="njilga-col-num">Members</th>';
        echo '<th class="njilga-col-num">Calculated Dues</th>';
        echo '<th>Invoice Status</th>';
        echo '<th>Validation</th>';
        echo '<th class="njilga-col-actions">Actions</th>';
        echo '<th class="njilga-col-expand"></th>';
        echo '</tr></thead><tbody>';

        foreach ( $views as $v ) {
            self::render_row( $v['row'], $v['c'], $canCreate );
        }

        echo '</tbody></table></div>';

        // Footer: showing count + rows-per-page + pager.
        echo '<div class="njilga-tablefoot">
                <div class="njilga-showing" id="njilga-showing"></div>
                <div class="njilga-pagectl">
                    <label class="njilga-per-label">Rows per page
                        <select id="njilga-per" class="njilga-select njilga-select-sm">
                            <option value="10">10</option>
                            <option value="25">25</option>
                            <option value="50">50</option>
                            <option value="100000">All</option>
                        </select>
                    </label>
                    <div class="njilga-pager" id="njilga-pager"></div>
                </div>
              </div>';

        echo '<div class="njilga-noresults" id="njilga-noresults" hidden>No firms match your filters.</div>';

        echo '</div>'; // .njilga-card
    }

    /**
     * What each stage is and what to do there — one note per tab, shown
     * with it (the script switches them). No Invoice also carries the
     * Launch Wizard's review checks for the batch as it stands, and a way
     * to the pre-flight checks.
     *
     * @param array<int,array{row:object,c:array<string,mixed>}> $views
     */
    private static function render_stage_notes( int $duesYear, array $views, bool $live ): void {
        $rows    = array_map( static function ( $v ) { return $v['row']; }, $views );
        $review  = MyNJILGA_Launch_Checks::review( $rows );
        $issues  = array_values( array_filter( MyNJILGA_Launch_Checks::review_checks( $review, $duesYear, '' ), static function ( $c ) {
            return in_array( (string) ( $c['status'] ?? '' ), [ MyNJILGA_Launch_Checks::FAIL, MyNJILGA_Launch_Checks::WARN ], true );
        } ) );
        $checks  = sprintf( '<a href="%s">Run the pre-flight checks</a>', esc_url( self::page_url( $duesYear, [ 'view' => 'checks' ] ) ) );

        $notes = [
            'none'      => 'Firms with no invoice yet. Tick the ones to bill (or Select all) and <strong>Create</strong>: that freezes each firm\'s roster and price and issues its invoice in Stripe, in the background. Nothing is emailed yet. ' . $checks . ' first if this is the start of the year.',
            'attention' => 'Firms that won\'t be invoiced, or need a decision, as they stand: no Owner on the firm, nothing to bill, an error from Stripe, or an invoice voided, written off or swept as unpaid. Fix the cause in FluentCRM, then <strong>Refresh Firms</strong>.',
            'created'   => 'Created in Stripe, not emailed yet. Tick firms (or Select all) and <strong>Generate emails</strong>: you\'ll read the exact email each firm gets, can send yourself a test, then send them all in the background.',
            'sent'      => 'Emailed and awaiting payment. Payments arrive from Stripe on their own. To remind a firm, tick it and <strong>Generate emails</strong>, then send it as a reminder.',
            'paid'      => 'Paid in full, including people who joined online.',
        ];

        foreach ( $notes as $tab => $html ) {
            printf( '<div class="njilga-stage-note" data-stage="%s" hidden><p>%s</p>', esc_attr( $tab ), wp_kses_post( $html ) );
            if ( $tab === 'none' && $issues ) {
                echo '<ul class="njilga-list">';
                foreach ( $issues as $c ) {
                    printf(
                        '<li>%s %s%s</li>',
                        MyNJILGA_Admin_UI::validation( (string) $c['title'], false ),
                        isset( $c['detail'] ) && $c['detail'] !== '' ? '<span class="njilga-dim">— ' . esc_html( (string) $c['detail'] ) . '</span>' : '',
                        ''
                    );
                }
                echo '</ul>';
            }
            echo '</div>';
        }
    }

    private static function tab( string $key, string $label, int $count ): void {
        printf(
            '<button type="button" class="njilga-tab%s" data-tab="%s" role="tab">%s <span class="njilga-tab-count">%d</span></button>',
            $key === 'all' ? ' active' : '',
            esc_attr( $key ),
            esc_html( $label ),
            $count
        );
    }

    /**
     * One firm row + its (hidden) invoice-preview row.
     *
     * @param array<string,mixed> $c classification
     */
    private static function render_row( object $row, array $c, bool $canCreate ): void {
        $snapshot   = MyNJILGA_Dues_Snapshot::decode( $row );
        $name       = MyNJILGA_Dues_Snapshot::company_name( $row );
        $members    = $snapshot['members'];
        $memberCnt  = count( $members );
        $billTo     = self::bill_to_label( $row );
        $createable = (bool) $c['createable'];
        $cents      = (int) $row->total_amount_cents;
        $rowId      = (int) $row->id;

        // A box wherever there's a bulk action: Create for a firm with no
        // invoice, Generate emails for one created (or emailed already).
        if ( $createable ) {
            $checkCell = sprintf( '<input type="checkbox" class="njilga-check" data-act="create" form="%s" name="row_ids[]" value="%d" data-cents="%d" aria-label="Select %s">', esc_attr( self::FORM_ID ), $rowId, $cents, esc_attr( $name ) );
        } elseif ( ! empty( $c['emailable'] ) ) {
            $checkCell = sprintf( '<input type="checkbox" class="njilga-check" data-act="email" value="%d" data-cents="%d" aria-label="Select %s">', $rowId, $cents, esc_attr( $name ) );
        } else {
            $checkCell = '';
        }

        // Firm name cell — name + badges + bill-to line.
        $badges     = self::row_badges( $row, $snapshot );
        $selfBilled = MyNJILGA_Individual_Invoicing::is_self_billed( $row );
        if ( $c['status'] === 'blocked' ) {
            $subline = '<span class="njilga-subline njilga-subline-warn">' . self::icon( 'alert' ) . ' No firm owner</span>';
        } elseif ( $selfBilled ) {
            // The row's name IS the person; the pill says there is no firm, and the line where it goes.
            $subline = '<span class="njilga-subline">Bills ' . esc_html( MyNJILGA_Dues_Snapshot::bill_to( $row )['email'] ) . '</span>';
        } elseif ( $billTo !== '—' ) {
            $subline = '<span class="njilga-subline">Bill to ' . self::bill_to_link( $row ) . '</span>';
        } else {
            $subline = '';
        }

        $duesCell = $cents > 0 ? esc_html( MyNJILGA_Invoicing::money( $cents ) ) : '<span class="njilga-dim">—</span>';

        echo '<tr class="njilga-row" data-id="' . $rowId . '" data-name="' . esc_attr( strtolower( $name ) ) . '" data-people="' . esc_attr( self::people_search_text( $snapshot ) ) . '" data-bucket="' . esc_attr( $c['bucket'] ) . '" data-status="' . esc_attr( $c['status'] ) . '" data-skey="' . esc_attr( self::status_key( $c ) ) . '" data-createable="' . ( $createable ? '1' : '0' ) . '" data-unemailed="' . ( MyNJILGA_Dues_Invoice_Table::is_unemailed( $row ) ? '1' : '0' ) . '" data-emailfailed="' . ( MyNJILGA_Dues_Invoice_Table::email_failed( $row ) ? '1' : '0' ) . '">';
        echo '<td class="njilga-col-check">' . $checkCell . '</td>';
        printf(
            '<td class="njilga-firmcell"><button type="button" class="njilga-firmname njilga-expand" data-id="%d"><span class="njilga-firm-label">%s</span>%s</button>%s%s</td>',
            $rowId,
            esc_html( $name ),
            $badges,
            $selfBilled
                ? MyNJILGA_Admin_UI::contact_icon_link( (int) $row->bill_to_contact_id, $name )
                : MyNJILGA_Admin_UI::company_icon_link( (int) $row->fluentcrm_company_id, $name ),
            $subline . '<span class="njilga-subline njilga-matchline" hidden></span>'
        );
        echo '<td class="njilga-col-num">' . ( $memberCnt > 0 ? (int) $memberCnt : '<span class="njilga-dim">0</span>' ) . '</td>';
        echo '<td class="njilga-col-num">' . $duesCell . '</td>';
        echo '<td>' . self::pill( $c['badge'][0], $c['badge'][1] ) . '</td>';
        echo '<td>' . self::validation_cell( $c['validation'][0], (bool) $c['validation'][1] ) . '</td>';
        echo '<td class="njilga-col-actions">' . self::row_actions( $row, $c, $canCreate ) . '</td>';
        printf( '<td class="njilga-col-expand"><button type="button" class="njilga-chevron njilga-expand" data-id="%d" aria-label="Toggle preview">%s</button></td>', $rowId, self::icon( 'chevron' ) );
        echo '</tr>';

        // Preview row.
        echo '<tr class="njilga-preview" data-for="' . $rowId . '" hidden><td colspan="8">';
        self::preview_card( $row, $snapshot, $c );
        echo '</td></tr>';
    }

    /**
     * Who is on this firm's invoice, as text the search box can match: every rostered member, the firm
     * owner and whoever it bills, each as "Name <email>", joined by "|". Kept in its original case so the
     * page can show the person who matched; the script lowercases to compare.
     *
     * @param array<string,mixed> $snapshot
     */
    private static function people_search_text( array $snapshot ): string {
        $people = [];
        $add    = static function ( $p ) use ( &$people ): void {
            if ( ! is_array( $p ) ) {
                return;
            }
            $name  = trim( (string) ( $p['name'] ?? '' ) );
            if ( $name === '' ) {
                $name = trim( (string) ( $p['first_name'] ?? '' ) . ' ' . (string) ( $p['last_name'] ?? '' ) );
            }
            $email = trim( (string) ( $p['email'] ?? '' ) );
            $label = trim( $name . ( $email !== '' ? ' <' . $email . '>' : '' ) );
            if ( $label !== '' ) {
                $people[ strtolower( $label ) ] = str_replace( '|', ' ', $label );
            }
        };
        foreach ( (array) ( $snapshot['members'] ?? [] ) as $m ) {
            $add( $m );
        }
        $add( $snapshot['owner'] ?? null );
        $add( $snapshot['bill_to'] ?? null );
        return implode( '|', $people );
    }

    /**
     * @param array<string,mixed> $c
     */
    private static function row_actions( object $row, array $c, bool $canCreate ): string {
        $rowId = (int) $row->id;
        $link  = (string) ( $row->hosted_invoice_url ?? '' );
        $pdf   = (string) ( $row->invoice_pdf_url ?? '' );

        switch ( $c['status'] ) {
            case 'ready':
            case 'error':
                $label = $c['status'] === 'error' ? 'Retry' : 'Create Invoice';
                return sprintf(
                    '<button type="submit" form="%s" name="single" value="%d" class="njilga-btn njilga-btn-primary njilga-btn-sm"%s>%s</button>',
                    esc_attr( self::FORM_ID ),
                    $rowId,
                    $canCreate ? '' : ' disabled title="Payment gateway is not ready"',
                    esc_html( $label )
                );

            case 'creating':
                return '<span class="njilga-dim njilga-inline-status">' . self::icon( 'refresh' ) . ' Creating…</span>';

            case 'created':
                return sprintf(
                    '<button type="button" class="njilga-btn njilga-btn-primary njilga-btn-sm" data-send="%d" title="Read the email, then send it">Email</button> %s %s %s %s %s %s %s',
                    $rowId,
                    self::view_link( $link ),
                    self::pdf_link( $pdf ),
                    self::copy_link_button( $row ),
                    self::check_button( $row ),
                    self::update_button( $row ),
                    self::void_button( $row ),
                    self::sync_button( $rowId )
                );

            case 'emailing':
                return sprintf(
                    '<span class="njilga-dim njilga-inline-status">%s Emailing…</span> %s %s %s',
                    self::icon( 'refresh' ),
                    self::view_link( $link ),
                    self::pdf_link( $pdf ),
                    self::copy_link_button( $row )
                );

            case 'scheduled':
                return sprintf(
                    '<span class="njilga-dim njilga-inline-status">%s Email scheduled</span> %s %s %s %s %s %s %s',
                    self::icon( 'calendar' ),
                    self::view_link( $link ),
                    self::pdf_link( $pdf ),
                    self::copy_link_button( $row ),
                    self::check_button( $row ),
                    self::update_button( $row ),
                    self::void_button( $row ),
                    self::sync_button( $rowId )
                );

            case 'sent':
                return sprintf(
                    '%s %s %s <button type="button" class="njilga-btn njilga-btn-ghost njilga-btn-sm" data-send="%d" title="Read the email, then send it again">Email again</button> %s %s %s %s',
                    self::view_link( $link ),
                    self::pdf_link( $pdf ),
                    self::copy_link_button( $row ),
                    $rowId,
                    self::check_button( $row ),
                    self::update_button( $row ),
                    self::void_button( $row ),
                    self::sync_button( $rowId )
                );

            case 'processing':
                return sprintf(
                    '<span class="njilga-dim njilga-inline-status">%s Processing (ACH)</span> %s %s %s %s %s',
                    self::icon( 'refresh' ),
                    self::view_link( $link ),
                    self::pdf_link( $pdf ),
                    self::copy_link_button( $row ),
                    self::void_button( $row ),
                    self::sync_button( $rowId )
                );

            case 'paid':
            case 'downgraded':
            case 'voided':
            case 'uncollectible':
                $move = MyNJILGA_Paid_Year_Move::offered( $row ) ? ' ' . self::move_paid_button( $row ) : '';
                $move .= self::receipt_button( $row );
                if ( $c['status'] === 'voided' && MyNJILGA_Invoice_Reissue::refusal( $row ) === '' ) {
                    $move .= ' ' . MyNJILGA_Admin_UI::action_form(
                        self::ACTION_REISSUE,
                        'Issue again',
                        [ 'row_id' => (int) $row->id, 'dues_year' => (int) $row->dues_year ],
                        'outline',
                        '',
                        sprintf( 'Issue this firm\'s %d invoice again? The voided invoice stays voided in Stripe. The firm goes back under No Invoice, ready to Refresh (re-price from today\'s roster) and Create.', (int) $row->dues_year ),
                        'sm'
                    );
                }
                if ( $link === '' ) {
                    return $move !== '' ? ltrim( $move ) : '<span class="njilga-dim">—</span>';
                }
                return sprintf(
                    '<a class="njilga-btn njilga-btn-outline njilga-btn-sm" href="%s" target="_blank" rel="noopener">View Invoice</a> %s %s%s',
                    esc_url( $link ),
                    self::pdf_link( $pdf ),
                    self::copy_link_button( $row ),
                    $move
                );

            case 'blocked':
                return sprintf(
                    '<a class="njilga-btn njilga-btn-outline njilga-btn-sm" href="%s">Review Members</a>',
                    esc_url( MyNJILGA_Admin_Menu::url( MyNJILGA_Admin_Menu::SLUG_COMPANIES ) )
                );

            default: // no-members / zero
                return '<span class="njilga-dim">—</span>';
        }
    }

    /** A small outline "View" link to the hosted Stripe invoice, or '' when there isn't one yet. */
    private static function view_link( string $url ): string {
        return $url !== ''
            ? sprintf( '<a class="njilga-btn njilga-btn-outline njilga-btn-sm" href="%s" target="_blank" rel="noopener">View</a>', esc_url( $url ) )
            : '';
    }

    /**
     * A small outline "Copy Link" button: one click puts the invoice's short
     * link (MyNJILGA_Invoice_Short_Link) on the clipboard, ready to paste
     * into an email or message. Hidden until the page script confirms it
     * can copy; '' when the invoice has no link yet.
     */
    private static function copy_link_button( object $row ): string {
        $url = MyNJILGA_Invoice_Short_Link::url( $row );
        return $url !== ''
            ? sprintf( '<button type="button" class="njilga-btn njilga-btn-outline njilga-btn-sm" data-copy-link="%s" title="Copy a short link to this Stripe invoice" aria-live="polite">Copy Link</button>', esc_attr( $url ) )
            : '';
    }

    /** A small outline "PDF" link to the invoice's PDF, or '' when there isn't one yet. */
    private static function pdf_link( string $url ): string {
        return $url !== ''
            ? sprintf( '<a class="njilga-btn njilga-btn-outline njilga-btn-sm" href="%s" target="_blank" rel="noopener">PDF</a>', esc_url( $url ) )
            : '';
    }

    /** A single POST + JS confirm() — voiding one invoice is a small enough blast radius not to need a full confirmation screen. */
    /** A paid invoice or online join from this year: count it toward the coming year instead. */
    private static function move_paid_button( object $row ): string {
        $to   = MyNJILGA_Invoicing::default_dues_year();
        $from = (int) $row->dues_year;
        $text = (string) $row->invoice_kind === MyNJILGA_Dues_Snapshot::KIND_JOIN
            ? sprintf( 'Count this online join toward %1$d dues instead of %2$d? Its members are tagged Dues Paid %1$d (keeping %2$d), and the %1$d invoices list them at $0 after the next Refresh Firms. Nothing changes in Stripe.', $to, $from )
            : sprintf( 'Count this paid %2$d invoice toward %1$d dues instead? It becomes the firm\'s %1$d invoice, already paid: the firm\'s %1$d preview is replaced, its members are tagged Dues Paid %1$d (keeping %2$d), and the firm is not billed again for %1$d. Nothing changes in Stripe — the Stripe invoice still reads %2$d.', $to, $from );
        return MyNJILGA_Admin_UI::action_form(
            self::ACTION_MOVE_JOIN,
            sprintf( 'Count toward %d', $to ),
            [ 'row_id' => (int) $row->id, 'dues_year' => $from ],
            'outline',
            '',
            $text,
            'sm'
        );
    }

    /** "Record check" — opens the review screen; nothing changes until it is confirmed there. '' where a check can't be recorded. */
    private static function check_button( object $row ): string {
        if ( MyNJILGA_Check_Payment::refusal( $row ) !== '' ) {
            return '';
        }
        return sprintf(
            '<a class="njilga-btn njilga-btn-outline njilga-btn-sm" href="%s" title="A check arrived for this invoice: record it, give everyone on it their paid status, and email the receipt">Record check</a>',
            esc_url( self::page_url( (int) $row->dues_year, [ 'view' => 'check', 'row' => (int) $row->id ] ) )
        );
    }

    /** "Email receipt" / "Resend receipt" on an invoice that was paid outside Stripe; '' otherwise. A single POST behind a confirm(). */
    private static function receipt_button( object $row ): string {
        $label = MyNJILGA_Check_Payment::receipt_action_label( $row );
        if ( $label === '' ) {
            return '';
        }
        $to = MyNJILGA_Dues_Snapshot::bill_to( $row )['email'];
        return ' ' . MyNJILGA_Admin_UI::action_form(
            self::ACTION_RECEIPT,
            $label,
            [ 'row_id' => (int) $row->id, 'dues_year' => (int) $row->dues_year ],
            'outline',
            '',
            sprintf( '%s a payment receipt for this invoice to %s?', $label === 'Email receipt' ? 'Email' : 'Email again', $to !== '' ? $to : 'the bill-to contact' ),
            'sm'
        );
    }

    private static function void_button( object $row ): string {
        return MyNJILGA_Admin_UI::action_form(
            self::ACTION_VOID,
            'Void',
            [ 'row_id' => (int) $row->id, 'dues_year' => (int) $row->dues_year ],
            'danger-outline',
            '',
            'Void this invoice? This cannot be undone — the firm will need a new invoice if they still owe dues.',
            'sm'
        );
    }

    /**
     * "Update & resend" — only where the invoice can be replaced (created or
     * emailed, unpaid, nothing clearing). Opens the review screen: nothing
     * changes until its confirm button is pressed.
     */
    private static function update_button( object $row ): string {
        if ( MyNJILGA_Invoice_Update::refusal( $row ) !== '' ) {
            return '';
        }
        $emailed = MyNJILGA_Invoice_Update::was_emailed( $row );
        return sprintf(
            '<a class="njilga-btn njilga-btn-outline njilga-btn-sm" href="%s" title="%s">%s</a>',
            esc_url( self::page_url( (int) $row->dues_year, [ 'view' => 'update', 'row' => (int) $row->id ] ) ),
            esc_attr( $emailed
                ? 'Re-price this firm from today\'s roster and resend an updated invoice that replaces this one — you review the change first'
                : 'Re-price this firm from today\'s roster and replace this invoice (it has not been emailed yet, so nothing is emailed now) — you review the change first' ),
            $emailed ? 'Update &amp; resend' : 'Update invoice'
        );
    }

    /**
     * The expandable "Invoice Preview" card — dues grouped by tier the way
     * the invoice will read, assessments listed, then the roster behind a
     * disclosure.
     *
     * @param array<string,mixed> $snapshot
     * @param array<string,mixed> $c
     */
    private static function preview_card( object $row, array $snapshot, array $c ): void {
        $name    = MyNJILGA_Dues_Snapshot::company_name( $row );
        $members = $snapshot['members'];
        $billTo  = self::bill_to_label( $row );

        $billed = 0;
        foreach ( $members as $m ) {
            if ( (int) ( $m['dues_cents'] ?? 0 ) + (int) ( $m['assessment_cents'] ?? 0 ) > 0 ) {
                $billed++;
            }
        }

        // Group dues by (category, rate); assessments by (label, rate).
        $duesGroups = [];
        $feeGroups  = [];
        $unbilled   = 0;
        foreach ( $members as $m ) {
            $dues = (int) ( $m['dues_cents'] ?? 0 );
            $fee  = (int) ( $m['assessment_cents'] ?? 0 );
            if ( $dues > 0 ) {
                $label = (string) ( $m['category_label'] ?: 'Membership' );
                if ( ! empty( $m['tier_label'] ) ) {
                    $label .= ' · ' . (string) $m['tier_label'];
                }
                $key = $label . '|' . $dues;
                $duesGroups[ $key ] = $duesGroups[ $key ] ?? [ 'label' => $label, 'rate' => $dues, 'count' => 0 ];
                $duesGroups[ $key ]['count']++;
            }
            if ( $fee > 0 ) {
                $label = (string) ( $m['assessment_label'] ?: 'Assessment' );
                if ( ! empty( $m['assessment_qualifier'] ) ) {
                    $label .= ' (' . (string) $m['assessment_qualifier'] . ')';
                }
                $key = $label . '|' . $fee;
                $feeGroups[ $key ] = $feeGroups[ $key ] ?? [ 'label' => $label, 'rate' => $fee, 'count' => 0 ];
                $feeGroups[ $key ]['count']++;
            }
            if ( $dues + $fee <= 0 ) {
                $unbilled++;
            }
        }

        echo '<div class="njilga-preview-card">';
        printf(
            '<div class="njilga-preview-head"><div><div class="njilga-preview-title">Invoice Preview — %s</div><div class="njilga-preview-sub">Bill to %s · %d billed member%s</div></div></div>',
            MyNJILGA_Admin_UI::company_link( (int) $row->fluentcrm_company_id, $name ),
            self::bill_to_link( $row ),
            $billed,
            $billed === 1 ? '' : 's'
        );

        // Notes / warnings from the snapshot.
        foreach ( (array) ( $snapshot['notes'] ?? [] ) as $n ) {
            printf( '<div class="njilga-preview-note">%s %s</div>', self::icon( 'alert' ), esc_html( (string) $n ) );
        }
        if ( ! empty( $row->last_error ) ) {
            printf( '<div class="njilga-preview-note njilga-preview-error">%s %s</div>', self::icon( 'alert' ), esc_html( (string) $row->last_error ) );
        }

        if ( empty( $duesGroups ) && empty( $feeGroups ) ) {
            echo '<p class="njilga-dim njilga-preview-empty">Nothing is billable on this roster for the selected year.</p>';
        } else {
            echo '<table class="njilga-preview-table"><thead><tr><th>Line</th><th class="njilga-col-num">Members</th><th class="njilga-col-num">Rate</th><th class="njilga-col-num">Subtotal</th></tr></thead><tbody>';
            foreach ( $duesGroups as $g ) {
                printf(
                    '<tr><td>%s</td><td class="njilga-col-num">%d</td><td class="njilga-col-num">%s</td><td class="njilga-col-num">%s</td></tr>',
                    esc_html( $g['label'] ),
                    (int) $g['count'],
                    esc_html( MyNJILGA_Invoicing::money( (int) $g['rate'] ) ),
                    esc_html( MyNJILGA_Invoicing::money( (int) $g['rate'] * (int) $g['count'] ) )
                );
            }
            foreach ( $feeGroups as $g ) {
                printf(
                    '<tr><td>%s</td><td class="njilga-col-num">%d</td><td class="njilga-col-num">%s</td><td class="njilga-col-num">%s</td></tr>',
                    esc_html( $g['label'] ),
                    (int) $g['count'],
                    esc_html( MyNJILGA_Invoicing::money( (int) $g['rate'] ) ),
                    esc_html( MyNJILGA_Invoicing::money( (int) $g['rate'] * (int) $g['count'] ) )
                );
            }
            printf(
                '<tr class="njilga-preview-total"><td colspan="3">Invoice Total</td><td class="njilga-col-num">%s</td></tr>',
                esc_html( MyNJILGA_Invoicing::money( (int) $row->total_amount_cents ) )
            );
            echo '</tbody></table>';
        }

        // Full roster behind a disclosure.
        if ( ! empty( $members ) ) {
            echo '<details class="njilga-roster"><summary>' . self::icon( 'users' ) . ' View member roster (' . count( $members ) . ')</summary>';
            echo '<table class="njilga-preview-table njilga-roster-table"><thead><tr><th>Member</th><th>Category</th><th class="njilga-col-num">Dues</th><th class="njilga-col-num">Assessment</th></tr></thead><tbody>';
            foreach ( $members as $m ) {
                if ( ! empty( $m['unbilled_reason'] ) ) {
                    printf(
                        '<tr class="njilga-roster-unbilled"><td>%s</td><td>%s</td><td colspan="2" class="njilga-dim">%s — not billed</td></tr>',
                        MyNJILGA_Admin_UI::contact_link( (int) ( $m['contact_id'] ?? 0 ), (string) ( $m['name'] ?? '' ) ),
                        esc_html( (string) ( $m['category_label'] ?: '—' ) ),
                        esc_html( ucfirst( (string) $m['unbilled_reason'] ) )
                    );
                    continue;
                }
                $duesCell = (int) ( $m['dues_cents'] ?? 0 ) > 0
                    ? esc_html( MyNJILGA_Invoicing::money( (int) $m['dues_cents'] ) )
                    : '<span class="njilga-dim">' . esc_html( $m['dues_note'] !== '' ? ucfirst( (string) $m['dues_note'] ) : '—' ) . '</span>';
                $feeCell = (int) ( $m['assessment_cents'] ?? 0 ) > 0
                    ? esc_html( MyNJILGA_Invoicing::money( (int) $m['assessment_cents'] ) )
                    : '<span class="njilga-dim">' . esc_html( (string) ( $m['assessment_note'] ?? '—' ) ) . '</span>';
                printf(
                    '<tr><td>%s</td><td>%s</td><td class="njilga-col-num">%s</td><td class="njilga-col-num">%s</td></tr>',
                    MyNJILGA_Admin_UI::contact_link( (int) ( $m['contact_id'] ?? 0 ), (string) ( $m['name'] ?? '' ) ),
                    esc_html( (string) ( $m['category_label'] ?: '—' ) ),
                    $duesCell,
                    $feeCell
                );
            }
            echo '</tbody></table></details>';
        }

        echo '</div>';
    }

    // -------------------------------------------------------------------------
    // Classification — one row → its bucket / badge / validation / action
    // -------------------------------------------------------------------------

    /**
     * @return array{bucket:string,status:string,badge:array{0:string,1:string},validation:array{0:string,1:bool},createable:bool}
     */
    /**
     * The status a row is filtered by: its own, except an online join — paid at Checkout, so it sits on the Paid tab
     * (or, unpaid, under Needs Attention) beside invoices but is not one, and the filter says which is which.
     *
     * @param array<string,mixed> $c classify()'s verdict
     */
    public static function status_key( array $c ): string {
        if ( ! empty( $c['join'] ) ) {
            return (string) $c['status'] === 'paid' ? 'paid-online' : 'join-pending';
        }
        return (string) $c['status'];
    }

    /**
     * Every status key and its words, in the order the filter lists them (the order a firm moves through the stages,
     * then the exceptions). The filter shows only those the current tab has.
     *
     * @return array<string,string>
     */
    public static function status_labels(): array {
        return [
            'ready'         => 'Ready',
            'creating'      => 'Creating…',
            'created'       => 'Invoice Created',
            'scheduled'     => 'Email scheduled',
            'emailing'      => 'Emailing…',
            'sent'          => 'Email Sent',
            'processing'    => 'Processing (ACH)',
            'paid'          => 'Paid',
            'paid-online'   => 'Paid online (join)',
            'blocked'       => 'Blocked',
            'no-members'    => 'No members',
            'zero'          => 'Nothing to bill',
            'error'         => 'Error',
            'downgraded'    => 'Downgraded',
            'voided'        => 'Voided',
            'uncollectible' => 'Uncollectible',
            'join-pending'  => 'Online join (not paid)',
        ];
    }

    private static function classify( object $row ): array {
        $T        = MyNJILGA_Dues_Invoice_Table::class;
        $status   = (string) $row->status;
        $hasError = ! empty( $row->last_error );

        // An online join (Applications → Online joins) was paid through
        // Checkout before its row was written: not a firm invoice, nothing
        // to create, send or void, so its own bucket, which the firm
        // counts and the progress bar leave out.
        if ( (string) ( $row->invoice_kind ?? '' ) === MyNJILGA_Dues_Snapshot::KIND_JOIN ) {
            $paid = $status === $T::STATUS_PAID;
            return array_merge( self::verdict(
                $paid ? 'paid' : 'attention',
                $paid ? 'paid' : 'join',
                [ $paid ? 'Paid online' : ucfirst( $status ), $paid ? 'success' : 'muted' ],
                $hasError ? [ (string) $row->last_error, false ] : [ 'Online join', true ],
                false
            ), [ 'join' => true ] );
        }

        switch ( $status ) {
            case $T::STATUS_EXCLUDED:
                $reason = (string) ( MyNJILGA_Dues_Snapshot::decode( $row )['exclusion_reason'] ?? MyNJILGA_Dues_Preview::EXCLUDED_NO_OWNER );
                if ( $reason === MyNJILGA_Dues_Preview::EXCLUDED_NO_MEMBERS ) {
                    return self::verdict( 'attention', 'no-members', [ 'No members', 'muted' ], [ 'No members', false ], false );
                }
                if ( $reason === MyNJILGA_Dues_Preview::EXCLUDED_ZERO_TOTAL ) {
                    return self::verdict( 'attention', 'zero', [ 'Nothing to bill', 'muted' ], [ '$0 this year', false ], false );
                }
                return self::verdict( 'attention', 'blocked', [ 'Blocked', 'warning' ], [ 'No firm owner', false ], false );

            case $T::STATUS_DRAFT:
            case $T::STATUS_APPROVED:
                if ( $hasError ) {
                    return self::verdict( 'attention', 'error', [ 'Error', 'destructive' ], [ (string) $row->last_error, false ], true );
                }
                // Only while a job can still plausibly have it: a chunk that was
                // killed leaves queued_at set for good, and the row must come
                // back as Ready (selectable) rather than "Creating…" forever.
                if ( $status === $T::STATUS_APPROVED && MyNJILGA_Invoice_Creator::is_actively_queued( (string) ( $row->queued_at ?? '' ), current_time( 'mysql' ) ) ) {
                    return self::verdict( 'none', 'creating', [ 'Creating…', 'info' ], [ 'Complete', true ], false );
                }
                return self::verdict( 'none', 'ready', [ 'Ready', 'success' ], [ 'Complete', true ], true );

            case $T::STATUS_CREATED:
            case $T::STATUS_SENT:
                // Waiting in a background email run (MyNJILGA_Email_Run): no
                // box, no Email button — it can't be picked again until done.
                if ( MyNJILGA_Invoice_Creator::is_actively_queued( (string) ( $row->queued_at ?? '' ), current_time( 'mysql' ) ) ) {
                    return self::verdict( $status === $T::STATUS_SENT ? 'sent' : 'created', 'emailing', [ 'Emailing…', 'info' ], [ 'In the email queue', true ], false );
                }
                // Waiting in an open scheduled send (MyNJILGA_Launch_Schedule):
                // no box either — the schedule emails it at its turn.
                $scheduled = $status === $T::STATUS_CREATED ? self::scheduled_ids( (int) $row->dues_year, ! empty( $row->livemode ) ) : [];
                if ( isset( $scheduled[ (int) $row->id ] ) ) {
                    return self::verdict( 'created', 'scheduled', [ 'Email scheduled', 'info' ], $hasError ? [ (string) $row->last_error, false ] : [ 'In a scheduled send', true ], false );
                }
                if ( $status === $T::STATUS_SENT ) {
                    $sentOn = substr( (string) ( $row->sent_at ?? '' ), 0, 10 );
                    $val    = $hasError ? [ (string) $row->last_error, false ] : [ 'Complete', true ];
                    return array_merge( self::verdict( 'sent', 'sent', [ $sentOn !== '' ? 'Emailed ' . $sentOn : 'Emailed', 'info' ], $val, false ), [ 'emailable' => self::emailable( $row ) ] );
                }
                $val = $hasError ? [ (string) $row->last_error, false ] : [ 'Complete', true ];
                return array_merge( self::verdict( 'created', 'created', [ 'Invoice Created', 'info' ], $val, false ), [ 'emailable' => self::emailable( $row ) ] );

            // ACH-in-flight (set only by the payment_intent.processing
            // webhook event, or the reconciler catching up to it) — not
            // yet settled, not an error either.
            case $T::STATUS_PROCESSING:
                // Amber, not blue, and it says what is actually happening:
                // money has been submitted but nothing has settled, and an
                // ACH debit can take days. The submit date is the thing
                // staff want ("is this stuck?"), so it rides in the pill.
                $submitted = substr( (string) ( $row->processing_at ?? '' ), 0, 10 );
                $pillLabel = $submitted !== '' ? 'ACH clearing since ' . $submitted : 'ACH clearing';
                $val       = $hasError ? [ (string) $row->last_error, false ] : [ 'Payment in progress (ACH)', true ];
                // Awaiting money either way: with the emails if it was emailed.
                return self::verdict( (string) ( $row->sent_at ?? '' ) !== '' ? 'sent' : 'created', 'processing', [ $pillLabel, 'warning' ], $val, false );

            case $T::STATUS_PAID:
                return self::verdict( 'paid', 'paid', [ 'Paid', 'success' ], [ 'Complete', true ], false );

            case $T::STATUS_DOWNGRADED:
                return self::verdict( 'attention', 'downgraded', [ 'Downgraded', 'destructive' ], [ 'Unpaid — swept', false ], false );

            // Terminal in Stripe — staff voided it, or it was written off.
            // Neither is retryable; both are things worth a look.
            case $T::STATUS_VOIDED:
                return self::verdict( 'attention', 'voided', [ 'Voided', 'muted' ], [ 'Voided — no longer collectible', false ], false );

            case $T::STATUS_UNCOLLECTIBLE:
                return self::verdict( 'attention', 'uncollectible', [ 'Uncollectible', 'destructive' ], [ 'Written off', false ], false );

            default:
                return self::verdict( 'attention', 'error', [ ucfirst( $status ), 'muted' ], [ '—', false ], false );
        }
    }

    /** Whether an invoice can go into "Generate emails": it has a payment link to send. */
    private static function emailable( object $row ): bool {
        return (string) ( $row->hosted_invoice_url ?? '' ) !== '';
    }

    /**
     * @param array{0:string,1:string} $badge
     * @param array{0:string,1:bool}   $validation
     * @return array<string,mixed>
     */
    private static function verdict( string $bucket, string $status, array $badge, array $validation, bool $createable ): array {
        return [
            'join'       => false,
            'emailable'  => false,
            'bucket'     => $bucket,
            'status'     => $status,
            'badge'      => $badge,
            'validation' => $validation,
            'createable' => $createable,
        ];
    }

    /**
     * Roll the classified rows up into the summary/tab numbers. Online
     * joins are only counted as 'joins': each is one person's payment
     * (every student join sits under company 0), so letting them in would
     * count them as invoiced firms — 100% invoiced before any annual
     * invoice exists.
     *
     * @param array<int,array{row:object,c:array<string,mixed>}> $views
     * @return array<string,int>
     */
    private static function tally( array $views ): array {
        $t = [
            'firms' => 0, 'none' => 0, 'created' => 0, 'sent' => 0, 'paid' => 0, 'attention' => 0,
            'eligible' => 0, 'invoiced' => 0, 'joins' => 0,
            // Rows per tab, joins included (they sit under Paid).
            'tabs' => [ 'none' => 0, 'attention' => 0, 'created' => 0, 'sent' => 0, 'paid' => 0 ],
        ];
        $invoicedStatuses = [
            MyNJILGA_Dues_Invoice_Table::STATUS_CREATED, MyNJILGA_Dues_Invoice_Table::STATUS_SENT, MyNJILGA_Dues_Invoice_Table::STATUS_PROCESSING,
            MyNJILGA_Dues_Invoice_Table::STATUS_PAID, MyNJILGA_Dues_Invoice_Table::STATUS_DOWNGRADED,
        ];

        $firms         = [];
        $eligibleFirms = [];
        $invoicedFirms = [];
        foreach ( $views as $v ) {
            $bucket = (string) $v['c']['bucket'];
            if ( isset( $t['tabs'][ $bucket ] ) ) {
                $t['tabs'][ $bucket ]++;
            }
            // Online joins are someone's own payment, not part of the batch:
            // counted on their tab, never in the firm figures.
            if ( ! empty( $v['c']['join'] ) ) {
                $t['joins']++;
                continue;
            }
            // An invoice filed under no firm is a member's own: each person counts once, not all as one "firm" 0.
            $companyId = (int) $v['row']->fluentcrm_company_id > 0 ? (int) $v['row']->fluentcrm_company_id : 'p' . (int) $v['row']->bill_to_contact_id;
            $firms[ $companyId ] = true;
            $t[ $bucket ] = (int) ( $t[ $bucket ] ?? 0 ) + 1;

            if ( $bucket === 'none' ) {
                $eligibleFirms[ $companyId ] = true;
            } elseif ( in_array( (string) $v['row']->status, $invoicedStatuses, true ) ) {
                $eligibleFirms[ $companyId ] = true;
                $invoicedFirms[ $companyId ] = true;
            }
        }

        $t['firms']    = count( $firms );
        $t['eligible'] = count( $eligibleFirms );
        $t['invoiced'] = count( $invoicedFirms );
        return $t;
    }

    /**
     * The batch's totals by status, in cents — the annual invoices only,
     * for the same reason tally() leaves online joins out: join money is
     * no part of the batch, and would read as Collected before a single
     * firm invoice had gone out.
     *
     * @param array<int,array{row:object,c:array<string,mixed>}> $views
     * @return array<string,int> status => sum(total_amount_cents)
     */
    private static function annual_totals( array $views ): array {
        $totals = [];
        foreach ( $views as $v ) {
            if ( ! empty( $v['c']['join'] ) ) {
                continue;
            }
            $status            = (string) $v['row']->status;
            $totals[ $status ] = (int) ( $totals[ $status ] ?? 0 ) + (int) $v['row']->total_amount_cents;
        }
        return $totals;
    }

    // -------------------------------------------------------------------------
    // Empty state
    // -------------------------------------------------------------------------

    /**
     * @param int $joins Online joins already paid for the year — not part of the batch, but worth saying.
     */
    private static function render_empty_state( int $duesYear, int $joins = 0 ): void {
        echo '<div class="njilga-card njilga-empty">';
        echo '<div class="njilga-empty-icon">' . self::icon( 'file' ) . '</div>';
        printf( '<h2 class="njilga-empty-title">No invoices generated for %d yet</h2>', $duesYear );
        printf(
            '<p class="njilga-empty-text">Generate this year\'s roster and pricing from FluentCRM Companies using the current <a href="%s">Dues &amp; Billing settings</a>. Safe to re-run at any time — firms already invoiced are never recomputed.</p>',
            esc_url( MyNJILGA_Admin_Menu::url( MyNJILGA_Admin_Menu::SLUG_SETTINGS ) )
        );
        if ( $joins > 0 ) {
            printf(
                '<p class="njilga-empty-text">Online joins already paid for %d: %d (see <a href="%s">Online joins</a>). The preview lists the people they cover at $0, so nobody is billed twice.</p>',
                $duesYear,
                $joins,
                esc_url( add_query_arg( 'tab', 'joins', MyNJILGA_Admin_Menu::url( MyNJILGA_Admin_Menu::SLUG_APPLICATIONS ) ) )
            );
        }
        self::render_generate_form( $duesYear, sprintf( 'Generate Preview for %d', $duesYear ), 'primary' );
        echo '</div>';
    }

    /**
     * A past year this plugin never billed: nothing to show and nothing
     * to generate — point at the year that is open instead.
     */
    private static function render_closed_year( int $duesYear, bool $live ): void {
        $next = MyNJILGA_Invoicing::default_dues_year();
        echo '<div class="njilga-card njilga-empty">';
        echo '<div class="njilga-empty-icon">' . self::icon( 'calendar' ) . '</div>';
        printf( '<h2 class="njilga-empty-title">No invoices for %d</h2>', $duesYear );
        printf(
            '<p class="njilga-empty-text">%s</p>',
            esc_html( MyNJILGA_Invoicing::closed_year_message( $duesYear, MyNJILGA_Year_Wipe::was_wiped( $duesYear, $live ) ) )
        );
        printf(
            '<a class="njilga-btn njilga-btn-primary njilga-btn-sm" href="%s">Go to %d invoicing</a>',
            esc_url( self::page_url( $next ) ),
            $next
        );
        echo '</div>';
    }

    private static function render_generate_form( int $duesYear, string $label, string $style ): void {
        printf(
            '<form method="post" action="%s" class="njilga-generate">
                <input type="hidden" name="action" value="%s">
                <input type="hidden" name="dues_year" value="%d">
                %s
                <button type="submit" class="njilga-btn njilga-btn-%s njilga-btn-sm">%s %s</button>
             </form>',
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_PREVIEW ),
            $duesYear,
            wp_nonce_field( self::ACTION_PREVIEW, '_wpnonce', true, false ),
            esc_attr( $style === 'primary' ? 'primary' : 'outline' ),
            self::icon( 'refresh' ),
            esc_html( $label )
        );
    }

    // -------------------------------------------------------------------------
    // Send (hidden form driven by the per-row Send buttons)
    // -------------------------------------------------------------------------

    /** The hidden form every "Email" button posts through: it opens the review screen for those invoices. */
    private static function render_email_pick_form( int $duesYear ): void {
        printf(
            '<form id="njilga-inv-emailpick" method="post" action="%s" hidden>
                <input type="hidden" name="action" value="%s">
                <input type="hidden" name="dues_year" value="%d">
                %s
                <span id="njilga-emailpick-ids"></span>
             </form>',
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_EMAIL_PICK ),
            $duesYear,
            wp_nonce_field( self::ACTION_EMAIL_PICK, '_wpnonce', true, false )
        );
    }

    // -------------------------------------------------------------------------
    // Generate emails — the review screen
    // -------------------------------------------------------------------------

    private static function email_batch_key( string $token ): string {
        return 'njilga_email_batch_' . get_current_user_id() . '_' . preg_replace( '/[^A-Za-z0-9]/', '', $token );
    }

    /** @return array{year:int,live:bool,ids:array<int,int>}|null */
    private static function email_batch( string $token ): ?array {
        if ( $token === '' ) {
            return null;
        }
        $b = get_transient( self::email_batch_key( $token ) );
        return is_array( $b ) && ! empty( $b['ids'] ) ? $b : null;
    }

    private static function email_review_url( int $duesYear, string $token, array $args = [] ): string {
        return self::page_url( $duesYear, array_merge( [ 'view' => 'email', 'batch' => $token ], $args ) );
    }

    /**
     * "Generate emails": the invoices staff picked, the exact email each
     * firm gets (the same compose() that sends it), a test to an address
     * of their choosing, who it goes to, and — once confirmed — the send,
     * queued in the background (MyNJILGA_Email_Run).
     */
    private static function render_email_review( int $duesYear, bool $live ): void {
        $token = isset( $_GET['batch'] ) ? sanitize_key( wp_unslash( (string) $_GET['batch'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $batch = self::email_batch( $token );

        printf( '<p class="njilga-back"><a href="%s">&larr; Back to %d invoicing</a></p>', esc_url( self::page_url( $duesYear ) ), $duesYear );
        printf( '<h1 class="njilga-title">Email the %d invoices</h1>', $duesYear );
        self::render_notice();

        if ( ! $batch || (int) $batch['year'] !== $duesYear || (bool) $batch['live'] !== $live ) {
            MyNJILGA_Admin_UI::callout( 'This selection has expired, or was made in the other Stripe mode. Go back, tick the invoices again, and click <strong>Generate Emails</strong>.', 'info' );
            return;
        }

        $rows = array_values( MyNJILGA_Dues_Invoice_Table::get_many( $batch['ids'] ) );
        usort( $rows, static function ( $a, $b ) { return strcasecmp( MyNJILGA_Dues_Snapshot::company_name( $a ), MyNJILGA_Dues_Snapshot::company_name( $b ) ); } );
        $sel = MyNJILGA_Email_Run::sort_selection( $rows, $duesYear, $live );
        // Invoices waiting in an open scheduled send are its to email:
        // left out here, so they can't go twice — every other one can
        // still be sent now.
        $sel = MyNJILGA_Email_Run::hold_back_scheduled( $sel, $live ? MyNJILGA_Launch_Schedule::waiting_ids( MyNJILGA_Launch_Schedule::get( $duesYear ), true ) : [] );

        // How an invoice that was ALREADY emailed goes out again: as a reminder (the default), or as the
        // invoice itself. One that has not been emailed yet always goes out as the invoice.
        $as = self::resend_as( isset( $_GET['as'] ) ? (string) wp_unslash( $_GET['as'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended

        // Emails that can't be built (no address for the bill-to) are found
        // now, not halfway through the send.
        $built   = [];
        $cantBuild = [];
        foreach ( array_merge( $sel['unsent'], $sel['sent'] ) as $row ) {
            $m = MyNJILGA_Invoice_Sender::compose( $row, false, null, ( (string) $row->status === MyNJILGA_Dues_Invoice_Table::STATUS_SENT && $as === 'reminder' ) ? MyNJILGA_Invoice_Sender::KIND_REMINDER : '' );
            if ( empty( $m['ok'] ) ) {
                $cantBuild[] = [ 'row' => $row, 'reason' => (string) ( $m['error'] ?? 'The email could not be built.' ) ];
            } else {
                $built[ (int) $row->id ] = $m;
            }
        }
        $unsent = array_values( array_filter( $sel['unsent'], static function ( $r ) use ( $built ) { return isset( $built[ (int) $r->id ] ); } ) );
        $resent = array_values( array_filter( $sel['sent'], static function ( $r ) use ( $built ) { return isset( $built[ (int) $r->id ] ); } ) );
        $refused = array_merge( $sel['refused'], $cantBuild );

        $cents = 0;
        foreach ( array_merge( $unsent, $resent ) as $r ) {
            $cents += (int) $r->total_amount_cents;
        }
        MyNJILGA_Admin_UI::stat_cards( [
            [ 'label' => 'Not emailed yet',       'value' => count( $unsent ),  'variant' => 'info',    'icon' => 'inbox', 'sub' => MyNJILGA_Invoicing::money( $cents ) . ' invoiced in all' ],
            [ 'label' => 'Already emailed',       'value' => count( $resent ),  'variant' => 'default', 'icon' => 'refresh', 'sub' => 'Sent again only if you tick it below' ],
            [ 'label' => 'Can\'t be emailed',     'value' => count( $refused ), 'variant' => $refused ? 'warning' : 'default', 'icon' => 'alert' ],
        ], 3 );

        if ( ! $built ) {
            MyNJILGA_Admin_UI::callout( 'None of these invoices can be emailed — see why below.', 'warning' );
            self::render_email_refused( $refused );
            return;
        }

        // 1. Read it.
        $pick = isset( $_GET['firm'] ) ? (int) $_GET['firm'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $ids  = array_keys( $built );
        $show = in_array( $pick, $ids, true ) ? $pick : (int) $ids[0];
        $showRow = null;
        foreach ( $rows as $r ) {
            if ( (int) $r->id === $show ) {
                $showRow = $r;
            }
        }

        MyNJILGA_Admin_UI::section( '1. Read the email', sprintf( 'Exactly what each firm receives — built by the code that sends it. Pick any firm to read theirs. To change the wording: <a href="%s">Settings → Invoice Email</a>.', esc_url( add_query_arg( 'tab', 'email', MyNJILGA_Admin_Menu::url( MyNJILGA_Admin_Menu::SLUG_SETTINGS ) ) ) ) );
        printf(
            '<form method="get" action="%s" class="njilga-inline-fields"><input type="hidden" name="page" value="%s"><input type="hidden" name="dues_year" value="%d"><input type="hidden" name="view" value="email"><input type="hidden" name="batch" value="%s"><div class="njilga-field"><label for="njilga-email-firm"><strong>Firm</strong></label><select id="njilga-email-firm" name="firm" onchange="this.form.submit()">',
            esc_url( admin_url( 'admin.php' ) ),
            esc_attr( MyNJILGA_Admin_Menu::SLUG_INVOICING ),
            $duesYear,
            esc_attr( $token )
        );
        foreach ( $rows as $r ) {
            if ( isset( $built[ (int) $r->id ] ) ) {
                printf( '<option value="%d"%s>%s</option>', (int) $r->id, (int) $r->id === $show ? ' selected' : '', esc_html( MyNJILGA_Dues_Snapshot::company_name( $r ) ) );
            }
        }
        echo '</select></div>';
        if ( $resent ) {
            printf(
                '<div class="njilga-field"><label for="njilga-email-as"><strong>Invoices already emailed go out as</strong></label><select id="njilga-email-as" name="as" onchange="this.form.submit()"><option value="reminder"%s>A reminder</option><option value="invoice"%s>The invoice again</option></select></div>',
                $as === 'reminder' ? ' selected' : '',
                $as === 'invoice' ? ' selected' : ''
            );
        }
        echo '<noscript><button type="submit" class="njilga-btn njilga-btn-outline">Show</button></noscript></form>';
        echo '<div class="njilga-card njilga-card-pad">';
        MyNJILGA_Page_Launch::render_message( $built[ $show ] );
        echo '</div>';

        // 2. Test it.
        $user = wp_get_current_user();
        MyNJILGA_Admin_UI::section( '2. Send yourself a test', 'The email above goes only to the address you enter — never to the firm, with no CC — marked TEST so it can\'t be mistaken for the real thing. Check it arrives, and isn\'t in spam.' );
        printf(
            '<form method="post" action="%s" class="njilga-inline-fields">
                <input type="hidden" name="action" value="%s"><input type="hidden" name="dues_year" value="%d"><input type="hidden" name="batch" value="%s"><input type="hidden" name="row_id" value="%d">%s
                <div class="njilga-field"><label for="njilga-email-test"><strong>Send the test to</strong></label><input type="email" id="njilga-email-test" name="to" value="%s" required></div>
                <button type="submit" class="njilga-btn njilga-btn-outline">Send me a test</button>
             </form>',
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_EMAIL_TEST ),
            $duesYear,
            esc_attr( $token ),
            $show,
            wp_nonce_field( self::ACTION_EMAIL_TEST, '_wpnonce', true, false ) . sprintf( '<input type="hidden" name="as" value="%s">', esc_attr( $as ) ),
            esc_attr( (string) $user->user_email )
        );

        // 3. Who it goes to.
        MyNJILGA_Admin_UI::section( '3. Who gets it', '', count( $unsent ) + count( $resent ) );
        echo '<div class="njilga-card njilga-table-boxed"><div class="njilga-tablewrap"><table class="njilga-table"><thead><tr><th>Firm</th><th>To</th><th>CC</th><th>Status</th><th class="njilga-col-num">Total</th></tr></thead><tbody>';
        foreach ( array_merge( $unsent, $resent ) as $r ) {
            $m  = $built[ (int) $r->id ];
            $cc = 0;
            foreach ( (array) $m['headers'] as $h ) {
                if ( stripos( $h, 'Cc:' ) === 0 ) {
                    $cc = count( array_filter( array_map( 'trim', explode( ',', substr( $h, 3 ) ) ) ) );
                }
            }
            $sentOn = substr( (string) ( $r->sent_at ?? '' ), 0, 10 );
            printf(
                '<tr><td>%s</td><td>%s<span class="njilga-subline">%s</span></td><td>%s</td><td>%s</td><td class="njilga-col-num">%s</td></tr>',
                MyNJILGA_Admin_UI::company_link( (int) $r->fluentcrm_company_id, MyNJILGA_Dues_Snapshot::company_name( $r ) ),
                MyNJILGA_Admin_UI::contact_link( (int) ( $m['bill_to']['contact_id'] ?? 0 ), (string) ( $m['bill_to']['name'] ?? '' ) ),
                esc_html( (string) $m['to'] ),
                $cc > 0 ? (int) $cc : MyNJILGA_Admin_UI::blank(),
                (string) $r->status === MyNJILGA_Dues_Invoice_Table::STATUS_SENT
                    ? self::pill( 'Emailed ' . $sentOn . ' — again only if ticked', 'muted' )
                    : self::pill( 'Not emailed yet', 'info' ),
                esc_html( MyNJILGA_Invoicing::money( (int) $r->total_amount_cents ) )
            );
        }
        echo '</tbody></table></div></div>';
        self::render_email_refused( $refused );

        // 4. Send now — or 5, on a schedule. (An open scheduled send no
        // longer blocks this: what it holds was taken out above.)
        if ( ! $live ) {
            MyNJILGA_Admin_UI::section( '4. Send' );
            MyNJILGA_Admin_UI::callout( '<strong>Sending to firms is switched off in Test mode</strong> — they would be emailed a test payment link. The preview and test above still work. Switch Stripe to Live (Settings → Payments) to send for real.', 'warning' );
            return;
        }
        MyNJILGA_Admin_UI::section( '4. Send now' );

        $defaultResend = ! $unsent && $resent;
        // Send emails exactly what this screen listed: the not-yet-emailed
        // ones, and — only if ticked — the ones it showed as emailed
        // already. Nothing left out above, and nothing whose status has
        // changed since, can slip in at Send.
        $idFields = '';
        foreach ( $unsent as $r ) {
            $idFields .= sprintf( '<input type="hidden" name="send_ids[]" value="%d">', (int) $r->id );
        }
        // Each "again" is tied to the emailed time this screen showed: if the
        // invoice is emailed again from elsewhere (another tab, another
        // person) before this Send, it is not sent a third time.
        foreach ( $resent as $r ) {
            $idFields .= sprintf( '<input type="hidden" name="resend_at[%d]" value="%s">', (int) $r->id, esc_attr( (string) ( $r->sent_at ?? '' ) ) );
        }
        $idFields .= sprintf( '<input type="hidden" name="resend_as" value="%s">', esc_attr( $as ) );
        printf(
            '<div class="njilga-card njilga-card-pad"><form method="post" action="%s" class="njilga-confirm-form">
                <input type="hidden" name="action" value="%s"><input type="hidden" name="dues_year" value="%d"><input type="hidden" name="batch" value="%s">%s%s
                %s
                <label class="njilga-ack"><input type="checkbox" name="confirm" value="1" required> I have read the email (and sent myself a test). Email these firms now.</label>
                <div class="njilga-confirm-actions"><button type="submit" class="njilga-btn njilga-btn-primary" id="njilga-email-go" data-unsent="%d" data-resent="%d">%s <span>Email %d firm%s</span></button> <a class="njilga-btn njilga-btn-outline" href="%s">Cancel</a></div>
                <p class="njilga-help">They go out in the background, %d at a time, one after another, and this page shows their progress — you can leave it while they send. An invoice paid or changed before its turn is skipped, and none is emailed twice. To spread them out over hours or days instead, schedule them below.</p>
             </form></div>',
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_EMAIL_SEND ),
            $duesYear,
            esc_attr( $token ),
            wp_nonce_field( self::ACTION_EMAIL_SEND, '_wpnonce', true, false ),
            $idFields,
            $resent
                ? sprintf( '<p><label class="njilga-check-label"><input type="checkbox" name="resend" value="1"%s> Also email the %d invoice%s already emailed, again — as %s</label></p>', $defaultResend ? ' checked' : '', count( $resent ), count( $resent ) === 1 ? '' : 's', $as === 'reminder' ? 'a reminder' : 'the invoice again' )
                : '',
            count( $unsent ),
            count( $resent ),
            self::icon( 'inbox' ),
            count( $unsent ) + ( $defaultResend ? count( $resent ) : 0 ),
            ( count( $unsent ) + ( $defaultResend ? count( $resent ) : 0 ) ) === 1 ? '' : 's',
            esc_url( self::page_url( $duesYear ) ),
            MyNJILGA_Email_Run::CHUNK
        );
        // The button says how many go; ticking "again" changes that. Sending
        // once only: a second click while the first posts does nothing.
        echo <<<'JS'
<script>
(function(){
  var go=document.getElementById('njilga-email-go'); if(!go) return;
  var form=go.form, again=form.querySelector('input[name="resend"]'), label=go.querySelector('span');
  function sync(){ var n=parseInt(go.dataset.unsent,10)+((again&&again.checked)?parseInt(go.dataset.resent,10):0); label.textContent='Email '+n+' firm'+(n===1?'':'s'); }
  if(again) again.addEventListener('change',sync);
  var busy=false;
  form.addEventListener('submit',function(e){ if(busy){ e.preventDefault(); return; } busy=true; go.classList.add('njilga-busy'); label.textContent='Queuing…'; });
})();
</script>
JS;

        self::render_email_schedule( $duesYear, $token, $show, $unsent, $resent, $as );
    }

    /**
     * 5. Or schedule them: the review screen's not-yet-emailed invoices,
     * sent by MyNJILGA_Launch_Schedule — from a start time, in batches of
     * a chosen size a chosen number of minutes apart, optionally only on
     * weekdays and within set hours. The timing is previewed (a GET, so
     * nothing is scheduled by it) before the confirm form appears, and the
     * confirm form carries exactly the invoices this screen listed.
     *
     * @param array<int,object> $unsent
     * @param array<int,object> $resent
     */
    private static function render_email_schedule( int $duesYear, string $token, int $show, array $unsent, array $resent, string $as = 'reminder' ): void {
        echo '<div id="njilga-schedule">';
        MyNJILGA_Admin_UI::section( '5. Or schedule them for later', 'Start at a time you choose and send in paced batches, so firms (and your inbox) aren\'t hit all at once. You can pause, resume or cancel it at any time, and nothing is emailed twice.' );

        if ( ! $unsent ) {
            MyNJILGA_Admin_UI::callout( 'Every invoice here has been emailed already. A schedule only sends invoices not emailed yet — use Send now above to email them again.', 'info' );
            echo '</div>';
            return;
        }
        $blocker = self::schedule_blocker();
        if ( $blocker !== '' ) {
            MyNJILGA_Admin_UI::callout( $blocker, 'info' );
            echo '</div>';
            return;
        }

        $tz     = self::tz();
        $timing = isset( $_GET['timing'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $g      = static function ( string $k, string $d ): string { return isset( $_GET[ $k ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ $k ] ) ) : $d; }; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        $in     = [
            'start'         => $g( 'start', MyNJILGA_Page_Launch::default_start( time(), $tz ) ),
            'batch_size'    => $g( 'batch_size', '25' ),
            'interval_min'  => $g( 'interval_min', '15' ),
            'weekdays_only' => $timing ? ( isset( $_GET['weekdays_only'] ) ? '1' : '' ) : '1', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            'window'        => $timing ? ( isset( $_GET['window'] ) ? '1' : '' ) : '1', // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            'window_start'  => $g( 'window_start', '9' ),
            'window_end'    => $g( 'window_end', '17' ),
        ];

        // The timing — a GET back to this screen, so previewing it schedules nothing.
        echo '<div class="njilga-card njilga-card-pad">';
        printf(
            '<form method="get" action="%s"><input type="hidden" name="page" value="%s"><input type="hidden" name="dues_year" value="%d"><input type="hidden" name="view" value="email"><input type="hidden" name="batch" value="%s"><input type="hidden" name="firm" value="%d"><input type="hidden" name="as" value="%s"><input type="hidden" name="timing" value="1">',
            esc_url( admin_url( 'admin.php' ) . '#njilga-schedule' ),
            esc_attr( MyNJILGA_Admin_Menu::SLUG_INVOICING ),
            $duesYear,
            esc_attr( $token ),
            $show,
            esc_attr( $as )
        );
        echo '<div class="njilga-inline-fields">';
        printf( '<div class="njilga-field"><label for="njilga-sched-start"><strong>Start</strong> (site time, %s)</label><input type="datetime-local" id="njilga-sched-start" name="start" value="%s" required></div>', esc_html( $tz->getName() ), esc_attr( $in['start'] ) );
        printf( '<div class="njilga-field"><label for="njilga-sched-batch"><strong>Emails per batch</strong></label><input type="number" id="njilga-sched-batch" name="batch_size" min="%d" max="%d" value="%s" class="njilga-input-sm"></div>', MyNJILGA_Launch_Schedule::MIN_BATCH, MyNJILGA_Launch_Schedule::MAX_BATCH, esc_attr( $in['batch_size'] ) );
        printf( '<div class="njilga-field"><label for="njilga-sched-int"><strong>Minutes between batches</strong></label><input type="number" id="njilga-sched-int" name="interval_min" min="%d" max="%d" value="%s" class="njilga-input-sm"></div>', MyNJILGA_Launch_Schedule::MIN_INTERVAL, MyNJILGA_Launch_Schedule::MAX_INTERVAL, esc_attr( $in['interval_min'] ) );
        echo '</div>';
        printf( '<p><label class="njilga-check-label"><input type="checkbox" name="weekdays_only" value="1"%s> Weekdays only (Monday–Friday)</label></p>', $in['weekdays_only'] !== '' ? ' checked' : '' );
        printf(
            '<p><label class="njilga-check-label"><input type="checkbox" name="window" value="1"%s> Only send between <input type="number" name="window_start" min="0" max="23" value="%s" class="njilga-input-sm" aria-label="From hour"> and <input type="number" name="window_end" min="1" max="24" value="%s" class="njilga-input-sm" aria-label="To hour"> o\'clock (24-hour, site time)</label></p>',
            $in['window'] !== '' ? ' checked' : '',
            esc_attr( $in['window_start'] ),
            esc_attr( $in['window_end'] )
        );
        echo '<div class="njilga-actions"><button type="submit" class="njilga-btn njilga-btn-outline">Preview the timing</button></div></form></div>';

        if ( $resent ) {
            MyNJILGA_Admin_UI::callout( sprintf( 'The %d invoice%s already emailed %s not part of a schedule — a schedule only sends invoices not emailed yet. To email %s again, use Send now above.', count( $resent ), count( $resent ) === 1 ? '' : 's', count( $resent ) === 1 ? 'is' : 'are', count( $resent ) === 1 ? 'it' : 'them' ), 'info' );
        }
        if ( ! $timing ) {
            MyNJILGA_Admin_UI::callout( 'Choose the timing and click <strong>Preview the timing</strong>. You\'ll see when the first and last batch go out before anything is scheduled.', 'info' );
            echo '</div>';
            return;
        }
        $norm = MyNJILGA_Launch_Schedule::normalize_options( $in, time(), $tz );
        if ( ! $norm['ok'] ) {
            MyNJILGA_Admin_UI::callout( '<strong>That timing can\'t be used:</strong> ' . esc_html( $norm['error'] ), 'error' );
            echo '</div>';
            return;
        }
        $n   = count( $unsent );
        $est = MyNJILGA_Launch_Schedule::estimate( $n, $norm['options'], $tz );
        MyNJILGA_Admin_UI::callout(
            sprintf(
                '<strong>%d email%s in %d batch%s.</strong> First batch: <strong>%s</strong>. Last batch: about <strong>%s</strong>.',
                $n, $n === 1 ? '' : 's',
                (int) $est['batches'], (int) $est['batches'] === 1 ? '' : 'es',
                esc_html( MyNJILGA_Page_Launch::fmt_time( (int) $est['first_ts'], $tz ) ),
                esc_html( MyNJILGA_Page_Launch::fmt_time( (int) $est['last_ts'], $tz ) )
            ),
            'success'
        );

        $fields = '';
        foreach ( $in as $k => $v ) {
            $fields .= sprintf( '<input type="hidden" name="%s" value="%s">', esc_attr( $k ), esc_attr( $v ) );
        }
        foreach ( $unsent as $r ) {
            $fields .= sprintf( '<input type="hidden" name="send_ids[]" value="%d">', (int) $r->id );
        }
        $fields .= sprintf( '<input type="hidden" name="as" value="%s">', esc_attr( $as ) );
        printf(
            '<div class="njilga-card njilga-card-pad"><form method="post" action="%s" class="njilga-confirm-form">
                <input type="hidden" name="action" value="%s"><input type="hidden" name="dues_year" value="%d"><input type="hidden" name="batch" value="%s">%s%s
                <label class="njilga-ack"><input type="checkbox" name="confirm" value="1" required> I have read the email (and sent myself a test). Email these %d firm%s on this schedule.</label>
                <div class="njilga-confirm-actions"><button type="submit" class="njilga-btn njilga-btn-primary" id="njilga-schedule-go">%s <span>Schedule %d email%s</span></button> <a class="njilga-btn njilga-btn-outline" href="%s">Cancel</a></div>
                <p class="njilga-help">Each batch sends one email at a time, re-checking every invoice first: one emailed, paid or voided before its turn is skipped. The schedule\'s progress shows at the top of the Invoicing page, where you can pause or cancel it; you\'ll be emailed when it finishes or if it stops.</p>
             </form></div>',
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_EMAIL_SCHEDULE ),
            $duesYear,
            esc_attr( $token ),
            wp_nonce_field( self::ACTION_EMAIL_SCHEDULE, '_wpnonce', true, false ),
            $fields,
            $n, $n === 1 ? '' : 's',
            self::icon( 'calendar' ),
            $n, $n === 1 ? '' : 's',
            esc_url( self::page_url( $duesYear ) )
        );
        // Scheduling once only: a second click while the first posts does nothing.
        echo <<<'JS'
<script>
(function(){
  var go=document.getElementById('njilga-schedule-go'); if(!go) return;
  var busy=false, label=go.querySelector('span');
  go.form.addEventListener('submit',function(e){ if(busy){ e.preventDefault(); return; } busy=true; go.classList.add('njilga-busy'); label.textContent='Scheduling…'; });
})();
</script>
JS;
        echo '</div>';
    }

    /**
     * Why a scheduled send can't be set up right now ('' when it can) —
     * HTML, for a callout. Only one scheduled send can be open at a time.
     */
    private static function schedule_blocker(): string {
        if ( ! function_exists( 'as_schedule_single_action' ) ) {
            return '<strong>Scheduling needs Action Scheduler</strong> (it comes with FluentCRM) and it isn\'t available. Use Send now instead.';
        }
        $gateway = MyNJILGA_Invoicing::gateway();
        $errors  = $gateway->is_available() ? (array) $gateway->readiness_errors() : [ $gateway->name() . ' is not active.' ];
        if ( $errors ) {
            return '<strong>Stripe isn\'t ready</strong>, so nothing can be scheduled: ' . esc_html( (string) reset( $errors ) );
        }
        if ( MyNJILGA_Invoice_Creator::has_pending_jobs() ) {
            return '<strong>Invoices are still being created in the background.</strong> Scheduling opens once they finish — reload this page in a moment.';
        }
        $open = MyNJILGA_Launch_Schedule::open_record();
        if ( $open ) {
            return sprintf( '<strong>A scheduled send for %d is still %s.</strong> Only one can be open at a time — let it finish, or cancel it, before scheduling another. Send now above still works for these firms.', (int) $open['year'], esc_html( (string) $open['status'] ) );
        }
        return '';
    }

    private static function tz(): \DateTimeZone {
        return function_exists( 'wp_timezone' ) ? wp_timezone() : new \DateTimeZone( 'UTC' );
    }

    /**
     * The year's scheduled send, at the top of the page: its progress and
     * its Pause / Resume / Cancel / Send-the-next-batch buttons — while it
     * is open, and for a few days after it finishes.
     */
    private static function render_scheduled_send( int $duesYear ): void {
        $rec = MyNJILGA_Launch_Schedule::get( $duesYear );
        if ( ! $rec || MyNJILGA_Launch_Schedule::is_dismissed( $rec ) ) {
            return;
        }
        $status   = (string) ( $rec['status'] ?? '' );
        $finished = (int) ( $rec['finished_ts'] ?? ( $rec['last_run_ts'] ?? 0 ) );
        $recent   = $status === MyNJILGA_Launch_Schedule::ST_COMPLETE && $finished > 0 && time() - $finished < 3 * DAY_IN_SECONDS;
        if ( ! MyNJILGA_Launch_Schedule::is_open( $status ) && ! $recent ) {
            return;
        }
        MyNJILGA_Page_Launch::render_schedule_status( $duesYear, $rec, self::tz(), 'invoicing' );
    }

    /**
     * The invoices of $year (in this mode) an open scheduled send will
     * still email — id => true, read once per request.
     *
     * @return array<int,true>
     */
    private static function scheduled_ids( int $year, bool $live ): array {
        static $cache = [];
        $key = $year . ( $live ? 'L' : 'T' );
        if ( ! isset( $cache[ $key ] ) ) {
            $cache[ $key ] = MyNJILGA_Launch_Schedule::waiting_ids( MyNJILGA_Launch_Schedule::get( $year ), $live );
        }
        return $cache[ $key ];
    }

    /** @param array<int,array{row:object,reason:string}> $refused */
    private static function render_email_refused( array $refused ): void {
        if ( ! $refused ) {
            return;
        }
        MyNJILGA_Admin_UI::section( 'Left out', 'Not emailed — fix the cause, then generate the emails for these again.', count( $refused ) );
        echo '<div class="njilga-card njilga-table-boxed"><div class="njilga-tablewrap"><table class="njilga-table"><thead><tr><th>Firm</th><th>Why</th></tr></thead><tbody>';
        foreach ( $refused as $x ) {
            printf(
                '<tr><td>%s</td><td>%s</td></tr>',
                MyNJILGA_Admin_UI::company_link( (int) $x['row']->fluentcrm_company_id, MyNJILGA_Dues_Snapshot::company_name( $x['row'] ) ),
                esc_html( $x['reason'] )
            );
        }
        echo '</tbody></table></div></div>';
    }

    /**
     * Resend Updated Invoice — the review. Shows what changed in the firm's
     * roster since the invoice went out, the email the firm will get, and
     * exactly what confirming does. Nothing is changed by looking; the
     * confirm button posts a fingerprint of what is shown, and the action
     * refuses if the firm's data moved after this page was drawn.
     */
    private static function render_update_review( int $duesYear ): void {
        $rowId = isset( $_GET['row'] ) ? (int) $_GET['row'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        printf( '<p class="njilga-back"><a href="%s">&larr; Back to %d invoicing</a></p>', esc_url( self::page_url( $duesYear ) ), $duesYear );
        echo '<h1 class="njilga-title">Resend Updated Invoice</h1>';

        $rev = MyNJILGA_Invoice_Update::review( $rowId );
        if ( ! $rev['ok'] ) {
            MyNJILGA_Admin_UI::callout( esc_html( $rev['error'] ), 'warning' );
            return;
        }

        $row   = $rev['row'];
        $diff  = $rev['diff'];
        $email = $rev['email'];
        $plan  = $rev['plan'];
        $firm  = MyNJILGA_Dues_Snapshot::company_name( $row );
        $why   = [
            'test'   => 'Stripe is in Test mode, and nothing is emailed to firms in Test mode',
            'unsent' => 'it has not been emailed to the firm yet, so it goes out when you email it, or with its scheduled send',
        ][ $plan['why_not'] ] ?? '';
        $old   = (string) ( $row->gateway_invoice_number ?? '' );
        $money = static function ( int $c ): string { return MyNJILGA_Invoicing::money( $c ); };

        printf(
            '<p class="njilga-subtitle"><strong>%s</strong> &mdash; the %d invoice%s as it %s, against today\'s roster and prices. Changed something in the CRM since you opened this? <a href="%s">Regenerate update</a> to rebuild it from the current roster.</p>',
            esc_html( $firm ),
            (int) $row->dues_year,
            $old !== '' ? ' ' . esc_html( $old ) : '',
            $plan['was_emailed'] ? 'went out' : 'stands',
            esc_url( self::page_url( $duesYear, [ 'view' => 'update', 'row' => (int) $row->id ] ) )
        );

        MyNJILGA_Admin_UI::stat_cards( [
            [ 'label' => $plan['was_emailed'] ? 'Invoice as sent' : 'Invoice as created', 'value' => $money( $diff['old_total'] ), 'variant' => 'default', 'icon' => 'file' ],
            [ 'label' => 'Updated invoice',   'value' => $money( $diff['new_total'] ), 'variant' => 'info',    'icon' => 'refresh' ],
            [ 'label' => 'Difference',        'value' => ( $diff['new_total'] >= $diff['old_total'] ? '+' : '-' ) . $money( abs( $diff['new_total'] - $diff['old_total'] ) ), 'variant' => 'default', 'icon' => 'inbox' ],
        ], 3 );

        // 1. What changed.
        MyNJILGA_Admin_UI::section( '1. What changed', 'Only the differences are listed. Everything else on the invoice stays as it was.' );
        if ( $diff['firm']['changed'] ) {
            MyNJILGA_Admin_UI::callout( sprintf( 'The firm\'s name changed: <strong>%s</strong> &rarr; <strong>%s</strong>.', esc_html( $diff['firm']['old'] ), esc_html( $diff['firm']['new'] ) ), 'info' );
        }
        if ( $diff['bill_to']['changed'] ) {
            MyNJILGA_Admin_UI::callout( sprintf( 'The invoice will go to a different person: <strong>%s</strong> &rarr; <strong>%s</strong>.', esc_html( $diff['bill_to']['old'] ), esc_html( $diff['bill_to']['new'] ) ), 'info' );
        }
        if ( ! empty( $rev['readdressed'] ) ) {
            MyNJILGA_Admin_UI::callout( 'The firm\'s contact has changed, so the updated invoice goes on <strong>a new row</strong> for them. The old invoice stays on its own row, <strong>voided</strong>, as a record. The new contact has not seen the old invoice; the email says it replaces it.', 'info' );
        }
        if ( $diff['changes'] ) {
            echo '<div class="njilga-card njilga-table-boxed"><div class="njilga-tablewrap"><table class="njilga-table">';
            echo '<thead><tr><th>Member</th><th></th><th>Was</th><th>Now</th><th class="njilga-col-num">Amount</th></tr></thead><tbody>';
            $kinds = [ 'added' => [ 'Added', 'success' ], 'removed' => [ 'Removed', 'destructive' ], 'changed' => [ 'Changed', 'info' ] ];
            foreach ( $diff['changes'] as $c ) {
                [ $kindLabel, $kindVariant ] = $kinds[ $c['kind'] ] ?? [ ucfirst( $c['kind'] ), 'muted' ];
                $renamed = $c['kind'] === 'changed' && $c['old_name'] !== '' && $c['old_name'] !== $c['name'];
                printf(
                    '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td class="njilga-col-num">%s</td></tr>',
                    esc_html( $c['name'] ) . ( $renamed ? ' <span class="njilga-dim">(was ' . esc_html( $c['old_name'] ) . ')</span>' : '' ),
                    self::pill( $kindLabel, $kindVariant ),
                    $c['old_label'] !== '' ? esc_html( $c['old_label'] ) : '<span class="njilga-dim">&mdash;</span>',
                    $c['new_label'] !== '' ? esc_html( $c['new_label'] ) : '<span class="njilga-dim">&mdash;</span>',
                    $c['kind'] === 'changed' && $c['old_cents'] !== $c['new_cents']
                        ? esc_html( $money( $c['old_cents'] ) . ' → ' . $money( $c['new_cents'] ) )
                        : esc_html( $money( $c['kind'] === 'removed' ? $c['old_cents'] : $c['new_cents'] ) )
                );
            }
            printf( '<tr><td><strong>Invoice total</strong></td><td></td><td></td><td></td><td class="njilga-col-num"><strong>%s</strong></td></tr>', esc_html( $money( $diff['old_total'] ) . ' → ' . $money( $diff['new_total'] ) ) );
            echo '</tbody></table></div></div>';
        } elseif ( ! $diff['firm']['changed'] && ! $diff['bill_to']['changed'] ) {
            MyNJILGA_Admin_UI::callout( sprintf( 'The members and their lines are the same; the invoice total moves from %s to %s.', esc_html( $money( $diff['old_total'] ) ), esc_html( $money( $diff['new_total'] ) ) ), 'info' );
        }

        // 2. The email.
        MyNJILGA_Admin_UI::section(
            $plan['will_email'] ? '2. The email the firm will get' : '2. The email the firm will get when the invoice is emailed',
            $plan['will_email']
                ? 'Built by the code that sends it, with a placeholder where the payment link will be. It says the invoice is an update and which invoice it replaces.'
                : 'Nothing is emailed now: ' . $why . '. This is what the firm will get when it is emailed, built by the code that sends it, with a placeholder where the payment link will be.'
        );
        echo '<div class="njilga-card njilga-card-pad">';
        MyNJILGA_Page_Launch::render_message( $email );
        echo '</div>';

        // 3. What confirming does.
        MyNJILGA_Admin_UI::section( '3. When you confirm' );
        $to = (string) ( $email['to'] ?? '' );
        echo '<div class="njilga-card njilga-card-pad"><ol class="njilga-list">';
        printf( '<li>Stripe is asked about invoice %s first. If it has been paid or a payment is clearing, <strong>nothing happens</strong>.</li>', esc_html( $old !== '' ? $old : 'on file' ) );
        printf( '<li>The old invoice is <strong>voided</strong> in Stripe. Its payment link stops working, and it can\'t be brought back.</li>' );
        if ( $plan['will_email'] ) {
            printf( '<li>A new invoice for <strong>%s</strong> is created and emailed to <strong>%s</strong>, with the subject <strong>%s</strong>.</li>', esc_html( $money( $diff['new_total'] ) ), esc_html( $to ), esc_html( (string) $email['subject'] ) );
        } else {
            printf( '<li>A new invoice for <strong>%s</strong> is created. It is <strong>not emailed now</strong>: %s.</li>', esc_html( $money( $diff['new_total'] ) ), esc_html( $why ) );
        }
        echo '<li>A note is added to the firm\'s Company record at each step.</li>';
        echo '</ol></div>';

        echo '<div class="njilga-actions">';
        echo MyNJILGA_Admin_UI::action_form(
            self::ACTION_UPDATE,
            $plan['will_email'] ? 'Void the old invoice and send the updated one' : 'Void the old invoice and create the updated one',
            [ 'row_id' => (int) $row->id, 'dues_year' => (int) $row->dues_year, 'fingerprint' => $rev['fingerprint'] ],
            'primary',
            'refresh',
            $plan['will_email']
                ? sprintf( 'Void invoice %s and email %s an updated invoice for %s? The old payment link stops working.', $old !== '' ? $old : '', $to, $money( $diff['new_total'] ) )
                : sprintf( 'Void invoice %s and create an updated invoice for %s? Nothing is emailed now. The old payment link stops working.', $old !== '' ? $old : '', $money( $diff['new_total'] ) )
        );
        printf( '<a class="njilga-btn njilga-btn-outline" href="%s" title="Rebuild this review from the current roster in the CRM">Regenerate update</a>', esc_url( self::page_url( $duesYear, [ 'view' => 'update', 'row' => (int) $row->id ] ) ) );
        printf( '<a class="njilga-btn njilga-btn-outline" href="%s">Cancel</a>', esc_url( self::page_url( $duesYear ) ) );
        echo '</div>';
    }

    /**
     * Record check: the review screen. A check number and the date it arrived, whether to email the
     * receipt, the receipt as it will read, and what confirming does. Nothing changes until the
     * button at the bottom is pressed.
     */
    private static function render_check_review( int $duesYear, bool $live ): void {
        $rowId = isset( $_GET['row'] ) ? (int) $_GET['row'] : 0; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        printf( '<p class="njilga-back"><a href="%s">&larr; Back to %d invoicing</a></p>', esc_url( self::page_url( $duesYear ) ), $duesYear );
        echo '<h1 class="njilga-title">Record Check</h1>';

        $row = $rowId > 0 ? MyNJILGA_Dues_Invoice_Table::get( $rowId ) : null;
        if ( ! $row ) {
            MyNJILGA_Admin_UI::callout( 'That invoice was not found.', 'warning' );
            return;
        }
        $why = MyNJILGA_Check_Payment::refusal( $row );
        if ( $why !== '' ) {
            MyNJILGA_Admin_UI::callout( esc_html( $why ), 'warning' );
            return;
        }

        $firm    = MyNJILGA_Dues_Snapshot::company_name( $row );
        $number  = (string) ( $row->gateway_invoice_number ?? '' );
        $balance = MyNJILGA_Check_Payment::balance_cents( $row );
        $money   = MyNJILGA_Invoicing::money( $balance );
        $members = count( MyNJILGA_Dues_Snapshot::decode( $row )['members'] );
        $today   = (string) current_time( 'Y-m-d' );
        $billTo  = MyNJILGA_Invoice_Sender::resolve_bill_to( $row );

        printf(
            '<p class="njilga-subtitle"><strong>%s</strong> &mdash; the %d invoice%s. A check for the full balance reached the office: record it here rather than in the Stripe Dashboard, and the firm goes through the same paid steps an online payment gets.</p>',
            esc_html( $firm ),
            (int) $row->dues_year,
            $number !== '' ? ' ' . esc_html( $number ) : ''
        );

        MyNJILGA_Admin_UI::stat_cards( [
            [ 'label' => 'Invoice total',        'value' => MyNJILGA_Invoicing::money( (int) $row->total_amount_cents ), 'variant' => 'default', 'icon' => 'file' ],
            [ 'label' => 'Check to record',      'value' => $money, 'variant' => 'info', 'icon' => 'receipt' ],
            [ 'label' => 'People marked current', 'value' => (string) $members, 'variant' => 'default', 'icon' => 'users' ],
        ], 3 );

        // The receipt, as it will read (the check number is a placeholder until it is typed).
        $payment  = [ 'method' => MyNJILGA_Check_Payment::METHOD, 'reference' => '[check number]', 'amount_cents' => $balance, 'occurred_at' => $today ];
        $receipt  = MyNJILGA_Payment_Receipt::compose( $row, $payment );
        $canEmail = $live && ! empty( $receipt['ok'] );

        MyNJILGA_Admin_UI::section( '1. The check', 'Both are kept on the payment record, and the check number appears on the receipt. Partial payments can\'t be recorded: Stripe closes the invoice out for its whole balance, so leave the invoice open until the rest arrives.' );
        echo '<div class="njilga-card njilga-card-pad">';
        printf(
            '<form method="post" action="%s" class="njilga-confirm-form" onsubmit="return confirm(%s)">',
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( "'" . esc_js( sprintf( 'Record this check for %s? The invoice is closed out as paid in Stripe, everyone on it is marked current, and this cannot be undone here.', $money ) ) . "'" )
        );
        printf( '<input type="hidden" name="action" value="%s"><input type="hidden" name="row_id" value="%d"><input type="hidden" name="dues_year" value="%d">%s', esc_attr( self::ACTION_CHECK ), (int) $row->id, (int) $row->dues_year, wp_nonce_field( self::ACTION_CHECK, '_wpnonce', true, false ) );
        echo '<div class="njilga-inline-fields">';
        echo '<div class="njilga-field"><label for="njilga-check-number"><strong>Check number</strong></label><input type="text" id="njilga-check-number" name="check_number" maxlength="' . (int) MyNJILGA_Check_Payment::MAX_REFERENCE . '" required autocomplete="off"></div>';
        printf( '<div class="njilga-field"><label for="njilga-check-date"><strong>Date received</strong></label><input type="date" id="njilga-check-date" name="received_on" value="%1$s" max="%1$s" required></div>', esc_attr( $today ) );
        echo '</div>';
        if ( $canEmail ) {
            printf(
                '<p><label class="njilga-check-label"><input type="checkbox" name="send_receipt" value="1" checked> Email a receipt to <strong>%s</strong> (%s)</label></p>',
                esc_html( (string) $billTo['name'] ),
                esc_html( (string) $billTo['email'] )
            );
        } elseif ( ! $live ) {
            echo '<p class="njilga-help">Stripe is in Test mode, and nothing is emailed to firms in Test mode, so no receipt will be sent.</p>';
        } else {
            printf( '<p class="njilga-help">No receipt can be emailed: %s Add an email to the bill-to contact, then use <strong>Email receipt</strong> on the paid invoice.</p>', esc_html( (string) ( $receipt['error'] ?? '' ) ) );
        }
        echo '<div class="njilga-actions">';
        echo '<button type="submit" class="njilga-btn njilga-btn-primary">' . MyNJILGA_Admin_UI::icon( 'receipt' ) . ' Record check and mark paid</button>';
        printf( '<a class="njilga-btn njilga-btn-outline" href="%s">Cancel</a>', esc_url( self::page_url( $duesYear ) ) );
        echo '</div></form></div>';

        // 2. The receipt.
        if ( ! empty( $receipt['ok'] ) ) {
            MyNJILGA_Admin_UI::section( '2. The receipt', 'Built by the code that sends it. The check number and date you enter above go where the placeholder is.' );
            echo '<div class="njilga-card njilga-card-pad">';
            MyNJILGA_Page_Launch::render_message( $receipt );
            echo '</div>';
        }

        // 3. What confirming does.
        MyNJILGA_Admin_UI::section( '3. When you confirm' );
        echo '<div class="njilga-card njilga-card-pad"><ol class="njilga-list">';
        printf( '<li>The check is written to the payment record: <strong>%s</strong>, check number, date received, and you as the person who recorded it.</li>', esc_html( $money ) );
        printf( '<li>Stripe is asked to mark invoice %s paid outside Stripe, so it can\'t also be paid online. If Stripe refuses, <strong>nothing is recorded</strong>.</li>', esc_html( $number !== '' ? $number : 'on file' ) );
        printf( '<li>Everyone on the invoice (%d) gets the Dues Paid %d tag and the paid tag, their category\'s Member tag and WordPress role, exactly as for an online payment; a note is added to the firm\'s Company record.</li>', $members, (int) $row->dues_year );
        echo '<li>The receipt is emailed, if ticked. If it can\'t be sent the payment still stands, and <strong>Email receipt</strong> on the paid invoice tries again.</li>';
        echo '</ol></div>';
    }

    /** The way in to the members-without-a-firm list. Static: the list itself is read only when opened. */
    private static function render_nofirm_entry( int $duesYear ): void {
        printf(
            '<div class="njilga-banner"><div><div class="njilga-banner-title">Members without a firm</div><div class="njilga-banner-desc">Firm invoices are built from each firm\'s roster, so a member who is on no firm is on no invoice. Find them here and bill them individually.</div></div><a class="njilga-btn njilga-btn-outline" href="%s">Review members without a firm</a></div>',
            esc_url( self::page_url( $duesYear, [ 'view' => 'nofirm' ] ) )
        );
    }

    /**
     * Members on no firm's roster, and what each would be billed for the year. Adding them makes
     * individual DRAFT invoices under No Invoice — nothing reaches Stripe from here.
     */
    private static function render_nofirm_view( int $duesYear, bool $live ): void {
        printf( '<p class="njilga-back"><a href="%s">&larr; Back to %d invoicing</a></p>', esc_url( self::page_url( $duesYear ) ), $duesYear );
        echo '<h1 class="njilga-title">Members without a firm</h1>';
        self::render_notice();

        $ev = MyNJILGA_Individual_Invoicing::evaluate( $duesYear, $live );
        foreach ( $ev['warnings'] as $w ) {
            MyNJILGA_Admin_UI::callout( esc_html( (string) $w ), 'warning' );
        }
        if ( ! $ev['available'] ) {
            return;
        }
        if ( $ev['conflicts'] ) {
            $lines = [];
            foreach ( $ev['conflicts'] as $x ) {
                $lines[] = sprintf( '<li><strong>%s</strong> has an invoice here (%s) and is also on %s\'s roster, so the firm\'s invoice bills them too.</li>', esc_html( $x['name'] ), esc_html( $x['status'] ), esc_html( $x['firm'] ) );
            }
            MyNJILGA_Admin_UI::callout( '<strong>Billed twice?</strong> Void one of each pair below, so nobody pays twice.<ul class="njilga-list">' . implode( '', $lines ) . '</ul>', 'warning' );
        }

        printf(
            '<p class="njilga-subtitle">Members who are on no firm\'s roster, so no firm invoice bills them. Each is priced for %d as a first member of their category and billed to their own email. <strong>Adding</strong> a member only makes a draft under <a href="%s">No Invoice</a>; nothing is created in Stripe or emailed until you do that there.</p>',
            $duesYear,
            esc_url( self::page_url( $duesYear ) )
        );

        $buckets = [ 'bill' => [], 'added' => [], 'nothing' => [] ];
        foreach ( $ev['people'] as $id => $p ) {
            switch ( $p['verdict']['code'] ) {
                case MyNJILGA_Individual_Invoicing::BILL:
                    $buckets['bill'][ $id ] = $p;
                    break;
                case MyNJILGA_Individual_Invoicing::DRAFTED:
                case MyNJILGA_Individual_Invoicing::INVOICED:
                    $buckets['added'][ $id ] = $p;
                    break;
                default:
                    $buckets['nothing'][ $id ] = $p;
            }
        }
        $show = isset( $_GET['show'] ) ? sanitize_key( $_GET['show'] ) : 'bill'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
        if ( ! in_array( $show, [ 'bill', 'added', 'nothing', 'all' ], true ) ) {
            $show = 'bill';
        }
        $tab = static function ( string $key, string $label, int $count ) use ( $duesYear, $show ): array {
            return [ 'label' => $label, 'count' => $count, 'active' => $show === $key, 'url' => self::page_url( $duesYear, [ 'view' => 'nofirm', 'show' => $key ] ) ];
        };
        MyNJILGA_Admin_UI::nav_tabs( [
            $tab( 'bill',    'To invoice',      count( $buckets['bill'] ) ),
            $tab( 'added',   'In Invoicing',    count( $buckets['added'] ) ),
            $tab( 'nothing', 'Nothing to bill', count( $buckets['nothing'] ) ),
            $tab( 'all',     'All',             count( $ev['people'] ) ),
        ] );

        $list = $show === 'all' ? $ev['people'] : $buckets[ $show ];
        if ( ! $list ) {
            echo '<div class="njilga-card njilga-empty"><div class="njilga-empty-icon">' . self::icon( 'users' ) . '</div>';
            echo '<h2 class="njilga-empty-title">' . esc_html( $ev['people'] ? 'Nobody in this list' : 'Everyone is on a firm' ) . '</h2>';
            echo '<p class="njilga-empty-text">' . esc_html( $ev['people'] ? 'Try another tab.' : 'No member is missing from a firm\'s roster, so every member is on a firm invoice.' ) . '</p></div>';
            return;
        }

        $formId = 'njilga-nofirm-form';
        printf(
            '<form id="%s" method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="dues_year" value="%d">%s',
            esc_attr( $formId ),
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_INDIVIDUAL ),
            $duesYear,
            wp_nonce_field( self::ACTION_INDIVIDUAL, '_wpnonce', true, false )
        );
        echo '<div class="njilga-card njilga-table-boxed"><div class="njilga-tablewrap"><table class="njilga-table njilga-nofirm" id="njilga-nofirm"><thead><tr>';
        echo '<th class="njilga-col-check"><input type="checkbox" id="njilga-nofirm-all" aria-label="Select everyone who can be invoiced"></th>';
        printf( '<th>Member</th><th>Standing</th><th>Category</th><th class="njilga-col-num">%d invoice</th><th>Invoice</th>', $duesYear );
        echo '</tr></thead><tbody>';
        $stateVariant = [ 'paid' => 'success', 'unpaid' => 'warning', 'none' => 'muted' ];
        foreach ( $list as $id => $p ) {
            $can      = (bool) $p['verdict']['can'];
            $standing = [ 'state' => $p['state'], 'through' => $p['through'] ];
            [ $stateLabel, $stateMod ] = MyNJILGA_My_Membership::standing_pill( $standing );
            $expires  = MyNJILGA_My_Membership::expiry_text( $standing );

            if ( $p['row'] ) {
                $c    = self::classify( $p['row'] );
                $last = self::pill( $c['badge'][0], $c['badge'][1] );
            } elseif ( $can ) {
                $last = '<span class="njilga-dim">Not invoiced</span>';
            } elseif ( $p['verdict']['code'] === MyNJILGA_Individual_Invoicing::NO_EMAIL ) {
                // Something staff can fix; the other reasons (paid, inactive, $0) need no action.
                $last = MyNJILGA_Admin_UI::validation( (string) $p['verdict']['why'], false );
            } else {
                $last = '<span class="njilga-dim">' . esc_html( (string) $p['verdict']['why'] ) . '</span>';
            }

            echo '<tr>';
            echo '<td class="njilga-col-check">' . ( $can ? sprintf( '<input type="checkbox" class="njilga-nofirm-check" name="contact_ids[]" value="%d" aria-label="Select %s">', (int) $id, esc_attr( $p['name'] ) ) : '' ) . '</td>';
            printf(
                '<td>%s%s</td>',
                MyNJILGA_Admin_UI::contact_link( (int) $id, $p['name'] ),
                '<span class="njilga-subline">' . ( $p['email'] !== '' ? esc_html( $p['email'] ) : 'No email on file' ) . '</span>'
            );
            printf( '<td>%s%s</td>', self::pill( $stateLabel, $stateVariant[ $stateMod ] ?? 'muted' ), $expires !== '' ? ' <span class="njilga-dim">' . esc_html( $expires ) . '</span>' : '' );
            echo '<td>' . ( $p['category'] !== '' ? esc_html( $p['category'] ) : '<span class="njilga-dim">&mdash;</span>' ) . '</td>';
            echo '<td class="njilga-col-num">' . ( $p['cents'] > 0 ? esc_html( MyNJILGA_Invoicing::money( (int) $p['cents'] ) ) : '<span class="njilga-dim">&mdash;</span>' ) . '</td>';
            echo '<td>' . $last . '</td>';
            echo '</tr>';
        }
        echo '</tbody></table></div></div>';

        // Only where there is something to add: a tab of people with nothing to bill has no use for the buttons.
        $selectable = 0;
        foreach ( $list as $p ) {
            $selectable += $p['verdict']['can'] ? 1 : 0;
        }
        $toAdd = count( $buckets['bill'] );
        if ( $selectable > 0 ) {
            echo '<div class="njilga-actions">';
            printf( '<button type="submit" class="njilga-btn njilga-btn-primary">%s Add selected to Invoicing</button>', self::icon( 'file' ) );
            if ( $toAdd > 0 && in_array( $show, [ 'bill', 'all' ], true ) ) {
                printf(
                    '<button type="submit" name="all" value="1" class="njilga-btn njilga-btn-outline" onclick="return confirm(%s);">Add all %d to Invoicing</button>',
                    esc_attr( wp_json_encode( sprintf( 'Add %d individual invoice%s for %d? They are drafts — nothing is sent to Stripe or emailed yet.', $toAdd, $toAdd === 1 ? '' : 's', $duesYear ) ) ),
                    $toAdd
                );
            }
            echo '</div>';
        }
        echo '</form>';
        echo '<script>(function(){var a=document.getElementById("njilga-nofirm-all");if(!a)return;a.addEventListener("change",function(){var b=document.querySelectorAll(".njilga-nofirm-check");for(var i=0;i<b.length;i++){b[i].checked=a.checked;}});})();</script>';
    }

    /**
     * The Launch Wizard's pre-flight checks, on this page: is the site
     * ready to bill this year. Behind a link rather than on every load —
     * several checks ask Stripe.
     */
    private static function render_checks_view( int $duesYear ): void {
        printf( '<p class="njilga-back"><a href="%s">&larr; Back to %d invoicing</a></p>', esc_url( self::page_url( $duesYear ) ), $duesYear );
        printf( '<h1 class="njilga-title">Is the site ready to bill %d?</h1>', $duesYear );
        $checks = MyNJILGA_Launch_Checks::evaluate( MyNJILGA_Launch_Checks::gather_facts( $duesYear ) );
        $n      = MyNJILGA_Launch_Checks::summarize( $checks );
        MyNJILGA_Admin_UI::stat_cards( [
            [ 'label' => 'To fix',            'value' => $n['fail'], 'variant' => $n['fail'] > 0 ? 'destructive' : 'success', 'icon' => 'alert' ],
            [ 'label' => 'Worth a look',      'value' => $n['warn'], 'variant' => $n['warn'] > 0 ? 'warning' : 'default', 'icon' => 'alert' ],
            [ 'label' => 'Passed',            'value' => $n['ok'],   'variant' => 'success', 'icon' => 'check-circle' ],
            [ 'label' => 'To confirm by eye', 'value' => $n['info'], 'variant' => 'info', 'icon' => 'file' ],
        ], 4 );
        MyNJILGA_Page_Launch::render_checks_table( $checks );
        printf(
            '<div class="njilga-actions"><a class="njilga-btn njilga-btn-outline" href="%s">Run the checks again</a> <a class="njilga-btn njilga-btn-primary" href="%s">Back to %d invoicing</a></div>',
            esc_url( self::page_url( $duesYear, [ 'view' => 'checks' ] ) ),
            esc_url( self::page_url( $duesYear ) ),
            $duesYear
        );
    }

    // -------------------------------------------------------------------------
    // Sync with Stripe (header button + per-row "Refresh", same form)
    // -------------------------------------------------------------------------

    /**
     * One shared form for both the header's whole-year "Sync with Stripe"
     * button and every per-row "Refresh" button — exactly the same
     * all-vs-single shape #njilga-inv-form already uses for "Create Ready
     * Invoices" vs. a single-row "Create Invoice": no `single` field means
     * the whole year, a `single` value scopes it to one invoice row. Both
     * kinds of button live outside this form in the DOM and target it by
     * id via the `form="..."` attribute (HTML doesn't require a form
     * control to be a DOM descendant of the form it submits to).
     */
    private static function render_sync_form( int $duesYear ): void {
        printf(
            '<form id="%s" method="post" action="%s" hidden>
                <input type="hidden" name="action" value="%s">
                <input type="hidden" name="dues_year" value="%d">
                %s
             </form>',
            esc_attr( self::SYNC_FORM_ID ),
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_SYNC ),
            $duesYear,
            wp_nonce_field( self::ACTION_SYNC, '_wpnonce', true, false )
        );
    }

    private static function sync_button( int $rowId ): string {
        return sprintf(
            '<button type="submit" form="%s" name="single" value="%d" class="njilga-btn njilga-btn-outline njilga-btn-sm" title="Check this invoice against Stripe">%s Refresh</button>',
            esc_attr( self::SYNC_FORM_ID ),
            $rowId,
            self::icon( 'refresh' )
        );
    }

    // -------------------------------------------------------------------------
    // Downgrade
    // -------------------------------------------------------------------------

    private static function render_downgrade_entry( int $duesYear ): void {
        $p = MyNJILGA_Downgrade_Sweep::preview( $duesYear );

        echo '<div class="njilga-danger-card">';
        echo '<div class="njilga-danger-head">' . self::icon( 'alert' ) . '<h2>Downgrade Sweep</h2></div>';
        printf(
            '<p>For every %d dues invoice still not paid, this tags every roster member <strong>%s</strong>%s. Right now that would affect <strong>%d invoice%s</strong> across <strong>%d firm%s</strong> — <strong>%d member%s</strong>. Grace periods and reminders are handled outside this plugin; run this only after that process has closed out the cycle.</p>',
            $duesYear,
            esc_html( MyNJILGA_Dues_Settings::year_tag( 'year_unpaid_tag_pattern', $duesYear ) ),
            $p['remove_roles'] ? ' and removes their WordPress membership roles' : '',
            $p['invoices'], $p['invoices'] === 1 ? '' : 's',
            $p['firms'], $p['firms'] === 1 ? '' : 's',
            $p['members'], $p['members'] === 1 ? '' : 's'
        );
        printf(
            '<a class="njilga-btn njilga-btn-danger njilga-btn-sm" href="%s">Review &amp; run the %d sweep →</a>',
            esc_url( self::page_url( $duesYear, [ 'view' => 'downgrade' ] ) ),
            $duesYear
        );
        echo '</div>';
    }

    /**
     * The confirmation screen (spec §7 step 6): exactly what will happen,
     * to whom, before the button.
     */
    private static function render_downgrade_confirm( int $duesYear ): void {
        $p = MyNJILGA_Downgrade_Sweep::preview( $duesYear );

        printf( '<p class="njilga-back"><a href="%s">&larr; Back to %d invoicing</a></p>', esc_url( self::page_url( $duesYear ) ), $duesYear );
        printf( '<h1 class="njilga-title njilga-title-danger">Confirm the %d downgrade sweep</h1>', $duesYear );

        MyNJILGA_Admin_UI::stat_cards( [
            [ 'label' => 'Unpaid invoices',           'value' => (int) $p['invoices'],  'variant' => 'destructive', 'icon' => 'file' ],
            [ 'label' => 'Firms affected',            'value' => (int) $p['firms'],     'variant' => 'destructive', 'icon' => 'users' ],
            [ 'label' => 'Members downgraded',        'value' => (int) $p['members'],   'variant' => 'destructive', 'icon' => 'alert' ],
            [ 'label' => 'Protected (paid elsewhere)', 'value' => (int) $p['protected'], 'variant' => 'success',    'icon' => 'check-circle' ],
        ] );

        echo '<div class="njilga-danger-card"><p><strong>What will happen to each member listed below:</strong></p><ul class="njilga-list">';
        printf( '<li>Tagged <code>%s</code> and <code>%s</code>; <code>%s</code> removed.</li>', esc_html( MyNJILGA_Dues_Settings::year_tag( 'year_unpaid_tag_pattern', $duesYear ) ), esc_html( (string) MyNJILGA_Dues_Settings::general( 'unpaid_tag' ) ), esc_html( (string) MyNJILGA_Dues_Settings::general( 'paid_tag' ) ) );
        echo $p['remove_roles']
            ? '<li>Every WordPress membership role (each role mapped in Settings, now or before) is removed where they have a linked account (setting: <em>Remove roles on downgrade</em> is on).</li>'
            : '<li>WordPress roles are <em>not</em> touched (setting: <em>Remove roles on downgrade</em> is off).</li>';
        echo '<li>Each invoice is marked <code>downgraded</code> and a note is left on the firm\'s FluentCRM Company record.</li>';
        echo '<li>Members also covered by a <em>paid</em> invoice for this year are skipped.</li>';
        echo '</ul></div>';

        if ( $p['invoices'] === 0 ) {
            echo '<p><strong>Nothing to sweep</strong> — every dues invoice for this year is paid, already downgraded, or excluded.</p>';
            return;
        }

        echo '<div class="njilga-card"><div class="njilga-tablewrap"><table class="njilga-table"><thead><tr><th>Firm</th><th>Invoice</th><th>Status</th><th>Bill to</th><th>Members</th><th class="njilga-col-num">Total</th></tr></thead><tbody>';
        foreach ( $p['rows'] as $row ) {
            $names = array_map( static function ( $m ) { return (string) ( $m['name'] ?? '' ); }, MyNJILGA_Dues_Snapshot::members( $row ) );
            printf(
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td class="njilga-col-num">%s</td></tr>',
                MyNJILGA_Admin_UI::company_link( (int) $row->fluentcrm_company_id, MyNJILGA_Dues_Snapshot::company_name( $row ) ),
                self::kind_pill( $row ),
                self::pill( ucfirst( (string) $row->status ), 'muted' ),
                self::bill_to_link( $row ),
                esc_html( implode( ', ', $names ) ),
                esc_html( MyNJILGA_Invoicing::money( (int) $row->total_amount_cents ) )
            );
        }
        echo '</tbody></table></div></div>';

        printf(
            '<form method="post" action="%s" class="njilga-confirm-form">
                <input type="hidden" name="action" value="%s">
                <input type="hidden" name="dues_year" value="%d">
                <input type="hidden" name="confirmed" value="1">
                %s
                <label class="njilga-ack"><input type="checkbox" name="acknowledge" value="1" required> I\'ve reviewed the list above and the %d billing cycle is closed.</label>
                <div class="njilga-confirm-actions">
                    <button type="submit" class="njilga-btn njilga-btn-danger">Run Downgrade Sweep — %d invoice%s, %d member%s</button>
                    <a class="njilga-btn njilga-btn-outline" href="%s">Cancel</a>
                </div>
             </form>',
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_DOWNGRADE ),
            $duesYear,
            wp_nonce_field( self::ACTION_DOWNGRADE, '_wpnonce', true, false ),
            $duesYear,
            $p['invoices'], $p['invoices'] === 1 ? '' : 's',
            $p['members'], $p['members'] === 1 ? '' : 's',
            esc_url( self::page_url( $duesYear ) )
        );
    }

    // -------------------------------------------------------------------------
    // Wipe a year billed in error
    // -------------------------------------------------------------------------

    /**
     * Offered only for a year before the coming one, with nothing paid or
     * acted on — a year the association never really billed here.
     */
    private static function render_wipe_entry( int $duesYear, bool $live ): void {
        if ( ! MyNJILGA_Year_Wipe::year_qualifies( $duesYear ) ) {
            return;
        }
        $p = MyNJILGA_Year_Wipe::preview( $duesYear, $live );
        if ( ! $p['delete'] && ! $p['void'] ) {
            return;
        }

        echo '<div class="njilga-danger-card">';
        echo '<div class="njilga-danger-head">' . self::icon( 'alert' ) . '<h2>Wipe ' . (int) $duesYear . ' invoices</h2></div>';
        printf(
            '<p>If %d was billed by mistake — the dues were already covered — this removes the %d dues invoices and previews here: <strong>%d</strong> open invoice%s voided in Stripe, <strong>%d</strong> other record%s deleted, across <strong>%d</strong> firm%s.%s Online joins are kept.</p>',
            $duesYear,
            $duesYear,
            count( $p['void'] ), count( $p['void'] ) === 1 ? '' : 's',
            count( $p['delete'] ), count( $p['delete'] ) === 1 ? '' : 's',
            (int) $p['firms'], (int) $p['firms'] === 1 ? '' : 's',
            $p['kept'] ? sprintf( ' <strong>%d</strong> invoice%s with a payment against %s %s kept and listed for you to settle in Stripe.', count( $p['kept'] ), count( $p['kept'] ) === 1 ? '' : 's', count( $p['kept'] ) === 1 ? 'it' : 'them', count( $p['kept'] ) === 1 ? 'is' : 'are' ) : ''
        );
        printf(
            '<a class="njilga-btn njilga-btn-danger njilga-btn-sm" href="%s">Review &amp; wipe %d →</a>',
            esc_url( self::page_url( $duesYear, [ 'view' => 'wipe' ] ) ),
            $duesYear
        );
        echo '</div>';
    }

    private static function render_wipe_confirm( int $duesYear, bool $live ): void {
        $p = MyNJILGA_Year_Wipe::preview( $duesYear, $live );

        printf( '<p class="njilga-back"><a href="%s">&larr; Back to %d invoicing</a></p>', esc_url( self::page_url( $duesYear ) ), $duesYear );
        printf( '<h1 class="njilga-title njilga-title-danger">Wipe the %d invoices</h1>', $duesYear );
        self::render_notice();

        MyNJILGA_Admin_UI::stat_cards( [
            [ 'label' => 'Voided in Stripe, then removed', 'value' => count( $p['void'] ),   'variant' => 'destructive', 'icon' => 'file' ],
            [ 'label' => 'Previews & records removed',     'value' => count( $p['delete'] ), 'variant' => 'destructive', 'icon' => 'file' ],
            [ 'label' => 'Paid or in progress — kept',     'value' => count( $p['kept'] ),   'variant' => 'warning',     'icon' => 'alert' ],
            [ 'label' => 'Online joins kept',              'value' => (int) $p['joins'],     'variant' => 'success',     'icon' => 'check-circle' ],
        ] );

        echo '<div class="njilga-danger-card"><p><strong>What will happen</strong> (' . ( $live ? 'Live' : 'Test' ) . ' mode only):</p><ul class="njilga-list">';
        printf( '<li>Every created or sent %d invoice (%s outstanding) is <strong>voided in Stripe</strong>, so it can no longer be paid. Stripe keeps the voided invoice in its own records.</li>', $duesYear, esc_html( MyNJILGA_Invoicing::money( (int) $p['open_cents'] ) ) );
        printf( '<li>Every %d dues invoice, preview draft and exception is then <strong>deleted here</strong> — gone from Invoicing, Payments, the Dashboard and every member\'s page.</li>', $duesYear );
        echo '<li>Online joins, and any invoice with a payment against it (paid, processing, partly paid, swept or written off), are <strong>kept</strong> — listed below so you can refund or keep each one in Stripe. Member tags and roles are not touched.</li>';
        echo '<li>A note is left on each firm\'s FluentCRM Company record.</li>';
        printf( '<li>%d is then closed: no invoices can be generated for it again. Invoicing carries on with %d.</li>', $duesYear, MyNJILGA_Invoicing::default_dues_year() );
        echo '</ul></div>';

        if ( $p['kept'] ) {
            MyNJILGA_Admin_UI::section( 'Kept — settle these in Stripe', 'A payment was made or started against each of these. Refund it in Stripe if it was paid in error, or leave it.' );
            echo '<div class="njilga-card"><div class="njilga-tablewrap"><table class="njilga-table"><thead><tr><th>Firm</th><th>Status</th><th>Why it is kept</th><th class="njilga-col-num">Total</th></tr></thead><tbody>';
            foreach ( $p['kept'] as $k ) {
                printf(
                    '<tr><td>%s</td><td>%s</td><td>%s</td><td class="njilga-col-num">%s</td></tr>',
                    MyNJILGA_Admin_UI::company_link( (int) $k['row']->fluentcrm_company_id, MyNJILGA_Dues_Snapshot::company_name( $k['row'] ) ),
                    self::pill( ucfirst( (string) $k['row']->status ), 'muted' ),
                    esc_html( $k['reason'] ),
                    esc_html( MyNJILGA_Invoicing::money( (int) $k['row']->total_amount_cents ) )
                );
            }
            echo '</tbody></table></div></div>';
        }

        if ( $p['stop'] ) {
            echo '<div class="njilga-callout njilga-callout-error"><p><strong>This year can\'t be wiped right now:</strong></p><ul class="njilga-list">';
            foreach ( $p['stop'] as $reason ) {
                printf( '<li>%s</li>', esc_html( (string) $reason ) );
            }
            echo '</ul></div>';
            return;
        }

        if ( ! $p['delete'] && ! $p['void'] ) {
            printf( '<p><strong>Nothing to wipe</strong> — %d has no dues invoices or previews in this mode.</p>', $duesYear );
            return;
        }

        if ( $p['void'] ) {
            echo '<div class="njilga-card"><div class="njilga-tablewrap"><table class="njilga-table"><thead><tr><th>Firm</th><th>Status</th><th>Bill to</th><th class="njilga-col-num">Total</th></tr></thead><tbody>';
            foreach ( $p['void'] as $row ) {
                printf(
                    '<tr><td>%s</td><td>%s</td><td>%s</td><td class="njilga-col-num">%s</td></tr>',
                    MyNJILGA_Admin_UI::company_link( (int) $row->fluentcrm_company_id, MyNJILGA_Dues_Snapshot::company_name( $row ) ),
                    self::pill( ucfirst( (string) $row->status ), 'muted' ),
                    self::bill_to_link( $row ),
                    esc_html( MyNJILGA_Invoicing::money( (int) $row->total_amount_cents ) )
                );
            }
            echo '</tbody></table></div></div>';
        }

        printf(
            '<form method="post" action="%s" class="njilga-confirm-form">
                <input type="hidden" name="action" value="%s">
                <input type="hidden" name="dues_year" value="%d">
                <input type="hidden" name="confirmed" value="1">
                %s
                <div class="njilga-field"><label for="njilga-wipe-year"><strong>Type %d to confirm</strong></label>
                <input type="text" id="njilga-wipe-year" name="confirm_year" class="njilga-input-sm" inputmode="numeric" autocomplete="off" required pattern="%d"></div>
                <div class="njilga-confirm-actions">
                    <button type="submit" class="njilga-btn njilga-btn-danger">Wipe %d — void %d, remove %d</button>
                    <a class="njilga-btn njilga-btn-outline" href="%s">Cancel</a>
                </div>
             </form>',
            esc_url( admin_url( 'admin-post.php' ) ),
            esc_attr( self::ACTION_WIPE ),
            $duesYear,
            wp_nonce_field( self::ACTION_WIPE, '_wpnonce', true, false ),
            $duesYear,
            $duesYear,
            $duesYear,
            count( $p['void'] ),
            count( $p['void'] ) + count( $p['delete'] ),
            esc_url( self::page_url( $duesYear ) )
        );
    }

    // -------------------------------------------------------------------------
    // Mark Paid (by check/cash/wire) — confirmation screen
    // -------------------------------------------------------------------------

    // -------------------------------------------------------------------------
    // Badges / small parts
    // -------------------------------------------------------------------------

    private static function row_badges( object $row, array $snapshot ): string {
        $out  = self::kind_pill( $row );
        $mode = (string) ( $row->billing_mode ?? 'firm' );
        if ( MyNJILGA_Individual_Invoicing::is_self_billed( $row ) ) {
            $out .= ' ' . self::pill( 'no firm', 'outline' );
        } elseif ( $mode !== MyNJILGA_Dues_Settings::MODE_FIRM && (string) ( $row->invoice_kind ?? '' ) !== MyNJILGA_Dues_Snapshot::KIND_JOIN ) {
            $out .= ' ' . self::pill( str_replace( '_', ' ', $mode ), 'outline' );
        }
        $noCat = 0;
        foreach ( (array) ( $snapshot['members'] ?? [] ) as $m ) {
            if ( ( $m['unbilled_reason'] ?? '' ) === MyNJILGA_Pricing_Engine::UNBILLED_NO_CATEGORY ) {
                $noCat++;
            }
        }
        if ( $noCat > 0 ) {
            $out .= ' ' . self::pill( $noCat . ' uncategorised', 'warning' );
        }
        if ( ! empty( $snapshot['replaces'] ) ) {
            $out .= ' ' . self::pill( 'updated', 'info' );
        }
        return $out !== '' ? ' ' . $out : '';
    }

    private static function kind_pill( object $row ): string {
        $kind = (string) ( $row->invoice_kind ?? MyNJILGA_Dues_Snapshot::KIND_COMBINED );
        switch ( $kind ) {
            case MyNJILGA_Dues_Snapshot::KIND_DUES:
                return self::pill( 'dues only', 'outline' );
            case MyNJILGA_Dues_Snapshot::KIND_ASSESSMENT:
                return self::pill( 'assessment', 'outline' );
            case MyNJILGA_Dues_Snapshot::KIND_JOIN:
                // Paid through Stripe Checkout by the member themselves
                // (Applications → Online joins) — nothing to create or send.
                return self::pill( 'online join', 'info' );
            default:
                return '';
        }
    }

    private static function pill( string $text, string $variant ): string {
        return MyNJILGA_Admin_UI::pill( $text, $variant );
    }

    private static function validation_cell( string $label, bool $ok ): string {
        return MyNJILGA_Admin_UI::validation( $label, $ok );
    }

    /** The bill-to name, linked to their FluentCRM contact when there is one. */
    private static function bill_to_link( object $row ): string {
        $label = self::bill_to_label( $row );
        if ( $label === '—' ) {
            return $label;
        }
        $id = (int) MyNJILGA_Dues_Snapshot::bill_to( $row )['contact_id'] ?: (int) ( $row->bill_to_contact_id ?? 0 );
        return MyNJILGA_Admin_UI::contact_link( $id, $label );
    }

    private static function bill_to_label( object $row ): string {
        $p = MyNJILGA_Dues_Snapshot::bill_to( $row );
        return $p['name'] !== '' ? $p['name'] : ( $p['email'] !== '' ? $p['email'] : '—' );
    }

    public static function page_url( int $duesYear, array $args = [] ): string {
        $args['page']      = MyNJILGA_Admin_Menu::SLUG_INVOICING;
        $args['dues_year'] = $duesYear;
        return add_query_arg( $args, admin_url( 'admin.php' ) );
    }

    // -------------------------------------------------------------------------
    // Icons — delegated to the design system.
    // -------------------------------------------------------------------------

    private static function icon( string $name ): string {
        return MyNJILGA_Admin_UI::icon( $name );
    }

    // -------------------------------------------------------------------------
    // Notices
    // -------------------------------------------------------------------------

    private static function render_gateway_notices(): void {
        $gateway = MyNJILGA_Invoicing::gateway();
        if ( ! $gateway->is_available() ) {
            printf( '<div class="njilga-callout njilga-callout-warning"><p><strong>%s is not active.</strong> Invoices can still be previewed, but "Create Invoice" needs it installed and active.</p></div>', esc_html( $gateway->name() ) );
            return;
        }
        foreach ( $gateway->readiness_errors() as $err ) {
            printf( '<div class="njilga-callout njilga-callout-warning"><p><strong>%s isn\'t ready to create invoices:</strong> %s</p></div>', esc_html( $gateway->name() ), esc_html( $err ) );
        }
        // Soft findings (a webhook gone quiet, ACH switched off at
        // Stripe) don't block anything, but this is the page where
        // invoices get made — the ACH one in particular is about what a
        // firm will see on the invoice about to be sent, so it belongs
        // here and not only on Setup.
        foreach ( MyNJILGA_Stripe_Connection::health_warnings() as $warning ) {
            printf( '<div class="njilga-callout njilga-callout-info"><p>%s</p></div>', esc_html( $warning ) );
        }
    }

    private static function render_notice(): void {
        $msg = isset( $_GET['msg'] ) ? sanitize_key( $_GET['msg'] ) : '';
        if ( $msg === '' ) {
            return;
        }

        $classes = [
            'previewed'       => 'success',
            'approved'        => 'success',
            'queued'          => 'success',
            'created'         => 'success',
            'created_partial' => 'warning',
            'sent'            => 'success',
            'sent_partial'    => 'warning',
            'downgraded'      => 'success',
            'synced'          => 'info',
            'voided_invoice'  => 'success',
            'wiped'           => 'success',
            'join_moved'      => 'success',
            'emails_queued'   => 'success',
            'emails_scheduled' => 'success',
            'schedule_control' => 'success',
            'reissued'        => 'success',
            'updated'         => 'success',
            'updated_warn'    => 'warning',
            'updated_quiet'   => 'success',
            'individual_added' => 'success',
            'individual_none'  => 'warning',
            'check_recorded'  => 'success',
            'check_warn'      => 'warning',
            'receipt_sent'    => 'success',
            'email_test_sent' => 'success',
            'invoice_moved'   => 'success',
            'wiped_partial'   => 'warning',
            'nothing'         => 'info',
            'error'           => 'error',
        ];
        $text = self::notice_text( $msg );
        if ( $text === '' ) {
            return;
        }

        printf( '<div class="njilga-callout njilga-callout-%s"><p>%s</p></div>', esc_attr( $classes[ $msg ] ?? 'info' ), esc_html( $text ) );

        $key    = 'njilga_dues_errors_' . get_current_user_id();
        $errors = get_transient( $key );
        if ( $errors ) {
            delete_transient( $key );
            echo '<div class="njilga-callout njilga-callout-error"><p><strong>Details:</strong></p><ul class="njilga-list">';
            foreach ( (array) $errors as $line ) {
                printf( '<li>%s</li>', esc_html( (string) $line ) );
            }
            echo '</ul></div>';
        }
    }

    private static function notice_text( string $msg ): string {
        $g  = static function ( string $k ): int { return isset( $_GET[ $k ] ) ? (int) $_GET[ $k ] : 0; };
        $gs = static function ( string $k ): string { return isset( $_GET[ $k ] ) ? sanitize_key( (string) $_GET[ $k ] ) : ''; };

        switch ( $msg ) {
            case 'previewed':
                return sprintf(
                    'Preview generated: %d ready invoice%s totalling %s, %d exception%s%s%s.',
                    $g( 'drafts' ), $g( 'drafts' ) === 1 ? '' : 's',
                    MyNJILGA_Invoicing::money( $g( 'cents' ) ),
                    $g( 'excluded' ), $g( 'excluded' ) === 1 ? '' : 's',
                    $g( 'blocked' ) > 0 ? sprintf( ', %d already invoiced or further along (left untouched)', $g( 'blocked' ) ) : '',
                    $g( 'stale' ) > 0 ? sprintf( ', %d stale draft%s removed', $g( 'stale' ), $g( 'stale' ) === 1 ? '' : 's' ) : ''
                );
            case 'approved':
                return sprintf( '%d invoice%s approved.', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's' );
            case 'queued':
                return sprintf( '%d invoice%s queued for creation in the background. Progress is shown below — you can leave this page while it runs.', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's' );
            case 'created':
                return sprintf( '%d invoice%s created.', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's' );
            case 'created_partial':
                return sprintf( '%d invoice%s created, %d failed — see "Needs Attention".', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's', $g( 'fail' ) );
            case 'sent':
                return sprintf( '%d invoice%s sent.', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's' );
            case 'sent_partial':
                return sprintf( '%d invoice%s sent, %d failed — see details below.', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's', $g( 'fail' ) );
            case 'reissued':
                return 'The firm is back under No Invoice, ready to issue again. Click Refresh Firms to re-price it from today\'s roster, then Create. The voided invoice stays voided in Stripe.';
            case 'updated':
                $num = isset( $_GET['number'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['number'] ) ) : '';
                return sprintf( 'Updated invoice%s created and emailed to the firm. The old invoice is voided in Stripe.', $num !== '' ? ' ' . $num : '' );
            case 'updated_quiet':
                $num = isset( $_GET['number'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['number'] ) ) : '';
                return sprintf(
                    'The invoice was replaced%s and the old one is voided in Stripe. It was not emailed: %s.',
                    $num !== '' ? ' by ' . $num : '',
                    $gs( 'why' ) === 'test'
                        ? 'Stripe is in Test mode, and nothing is emailed to firms in Test mode'
                        : 'the firm had not been emailed the old one, so the new one goes out when you email it, or with its scheduled send'
                );
            case 'updated_warn':
                return isset( $_GET['detail'] ) ? sanitize_text_field( wp_unslash( $_GET['detail'] ) ) : 'The updated invoice was created.'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            case 'emails_scheduled':
                $rec   = MyNJILGA_Launch_Schedule::get( (int) ( $_GET['dues_year'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                $first = $rec && ! empty( $rec['start_ts'] ) ? MyNJILGA_Page_Launch::fmt_time( (int) $rec['start_ts'], self::tz() ) : '';
                return sprintf( '%d invoice email%s scheduled%s. Its progress is shown below, where you can pause or cancel it.', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's', $first !== '' ? ' — the first batch goes out ' . $first : '' );
            case 'schedule_control':
                return isset( $_GET['detail'] ) ? sanitize_text_field( wp_unslash( $_GET['detail'] ) ) : 'Done.'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            case 'emails_queued':
                return sprintf( '%d invoice email%s queued. They go out in the background — progress is shown below, and you can leave this page while they send.', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's' );
            case 'email_test_sent':
                return sprintf( 'Test sent to %s. Check it arrived (and isn\'t in spam) before sending to the firms.', isset( $_GET['to'] ) ? sanitize_email( wp_unslash( (string) $_GET['to'] ) ) : 'you' );
            case 'invoice_moved':
                return sprintf(
                    'Paid invoice moved: it is now the firm\'s %d invoice, already paid, and %d member%s %s tagged Dues Paid %d. Refresh Firms leaves it as it is.',
                    MyNJILGA_Invoicing::default_dues_year(),
                    $g( 'n' ), $g( 'n' ) === 1 ? '' : 's', $g( 'n' ) === 1 ? 'is' : 'are',
                    MyNJILGA_Invoicing::default_dues_year()
                );
            case 'join_moved':
                return sprintf(
                    'Online join moved: it now counts toward %d dues, and %d member%s %s tagged Dues Paid %d. Click Refresh Firms so the %d invoices list %s at $0.',
                    MyNJILGA_Invoicing::default_dues_year(),
                    $g( 'n' ), $g( 'n' ) === 1 ? '' : 's', $g( 'n' ) === 1 ? 'is' : 'are',
                    MyNJILGA_Invoicing::default_dues_year(),
                    MyNJILGA_Invoicing::default_dues_year(),
                    $g( 'n' ) === 1 ? 'them' : 'everyone it covers'
                );
            case 'wiped':
            case 'wiped_partial':
                return sprintf(
                    '%d wiped: %d invoice%s voided in Stripe and %d record%s removed across %d firm%s.%s',
                    $g( 'wiped_year' ),
                    $g( 'voided' ), $g( 'voided' ) === 1 ? '' : 's',
                    $g( 'deleted' ), $g( 'deleted' ) === 1 ? '' : 's',
                    $g( 'firms' ), $g( 'firms' ) === 1 ? '' : 's',
                    ( $g( 'kept' ) > 0 ? sprintf( ' %d invoice%s with a payment against %s %s kept.', $g( 'kept' ), $g( 'kept' ) === 1 ? '' : 's', $g( 'kept' ) === 1 ? 'it' : 'them', $g( 'kept' ) === 1 ? 'was' : 'were' ) : '' ) .
                    ( $msg === 'wiped_partial' ? sprintf( ' %d invoice%s could not be voided and %s left in place — see below, then run the wipe again.', $g( 'failed' ), $g( 'failed' ) === 1 ? '' : 's', $g( 'failed' ) === 1 ? 'was' : 'were' ) : '' )
                );
            case 'downgraded':
                return sprintf( 'Sweep complete: %d invoice%s across %d firm%s — %d member%s tagged unpaid, %d WordPress role%s removed, %d protected as already paid.', $g( 'invoices' ), $g( 'invoices' ) === 1 ? '' : 's', $g( 'firms' ), $g( 'firms' ) === 1 ? '' : 's', $g( 'members' ), $g( 'members' ) === 1 ? '' : 's', $g( 'roles' ), $g( 'roles' ) === 1 ? '' : 's', $g( 'protected' ) );
            case 'synced':
                $syncMsg = sprintf( 'Checked %d invoice%s — %d updated, %d needs attention.', $g( 'count' ), $g( 'count' ) === 1 ? '' : 's', $g( 'updated' ), $g( 'attention' ) );
                if ( isset( $_GET['orphan_scan'] ) && $g( 'orphan_scan' ) === 0 ) {
                    $syncMsg .= ' Stripe could not be fully read for invoices missing from this site, so that check was skipped — the previous result on Setup → Stripe still stands.';
                } elseif ( $g( 'orphans' ) > 0 ) {
                    $syncMsg .= sprintf(
                        ' Also found %d invoice%s in Stripe with no record here — see Setup → Stripe for the details.',
                        $g( 'orphans' ),
                        $g( 'orphans' ) === 1 ? '' : 's'
                    );
                }
                return $syncMsg;
            case 'voided_invoice':
                return 'Invoice voided.';
            case 'check_recorded':
            case 'check_warn':
                $amount  = MyNJILGA_Invoicing::money( $g( 'cents' ) );
                $receipt = [
                    'sent'     => isset( $_GET['to'] ) ? ' A receipt was emailed to ' . sanitize_email( wp_unslash( (string) $_GET['to'] ) ) . '.' : ' A receipt was emailed.',
                    'declined' => ' No receipt was emailed, as you chose. "Email receipt" on the paid invoice sends one any time.',
                    'test'     => ' No receipt was emailed: nothing is emailed to firms in Test mode.',
                    'failed'   => ' The receipt was NOT emailed — see below.',
                ][ $gs( 'receipt' ) ] ?? '';
                $detail = ( $msg === 'check_warn' && isset( $_GET['detail'] ) ) ? ' ' . sanitize_text_field( wp_unslash( $_GET['detail'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
                return sprintf( 'Check recorded: the invoice is paid (%s) and everyone on it is marked current.%s%s', $amount, $receipt, $detail );
            case 'receipt_sent':
                return sprintf( 'Receipt emailed%s.', isset( $_GET['to'] ) ? ' to ' . sanitize_email( wp_unslash( (string) $_GET['to'] ) ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended
            case 'individual_added':
            case 'individual_none':
                return MyNJILGA_Individual_Invoicing::summary( [
                    'added'     => $g( 'added' ),
                    'refreshed' => $g( 'refreshed' ),
                    'skipped'   => array_fill( 0, $g( 'skipped' ), '' ),
                ] ) . ( $g( 'added' ) + $g( 'refreshed' ) > 0 ? ' Create them from the table on the Invoicing page when you are ready — nothing has been sent to Stripe yet.' : '' );
            case 'nothing':
                return 'Nothing selected.';
            case 'error':
                return isset( $_GET['detail'] ) ? sanitize_text_field( wp_unslash( $_GET['detail'] ) ) : 'Something went wrong.';
            default:
                return '';
        }
    }

    // -------------------------------------------------------------------------
    // Page behaviour (tabs / search / filter / paginate / expand / send).
    // All styling comes from MyNJILGA_Admin_UI; see design.md.
    // -------------------------------------------------------------------------

    private static function scripts(): void {
        echo <<<'JS'
<script>
(function(){
  var root=document.querySelector('.njilga-ui');
  if(!root) return;
  var table=document.getElementById('njilga-table');
  if(!table) return;

  // Create: say at once that it's working, and stop a second click from
  // queuing the same firms twice. Buttons are dimmed rather than disabled
  // — a disabled submitter would drop its own name/value ("all",
  // "single") from what the form sends.
  var createForm=document.getElementById('njilga-inv-form');
  if(createForm){
    var submitting=false;
    createForm.addEventListener('submit',function(e){
      if(submitting){ e.preventDefault(); return; }
      submitting=true;
      var btn=e.submitter;
      var n=btn&&btn.name==='single'?1:(btn&&btn.name==='all'?null:document.querySelectorAll('input.njilga-check[data-act="create"]:checked').length);
      document.querySelectorAll('button[form="njilga-inv-form"]').forEach(function(b){ b.classList.add('njilga-busy'); b.setAttribute('aria-disabled','true'); });
      if(btn){ btn.textContent=n===1?'Queuing…':(n?'Queuing '+n+' invoices…':'Queuing invoices…'); }
    });
  }

  var rows=Array.prototype.slice.call(table.querySelectorAll('tr.njilga-row'));
  var previews={};
  rows.forEach(function(r){
    var pv=r.nextElementSibling;
    if(pv&&pv.classList.contains('njilga-preview')) previews[r.dataset.id]=pv;
  });

  var state={tab:'all',q:'',status:'all',page:1,per:10};
  var statusSel=document.getElementById('njilga-status');
  var labels={};
  try{ labels=JSON.parse(statusSel?(statusSel.getAttribute('data-labels')||'{}'):'{}'); }catch(e){ labels={}; }
  // "Not emailed yet" / "Email failed" cut across statuses; they apply where an invoice can be waiting to be emailed.
  var SPECIAL_TABS={all:1,created:1};

  function money(c){
    var n=(c/100).toFixed(2).replace(/\B(?=(\d{3})+(?!\d))/g,',');
    return '$'+n;
  }
  function inTab(r){ return state.tab==='all'||r.dataset.bucket===state.tab; }
  // The tab is the preliminary filter; the status narrows within it; the search narrows that.
  function matches(r){
    if(!inTab(r)) return false;
    if(state.status==='unemailed'){ if(r.dataset.unemailed!=='1') return false; }
    else if(state.status==='emailfailed'){ if(r.dataset.emailfailed!=='1') return false; }
    else if(state.status!=='all'&&r.dataset.skey!==state.status) return false;
    if(state.q&&r.dataset.name.indexOf(state.q)===-1&&!personMatch(r)) return false;
    return true;
  }
  // The search also finds a firm by anyone on it — a member, the owner, whoever it bills — by name or email.
  function peopleOf(r){
    if(!r._people){ r._people=(r.dataset.people||'').split('|').filter(Boolean); }
    return r._people;
  }
  function personMatch(r){
    var list=peopleOf(r);
    for(var i=0;i<list.length;i++){ if(list[i].toLowerCase().indexOf(state.q)!==-1) return list[i]; }
    return '';
  }
  // When it's a person who matched (not the firm's name), say who, so the row isn't a mystery.
  function showMatches(){
    rows.forEach(function(r){
      var el=r.querySelector('.njilga-matchline');
      if(!el) return;
      var who=(state.q&&r.dataset.name.indexOf(state.q)===-1)?personMatch(r):'';
      el.textContent=who?('Matched: '+who):'';
      el.hidden=!who;
    });
  }
  // The status list is the tab's own: only statuses that tab has, with how many.
  function buildStatusOptions(){
    if(!statusSel) return;
    var counts={}, un=0, ef=0;
    rows.forEach(function(r){
      if(!inTab(r)) return;
      var k=r.dataset.skey; counts[k]=(counts[k]||0)+1;
      if(r.dataset.unemailed==='1') un++;
      if(r.dataset.emailfailed==='1') ef++;
    });
    function opt(v,t){ var o=document.createElement('option'); o.value=v; o.textContent=t; statusSel.appendChild(o); }
    statusSel.innerHTML='';
    opt('all','All statuses');
    Object.keys(labels).forEach(function(k){ if(counts[k]) opt(k,labels[k]+' ('+counts[k]+')'); });
    Object.keys(counts).forEach(function(k){ if(!(k in labels)) opt(k,k+' ('+counts[k]+')'); });
    if(SPECIAL_TABS[state.tab]){
      if(un) opt('unemailed','Not emailed yet ('+un+')');
      if(ef) opt('emailfailed','Email failed ('+ef+')');
    }
    statusSel.value=state.status; // a tab always starts at "All statuses"; only a link's ?filter= sets another
  }
  // A tick belongs to the view it was made in: whatever a filter now hides is un-ticked, so "Select all", the
  // count, the total and what Create / Generate emails post can only ever be the rows in front of you.
  function pruneSelection(){
    rows.forEach(function(r){
      if(matches(r)) return;
      var cb=r.querySelector('.njilga-check');
      if(cb&&cb.checked) cb.checked=false;
    });
  }

  function apply(){
    pruneSelection();
    var filtered=rows.filter(matches);
    var total=filtered.length;
    var pages=Math.max(1,Math.ceil(total/state.per));
    if(state.page>pages) state.page=pages;
    if(state.page<1) state.page=1;
    var start=(state.page-1)*state.per, end=start+state.per;

    showMatches();
    rows.forEach(function(r){ r.hidden=true; if(previews[r.dataset.id]) previews[r.dataset.id].hidden=true; });
    filtered.forEach(function(r,i){
      if(i>=start&&i<end){
        r.hidden=false;
        if(r.classList.contains('open')&&previews[r.dataset.id]) previews[r.dataset.id].hidden=false;
      }
    });

    var nores=document.getElementById('njilga-noresults');
    if(nores) nores.hidden=(total!==0);

    var showing=document.getElementById('njilga-showing');
    if(showing){
      showing.textContent=total===0?'No firms to show'
        :('Showing '+(start+1)+'–'+Math.min(end,total)+' of '+total+' firm'+(total===1?'':'s'));
    }
    buildPager(pages);
    syncSelectAll(filtered);
  }

  function buildPager(pages){
    var el=document.getElementById('njilga-pager');
    if(!el) return;
    if(pages<=1){ el.innerHTML=''; return; }
    var p=state.page, html='';
    function btn(label,pg,dis,cur){
      return '<button type="button" class="njilga-pgbtn'+(cur?' cur':'')+'"'+(dis?' disabled':'')+' data-pg="'+pg+'">'+label+'</button>';
    }
    html+=btn('‹',p-1,p<=1,false);
    var set=[],i;
    for(i=1;i<=pages;i++){ if(i===1||i===pages||Math.abs(i-p)<=1) set.push(i); }
    var last=0;
    set.forEach(function(i){
      if(last&&i-last>1) html+='<span class="njilga-pgellip">…</span>';
      html+=btn(i,i,false,i===p); last=i;
    });
    html+=btn('›',p+1,p>=pages,false);
    el.innerHTML=html;
  }

  // ---- selection ----
  function checkable(filtered){
    var out=[];
    filtered.forEach(function(r){
      var cb=r.querySelector('.njilga-check');
      if(cb) out.push(cb);
    });
    return out;
  }
  function updateBulk(){
    var checked=table.querySelectorAll('.njilga-check:checked');
    var n=checked.length,total=0,nc=0,ne=0;
    checked.forEach(function(cb){
      total+=parseInt(cb.dataset.cents||'0',10);
      if(cb.dataset.act==='email') ne++; else nc++;
    });
    var bar=document.getElementById('njilga-bulkbar');
    var cnt=document.getElementById('njilga-selcount');
    var tot=document.getElementById('njilga-seltotal');
    var btn=document.getElementById('njilga-bulkcreate');
    var em=document.getElementById('njilga-bulkemail');
    if(cnt) cnt.textContent=n;
    if(tot) tot.textContent=money(total);
    if(btn){ btn.hidden=(nc===0); btn.textContent='Create '+nc+' Invoice'+(nc===1?'':'s'); }
    if(em){ em.hidden=(ne===0); em.textContent='Generate '+ne+' Email'+(ne===1?'':'s'); }
    if(bar) bar.hidden=(n===0);
  }
  function syncSelectAll(filtered){
    var boxes=checkable(filtered);
    ['njilga-all','njilga-all-head'].forEach(function(id){
      var el=document.getElementById(id);
      if(el){ var t='Select all '+boxes.length+' in this view'; el.title=t; el.setAttribute('aria-label',t); }
    });
    var all=boxes.length>0&&boxes.every(function(cb){return cb.checked;});
    ['njilga-all','njilga-all-head'].forEach(function(id){
      var el=document.getElementById(id);
      if(el){ el.checked=all; el.indeterminate=!all&&boxes.some(function(cb){return cb.checked;}); }
    });
    updateBulk();
  }
  function selectAll(on){
    var boxes=checkable(rows.filter(matches));
    boxes.forEach(function(cb){ cb.checked=on; });
    syncSelectAll(rows.filter(matches));
  }

  // ---- events ----
  root.querySelectorAll('.njilga-tab').forEach(function(tab){
    tab.addEventListener('click',function(){
      root.querySelectorAll('.njilga-tab').forEach(function(t){t.classList.remove('active');});
      tab.classList.add('active');
      state.tab=tab.dataset.tab; state.page=1; state.status='all'; buildStatusOptions();
      // A selection belongs to the stage it was made in.
      table.querySelectorAll('.njilga-check:checked').forEach(function(cb){ cb.checked=false; });
      showStage(); apply();
    });
  });
  function showStage(){
    root.querySelectorAll('.njilga-stage-note').forEach(function(n){ n.hidden=(n.dataset.stage!==state.tab); });
  }
  var search=document.getElementById('njilga-search');
  if(search){
    search.addEventListener('input',function(){ state.q=search.value.trim().toLowerCase(); state.page=1; apply(); });
    search.addEventListener('keydown',function(e){ if(e.key==='Enter') e.preventDefault(); });
  }
  if(statusSel) statusSel.addEventListener('change',function(){ state.status=statusSel.value; state.page=1; apply(); });
  var perSel=document.getElementById('njilga-per');
  if(perSel) perSel.addEventListener('change',function(){ state.per=parseInt(perSel.value,10)||10; state.page=1; apply(); });

  var pager=document.getElementById('njilga-pager');
  if(pager) pager.addEventListener('click',function(e){
    var b=e.target.closest('.njilga-pgbtn'); if(!b||b.disabled) return;
    state.page=parseInt(b.dataset.pg,10)||1; apply();
    table.scrollIntoView({behavior:'smooth',block:'start'});
  });

  // expand / collapse
  root.querySelectorAll('.njilga-expand').forEach(function(btn){
    btn.addEventListener('click',function(){
      var id=btn.dataset.id, row=table.querySelector('.njilga-row[data-id="'+id+'"]'), pv=previews[id];
      if(!row||!pv) return;
      var open=row.classList.toggle('open');
      pv.hidden=!open;
    });
  });

  // selection
  table.addEventListener('change',function(e){
    if(e.target.classList.contains('njilga-check')) syncSelectAll(rows.filter(matches));
  });
  ['njilga-all','njilga-all-head'].forEach(function(id){
    var el=document.getElementById(id);
    if(el) el.addEventListener('change',function(){ selectAll(el.checked); });
  });

  // Emails — the bulk button and each row's Email / Email again — all go
  // to the review screen first: read the email, send yourself a test,
  // then send. Nothing is emailed from here.
  var pickForm=document.getElementById('njilga-inv-emailpick');
  var pickIds=document.getElementById('njilga-emailpick-ids');
  function pick(ids){
    if(!pickForm||!pickIds||!ids.length) return;
    pickIds.innerHTML='';
    ids.forEach(function(id){
      var i=document.createElement('input'); i.type='hidden'; i.name='row_ids[]'; i.value=String(parseInt(id,10)); pickIds.appendChild(i);
    });
    pickForm.submit();
  }
  var bulkEmail=document.getElementById('njilga-bulkemail');
  if(bulkEmail) bulkEmail.addEventListener('click',function(){
    var ids=[]; table.querySelectorAll('.njilga-check[data-act="email"]:checked').forEach(function(cb){ ids.push(cb.value); });
    bulkEmail.classList.add('njilga-busy'); bulkEmail.textContent='Generating…';
    pick(ids);
  });
  root.addEventListener('click',function(e){
    var b=e.target.closest('[data-send]'); if(!b) return;
    pick([b.dataset.send]);
  });

  // Copy Link: the invoice's short link onto the clipboard, one click.
  // No clipboard API (a plain-http admin isn't a secure context): the old
  // copy command, run on a throwaway field.
  function copyText(text){
    if(navigator.clipboard&&window.isSecureContext){
      return navigator.clipboard.writeText(text).then(function(){return true;},function(){return legacyCopy(text);});
    }
    return Promise.resolve(legacyCopy(text));
  }
  function legacyCopy(text){
    var ta=document.createElement('textarea');
    ta.value=text; ta.setAttribute('readonly',''); ta.style.cssText='position:fixed;top:0;left:0;opacity:0';
    document.body.appendChild(ta); ta.select();
    var ok=false; try{ok=document.execCommand('copy');}catch(err){}
    document.body.removeChild(ta);
    return ok;
  }
  root.addEventListener('click',function(e){
    var b=e.target.closest('[data-copy-link]'); if(!b) return;
    copyText(b.getAttribute('data-copy-link')).then(function(ok){
      clearTimeout(b._njilgaT);
      b.textContent=ok?'Copied ✓':'Copy failed';
      b._njilgaT=setTimeout(function(){ b.textContent='Copy Link'; },2000);
    });
  });

  // A link can open the table already filtered (?filter=emailfailed — the scheduled send's failure list does).
  buildStatusOptions();
  var want=(new URLSearchParams(window.location.search)).get('filter');
  if(want&&statusSel){
    for(var oi=0;oi<statusSel.options.length;oi++){
      if(statusSel.options[oi].value===want){ statusSel.value=want; state.status=want; break; }
    }
  }

  showStage();
  apply();
})();
</script>
JS;
    }

    // -------------------------------------------------------------------------
    // admin-post handlers
    // -------------------------------------------------------------------------

    public static function handle_preview(): void {
        self::guard( self::ACTION_PREVIEW );
        $duesYear = self::post_year();

        $live = MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE;
        if ( ! MyNJILGA_Invoicing::year_is_open_now( $duesYear, $live ) ) {
            self::redirect( $duesYear, [ 'msg' => 'error', 'detail' => MyNJILGA_Invoicing::closed_year_message( $duesYear, MyNJILGA_Year_Wipe::was_wiped( $duesYear, $live ) ) ] );
        }

        $stats = MyNJILGA_Dues_Preview::generate_and_persist( $duesYear );

        self::redirect( $duesYear, [
            'msg'      => 'previewed',
            'drafts'   => $stats['drafts'],
            'excluded' => $stats['excluded'],
            'blocked'  => $stats['blocked'],
            'stale'    => $stats['stale_removed'],
            'cents'    => $stats['total_cents'],
        ] );
    }

    /**
     * Kept for backward compatibility — the redesigned UI folds approval
     * into "Create Invoice" (see handle_create), but the admin-post action
     * is still registered.
     */
    public static function handle_approve(): void {
        self::guard( self::ACTION_APPROVE );
        $duesYear = self::post_year();
        $ids      = self::post_ids( $duesYear, MyNJILGA_Dues_Invoice_Table::STATUS_DRAFT );
        if ( empty( $ids ) ) {
            self::redirect( $duesYear, [ 'msg' => 'nothing' ] );
        }

        $count = MyNJILGA_Dues_Invoice_Table::mark_approved( $ids );

        self::redirect( $duesYear, [ 'msg' => 'approved', 'count' => $count ] );
    }

    /**
     * One-click create: approve any selected drafts, then schedule creation
     * for the whole selection in a single action. Accepts a single row
     * (per-row "Create Invoice" button), a checkbox selection, or every
     * ready row for the year (the "Create Ready Invoices" button).
     */
    public static function handle_create(): void {
        self::guard( self::ACTION_CREATE );
        $duesYear = self::post_year();

        // Gateway must be ready before we approve anything — otherwise a
        // one-click create would freeze rows as approved with no order.
        $gateway = MyNJILGA_Invoicing::gateway();
        if ( ! $gateway->is_available() || $gateway->readiness_errors() ) {
            $errs   = $gateway->readiness_errors();
            $detail = ! $gateway->is_available()
                ? $gateway->name() . ' is not active.'
                : ( $errs[0] ?? $gateway->name() . ' is not ready.' );
            self::redirect( $duesYear, [ 'msg' => 'error', 'detail' => $detail ] );
        }

        // Only draft/approved rows can be created (approved covers a retry
        // of a row whose earlier creation errored out).
        $ids      = self::post_create_ids( $duesYear );
        $eligible = [];
        foreach ( $ids as $id ) {
            $row = MyNJILGA_Dues_Invoice_Table::get( $id );
            if ( $row && in_array( $row->status, [ MyNJILGA_Dues_Invoice_Table::STATUS_DRAFT, MyNJILGA_Dues_Invoice_Table::STATUS_APPROVED ], true ) ) {
                $eligible[] = (int) $row->id;
            }
        }
        if ( empty( $eligible ) ) {
            self::redirect( $duesYear, [ 'msg' => 'nothing' ] );
        }

        // Approve any drafts (no-op on already-approved rows), then create.
        MyNJILGA_Dues_Invoice_Table::mark_approved( $eligible );
        $r = MyNJILGA_Invoice_Creator::schedule( $eligible, $duesYear );

        if ( $r['mode'] === 'scheduled' && $r['queued'] > 0 ) {
            self::redirect( $duesYear, [ 'msg' => 'queued', 'count' => $r['queued'], 'chunks' => $r['chunks'] ] );
        }
        self::redirect( $duesYear, [ 'msg' => $r['fail'] > 0 ? 'created_partial' : 'created', 'count' => $r['ok'], 'fail' => $r['fail'] ] );
    }

    public static function handle_send(): void {
        self::guard( self::ACTION_SEND );
        $duesYear = self::post_year();
        $ids      = self::post_ids( $duesYear, MyNJILGA_Dues_Invoice_Table::STATUS_CREATED );
        if ( empty( $ids ) ) {
            self::redirect( $duesYear, [ 'msg' => 'nothing' ] );
        }

        $ok = 0; $fail = 0; $errors = [];
        foreach ( $ids as $id ) {
            $row = MyNJILGA_Dues_Invoice_Table::get( $id );
            if ( ! $row || ! in_array( $row->status, [ MyNJILGA_Dues_Invoice_Table::STATUS_CREATED, MyNJILGA_Dues_Invoice_Table::STATUS_SENT ], true ) ) {
                continue;
            }
            try {
                $result = MyNJILGA_Invoice_Sender::send_for_row( $row );
            } catch ( \Throwable $e ) {
                $result = [ 'ok' => false, 'error' => $e->getMessage() ];
            }
            if ( $result['ok'] ) {
                $ok++;
            } else {
                $fail++;
                $errors[] = MyNJILGA_Dues_Snapshot::company_name( $row ) . ': ' . $result['error'];
                // Another sender having it is not this invoice's problem: no error on the row.
                if ( ! isset( $result['claimed'] ) || $result['claimed'] !== false ) {
                    MyNJILGA_Dues_Invoice_Table::set_error( (int) $row->id, (string) $result['error'] );
                }
            }
        }

        self::store_errors( $errors );
        self::redirect( $duesYear, [ 'msg' => $fail > 0 ? 'sent_partial' : 'sent', 'count' => $ok, 'fail' => $fail ] );
    }

    /** Every "Email" button: remember the invoices picked, and open the review screen for them. */
    public static function handle_email_pick(): void {
        self::guard( self::ACTION_EMAIL_PICK );
        $duesYear = self::post_year();
        $ids      = ( isset( $_POST['row_ids'] ) && is_array( $_POST['row_ids'] ) ) ? array_values( array_unique( array_filter( array_map( 'intval', wp_unslash( $_POST['row_ids'] ) ) ) ) ) : [];
        if ( ! $ids ) {
            self::redirect( $duesYear, [ 'msg' => 'nothing' ] );
        }
        $token = strtolower( wp_generate_password( 16, false, false ) );
        set_transient( self::email_batch_key( $token ), [
            'year' => $duesYear,
            'live' => MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE,
            'ids'  => $ids,
        ], self::EMAIL_BATCH_TTL );
        wp_safe_redirect( self::email_review_url( $duesYear, $token ) );
        exit;
    }

    /** The review screen's test: the shown firm's real email, to the address typed only. */
    public static function handle_email_test(): void {
        self::guard( self::ACTION_EMAIL_TEST );
        $duesYear = self::post_year();
        $token    = isset( $_POST['batch'] ) ? sanitize_key( wp_unslash( (string) $_POST['batch'] ) ) : '';
        $batch    = self::email_batch( $token );
        $rowId    = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
        // How already-emailed invoices go out: carried back to the review, so what was just tested is what Send posts.
        $as       = self::resend_as( isset( $_POST['as'] ) ? (string) wp_unslash( $_POST['as'] ) : '' );
        $back     = static function ( array $args ) use ( $duesYear, $token, $rowId, $as ): void {
            wp_safe_redirect( self::email_review_url( $duesYear, $token, $args + [ 'firm' => $rowId, 'as' => $as ] ) );
            exit;
        };

        $to = sanitize_email( wp_unslash( (string) ( $_POST['to'] ?? '' ) ) );
        if ( $to === '' || ! is_email( $to ) ) {
            $back( [ 'msg' => 'error', 'detail' => 'That doesn\'t look like an email address.' ] );
        }
        $live = MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE;
        $row  = MyNJILGA_Dues_Invoice_Table::get( $rowId );
        if ( ! $batch || ! $row || ! in_array( $rowId, array_map( 'intval', $batch['ids'] ), true ) || MyNJILGA_Email_Run::refusal( $row, $duesYear, $live ) !== '' ) {
            $back( [ 'msg' => 'error', 'detail' => 'That invoice isn\'t part of this selection any more — go back and generate the emails again.' ] );
        }
        $asReminder = $as === 'reminder' && (string) $row->status === MyNJILGA_Dues_Invoice_Table::STATUS_SENT;
        $m = MyNJILGA_Invoice_Sender::compose( $row, false, null, $asReminder ? MyNJILGA_Invoice_Sender::KIND_REMINDER : '' );
        if ( empty( $m['ok'] ) ) {
            $back( [ 'msg' => 'error', 'detail' => (string) $m['error'] ] );
        }

        // To the typed address ONLY: no firm, no CC, and a banner so it can never pass for the real thing.
        $headers = [];
        foreach ( (array) $m['headers'] as $h ) {
            if ( stripos( $h, 'Reply-To:' ) === 0 ) {
                $headers[] = $h;
            }
        }
        $banner = '*** TEST — sent only to ' . $to . '. The real email goes to ' . (string) $m['to'] . ' when you send. ***';
        try {
            $ok = MyNJILGA_Invoice_Sender::deliver( $to, '[TEST] ' . (string) $m['subject'], $m, $headers, $banner );
        } catch ( \Throwable $e ) {
            $ok = false;
        }
        $back( [ 'msg' => $ok ? 'email_test_sent' : 'error', 'to' => $to, 'detail' => $ok ? '' : 'The test could not be sent — the site\'s mail isn\'t working. Fix that before sending to firms.' ] );
    }

    /** The review screen's Send: queue the confirmed invoices to go out in the background. */
    public static function handle_email_send(): void {
        self::guard( self::ACTION_EMAIL_SEND );
        $duesYear = self::post_year();
        $token    = isset( $_POST['batch'] ) ? sanitize_key( wp_unslash( (string) $_POST['batch'] ) ) : '';
        $batch    = self::email_batch( $token );
        $live     = MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE;
        $as       = self::resend_as( isset( $_POST['resend_as'] ) ? (string) wp_unslash( $_POST['resend_as'] ) : '' );

        $fail = static function ( string $why ) use ( $duesYear, $token, $as ): void {
            wp_safe_redirect( self::email_review_url( $duesYear, $token, [ 'msg' => 'error', 'detail' => $why, 'as' => $as ] ) );
            exit;
        };
        if ( empty( $_POST['confirm'] ) ) {
            $fail( 'Tick the box to confirm, then send.' );
        }
        if ( ! $batch || (int) $batch['year'] !== $duesYear || (bool) $batch['live'] !== $live ) {
            $fail( 'This selection has expired, or was made in the other Stripe mode — go back and generate the emails again.' );
        }
        if ( ! $live ) {
            $fail( 'Stripe is in Test mode, so nothing is sent to firms. Switch to Live first.' );
        }

        // What the review screen listed — never "whatever is in the batch" or
        // "whatever is emailed by now": a firm the screen left out, or showed
        // as not emailed yet, is never re-sent by this click.
        $posted = static function ( string $key ) use ( $batch ): array {
            $ids = ( isset( $_POST[ $key ] ) && is_array( $_POST[ $key ] ) ) ? array_map( 'intval', wp_unslash( $_POST[ $key ] ) ) : [];
            return array_values( array_intersect( array_unique( $ids ), array_map( 'intval', $batch['ids'] ) ) );
        };
        // Not any an open scheduled send is waiting to email (it may have
        // been set up since this screen was read): those go at its turn.
        $sendIds = MyNJILGA_Email_Run::not_scheduled( $posted( 'send_ids' ), MyNJILGA_Launch_Schedule::waiting_ids( MyNJILGA_Launch_Schedule::get( $duesYear ), $live ) );
        $resend  = [];
        if ( ! empty( $_POST['resend'] ) && isset( $_POST['resend_at'] ) && is_array( $_POST['resend_at'] ) ) {
            $shownAt = [];
            foreach ( wp_unslash( $_POST['resend_at'] ) as $id => $at ) {
                $shownAt[ (int) $id ] = (string) $at;
            }
            $inBatch = array_map( 'intval', $batch['ids'] );
            foreach ( MyNJILGA_Dues_Invoice_Table::get_many( array_intersect( array_keys( $shownAt ), $inBatch ) ) as $r ) {
                if ( (string) ( $r->sent_at ?? '' ) === $shownAt[ (int) $r->id ] ) {
                    $resend[] = (int) $r->id;
                }
            }
        }
        if ( ! $sendIds && ! $resend ) {
            $fail( 'Nothing to send — every invoice here was left out, or already emailed and not ticked to send again.' );
        }
        $kind   = $as === 'reminder' ? MyNJILGA_Invoice_Sender::KIND_REMINDER : '';
        $result = MyNJILGA_Email_Run::queue( array_merge( $sendIds, $resend ), $resend, $duesYear, $live, $kind );
        if ( ! $result['ok'] ) {
            $fail( $result['error'] );
        }
        delete_transient( self::email_batch_key( $token ) );
        self::redirect( $duesYear, [ 'msg' => 'emails_queued', 'count' => $result['queued'] ] );
    }

    /**
     * The review screen's Schedule: hand the not-yet-emailed invoices it
     * listed to a scheduled send (MyNJILGA_Launch_Schedule) — exactly
     * those, and only if none has changed since the screen was read.
     */
    public static function handle_email_schedule(): void {
        self::guard( self::ACTION_EMAIL_SCHEDULE );
        $duesYear = self::post_year();
        $token    = isset( $_POST['batch'] ) ? sanitize_key( wp_unslash( (string) $_POST['batch'] ) ) : '';
        $batch    = self::email_batch( $token );
        $live     = MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE;
        $as       = self::resend_as( isset( $_POST['as'] ) ? (string) wp_unslash( $_POST['as'] ) : '' );

        $fail = static function ( string $why ) use ( $duesYear, $token, $as ): void {
            wp_safe_redirect( self::email_review_url( $duesYear, $token, [ 'msg' => 'error', 'detail' => rawurlencode( $why ), 'as' => $as ] ) );
            exit;
        };
        if ( empty( $_POST['confirm'] ) ) {
            $fail( 'Tick the box to confirm, then schedule.' );
        }
        if ( ! $batch || (int) $batch['year'] !== $duesYear || (bool) $batch['live'] !== $live ) {
            $fail( 'This selection has expired, or was made in the other Stripe mode — go back and generate the emails again.' );
        }
        if ( ! $live ) {
            $fail( 'Stripe is in Test mode, so nothing is sent to firms. Switch to Live first.' );
        }
        $blocker = self::schedule_blocker();
        if ( $blocker !== '' ) {
            $fail( wp_strip_all_tags( $blocker ) );
        }
        $norm = MyNJILGA_Launch_Schedule::normalize_options( (array) wp_unslash( $_POST ), time(), self::tz() ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
        if ( ! $norm['ok'] ) {
            $fail( $norm['error'] );
        }

        // Exactly what the screen listed as not emailed yet — and every one
        // of them still schedulable, or the person looks again first.
        $posted = ( isset( $_POST['send_ids'] ) && is_array( $_POST['send_ids'] ) ) ? array_map( 'intval', wp_unslash( $_POST['send_ids'] ) ) : [];
        $posted = array_values( array_intersect( array_unique( $posted ), array_map( 'intval', $batch['ids'] ) ) );
        if ( ! $posted ) {
            $fail( 'Nothing to schedule — every invoice here was left out or has been emailed already.' );
        }
        $pick = MyNJILGA_Email_Run::schedulable( array_values( MyNJILGA_Dues_Invoice_Table::get_many( $posted ) ), $duesYear, $live, current_time( 'mysql' ) );
        if ( $pick['dropped'] > 0 || count( $pick['ids'] ) !== count( $posted ) ) {
            $fail( sprintf( '%d of these invoices %s emailed, paid or changed since this screen was shown. Nothing was scheduled — look over the list again, then schedule.', max( 1, count( $posted ) - count( $pick['ids'] ) ), count( $posted ) - count( $pick['ids'] ) === 1 ? 'was' : 'were' ) );
        }

        $user = wp_get_current_user();
        $r    = MyNJILGA_Launch_Schedule::create( $duesYear, $norm['options'], true, (int) $user->ID, (string) $user->user_email, $pick['ids'] );
        if ( ! $r['ok'] ) {
            $fail( $r['error'] );
        }
        delete_transient( self::email_batch_key( $token ) );
        self::redirect( $duesYear, [ 'msg' => 'emails_scheduled', 'count' => count( $pick['ids'] ) ] );
    }

    public static function handle_downgrade(): void {
        self::guard( self::ACTION_DOWNGRADE );
        $duesYear = self::post_year();

        // Only the confirmation screen's form carries these.
        if ( empty( $_POST['confirmed'] ) || empty( $_POST['acknowledge'] ) ) {
            wp_safe_redirect( self::page_url( $duesYear, [ 'view' => 'downgrade' ] ) );
            exit;
        }

        $result = MyNJILGA_Downgrade_Sweep::run( $duesYear );

        self::redirect( $duesYear, [
            'msg'       => 'downgraded',
            'invoices'  => $result['invoices_swept'],
            'firms'     => $result['firms_swept'],
            'members'   => $result['members_downgraded'],
            'roles'     => $result['roles_removed'],
            'protected' => $result['protected'],
        ] );
    }

    public static function handle_reissue(): void {
        self::guard( self::ACTION_REISSUE );
        $result = MyNJILGA_Invoice_Reissue::run( isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0 );
        $year   = $result['year'] > 0 ? $result['year'] : self::post_year();
        if ( ! $result['ok'] ) {
            self::redirect( $year, [ 'msg' => 'error', 'detail' => $result['error'] ] );
        }
        self::redirect( $year, [ 'msg' => 'reissued' ] );
    }

    /** Resend Updated Invoice: void the firm's invoice, create the updated one, email it. */
    public static function handle_update(): void {
        self::guard( self::ACTION_UPDATE );
        $rowId = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
        $print = isset( $_POST['fingerprint'] ) ? sanitize_key( wp_unslash( (string) $_POST['fingerprint'] ) ) : '';
        $r     = MyNJILGA_Invoice_Update::run( $rowId, $print );
        $year  = $r['year'] > 0 ? $r['year'] : self::post_year();
        // Values are rawurlencoded: add_query_arg() does not encode them.
        if ( ! $r['ok'] ) {
            self::redirect( $year, [ 'msg' => 'error', 'detail' => rawurlencode( $r['error'] ) ] );
        }
        if ( $r['warning'] !== '' ) {
            self::redirect( $year, [ 'msg' => 'updated_warn', 'detail' => rawurlencode( $r['warning'] ), 'number' => rawurlencode( $r['number'] ) ] );
        }
        if ( in_array( $r['mail'], [ 'test', 'unsent' ], true ) ) {
            self::redirect( $year, [ 'msg' => 'updated_quiet', 'why' => $r['mail'], 'number' => rawurlencode( $r['number'] ) ] );
        }
        self::redirect( $year, [ 'msg' => 'updated', 'number' => rawurlencode( $r['number'] ) ] );
    }

    /**
     * Members without a firm → individual invoices (drafts, under No Invoice). The checked people,
     * or with "all" everyone who can have one and has none yet.
     */
    public static function handle_individual(): void {
        self::guard( self::ACTION_INDIVIDUAL );
        $year = self::post_year();
        $live = ( MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE );
        $ids  = [];
        if ( ! empty( $_POST['all'] ) ) {
            $ev = MyNJILGA_Individual_Invoicing::evaluate( $year, $live );
            foreach ( $ev['people'] as $id => $p ) {
                if ( $p['verdict']['code'] === MyNJILGA_Individual_Invoicing::BILL ) {
                    $ids[] = (int) $id;
                }
            }
            $ids = array_slice( $ids, 0, MyNJILGA_Individual_Invoicing::MAX_PER_ADD );
        } else {
            $posted = ( isset( $_POST['contact_ids'] ) && is_array( $_POST['contact_ids'] ) ) ? $_POST['contact_ids'] : [];
            $ids    = array_values( array_unique( array_filter( array_map( 'intval', $posted ) ) ) );
        }
        if ( ! $ids ) {
            self::redirect( $year, [ 'view' => 'nofirm', 'msg' => 'nothing' ] );
        }
        $r = MyNJILGA_Individual_Invoicing::add( $ids, $year, $live );
        self::store_errors( $r['skipped'] );
        self::redirect( $year, [
            'view'      => 'nofirm',
            'msg'       => $r['added'] + $r['refreshed'] > 0 ? 'individual_added' : 'individual_none',
            'added'     => $r['added'],
            'refreshed' => $r['refreshed'],
            'skipped'   => count( $r['skipped'] ),
        ] );
    }

    public static function handle_move_join(): void {
        self::guard( self::ACTION_MOVE_JOIN );
        $rowId  = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
        $result = MyNJILGA_Paid_Year_Move::move( $rowId );
        if ( ! $result['ok'] ) {
            self::redirect( self::post_year(), [ 'msg' => 'error', 'detail' => $result['error'] ] );
        }
        // On to the year it now counts toward.
        self::redirect( $result['to_year'], [ 'msg' => $result['join'] ? 'join_moved' : 'invoice_moved', 'n' => $result['members'] ] );
    }

    public static function handle_wipe(): void {
        self::guard( self::ACTION_WIPE );
        $duesYear = self::post_year();

        // Only the confirmation screen's form carries these, and the typed
        // year must be this year.
        $typed = isset( $_POST['confirm_year'] ) ? trim( (string) wp_unslash( $_POST['confirm_year'] ) ) : '';
        if ( empty( $_POST['confirmed'] ) || $typed !== (string) $duesYear ) {
            wp_safe_redirect( self::page_url( $duesYear, [ 'view' => 'wipe' ] ) );
            exit;
        }

        $live   = MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE;
        $result = MyNJILGA_Year_Wipe::run( $duesYear, $live );
        if ( ! $result['ok'] ) {
            self::redirect( $duesYear, [ 'view' => 'wipe', 'msg' => 'error', 'detail' => $result['error'] ] );
        }
        if ( $result['failed'] ) {
            set_transient( 'njilga_dues_errors_' . get_current_user_id(), $result['failed'], 60 );
        }

        // Back to the year itself if anything is left to look at, else to
        // the coming year — the one there is work to do in.
        $target = $result['failed'] ? $duesYear : MyNJILGA_Invoicing::default_dues_year();
        self::redirect( $target, [
            'msg'     => $result['failed'] ? 'wiped_partial' : 'wiped',
            'wiped_year' => $duesYear,
            'voided'  => $result['voided'],
            'deleted' => $result['deleted'],
            'firms'   => $result['firms'],
            'failed'  => count( $result['failed'] ),
            'kept'    => $result['kept'],
        ] );
    }

    /**
     * The whole-year "Sync with Stripe" button and every per-row
     * "Refresh" button post here — a `single` value scopes the sweep to
     * one invoice row, its absence (the header button) means the whole
     * year. A single synchronous POST + redirect + summary notice, same
     * as every other bulk action on this page — no progress bar/polling.
     */
    public static function handle_sync(): void {
        self::guard( self::ACTION_SYNC );
        $duesYear = self::post_year();

        $onlyRowId = isset( $_POST['single'] ) ? (int) $_POST['single'] : 0;
        $result    = MyNJILGA_Stripe_Reconciler::sync_year( $duesYear, null, $onlyRowId > 0 ? $onlyRowId : null );

        // A full-year sync also looks the other way down the road: an
        // invoice sitting in Stripe with no row here. Skipped for a
        // single-row Refresh, which has no business paging the whole
        // year's invoices at Stripe.
        $orphans     = 0;
        $orphanScanOk = 1;
        if ( $onlyRowId <= 0 ) {
            $scan = MyNJILGA_Stripe_Reconciler::scan_for_orphans( $duesYear );
            // An abandoned scan must not read as "none found" — that is
            // the difference between "Stripe holds nothing we don't" and
            // "we couldn't ask".
            $orphanScanOk = empty( $scan['ok'] ) ? 0 : 1;
            $orphans      = count( $scan['orphans'] );
        }

        self::redirect( $duesYear, [
            'msg'          => 'synced',
            'count'        => $result['checked'],
            'updated'      => $result['updated'],
            'attention'    => $result['needs_attention'],
            'orphans'      => $orphans,
            'orphan_scan'  => $orphanScanOk,
        ] );
    }

    /**
     * A single POST behind a JS confirm() (see void_button()) — voiding
     * ONE invoice is a small enough blast radius not to need a full
     * confirmation screen the way the downgrade sweep does.
     */
    public static function handle_void(): void {
        self::guard( self::ACTION_VOID );

        $rowId    = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
        $row      = $rowId > 0 ? MyNJILGA_Dues_Invoice_Table::get( $rowId ) : null;
        $duesYear = $row ? (int) $row->dues_year : self::post_year();

        if ( ! $row || ! in_array( $row->status, self::outstanding_statuses(), true ) ) {
            self::redirect( $duesYear, [ 'msg' => 'error', 'detail' => 'That invoice can\'t be voided right now.' ] );
        }

        $invoiceId = (string) ( $row->gateway_invoice_id ?? '' );
        if ( $invoiceId === '' ) {
            self::redirect( $duesYear, [ 'msg' => 'error', 'detail' => 'This invoice has no Stripe invoice id on file — cannot void it.' ] );
        }

        $result = MyNJILGA_Invoicing::gateway()->void_invoice( $invoiceId );
        if ( ! $result['ok'] ) {
            self::redirect( $duesYear, [ 'msg' => 'error', 'detail' => $result['error'] ?? MyNJILGA_Invoicing::gateway()->name() . ' could not void the invoice.' ] );
        }

        MyNJILGA_Dues_Invoice_Table::update_gateway_fields( (int) $row->id, [
            'status'    => MyNJILGA_Dues_Invoice_Table::STATUS_VOIDED,
            'voided_at' => current_time( 'mysql' ),
        ] );

        $actor = wp_get_current_user();
        MyNJILGA_Invoicing_Notes::log(
            (int) $row->fluentcrm_company_id,
            'Invoice voided',
            sprintf( 'The %d dues invoice was voided by %s.', $duesYear, ( $actor && $actor->display_name !== '' ) ? $actor->display_name : 'a staff member' )
        );

        self::redirect( $duesYear, [ 'msg' => 'voided_invoice' ] );
    }

    /** Record check: the review screen's confirm button. See MyNJILGA_Check_Payment for what it does and in what order. */
    public static function handle_check(): void {
        self::guard( self::ACTION_CHECK );
        $rowId = isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0;
        $raw   = [
            'check_number' => isset( $_POST['check_number'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['check_number'] ) ) : '',
            'received_on'  => isset( $_POST['received_on'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['received_on'] ) ) : '',
        ];
        $r    = MyNJILGA_Check_Payment::record( $rowId, $raw, ! empty( $_POST['send_receipt'] ), get_current_user_id() );
        $year = $r['year'] > 0 ? $r['year'] : self::post_year();
        // Values are rawurlencoded: add_query_arg() does not encode them.
        if ( ! $r['ok'] ) {
            // Back to the review screen when it was something staff typed, with the reason on top.
            self::redirect( $year, [ 'msg' => 'error', 'detail' => rawurlencode( $r['error'] ) ] );
        }
        self::redirect( $year, [
            'msg'     => $r['warning'] !== '' ? 'check_warn' : 'check_recorded',
            'cents'   => $r['amount_cents'],
            'receipt' => $r['receipt'],
            'to'      => rawurlencode( $r['to'] ),
            'detail'  => rawurlencode( $r['warning'] ),
        ] );
    }

    /** Email receipt / Resend receipt on a paid invoice. */
    public static function handle_receipt(): void {
        self::guard( self::ACTION_RECEIPT );
        $r    = MyNJILGA_Check_Payment::resend_receipt( isset( $_POST['row_id'] ) ? (int) $_POST['row_id'] : 0 );
        $year = $r['year'] > 0 ? $r['year'] : self::post_year();
        if ( ! $r['ok'] ) {
            self::redirect( $year, [ 'msg' => 'error', 'detail' => rawurlencode( $r['error'] ) ] );
        }
        self::redirect( $year, [ 'msg' => 'receipt_sent', 'to' => rawurlencode( $r['to'] ) ] );
    }

    // -------------------------------------------------------------------------
    // Handler helpers
    // -------------------------------------------------------------------------

    private static function guard( string $action ): void {
        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( 'Access denied.' );
        }
        check_admin_referer( $action );
    }

    /** How an invoice already emailed goes out again: 'reminder' (the default) or 'invoice'. Anything else is the default. */
    private static function resend_as( string $raw ): string {
        return sanitize_key( $raw ) === 'invoice' ? 'invoice' : 'reminder';
    }

    private static function post_year(): int {
        $year = isset( $_POST['dues_year'] ) ? (int) $_POST['dues_year'] : 0;
        return ( $year >= 2000 && $year <= 2100 ) ? $year : MyNJILGA_Invoicing::default_dues_year();
    }

    /** Same conversion MyNJILGA_Page_Settings::dollars_to_cents() uses for a posted price field. */
    private static function dollars_to_cents( $value ): int {
        $value = str_replace( [ ',', '$', ' ' ], '', (string) $value );
        return max( 0, (int) round( (float) $value * 100 ) );
    }

    /**
     * Selected row ids — or, with the "all" button, every row of the year
     * in the given status.
     *
     * @return array<int,int>
     */
    private static function post_ids( int $duesYear, string $statusForAll ): array {
        if ( ! empty( $_POST['all'] ) ) {
            $liveMode = ( MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE );
            return array_map( static function ( $r ) { return (int) $r->id; }, MyNJILGA_Dues_Invoice_Table::get_by_year( $duesYear, [ $statusForAll ], $liveMode ) );
        }
        $ids = ( isset( $_POST['row_ids'] ) && is_array( $_POST['row_ids'] ) ) ? $_POST['row_ids'] : [];
        return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
    }

    /**
     * Row ids for the create action: a single row (per-row button), every
     * ready row (the "all" button covers draft + approved), or a checkbox
     * selection.
     *
     * @return array<int,int>
     */
    private static function post_create_ids( int $duesYear ): array {
        if ( ! empty( $_POST['all'] ) ) {
            $liveMode = ( MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE );
            $rows     = MyNJILGA_Dues_Invoice_Table::get_by_year( $duesYear, [ MyNJILGA_Dues_Invoice_Table::STATUS_DRAFT, MyNJILGA_Dues_Invoice_Table::STATUS_APPROVED ], $liveMode );
            return array_map( static function ( $r ) { return (int) $r->id; }, $rows );
        }
        if ( isset( $_POST['single'] ) ) {
            $id = (int) $_POST['single'];
            return $id > 0 ? [ $id ] : [];
        }
        $ids = ( isset( $_POST['row_ids'] ) && is_array( $_POST['row_ids'] ) ) ? $_POST['row_ids'] : [];
        return array_values( array_unique( array_filter( array_map( 'intval', $ids ) ) ) );
    }

    private static function store_errors( array $errors ): void {
        if ( empty( $errors ) ) {
            return;
        }
        set_transient( 'njilga_dues_errors_' . get_current_user_id(), $errors, 60 );
    }

    private static function redirect( int $duesYear, array $args ): void {
        wp_safe_redirect( self::page_url( $duesYear, $args ) );
        exit;
    }
}
