<?php
/**
 * Stripe reconciler (Stripe migration phase 4) — keeps
 * `njilga_dues_invoices` aligned with Stripe when the webhook path
 * (class-stripe-webhook.php) didn't or hasn't yet: a delivery that never
 * arrived, arrived out of order, or was misconfigured before this
 * migration's webhook auto-provisioning ran. This class is the SAFETY
 * NET, not a second source of truth — it never constructs a raw Stripe
 * API call itself, only ever going through
 * MyNJILGA_Invoicing::gateway()->fetch_invoice(), exactly like every
 * other non-gateway class in this plugin.
 *
 * One algorithm, three entry points:
 *   - sync_year() / sync_row() (Part A) — the actual reconciliation logic,
 *     shared by every caller below so there is exactly one place that
 *     decides what "in sync" means.
 *   - register()/run_daily() (Part B) — a daily Action Scheduler job that
 *     walks every dues year with anything still open in Stripe's active
 *     mode.
 *   - the Invoicing page's "Sync with Stripe" header button and per-row
 *     "Refresh" action (Part C, wired in includes/class-page-invoicing.php)
 *     — a synchronous POST + redirect + summary notice, same shape as
 *     every other bulk action on that page.
 *
 * Design notes:
 *
 *   - Only rows in created/sent/processing are ever re-fetched — nothing
 *     to reconcile before an invoice exists in Stripe (draft/approved/
 *     excluded), and paid/downgraded/voided/uncollectible are already
 *     terminal from our side. The one exception is the "Stripe reports
 *     LESS paid than we think" guard inside sync_row() itself, which is
 *     why that check lives per-row rather than as a second query over
 *     paid rows: sync_row() already has both sides of the comparison in
 *     hand for whatever row it was asked to check.
 *
 *   - "Stripe wins for money facts" EXCEPT that one direction: this class
 *     will happily raise amount_paid_cents/amount_due_cents/stripe_status
 *     up to match Stripe, and will fire the same
 *     `njilga_stripe_invoice_paid` action the webhook uses when Stripe
 *     shows paid and we don't yet — but it will never silently lower a
 *     recorded payment. That always stops at a human via last_error.
 *
 *   - Settlement is never decided here. The missed-payment branch fires
 *     do_action( 'njilga_stripe_invoice_paid', ... ) — the exact same
 *     action MyNJILGA_Stripe_Webhook::handle_invoice_paid() fires — so
 *     MyNJILGA_Payment_Listener stays the one place that both writes the
 *     payment ledger and decides settlement, regardless of which path
 *     noticed the payment.
 */
class MyNJILGA_Stripe_Reconciler {

    const HOOK_DAILY = 'njilga_stripe_reconcile_daily';

    /**
     * Where scan_for_orphans() leaves its findings for the Setup page to
     * render. Keyed by mode ('live'/'test') so a test-mode scan never
     * overwrites what the live scan found, and vice versa.
     */
    const OPTION_ORPHANS = 'njilga_stripe_orphan_invoices';

    /**
     * A hard stop so a pagination bug at either end can never spin the
     * daily job: 20 pages of 100 is far more than a year of dues.
     */
    const ORPHAN_SCAN_MAX_PAGES = 20;

    // -------------------------------------------------------------------------
    // PART A — the sync algorithm
    // -------------------------------------------------------------------------

