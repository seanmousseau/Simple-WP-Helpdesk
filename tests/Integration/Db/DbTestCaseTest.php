<?php
/**
 * Self-tests for the DbTestCase race harness.
 *
 * Each test proves one promise the harness makes to the race tests built on
 * it (ticket versions, webhook subscriptions): writes really commit, the
 * second connection is a separate session, interleave() fires exactly once
 * and fails loudly when it never fires, engines are restored, run_pair()
 * gives true concurrency, and server_info() names the matrix leg.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Db;

use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group db
 */
class DbTestCaseTest extends DbTestCase {

	public function test_a_write_is_visible_to_the_second_connection(): void {
		global $wpdb;

		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT @@autocommit' ), 'Writes must commit for real: no wrapping transaction.' );

		update_option( 'swh_probe', 'a' );

		$seen = $this->on_second_connection( static fn() => get_option( 'swh_probe' ) );

		$this->assertSame( 'a', $seen );
	}

	public function test_on_second_connection_restores_the_global_when_fn_throws(): void {
		global $wpdb;
		$primary = $wpdb;
		$cache   = $GLOBALS['wp_object_cache'];

		try {
			$this->on_second_connection(
				function () use ( $primary ) {
					$this->assertNotSame( $primary, $GLOBALS['wpdb'] );
					throw new \RuntimeException( 'CLAUDE-TEST- side B failed' );
				}
			);
			$this->fail( 'The exception from $fn should propagate.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'CLAUDE-TEST- side B failed', $e->getMessage() );
		}

		$this->assertSame( $primary, $GLOBALS['wpdb'] );
		$this->assertSame( $cache, $GLOBALS['wp_object_cache'] );
	}

	public function test_interleave_runs_once_before_the_matching_query(): void {
		global $wpdb;

		$post_id = $this->track_post( self::factory()->post->create( array( 'post_title' => 'CLAUDE-TEST- interleave' ) ) );
		add_post_meta( $post_id, 'swh_probe_meta', 'old' );
		$primary_id = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );

		$calls   = 0;
		$seen    = null;
		$b_conn  = null;
		$matched = null;
		$this->interleave(
			'/UPDATE .*postmeta/',
			static function ( string $query ) use ( $post_id, &$calls, &$seen, &$b_conn, &$matched ) {
				global $wpdb;
				++$calls;
				$matched = $query;
				$b_conn  = (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' );
				$seen    = $wpdb->get_var(
					$wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $post_id, 'swh_probe_meta' )
				);
			}
		);

		$this->assertSame( array( '/UPDATE .*postmeta/' ), $this->unfired() );

		update_post_meta( $post_id, 'swh_probe_meta', 'new' );
		update_post_meta( $post_id, 'swh_probe_meta', 'newer' );

		$this->assertSame( 1, $calls, 'The interleave is one-shot.' );
		$this->assertSame( 'old', $seen, 'Connection B runs before the matching UPDATE.' );
		$this->assertNotSame( $primary_id, $b_conn, 'Connection B is its own session.' );
		$this->assertIsString( $matched );
		$this->assertMatchesRegularExpression( '/UPDATE .*postmeta/', $matched );
		$this->assertSame( array(), $this->unfired() );
		$this->assertSame(
			'newer',
			$wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s", $post_id, 'swh_probe_meta' ) )
		);
	}

