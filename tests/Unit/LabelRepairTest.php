<?php
/**
 * One-time repair of statuses and priorities that were stored as tokens (I7).
 *
 * The fake database applies the statements with MySQL's rules that matter here:
 * CAST( ... AS BINARY ) comparison is exact and case-sensitive. The SQL itself is also run once
 * against the real MySQL of the test stack (see the report).
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\HookBus;
use SWH\Tests\Support\OptionStore;
use WP_Mock;

final class LabelRepairTest extends TestCase {

	private OptionStore $options;
	private HookBus $bus;

	/** @var array<int, string> post id => post type */
	public array $posts = array();

	/** @var array<int, array{int, string, string}> rows of postmeta: [ post id, key, value ] */
	public array $rows = array();

	/** @var string[] Every statement that reached the database. */
	public array $statements = array();

	/** Statements containing this text fail. */
	public string $fail_on = '';

	/** @var int Calls to update_post_meta (must stay 0). */
	private int $meta_api_writes = 0;

	/** @var array<string, mixed> */
	private array $transients = array();

	private int $cache_marks = 0;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'helpers', 'deprecations', 'class-ticket', 'class-installer' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		$this->options = new OptionStore();
		$this->options->install();
		$this->options->seed( 'swh_ticket_statuses', 'Open, In Progress, Resolved, Closed' );
		$this->options->seed( 'swh_ticket_priorities', 'Low, Medium, High' );
		$this->options->seed( 'swh_db_version', '99' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->bus = HookBus::install();

		$this->posts           = array();
		$this->rows            = array();
		$this->statements      = array();
		$this->fail_on         = '';
		$this->meta_api_writes = 0;

		$GLOBALS['wpdb'] = new class( $this ) {
			public string $postmeta   = 'wp_postmeta';
			public string $posts      = 'wp_posts';
			public string $comments   = 'wp_comments';
			public string $options    = 'wp_options';
			public string $last_error = '';
			/** @var string[] */
			private array $result = array();
			private LabelRepairTest $t;
			public function __construct( LabelRepairTest $t ) {
				$this->t = $t;
			}
			public function prepare( string $q, ...$args ): string {
				return (string) preg_replace_callback(
					'/%[sd]/',
					function ( $m ) use ( &$args ) {
						$v = array_shift( $args );
						return '%d' === $m[0] ? (string) (int) $v : "'" . addslashes( (string) $v ) . "'";
					},
					$q
				);
			}
			private function quoted( string $sql ): array {
				$sql = str_replace( "'helpdesk_ticket'", '', $sql );
				preg_match_all( '/\'((?:[^\'\\\\]|\\\\.)*)\'/', $sql, $m );
				return array_map( 'stripslashes', $m[1] );
			}
			public function query( string $sql ) {
				$this->t->statements[] = $sql;
				$this->result          = array();
				if ( '' !== $this->t->fail_on && str_contains( $sql, $this->t->fail_on ) ) {
					$this->last_error = 'simulated';
					return false;
				}
				$this->last_error = '';
				$q                = $this->quoted( $sql );
				$is_ticket        = fn( int $id ) => 'helpdesk_ticket' === ( $this->t->posts[ $id ] ?? '' );
				if ( str_starts_with( $sql, 'SELECT DISTINCT CAST( m.meta_value AS BINARY )' ) ) {
					$key = $q[ count( $q ) - 1 ];
					foreach ( $this->t->rows as $r ) {
						if ( $r[1] === $key && $is_ticket( $r[0] ) ) {
							$this->result[ $r[2] ] = $r[2]; // Case-sensitive distinct.
						}
					}
					$this->result = array_values( $this->result );
					return count( $this->result );
				}
				if ( str_starts_with( $sql, 'SELECT m.post_id' ) ) {
					foreach ( $this->t->rows as $r ) {
						if ( $r[1] === $q[0] && $r[2] === $q[1] && $is_ticket( $r[0] ) ) {
							$this->result[] = (string) $r[0];
						}
					}
					return count( $this->result );
				}
				if ( str_starts_with( $sql, 'UPDATE wp_postmeta' ) ) {
					$n = 0;
					foreach ( $this->t->rows as $i => $r ) {
						if ( $r[1] === $q[1] && $r[2] === $q[2] && $is_ticket( $r[0] ) ) {
							$this->t->rows[ $i ][2] = $q[0];
							++$n;
						}
					}
					return $n;
				}
				return 0; // The backfill UPDATE of comments and the like.
			}
			public function get_col( $sql = null ) {
				return $this->result;
			}
			public function get_results( $sql ) {
				return array();
			}
			public function esc_like( string $t ): string {
				return $t;
			}
		};
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'return' => function () {
					++$this->meta_api_writes;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'apply_filters', array( 'return' => fn( $tag, $value = null ) => $value ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => fn( $tag, $args ) => $args[0] ) );
		ini_set( 'error_log', '/dev/null' );
		$this->transients  = array();
		$this->cache_marks = 0;
		WP_Mock::userFunction( 'get_transient', array( 'return' => fn( $k ) => $this->transients[ $k ] ?? false ) );
		WP_Mock::userFunction(
			'set_transient',
			array(
				'return' => function ( $k, $v ) {
					$this->transients[ $k ] = $v;
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_cache_set_posts_last_changed',
			array(
				'return' => function () {
					++$this->cache_marks;
				},
			)
		);
		WP_Mock::userFunction( 'wp_next_scheduled', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'wp_clear_scheduled_hook', array( 'return' => 0 ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_mail', array( 'return' => $this->fail_mail() ) );
	}

	private function fail_mail(): callable {
		return function () {
			$this->fail( 'No email may be sent.' );
		};
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	private function ticket( int $id, string $status, string $priority = 'Medium', string $type = 'helpdesk_ticket' ): void {
		$this->posts[ $id ] = $type;
		$this->rows[]       = array( $id, '_ticket_status', $status );
		$this->rows[]       = array( $id, '_ticket_priority', $priority );
	}

	private function value( int $id, string $key = '_ticket_status' ): ?string {
		foreach ( $this->rows as $r ) {
			if ( $r[0] === $id && $r[1] === $key ) {
				return $r[2];
			}
		}
		return null;
	}

	/** @return string[] UPDATE statements on postmeta. */
	private function updates(): array {
		return array_values( array_filter( $this->statements, fn( $s ) => str_starts_with( $s, 'UPDATE wp_postmeta' ) ) );
	}

	public function test_clear_matches_are_repaired_and_correct_values_are_left(): void {
		$this->ticket( 1, 'closed', 'high' );
		$this->ticket( 2, 'Closed', 'High' );
		$this->ticket( 3, 'in_progress', 'low' );
		$this->ticket( 4, 'in-progress' );
		$this->ticket( 5, 'IN PROGRESS' );
		$this->ticket( 6, 'resolved' );
		$this->ticket( 7, 'open', 'MEDIUM' );

		swh_run_upgrade_routine();

		$this->assertSame( 'Closed', $this->value( 1 ) );
		$this->assertSame( 'High', $this->value( 1, '_ticket_priority' ) );
		$this->assertSame( 'Closed', $this->value( 2 ), 'A correct row is not touched.' );
		$this->assertSame( 'In Progress', $this->value( 3 ) );
		$this->assertSame( 'Low', $this->value( 3, '_ticket_priority' ) );
		$this->assertSame( 'In Progress', $this->value( 4 ) );
		$this->assertSame( 'In Progress', $this->value( 5 ) );
		$this->assertSame( 'Resolved', $this->value( 6 ) );
		$this->assertSame( 'Open', $this->value( 7 ) );
		$this->assertSame( 'Medium', $this->value( 7, '_ticket_priority' ) );
		$this->assertSame( '1', $this->options->options['swh_labels_repaired_v1'] ?? null );
	}

	public function test_one_update_for_each_wrong_value_not_one_per_ticket(): void {
		for ( $i = 1; $i <= 200; $i++ ) {
			$this->ticket( $i, 'closed', 'Medium' );
		}
		swh_run_upgrade_routine();
		$this->assertCount( 1, $this->updates(), 'All 200 rows share one wrong value: one UPDATE.' );
		$this->assertSame( 'Closed', $this->value( 200 ) );
		$cleared = array_map( fn( $c ) => $c[1], array_filter( $this->options->calls_to( 'wp_cache_delete' ), fn( $c ) => 'post_meta' === $c[2] ) );
		sort( $cleared );
		$this->assertSame( range( 1, 200 ), array_values( $cleared ), 'The meta cache of every changed ticket is cleared.' );
	}

	public function test_values_without_a_single_match_are_left_alone(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Open, Pending Review, pending_review, Closed' );
		$this->ticket( 1, 'foo' );
		$this->ticket( 2, 'PENDING-REVIEW' ); // Two configured labels match.
		$this->ticket( 3, '' );
		$this->ticket( 4, 'clos ed' );
		swh_run_upgrade_routine();
		$this->assertSame( 'foo', $this->value( 1 ) );
		$this->assertSame( 'PENDING-REVIEW', $this->value( 2 ) );
		$this->assertSame( '', $this->value( 3 ) );
		$this->assertSame( 'clos ed', $this->value( 4 ) );
		$this->assertSame( array(), $this->updates() );
		$this->assertSame( '1', $this->options->options['swh_labels_repaired_v1'] ?? null, 'Nothing to repair still finishes.' );
	}

	public function test_a_configured_label_is_never_rewritten_even_if_another_matches_it(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Open, Pending Review, pending_review' );
		$this->ticket( 1, 'pending_review' );
		swh_run_upgrade_routine();
		$this->assertSame( 'pending_review', $this->value( 1 ) );
	}

	public function test_custom_labels_are_matched_and_a_renamed_closed_status_is_not_guessed(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Neu, In Arbeit, Erledigt' );
		$this->options->seed( 'swh_ticket_priorities', 'Niedrig, Hoch' );
		$this->ticket( 1, 'erledigt', 'hoch' );
		$this->ticket( 2, 'in_arbeit', 'NIEDRIG' );
		$this->ticket( 3, 'closed', 'high' ); // The site has no "Closed" any more.
		swh_run_upgrade_routine();
		$this->assertSame( 'Erledigt', $this->value( 1 ) );
		$this->assertSame( 'Hoch', $this->value( 1, '_ticket_priority' ) );
		$this->assertSame( 'In Arbeit', $this->value( 2 ) );
		$this->assertSame( 'Niedrig', $this->value( 2, '_ticket_priority' ) );
		$this->assertSame( 'closed', $this->value( 3 ), 'Not mapped to a renamed closed status.' );
		$this->assertSame( 'high', $this->value( 3, '_ticket_priority' ) );
	}

	public function test_other_post_types_with_the_same_meta_key_are_not_touched(): void {
		$this->ticket( 1, 'closed', 'high', 'helpdesk_ticket' );
		$this->ticket( 2, 'closed', 'high', 'post' );
		$this->ticket( 3, 'closed', 'high', 'shop_order' );
		swh_run_upgrade_routine();
		$this->assertSame( 'Closed', $this->value( 1 ) );
		$this->assertSame( 'closed', $this->value( 2 ) );
		$this->assertSame( 'closed', $this->value( 3 ) );
		$this->assertSame( 'high', $this->value( 3, '_ticket_priority' ) );
		foreach ( $this->updates() as $sql ) {
			$this->assertStringContainsString( "p.post_type = 'helpdesk_ticket'", $sql );
		}
	}

	public function test_no_hook_email_version_bump_or_timestamp(): void {
		$this->ticket( 1, 'resolved' );
		$this->ticket( 2, 'closed' );
		$this->rows[] = array( 2, '_swh_version', '5' );
		swh_run_upgrade_routine();
		$this->assertSame( 'Resolved', $this->value( 1 ) );
		$this->assertSame( array(), $this->bus->fired, 'No action or filter-as-action fires.' );
		$this->assertSame( 0, $this->meta_api_writes, 'No update_post_meta call: no lifecycle helper ran.' );
		$this->assertNull( $this->value( 1, '_resolved_timestamp' ) );
		$this->assertSame( '5', $this->value( 2, '_swh_version' ) );
		$this->assertNull( $this->value( 2, '_swh_last_activity_at' ) );
	}

	public function test_the_second_run_does_nothing(): void {
		$this->ticket( 1, 'closed' );
		swh_run_upgrade_routine();
		$this->statements       = array();
		$this->options->cache   = array();
		$this->options->missing = array();
		swh_run_upgrade_routine();
		swh_run_upgrade_routine();
		$this->assertSame( array(), $this->statements, 'Flag set: no statement at all.' );
	}

	public function test_a_database_error_leaves_the_flag_unset_and_the_next_run_retries(): void {
		$this->ticket( 1, 'closed' );
		$this->ticket( 2, 'closed' );
		foreach ( array( 'SELECT DISTINCT', 'SELECT m.post_id', 'UPDATE wp_postmeta' ) as $failing ) {
			$this->fail_on = $failing;
			swh_run_upgrade_routine();
			$this->assertArrayNotHasKey( 'swh_labels_repaired_v1', $this->options->options, "Failing $failing: no flag." );
		}
		$this->fail_on = '';
		swh_run_upgrade_routine();
		$this->assertSame( 'Closed', $this->value( 1 ) );
		$this->assertSame( '1', $this->options->options['swh_labels_repaired_v1'] ?? null );
	}

	public function test_a_failed_repair_is_retried_even_when_the_version_gate_is_closed(): void {
		// swh_db_version is already current in setUp(): only the flag decides.
		$this->ticket( 1, 'closed' );
		$this->fail_on = 'UPDATE wp_postmeta';
		swh_run_upgrade_routine();
		$this->fail_on          = '';
		$this->options->cache   = array();
		$this->options->missing = array();
		swh_run_upgrade_routine();
		$this->assertSame( 'Closed', $this->value( 1 ) );
	}

	public function test_uninstall_and_factory_reset_remove_the_csat_cleanup_flag(): void {
		$this->options->seed( 'swh_csat_cleanup_v1', '1' );
		swh_delete_all_settings();
		$this->assertArrayNotHasKey( 'swh_csat_cleanup_v1', $this->options->options );
	}

	public function test_uninstall_and_factory_reset_remove_the_flag(): void {
		$this->options->seed( 'swh_labels_repaired_v1', '1' );
		swh_delete_all_settings();
		$this->assertArrayNotHasKey( 'swh_labels_repaired_v1', $this->options->options );
	}

	public function test_labels_with_non_ascii_capitals_are_repaired(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Открыт, В работе, Überfällig, Élevé' );
		$this->options->seed( 'swh_ticket_priorities', 'Низкий, Élevée' );
		$this->ticket( 1, 'открыт', 'низкий' );
		$this->ticket( 2, 'в_работе', 'élevée' );
		$this->ticket( 3, 'überfällig' );
		$this->ticket( 4, 'в - работе' );

		swh_run_upgrade_routine();

		$this->assertSame( 'Открыт', $this->value( 1 ) );
		$this->assertSame( 'Низкий', $this->value( 1, '_ticket_priority' ) );
		$this->assertSame( 'В работе', $this->value( 2 ) );
		$this->assertSame( 'Élevée', $this->value( 2, '_ticket_priority' ) );
		$this->assertSame( 'Überfällig', $this->value( 3 ) );
		$this->assertSame( 'В работе', $this->value( 4 ), 'Runs of separators count as one.' );
	}

	public function test_a_stored_capital_greek_label_is_repaired_to_the_configured_lower_case_one(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Ανοιχτό, κλειστος' );
		$this->ticket( 1, 'ΚΛΕΙΣΤΟΣ' );
		swh_run_upgrade_routine();
		$this->assertSame( 'κλειστος', $this->value( 1 ) );
	}

	public function test_two_labels_that_normalise_alike_leave_the_value_alone(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Open, On Hold, On-Hold' );
		$this->ticket( 1, 'on_hold' );
		swh_run_upgrade_routine();
		$this->assertSame( 'on_hold', $this->value( 1 ) );
	}

	public function test_a_value_that_is_not_valid_utf8_is_left_alone(): void {
		$this->ticket( 1, "clos\xE9d" );
		swh_run_upgrade_routine();
		$this->assertSame( "clos\xE9d", $this->value( 1 ) );
	}

	public function test_cached_post_queries_are_marked_changed_only_after_a_change(): void {
		$this->ticket( 1, 'Open' );
		swh_repair_stored_ticket_labels();
		$this->assertSame( 0, $this->cache_marks, 'Nothing was rewritten.' );

		$this->ticket( 2, 'closed' );
		swh_repair_stored_ticket_labels();
		$this->assertSame( 1, $this->cache_marks );
	}

	public function test_a_repair_that_fails_after_a_change_still_invalidates_cached_queries(): void {
		$this->ticket( 1, 'closed' );
		$this->ticket( 2, 'high', 'medium' );
		$this->options->seed( 'swh_ticket_priorities', 'Low, Medium, High' );
		// The status UPDATE succeeds and changes a row; the priority UPDATE fails.
		$this->fail_on = "SET m.meta_value = 'Medium'";
		$result        = swh_repair_stored_ticket_labels();
		$this->assertFalse( $result );
		$this->assertSame( 'Closed', $this->value( 1 ), 'The first change was kept.' );
		$this->assertSame( 1, $this->cache_marks );
	}

	public function test_a_failed_repair_is_logged_once_an_hour_without_ticket_data(): void {
		$log = tempnam( sys_get_temp_dir(), 'swhlog' );
		$old = ini_set( 'error_log', (string) $log );
		try {
			$this->ticket( 1, 'closed-secret-value' );
			$this->options->seed( 'swh_ticket_statuses', 'Open, Closed Secret Value' );
			$this->fail_on = 'UPDATE wp_postmeta';
			swh_run_upgrade_routine();
			swh_run_upgrade_routine();
			swh_run_upgrade_routine();
			$lines = array_filter( explode( "\n", (string) file_get_contents( (string) $log ) ) );
			$this->assertCount( 1, $lines, 'One line, not one per request.' );
			$this->assertStringContainsString( 'repair', (string) reset( $lines ) );
			$this->assertStringNotContainsString( 'secret', strtolower( (string) reset( $lines ) ) );
		} finally {
			ini_set( 'error_log', (string) $old );
			unlink( (string) $log );
		}
		$this->assertArrayNotHasKey( 'swh_labels_repaired_v1', $this->options->options );
	}
}