    /**
     * Reconciles every non-terminal (created/sent/processing) row for
     * $duesYear in the currently active Stripe mode against Stripe's own
     * view of each invoice.
     *
     * @param callable(string):void|null $progress Called after each
     *   invoice is checked with a short status string. Optional — a
     *   no-op default is used when omitted (the scheduled daily job has
     *   nothing to report progress to).
     * @param int|null $onlyRowId When given, restricts the sweep to this
     *   one invoice row (still subject to the same year/status/mode
     *   filter) — the Invoicing page's per-row "Refresh" action reuses
     *   this same method rather than duplicating sync_row()'s logic.
     * @return array{checked:int,updated:int,needs_attention:int,errors:array<int,string>}
     */
    public static function sync_year( int $duesYear, ?callable $progress = null, ?int $onlyRowId = null ): array {
        $result   = [ 'checked' => 0, 'updated' => 0, 'needs_attention' => 0, 'errors' => [] ];
        $progress = $progress ?? static function ( string $status ): void {};

        // Never worth re-fetching every non-terminal row against a Stripe
        // that isn't reachable right now — that would mass-flag every one
        // of them as "no longer exists" (fetch_invoice() returns null both
        // when an invoice is genuinely gone AND when there's no client to
        // ask), which is exactly the false alarm this guard avoids. A soft
        // readiness warning (e.g. no webhook on file) is deliberately NOT
        // checked here — a broken webhook is precisely the situation this
        // class exists to backstop.
        $gateway = MyNJILGA_Invoicing::gateway();
        if ( ! $gateway->is_available() ) {
            $result['errors'][] = $gateway->name() . ' is not connected — nothing to reconcile against.';
            return $result;
        }

        $livemode = ( MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE );
        $rows     = MyNJILGA_Dues_Invoice_Table::get_by_year( $duesYear, [
            MyNJILGA_Dues_Invoice_Table::STATUS_CREATED,
            MyNJILGA_Dues_Invoice_Table::STATUS_SENT,
            MyNJILGA_Dues_Invoice_Table::STATUS_PROCESSING,
        ], $livemode );

        foreach ( $rows as $row ) {
            if ( (bool) $row->livemode !== $livemode ) {
                continue; // A test-mode row while live is active, or vice versa.
            }
            if ( $onlyRowId !== null && (int) $row->id !== $onlyRowId ) {
                continue;
            }
            // Online-join rows answer to their Checkout Session, not to an
            // invoice this class could re-fetch — MyNJILGA_Join_Fulfillment::
            // sweep() is their reconciler (run from run_daily() below).
            if ( (string) ( $row->invoice_kind ?? '' ) === MyNJILGA_Dues_Snapshot::KIND_JOIN ) {
                continue;
            }

            $result['checked']++;

            try {
                $outcome = self::sync_row( $row );
                if ( $outcome['updated'] ) {
                    $result['updated']++;
                } elseif ( $outcome['needs_attention'] ) {
                    $result['needs_attention']++;
                }
                $progress( $outcome['note'] );
            } catch ( \Throwable $e ) {
                // One bad row's unexpected failure must never abort the
                // rest of the sweep.
                $message = sprintf(
                    '%s (invoice row #%d): %s',
                    MyNJILGA_Dues_Snapshot::company_name( $row ),
                    (int) $row->id,
                    $e->getMessage()
                );
                $result['errors'][] = $message;
                $progress( $message );
            }
        }

        return $result;
    }

    /**
     * PURE: the money columns a row carries once Stripe has it as paid —
     * the same four the invoice.paid webhook writes, from the same Stripe
     * fields. primary_method is left out when unknown rather than blanked.
     *
     * The balance still owed is Stripe's amount_REMAINING, never
     * amount_due: amount_due stays at the invoice's full amount after it is
     * paid (fetch_invoice() exposes it as amount_due_cents), so writing it
     * would leave a paid invoice carrying its whole balance as outstanding.
     * An invoice Stripe reports as paid has nothing remaining, which is also
     * the answer when a swapped-in gateway doesn't supply the figure.
     *
     * @param array<string,mixed> $fetched fetch_invoice()'s result.
     * @return array<string,mixed>
     */
    public static function settled_row_fields( array $fetched, string $method ): array {
        $fields = [
            'amount_paid_cents' => (int) ( $fetched['amount_paid_cents'] ?? 0 ),
            'amount_due_cents'  => (int) ( $fetched['amount_remaining_cents'] ?? 0 ),
            'stripe_status'     => (string) ( $fetched['stripe_status'] ?? '' ),
        ];
        if ( $method !== '' ) {
            $fields['primary_method'] = $method;
        }
        return $fields;
    }

