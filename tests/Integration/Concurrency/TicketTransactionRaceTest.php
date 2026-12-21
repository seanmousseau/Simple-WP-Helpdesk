<?php
/**
 * Two PHP processes race on one ticket: the version claim and the field write commit together (invariant #18).
 *
 * Real InnoDB (and one MyISAM case), real concurrency through DbTestCase::run_pair(). What each test proves:
 *
 * With the `swh_ticket_write_transactions` filter off (the 4.2.2 path) these fail, so they prove the transaction:
 * 2 (a reader sees the claimed version with the old field), 3 (a failing write is not rolled back), 5 (the loser
 * does not wait for the winner's commit) and 8 (a rollback mid-write is not detected).
 *
 * These pass on that path and guard other things:
 * 1 a deadlock returning: the 4.2.2 derived-table subquery in TicketVersion::update() (lessons-learned, 4.2.2) and
 *   lock-order deadlocks in the transaction path. Fifty pairs, because 4.2.2 deadlocked in about 29 % of pairs;
 *   a 50-pair run misses that with probability near 4 x 10^-8.
 * 6 the no-transaction path on MyISAM: no autocommit statement, and still one winner.
 * 7 the foreign-transaction probe: run() leaves a caller's open transaction alone and does not commit it.
 * 9 two first seeds of a ticket without a version row: one row and one winner.
 *
 * The deferred-hook read from another session is in Db/TicketTransactionTest
 * (test_status_hooks_see_the_priority_written_later_in_the_same_patch).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Concurrency;

use SWH\Concurrency\TicketTransaction;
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
class TicketTransactionRaceTest extends DbTestCase {

	private const EXPECTED_OPTION = 'swh_race_expected';

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		foreach ( array( $wpdb->postmeta, $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy ) as $table ) {
			$this->skip_unless_innodb( $table );
		}
		delete_transient( TicketTransaction::TRANSIENT );
		TicketTransaction::use_probe( null );
		TicketVersion::forget_claims();
	}

	public function tear_down(): void {
		delete_option( self::EXPECTED_OPTION );
		delete_transient( TicketTransaction::TRANSIENT );
		TicketTransaction::use_probe( null );
		parent::tear_down();
	}

	/** A ticket at version 1, priority `low`, status Open. */
	private function ticket(): int {
		$id = $this->track_post(
			self::factory()->post->create(
				array(
					'post_type'  => 'helpdesk_ticket',
					'post_title' => 'CLAUDE-TEST- ticket race',
				)
			)
		);
		update_post_meta( $id, '_ticket_status', 'Open' );
		update_post_meta( $id, '_ticket_priority', 'low' );
		TicketVersion::forget_claims();
		return $id;
	}

	/** One value from another connection. */
	private function scalar( string $sql ): string {
		$result = $this->connection( 'reader' )->query( $sql );
		$row    = $result instanceof \mysqli_result ? $result->fetch_row() : null;
		return is_array( $row ) && null !== $row[0] ? (string) $row[0] : '';
	}

	/** The committed version and priority, read together in one statement by another connection. @return array{0:string,1:string} */
	private function committed( int $id ): array {
		global $wpdb;
		$result = $this->connection( 'reader' )->query(
			sprintf(
				"SELECT (SELECT meta_value FROM `%1\$s` WHERE post_id = %2\$d AND meta_key = '%3\$s' ORDER BY meta_id LIMIT 1), (SELECT meta_value FROM `%1\$s` WHERE post_id = %2\$d AND meta_key = '_ticket_priority' ORDER BY meta_id LIMIT 1)",
				$wpdb->postmeta,
				$id,
				TicketVersion::META_KEY
			)
		);
		$row    = $result instanceof \mysqli_result ? $result->fetch_row() : null;
		return is_array( $row ) ? array( (string) $row[0], (string) $row[1] ) : array( '', '' );
	}

	/** Puts the ticket back at priority `low` and tells the children which version to claim (the version now stored). */
	private function reset_race( int $id ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = 'low' WHERE post_id = %d AND meta_key = '_ticket_priority'", $id ) );
		update_option( self::EXPECTED_OPTION, (int) $this->committed( $id )[0], false );
		wp_cache_delete( $id, 'post_meta' );
	}

	/**
	 * One side of a race: claim the version stored when the pair was set up and write a priority.
	 *
	 * @param int    $ticket_id Ticket.
	 * @param string $priority  What to write.
	 * @param int    $sleep_ms  Hold the write open this long.
	 * @return array{won: bool, priority: string, seconds: float, slept_until: float|null, finished: float}
	 */
	private static function side( int $ticket_id, string $priority, int $sleep_ms = 0 ): array {
		global $wpdb;
		TicketVersion::forget_claims();
		$expected = (int) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::EXPECTED_OPTION ) );
		$start    = microtime( true );
		$slept    = null;
		$outcome  = TicketTransaction::run(
			$ticket_id,
			$expected,
			static function () use ( $ticket_id, $priority, $sleep_ms, &$slept ) {
				update_post_meta( $ticket_id, '_ticket_priority', $priority );
				if ( $sleep_ms > 0 ) {
					usleep( $sleep_ms * 1000 );
					$slept = microtime( true ); // Absolute: both children share the host clock.
				}
			}
		);
		$finished = microtime( true );
		return array(
			'won'         => $outcome['won'],
			'priority'    => $priority,
			'seconds'     => $finished - $start,
			'slept_until' => $slept,
			'finished'    => $finished,
		);
	}

	/** @return array{won: bool, priority: string, seconds: float, slept_until: float|null, finished: float} */
	public static function side_high( int $ticket_id ): array {
		return self::side( $ticket_id, 'high' );
	}

	/** @return array{won: bool, priority: string, seconds: float, slept_until: float|null, finished: float} */
	public static function side_urgent( int $ticket_id ): array {
		return self::side( $ticket_id, 'urgent' );
	}

	/** @return array{won: bool, priority: string, seconds: float, slept_until: float|null, finished: float} */
	public static function side_slow_high( int $ticket_id ): array {
		return self::side( $ticket_id, 'high', 1000 );
	}

	/** @return array{won: bool, priority: string, seconds: float, slept_until: float|null, finished: float} */
	public static function side_slow_urgent( int $ticket_id ): array {
		return self::side( $ticket_id, 'urgent', 1000 );
	}

	/** Claims version 1 of the ticket (what two first seeds both read) and writes a priority. @return array{won: bool, priority: string} */
	public static function seed_side_high( int $ticket_id ): array {
		TicketVersion::forget_claims();
		$won = TicketTransaction::run( $ticket_id, 1, static fn() => update_post_meta( $ticket_id, '_ticket_priority', 'high' ) )['won'];
		return array(
			'won'      => $won,
			'priority' => 'high',
		);
	}

	/** @return array{won: bool, priority: string} */
	public static function seed_side_urgent( int $ticket_id ): array {
		TicketVersion::forget_claims();
		$won = TicketTransaction::run( $ticket_id, 1, static fn() => update_post_meta( $ticket_id, '_ticket_priority', 'urgent' ) )['won'];
		return array(
			'won'      => $won,
			'priority' => 'urgent',
		);
	}

	/**
	 * Asserts exactly one winner per pair, no error entries, and that the stored priority is the winner's each time.
	 *
	 * @param list<array{0: mixed, 1: mixed}> $rows    run_pair() rows.
	 * @param list<string>                    $stored  The priority stored after each pair.
	 */
	private function assert_one_winner_each( array $rows, array $stored ): void {
		foreach ( $rows as $i => $pair ) {
			$this->assertArrayHasKey( 'won', $pair[0], "Pair $i side A: " . wp_json_encode( $pair[0] ) );
			$this->assertArrayHasKey( 'won', $pair[1], "Pair $i side B: " . wp_json_encode( $pair[1] ) );
			$winners = array_values( array_filter( $pair, static fn( $side ) => true === $side['won'] ) );
			$this->assertCount( 1, $winners, "Pair $i: exactly one winner (" . wp_json_encode( $pair ) . ')' );
			$this->assertSame( $winners[0]['priority'], $stored[ $i ], "Pair $i: the stored priority is the winner's" );
		}
	}

	/** Guards against a deadlock coming back (see the class docblock): 1213 or 1205 would show as an error entry. */
	public function test_two_patches_with_one_expected_version_give_exactly_one_winner(): void {
		$id     = $this->ticket();
		$stored = array();
		$rows   = $this->run_pair(
			self::class . '::side_high',
			self::class . '::side_urgent',
			50,
			function () use ( $id, &$stored ) {
				$stored[] = $this->committed( $id )[1]; // What the previous pair left; the first entry is dropped below.
				$this->reset_race( $id );
			},
			array( $id )
		);
		$stored[] = $this->committed( $id )[1];
		$stored   = array_slice( $stored, 1 ); // Entry 0 was read before the first pair.

		$this->assert_one_winner_each( $rows, $stored );
		$this->assertSame( '51', $this->committed( $id )[0], 'Fifty pairs, fifty claims.' );
	}

	public function test_a_reader_never_sees_the_new_version_with_old_fields(): void {
		$id   = $this->ticket();
		$seen = null;
		$this->interleave(
			'/^UPDATE `?\S*postmeta`? SET `?meta_value`? = .high./',
			function () use ( $id, &$seen ) {
				$seen = $this->committed( $id );
			}
		);

		$outcome = TicketTransaction::run( $id, 1, static fn() => update_post_meta( $id, '_ticket_priority', 'high' ) );

		$this->assertTrue( $outcome['won'] );
		$this->assertSame( array( '1', 'low' ), $seen, 'Before the COMMIT another session sees neither the claimed version nor the new priority.' );
		$this->assertSame( array( '2', 'high' ), $this->committed( $id ) );
	}

	public function test_a_failing_write_rolls_back_the_claim_and_every_field(): void {
		$id     = $this->ticket();
		$before = did_action( 'swh_ticket_status_changed' );

		try {
			TicketTransaction::run(
				$id,
				1,
				static function () use ( $id ) {
					swh_set_ticket_status( $id, 'Closed' );
					update_post_meta( $id, '_ticket_priority', 'high' );
					throw new \LogicException( 'CLAUDE-TEST- write failed' );
				}
			);
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertInstanceOf( \LogicException::class, $e->getPrevious() );
		}

		$this->assertSame( array( '1', 'low' ), $this->committed( $id ), 'The version and the priority are as they were.' );
		$this->assertSame( 'Open', $this->scalar( sprintf( "SELECT meta_value FROM `%s` WHERE post_id = %d AND meta_key = '_ticket_status' LIMIT 1", $GLOBALS['wpdb']->postmeta, $id ) ), 'So is the status.' );
		$this->assertSame( $before, did_action( 'swh_ticket_status_changed' ), 'The held hook never ran.' );
	}

	public function test_a_loser_waits_for_the_winner_and_gets_a_conflict(): void {
		$id   = $this->ticket();
		$rows = $this->run_pair(
			self::class . '::side_slow_high',
			self::class . '::side_slow_urgent',
			1,
			function () use ( $id ) {
				$this->reset_race( $id );
			},
			array( $id )
		);

		$this->assertArrayHasKey( 'won', $rows[0][0], wp_json_encode( $rows[0][0] ) );
		$this->assertArrayHasKey( 'won', $rows[0][1], wp_json_encode( $rows[0][1] ) );
		$losers  = array_values( array_filter( $rows[0], static fn( $side ) => false === $side['won'] ) );
		$winners = array_values( array_filter( $rows[0], static fn( $side ) => true === $side['won'] ) );
		$this->assertCount( 1, $losers, 'One loser, no error entry.' );
		$this->assertCount( 1, $winners );
		$this->assertNotNull( $winners[0]['slept_until'], 'The winner ran its write.' );
		$this->assertGreaterThan( $winners[0]['slept_until'], $losers[0]['finished'], 'The loser answered only after the winner finished its write: it waited for the commit.' );
		$this->assertLessThan( 10.0, $losers[0]['seconds'] );
	}

	public function test_myisam_postmeta_uses_no_transaction_and_still_has_one_winner(): void {
		global $wpdb;
		$id = $this->ticket();
		$this->use_myisam( $wpdb->postmeta );
		delete_transient( TicketTransaction::TRANSIENT );
		TicketTransaction::use_probe( null );

		$log    = array();
		$filter = static function ( $query ) use ( &$log ) {
			$log[] = (string) $query;
			return $query;
		};
		add_filter( 'query', $filter, PHP_INT_MAX );
		try {
			$outcome = TicketTransaction::run( $id, 1, static fn() => update_post_meta( $id, '_ticket_priority', 'high' ) );
		} finally {
			remove_filter( 'query', $filter, PHP_INT_MAX );
		}
		$this->assertTrue( $outcome['won'] );
		$this->assertSame( array(), preg_grep( '/autocommit/i', $log ), 'MyISAM cannot roll back: run() opens no transaction.' );

		$stored = array();
		$rows   = $this->run_pair(
			self::class . '::side_high',
			self::class . '::side_urgent',
			20,
			function () use ( $id, &$stored ) {
				$stored[] = $this->committed( $id )[1];
				$this->reset_race( $id );
			},
			array( $id )
		);
		$stored[] = $this->committed( $id )[1];

		$this->assert_one_winner_each( $rows, array_slice( $stored, 1 ) );
	}

	public function test_a_foreign_transaction_stays_open_and_owns_the_writes(): void {
		global $wpdb;
		$id  = $this->ticket();
		$log = array();
		$filter = static function ( $query ) use ( &$log ) {
			$log[] = (string) $query;
			return $query;
		};
		TicketTransaction::use_probe( null );
		$wpdb->query( 'START TRANSACTION' );
		$wpdb->get_var( 'SELECT 1' );
		add_filter( 'query', $filter, PHP_INT_MAX );
		$still_open = null;
		$seen       = null;
		try {
			$outcome = TicketTransaction::run( $id, 1, static fn() => update_post_meta( $id, '_ticket_priority', 'high' ) );
			remove_filter( 'query', $filter, PHP_INT_MAX );
			$seen = $this->committed( $id );
			if ( 'mariadb' === $this->server_info()['vendor'] ) {
				$still_open = (string) $wpdb->get_var( 'SELECT @@in_transaction' );
			}
		} finally {
			remove_filter( 'query', $filter, PHP_INT_MAX );
			$wpdb->query( 'ROLLBACK' );
		}

		$this->assertTrue( $outcome['won'] );
		$this->assertSame( array(), preg_grep( '/SET\s+autocommit/i', $log ), 'run() issued no SET autocommit inside the caller\'s transaction.' );
		$this->assertSame( array( '1', 'low' ), $seen, 'Nothing was committed behind the caller\'s back.' );
		if ( null !== $still_open ) {
			$this->assertSame( '1', $still_open, 'The caller\'s transaction is still open.' );
		}
		$this->assertSame( array( '1', 'low' ), $this->committed( $id ), 'The caller\'s rollback discarded the run\'s writes with its own.' );
	}

	public function test_a_server_side_rollback_mid_write_is_detected_and_later_writes_are_discarded(): void {
		$id = $this->ticket();

		try {
			TicketTransaction::run(
				$id,
				1,
				static function () use ( $id ) {
					$GLOBALS['wpdb']->query( 'ROLLBACK' ); // What a deadlock victim's session looks like: the claim is gone.
					update_post_meta( $id, '_ticket_priority', 'high' );
				}
			);
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'Ticket write transaction failed.', $e->getMessage() );
		}

		$this->assertSame( array( '1', 'low' ), $this->committed( $id ), 'The write made after the rollback was discarded too.' );
		$this->assertSame( '1', (string) $GLOBALS['wpdb']->get_var( 'SELECT @@autocommit' ) );
	}

	public function test_two_first_seeds_converge_on_one_row_and_one_winner(): void {
		global $wpdb;
		$id     = $this->ticket();
		$counts = array();
		$stored = array();
		$rows   = $this->run_pair(
			self::class . '::seed_side_high',
			self::class . '::seed_side_urgent',
			30,
			function () use ( $id, $wpdb, &$counts, &$stored ) {
				$counts[] = (int) $this->scalar( sprintf( "SELECT COUNT(*) FROM `%s` WHERE post_id = %d AND meta_key = '%s'", $wpdb->postmeta, $id, TicketVersion::META_KEY ) );
				$stored[] = $this->committed( $id )[1];
				$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_value = 'low' WHERE post_id = %d AND meta_key = '_ticket_priority'", $id ) );
				$wpdb->delete( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => TicketVersion::META_KEY ) );
				wp_cache_delete( $id, 'post_meta' );
			},
			array( $id )
		);
		$counts[] = (int) $this->scalar( sprintf( "SELECT COUNT(*) FROM `%s` WHERE post_id = %d AND meta_key = '%s'", $wpdb->postmeta, $id, TicketVersion::META_KEY ) );

		$stored[] = $this->committed( $id )[1];
		$this->assert_one_winner_each( $rows, array_slice( $stored, 1 ) );
		$this->assertSame( array_fill( 0, 30, 1 ), array_slice( $counts, 1 ), 'Every pair ended with one version row.' );
	}
}
