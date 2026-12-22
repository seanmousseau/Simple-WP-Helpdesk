<?php
/**
 * A PHP exit inside a ticket transaction leaves the connection clean (#651).
 *
 * `exit` skips every `finally`, so it needs its own process: the test runs one side of
 * tests/Integration/Support/race-child.php, which never prints a result because it exits inside the write.
 * With no other side, the barrier lock is free and the child starts at once.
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

// phpcs:disable WordPress.WP.AlternativeFunctions

/**
 * @group integration
 * @group db
 */
class TicketTransactionExitTest extends DbTestCase {

	private const SHUTDOWN_OPTION = 'CLAUDE-TEST-exit-shutdown';

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		foreach ( array( $wpdb->postmeta, $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy ) as $table ) {
			$this->skip_unless_innodb( $table );
		}
		delete_option( self::SHUTDOWN_OPTION );
		delete_transient( TicketTransaction::TRANSIENT );
		TicketTransaction::use_probe( null );
		TicketVersion::forget_claims();
	}

	public function tear_down(): void {
		delete_option( self::SHUTDOWN_OPTION );
		delete_transient( TicketTransaction::TRANSIENT );
		TicketTransaction::use_probe( null );
		parent::tear_down();
	}

	/** Writes the priority inside run() and exits. A last shutdown listener records what it finds. */
	public static function side_exit( int $ticket_id, string $log_file, string $autocommit_file ): void {
		ini_set( 'log_errors', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'error_log', $log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		add_action(
			'shutdown',
			static function () use ( $autocommit_file ) {
				global $wpdb;
				file_put_contents( $autocommit_file, (string) $wpdb->get_var( 'SELECT @@autocommit' ) );
				update_option( self::SHUTDOWN_OPTION, 'stored', false );
			},
			PHP_INT_MAX
		);
		TicketVersion::forget_claims();
		TicketTransaction::run(
			$ticket_id,
			TicketVersion::read( $ticket_id ),
			static function () use ( $ticket_id ) {
				update_post_meta( $ticket_id, '_ticket_priority', 'high' );
				exit;
			}
		);
	}

	public function test_an_exit_inside_the_write_rolls_back_and_restores_autocommit(): void {
		$id = $this->track_post(
			self::factory()->post->create(
				array(
					'post_type'  => 'helpdesk_ticket',
					'post_title' => 'CLAUDE-TEST- ticket exit',
				)
			)
		);
		update_post_meta( $id, '_ticket_priority', 'low' );
		$version         = TicketVersion::read( $id );
		$log_file        = (string) tempnam( sys_get_temp_dir(), 'swh-exit-log-' );
		$autocommit_file = (string) tempnam( sys_get_temp_dir(), 'swh-exit-ac-' );

		try {
			$output     = $this->run_child( 'side_exit', array( $id, $log_file, $autocommit_file ) );
			$log        = (string) file_get_contents( $log_file );
			$autocommit = (string) file_get_contents( $autocommit_file );
		} finally {
			unlink( $log_file );
			unlink( $autocommit_file );
		}
		wp_cache_delete( $id, 'post_meta' );
		wp_cache_delete( self::SHUTDOWN_OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		$this->assertStringNotContainsString( 'SWH_RACE_', $output, 'The child must end inside the write.' );
		$this->assertSame( 'low', get_post_meta( $id, '_ticket_priority', true ) );
		$this->assertSame( $version, TicketVersion::read( $id ), 'The claim is rolled back with the write.' );
		$this->assertSame( '1', $autocommit );
		$this->assertSame( 'stored', get_option( self::SHUTDOWN_OPTION ) );
		$this->assertStringContainsString( "SWH: ticket write abandoned at shutdown (ticket {$id}); rolled back.", $log );
	}

	/** Commits a priority write, then exits in a replayed hook, recording every transaction statement sent after that. */
	public static function side_exit_after_commit( int $ticket_id, string $log_file, string $statements_file ): void {
		ini_set( 'log_errors', '1' ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		ini_set( 'error_log', $log_file ); // phpcs:ignore WordPress.PHP.IniSet.Risky
		add_action(
			'swh_test_after_commit',
			static function () use ( $statements_file ) {
				add_filter(
					'query',
					static function ( $query ) use ( $statements_file ) {
						if ( 1 === preg_match( '/^(SET autocommit|ROLLBACK)/i', $query ) ) {
							file_put_contents( $statements_file, $query . "\n", FILE_APPEND );
						}
						return $query;
					}
				);
				file_put_contents( $statements_file, "exit\n", FILE_APPEND );
				exit;
			}
		);
		TicketVersion::forget_claims();
		TicketTransaction::run(
			$ticket_id,
			TicketVersion::read( $ticket_id ),
			static function () use ( $ticket_id ) {
				update_post_meta( $ticket_id, '_ticket_priority', 'high' );
				TicketTransaction::defer( 'swh_test_after_commit', array() );
			}
		);
	}

	public function test_an_exit_in_a_hook_after_commit_is_not_rolled_back(): void {
		$id = $this->track_post(
			self::factory()->post->create(
				array(
					'post_type'  => 'helpdesk_ticket',
					'post_title' => 'CLAUDE-TEST- ticket exit after commit',
				)
			)
		);
		update_post_meta( $id, '_ticket_priority', 'low' );
		$log_file        = (string) tempnam( sys_get_temp_dir(), 'swh-exit-log-' );
		$statements_file = (string) tempnam( sys_get_temp_dir(), 'swh-exit-sql-' );

		try {
			$this->run_child( 'side_exit_after_commit', array( $id, $log_file, $statements_file ) );
			$log        = (string) file_get_contents( $log_file );
			$statements = (string) file_get_contents( $statements_file );
		} finally {
			unlink( $log_file );
			unlink( $statements_file );
		}
		wp_cache_delete( $id, 'post_meta' );

		$this->assertSame( 'high', get_post_meta( $id, '_ticket_priority', true ) );
		$this->assertSame( "exit\n", $statements, 'The hook ran, and no transaction statement followed it.' );
		$this->assertStringNotContainsString( 'rolled back', $log );
	}

	/**
	 * Runs a side of this class in race-child.php and returns everything it printed.
	 *
	 * @param string           $side The side's method name.
	 * @param list<int|string> $args The side's arguments.
	 */
	private function run_child( string $side, array $args ): string {
		$spec = (string) wp_json_encode(
			array(
				'config'          => WP_TESTS_CONFIG_FILE_PATH,
				'callable'        => self::class . '::' . $side,
				'file'            => __FILE__,
				'args'            => $args,
				'lock'            => 'swh_exit_' . getmypid(),
				'barrier_timeout' => 30,
			)
		);
		$proc = proc_open(
			array( PHP_BINARY, dirname( __DIR__ ) . '/Support/race-child.php' ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'redirect', 1 ),
			),
			$pipes
		);
		$this->assertIsResource( $proc );
		fwrite( $pipes[0], $spec );
		fclose( $pipes[0] );
		$output = (string) stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		proc_close( $proc );
		return $output;
	}
}