    /**
     * Reconciles ONE invoice row against Stripe. Public so the per-row
     * "Refresh" path and sync_year() share exactly this logic — see the
     * class docblock's design notes for what each divergence does.
     *
     * @return array{updated:bool,needs_attention:bool,note:string}
     */
    public static function sync_row( object $invoiceRow ): array {
        $rowId = (int) $invoiceRow->id;
        $name  = MyNJILGA_Dues_Snapshot::company_name( $invoiceRow );

        $invoiceId = (string) ( $invoiceRow->gateway_invoice_id ?? '' );
        $fetched   = MyNJILGA_Invoicing::gateway()->fetch_invoice( $invoiceId );

        if ( $fetched === null ) {
            MyNJILGA_Dues_Invoice_Table::set_error(
                $rowId,
                'This invoice no longer exists in Stripe — it may have been deleted as an abandoned draft. Review and consider recreating it.'
            );
            return [
                'updated'         => false,
                'needs_attention' => true,
                'note'            => sprintf( '%s: invoice not found in Stripe — flagged for review.', $name ),
            ];
        }

        $stripeStatus  = (string) ( $fetched['stripe_status'] ?? '' );
        $stripeAmtPaid = (int) ( $fetched['amount_paid_cents'] ?? 0 );
        $stripeAmtDue  = (int) ( $fetched['amount_due_cents'] ?? 0 );

        $rowStatus     = (string) $invoiceRow->status;
        $rowStripeStat = (string) ( $invoiceRow->stripe_status ?? '' );
        $rowAmtPaid    = (int) $invoiceRow->amount_paid_cents;
        $rowAmtDue     = (int) $invoiceRow->amount_due_cents;

        $stripeSaysPaid = ( $stripeStatus === 'paid' );
        $missedPayment  = ( $stripeSaysPaid && $rowStatus !== MyNJILGA_Dues_Invoice_Table::STATUS_PAID );

        $diverges = $missedPayment
            || ( $stripeStatus !== $rowStripeStat )
            || ( $stripeAmtPaid !== $rowAmtPaid )
            || ( $stripeAmtDue !== $rowAmtDue );

        if ( ! $diverges ) {
            return [ 'updated' => false, 'needs_attention' => false, 'note' => sprintf( '%s: already in sync.', $name ) ];
        }

        // 3a — missed-webhook safety net: Stripe shows paid, we don't yet.
        if ( $missedPayment ) {
            // A payment staff recorded here ("Record check") whose Stripe
            // close-out or settlement was cut short is already in the
            // ledger: settle it, but book no second payment or off-Stripe
            // total (the same guard the webhook applies).
            $booked = ! empty( $fetched['paid_out_of_band'] )
                ? MyNJILGA_Dues_Payments_Table::find_payment( self::best_effort_object_id( $fetched, $invoiceId ) )
                : null;
            if ( $booked ) {
                $payment       = [];
                $settledMethod = (string) $booked->method;
                MyNJILGA_Dues_Invoice_Table::update_gateway_fields( $rowId, [
                    'paid_off_stripe_cents' => MyNJILGA_Stripe_Webhook::repaired_off_stripe_cents( (int) ( $invoiceRow->paid_off_stripe_cents ?? 0 ), (int) $booked->amount_cents ),
                ] );
            } elseif ( ! empty( $fetched['paid_out_of_band'] ) ) {
                // The same case the webhook handles: closed out with
                // Stripe's own "Mark as paid" rather than through this
                // plugin. Resolved identically — same amount rule, same
                // label, same off-Stripe accounting — because the webhook
                // and this sweep can both notice the SAME settlement and
                // must not describe it differently.
                $offStripeCents = MyNJILGA_Stripe_Webhook::off_stripe_amount_cents( $rowAmtDue, $stripeAmtPaid );

                $paidAt     = (int) ( $fetched['status_transitions']['paid_at'] ?? 0 );
                $occurredAt = $paidAt > 0 ? gmdate( 'Y-m-d H:i:s', $paidAt ) : current_time( 'mysql' );

                $payment = [
                    'stripe_object_id' => self::best_effort_object_id( $fetched, $invoiceId ),
                    'kind'             => MyNJILGA_Dues_Payments_Table::KIND_PAYMENT,
                    'method'           => 'other',
                    'amount_cents'     => $offStripeCents,
                    'status'           => 'succeeded',
                    'occurred_at'      => $occurredAt,
                    'reference'        => MyNJILGA_Stripe_Webhook::MARKED_PAID_IN_STRIPE,
                    'raw'              => wp_json_encode( [ 'reconciled_by' => 'MyNJILGA_Stripe_Reconciler', 'at' => current_time( 'mysql' ) ] ),
                ];

                MyNJILGA_Dues_Invoice_Table::update_gateway_fields( $rowId, [
                    'paid_off_stripe_cents' => (int) ( $invoiceRow->paid_off_stripe_cents ?? 0 ) + $offStripeCents,
                ] );
                $settledMethod = 'other';
            } else {
                $detail        = self::best_effort_payment_detail( $fetched );
                $settledMethod = (string) $detail['method'];
                $payment = [
                    'stripe_object_id' => self::best_effort_object_id( $fetched, $invoiceId ),
                    'kind'             => MyNJILGA_Dues_Payments_Table::KIND_PAYMENT,
                    'method'           => $detail['method'],
                    'amount_cents'     => $stripeAmtPaid,
                    'status'           => 'succeeded',
                    'occurred_at'      => current_time( 'mysql' ),
                    'card_brand'       => $detail['card_brand'],
                    'last4'            => $detail['last4'],
                    'bank_name'        => $detail['bank_name'],
                    'receipt_url'      => $detail['receipt_url'],
                    'raw'              => wp_json_encode( [ 'reconciled_by' => 'MyNJILGA_Stripe_Reconciler', 'at' => current_time( 'mysql' ) ] ),
                ];
            }

            // settle() itself (reached through this action) doesn't set
            // last_synced_at — stamp it here so it ends up set either way.
            MyNJILGA_Dues_Invoice_Table::update_gateway_fields( $rowId, [ 'last_synced_at' => current_time( 'mysql' ) ] );

            // The SAME trigger surface the webhook uses — never call
            // MyNJILGA_Payment_Listener::settle() directly, so there
            // remains exactly one place that decides settlement.
            do_action( 'njilga_stripe_invoice_paid', $invoiceId, $payment );

            // What the webhook records after settling, and for the same
            // reason: a settled row is terminal and never re-synced, so
            // whatever is written here is what the Payments ledger and the
            // Dashboard will say about this invoice forever. Without it the
            // row read "paid" with $0 paid and the full amount still due,
            // overstating Outstanding and understating Collected.
            MyNJILGA_Dues_Invoice_Table::update_gateway_fields( $rowId, self::settled_row_fields( $fetched, $settledMethod ) );

            return [ 'updated' => true, 'needs_attention' => false, 'note' => sprintf( '%s: found a missed payment — settled.', $name ) ];
        }

        // 3b, EXCEPTION — never auto-lower a recorded payment. Stripe
        // wins for money facts in every OTHER direction; this is the one
        // deliberate holdout, forced in front of a human instead.
        if ( $stripeAmtPaid < $rowAmtPaid ) {
            MyNJILGA_Dues_Invoice_Table::set_error( $rowId, sprintf(
                'Stripe now reports %s paid on this invoice — less than the %s already recorded here. This was not applied automatically; review before making any change.',
                MyNJILGA_Invoicing::money( $stripeAmtPaid ),
                MyNJILGA_Invoicing::money( $rowAmtPaid )
            ) );
            return [
                'updated'         => false,
                'needs_attention' => true,
                'note'            => sprintf( '%s: Stripe reports less paid than recorded — flagged for review.', $name ),
            ];
        }

        // 3b — ordinary drift: still open, or paid on both sides with the
        // cents/status differing. Only the columns that actually changed
        // are written.
        $fields = [ 'last_synced_at' => current_time( 'mysql' ) ];
        if ( $stripeAmtPaid !== $rowAmtPaid ) {
            $fields['amount_paid_cents'] = $stripeAmtPaid;
        }
        if ( $stripeAmtDue !== $rowAmtDue ) {
            $fields['amount_due_cents'] = $stripeAmtDue;
        }
        if ( $stripeStatus !== $rowStripeStat ) {
            $fields['stripe_status'] = $stripeStatus;
        }
        // paid_off_stripe_cents is deliberately NOT synced from Stripe.
        // It is written where the off-Stripe money is actually known —
        // when staff record a check/wire/cash here — and Stripe has no
        // dependable field to check it against, so reading one back would
        // mean overwriting a figure we know with a guess we don't.
        $method = self::best_effort_payment_detail( $fetched )['method'];
        if ( $method !== '' && $method !== (string) ( $invoiceRow->primary_method ?? '' ) ) {
            $fields['primary_method'] = $method;
        }

        MyNJILGA_Dues_Invoice_Table::update_gateway_fields( $rowId, $fields );

        return [ 'updated' => true, 'needs_attention' => false, 'note' => sprintf( '%s: updated from Stripe.', $name ) ];
    }

