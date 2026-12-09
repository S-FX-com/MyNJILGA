<?php
/**
 * The payment receipt: the confirmation email the bill-to contact gets once an
 * invoice is paid and staff have recorded how (today: a check that reached the
 * office, see MyNJILGA_Check_Payment). Online card/ACH payers already get
 * Stripe's own receipt, so nothing here is sent for those on its own — but an
 * invoice closed out any other way can have its receipt emailed from the
 * Invoicing page ("Email receipt" / "Resend receipt").
 *
 * Like MyNJILGA_Invoice_Email, build() / build_html() are PURE (plain values in,
 * wording out) so the receipt's rules are unit-tested
 * (tests/PaymentReceiptTest.php). compose() gathers the values from the invoice
 * row and its ledgered payment; send() mails it through the same plumbing as the
 * invoice email (the shared mail pacer, the HTML + plain-text pair, the CC and
 * Reply-To policy from Settings → Dues & Billing) and stamps the row.
 *
 * The wording is deliberately built in rather than editable: a receipt is a
 * record of what was paid and for whom, and must always say so. The sign-off
 * follows the invoice email's custom closing, so both emails end the same way.
 */
class MyNJILGA_Payment_Receipt {

    /** The subject prefix of the email. */
    const SUBJECT_PREFIX = 'Receipt: ';

    /** The one retry after a mail refusal that did not reach anyone — see send(). */
    const SEND_ATTEMPTS = 2;

    // -------------------------------------------------------------------------
    // PURE — wording
    // -------------------------------------------------------------------------

    /**
     * How a payment is named in the receipt.
     *
     * @return array{phrase:string,label:string} phrase: "your check (#1042)"; label: "Check #1042"
     */
    public static function describe_method( string $method, string $reference = '' ): array {
        $ref = trim( $reference );
        switch ( $method ) {
            case 'check':
                return [
                    'phrase' => $ref !== '' ? sprintf( 'your check (#%s)', ltrim( $ref, '#' ) ) : 'your check',
                    'label'  => $ref !== '' ? 'Check #' . ltrim( $ref, '#' ) : 'Check',
                ];
            case 'wire':
                return [ 'phrase' => 'your wire transfer', 'label' => $ref !== '' ? 'Wire, ref ' . $ref : 'Wire transfer' ];
            case 'cash':
                return [ 'phrase' => 'your cash payment', 'label' => 'Cash' ];
        }
        return [ 'phrase' => 'your payment', 'label' => 'Payment' ];
    }

    /**
     * The opening: greeting, thanks, what was received, what it paid.
     *
     * @param array<string,mixed> $in build()'s input
     */
    public static function intro( array $in ): string {
        $name     = trim( (string) ( $in['name'] ?? '' ) );
        $firm     = trim( (string) ( $in['firm'] ?? '' ) );
        $year     = (int) ( $in['year'] ?? 0 );
        $label    = trim( (string) ( $in['assessment_label'] ?? '' ) );
        $number   = trim( (string) ( $in['invoice_number'] ?? '' ) );
        $date     = trim( (string) ( $in['received_on'] ?? '' ) );
        $isAssess = ! empty( $in['is_assessment'] );

        $what = $isAssess ? ( $label !== '' ? $label : 'assessment' ) . ' invoice' : 'membership dues invoice';
        $for  = sprintf( '%s %d NJILGA %s', $firm !== '' ? $firm . "'s" : 'your', $year, $what );

        return sprintf( '%s,', $name !== '' ? 'Hi ' . $name : 'Hello' )
            . "\n\n"
            . sprintf(
                'Thank you — we received %s for %s%s, paying %s%s in full.',
                (string) ( $in['paid_by'] ?? 'your payment' ),
                (string) ( $in['amount'] ?? '' ),
                $date !== '' ? ' on ' . $date : '',
                $for,
                $number !== '' ? ' (invoice ' . $number . ')' : ''
            );
    }

