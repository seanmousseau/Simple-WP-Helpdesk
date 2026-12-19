<?php
/**
 * The hourly SLA check (I4, final review): dates are compared in UTC, the oldest
 * tickets come first, and tickets that cannot change do not fill the batch.
 *
 * `get_posts()` is replaced by a small evaluator of the arguments the job passes
 * (meta_query, date_query, orderby, posts_per_page) over an in-memory list of
 * tickets, so the tests assert on which tickets end up with which SLA level.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\HookBus;
use SWH\Tests\Support\OptionStore;
use WP_Mock;

final class SlaCheckTest extends TestCase {

	/** Site time is this many hours ahead of UTC. */
	private int $offset_hours = 0;

	/** @var array<int, object> */
	private array $tickets = array();

	/** @var array<int, array<string, mixed>> Post meta by ticket ID. */
	private array $meta = array();

	/** @var array<int, mixed> Arguments of every get_posts() call. */
	private array $queries = array();

	private HookBus $bus;

	private OptionStore $options;

	/** Number of coming meta writes that report failure. */
	private int $failed_writes = 0;

	/** Breach emails sent (counted at wp_mail()). */
	private int $emails = 0;

	private string $log = '';

	/** Whether the notify address passes is_email(). */
	private bool $email_ok = false;

	/** When true, get_posts() ignores its arguments and returns every ticket. */
	private bool $return_every_ticket = false;

	protected function setUp(): void {
		WP_Mock::setUp();
		if ( ! function_exists( 'absint' ) ) {
			require_once __DIR__ . '/_csat_absint_stub.php';
		}
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		WP_Mock::userFunction( 'add_action', array( 'return' => true ) );
		WP_Mock::userFunction( 'add_filter', array( 'return' => true ) );
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-email.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-cron.php';

		$this->offset_hours        = 0;
		$this->tickets             = array();
		$this->meta                = array();
		$this->queries             = array();
		$this->failed_writes       = 0;
		$this->emails              = 0;
		$this->return_every_ticket = false;
		$this->log                 = (string) tempnam( sys_get_temp_dir(), 'swh-sla' );
		ini_set( 'error_log', $this->log );

		$this->options = new OptionStore();
		$this->options->install();
		$this->options->seed( 'swh_sla_warn_hours', 4 );
		$this->options->seed( 'swh_sla_breach_hours', 8 );
		$this->options->seed( 'swh_settings_email', array( 'email_format' => 'plain' ) );
		$this->bus = HookBus::install();

		WP_Mock::userFunction( 'get_transient', array( 'return' => false ) );
		WP_Mock::userFunction( 'set_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'delete_transient', array( 'return' => true ) );
		WP_Mock::userFunction( 'apply_filters', array( 'return' => fn( $tag, $value = null ) => $value ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return_arg' => 1 ) );
		WP_Mock::userFunction( 'is_email', array( 'return' => fn() => $this->email_ok ) );
		WP_Mock::userFunction( 'swh_get_admin_email', array( 'return' => 'admin@example.com' ) );
		WP_Mock::userFunction( 'swh_admin_ticket_url', array( 'return' => 'https://example.com/wp-admin/' ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.com/wp-admin/' ) );
		WP_Mock::userFunction( 'update_meta_cache', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_list_pluck', array( 'return' => fn( $list, $field ) => array_map( fn( $o ) => $o->$field, $list ) ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $this->meta[ $id ][ $key ] ?? '' ) );
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'return' => function ( $id, $key, $value ) {
					if ( $this->failed_writes > 0 ) {
						--$this->failed_writes;
						return false;
					}
					$this->meta[ $id ][ $key ] = $value;
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_mail',
			array(
				'return' => function () {
					++$this->emails;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'get_posts', array( 'return' => fn( $args ) => $this->get_posts( $args ) ) );
	}

	protected function tearDown(): void {
		ini_restore( 'error_log' );
		if ( '' !== $this->log && file_exists( $this->log ) ) {
			unlink( $this->log );
		}
		WP_Mock::tearDown();
	}

	/** Adds a ticket created $age_hours ago. */
	private function ticket( int $id, float $age_hours, ?string $sla = null, string $status = 'Open' ): void {
		$created              = time() - (int) ( $age_hours * 3600 );
		$this->tickets[ $id ] = (object) array(
			'ID'            => $id,
			'post_title'    => "T$id",
			'post_date_gmt' => gmdate( 'Y-m-d H:i:s', $created ),
			'post_date'     => gmdate( 'Y-m-d H:i:s', $created + $this->offset_hours * 3600 ),
		);
		$this->meta[ $id ]    = array( '_ticket_status' => $status );
		if ( null !== $sla ) {
			$this->meta[ $id ]['_ticket_sla_status'] = $sla;
		}
	}

	/** Evaluates the arguments of swh_process_sla_check()'s get_posts() call. */
	private function get_posts( array $args ): array {
		$this->queries[] = $args;
		if ( $this->return_every_ticket ) {
			return array_values( $this->tickets );
		}
		$rows = array_values( $this->tickets );
		foreach ( $args['meta_query'] as $clause ) {
			if ( ! is_array( $clause ) ) {
				continue;
			}
			$rows = array_values( array_filter( $rows, fn( $row ) => $this->clause_matches( $clause, $row->ID ) ) );
		}
		foreach ( $args['date_query'] as $clause ) {
			$column = $clause['column'] ?? 'post_date';
			$rows   = array_values( array_filter( $rows, fn( $row ) => $row->$column < $clause['before'] ) );
		}
		// Honour orderby, like core: an ID order would return the youngest tickets first here.
		$dir     = strtoupper( (string) ( $args['order'] ?? 'DESC' ) );
		$orderby = (string) ( $args['orderby'] ?? 'date' );
		$key     = static fn( $row ) => 'ID' === $orderby ? $row->ID : $row->post_date;
		usort( $rows, fn( $a, $b ) => 'ASC' === $dir ? $key( $a ) <=> $key( $b ) : $key( $b ) <=> $key( $a ) );
		return array_slice( $rows, 0, (int) $args['posts_per_page'] );
	}

	private function clause_matches( array $clause, int $id ): bool {
		if ( isset( $clause['relation'] ) ) {
			$results = array();
			foreach ( $clause as $sub ) {
				if ( is_array( $sub ) ) {
					$results[] = $this->clause_matches( $sub, $id );
				}
			}
			return 'OR' === $clause['relation'] ? in_array( true, $results, true ) : ! in_array( false, $results, true );
		}
		$has   = array_key_exists( $clause['key'], $this->meta[ $id ] );
		$value = $this->meta[ $id ][ $clause['key'] ] ?? null;
		switch ( $clause['compare'] ) {
			case 'IN':
				return $has && in_array( $value, (array) $clause['value'], true );
			// Like core: a value comparison needs a row with the key. A ticket with no
			// key is left to the NOT EXISTS clause.
			case 'NOT IN':
				return $has && ! in_array( $value, (array) $clause['value'], true );
			case '!=':
				return $has && $value !== $clause['value'];
			case 'NOT EXISTS':
				return ! $has;
		}
		throw new \LogicException( 'Unsupported compare ' . $clause['compare'] );
	}

	private function level( int $id ): ?string {
		return $this->meta[ $id ]['_ticket_sla_status'] ?? null;
	}

	/** @return int[] Tickets whose breach event fired. */
	private function breached(): array {
		$ids = array();
		foreach ( $this->bus->fired as $fired ) {
			if ( 'swh_sla_breached' === $fired[0] ) {
				$ids[] = $fired[1][0];
			}
		}
		return $ids;
	}

	public function test_breach_is_found_on_time_east_of_utc(): void {
		$this->offset_hours = 10;
		$this->ticket( 1, 8.5 );
		swh_process_sla_check();
		$this->assertSame( 'breach', $this->level( 1 ), 'Compared in site time the ticket would look 10 hours younger.' );
		$this->assertSame( array( 1 ), $this->breached() );
	}

	public function test_warn_is_found_on_time_east_of_utc(): void {
		$this->offset_hours = 12;
		$this->ticket( 1, 5 );
		swh_process_sla_check();
		$this->assertSame( 'warn', $this->level( 1 ) );
	}

	public function test_young_tickets_are_left_alone_east_and_west_of_utc(): void {
		foreach ( array( 10, -7 ) as $offset ) {
			$this->offset_hours = $offset;
			$this->tickets      = array();
			$this->meta         = array();
			$this->ticket( 1, 3 );
			swh_process_sla_check();
			$this->assertNull( $this->level( 1 ), "UTC{$offset}: a 3 hour old ticket is inside both limits." );
		}
	}

	public function test_oldest_tickets_are_checked_first_so_old_ones_are_not_starved(): void {
		// 30 tickets past warn but not breach (already 'warn') are newer than the 3 past breach.
		for ( $i = 1; $i <= 30; $i++ ) {
			$this->ticket( $i, 5 + $i / 100, 'warn' );
		}
		foreach ( array( 101, 102, 103 ) as $n => $id ) {
			$this->ticket( $id, 9 + $n );
		}
		swh_process_sla_check();
		foreach ( array( 101, 102, 103 ) as $id ) {
			$this->assertSame( 'breach', $this->level( $id ) );
		}
	}

	public function test_warn_tickets_still_reach_breach_later(): void {
		$this->ticket( 1, 5 );
		swh_process_sla_check();
		$this->assertSame( 'warn', $this->level( 1 ) );
		$this->ticket( 1, 9, 'warn' );
		swh_process_sla_check();
		$this->assertSame( 'breach', $this->level( 1 ) );
		$this->assertSame( array( 1 ), $this->breached() );
	}

	public function test_tickets_already_at_breach_do_not_fill_the_batch(): void {
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->ticket( $i, 20 + $i, 'breach' );
		}
		$this->ticket( 100, 9 );
		swh_process_sla_check();
		$this->assertSame( 'breach', $this->level( 100 ) );
		$this->assertSame( array( 100 ), $this->breached(), 'Already breached tickets raise no second event.' );
	}

	public function test_when_breach_is_off_warned_tickets_cannot_change_and_do_not_fill_the_batch(): void {
		$this->options->seed( 'swh_sla_breach_hours', 0 );
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->ticket( $i, 30 + $i, 'warn' );
		}
		$this->ticket( 100, 5 );
		swh_process_sla_check();
		$this->assertSame( 'warn', $this->level( 100 ), 'A ticket that just passed warn is reached.' );
		$this->assertSame( array(), $this->breached() );
	}

	public function test_closed_tickets_are_not_checked(): void {
		$this->ticket( 1, 50, null, 'Closed' );
		swh_process_sla_check();
		$this->assertNull( $this->level( 1 ) );
	}

	public function test_breach_is_found_at_the_breach_time_when_warn_hours_exceed_breach_hours(): void {
		$this->options->seed( 'swh_sla_warn_hours', 8 );
		$this->options->seed( 'swh_sla_breach_hours', 4 );
		$this->ticket( 1, 5 );
		swh_process_sla_check();
		$this->assertSame( 'breach', $this->level( 1 ), 'The breach must not wait for the later warning time.' );
		$this->assertSame( array( 1 ), $this->breached() );
		$this->assertNotContains( 'warn', array_column( $this->meta, '_ticket_sla_status' ) );
	}

	public function test_warned_tickets_do_not_hold_back_new_warnings(): void {
		$this->options->seed( 'swh_sla_warn_hours', 4 );
		$this->options->seed( 'swh_sla_breach_hours', 8 );
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->ticket( $i, 5 + $i / 100, 'warn' );
		}
		$this->ticket( 100, 4.5 );
		swh_process_sla_check();
		$this->assertSame( 'warn', $this->level( 100 ), 'Already warned tickets must not fill the warning batch.' );
	}

	public function test_breach_pass_is_not_filled_by_warned_tickets(): void {
		for ( $i = 1; $i <= 25; $i++ ) {
			$this->ticket( $i, 5, 'warn' );
		}
		foreach ( array( 101, 102, 103 ) as $id ) {
			$this->ticket( $id, 9 );
		}
		swh_process_sla_check();
		foreach ( array( 101, 102, 103 ) as $id ) {
			$this->assertSame( 'breach', $this->level( $id ) );
		}
	}

	/** @return array<string, array{0: int, 1: int}> */
	public function warn_not_earlier_than_breach(): array {
		return array(
			'equal'   => array( 4, 4 ),
			'greater' => array( 6, 4 ),
		);
	}

	/** @dataProvider warn_not_earlier_than_breach */
	public function test_warning_is_skipped_when_warn_is_not_earlier_than_breach( int $warn, int $breach ): void {
		$this->options->seed( 'swh_sla_warn_hours', $warn );
		$this->options->seed( 'swh_sla_breach_hours', $breach );
		$this->ticket( 1, 3 );
		$this->ticket( 2, 4.5 );
		$this->ticket( 3, 7 );
		swh_process_sla_check();
		$this->assertNull( $this->level( 1 ) );
		$this->assertSame( 'breach', $this->level( 2 ) );
		$this->assertSame( 'breach', $this->level( 3 ) );
		$this->assertNotContains( 'warn', array_column( $this->meta, '_ticket_sla_status' ) );
	}

	public function test_warn_only_configuration_still_warns(): void {
		$this->options->seed( 'swh_sla_breach_hours', 0 );
		$this->ticket( 1, 5 );
		swh_process_sla_check();
		$this->assertSame( 'warn', $this->level( 1 ) );
		$this->assertSame( array(), $this->breached() );
	}

	public function test_breach_only_configuration_still_breaches(): void {
		$this->options->seed( 'swh_sla_warn_hours', 0 );
		$this->ticket( 1, 5 );
		$this->ticket( 2, 9 );
		swh_process_sla_check();
		$this->assertNull( $this->level( 1 ) );
		$this->assertSame( 'breach', $this->level( 2 ) );
	}

	public function test_a_breach_that_cannot_be_stored_sends_no_email_and_no_event_and_is_retried(): void {
		$this->email_ok = true;
		$this->ticket( 1, 9 );
		$this->failed_writes = 2; // The breach write, then the warning write of pass 2.

		swh_process_sla_check();
		$this->assertSame( array(), $this->breached() );
		$this->assertSame( 0, $this->emails );
		$this->assertNull( $this->level( 1 ) );
		$this->assertStringContainsString( 'SLA level of ticket 1 could not be stored.', (string) file_get_contents( $this->log ) );

		swh_process_sla_check();
		$this->assertSame( array( 1 ), $this->breached() );
		$this->assertSame( 1, $this->emails );
		$this->assertSame( 'breach', $this->level( 1 ) );
	}

	public function test_a_ticket_already_at_breach_is_skipped_even_if_the_query_returns_it(): void {
		$this->email_ok = true;
		$this->ticket( 1, 9, 'breach' );
		$this->return_every_ticket = true; // The query leaves it out; feed it to the loop anyway.

		swh_process_sla_check();
		$this->assertSame( array(), $this->breached() );
		$this->assertSame( 0, $this->emails );
	}
}