    /**
     * Best-effort card/bank detail from fetch_invoice()'s return shape — a
     * reduced version of what the webhook's own invoice.paid handler
     * builds (class-stripe-webhook.php's resolve_payment_method_detail());
     * fetch_invoice() doesn't carry every field the raw webhook payload
     * does, so this makes do with whatever payment_intent/charge detail
     * happens to be present. 'method' defaults to 'other' when nothing
     * recognizable is present — it must never be left blank, since the
     * payment ledger's `method` column is NOT NULL.
     *
     * @param array<string,mixed> $fetched
     * @return array{method:string,card_brand:?string,last4:?string,bank_name:?string,receipt_url:?string}
     */
    private static function best_effort_payment_detail( array $fetched ): array {
        $detail = [ 'method' => 'other', 'card_brand' => null, 'last4' => null, 'bank_name' => null, 'receipt_url' => null ];

        $charge = self::best_effort_charge( $fetched );
        if ( $charge === null ) {
            return $detail;
        }

        $pmDetails = is_array( $charge['payment_method_details'] ?? null ) ? $charge['payment_method_details'] : [];
        $type      = (string) ( $pmDetails['type'] ?? '' );

        if ( $type === 'card' && is_array( $pmDetails['card'] ?? null ) ) {
            $detail['method']     = 'card';
            $detail['card_brand'] = isset( $pmDetails['card']['brand'] ) ? (string) $pmDetails['card']['brand'] : null;
            $detail['last4']      = isset( $pmDetails['card']['last4'] ) ? (string) $pmDetails['card']['last4'] : null;
        } elseif ( $type === 'us_bank_account' && is_array( $pmDetails['us_bank_account'] ?? null ) ) {
            $detail['method']    = 'us_bank_account';
            $detail['bank_name'] = isset( $pmDetails['us_bank_account']['bank_name'] ) ? (string) $pmDetails['us_bank_account']['bank_name'] : null;
            $detail['last4']     = isset( $pmDetails['us_bank_account']['last4'] ) ? (string) $pmDetails['us_bank_account']['last4'] : null;
        } elseif ( $type !== '' ) {
            $detail['method'] = $type;
        }

        if ( isset( $charge['receipt_url'] ) ) {
            $detail['receipt_url'] = (string) $charge['receipt_url'];
        }

        return $detail;
    }