	/**
	 * The worked example in tests/Integration/README.md ("Writing race tests").
	 */
	public function test_a_compare_and_set_loses_a_race_it_must_lose(): void {
		global $wpdb;

		$post_id = $this->track_post( self::factory()->post->create( array( 'post_title' => 'CLAUDE-TEST- cas' ) ) );
		add_post_meta( $post_id, 'swh_probe_version', '1' );

		// Process B bumps the version between A's read and A's write.
		$this->interleave(
			'/^UPDATE .*postmeta.*swh_probe_version/s',
			static function () use ( $post_id ) {
				global $wpdb; // Connection B here.
				$wpdb->update(
					$wpdb->postmeta,
					array( 'meta_value' => '2' ),
					array(
						'post_id'  => $post_id,
						'meta_key' => 'swh_probe_version',
					)
				);
			}
		);

		// Process A: read version 1, then compare-and-set 1 -> 2.
		$seen    = get_post_meta( $post_id, 'swh_probe_version', true );
		$changed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->postmeta} SET meta_value = %s WHERE post_id = %d AND meta_key = %s AND meta_value = %s",
				(string) ( (int) $seen + 1 ),
				$post_id,
				'swh_probe_version',
				$seen
			)
		);

		$this->assertSame( '1', $seen );
		$this->assertSame( 0, $changed, 'B won: A must see zero rows changed, not overwrite B.' );
	}

	public function test_an_interleave_that_never_fires_fails_the_test(): void {
		$inner = new class( 'test_unmatched' ) extends DbTestCase {
			/**
			 * Registers a pattern no query will match.
			 */
			public function test_unmatched(): void {
				$this->interleave( '/CLAUDE-TEST-never-matches/', static function () {} );
				$this->assertSame( array( '/CLAUDE-TEST-never-matches/' ), $this->unfired() );
			}
		};

		$result = $inner->run();

		$this->assertSame( 1, $result->failureCount(), 'tear_down() must fail the inner test.' );
		$this->assertSame( 0, $result->errorCount() );
		$failures = $result->failures();
		$this->assertStringContainsString( '/CLAUDE-TEST-never-matches/', $failures[0]->exceptionMessage() );
		$this->assertStringContainsString( 'never fired', $failures[0]->exceptionMessage() );
	}

	public function test_use_myisam_switches_and_restores(): void {
		global $wpdb;
		$this->skip_unless_innodb( $wpdb->postmeta );

		$this->use_myisam( $wpdb->postmeta );

		$this->assertSame( 'MyISAM', $this->table_engine( $wpdb->postmeta ) );
	}

	/**
	 * @depends test_use_myisam_switches_and_restores
	 */
	public function test_the_engine_is_innodb_again(): void {
		global $wpdb;
		$this->assertSame( 'InnoDB', $this->table_engine( $wpdb->postmeta ) );
	}

	public function test_run_pair_runs_both_sides_concurrently(): void {
		$resets = 0;
		$rows   = $this->run_pair(
			self::class . '::race_probe',
			self::class . '::race_probe',
			10,
			static function () use ( &$resets ) {
				++$resets;
			}
		);

		$this->assertSame( 10, $resets, '$reset runs once before each iteration.' );
		$this->assertCount( 10, $rows );
		foreach ( $rows as $i => $row ) {
			$this->assertIsArray( $row[0], "Iteration $i side A" );
			$this->assertIsArray( $row[1], "Iteration $i side B" );
			$this->assertNotSame( $row[0]['connection_id'], $row[1]['connection_id'], "Iteration $i: two connections" );
			$this->assertLessThan( 0.25, abs( $row[0]['t'] - $row[1]['t'] ), "Iteration $i: both sides released together" );
		}

		$rows = $this->run_pair( self::class . '::race_probe', self::class . '::race_fail', 1 );

		$this->assertIsArray( $rows[0][0] );
		$this->assertArrayHasKey( 'connection_id', $rows[0][0] );
		$this->assertSame( 'RuntimeException', $rows[0][1]['error'] );
		$this->assertStringContainsString( 'CLAUDE-TEST-', $rows[0][1]['message'] );
		$this->assertSame( 1146, $rows[0][1]['db_errno'], 'ER_NO_SUCH_TABLE' );
	}

	public function test_run_pair_passes_json_args(): void {
		$rows = $this->run_pair( self::class . '::race_echo', self::class . '::race_echo', 1, null, array( 'CLAUDE-TEST-arg', 7 ) );

		$this->assertSame( array( array( array( 'CLAUDE-TEST-arg', 7 ), array( 'CLAUDE-TEST-arg', 7 ) ) ), $rows );
	}

	public function test_run_pair_rejects_a_closure(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->run_pair( static fn() => 1, self::class . '::race_probe', 1 );
	}

	public function test_connection_is_independent(): void {
		global $wpdb;

		$reader = $this->connection( 'reader' );
		$res    = $reader->query( 'SELECT CONNECTION_ID()' );
		$this->assertInstanceOf( \mysqli_result::class, $res );
		$this->assertNotSame( (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' ), (int) $res->fetch_row()[0] );

		$stmt = $reader->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (?, ?, 'no')" );
		$this->assertNotFalse( $stmt );
		$name  = 'swh_probe_reader';
		$value = 'b';
		$stmt->bind_param( 'ss', $name, $value );
		$this->assertTrue( $stmt->execute() );
		$stmt->close();

		$this->assertSame( 'b', $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", 'swh_probe_reader' ) ) );
		$this->assertSame( $reader, $this->connection( 'reader' ) );
		$this->assertNotSame( $reader, $this->connection( 'other' ) );
	}

	public function test_server_info_reports_the_matrix_leg(): void {
		$info = $this->server_info();

		$this->assertContains( $info['vendor'], array( 'mysql', 'mariadb' ) );
		$this->assertMatchesRegularExpression( '/^\d+\.\d+/', $info['version'] );

		$expected = getenv( 'DB_MATRIX_VENDOR' );
		if ( is_string( $expected ) && '' !== $expected ) {
			$this->assertSame( $expected, $info['vendor'] );
		}
	}

	/**
	 * run_pair() side: the connection it runs on and when it passed the barrier.
	 *
	 * @return array{connection_id: int, t: float}
	 */
	public static function race_probe(): array {
		global $wpdb;
		$t = microtime( true );
		return array(
			'connection_id' => (int) $wpdb->get_var( 'SELECT CONNECTION_ID()' ),
			't'             => $t,
		);
	}

	/**
	 * run_pair() side that hits a database error and then throws.
	 */
	public static function race_fail(): void {
		global $wpdb;
		$wpdb->suppress_errors( true );
		$wpdb->query( 'SELECT * FROM swh_claude_test_no_such_table' );
		throw new \RuntimeException( 'CLAUDE-TEST- side failed: ' . $wpdb->last_error );
	}

	/**
	 * run_pair() side that returns its arguments.
	 *
	 * @param mixed ...$args Decoded JSON args.
	 * @return array<int, mixed>
	 */
	public static function race_echo( ...$args ): array {
		return $args;
	}
}
