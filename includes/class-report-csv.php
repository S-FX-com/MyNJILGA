<?php
/**
 * Streams a CSV download for one of the three My NJILGA reports.
 *
 * Pure SPL: no PhpSpreadsheet, no composer dependency, no minimum PHP
 * version beyond what WordPress itself requires. Each method writes a
 * header row + data rows to php://output and exits.
 */
class MyNJILGA_Report_Csv {

    const TYPE_MEMBERS   = 'members';
    const TYPE_TRUSTEES  = 'trustees';
    const TYPE_COMPANIES = 'companies';

    /**
     * Entry point: dispatch on the report type.
     */
    public static function stream( string $type ): void {
        // The dues year the file is for: the one on the form that was posted.
        $year = MyNJILGA_Report_Year::from_request();
        if ( in_array( $type, [ self::TYPE_MEMBERS, self::TYPE_TRUSTEES, self::TYPE_COMPANIES ], true ) ) {
            $why = MyNJILGA_Members_Data::unavailable_reason( true, $year );
            if ( $why !== '' ) {
                wp_die( esc_html( $why ) );
            }
        }
        switch ( $type ) {
            case self::TYPE_MEMBERS:   self::stream_members( $year );   break;
            case self::TYPE_TRUSTEES:  self::stream_trustees( $year );  break;
            case self::TYPE_COMPANIES: self::stream_companies( $year ); break;
            default:
                wp_die( 'Unknown report type.' );
        }
    }

    private static function stream_members( int $year ): void {
        $rows = MyNJILGA_Members_Data::get_active_members( $year );
        $fh   = self::open( 'active-members', $year );

        self::put( $fh, [ 'First Name', 'Last Name', 'Email', 'Firm Name', 'Trustee', 'Payment Method', 'CRM ID' ] );
        foreach ( $rows as $r ) {
            self::put( $fh, [
                $r['first_name'],
                $r['last_name'],
                $r['email'],
                $r['firm'],
                $r['trustee_status'],
                $r['payment_method'],
                $r['subscriber_id'],
            ] );
        }
        fclose( $fh );
        exit;
    }

    private static function stream_trustees( int $year ): void {
        $rows = MyNJILGA_Members_Data::get_trustees( $year );
        $fh   = self::open( 'trustees', $year );

        self::put( $fh, [ 'First Name', 'Last Name', 'Email', 'Firm Name', 'Trustee', 'Payment Method', 'CRM ID' ] );
        foreach ( $rows as $r ) {
            self::put( $fh, [
                $r['first_name'],
                $r['last_name'],
                $r['email'],
                $r['firm'],
                $r['trustee_status'],
                $r['payment_method'],
                $r['subscriber_id'],
            ] );
        }
        fclose( $fh );
        exit;
    }

    /**
     * Long-format companies CSV: one row per (company, member). Bucket
     * label is repeated so the file can be filtered / pivoted in Excel.
     */
    private static function stream_companies( int $year ): void {
        $data         = MyNJILGA_Members_Data::get_companies_bucketed( $year );
        $bucket_order = [ '1', '2-5', '6+', '0' ];
        $fh           = self::open( 'companies', $year );

        self::put( $fh, [ 'Bucket', 'Company', 'Paid Members', 'Total Members', 'Member', 'Status' ] );

        foreach ( $bucket_order as $key ) {
            $companies = $data['buckets'][ $key ] ?? [];
            $label     = $data['bucket_labels'][ $key ];
            foreach ( $companies as $c ) {
                if ( empty( $c['members'] ) ) {
                    self::put( $fh, [ $label, $c['name'], $c['paid_count'], $c['total_count'], '', '' ] );
                    continue;
                }
                foreach ( $c['members'] as $m ) {
                    self::put( $fh, [
                        $label,
                        $c['name'],
                        $c['paid_count'],
                        $c['total_count'],
                        $m['name'],
                        MyNJILGA_Members_Data::dues_pill( (string) $m['state'], false, ! empty( $m['is_inactive'] ) )[0],
                    ] );
                }
            }
        }
        fclose( $fh );
        exit;
    }