    /**
     * The expanded Charge object behind fetch_invoice()'s payment_intent,
     * when there is one to find. null when nothing usable is present —
     * every caller must tolerate that (best-effort only).
     *
     * @param array<string,mixed> $fetched
     * @return array<string,mixed>|null
     */
    private static function best_effort_charge( array $fetched ): ?array {
        $pi = $fetched['payment_intent'] ?? null;
        if ( ! is_array( $pi ) ) {
            return null;
        }
        if ( isset( $pi['latest_charge'] ) && is_array( $pi['latest_charge'] ) ) {
            return $pi['latest_charge'];
        }
        if ( isset( $pi['charges']['data'][0] ) && is_array( $pi['charges']['data'][0] ) ) {
            return $pi['charges']['data'][0];
        }
        return null;
    }

    /**
     * Best identifier for the payment ledger's `stripe_object_id` column:
     * the charge id when we have one, else the payment_intent id, else
     * falling back to the invoice id itself — same preference order as
     * the webhook's own invoice.paid handler, so a payment recorded here
     * and later confirmed by a (delayed) webhook delivery collide on the
     * same duplicate-safe key instead of double-recording.
     *
     * @param array<string,mixed> $fetched
     */
    private static function best_effort_object_id( array $fetched, string $invoiceId ): string {
        $charge = self::best_effort_charge( $fetched );
        if ( is_array( $charge ) && isset( $charge['id'] ) && (string) $charge['id'] !== '' ) {
            return (string) $charge['id'];
        }

        $pi = $fetched['payment_intent'] ?? null;
        if ( is_array( $pi ) && isset( $pi['id'] ) && (string) $pi['id'] !== '' ) {
            return (string) $pi['id'];
        }
        if ( is_string( $pi ) && $pi !== '' ) {
            return $pi;
        }

        return $invoiceId;
    }

    // -------------------------------------------------------------------------
    // PART A.2 — the other direction: invoices in Stripe with no row here
    // -------------------------------------------------------------------------

