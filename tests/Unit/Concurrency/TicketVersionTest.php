<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Concurrency;

use PHPUnit\Framework\TestCase;
use SWH\Concurrency\TicketVersion;
use SWH\Tests\Support\TicketVersionFixtures;

require_once dirname( __DIR__, 2 ) . '/Support/TicketVersionFixtures.php';

/**
 * The ticket version is claimed and bumped in one UPDATE each, after a plain read of the row id (#590).
 */
final class TicketVersionTest extends TestCase {

	use TicketVersionFixtures;

	protected function setUp(): void {
		$this->boot_version_db();
		TicketVersion::forget_claims();
	}

	protected function tearDown(): void {
		$this->shut_down_version_db();
	}

	public function test_current_returns_1_when_meta_missing(): void {
		$this->add_version_row( 42, '' );
		$this->delete_version_row();
		$this->assertSame( 1, TicketVersion::current( 42 ) );
	}

	public function test_current_returns_stored_integer(): void {
		$this->add_version_row( 42, '7' );
		$this->assertSame( 7, TicketVersion::current( 42 ) );
	}

	public function test_check_passes_when_versions_match(): void {
		$this->add_version_row( 42, '5' );
		$this->assertTrue( TicketVersion::check( 42, 5 ) );
	}

	public function test_check_fails_on_version_mismatch(): void {
		$this->add_version_row( 42, '5' );
		$this->assertFalse( TicketVersion::check( 42, 4 ) );
	}

	public function test_bump_increments_and_persists(): void {
		$this->add_version_row( 42, '3' );
		$this->assertSame( 4, TicketVersion::bump( 42 ) );
		$this->assertSame( '4', $this->stored_version() );
	}

	public function test_two_claims_with_the_same_expected_version_have_exactly_one_winner(): void {
		$this->add_version_row( 42, '3' );
		$first  = TicketVersion::claim( 42, 3 );
		$second = TicketVersion::claim( 42, 3 );
		$this->assertTrue( $first );
		$this->assertFalse( $second );
		$this->assertSame( '4', $this->stored_version() );
	}

	public function test_a_won_claim_is_recorded_for_the_request_and_a_lost_one_is_not(): void {
		$this->add_version_row( 42, '3' );
		$this->add_version_row( 43, '3' );
		$this->assertFalse( TicketVersion::claimed( 42 ) );

		TicketVersion::claim( 42, 3 );
		TicketVersion::claim( 43, 2 );

		$this->assertTrue( TicketVersion::claimed( 42 ) );
		$this->assertFalse( TicketVersion::claimed( 43 ), 'A lost claim is not a claim.' );

		TicketVersion::forget_claims();
		$this->assertFalse( TicketVersion::claimed( 42 ) );
	}

