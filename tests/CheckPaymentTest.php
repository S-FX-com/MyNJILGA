<?php
/**
 * "Record check" (MyNJILGA_Check_Payment): which invoices can have a check
 * recorded, what staff may type, which paid invoices are offered a receipt —
 * and the Stripe call that closes an invoice out as paid.
 */
declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/includes/invoicing/class-stripe-client.php';
require_once dirname( __DIR__ ) . '/includes/invoicing/interface-invoice-gateway.php';
require_once dirname( __DIR__ ) . '/includes/invoicing/class-stripe-invoice-gateway.php';
require_once dirname( __DIR__ ) . '/includes/invoicing/class-check-payment.php';
require_once __DIR__ . '/StripeGatewayTest.php';

class CheckPaymentTest extends NJILGA_TestCase {

    private function refusal( string $status, string $kind = 'combined', string $id = 'in_123', int $balance = 20000 ): string {
        return MyNJILGA_Check_Payment::refusal_for( $status, $kind, $id, $balance );
    }

    public function testAnOpenInvoiceAcceptsACheck(): void {
        $this->assertSame( '', $this->refusal( 'created' ) );
        $this->assertSame( '', $this->refusal( 'sent' ) );
    }

    public function testOtherStatesAreRefusedWithAReason(): void {
        foreach ( [ 'draft', 'approved', 'voided', 'uncollectible', 'downgraded', 'excluded' ] as $status ) {
            $this->assertTrue( $this->refusal( $status ) !== '', $status );
        }
        $this->assertTrue( strpos( $this->refusal( 'paid' ), 'already paid' ) !== false );
        $this->assertTrue( strpos( $this->refusal( 'processing' ), 'clearing' ) !== false, 'an ACH payment in flight is not overwritten' );
    }

    public function testAJoinHasNoCheckToRecord(): void {
        $this->assertTrue( $this->refusal( 'paid', MyNJILGA_Dues_Snapshot::KIND_JOIN ) !== '' );
        $this->assertTrue( strpos( $this->refusal( 'created', MyNJILGA_Dues_Snapshot::KIND_JOIN ), 'online join' ) !== false );
    }

    public function testNeedsAStripeInvoiceAndABalance(): void {
        $this->assertTrue( $this->refusal( 'created', 'combined', '' ) !== '' );
        $this->assertTrue( $this->refusal( 'created', 'combined', 'in_1', 0 ) !== '' );
    }

    public function testBalanceIsWhatIsDueElseTheTotal(): void {
        $this->assertSame( 12500, MyNJILGA_Check_Payment::balance_cents( (object) [ 'amount_due_cents' => 12500, 'total_amount_cents' => 20000 ] ) );
        $this->assertSame( 20000, MyNJILGA_Check_Payment::balance_cents( (object) [ 'amount_due_cents' => 0, 'total_amount_cents' => 20000 ] ) );
    }

    public function testACleanCheckNumberAndDateAreAccepted(): void {
        $r = MyNJILGA_Check_Payment::clean_input( [ 'check_number' => '  1042 ', 'received_on' => '2026-12-08' ], '2026-12-09' );
        $this->assertTrue( $r['ok'] );
        $this->assertSame( '1042', $r['check_number'] );
        $this->assertSame( '2026-12-08', $r['received_on'] );
    }

    public function testNoDateMeansToday(): void {
        $r = MyNJILGA_Check_Payment::clean_input( [ 'check_number' => 'A-77/3', 'received_on' => '' ], '2026-12-09' );
        $this->assertTrue( $r['ok'] );
        $this->assertSame( '2026-12-09', $r['received_on'] );
    }

    public function testACheckNumberIsRequired(): void {
        foreach ( [ '', '   ', '<b></b>' ] as $blank ) {
            $this->assertFalse( MyNJILGA_Check_Payment::clean_input( [ 'check_number' => $blank, 'received_on' => '2026-12-09' ], '2026-12-09' )['ok'], var_export( $blank, true ) );
        }
    }

    public function testStrangeCharactersAndLengthAreRefused(): void {
        $this->assertFalse( MyNJILGA_Check_Payment::clean_input( [ 'check_number' => "1042'; DROP TABLE x;--", 'received_on' => '' ], '2026-12-09' )['ok'] );
        $this->assertFalse( MyNJILGA_Check_Payment::clean_input( [ 'check_number' => str_repeat( '9', 41 ), 'received_on' => '' ], '2026-12-09' )['ok'] );
        $this->assertTrue( MyNJILGA_Check_Payment::clean_input( [ 'check_number' => str_repeat( '9', 40 ), 'received_on' => '' ], '2026-12-09' )['ok'] );
    }

    public function testTheDateMustBeRealAndNotInTheFuture(): void {
        foreach ( [ '2026-02-30', '12/08/2026', 'yesterday', '2026-12-10', '1999-01-01' ] as $bad ) {
            $this->assertFalse( MyNJILGA_Check_Payment::clean_input( [ 'check_number' => '1', 'received_on' => $bad ], '2026-12-09' )['ok'], $bad );
        }
        $this->assertTrue( MyNJILGA_Check_Payment::clean_input( [ 'check_number' => '1', 'received_on' => '2026-12-09' ], '2026-12-09' )['ok'], 'today is fine' );
    }

    private function paid( array $over = [] ): object {
        return (object) ( $over + [ 'status' => 'paid', 'invoice_kind' => 'combined', 'paid_off_stripe_cents' => 20000, 'receipt_sent_at' => null ] );
    }