    /** @param array<string,mixed> $in */
    public static function subject( array $in ): string {
        $firm    = trim( (string) ( $in['firm'] ?? '' ) );
        $year    = (int) ( $in['year'] ?? 0 );
        $label   = trim( (string) ( $in['assessment_label'] ?? '' ) );
        $subject = ! empty( $in['is_assessment'] )
            ? sprintf( '%d NJILGA %s', $year, $label !== '' ? $label : 'Assessment' )
            : sprintf( '%d NJILGA Membership Dues', $year );
        // One line whatever a firm name contains: a newline in a subject is a header-injection vector.
        return trim( (string) preg_replace( '/\s+/', ' ', self::SUBJECT_PREFIX . $subject . ( $firm !== '' ? ' — ' . $firm : '' ) ) );
    }

    /**
     * The sign-off: the invoice email's custom closing if staff set one, else the built-in.
     *
     * @param array<string,mixed> $in
     */
    private static function closing( array $in ): string {
        $tpl = trim( (string) ( $in['closing_tpl'] ?? '' ) );
        if ( $tpl === '' ) {
            return "Thank you,\nNJILGA";
        }
        return trim( MyNJILGA_Invoice_Email::render( $tpl, MyNJILGA_Invoice_Email::vars( $in + [ 'total' => (string) ( $in['amount'] ?? '' ) ] ) ) );
    }

    /**
     * The receipt as plain text.
     *
     * Input:
     *   is_assessment    bool
     *   year             int
     *   firm             string  ('' = none: a member's own invoice)
     *   name             string  bill-to full name
     *   first_name       string
     *   assessment_label string
     *   amount           string  formatted, e.g. "$325.00"
     *   paid_by          string  describe_method()['phrase']
     *   method_label     string  describe_method()['label']
     *   received_on      string  formatted date ('' = unknown)
     *   invoice_number   string  ('' = none)
     *   rows             array<int,array{name:string,item:string,amount:string}>
     *   note             string  "Everyone listed above is now current for 2027."
     *   closing_tpl      string  custom sign-off ('' = built-in)
     *
     * @param array<string,mixed> $in
     * @return array{subject:string,body:string}
     */
    public static function build( array $in ): array {
        $blocks = [ self::intro( $in ) ];

        $lines = [];
        foreach ( (array) ( $in['rows'] ?? [] ) as $r ) {
            $who     = trim( (string) ( $r['name'] ?? '' ) );
            $lines[] = sprintf( '  - %s%s — %s', $who !== '' ? $who . ': ' : '', (string) ( $r['item'] ?? '' ), (string) ( $r['amount'] ?? '' ) );
        }
        if ( $lines ) {
            $blocks[] = "This payment covers:\n" . implode( "\n", $lines );
        }
        $note = trim( (string) ( $in['note'] ?? '' ) );
        if ( $note !== '' ) {
            $blocks[] = $note;
        }
        $blocks[] = 'Please keep this email for your records.';
        $blocks[] = self::closing( $in );

        return [ 'subject' => self::subject( $in ), 'body' => implode( "\n\n", $blocks ) ];
    }

