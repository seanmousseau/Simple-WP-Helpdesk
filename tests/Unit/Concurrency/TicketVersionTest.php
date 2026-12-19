<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Concurrency;

use PHPUnit\Framework\TestCase;
use SWH\Concurrency\TicketVersion;
use SWH\Tests\Support\WebhookQueueHarness;

require_once dirname( __DIR__, 2 ) . '/Support/WebhookQueueHarness.php';

/**
 * The ticket version is claimed and bumped in one UPDATE each, after a plain read of the row id (#590).
 */
final class TicketVersionTest extends TestCase {

	use WebhookQueueHarness;

	protected function setUp(): void {
		$this->boot_queue();
		TicketVersion::forget_claims();
	}

	protected function tearDown(): void {
		$this->shut_down_queue();
	}

	private function stored( int $id = 42 ): ?string {
		$value = $this->db->pdo->query( "SELECT meta_value FROM wp_postmeta WHERE post_id = $id AND meta_key = '_swh_version'" )->fetchColumn();
		return false === $value ? null : (string) $value;
	}

	public function test_current_returns_1_when_meta_missing(): void {
		$this->add_ticket( 42, array( '_swh_version' => '' ) );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE meta_key = '_swh_version'" );
		$this->assertSame( 1, TicketVersion::current( 42 ) );
	}

	public function test_current_returns_stored_integer(): void {
		$this->add_ticket( 42, array( '_swh_version' => '7' ) );
		$this->assertSame( 7, TicketVersion::current( 42 ) );
	}

	public function test_check_passes_when_versions_match(): void {
		$this->add_ticket( 42, array( '_swh_version' => '5' ) );
		$this->assertTrue( TicketVersion::check( 42, 5 ) );
	}

	public function test_check_fails_on_version_mismatch(): void {
		$this->add_ticket( 42, array( '_swh_version' => '5' ) );
		$this->assertFalse( TicketVersion::check( 42, 4 ) );
	}

	public function test_bump_increments_and_persists(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->assertSame( 4, TicketVersion::bump( 42 ) );
		$this->assertSame( '4', $this->stored() );
	}

	public function test_two_claims_with_the_same_expected_version_have_exactly_one_winner(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$first  = TicketVersion::claim( 42, 3 );
		$second = TicketVersion::claim( 42, 3 );
		$this->assertTrue( $first );
		$this->assertFalse( $second );
		$this->assertSame( '4', $this->stored() );
	}

	public function test_a_won_claim_is_recorded_for_the_request_and_a_lost_one_is_not(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->add_ticket( 43, array( '_swh_version' => '3' ) );
		$this->assertFalse( TicketVersion::claimed( 42 ) );

		TicketVersion::claim( 42, 3 );
		TicketVersion::claim( 43, 2 );

		$this->assertTrue( TicketVersion::claimed( 42 ) );
		$this->assertFalse( TicketVersion::claimed( 43 ), 'A lost claim is not a claim.' );

		TicketVersion::forget_claims();
		$this->assertFalse( TicketVersion::claimed( 42 ) );
	}