    public function testAPaidOffStripeInvoiceIsOfferedAReceipt(): void {
        $this->assertSame( 'Email receipt', MyNJILGA_Check_Payment::receipt_action_label( $this->paid() ) );
        $this->assertSame( 'Email receipt', MyNJILGA_Check_Payment::receipt_action_label( $this->paid( [ 'receipt_sent_at' => '0000-00-00 00:00:00' ] ) ) );
        $this->assertSame( 'Resend receipt', MyNJILGA_Check_Payment::receipt_action_label( $this->paid( [ 'receipt_sent_at' => '2026-12-09 10:00:00' ] ) ) );
    }

    public function testCardPayersJoinsAndOpenInvoicesAreOfferedNone(): void {
        $this->assertSame( '', MyNJILGA_Check_Payment::receipt_action_label( $this->paid( [ 'paid_off_stripe_cents' => 0 ] ) ), 'Stripe sent its own receipt' );
        $this->assertSame( '', MyNJILGA_Check_Payment::receipt_action_label( $this->paid( [ 'invoice_kind' => MyNJILGA_Dues_Snapshot::KIND_JOIN ] ) ) );
        $this->assertSame( '', MyNJILGA_Check_Payment::receipt_action_label( $this->paid( [ 'status' => 'sent' ] ) ) );
    }

    // ---- A close-out whose answer was lost --------------------------------

    public function testStripeShowingItPaidOutOfBandMeansTheCheckWentThrough(): void {
        $this->assertTrue( MyNJILGA_Check_Payment::paid_out_of_band_in_stripe( [ 'stripe_status' => 'paid', 'paid_out_of_band' => true ] ) );
        $this->assertTrue( MyNJILGA_Check_Payment::paid_out_of_band_in_stripe( [ 'status' => 'paid', 'paid_out_of_band' => true ] ) );
    }

    public function testAnythingElseIsNotProofAndTheLedgerRowGoes(): void {
        $this->assertFalse( MyNJILGA_Check_Payment::paid_out_of_band_in_stripe( null ), 'Stripe could not be asked' );
        $this->assertFalse( MyNJILGA_Check_Payment::paid_out_of_band_in_stripe( [ 'stripe_status' => 'open', 'paid_out_of_band' => false ] ), 'still open' );
        $this->assertFalse( MyNJILGA_Check_Payment::paid_out_of_band_in_stripe( [ 'stripe_status' => 'paid', 'paid_out_of_band' => false ] ), 'paid by card meanwhile: not the check' );
        $this->assertFalse( MyNJILGA_Check_Payment::paid_out_of_band_in_stripe( [ 'stripe_status' => 'paid' ] ) );
        $this->assertFalse( MyNJILGA_Check_Payment::paid_out_of_band_in_stripe( [ 'stripe_status' => 'void', 'paid_out_of_band' => true ] ) );
    }

    // ---- An interrupted recording is put right, never doubled ----------------

    public function testTheOffStripeTotalIsRaisedToTheBookedCheck(): void {
        $this->assertSame( 20000, MyNJILGA_Stripe_Webhook::repaired_off_stripe_cents( 0, 20000 ), 'the request died before saving the total' );
    }

    public function testAnAlreadySavedTotalIsLeftAloneNotAddedTwice(): void {
        $this->assertSame( 20000, MyNJILGA_Stripe_Webhook::repaired_off_stripe_cents( 20000, 20000 ) );
        $this->assertSame( 20000, MyNJILGA_Stripe_Webhook::repaired_off_stripe_cents( 20000, 20000 ), 'running it again changes nothing' );
        $this->assertSame( 25000, MyNJILGA_Stripe_Webhook::repaired_off_stripe_cents( 25000, 20000 ), 'never lowered' );
        $this->assertSame( 0, MyNJILGA_Stripe_Webhook::repaired_off_stripe_cents( 0, -5 ) );
    }

    // ---- The Stripe call ----------------------------------------------------

    public function testStripeIsToldTheInvoiceWasPaidOutsideStripe(): void {
        $client = new FakeStripeClientForGatewayTest();
        $r      = ( new MyNJILGA_Stripe_Invoice_Gateway( $client ) )->mark_paid_out_of_band( 'in_abc' );
        $this->assertTrue( $r['ok'] );
        $this->assertCount( 1, $client->calls );
        $this->assertSame( 'POST', $client->calls[0]['method'] );
        $this->assertSame( '/invoices/in_abc/pay', $client->calls[0]['path'] );
        $this->assertSame( [ 'paid_out_of_band' => true ], $client->calls[0]['params'] );
        $this->assertSame( 'njilga-oob-in_abc', $client->calls[0]['opts']['idempotency_key'] );
    }

    public function testAStripeRefusalComesBackAsAnError(): void {
        $client = new FakeStripeClientForGatewayTest();
        $client->queue_response( [ 'ok' => false, 'status' => 400, 'error' => 'Invoice is already paid.' ] );
        $r = ( new MyNJILGA_Stripe_Invoice_Gateway( $client ) )->mark_paid_out_of_band( 'in_abc' );
        $this->assertFalse( $r['ok'] );
        $this->assertSame( 'Invoice is already paid.', $r['error'] );
    }

    public function testNoInvoiceIdIsNeverSentToStripe(): void {
        $client = new FakeStripeClientForGatewayTest();
        $this->assertFalse( ( new MyNJILGA_Stripe_Invoice_Gateway( $client ) )->mark_paid_out_of_band( '' )['ok'] );
        $this->assertCount( 0, $client->calls );
    }
}