    /**
     * sync_year() walks OUR rows and asks Stripe about each. That can only
     * ever find drift on invoices we already know about — an invoice that
     * exists in Stripe with no row here is invisible to it, and that is
     * the dangerous direction: a firm can pay an invoice this plugin will
     * never notice, never settle membership for, and never show in the
     * ledger. It happens when create_order() finalized at Stripe and the
     * local write then failed, or when a row is lost afterwards.
     *
     * So: page every invoice Stripe has tagged as ours for the year, in
     * the active mode, and record the ones whose id matches no row. The
     * findings go in an option for the Setup page to render — there is no
     * row to hang a last_error on, which is the whole point.
     *
     * SCOPE, precisely: the search matches on the metadata create_order()
     * writes (source + njilga_dues_year), so this finds invoices THIS
     * PLUGIN created and then lost track of. An invoice typed by hand
     * into the Stripe Dashboard carries none of that metadata and is not
     * found here — detecting those would mean trawling every invoice on
     * the account, most of which have nothing to do with dues.
     *
     * Deliberately NOT called from sync_year(): that runs per-row from the
     * Invoicing page's Refresh button too, and this is a whole-year scan
     * of a separate API. The daily job and the manual full sync call it.
     *
     * @return array{ok:bool,scanned:int,orphans:array<int,array<string,mixed>>,error:string}
     */
    public static function scan_for_orphans( int $duesYear ): array {
        $out = [ 'ok' => false, 'scanned' => 0, 'orphans' => [], 'error' => '' ];

        $gateway = MyNJILGA_Invoicing::gateway();
        if ( ! $gateway->is_available() ) {
            $out['error'] = $gateway->name() . ' is not connected — nothing to scan.';
            return $out;
        }

        $livemode = ( MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE );

        // Every id we know about for this year and mode, in ANY status —
        // a paid or voided row is still perfectly well accounted for, so
        // matching only open rows would report half the year as orphaned.
        $known = [];
        foreach ( MyNJILGA_Dues_Invoice_Table::get_by_year( $duesYear, [], $livemode ) as $row ) {
            $id = (string) ( $row->gateway_invoice_id ?? '' );
            if ( $id !== '' ) {
                $known[ $id ] = true;
            }
        }

        $cursor = null;
        $pages  = 0;
        do {
            $page = $gateway->list_our_invoices( $duesYear, $cursor );

            // A page that didn't come back (rate limit, 5xx, transport
            // failure, a key just rotated) makes the whole comparison
            // meaningless: what we have is no longer "everything Stripe
            // holds", so anything missing from it is not evidence of an
            // orphan and — far worse — an EMPTY result is not evidence
            // that a previously-found orphan has been resolved. Abandon
            // the scan with what we know, and leave the stored report
            // exactly as the last successful scan left it.
            if ( empty( $page['ok'] ) ) {
                $out['error'] = sprintf(
                    'Could not read %d\'s invoices from Stripe — the check was abandoned and the previous result left untouched.',
                    $duesYear
                );
                return $out;
            }

            foreach ( $page['invoices'] as $invoice ) {
                $id = (string) ( $invoice['id'] ?? '' );
                if ( $id === '' ) {
                    continue;
                }
                $out['scanned']++;

                // Stripe's search index is eventually consistent, so a
                // just-created invoice can be missing from these results
                // — which only ever UNDER-reports orphans, never invents
                // one. A draft is skipped outright: create_order()
                // deletes its own abandoned drafts, and a draft has
                // collected nothing. So is a voided one: it can never
                // collect anything, and a wiped year
                // (MyNJILGA_Year_Wipe) leaves exactly those behind.
                $stripeStatus = (string) ( $invoice['status'] ?? '' );
                if ( isset( $known[ $id ] ) || $stripeStatus === 'draft' || $stripeStatus === 'void' ) {
                    continue;
                }
                // Its Stripe metadata still names this year, but staff
                // counted it toward another (MyNJILGA_Paid_Year_Move): it
                // has a row, just not in this year.
                if ( MyNJILGA_Dues_Invoice_Table::get_by_order_id( $id ) ) {
                    continue;
                }

                $out['orphans'][] = [
                    'id'          => $id,
                    'number'      => (string) ( $invoice['number'] ?? '' ),
                    'status'      => (string) ( $invoice['status'] ?? '' ),
                    'total_cents' => (int) ( $invoice['total'] ?? 0 ),
                    'paid_cents'  => (int) ( $invoice['amount_paid'] ?? 0 ),
                    'customer'    => (string) ( $invoice['customer_name'] ?? ( $invoice['customer_email'] ?? '' ) ),
                    'hosted_url'  => (string) ( $invoice['hosted_invoice_url'] ?? '' ),
                    'row_id_meta' => (int) ( $invoice['metadata']['njilga_row_id'] ?? 0 ),
                ];
            }

            $cursor = $page['next_cursor'];
            $pages++;
        } while ( ! empty( $page['has_more'] ) && $cursor !== null && $pages < self::ORPHAN_SCAN_MAX_PAGES );

        // Hitting the cap means the same thing as a failed page: the set
        // is partial, so it can neither prove an orphan nor clear one.
        if ( ! empty( $page['has_more'] ) && $cursor !== null ) {
            $out['error'] = sprintf(
                'Stripe holds more than %d pages of %d invoices — the check was abandoned and the previous result left untouched.',
                self::ORPHAN_SCAN_MAX_PAGES,
                $duesYear
            );
            return $out;
        }

        // Only a scan that read every page gets to speak for the year.
        $out['ok'] = true;
        self::record_orphans( $duesYear, $livemode, $out['orphans'] );

        return $out;
    }