    /**
     * The receipt as email HTML, laid out like the invoice email (header image, heading, the
     * opening, a summary card, the sign-off). Tables and inline styles only. Input: build()'s,
     * plus logo_url / site_name / site_url / banner.
     *
     * @param array<string,mixed> $in
     */
    public static function build_html( array $in ): string {
        $e       = static function ( $v ): string { return htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8' ); };
        $year    = (int) ( $in['year'] ?? 0 );
        $firm    = trim( (string) ( $in['firm'] ?? '' ) );
        $label   = trim( (string) ( $in['assessment_label'] ?? '' ) );
        $amount  = (string) ( $in['amount'] ?? '' );
        $site    = trim( (string) ( $in['site_name'] ?? '' ) );
        $siteUrl = (string) ( $in['site_url'] ?? '' );
        $accent  = MyNJILGA_Invoice_Email::COLOR_ACCENT;
        $text    = MyNJILGA_Invoice_Email::COLOR_TEXT;
        $line    = MyNJILGA_Invoice_Email::COLOR_LINE;
        $card    = MyNJILGA_Invoice_Email::COLOR_CARD;
        $muted   = 'color:' . MyNJILGA_Invoice_Email::COLOR_MUTED . ';';
        $font    = "font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;";
        $heading = 'Payment Received – Thank You';

        $h  = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="x-apple-disable-message-reformatting"><title>' . $e( self::subject( $in ) ) . '</title></head>';
        $h .= '<body style="margin:0;padding:0;background:#f4f4f5;' . $font . '">';
        $h .= '<div style="display:none;max-height:0;overflow:hidden;opacity:0;">' . $e( sprintf( 'We received %s for %s.', (string) ( $in['paid_by'] ?? 'your payment' ), $amount ) ) . '</div>';
        $h .= '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:#f4f4f5;"><tr><td align="center" style="padding:24px 12px;">';
        $h .= '<table role="presentation" width="600" cellpadding="0" cellspacing="0" border="0" style="width:100%;max-width:600px;background:#ffffff;border-radius:8px;">';

        $banner = trim( (string) ( $in['banner'] ?? '' ) );
        if ( $banner !== '' ) {
            $h .= '<tr><td style="padding:12px 24px;background:#fef3c7;border-radius:8px 8px 0 0;font-size:14px;line-height:1.5;color:#92400e;' . $font . '">' . nl2br( $e( $banner ) ) . '</td></tr>';
        }

        $logo = (string) ( $in['logo_url'] ?? '' );
        if ( $logo !== '' ) {
            $corner = $banner !== '' ? '0' : '8px 8px 0 0';
            $h     .= '<tr><td align="center" style="padding:0;"><img src="' . $e( $logo ) . '" alt="' . $e( $site !== '' ? $site : 'NJILGA' ) . '" width="600" style="display:block;width:100%;max-width:600px;height:auto;border:0;border-radius:' . $corner . ';"></td></tr>';
        } else {
            $h .= '<tr><td align="center" style="padding:32px 32px 8px 32px;"><div style="font-size:28px;font-weight:700;letter-spacing:1px;color:' . $accent . ';' . $font . '">' . $e( $site !== '' ? $site : 'NJILGA' ) . '</div></td></tr>';
        }

        $h .= '<tr><td align="center" style="padding:' . ( $logo !== '' ? '28px' : '16px' ) . ' 32px 8px 32px;"><h1 style="margin:0;font-size:26px;line-height:1.3;font-weight:700;color:#111827;' . $font . '">' . $e( $heading ) . '</h1></td></tr>';
        $h .= '<tr><td style="padding:24px 32px 0 32px;' . $font . '">' . MyNJILGA_Invoice_Email::text_to_html( self::intro( $in ) ) . '</td></tr>';

        // The receipt card.
        $h .= '<tr><td style="padding:8px 32px 0 32px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="background:' . $card . ';border:1px solid ' . $line . ';border-radius:8px;">';
        $h .= '<tr><td style="padding:18px 20px 6px 20px;' . $font . '">';
        $h .= '<div style="font-size:13px;text-transform:uppercase;letter-spacing:.06em;' . $muted . '">' . $e( ! empty( $in['is_assessment'] ) ? sprintf( '%d %s receipt', $year, $label !== '' ? $label : 'Assessment' ) : sprintf( '%d membership dues receipt', $year ) ) . '</div>';
        if ( $firm !== '' ) {
            $h .= '<div style="font-size:18px;font-weight:700;color:#111827;margin-top:4px;">' . $e( $firm ) . '</div>';
        }
        $meta = [];
        if ( (string) ( $in['invoice_number'] ?? '' ) !== '' ) {
            $meta[] = 'Invoice ' . $e( $in['invoice_number'] );
        }
        if ( (string) ( $in['method_label'] ?? '' ) !== '' ) {
            $meta[] = $e( $in['method_label'] );
        }
        if ( (string) ( $in['received_on'] ?? '' ) !== '' ) {
            $meta[] = 'Received ' . $e( $in['received_on'] );
        }
        if ( $meta ) {
            $h .= '<div style="font-size:14px;margin-top:4px;' . $muted . '">' . implode( ' &middot; ', $meta ) . '</div>';
        }
        $h .= '</td></tr>';

        $h .= '<tr><td style="padding:8px 20px 4px 20px;"><table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0" style="' . $font . '">';
        foreach ( (array) ( $in['rows'] ?? [] ) as $r ) {
            $who = (string) ( $r['name'] ?? '' );
            $h  .= '<tr><td style="padding:8px 0;border-top:1px solid ' . $line . ';font-size:15px;line-height:1.4;color:' . $text . ';">'
                . ( $who !== '' ? '<strong>' . $e( $who ) . '</strong><br>' : '' )
                . '<span style="' . $muted . 'font-size:14px;">' . $e( $r['item'] ?? '' ) . '</span></td>'
                . '<td align="right" valign="top" style="padding:8px 0 8px 12px;border-top:1px solid ' . $line . ';font-size:15px;white-space:nowrap;color:' . $text . ';">' . $e( $r['amount'] ?? '' ) . '</td></tr>';
        }
        $h .= '<tr><td style="padding:12px 0;border-top:2px solid ' . $line . ';font-size:16px;font-weight:700;color:#111827;">Total paid</td>'
            . '<td align="right" style="padding:12px 0;border-top:2px solid ' . $line . ';font-size:16px;font-weight:700;color:#111827;white-space:nowrap;">' . $e( $amount ) . '</td></tr>';
        $h .= '</table></td></tr>';
        $note = trim( (string) ( $in['note'] ?? '' ) );
        if ( $note !== '' ) {
            $h .= '<tr><td style="padding:0 20px 16px 20px;font-size:14px;line-height:1.5;' . $muted . $font . '">' . $e( $note ) . '</td></tr>';
        }
        $h .= '</table></td></tr>';

        $h .= '<tr><td style="padding:20px 32px 0 32px;' . $font . '">' . MyNJILGA_Invoice_Email::text_to_html( 'Please keep this email for your records.' ) . '</td></tr>';
        $h .= '<tr><td style="padding:8px 32px 32px 32px;' . $font . '">' . MyNJILGA_Invoice_Email::text_to_html( self::closing( $in ) ) . '</td></tr>';

        $h .= '</table>';
        if ( $site !== '' || $siteUrl !== '' ) {
            $h .= '<div style="max-width:600px;margin:16px auto 0 auto;font-size:12px;line-height:1.5;text-align:center;' . $muted . $font . '">'
                . $e( $site )
                . ( $siteUrl !== '' ? ( $site !== '' ? ' &middot; ' : '' ) . '<a href="' . $e( $siteUrl ) . '" style="' . $muted . '">' . $e( preg_replace( '#^https?://#', '', rtrim( $siteUrl, '/' ) ) ) . '</a>' : '' )
                . '</div>';
        }
        $h .= '</td></tr></table></body></html>';
        return $h;
    }

    /** "December 9, 2026" from a Y-m-d or MySQL datetime, or '' when there isn't one. */
    public static function format_date( string $when ): string {
        if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})/', $when, $m ) || strpos( $when, '0000' ) === 0 ) {
            return '';
        }
        $ts = strtotime( $m[1] . ' 12:00:00' );
        if ( ! $ts ) {
            return '';
        }
        return function_exists( 'date_i18n' ) ? date_i18n( 'F j, Y', $ts ) : gmdate( 'F j, Y', $ts );
    }

    // -------------------------------------------------------------------------
    // Gathering and sending (WordPress)
    // -------------------------------------------------------------------------

    /**
     * The payment this receipt is for: the invoice's newest successful payment in the ledger
     * (a check recorded on the Invoicing page, or one marked paid in Stripe), else — for a row
     * paid with no ledger entry — the invoice total on its paid date.
     *
     * @return array{method:string,reference:string,amount_cents:int,occurred_at:string}
     */
    public static function payment_for_row( object $row ): array {
        foreach ( MyNJILGA_Dues_Payments_Table::get_for_invoice_row( (int) $row->id ) as $p ) {
            if ( (string) $p->kind === MyNJILGA_Dues_Payments_Table::KIND_PAYMENT && (string) $p->status === 'succeeded' && (int) $p->amount_cents > 0 ) {
                $ref = (string) ( $p->reference ?? '' );
                return [
                    'method'       => (string) $p->method,
                    // "Marked paid in Stripe" is a bookkeeping note, not a reference the firm would recognise.
                    'reference'    => $ref === MyNJILGA_Stripe_Webhook::MARKED_PAID_IN_STRIPE ? '' : $ref,
                    'amount_cents' => (int) $p->amount_cents,
                    'occurred_at'  => (string) $p->occurred_at,
                ];
            }
        }
        return [
            'method'       => '',
            'reference'    => '',
            'amount_cents' => (int) ( $row->amount_paid_cents ?? 0 ) > 0 ? (int) $row->amount_paid_cents : (int) $row->total_amount_cents,
            'occurred_at'  => (string) ( $row->paid_at ?? '' ),
        ];
    }

    /**
     * Build the receipt for an invoice row WITHOUT sending it.
     *
     * @param array{method:string,reference:string,amount_cents:int,occurred_at:string} $payment payment_for_row()'s shape
     * @return array{ok:bool,error?:string,to?:string,subject?:string,body?:string,html?:string,headers?:array<int,string>,bill_to?:array<string,mixed>,total?:string}
     */
    public static function compose( object $row, array $payment ): array {
        $billTo = MyNJILGA_Invoice_Sender::resolve_bill_to( $row );
        if ( $billTo['email'] === '' ) {
            return [ 'ok' => false, 'error' => 'The bill-to contact was not found or has no email on file.' ];
        }

        $snapshot = MyNJILGA_Dues_Snapshot::decode( $row );
        $kind     = (string) ( $snapshot['invoice_kind'] ?? MyNJILGA_Dues_Snapshot::KIND_COMBINED );
        $members  = $snapshot['members'];
        $year     = (int) $row->dues_year;
        $firm     = (string) ( $snapshot['company']['name'] ?? '' );
        // A member's own invoice has no firm: the receipt says "your 2027 …", as the invoice did.
        if ( MyNJILGA_Individual_Invoicing::is_self_billed( $row ) ) {
            $firm = '';
        }
        $isAssess = $kind === MyNJILGA_Dues_Snapshot::KIND_ASSESSMENT;
        $lines    = MyNJILGA_Dues_Roster::email_rows( $members, $year, $kind );
        $how      = self::describe_method( (string) $payment['method'], (string) $payment['reference'] );
        $amount   = MyNJILGA_Invoicing::money( (int) $payment['amount_cents'] );
        $tpl      = MyNJILGA_Invoice_Email::settings();

        $in = [
            'is_assessment'    => $isAssess,
            'year'             => $year,
            'firm'             => $firm,
            'name'             => (string) $billTo['name'],
            'first_name'       => (string) $billTo['first_name'],
            'assessment_label' => (string) ( $members[0]['assessment_label'] ?? 'assessment' ),
            'amount'           => $amount,
            'paid_by'          => $how['phrase'],
            'method_label'     => $how['label'],
            'received_on'      => self::format_date( (string) $payment['occurred_at'] ),
            'invoice_number'   => (string) ( $row->gateway_invoice_number ?? '' ),
            'rows'             => $lines['rows'],
            // The invoice says "Paying this invoice marks everyone … current"; the receipt says it has.
            'note'             => $members
                ? ( $isAssess
                    ? sprintf( 'The %d assessment is settled for everyone listed above.', $year )
                    : sprintf( 'Everyone listed above is now current for %d.', $year ) )
                : '',
            'closing_tpl'      => $tpl['closing'],
        ];
        $msg = self::build( $in );

        return [
            'ok'      => true,
            'to'      => (string) $billTo['email'],
            'subject' => $msg['subject'],
            'body'    => $msg['body'],
            'html'    => self::build_html( $in + [
                'logo_url'  => MyNJILGA_Invoice_Sender::logo_url(),
                'site_name' => function_exists( 'get_bloginfo' ) ? (string) get_bloginfo( 'name' ) : '',
                'site_url'  => function_exists( 'home_url' ) ? (string) home_url( '/' ) : '',
            ] ),
            'headers' => MyNJILGA_Invoice_Sender::headers( (string) $billTo['email'], $members ),
            'bill_to' => $billTo,
            'total'   => $amount,
        ];
    }

    /**
     * Email the receipt for a paid invoice row and stamp it. Never throws: a mail failure comes
     * back as an error so the payment (already booked) is not undone by it.
     *
     * @param array{method:string,reference:string,amount_cents:int,occurred_at:string}|null $payment null = payment_for_row()
     * @return array{ok:bool,error?:string,to?:string,warning?:string}
     */
    public static function send( object $row, ?array $payment = null ): array {
        try {
            $m = self::compose( $row, $payment ?? self::payment_for_row( $row ) );
            if ( empty( $m['ok'] ) ) {
                return [ 'ok' => false, 'error' => (string) $m['error'] ];
            }

            $attempt = 0;
            do {
                $attempt++;
                MyNJILGA_Mail_Pacer::wait();
                $failure  = null;
                $listener = static function ( $error ) use ( &$failure ): void { $failure = $error; };
                add_action( 'wp_mail_failed', $listener );
                $handedOffBefore = function_exists( 'did_action' ) ? did_action( 'wp_mail_succeeded' ) : 0;
                $thrown          = null;
                try {
                    $mailed = MyNJILGA_Invoice_Sender::deliver_parts( (string) $m['to'], (string) $m['subject'], (string) $m['html'], (string) $m['body'], (array) $m['headers'] );
                } catch ( \Throwable $e ) {
                    $mailed = false;
                    $thrown = $e;
                }
                remove_action( 'wp_mail_failed', $listener );
                $handedOff = function_exists( 'did_action' ) && did_action( 'wp_mail_succeeded' ) > $handedOffBefore;
                $failText  = is_object( $failure ) && method_exists( $failure, 'get_error_message' ) ? (string) $failure->get_error_message() : '';
                $partly    = MyNJILGA_Invoice_Sender::partly_delivered( $failText, (string) $m['to'] );
                $retry     = ! $mailed && $thrown === null && ! $handedOff && ! $partly && $attempt < self::SEND_ATTEMPTS;
                if ( $retry ) {
                    MyNJILGA_Mail_Pacer::pause_before_retry();
                }
            } while ( $retry );

            $warning = '';
            if ( ! $mailed ) {
                if ( $thrown !== null && $handedOff ) {
                    $warning = 'Emailed, but something on the site failed right after sending: ' . $thrown->getMessage();
                } elseif ( $thrown === null && $partly ) {
                    $warning = 'Emailed, but the mail server refused some CC addresses — ' . $failText;
                } else {
                    return [
                        'ok'    => false,
                        'error' => $thrown !== null
                            ? 'The mail system failed while sending: ' . $thrown->getMessage()
                            : "wp_mail() failed — check the site's mail configuration." . ( $failText !== '' ? ' (' . $failText . ')' : '' ),
                    ];
                }
            }

            MyNJILGA_Dues_Invoice_Table::update_gateway_fields( (int) $row->id, [ 'receipt_sent_at' => current_time( 'mysql' ) ] );
            MyNJILGA_Invoicing_Notes::log(
                (int) $row->fluentcrm_company_id,
                'Payment receipt emailed',
                sprintf( 'A receipt for the %d invoice (%s) was emailed to %s (%s).', (int) $row->dues_year, (string) $m['total'], (string) $m['bill_to']['name'], (string) $m['to'] )
            );

            $out = [ 'ok' => true, 'to' => (string) $m['to'] ];
            if ( $warning !== '' ) {
                $out['warning'] = $warning;
            }
            return $out;
        } catch ( \Throwable $e ) {
            return [ 'ok' => false, 'error' => 'The receipt could not be sent: ' . $e->getMessage() ];
        }
    }
}
