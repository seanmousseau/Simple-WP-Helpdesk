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

	/** @var string[] Capabilities added to the technician role. */
	private array $added_caps = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'helpers', 'deprecations', 'class-ticket', 'class-installer' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		$this->options = new OptionStore();
		$this->options->install();
		$this->queries        = array();
		$this->backfill_fails = false;
		$this->scheduled      = array();
		$this->schedule_calls = array();
		$this->added_caps     = array();

		$test            = $this;
		$GLOBALS['wpdb'] = new class( $test ) {
			public string $comments = 'wp_comments';
			public string $posts    = 'wp_posts';
			public string $postmeta = 'wp_postmeta';
			public string $options  = 'wp_options';
			public string $last_error = '';
			private object $test;
			public function __construct( object $test ) {
				$this->test = $test;
			}
			public function prepare( string $q, ...$args ): string {
				return vsprintf( str_replace( array( '%s', '%d' ), array( "'%s'", '%d' ), $q ), $args );
			}
			public function query( string $q ) {
				$this->test->record_query( $q );
				return $this->test->backfill_fails && str_starts_with( ltrim( $q ), 'UPDATE wp_comments' ) ? false : 0;
			}
			public function get_col() {
				return array();
			}
			public function get_results( string $q ) {
				$this->test->record_query( $q );
				return array();
			}
		};
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => fn( $tag, $args ) => $args[0] ) );
		WP_Mock::userFunction( 'wp_next_scheduled', array( 'return' => fn( $hook ) => $this->scheduled[ $hook ] ?? false ) );
		WP_Mock::userFunction(
			'wp_schedule_event',
			array(
				'return' => function ( $time, $recurrence, $hook ) {
					$this->schedule_calls[]  = array( $hook, $time );
					$this->scheduled[ $hook ] = $time;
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

	public function test_up_to_date_site_does_not_schedule_in_the_routine(): void {
		$this->options->seed( 'swh_db_version', '99' );
		$this->options->seed( 'swh_comment_type_v2', '1' );
		swh_run_upgrade_routine();
		$this->assertSame( array(), $this->schedule_calls );
	}
}