    /**
     * Merge one year's findings into the stored per-mode report, replacing
     * whatever that year said last time (an orphan that has since been
     * reconciled must disappear, not linger forever).
     *
     * @param array<int,array<string,mixed>> $orphans
     */
    private static function record_orphans( int $duesYear, bool $livemode, array $orphans ): void {
        $stored = get_option( self::OPTION_ORPHANS, [] );
        $stored = is_array( $stored ) ? $stored : [];
        $key    = $livemode ? 'live' : 'test';

        $modeReport = isset( $stored[ $key ] ) && is_array( $stored[ $key ] ) ? $stored[ $key ] : [];
        $years      = isset( $modeReport['years'] ) && is_array( $modeReport['years'] ) ? $modeReport['years'] : [];

        if ( empty( $orphans ) ) {
            unset( $years[ (string) $duesYear ] );
        } else {
            $years[ (string) $duesYear ] = $orphans;
        }

        $stored[ $key ] = [
            'checked_at' => current_time( 'mysql' ),
            'years'      => $years,
        ];
        update_option( self::OPTION_ORPHANS, $stored, false );
    }

    /**
     * The stored orphan report for the active mode, for the Setup page.
     *
     * @return array{checked_at:string,years:array<string,array<int,array<string,mixed>>>}
     */
    public static function orphan_report(): array {
        $stored = get_option( self::OPTION_ORPHANS, [] );
        $stored = is_array( $stored ) ? $stored : [];
        $key    = ( MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE ) ? 'live' : 'test';
        $report = isset( $stored[ $key ] ) && is_array( $stored[ $key ] ) ? $stored[ $key ] : [];

        return [
            'checked_at' => (string) ( $report['checked_at'] ?? '' ),
            'years'      => isset( $report['years'] ) && is_array( $report['years'] ) ? $report['years'] : [],
        ];
    }

    // -------------------------------------------------------------------------
    // PART B — scheduled daily job
    // -------------------------------------------------------------------------

    public static function register(): void {
        add_action( self::HOOK_DAILY, [ __CLASS__, 'run_daily' ] );

        // register() runs while this plugin's file is being included —
        // BEFORE Action Scheduler exists. AS defines its functions at
        // plugins_loaded:1, and even then as_has_scheduled_action() and
        // as_schedule_recurring_action() refuse to do anything (false / 0)
        // until its data store is up on `init`. Scheduling from here
        // therefore never happened: the guard below simply read "no
        // Action Scheduler yet" and the daily reconcile, the join sweep and
        // the event-log prune were never queued. AS announces readiness
        // with `action_scheduler_init`, so schedule from that — and right
        // away if it has somehow already fired.
        //
        // The callback takes NO arguments and is registered for none (the
        // 0 below): WordPress hands the callbacks of an action that was fired
        // without arguments one empty string, so hooking a method that
        // declares a typed parameter fatals with a TypeError on every request
        // (see schedule_daily()).
        add_action( 'action_scheduler_init', [ __CLASS__, 'schedule_daily' ], 10, 0 );
        if ( did_action( 'action_scheduler_init' ) ) {
            self::schedule_daily();
        }
        // No inline fallback when Action Scheduler isn't available at all
        // — there's no reasonable substitute for a genuinely recurring
        // job the way there is for a one-shot chunk, so this degrades to
        // "the manual Sync button is the only reconciliation path,"
        // matching how other Action-Scheduler-optional code in this
        // plugin already behaves.
    }

    /**
     * The `action_scheduler_init` callback — the ONLY thing WordPress calls.
     *
     * Deliberately has no parameters. WordPress passes an empty string to the
     * callbacks of an action fired without arguments, so a hooked method that
     * declares a typed parameter (as ensure_scheduled()'s injectable
     * `?callable` ones do) throws a TypeError on every page load. Keep the
     * injectable method out of the hook.
     */
    public static function schedule_daily(): void {
        self::ensure_scheduled();
    }