	public function test_a_claim_racing_another_process_loses_without_a_write(): void {
		$this->add_version_row( 42, '3' );
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->set_version_raw( 42, '4' );
			}
		};
		$this->assertFalse( TicketVersion::claim( 42, 3 ) );
		$this->assertSame( '4', $this->stored_version() );
	}

	public function test_a_claim_with_a_stale_version_fails_and_changes_nothing(): void {
		$this->add_version_row( 42, '5' );
		$this->assertFalse( TicketVersion::claim( 42, 4 ) );
		$this->assertSame( '5', $this->stored_version() );
	}

	public function test_two_bumps_add_two(): void {
		$this->add_version_row( 42, '3' );
		$fired                  = false;
		$this->db->before_query = function ( string $sql ) use ( &$fired ): void {
			if ( ! $fired && str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$fired                  = true;
				$this->db->before_query = null;
				$this->set_version_raw( 42, '4' );
			}
		};
		$bumped = TicketVersion::bump( 42 );
		$this->assertTrue( $fired, 'bump() must change the version in one SQL statement' );
		$this->assertSame( '5', $this->stored_version() );
		$this->assertSame( 5, $bumped );
	}

	public function test_a_ticket_without_a_version_row_starts_at_1_and_can_be_claimed(): void {
		$this->add_version_row( 42, '3' );
		$this->delete_version_row();
		$this->assertTrue( TicketVersion::claim( 42, 1 ) );
		$this->assertSame( '2', $this->stored_version() );
		$this->assertSame( 2, TicketVersion::current( 42 ) );
	}

	public function test_a_ticket_without_a_version_row_is_seeded_by_current(): void {
		$this->add_version_row( 42, '3' );
		$this->delete_version_row();
		$this->assertSame( 1, TicketVersion::current( 42 ) );
		$this->assertSame( '1', $this->stored_version() );
	}

	public function test_bump_on_a_ticket_without_a_version_row_gives_2(): void {
		$this->add_version_row( 42, '3' );
		$this->delete_version_row();
		$this->assertSame( 2, TicketVersion::bump( 42 ) );
	}

	public function test_claim_ignores_a_cached_version(): void {
		$this->add_version_row( 42, '3' );
		$this->assertSame( 3, TicketVersion::current( 42 ) ); // Primes the cache with 3.
		$this->set_version_raw( 42, '4' );
		$this->assertFalse( TicketVersion::claim( 42, 3 ), 'the cached 3 must not decide' );
		$this->assertTrue( TicketVersion::claim( 42, 4 ) );
		$this->assertSame( '5', $this->stored_version() );
	}

	public function test_a_successful_claim_drops_the_post_meta_cache(): void {
		$this->add_version_row( 42, '3' );
		$this->assertSame( 3, TicketVersion::current( 42 ) );
		$this->assertTrue( TicketVersion::claim( 42, 3 ) );
		$this->assertSame( 4, TicketVersion::current( 42 ) );
		$this->assertContains( array( 'wp_cache_delete', 42, 'post_meta' ), $this->store->calls_to( 'wp_cache_delete' ) );
	}

	public function test_a_database_error_on_a_claim_is_not_a_conflict(): void {
		$this->add_version_row( 42, '3' );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_postmeta' );
		$this->expectException( \RuntimeException::class );
		try {
			TicketVersion::claim( 42, 3 );
		} finally {
			$this->db->fails = null;
			$this->assertSame( '3', $this->stored_version() );
		}
	}

	public function test_a_database_error_on_the_row_read_is_not_a_conflict_for_a_claim(): void {
		$this->add_version_row( 42, '3' );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'SELECT meta_id, meta_value' );
		$thrown          = false;
		try {
			TicketVersion::claim( 42, 3 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		} finally {
			$this->db->fails = null;
		}
		$this->assertTrue( $thrown, 'a failed row read must throw, not return false' );
		$this->assertSame( '3', $this->stored_version() );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_a_database_error_on_the_row_read_is_logged_and_leaves_a_bump_unchanged(): void {
		$this->add_version_row( 42, '3' );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'SELECT meta_id, meta_value' );
		$this->assertSame( 3, TicketVersion::bump( 42 ) );
		$this->db->fails = null;
		$this->assertSame( '3', $this->stored_version() );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_a_claim_whose_row_vanished_before_the_update_returns_false(): void {
		$this->add_version_row( 42, '3' );
		// The row is read, then removed by another process before this claim's UPDATE.
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->delete_version_row();
			}
		};
		$this->assertFalse( TicketVersion::claim( 42, 3 ) );
		$this->assertFalse( TicketVersion::claimed( 42 ) );
		$this->assertNull( $this->stored_version() );
	}

	public function test_the_update_goes_by_primary_key_with_no_subquery(): void {
		$this->add_version_row( 42, '3' );
		$this->db->queries = array();
		$this->assertTrue( TicketVersion::claim( 42, 3 ) );
		$updates = $this->db->queries_like( 'UPDATE wp_postmeta' );
		$this->assertCount( 1, $updates );
		$this->assertMatchesRegularExpression( "/^UPDATE wp_postmeta SET meta_value = meta_value \\+ 1 WHERE meta_id = \\d+ AND meta_value = '3'$/", $updates[0] );
		$this->assertStringNotContainsStringIgnoringCase( 'SELECT', $updates[0] );
		$this->assertCount( 2, $this->db->queries_like( 'SELECT meta_id, meta_value' ), 'the row read, then the read that confirms the claim is on the lowest row' );

		$this->db->queries = array();
		TicketVersion::bump( 42 );
		$updates = $this->db->queries_like( 'UPDATE wp_postmeta' );
		$this->assertCount( 1, $updates );
		$this->assertMatchesRegularExpression( '/^UPDATE wp_postmeta SET meta_value = meta_value \\+ 1 WHERE meta_id = \\d+$/', $updates[0] );
	}

	public function test_a_database_error_on_a_bump_is_logged_by_id_and_changes_nothing(): void {
		$this->add_version_row( 42, '3' );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_postmeta' );
		$this->assertSame( 3, TicketVersion::bump( 42 ) );
		$this->db->fails = null;
		$this->assertSame( '3', $this->stored_version() );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_duplicate_version_rows_do_not_make_a_ticket_unclaimable(): void {
		$this->add_version_row( 42, '3' );
		$this->add_version_row( 42, '3' );
		$this->assertTrue( TicketVersion::claim( 42, 3 ), 'two rows changed by one statement is still one winner' );
		$this->assertFalse( TicketVersion::claim( 42, 3 ), 'a second claim at the old version loses' );
		$this->assertTrue( TicketVersion::claim( 42, 4 ) );
		$this->assertSame( 5, TicketVersion::current( 42 ) );
	}

	public function test_a_database_error_while_seeding_is_not_a_conflict(): void {
		$this->add_version_row( 42, '3' );
		$this->delete_version_row();
		$this->add_meta_fails = true;
		$thrown               = false;
		try {
			TicketVersion::claim( 42, 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		}
		$this->assertTrue( $thrown, 'a failed seed must throw, not return false' );
		$this->assertStringContainsString( '42', $this->log() );
		$this->assertNull( $this->stored_version() );
		$this->assertSame( 1, TicketVersion::bump( 42 ), 'bump logs and returns the unchanged version' );
		$this->assertNull( $this->stored_version() );
	}

	public function test_a_late_seed_by_another_request_cannot_win_a_second_claim(): void {
		$this->add_version_row( 42, '3' );
		$this->delete_version_row();
		// Request B checked for the row before A seeded it, and inserts its own just before A's claim.
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->add_version_row( 42, '1' );
			}
		};
		$this->assertTrue( TicketVersion::claim( 42, 1 ), 'A wins' );
		$this->assertFalse( TicketVersion::claim( 42, 1 ), 'B holds the same version and loses' );
		$this->assertSame( 2, TicketVersion::current( 42 ) );
	}

	public function test_rows_that_drifted_apart_follow_the_first_row_only(): void {
		$this->add_version_row( 42, '2' );
		$this->add_version_row( 42, '1' );
		$this->assertFalse( TicketVersion::claim( 42, 1 ), 'the second row at 1 does not count' );
		$this->assertTrue( TicketVersion::claim( 42, 2 ) );
		$this->assertSame( 3, TicketVersion::current( 42 ) );
	}

	public function test_a_stale_database_error_does_not_fail_the_seed_check(): void {
		$this->add_version_row( 42, '3' );
		$this->db->last_error = 'left over from an earlier query';
		$this->assertTrue( TicketVersion::claim( 42, 3 ) );
	}

	public function test_a_claim_on_an_existing_row_runs_two_selects_and_one_update(): void {
		$this->add_version_row( 42, '3' );
		$this->db->queries = array();
		$this->assertTrue( TicketVersion::claim( 42, 3 ) );
		$this->assertCount( 2, $this->db->queries_like( 'SELECT' ), 'the row read and the confirming read, no COUNT' );
		$this->assertCount( 1, $this->db->queries_like( 'UPDATE' ) );
		$this->assertStringContainsString( 'LIMIT 2', $this->db->queries_like( 'SELECT' )[0] );
	}

	public function test_a_claim_that_is_not_asked_to_confirm_reads_nothing_after_its_update(): void {
		$this->add_version_row( 42, '3' );
		$meta_id           = TicketVersion::prepare_row( 42 );
		$this->db->queries = array();
		$this->assertTrue( TicketVersion::claim( 42, 3, $meta_id, false ) );
		$this->assertCount( 0, $this->db->queries_like( 'SELECT' ) );
		$this->assertCount( 1, $this->db->queries_like( 'UPDATE' ) );
		$this->assertTrue( TicketVersion::claimed( 42 ) );
		$this->assertFalse( TicketVersion::claim( 42, 3, $meta_id, false ), 'The compare-and-set still decides.' );
	}

	public function test_a_missing_row_is_seeded_once_then_claimed(): void {
		$this->add_version_row( 42, '3' );
		$this->delete_version_row();
		$this->assertTrue( TicketVersion::claim( 42, 1 ) );
		$this->assertSame( array( '2' ), $this->version_rows( 42 ), 'one row, seeded once' );
	}

	public function test_a_zero_version_is_repaired_and_can_be_claimed_with_1(): void {
		$this->add_version_row( 42, '0' );
		$this->assertTrue( TicketVersion::claim( 42, 1 ) );
		$this->assertSame( '2', $this->stored_version() );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_a_non_numeric_version_is_repaired_and_can_be_claimed_with_1(): void {
		$this->add_version_row( 42, 'abc' );
		$this->assertTrue( TicketVersion::claim( 42, 1 ) );
		$this->assertSame( '2', $this->stored_version() );
		$this->assertStringNotContainsString( 'abc', $this->log() );
	}

	public function test_a_repair_that_fails_is_a_database_error_not_a_conflict(): void {
		$this->add_version_row( 42, '0' );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_postmeta SET meta_value = \'' );
		$thrown          = false;
		try {
			TicketVersion::claim( 42, 1 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		} finally {
			$this->db->fails = null;
		}
		$this->assertTrue( $thrown );
		$this->assertSame( '0', $this->stored_version() );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_a_concurrent_repair_by_another_process_is_not_overwritten(): void {
		$this->add_version_row( 42, '0' );
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_postmeta SET meta_value = \'' ) ) {
				$this->db->before_query = null;
				$this->set_version_raw( 42, '5' );
			}
		};
		$this->assertSame( 5, TicketVersion::read( 42 ), 'the repair matched nothing and used what the other process wrote' );
		$this->assertSame( '', $this->log(), 'A repair that changed no row is not logged.' );
		$this->assertSame( '5', $this->stored_version() );
		$this->assertTrue( TicketVersion::claim( 42, 5 ) );
		$this->assertSame( '6', $this->stored_version() );
	}

	public function test_check_throws_on_a_database_error_and_never_reports_a_mismatch(): void {
		$this->add_version_row( 42, '3' );
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'SELECT meta_id, meta_value' );
		$thrown          = false;
		try {
			TicketVersion::check( 42, 3 );
		} catch ( \RuntimeException $e ) {
			$thrown = true;
		} finally {
			$this->db->fails = null;
		}
		$this->assertTrue( $thrown );
		$this->assertStringContainsString( '42', $this->log() );
	}

	public function test_check_ignores_a_cached_empty_meta_array(): void {
		\get_post_meta( 42, TicketVersion::META_KEY, true ); // Primes this process's cache with "no row".
		$this->add_version_row( 42, '7' ); // Another process writes the row; this cache does not see it.
		$this->assertTrue( TicketVersion::check( 42, 7 ) );
		$this->assertFalse( TicketVersion::check( 42, 1 ) );
	}

	public function test_a_null_version_is_repaired_and_can_be_claimed_with_1(): void {
		$this->add_version_row( 42, '' );
		$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = NULL WHERE post_id = 42 AND meta_key = '_swh_version'" );
		$this->assertTrue( TicketVersion::claim( 42, 1 ) );
		$this->assertSame( '2', $this->stored_version() );
	}

	public function test_a_padded_version_keeps_its_number_so_the_version_never_moves_backwards(): void {
		foreach ( array( '05', '5.5', ' 5' ) as $raw ) {
			TicketVersion::forget_claims();
			$this->delete_version_row();
			$this->add_version_row( 42, $raw );
			$this->assertSame( 5, TicketVersion::current( 42 ), "current() shows 5 for '$raw'" );
			$this->assertFalse( TicketVersion::claim( 42, 1 ), "a stale claim(1) loses for '$raw'" );
			$this->assertSame( '5', $this->stored_version(), "repaired to 5 for '$raw'" );
			$this->assertTrue( TicketVersion::claim( 42, 5 ) );
			$this->assertSame( '6', $this->stored_version() );
		}
	}

	public function test_text_is_repaired_to_1(): void {
		$this->add_version_row( 42, 'abc' );
		$this->assertSame( 1, TicketVersion::read( 42 ) );
		$this->assertSame( '1', $this->stored_version() );
	}

	private function post( string $type ): \WP_Post {
		return new \WP_Post( array( 'post_type' => $type ) );
	}

	public function test_a_new_ticket_gets_version_1_from_any_creator(): void {
		TicketVersion::seed_new_ticket( 50, $this->post( 'helpdesk_ticket' ), false );
		$this->assertSame( array( '1' ), $this->version_rows( 50 ) );

		// A creator that already passed meta_input keeps its row; the seed adds no second one.
		$this->add_version_row( 51, '1' );
		TicketVersion::seed_new_ticket( 51, $this->post( 'helpdesk_ticket' ), false );
		$this->assertSame( array( '1' ), $this->version_rows( 51 ) );

		// Another post type, and an update of an existing ticket, get nothing.
		TicketVersion::seed_new_ticket( 52, $this->post( 'post' ), false );
		TicketVersion::seed_new_ticket( 53, $this->post( 'helpdesk_ticket' ), true );
		$this->assertSame( array(), $this->version_rows( 52 ) );
		$this->assertSame( array(), $this->version_rows( 53 ) );
	}

	public function test_duplicate_rows_are_reduced_to_the_lowest_before_a_claim(): void {
		$lowest = $this->add_version_row( 42, '3' );
		$this->add_version_row( 42, '9' );
		$this->add_version_row( 42, '4' );
		$this->add_version_row( 43, '8' );

		$this->assertSame( $lowest, TicketVersion::prepare_row( 42 ) );
		$this->assertSame( array( '9' ), $this->version_rows( 42 ), 'One row, carrying the highest version.' );
		$this->assertSame( array( '8' ), $this->version_rows( 43 ), 'Another ticket is untouched.' );
		$this->assertFalse( TicketVersion::claim( 42, 3 ) );
		$this->assertTrue( TicketVersion::claim( 42, 9 ) );
		$this->assertSame( array( '10' ), $this->version_rows( 42 ) );
	}

	/**
	 * SQLite cannot show autoinc commit order, so the lower row is given an explicit meta_id here;
	 * the real race (MySQL, innodb_autoinc_lock_mode=2) is the Task 8.8 concurrency test 9.
	 */
	public function test_a_claim_on_a_row_that_is_no_longer_canonical_loses_and_removes_it(): void {
		$this->add_version_row( 42, '3', 50 );
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->add_version_row( 42, '3', 40 );
			}
		};
		$this->assertFalse( TicketVersion::claim( 42, 3 ) );
		$this->assertFalse( TicketVersion::claimed( 42 ), 'A lost claim is not a claim.' );
		$this->assertSame( array( '4' ), $this->version_rows( 42 ), 'Only the lower row is left; it took the higher version, so nothing goes back.' );
	}

	public function test_a_claim_given_a_row_id_does_not_locate_the_row(): void {
		$id = $this->add_version_row( 42, '3' );
		$this->db->queries = array();
		$this->assertTrue( TicketVersion::claim( 42, 3, $id ) );
		$this->assertCount( 1, $this->db->queries_like( 'UPDATE wp_postmeta' ) );
		$this->assertSame( '4', $this->stored_version() );
	}

	public function test_a_late_lower_row_never_throws_away_a_won_version(): void {
		// Row 10 committed late with '1'; row 11 was seeded first and already won a claim (1 to 2).
		$this->add_version_row( 42, '1', 10 );
		$this->add_version_row( 42, '2', 11 );

		$this->assertSame( 10, TicketVersion::prepare_row( 42 ) );
		$this->assertSame( array( '2' ), $this->version_rows( 42 ), 'One row, and the version did not go back.' );
		$this->assertFalse( TicketVersion::claim( 42, 1 ), 'The stale reader loses: no second winner.' );
		$this->assertTrue( TicketVersion::claim( 42, 2 ) );
		$this->assertSame( array( '3' ), $this->version_rows( 42 ) );
	}

	public function test_a_duplicate_that_changes_while_it_is_reduced_is_read_again(): void {
		$this->add_version_row( 42, '1', 10 );
		$this->add_version_row( 42, '2', 11 );
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'DELETE FROM wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->db->pdo->exec( "UPDATE wp_postmeta SET meta_value = '5' WHERE meta_id = 11" ); // Another process claimed on it.
			}
		};
		TicketVersion::prepare_row( 42 );
		$this->assertSame( array( '5' ), $this->version_rows( 42 ), 'The newer value is kept, not deleted.' );
	}

	public function test_rows_that_keep_changing_are_a_logged_database_error_not_a_guess(): void {
		$this->add_version_row( 42, '1', 10 );
		$this->add_version_row( 42, '2', 11 );
		$n                      = 2;
		$this->db->before_query = function ( string $sql ) use ( &$n ): void {
			if ( str_starts_with( $sql, 'DELETE FROM wp_postmeta' ) ) {
				$this->db->pdo->exec( 'UPDATE wp_postmeta SET meta_value = ' . ( ++$n + 10 ) . ' WHERE meta_id = 11' );
			}
		};
		try {
			TicketVersion::prepare_row( 42 );
			$this->fail( 'Expected an exception.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'dedupe', $this->log() );
			$this->assertStringContainsString( '(ticket 42)', $this->log() );
		}
	}

	public function test_a_claim_that_loses_on_a_duplicate_never_deletes_a_higher_version(): void {
		// A seeded row 11 and won 1 to 2; E reads it as canonical, then a late row 10 ('1') commits before E's UPDATE.
		$this->add_version_row( 42, '2', 11 );
		$this->db->before_query = function ( string $sql ): void {
			if ( str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
				$this->db->before_query = null;
				$this->add_version_row( 42, '1', 10 );
			}
		};
		$this->assertFalse( TicketVersion::claim( 42, 2 ), 'E landed on a duplicate: it loses.' );
		$rows = $this->version_rows( 42 );
		$this->assertCount( 1, $rows );
		$this->assertGreaterThanOrEqual( 3, (int) $rows[0], 'The raised version survives; it never goes back to 1.' );
		$this->assertFalse( TicketVersion::claim( 42, 1 ), 'A stale reader still loses.' );
	}

	public function test_a_padded_lowest_row_keeps_its_number_against_a_smaller_duplicate(): void {
		$this->add_version_row( 42, '05', 10 );
		$this->add_version_row( 42, '3', 11 );
		TicketVersion::prepare_row( 42 );
		$this->assertSame( array( '5' ), $this->version_rows( 42 ) );
	}
}