	public function test_a_claim_racing_another_process_loses_without_a_write(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = '4' WHERE post_id = 42 AND meta_key = '_swh_version'" );
			}
		};
		$this->assertFalse( TicketVersion::claim( 42, 3 ) );
		$this->assertSame( '4', $this->stored() );
	}

	public function test_a_claim_with_a_stale_version_fails_and_changes_nothing(): void {
		$this->add_ticket( 42, array( '_swh_version' => '5' ) );
		$this->assertFalse( TicketVersion::claim( 42, 4 ) );
		$this->assertSame( '5', $this->stored() );
	}

	public function test_two_bumps_add_two(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$fired                  = false;
		$this->db->before_query = function ( string $sql ) use ( &$fired ): void {
			if ( ! $fired && str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$fired                  = true;
				$this->db->before_query = null;
				$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = meta_value + 1 WHERE post_id = 42 AND meta_key = '_swh_version'" );
			}
		};
		$bumped = TicketVersion::bump( 42 );
		$this->assertTrue( $fired, 'bump() must change the version in one SQL statement' );
		$this->assertSame( '5', $this->stored() );
		$this->assertSame( 5, $bumped );
	}

	public function test_a_ticket_without_a_version_row_starts_at_1_and_can_be_claimed(): void {
		$this->add_ticket( 42 );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE meta_key = '_swh_version'" );
		$this->assertTrue( TicketVersion::claim( 42, 1 ) );
		$this->assertSame( '2', $this->stored() );
		$this->assertSame( 2, TicketVersion::current( 42 ) );
	}

	public function test_a_ticket_without_a_version_row_is_seeded_by_current(): void {
		$this->add_ticket( 42 );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE meta_key = '_swh_version'" );
		$this->assertSame( 1, TicketVersion::current( 42 ) );
		$this->assertSame( '1', $this->stored() );
	}

	public function test_bump_on_a_ticket_without_a_version_row_gives_2(): void {
		$this->add_ticket( 42 );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE meta_key = '_swh_version'" );
		$this->assertSame( 2, TicketVersion::bump( 42 ) );
	}

	public function test_claim_ignores_a_cached_version(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->assertSame( 3, TicketVersion::current( 42 ) ); // Primes the cache with 3.
		$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = '4' WHERE post_id = 42 AND meta_key = '_swh_version'" );
		$this->assertFalse( TicketVersion::claim( 42, 3 ), 'the cached 3 must not decide' );
		$this->assertTrue( TicketVersion::claim( 42, 4 ) );
		$this->assertSame( '5', $this->stored() );
	}

	public function test_a_successful_claim_drops_the_post_meta_cache(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->assertSame( 3, TicketVersion::current( 42 ) );
		$this->assertTrue( TicketVersion::claim( 42, 3 ) );
		$this->assertSame( 4, TicketVersion::current( 42 ) );
		$this->assertContains( array( 'wp_cache_delete', 42, 'post_meta' ), $this->store->calls_to( 'wp_cache_delete' ) );
	}

	public function test_a_database_error_on_a_claim_is_not_a_conflict(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_postmeta' );
		$this->expectException( \RuntimeException::class );
		try {
			TicketVersion::claim( 42, 3 );
		} finally {
			$this->db->fails = null;
			$this->assertSame( '3', $this->stored() );
		}
	}

	public function test_a_database_error_on_the_row_read_is_not_a_conflict_for_a_claim(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'SELECT MIN( meta_id )' );
		$thrown          = false;
		try {
			TicketVersion::claim( 42, 3 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		} finally {
			$this->db->fails = null;
		}
		$this->assertTrue( $thrown, 'a failed row read must throw, not return false' );
		$this->assertSame( '3', $this->stored() );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_a_database_error_on_the_row_read_is_logged_and_leaves_a_bump_unchanged(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'SELECT MIN( meta_id )' );
		$this->assertSame( 3, TicketVersion::bump( 42 ) );
		$this->db->fails = null;
		$this->assertSame( '3', $this->stored() );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_a_claim_with_no_canonical_row_returns_false(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		// The seed is a no-op and the row read finds nothing: the row vanished after seeding.
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'SELECT MIN( meta_id )' ) ) {
				$this->db->before_query = null;
				$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE meta_key = '_swh_version'" );
			}
		};
		$this->assertFalse( TicketVersion::claim( 42, 3 ) );
		$this->assertFalse( TicketVersion::claimed( 42 ) );
		$this->assertNull( $this->stored() );
	}

	public function test_the_update_goes_by_primary_key_with_no_subquery(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->db->queries = array();
		$this->assertTrue( TicketVersion::claim( 42, 3 ) );
		$updates = $this->db->queries_like( 'UPDATE wp_postmeta' );
		$this->assertCount( 1, $updates );
		$this->assertMatchesRegularExpression( "/^UPDATE wp_postmeta SET meta_value = meta_value \\+ 1 WHERE meta_id = \\d+ AND meta_value = '3'$/", $updates[0] );
		$this->assertStringNotContainsStringIgnoringCase( 'SELECT', $updates[0] );
		$this->assertCount( 1, $this->db->queries_like( 'SELECT MIN( meta_id )' ) );

		$this->db->queries = array();
		TicketVersion::bump( 42 );
		$updates = $this->db->queries_like( 'UPDATE wp_postmeta' );
		$this->assertCount( 1, $updates );
		$this->assertMatchesRegularExpression( '/^UPDATE wp_postmeta SET meta_value = meta_value \\+ 1 WHERE meta_id = \\d+$/', $updates[0] );
	}

	public function test_a_database_error_on_a_bump_is_logged_by_id_and_changes_nothing(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_postmeta' );
		$this->assertSame( 3, TicketVersion::bump( 42 ) );
		$this->db->fails = null;
		$this->assertSame( '3', $this->stored() );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_duplicate_version_rows_do_not_make_a_ticket_unclaimable(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->db->seed( 'wp_postmeta', array( 'post_id' => 42, 'meta_key' => '_swh_version', 'meta_value' => '3' ) );
		$this->assertTrue( TicketVersion::claim( 42, 3 ), 'two rows changed by one statement is still one winner' );
		$this->assertFalse( TicketVersion::claim( 42, 3 ), 'a second claim at the old version loses' );
		$this->assertTrue( TicketVersion::claim( 42, 4 ) );
		$this->assertSame( 5, TicketVersion::current( 42 ) );
	}

	public function test_a_database_error_while_seeding_is_not_a_conflict(): void {
		$this->add_ticket( 42 );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE meta_key = '_swh_version'" );
		$this->add_meta_fails = true;
		$thrown               = false;
		try {
			TicketVersion::claim( 42, 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		$this->assertTrue( $thrown, 'a failed seed must throw, not return false' );
		$this->assertStringContainsString( '42', $this->log() );
		$this->assertNull( $this->stored() );
		$this->assertSame( 1, TicketVersion::bump( 42 ), 'bump logs and returns the unchanged version' );
		$this->assertNull( $this->stored() );
	}

	public function test_a_late_seed_by_another_request_cannot_win_a_second_claim(): void {
		$this->add_ticket( 42 );
		$this->db->pdo->exec( "DELETE FROM wp_postmeta WHERE meta_key = '_swh_version'" );
		// Request B checked for the row before A seeded it, and inserts its own just before A's claim.
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->db->seed( 'wp_postmeta', array( 'post_id' => 42, 'meta_key' => '_swh_version', 'meta_value' => '1' ) );
			}
		};
		$this->assertTrue( TicketVersion::claim( 42, 1 ), 'A wins' );
		$this->assertFalse( TicketVersion::claim( 42, 1 ), 'B holds the same version and loses' );
		$this->assertSame( 2, TicketVersion::current( 42 ) );
	}

	public function test_rows_that_drifted_apart_follow_the_first_row_only(): void {
		$this->add_ticket( 42, array( '_swh_version' => '2' ) );
		$this->db->seed( 'wp_postmeta', array( 'post_id' => 42, 'meta_key' => '_swh_version', 'meta_value' => '1' ) );
		$this->assertFalse( TicketVersion::claim( 42, 1 ), 'the second row at 1 does not count' );
		$this->assertTrue( TicketVersion::claim( 42, 2 ) );
		$this->assertSame( 3, TicketVersion::current( 42 ) );
	}

	public function test_a_stale_database_error_does_not_fail_the_seed_check(): void {
		$this->add_ticket( 42, array( '_swh_version' => '3' ) );
		$this->db->last_error = 'left over from an earlier query';
		$this->assertTrue( TicketVersion::claim( 42, 3 ) );
	}
}