    // -------------------------------------------------------------------------
    // Payments ledger (Stripe migration phase 4) — one export per view.
    // Data comes from MyNJILGA_Page_Payments's own build_lines()/
    // group_by_firm()/group_by_member()/aging_buckets(), the exact same
    // source the on-screen tables render from, so an export always
    // matches what's on screen.
    // -------------------------------------------------------------------------

    const PAYMENTS_VIEW_INVOICE = 'invoice';
    const PAYMENTS_VIEW_FIRM    = 'firm';
    const PAYMENTS_VIEW_MEMBER  = 'member';
    const PAYMENTS_VIEW_AGING   = 'aging';

    /**
     * Entry point for the Payments page's CSV export — dispatches on
     * ?view= the same way stream() dispatches on ?type=.
     */
    public static function stream_payments( string $view ): void {
        switch ( $view ) {
            case self::PAYMENTS_VIEW_INVOICE: self::stream_payments_by_invoice(); break;
            case self::PAYMENTS_VIEW_FIRM:    self::stream_payments_by_firm();    break;
            case self::PAYMENTS_VIEW_MEMBER:  self::stream_payments_by_member();  break;
            case self::PAYMENTS_VIEW_AGING:   self::stream_payments_aging();      break;
            default:
                wp_die( 'Unknown payments view.' );
        }
    }

    private static function stream_payments_by_invoice(): void {
        $lines = MyNJILGA_Page_Payments::build_lines();
        $fh    = self::open( 'payments-by-invoice' );

        self::put( $fh, [ 'Firm', 'Dues Year', 'Invoice #', 'Bill To', 'Status', 'Method', 'Amount', 'Paid', 'Balance', 'Paid On', 'Due Date' ] );
        foreach ( $lines as $l ) {
            $invoiceNo = $l['invoiceNo'] !== '' ? $l['invoiceNo'] : ( $l['invoiceId'] !== '' ? '…' . substr( $l['invoiceId'], -8 ) : '' );
            self::put( $fh, [
                $l['firm'],
                $l['year'],
                $invoiceNo,
                $l['billTo'],
                MyNJILGA_Page_Payments::status_pill_parts( $l['status'] )[0],
                MyNJILGA_Page_Payments::method_label( $l['method'] ),
                number_format( $l['total'] / 100, 2, '.', '' ),
                number_format( $l['paid'] / 100, 2, '.', '' ),
                number_format( $l['due'] / 100, 2, '.', '' ),
                $l['paidDate'],
                $l['dueDate'],
            ] );
        }
        fclose( $fh );
        exit;
    }

    /**
     * Long-format, one row per (firm, dues year) — same convention as
     * stream_companies() above: the firm's aggregate (its total
     * outstanding) is repeated on every one of its rows so the file can
     * be filtered/pivoted in Excel.
     */
    private static function stream_payments_by_firm(): void {
        $lines = MyNJILGA_Page_Payments::build_lines();
        $firms = MyNJILGA_Page_Payments::group_by_firm( $lines );
        $fh    = self::open( 'payments-by-firm' );

        $verdictLabels = [ 'paid' => 'Paid', 'partial' => 'Partial', 'unpaid' => 'Unpaid', 'written_off' => 'Written Off' ];

        self::put( $fh, [ 'Firm', 'Dues Year', 'Year Status', 'Firm Total Outstanding' ] );
        foreach ( $firms as $f ) {
            $outstanding = number_format( $f['outstandingCents'] / 100, 2, '.', '' );
            if ( empty( $f['years'] ) ) {
                self::put( $fh, [ $f['name'], '', '', $outstanding ] );
                continue;
            }
            foreach ( $f['years'] as $year => $yr ) {
                self::put( $fh, [ $f['name'], $year, $verdictLabels[ $yr['verdict'] ] ?? ucfirst( $yr['verdict'] ), $outstanding ] );
            }
        }
        fclose( $fh );
        exit;
    }

