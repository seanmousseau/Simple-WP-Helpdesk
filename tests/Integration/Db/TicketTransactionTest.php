<?php
/**
 * The version claim and the ticket field write commit together, on a real InnoDB database.
 *
 * Another connection reads the committed state: it must never see the new version with the old fields,
 * and a failed write must leave both the claim and the write undone.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Db;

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
class TicketTransactionTest extends DbTestCase {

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
		delete_transient( TicketTransaction::TRANSIENT );
		TicketTransaction::use_probe( null );
		parent::tear_down();
	}

	private function ticket(): int {
		$id = $this->track_post(
			self::factory()->post->create(
				array(
					'post_type'  => 'helpdesk_ticket',
					'post_title' => 'CLAUDE-TEST- ticket transaction',
				)
			)
		);
		TicketVersion::forget_claims();
		return $id;
	}

	/** What another connection sees: the committed version and the committed field. @return array{0:string,1:string} */
	private function committed( int $id ): array {
		global $wpdb;
		$other   = $this->connection( 'reader' );
		$version = $other->query( sprintf( "SELECT meta_value FROM `%s` WHERE post_id = %d AND meta_key = '%s' ORDER BY meta_id LIMIT 1", $wpdb->postmeta, $id, TicketVersion::META_KEY ) );
		$field   = $other->query( sprintf( "SELECT meta_value FROM `%s` WHERE post_id = %d AND meta_key = '_swh_tx_field' ORDER BY meta_id LIMIT 1", $wpdb->postmeta, $id ) );
		$one     = static fn( $result ) => $result instanceof \mysqli_result && ( $row = $result->fetch_row() ) ? (string) $row[0] : '';
		return array( $one( $version ), $one( $field ) );
	}

	/** The priority another connection reads. */
	private function other_session_priority( int $id ): string {
		global $wpdb;
		$result = $this->connection( 'reader' )->query( sprintf( "SELECT meta_value FROM `%s` WHERE post_id = %d AND meta_key = '_ticket_priority' ORDER BY meta_id LIMIT 1", $wpdb->postmeta, $id ) );
		$row    = $result instanceof \mysqli_result ? $result->fetch_row() : null;
		return is_array( $row ) ? (string) $row[0] : '';
	}

	public function test_a_won_run_commits_the_claim_and_the_field_write_together(): void {
		global $wpdb;
		$id = $this->ticket();
		add_post_meta( $id, '_swh_tx_field', 'old' );
		$seen_inside = null;

		$outcome = TicketTransaction::run(
			$id,
			1,
			function () use ( $id, &$seen_inside ) {
				update_post_meta( $id, '_swh_tx_field', 'new' );
				$seen_inside = $this->committed( $id ); // Another connection, before the COMMIT.
				return 'done';
			}
		);

		$this->assertSame(
			array(
				'won'    => true,
				'result' => 'done',
			),
			$outcome
		);
		$this->assertSame( array( '1', 'old' ), $seen_inside, 'Another connection sees neither the new version nor the new field before the commit.' );
		$this->assertSame( array( '2', 'new' ), $this->committed( $id ), 'Both are visible after it.' );
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT @@autocommit' ), 'The session is back on autocommit.' );
		$this->assertFalse( TicketVersion::claimed( $id ) );
	}

	public function test_status_hooks_see_the_priority_written_later_in_the_same_patch(): void {
		$id = $this->ticket();
		update_post_meta( $id, '_ticket_status', 'Open' );
		update_post_meta( $id, '_ticket_priority', 'Low' );
		$seen = array();
		$hook = function ( $ticket_id ) use ( &$seen ) {
			$seen[] = array(
				'priority' => get_post_meta( $ticket_id, '_ticket_priority', true ),
				'version'  => $this->committed( (int) $ticket_id )[0], // Another connection: the commit has happened.
				'other'    => $this->other_session_priority( (int) $ticket_id ), // The same, for the field written after the status.
			);
		};
		add_action( 'swh_ticket_status_changed', $hook );
		try {
			$outcome = TicketTransaction::run(
				$id,
				1,
				fn() => swh_update_ticket_fields( $id, array( 'status' => 'Closed', 'priority' => 'High' ) )
			);
		} finally {
			remove_action( 'swh_ticket_status_changed', $hook );
		}

		$this->assertTrue( $outcome['won'] );
		$this->assertSame( array( array( 'priority' => 'High', 'version' => '2', 'other' => 'High' ) ), $seen, 'The listener ran after the COMMIT and saw every field of the patch, also from another session.' );
	}

	public function test_an_exception_in_the_write_rolls_back_the_claim_and_the_write(): void {
		global $wpdb;
		$id = $this->ticket();
		add_post_meta( $id, '_swh_tx_field', 'old' );

		try {
			TicketTransaction::run(
				$id,
				1,
				function () use ( $id ) {
					update_post_meta( $id, '_swh_tx_field', 'new' );
					throw new \LogicException( 'CLAUDE-TEST- write failed' );
				}
			);
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertInstanceOf( \LogicException::class, $e->getPrevious() );
		}

		$this->assertSame( array( '1', 'old' ), $this->committed( $id ), 'The claim row is unchanged and so is the field.' );
		$this->assertSame( 'old', get_post_meta( $id, '_swh_tx_field', true ), 'The caches no longer hold the rolled-back write.' );
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT @@autocommit' ) );
		$this->assertFalse( TicketVersion::claimed( $id ) );
		$this->assertTrue( TicketTransaction::run( $id, 1, static fn() => null )['won'], 'The ticket can be claimed again at the same version.' );
	}

	public function test_a_harmless_database_error_inside_the_write_still_commits(): void {
		global $wpdb;
		$id = $this->ticket();
		add_post_meta( $id, '_swh_tx_field', 'old' );

		$outcome = TicketTransaction::run(
			$id,
			1,
			function () use ( $id, $wpdb ) {
				$quiet = $wpdb->suppress_errors( true );
				$wpdb->query( 'SELECT * FROM swh_no_such_table_claude_test' ); // A listener's failing statement: error 1146, the transaction is fine.
				$wpdb->suppress_errors( $quiet );
				update_post_meta( $id, '_swh_tx_field', 'new' );
			}
		);

		$this->assertTrue( $outcome['won'] );
		$this->assertSame( array( '2', 'new' ), $this->committed( $id ) );
	}

	public function test_a_lock_wait_timeout_inside_the_write_rolls_back_the_claim(): void {
		global $wpdb;
		$id = $this->ticket();
		add_post_meta( $id, '_swh_tx_field', 'old' );
		$holder = $this->connection( 'holder' );
		$holder->query( 'START TRANSACTION' );
		$holder->query( sprintf( "SELECT meta_id FROM `%s` WHERE post_id = %d AND meta_key = '_swh_tx_field' FOR UPDATE", $wpdb->postmeta, $id ) );
		$timeout = (string) $wpdb->get_var( 'SELECT @@innodb_lock_wait_timeout' );
		$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = 1' );

		try {
			TicketTransaction::run(
				$id,
				1,
				function () use ( $id ) {
					update_post_meta( $id, '_swh_tx_field', 'new' ); // Blocks on the holder's lock: error 1205 after a second.
					update_post_meta( $id, '_swh_tx_other', 'carried on' );
				}
			);
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertNotSame( '', $e->getMessage() );
		} finally {
			$holder->query( 'ROLLBACK' );
			$wpdb->query( 'SET SESSION innodb_lock_wait_timeout = ' . (int) $timeout );
		}

		$this->assertSame( array( '1', 'old' ), $this->committed( $id ), 'Neither the claim nor the later write was committed.' );
		$this->assertSame( '1', (string) $wpdb->get_var( 'SELECT @@autocommit' ) );
		$this->assertSame( '', (string) get_post_meta( $id, '_swh_tx_other', true ) );
	}

	public function test_a_transaction_that_someone_else_opened_is_left_alone(): void {
		global $wpdb;
		foreach ( array( 'with a statement', 'with no statement' ) as $case ) {
			$id = $this->ticket();
			add_post_meta( $id, '_swh_tx_field', 'old' );
			TicketTransaction::use_probe( null );
			$wpdb->query( 'START TRANSACTION' );
			if ( 'with a statement' === $case ) {
				$wpdb->get_var( 'SELECT 1' );
			}
			$autocommit = null;

			try {
				$outcome = TicketTransaction::run(
					$id,
					1,
					function () use ( $wpdb, &$autocommit ) {
						$autocommit = (string) $wpdb->get_var( 'SELECT @@autocommit' );
						return 'done';
					}
				);
			} finally {
				$wpdb->query( 'ROLLBACK' );
			}

			$this->assertTrue( $outcome['won'], $case );
			$this->assertSame( '1', $autocommit, "run() opened no transaction of its own $case: autocommit was never turned off." );
		}
	}

	public function test_a_stale_claim_loses_without_writing(): void {
		$id = $this->ticket();
		add_post_meta( $id, '_swh_tx_field', 'old' );
		$ran = false;

		$outcome = TicketTransaction::run(
			$id,
			7,
			function () use ( &$ran ) {
				$ran = true;
			}
		);

		$this->assertFalse( $outcome['won'] );
		$this->assertFalse( $ran );
		$this->assertSame( array( '1', 'old' ), $this->committed( $id ) );
	}

	public function test_the_engine_answer_is_cached_per_site(): void {
		$id = $this->ticket();
		TicketTransaction::run( $id, 1, static fn() => null );
		$cached = get_transient( TicketTransaction::TRANSIENT );
		$this->assertIsArray( $cached );
		$this->assertTrue( $cached['innodb'] );
		$this->assertSame( false !== stripos( (string) $this->server_info()['vendor'], 'mariadb' ), $cached['mariadb'] );
	}

	public function test_the_filter_false_commits_the_claim_before_the_write(): void {
		$id = $this->ticket();
		add_post_meta( $id, '_swh_tx_field', 'old' );
		add_filter( 'swh_ticket_write_transactions', '__return_false' );
		$seen_inside = null;

		try {
			TicketTransaction::run(
				$id,
				1,
				function () use ( $id, &$seen_inside ) {
					$seen_inside = $this->committed( $id );
				}
			);
		} finally {
			remove_filter( 'swh_ticket_write_transactions', '__return_false' );
		}

		$this->assertSame( array( '2', 'old' ), $seen_inside, 'The 4.2.2 window: the new version is visible before the fields are written.' );
	}
}
