<?php
/**
 * A corrupt `_swh_version` row is repaired on a real database, and the repair never lowers the number.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Db;

use SWH\Concurrency\TicketVersion;
use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group db
 */
class TicketVersionRepairTest extends DbTestCase {

	private function ticket_with_version( string $raw ): int {
		global $wpdb;
		$id = $this->track_post( self::factory()->post->create( array( 'post_type' => 'helpdesk_ticket', 'post_title' => 'CLAUDE-TEST- version repair' ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $id, TicketVersion::META_KEY ) );
		$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => TicketVersion::META_KEY, 'meta_value' => $raw ) );
		wp_cache_delete( $id, 'post_meta' );
		TicketVersion::forget_claims();
		return $id;
	}

	public function test_zero_and_text_are_repaired_to_1_and_claim_1_wins(): void {
		foreach ( array( '0', 'abc' ) as $raw ) {
			$id = $this->ticket_with_version( $raw );
			$this->assertTrue( TicketVersion::claim( $id, 1 ), "claim(1) wins for '$raw'" );
			$this->assertSame( '2', get_post_meta( $id, TicketVersion::META_KEY, true ) );
		}
	}

	public function test_a_padded_number_keeps_its_value(): void {
		$id = $this->ticket_with_version( '05' );
		$this->assertFalse( TicketVersion::claim( $id, 1 ), 'the version is 5, so claim(1) is stale' );
		$this->assertTrue( TicketVersion::claim( $id, 5 ) );
		$this->assertSame( '6', get_post_meta( $id, TicketVersion::META_KEY, true ) );
	}
}