    /**
     * Long-format, one row per outstanding invoice, Bucket label repeated
     * per row (same filter/pivot-friendly convention as stream_companies()
     * and stream_payments_by_firm() above) rather than subtotal rows —
     * Excel can pivot/subtotal this on the Bucket column itself.
     */
    /**
     * Long-format, one row per (member, dues year) — the same convention
     * as stream_payments_by_firm() above. A member's per-year status is
     * the strongest status among the invoices covering them that year
     * (group_by_member()'s own precedence), so this is one row per thing
     * that actually happened rather than one per invoice they appear on.
     */
    private static function stream_payments_by_member(): void {
        $lines   = MyNJILGA_Page_Payments::build_lines();
        $members = MyNJILGA_Page_Payments::group_by_member( $lines );
        $fh      = self::open( 'payments-by-member' );

        self::put( $fh, [ 'Member', 'Firm', 'Dues Year', 'Status' ] );
        foreach ( $members as $m ) {
            if ( empty( $m['years'] ) ) {
                self::put( $fh, [ $m['name'], $m['firm'], '', '' ] );
                continue;
            }
            foreach ( $m['years'] as $year => $status ) {
                self::put( $fh, [
                    $m['name'],
                    $m['firm'],
                    $year,
                    MyNJILGA_Page_Payments::status_pill_parts( (string) $status )[0],
                ] );
            }
        }
        fclose( $fh );
        exit;
    }

    private static function stream_payments_aging(): void {
        $lines = MyNJILGA_Page_Payments::build_lines();
        $aging = MyNJILGA_Page_Payments::aging_buckets( $lines );
        $fh    = self::open( 'payments-aging' );

        self::put( $fh, [ 'Bucket', 'Firm', 'Invoice #', 'Status', 'Balance', 'Due Date' ] );
        foreach ( $aging['buckets'] as $bucket ) {
            foreach ( $bucket['lines'] as $l ) {
                $invoiceNo = $l['invoiceNo'] !== '' ? $l['invoiceNo'] : ( $l['invoiceId'] !== '' ? '…' . substr( $l['invoiceId'], -8 ) : '' );
                self::put( $fh, [
                    $bucket['label'],
                    $l['firm'],
                    $invoiceNo,
                    MyNJILGA_Page_Payments::status_pill_parts( $l['status'] )[0],
                    number_format( $l['due'] / 100, 2, '.', '' ),
                    $l['dueDate'],
                ] );
            }
        }
        fclose( $fh );
        exit;
    }

    /**
     * Sends the headers + opens php://output. Excel-friendly UTF-8 BOM
     * so accented firm names render correctly when opened directly.
     */
    private static function open( string $slug, ?int $year = null ) {
        // A report file names its dues year: "MyNJILGA_active-members_2027_2026-11-27.csv".
        $filename = $year !== null
            ? sprintf( 'MyNJILGA_%s_%d_%s.csv', $slug, $year, date( 'Y-m-d' ) )
            : sprintf( 'MyNJILGA_%s_%s.csv', $slug, date( 'Y-m-d' ) );

        nocache_headers();
        header( 'Content-Type: text/csv; charset=utf-8' );
        header( 'Content-Disposition: attachment; filename="' . $filename . '"' );

        $fh = fopen( 'php://output', 'w' );
        fwrite( $fh, "\xEF\xBB\xBF" );
        return $fh;
    }

    /**
     * One CSV row, every cell passed through cell().
     *
     * @param resource          $fh
     * @param array<int,mixed>  $cells
     */
    private static function put( $fh, array $cells ): void {
        fputcsv( $fh, array_map( [ __CLASS__, 'cell' ], $cells ) );
    }

    /**
     * A cell Excel and Sheets will show as text. Names and firm names can
     * come from the public join form, and a value starting with = + - @
     * (or a tab/CR) would otherwise run as a formula when staff open the
     * export. Numbers pass through untouched, so amounts and ids stay
     * numeric.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function cell( $value ) {
        if ( is_int( $value ) || is_float( $value ) || $value === null ) {
            return $value;
        }
        $value = (string) $value;
        if ( $value !== '' && is_numeric( $value ) ) {
            return $value;
        }
        return preg_match( '/^[=+\-@\t\r]/', $value ) ? "'" . $value : $value;
    }
}
