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

	public function test_tear_down_restores_options_the_test_changed(): void {
		$before = self::swh_option_rows();
		$this->assertArrayHasKey( 'swh_db_version', $before, 'The bootstrap ran swh_activate().' );
		$deleted = null;
		foreach ( array_keys( $before ) as $name ) {
			if ( 'swh_db_version' !== $name ) {
				$deleted = $name;
				break;
			}
		}
		$this->assertNotNull( $deleted, 'Activation creates more than one swh_ option.' );
		$original = get_option( 'swh_db_version' );

		$inner = new class( 'test_changes_options' ) extends DbTestCase {
			/**
			 * Name of the activation option the inner test deletes.
			 *
			 * @var string
			 */
			public string $to_delete = '';

			/**
			 * Changes one activation option, deletes another, adds a new one.
			 */
			public function test_changes_options(): void {
				update_option( 'swh_db_version', 'CLAUDE-TEST-changed' );
				delete_option( $this->to_delete );
				add_option( 'swh_claude_test_new', 'CLAUDE-TEST-new', '', false );
				$this->assertSame( 'CLAUDE-TEST-changed', get_option( 'swh_db_version' ) );
			}
		};
		$inner->to_delete = (string) $deleted;

		$result = $inner->run();

		$this->assertTrue( $result->wasSuccessful(), 'The inner test and its tear_down() pass.' );
		$this->assertSame( $before, self::swh_option_rows(), 'Every swh_% row (value and autoload) is back as it was; the added one is gone.' );
		$this->assertSame( $original, get_option( 'swh_db_version' ), 'The option cache was cleared: get_option() sees the restored value.' );
		$this->assertFalse( get_option( 'swh_claude_test_new' ) );
	}

	/**
	 * Every swh_% option row, straight from the database.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	private static function swh_option_rows(): array {
		global $wpdb;
		$rows = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( 'swh_' ) . '%' ), ARRAY_A ) as $row ) {
			$rows[ (string) $row['option_name'] ] = array( (string) $row['option_value'], (string) $row['autoload'] );
		}
		return $rows;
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

	public function test_run_pair_kills_a_pair_that_overruns(): void {
		$this->race_timeout = 1.0;
		$start              = microtime( true );

		try {
			$this->run_pair( self::class . '::race_probe', self::class . '::race_sleep', 1 );
			$this->fail( 'An overrunning side must fail the pair.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'did not finish within 1', $e->getMessage() );
			$this->assertStringContainsString( 'killed', $e->getMessage() );
		}

		$this->assertLessThan( 15.0, microtime( true ) - $start, 'The deadline, not the 30 s sleep, ends the pair.' );
	}

	public function test_run_pair_reads_both_children_together(): void {
		$rows = $this->run_pair( self::class . '::race_noisy', self::class . '::race_noisy', 1 );

		$this->assertSame( array( array( 'done', 'done' ) ), $rows );
	}

	public function test_run_pair_children_boot_like_the_parent(): void {
		$rows = $this->run_pair( self::class . '::race_mail', self::class . '::race_die', 1 );

		$this->assertSame(
			array(
				'sent'     => true,
				'mock'     => true,
				'captured' => 1,
				'to'       => 'claude-test@example.org',
				'rest_num' => true,
			),
			$rows[0][0],
			'wp_mail() in a child is captured by MockPHPMailer, never sent.'
		);
		$this->assertSame( 'WPDieException', $rows[0][1]['error'] );
		$this->assertSame( 'CLAUDE-TEST- died', $rows[0][1]['message'] );
	}

	public function test_race_child_reports_a_harness_error(): void {
		$pipes = array();
		$proc  = proc_open(
			array( PHP_BINARY, dirname( __DIR__ ) . '/Support/race-child.php' ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'pipe', 'w' ),
			),
			$pipes
		);
		$this->assertIsResource( $proc );
		fwrite(
			$pipes[0],
			(string) json_encode(
				array(
					'config'          => WP_TESTS_CONFIG_FILE_PATH,
					'callable'        => 'CLAUDE_TEST_No_Such_Class::nope',
					'file'            => '',
					'args'            => array(),
					'lock'            => 'swh_race_claude_test_unused',
					'barrier_timeout' => 1,
				)
			)
		);
		fclose( $pipes[0] );
		$out = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		stream_get_contents( $pipes[2] );
		fclose( $pipes[2] );
		$exit = proc_close( $proc );

		$this->assertSame( 3, $exit );
		$this->assertStringContainsString( DbTestCase::RACE_HARNESS_ERROR_MARKER, $out );
		$this->assertStringContainsString( 'not callable here: CLAUDE_TEST_No_Such_Class::nope', $out );
		$this->assertStringNotContainsString( DbTestCase::RACE_RESULT_MARKER, $out );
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
	 * run_pair() side that outlives any reasonable deadline.
	 */
	public static function race_sleep(): string {
		sleep( 30 );
		return 'late';
	}

	/**
	 * run_pair() side that prints far more than a pipe buffer holds.
	 */
	public static function race_noisy(): string {
		echo str_repeat( 'CLAUDE-TEST-noise ', 20000 ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- test noise.
		return 'done';
	}

	/**
	 * run_pair() side that sends mail through wp_mail().
	 *
	 * @return array<string, mixed>
	 */
	public static function race_mail(): array {
		$sent   = wp_mail( 'claude-test@example.org', 'CLAUDE-TEST- subject', 'CLAUDE-TEST- body' );
		$mailer = tests_retrieve_phpmailer_instance();
		return array(
			'sent'     => $sent,
			'mock'     => $mailer instanceof \MockPHPMailer,
			'captured' => $mailer instanceof \MockPHPMailer ? count( $mailer->mock_sent ) : 0,
			'to'       => $mailer instanceof \MockPHPMailer ? $mailer->get_recipient( 'to' )->address : null,
			'rest_num' => defined( 'REST_TESTS_IMPOSSIBLY_HIGH_NUMBER' ),
		);
	}

	/**
	 * run_pair() side that calls wp_die().
	 */
	public static function race_die(): string {
		wp_die( 'CLAUDE-TEST- died', '', array( 'response' => 418 ) );
		return 'not reached';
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
