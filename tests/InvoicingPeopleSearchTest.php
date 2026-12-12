<?php
/**
 * The Invoicing search box also finds a firm by the people on it. What the page's script does with the text is
 * exercised in a browser; what can be pinned here is the text itself: members, owner and bill-to, by name and email.
 */
declare( strict_types=1 );

require_once dirname( __DIR__ ) . '/includes/class-page-invoicing.php';

class InvoicingPeopleSearchTest extends NJILGA_TestCase {

    private function text( array $snapshot ): string {
        $m = new ReflectionMethod( MyNJILGA_Page_Invoicing::class, 'people_search_text' );
        $m->setAccessible( true );
        return (string) $m->invoke( null, $snapshot );
    }

    public function testMembersOwnerAndBillToAreAllSearchable(): void {
        $out = $this->text( [
            'members' => [
                [ 'name' => 'Ann Lee', 'email' => 'ann@kienz.example' ],
                [ 'name' => '', 'first_name' => 'Bo', 'last_name' => 'Kim', 'email' => '' ],
            ],
            'owner'   => [ 'name' => 'Cy Owner', 'email' => 'cy@firm.example' ],
            'bill_to' => [ 'name' => 'Di Billing', 'email' => 'di@firm.example' ],
        ] );
        $this->assertSame( 'Ann Lee <ann@kienz.example>|Bo Kim|Cy Owner <cy@firm.example>|Di Billing <di@firm.example>', $out );
    }

    public function testAPersonListedTwiceAppearsOnce(): void {
        $p = [ 'name' => 'Cy Owner', 'email' => 'cy@firm.example' ];
        $this->assertSame( 'Cy Owner <cy@firm.example>', $this->text( [ 'members' => [ $p ], 'owner' => $p, 'bill_to' => $p ] ) );
    }

    public function testAnEmptySnapshotHasNobodyToFind(): void {
        $this->assertSame( '', $this->text( [] ) );
    }
}
