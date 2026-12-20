<?php
/**
 * The upgrade routine: one-time flags must really stay set (I3), and the hourly
 * events must exist after an update without reactivation (I5).
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\OptionStore;
use WP_Mock;

final class InstallerUpgradeTest extends TestCase {

	private OptionStore $options;

	/** When true, the comment_type backfill UPDATE fails (returns false). */
	public bool $backfill_fails = false;

	/** @var string[] Every query that reached the database. */
	private array $queries = array();

	/** @var array<string, int> hook => timestamp */
	private array $scheduled = array();

	/** @var array<int, array{string, int}> every wp_schedule_event call: [ hook, timestamp ] */
	private array $schedule_calls = array();

	/** @var array<int, array<string, mixed>> post id => meta key => value */
	public array $meta = array();

	/** @var array<int, int> Orphan `_ticket_assigned` rows: post id => user id. Cleared by the DELETE. */
	public array $orphans = array();

	/** @var bool update_post_meta() returns false. */
	public bool $meta_write_fails = false;

	/** @var array<int, array{string, int}> every wp_schedule_single_event call: [ hook, timestamp ] */
	private array $single_events = array();

	/** @var int|false What the ticket version backfill INSERT returns. */
	public $seed_result = 0;

	/** @var list<int> The tickets the backfill SELECT finds without a version row. */
	public array $seed_ids = array();

	/** @var bool The backfill SELECT fails. */
	public bool $seed_select_fails = false;

	/** @var string Scheduling this hook fails (wp_schedule_event returns false). */
	private string $unschedulable = '';

	/** @var string[] Capabilities added to the technician role. */
	private array $added_caps = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'helpers', 'deprecations', 'class-ticket', 'class-installer' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		$this->options = new OptionStore();
		$this->options->install();
		$this->queries          = array();
		$this->backfill_fails   = false;
		$this->scheduled        = array();
		$this->schedule_calls   = array();
		$this->single_events    = array();
		$this->seed_result      = 0;
		$this->seed_ids         = array();
		$this->seed_select_fails = false;
		$this->added_caps       = array();
		$this->meta             = array();
		$this->orphans          = array();
		$this->meta_write_fails = false;
		$this->unschedulable    = '';

		$test            = $this;
		$GLOBALS['wpdb'] = new class( $test ) {
			public string $comments        = 'wp_comments';
			public string $posts           = 'wp_posts';
			public string $postmeta        = 'wp_postmeta';
			public string $options         = 'wp_options';
			public string $last_error      = '';
			public bool $get_results_fails = false;
			public bool $delete_fails      = false;
			private object $test;
			public function __construct( object $test ) {
				$this->test = $test;
			}
			public function prepare( string $q, ...$args ): string {
				return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $q ), $args );
			}
			public function query( string $q ) {
				$this->test->record_query( $q );
				if ( str_starts_with( ltrim( $q ), 'INSERT INTO wp_postmeta' ) ) {
					return $this->test->seed_result;
				}
				if ( str_starts_with( ltrim( $q ), 'DELETE FROM wp_postmeta' ) ) {
					if ( $this->delete_fails ) {
						return false;
					}
					$this->test->orphans = array();
				}
				return $this->test->backfill_fails && str_starts_with( ltrim( $q ), 'UPDATE wp_comments' ) ? false : 0;
			}
			public function esc_like( string $t ): string {
				return $t;
			}
			public function get_col( string $q = '' ) {
				if ( str_contains( $q, 'NOT EXISTS' ) ) {
					$this->test->record_query( $q );
					$this->last_error = $this->test->seed_select_fails ? 'Lookup failed' : '';
					return $this->test->seed_select_fails ? array() : $this->test->seed_ids;
				}
				return array();
			}
			public function get_results( string $q ) {
				$this->test->record_query( $q );
				if ( $this->get_results_fails ) {
					// Like WordPress 6.9: an error gives an empty array, not null.
					$this->last_error = 'Lookup failed';
					return array();
				}
				$this->last_error = '';
				$rows = array();
				foreach ( $this->test->orphans as $post_id => $user_id ) {
					$rows[] = (object) array(
						'post_id'    => (string) $post_id,
						'meta_value' => (string) $user_id,
					);
				}
				return $rows;
			}
		};
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => fn( $tag, $args ) => $args[0] ) );
		WP_Mock::userFunction( 'wp_next_scheduled', array( 'return' => fn( $hook ) => $this->scheduled[ $hook ] ?? false ) );
		WP_Mock::userFunction(
			'wp_schedule_event',
			array(
				'return' => function ( $time, $recurrence, $hook ) {
					if ( $hook === $this->unschedulable ) {
						return false;
					}
					$this->schedule_calls[]  = array( $hook, $time );
					$this->scheduled[ $hook ] = $time;
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_schedule_single_event',
			array(
				'return' => function ( $time, $hook ) {
					$this->single_events[]    = array( $hook, $time );
					$this->scheduled[ $hook ] = $time;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => fn( $id, $key ) => $this->meta[ $id ][ $key ] ?? '' ) );
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'return' => function ( $id, $key, $value ) {
					if ( $this->meta_write_fails ) {
						return false;
					}
					$this->meta[ $id ][ $key ] = $value;
					return true;
				},
			)
		);
		$role = new class( $this ) {
			private InstallerUpgradeTest $test;
			public function __construct( InstallerUpgradeTest $test ) {
				$this->test = $test;
			}
			public function has_cap( string $cap ): bool {
				return false;
			}
			public function add_cap( string $cap ): void {
				$this->test->record_cap( $cap );
			}
		};
		WP_Mock::userFunction( 'get_role', array( 'return' => $role ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function record_query( string $q ): void {
		$this->queries[] = $q;
	}

	public function record_cap( string $cap ): void {
		$this->added_caps[] = $cap;
	}

	/** @return string[] The comment_type backfill statements seen so far. */
	private function backfills(): array {
		return array_values( array_filter( $this->queries, static fn( $q ) => str_starts_with( ltrim( $q ), 'UPDATE wp_comments' ) ) );
	}

	public function test_comment_type_backfill_runs_once_and_not_on_the_next_request(): void {
		$this->options->seed( 'swh_db_version', '99' ); // Skip the version-gated part.

		swh_run_upgrade_routine();
		$this->assertCount( 1, $this->backfills(), 'Flag missing: the one-time work runs.' );
		$this->assertSame( '1', $this->options->options['swh_comment_type_v2'] ?? null );

		// A new request: the option is read again, not served from this test's own state.
		$this->options->cache   = array();
		$this->options->missing = array();
		$this->queries          = array();
		swh_run_upgrade_routine();
		swh_run_upgrade_routine();
		$this->assertSame( array(), $this->queries, 'Flag set: no query at all on later requests.' );
	}

	/** A failed UPDATE must be retried: the flag stays unset (#56). */
	public function test_failed_backfill_does_not_set_the_flag_and_is_retried(): void {
		$this->options->seed( 'swh_db_version', '99' );
		$this->backfill_fails = true;

		swh_run_upgrade_routine();
		$this->assertCount( 1, $this->backfills() );
		$this->assertArrayNotHasKey( 'swh_comment_type_v2', $this->options->options );

		$this->options->cache   = array();
		$this->options->missing = array();
		$this->backfill_fails   = false;
		swh_run_upgrade_routine();
		$this->assertCount( 2, $this->backfills(), 'The next request runs it again.' );
		$this->assertSame( '1', $this->options->options['swh_comment_type_v2'] ?? null, 'Zero changed rows is a success.' );
	}

	public function test_backfill_flag_is_the_flat_option_not_the_grouped_setting(): void {
		$this->options->seed( 'swh_db_version', '99' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		swh_run_upgrade_routine();
		$this->assertSame( array(), $this->backfills() );
	}

	public function test_technician_caps_are_added_once(): void {
		swh_ensure_technician_caps();
		$first = $this->added_caps;
		$this->assertSame( array( 'edit_others_posts', 'edit_published_posts', 'publish_posts', 'delete_posts', 'upload_files' ), $first );
		$this->assertSame( '1', $this->options->options['swh_tech_caps_v2'] ?? null );

		$this->options->cache   = array();
		$this->options->missing = array();
		swh_ensure_technician_caps();
		$this->assertSame( $first, $this->added_caps, 'A second call adds no capability.' );
	}

	public function test_missing_hourly_events_are_scheduled_by_the_upgrade_routine(): void {
		swh_run_upgrade_routine(); // swh_db_version missing: the version-gated part runs.
		$hooks = array_column( $this->schedule_calls, 0 );
		sort( $hooks );
		$this->assertSame( array( 'swh_autoclose_event', 'swh_retention_attachments_event', 'swh_retention_tickets_event', 'swh_sla_check_event' ), $hooks );
	}

	public function test_events_are_not_doubled_and_existing_schedules_are_untouched(): void {
		$this->scheduled = array( 'swh_sla_check_event' => 12345 );
		swh_ensure_cron_events();
		swh_ensure_cron_events();
		swh_ensure_cron_events();
		$hooks = array_column( $this->schedule_calls, 0 );
		$this->assertCount( 3, $hooks, 'Three events were missing, one each.' );
		$this->assertCount( 3, array_unique( $hooks ) );
		$this->assertNotContains( 'swh_sla_check_event', $hooks );
		$this->assertSame( 12345, $this->scheduled['swh_sla_check_event'] );
	}

	/** An admin request only schedules the backfill: it never runs it (Review focus 5). */
	public function test_no_admin_request_runs_the_backfill(): void {
		require_once SWH_PLUGIN_DIR . 'includes/class-cron.php';
		$this->options->seed( 'swh_db_version', '99' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->options->seed( 'swh_labels_repaired_v1', '1' );
		$this->options->seed( 'swh_csat_cleanup_v1', '1' );

		swh_run_upgrade_routine();
		$this->new_request();
		swh_run_upgrade_routine();

		$this->assertCount( 1, $this->single_events, 'One event, not one per request.' );
		$this->assertSame( 'swh_seed_missing_versions', $this->single_events[0][0] );
		$this->assertSame( array(), array_filter( $this->queries, static fn( $q ) => str_starts_with( ltrim( $q ), 'INSERT INTO wp_postmeta' ) ), 'The routine never runs the backfill.' );
	}

	public function test_a_finished_backfill_is_not_scheduled_again(): void {
		$this->options->seed( 'swh_db_version', '99' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->options->seed( 'swh_version_seeded_v1', '1' );
		swh_run_upgrade_routine();
		$this->assertSame( array(), $this->single_events );
	}

	public function test_a_failed_backfill_leaves_the_flag_unset(): void {
		require_once SWH_PLUGIN_DIR . 'includes/class-cron.php';
		$before = time();

		// The SELECT fails.
		$this->seed_select_fails = true;
		swh_process_seed_missing_versions();
		$this->assertArrayNotHasKey( 'swh_version_seeded_v1', $this->options->options );
		$this->assertCount( 1, $this->single_events, 'A failure runs again.' );
		$this->assertGreaterThanOrEqual( $before + 60, $this->single_events[0][1] );

		// The INSERT fails.
		$this->scheduled         = array();
		$this->seed_select_fails = false;
		$this->seed_ids          = array( 5, 6 );
		$this->seed_result       = false;
		swh_process_seed_missing_versions();
		$this->assertArrayNotHasKey( 'swh_version_seeded_v1', $this->options->options );
		$this->assertCount( 2, $this->single_events );

		// A full batch means more may be left: no flag, one more run.
		$this->scheduled   = array();
		$this->seed_ids    = range( 1, 1000 );
		$this->seed_result = 1000;
		swh_process_seed_missing_versions();
		$this->assertArrayNotHasKey( 'swh_version_seeded_v1', $this->options->options );
		$this->assertCount( 3, $this->single_events );

		// A short batch finishes.
		$this->scheduled = array();
		$this->seed_ids  = range( 1, 999 );
		swh_process_seed_missing_versions();
		$this->assertSame( '1', $this->options->options['swh_version_seeded_v1'] ?? null );
		$this->assertCount( 3, $this->single_events, 'Nothing scheduled after the last batch.' );
	}

	public function test_the_backfill_reads_first_and_then_inserts_the_found_ids_in_one_statement(): void {
		require_once SWH_PLUGIN_DIR . 'includes/class-cron.php';
		$this->seed_ids = array( 7, 9, 12 );
		$this->assertSame( 3, swh_seed_missing_versions( 25 ) );
		$this->assertCount( 2, $this->queries );
		$this->assertStringStartsWith( 'SELECT p.ID', $this->queries[0] );
		$this->assertStringContainsString( 'NOT EXISTS', $this->queries[0] );
		$this->assertStringContainsString( 'ORDER BY p.ID LIMIT 25', $this->queries[0] );
		$this->assertStringStartsWith( 'INSERT INTO wp_postmeta', $this->queries[1] );
		$this->assertStringNotContainsString( 'SELECT', $this->queries[1], 'The insert reads nothing.' );
		$this->assertSame( 3, substr_count( $this->queries[1], '_swh_version' ) );

		$this->queries  = array();
		$this->seed_ids = array();
		$this->assertSame( 0, swh_seed_missing_versions( 25 ) );
		$this->assertCount( 1, $this->queries, 'Nothing found, nothing inserted.' );
	}

	public function test_the_seeding_flag_and_event_are_removed_on_uninstall_and_reset(): void {
		$cleared = array();
		WP_Mock::userFunction(
			'wp_clear_scheduled_hook',
			array(
				'return' => function ( $hook ) use ( &$cleared ) {
					$cleared[] = $hook;
					return 0;
				},
			)
		);
		$deleted_transients = array();
		WP_Mock::userFunction(
			'delete_transient',
			array(
				'return' => function ( $key ) use ( &$deleted_transients ) {
					$deleted_transients[] = $key;
					return true;
				},
			)
		);
		$this->options->seed( 'swh_version_seeded_v1', '1' );
		// swh_delete_all_settings() is what a factory reset and the uninstall both call.
		swh_delete_all_settings();
		$this->assertArrayNotHasKey( 'swh_version_seeded_v1', $this->options->options );
		$this->assertContains( 'swh_seed_missing_versions', $cleared, 'A reset must not leave the backfill event behind.' );
		$this->assertContains( 'swh_tx_innodb', $deleted_transients, 'The cached engine answer of the ticket transactions goes too.' );
	}

	public function test_up_to_date_site_does_not_schedule_in_the_routine(): void {
		$this->options->seed( 'swh_db_version', '99' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		swh_run_upgrade_routine();
		$this->assertSame( array(), $this->schedule_calls );
	}

	/** Start a request: the option cache of the previous one is gone. */
	private function new_request(): void {
		$this->options->cache   = array();
		$this->options->missing = array();
	}

	public function test_update_from_4_0_1_moves_the_old_assignee_key(): void {
		$this->options->seed( 'swh_db_version', '4.0.1' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->orphans = array( 5 => 7 );
		swh_run_upgrade_routine();
		$this->assertSame( 7, $this->meta[5]['_ticket_assigned_to'] ?? null );
		$this->assertSame( array(), $this->orphans, 'The old rows are deleted.' );
		$this->assertSame( '1', $this->options->options['swh_assignee_merge_v1'] ?? null );
	}

	public function test_assignee_step_runs_once_on_a_site_already_at_4_2_0(): void {
		$this->options->seed( 'swh_db_version', '4.2.0' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->orphans = array( 5 => 7 );
		swh_run_upgrade_routine();
		$this->assertSame( 7, $this->meta[5]['_ticket_assigned_to'] ?? null );
		$this->assertSame( '1', $this->options->options['swh_assignee_merge_v1'] ?? null );

		// A later request on a site that is not current again: nothing moves a second time.
		$this->new_request();
		$this->options->options['swh_db_version'] = '4.2.0';
		$this->orphans                            = array( 6 => 3 );
		$this->queries                            = array();
		swh_run_upgrade_routine();
		$this->assertArrayNotHasKey( 6, $this->meta );
		$this->assertSame( array( 6 => 3 ), $this->orphans );
		$this->assertSame( array(), $this->queries );
	}

	public function test_assignee_step_never_overwrites_a_newer_assignee(): void {
		$this->options->seed( 'swh_db_version', '4.2.0' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->meta    = array( 5 => array( '_ticket_assigned_to' => 9 ) );
		$this->orphans = array( 5 => 7 );
		swh_run_upgrade_routine();
		$this->assertSame( 9, $this->meta[5]['_ticket_assigned_to'] );
	}

	public function test_pre_2_0_email_texts_update_when_unchanged_and_only_then(): void {
		$old_reply = "Hi {name},\n\nA technician has replied to your ticket.\n\nReply:\n{message}\n\nView conversation and reply here:\n{ticket_url}";
		$custom    = 'My own text';
		$this->options->seed( 'swh_db_version', '1.9.0' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->options->seed( 'swh_em_user_reply_body', $old_reply );
		$this->options->seed( 'swh_em_user_resolved_body', $custom );
		swh_run_upgrade_routine();
		$this->assertStringContainsString( '{if message}', (string) $this->options->options['swh_em_user_reply_body'] );
		$this->assertSame( $custom, $this->options->options['swh_em_user_resolved_body'] );
	}

	public function test_db_version_is_not_advanced_when_a_cron_event_cannot_be_scheduled(): void {
		$this->options->seed( 'swh_db_version', '4.0.1' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->unschedulable = 'swh_sla_check_event';
		swh_run_upgrade_routine();
		$this->assertSame( '4.0.1', $this->options->options['swh_db_version'], 'The version stays; the next request retries.' );

		$this->new_request();
		$this->unschedulable = '';
		swh_run_upgrade_routine();
		$this->assertSame( SWH_VERSION, $this->options->options['swh_db_version'] );
	}

	public function test_a_failed_assignee_lookup_holds_back_the_version_and_is_retried(): void {
		$this->options->seed( 'swh_db_version', '4.0.1' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->orphans                      = array( 5 => 7 );
		$GLOBALS['wpdb']->get_results_fails = true;
		swh_run_upgrade_routine();
		$this->assertArrayNotHasKey( 'swh_assignee_merge_v1', $this->options->options );
		$this->assertSame( array( 5 => 7 ), $this->orphans, 'The old rows are the only copy and stay.' );
		$this->assertSame( '4.0.1', $this->options->options['swh_db_version'] );

		$this->new_request();
		$GLOBALS['wpdb']->get_results_fails = false;
		swh_run_upgrade_routine();
		$this->assertSame( 7, $this->meta[5]['_ticket_assigned_to'] ?? null );
		$this->assertSame( '1', $this->options->options['swh_assignee_merge_v1'] ?? null );
		$this->assertSame( SWH_VERSION, $this->options->options['swh_db_version'] );
	}

	public function test_a_failed_delete_of_the_old_rows_holds_back_the_version_and_is_retried(): void {
		$this->options->seed( 'swh_db_version', '4.0.1' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->orphans                 = array( 5 => 7 );
		$GLOBALS['wpdb']->delete_fails = true;
		swh_run_upgrade_routine();
		$this->assertArrayNotHasKey( 'swh_assignee_merge_v1', $this->options->options );
		$this->assertSame( '4.0.1', $this->options->options['swh_db_version'] );

		$this->new_request();
		$GLOBALS['wpdb']->delete_fails = false;
		swh_run_upgrade_routine();
		$this->assertSame( array(), $this->orphans );
		$this->assertSame( '1', $this->options->options['swh_assignee_merge_v1'] ?? null );
		$this->assertSame( SWH_VERSION, $this->options->options['swh_db_version'] );
	}

	public function test_a_failed_copy_keeps_the_old_rows(): void {
		$this->options->seed( 'swh_db_version', '4.0.1' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		$this->orphans          = array( 5 => 7 );
		$this->meta_write_fails = true;
		swh_run_upgrade_routine();
		$this->assertSame( array( 5 => 7 ), $this->orphans, 'The only copy is not deleted.' );
		$this->assertArrayNotHasKey( 'swh_assignee_merge_v1', $this->options->options );
		$this->assertSame( '4.0.1', $this->options->options['swh_db_version'] );

		$this->new_request();
		$this->meta_write_fails = false;
		swh_run_upgrade_routine();
		$this->assertSame( 7, $this->meta[5]['_ticket_assigned_to'] ?? null );
		$this->assertSame( array(), $this->orphans );
	}

	public function test_factory_reset_removes_the_new_flags(): void {
		$this->options->seed( 'swh_settings_version', '4.1.0' );
		$this->options->seed( 'swh_assignee_merge_v1', '1' );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		swh_delete_all_settings();
		$this->assertArrayNotHasKey( 'swh_settings_version', $this->options->options );
		$this->assertArrayNotHasKey( 'swh_assignee_merge_v1', $this->options->options );
	}
}
