<?php
/**
 * The payment receipt (MyNJILGA_Payment_Receipt): the confirmation a bill-to
 * contact gets once an invoice is paid. Its wording is built from plain
 * values, so the rules are checked here without WordPress: what the payment is
 * called, what it paid, that a firm's name can't break the subject line or the
 * markup, and that the sign-off follows the invoice email's custom closing.
 */
declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/includes/invoicing/class-invoice-email.php';
require_once dirname( __DIR__ ) . '/includes/invoicing/class-payment-receipt.php';

class PaymentReceiptTest extends NJILGA_TestCase {

    private function input( array $over = [] ): array {
        return $over + [
            'is_assessment' => false, 'year' => 2027, 'firm' => 'Law Office of Eileen Fahey',
            'name' => 'Eileen K. Fahey', 'first_name' => 'Eileen', 'assessment_label' => 'Trustee Dinner Assessment',
            'amount' => '$325.00', 'paid_by' => 'your check (#1042)', 'method_label' => 'Check #1042',
            'received_on' => 'December 9, 2026', 'invoice_number' => 'NJILGA-2217',
            'rows' => [
                [ 'name' => 'Eileen K. Fahey', 'item' => 'Professional Membership (1st Member)', 'amount' => '$125.00' ],
                [ 'name' => 'Sam Lee', 'item' => 'Professional Membership (Members 2–5)', 'amount' => '$75.00' ],
            ],
            'note' => 'Everyone listed above is now current for 2027.', 'closing_tpl' => '',
            'logo_url' => 'https://www.njilga.org/logo.png', 'site_name' => 'NJILGA', 'site_url' => 'https://www.njilga.org/',
        ];
    }

    private function has( string $needle, string $hay, string $why = '' ): void {
        $this->assertTrue( strpos( $hay, $needle ) !== false, ( $why !== '' ? $why . ': ' : '' ) . "expected \"$needle\"" );
    }

    public function testCheckIsNamedWithItsNumber(): void {
        $this->assertSame( [ 'phrase' => 'your check (#1042)', 'label' => 'Check #1042' ], MyNJILGA_Payment_Receipt::describe_method( 'check', '1042' ) );
        // A leading "#" typed into the box is not doubled.
        $this->assertSame( 'Check #1042', MyNJILGA_Payment_Receipt::describe_method( 'check', '#1042' )['label'] );
        $this->assertSame( 'your check', MyNJILGA_Payment_Receipt::describe_method( 'check', '' )['phrase'] );
    }

    public function testOtherMethodsAndUnknownFallBackToAPlainPayment(): void {
        $this->assertSame( 'your wire transfer', MyNJILGA_Payment_Receipt::describe_method( 'wire', 'W-9' )['phrase'] );
        $this->assertSame( 'your cash payment', MyNJILGA_Payment_Receipt::describe_method( 'cash' )['phrase'] );
        $this->assertSame( 'your payment', MyNJILGA_Payment_Receipt::describe_method( 'other', 'Marked paid in Stripe' )['phrase'] );
        $this->assertSame( 'your payment', MyNJILGA_Payment_Receipt::describe_method( '' )['phrase'] );
    }

    public function testPlainTextSaysWhatWasReceivedAndWhatItPaid(): void {
        $m = MyNJILGA_Payment_Receipt::build( $this->input() );
        $this->assertSame( 'Receipt: 2027 NJILGA Membership Dues — Law Office of Eileen Fahey', $m['subject'] );
        $this->has( 'Hi Eileen K. Fahey,', $m['body'] );
        $this->has( "Thank you — we received your check (#1042) for \$325.00 on December 9, 2026, paying Law Office of Eileen Fahey's 2027 NJILGA membership dues invoice (invoice NJILGA-2217) in full.", $m['body'] );
        $this->has( 'Sam Lee: Professional Membership (Members 2–5) — $75.00', $m['body'], 'every member is listed' );
        $this->has( 'Everyone listed above is now current for 2027.', $m['body'] );
        $this->has( 'Please keep this email for your records.', $m['body'] );
        $this->assertTrue( substr( $m['body'], -17 ) === "Thank you,\nNJILGA", 'built-in sign-off' );
    }

    public function testAMembersOwnInvoiceSaysYourNotAFirm(): void {
        $m = MyNJILGA_Payment_Receipt::build( $this->input( [ 'firm' => '', 'name' => 'Jane Doe' ] ) );
        $this->assertSame( 'Receipt: 2027 NJILGA Membership Dues', $m['subject'] );
        $this->has( 'paying your 2027 NJILGA membership dues invoice', $m['body'] );
    }