    /**
     * Queue the daily job once. Idempotent — runs on every request after
     * Action Scheduler is ready, and does nothing while one is already
     * scheduled. The two Action Scheduler calls are parameters only so a
     * test can supply them.
     *
     * Reuses MyNJILGA_Invoice_Creator's Action Scheduler group — the same
     * 'njilga-dues' string every other background job in this plugin runs
     * under — rather than retyping the literal.
     *
     * @param callable|null $hasScheduled fn( string $hook, string $group ): bool
     * @param callable|null $schedule     fn( int $firstRun, int $interval, string $hook, string $group ): int|string|false
     * @return bool Whether the job is (now) scheduled.
     */
    public static function ensure_scheduled( ?callable $hasScheduled = null, ?callable $schedule = null ): bool {
        if ( $hasScheduled === null ) {
            if ( ! function_exists( 'as_has_scheduled_action' ) ) {
                return false;
            }
            $hasScheduled = static function ( string $hook, string $group ): bool {
                return (bool) as_has_scheduled_action( $hook, null, $group );
            };
        }
        if ( $schedule === null ) {
            if ( ! function_exists( 'as_schedule_recurring_action' ) ) {
                return false;
            }
            $schedule = static function ( int $firstRun, int $interval, string $hook, string $group ) {
                return as_schedule_recurring_action( $firstRun, $interval, $hook, [], $group );
            };
        }

        try {
            $group = MyNJILGA_Invoice_Creator::AS_GROUP;
            if ( $hasScheduled( self::HOOK_DAILY, $group ) ) {
                return true;
            }
            return (bool) $schedule( time() + 300, 86400, self::HOOK_DAILY, $group );
        } catch ( \Throwable $e ) {
            // Never let housekeeping scheduling break a page load.
            return false;
        }
    }

    /**
     * Action Scheduler callback: reconciles every dues year that still has
     * anything non-terminal in the active mode, then prunes the Stripe
     * event log.
     */
    public static function run_daily(): void {
        try {
            $livemode = ( MyNJILGA_Stripe_Connection::active_mode() === MyNJILGA_Stripe_Connection::MODE_LIVE );
            $years    = MyNJILGA_Dues_Invoice_Table::years_with_status( [
                MyNJILGA_Dues_Invoice_Table::STATUS_CREATED,
                MyNJILGA_Dues_Invoice_Table::STATUS_SENT,
                MyNJILGA_Dues_Invoice_Table::STATUS_PROCESSING,
            ], $livemode );

            foreach ( $years as $year ) {
                self::sync_year( $year );
            }

            // Orphan scanning covers the current dues year even when it
            // has no open rows — the worst case for an orphan is a year
            // where the local write failed for EVERY invoice, which is
            // exactly the year that wouldn't appear in $years at all.
            $scanYears = $years;
            $current   = MyNJILGA_Invoicing::default_dues_year();
            if ( ! in_array( $current, $scanYears, true ) ) {
                $scanYears[] = $current;
            }
            foreach ( $scanYears as $year ) {
                self::scan_for_orphans( $year );
            }
        } catch ( \Throwable $e ) {
            // sync_year() already isolates per-row failures into its own
            // errors array; reaching here means something broader (e.g.
            // the DB itself unavailable) — never let that break the
            // Action Scheduler worker.
        }

        // Online joins: anything still waiting on Stripe, paid-but-not-
        // applied, or claimed by a run that died — and student documents
        // from joins that never became memberships.
        try {
            if ( class_exists( 'MyNJILGA_Join_Fulfillment' ) ) {
                MyNJILGA_Join_Fulfillment::sweep();
                MyNJILGA_Join_Fulfillment::purge_documents();
            }
        } catch ( \Throwable $e ) {
            // Per-join isolation lives inside sweep(); this is the backstop.
        }

        // The spec's weekly event-log prune, folded into this existing
        // daily job rather than standing up a second cron for one cheap,
        // idempotent operation — pruning something already pruned
        // recently costs one no-op DELETE.
        try {
            MyNJILGA_Stripe_Events_Table::prune_older_than( 180 );
        } catch ( \Throwable $e ) {
            // Best-effort housekeeping only.
        }
    }
}