    public function testAssessmentReceiptNamesTheAssessment(): void {
        $m = MyNJILGA_Payment_Receipt::build( $this->input( [ 'is_assessment' => true, 'note' => 'The 2027 assessment is settled for everyone listed above.' ] ) );
        $this->assertSame( 'Receipt: 2027 NJILGA Trustee Dinner Assessment — Law Office of Eileen Fahey', $m['subject'] );
        $this->has( 'Trustee Dinner Assessment invoice', $m['body'] );
    }

    public function testNoDateOrInvoiceNumberLeavesNoDanglingWords(): void {
        $m = MyNJILGA_Payment_Receipt::build( $this->input( [ 'received_on' => '', 'invoice_number' => '', 'name' => '' ] ) );
        $this->has( 'Hello,', $m['body'] );
        $this->has( "for \$325.00, paying Law Office of Eileen Fahey's 2027 NJILGA membership dues invoice in full.", $m['body'] );
        $this->assertFalse( strpos( $m['body'], ' on ,' ) !== false );
    }

    public function testASubjectIsOneLineWhateverTheFirmNameHolds(): void {
        $m = MyNJILGA_Payment_Receipt::build( $this->input( [ 'firm' => "Evil LLP\r\nBcc: x@example.com" ] ) );
        $this->assertFalse( strpos( $m['subject'], "\n" ) !== false || strpos( $m['subject'], "\r" ) !== false, 'no line break in the subject' );
    }

    public function testCustomClosingIsUsedWithItsMergeTags(): void {
        $m = MyNJILGA_Payment_Receipt::build( $this->input( [ 'closing_tpl' => "Warmly,\nThe {firm} team at NJILGA" ] ) );
        $this->has( "Warmly,\nThe Law Office of Eileen Fahey team at NJILGA", $m['body'] );
    }

    public function testHtmlCarriesTheReceiptCard(): void {
        $h = MyNJILGA_Payment_Receipt::build_html( $this->input() );
        $this->has( 'Payment Received', $h );
        $this->has( '2027 membership dues receipt', $h );
        $this->has( 'Invoice NJILGA-2217', $h );
        $this->has( 'Check #1042', $h );
        $this->has( 'Received December 9, 2026', $h );
        $this->has( 'Total paid', $h );
        $this->has( '$325.00', $h );
        $this->has( 'Sam Lee', $h );
        $this->has( 'Everyone listed above is now current for 2027.', $h );
        // A receipt asks for nothing: no pay button, no pay link.
        $this->assertFalse( stripos( $h, 'Pay My Dues' ) !== false );
        $this->assertFalse( stripos( $h, 'invoice.stripe.com' ) !== false );
    }

    public function testHtmlEscapesWhatFirmsAndMembersType(): void {
        $h = MyNJILGA_Payment_Receipt::build_html( $this->input( [
            'firm' => '<script>alert(1)</script> & Sons',
            'rows' => [ [ 'name' => '<b>Mallory</b>', 'item' => '"><img src=x onerror=1>', 'amount' => '$1.00' ] ],
        ] ) );
        $this->assertFalse( strpos( $h, '<script>' ) !== false, 'firm name escaped' );
        $this->assertFalse( strpos( $h, '<b>Mallory' ) !== false, 'member name escaped' );
        $this->assertFalse( strpos( $h, '<img src=x' ) !== false, 'line item escaped' );
        $this->has( '&lt;script&gt;', $h );
    }

    public function testATestBannerIsShownWhenGiven(): void {
        $this->has( 'TEST — not sent', MyNJILGA_Payment_Receipt::build_html( $this->input( [ 'banner' => 'TEST — not sent' ] ) ) );
    }

    public function testDatesAreFormattedAndABadOneIsBlank(): void {
        $this->assertSame( 'December 9, 2026', MyNJILGA_Payment_Receipt::format_date( '2026-12-09' ) );
        $this->assertSame( 'December 9, 2026', MyNJILGA_Payment_Receipt::format_date( '2026-12-09 12:00:00' ) );
        $this->assertSame( '', MyNJILGA_Payment_Receipt::format_date( '' ) );
        $this->assertSame( '', MyNJILGA_Payment_Receipt::format_date( '0000-00-00 00:00:00' ) );
    }
}
