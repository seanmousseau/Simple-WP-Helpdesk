<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Rest;

use PHPUnit\Framework\TestCase;
use SWH\Rest\BulkController;
use SWH\Tests\Support\MetaStore;
use SWH\Tests\Support\OptionStore;
use SWH\Tests\Support\PlainTicketWrites;
use WP_Mock;
use WP_REST_Request;

require_once dirname( __DIR__, 2 ) . '/Support/PlainTicketWrites.php';

/**
 * I1 (final review): bulk actions must store configured labels, validate
 * values, fire lifecycle events once and bump the version once per change.
 * Real helpers run on top of in-memory meta and options.
 */
final class BulkControllerStateTest extends TestCase {

	use PlainTicketWrites;

	private MetaStore $store;
	private OptionStore $options;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
		require_once SWH_PLUGIN_DIR . 'includes/ticket-update-fields.php';

		$this->options = new OptionStore();
		$this->options->install();
		$this->options->seed( 'swh_ticket_statuses', 'Open, In Progress, Resolved, Closed' );
		$this->options->seed( 'swh_ticket_priorities', 'Low, Medium, High' );
		$this->options->seed( 'swh_resolved_status', 'Resolved' );
		$this->options->seed(
			'swh_settings_general',
			array(
				'closed_status'   => 'Closed',
				'resolved_status' => 'Resolved',
			)
		);

		$this->store = new MetaStore();
		$this->store->install();
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		$this->use_plain_ticket_writes();
		WP_Mock::userFunction( '__', array( 'return' => static fn( $s ) => $s ) );
	}

	protected function tearDown(): void {
		$this->store->uninstall();
		WP_Mock::tearDown();
	}

	private function ticket( int $id, string $status = 'Open', string $priority = 'Low', int $version = 1 ): void {
		$this->store->posts[ $id ]                    = 'helpdesk_ticket';
		$this->store->meta[ $id ]['_ticket_status']   = $status;
		$this->store->meta[ $id ]['_ticket_priority'] = $priority;
		$this->store->meta[ $id ]['_swh_version']     = $version;
	}

	/** @param array<string,mixed> $params */
	private function run_bulk( string $action, array $params, array $ids ): array {
		$map = array();
		foreach ( $ids as $id ) {
			$map[ $id ] = (int) ( $this->store->meta[ $id ]['_swh_version'] ?? 1 );
		}
		return $this->run_bulk_with_map( $action, $params, $ids, $map );
	}

	/**
	 * @param array<string,mixed> $params
	 * @param int[]               $ids
	 * @param array<int,int>      $map Version each ticket was read at.
	 */
	private function run_bulk_with_map( string $action, array $params, array $ids, array $map ): array {
		$req = new WP_REST_Request( 'POST', '/swh/v1/bulk-action' );
		$req->set_param( 'action', $action );
		$req->set_param( 'params', $params );
		$req->set_param( 'ticket_ids', $ids );
		$req->set_param( 'version_map', $map );
		return (array) ( new BulkController() )->bulk_action( $req )->get_data();
	}

	/** @return int[] versions written */
	private function version_writes( int $id ): array {
		$out = array();
		foreach ( $this->store->writes as $w ) {
			if ( $w[0] === $id && '_swh_version' === $w[1] ) {
				$out[] = $w[2];
			}
		}
		return $out;
	}

	public function test_bulk_reports_each_ticket_when_one_listener_throws(): void {
		$this->ticket( 5 );
		$this->ticket( 6 );
		$this->ticket( 7 );
		$fired                 = array();
		$this->on_plain_action = static function ( string $tag, array $args ) use ( &$fired ): void {
			$fired[] = array( $tag, $args[0] );
			if ( 6 === $args[0] ) {
				throw new \LogicException( 'listener failed' );
			}
		};

		$data = $this->run_bulk( 'close', array(), array( 5, 6, 7 ) );

		$this->assertSame( array( 5, 6, 7 ), $data['succeeded'] );
		$this->assertSame( array(), $data['conflicts'] );
		$this->assertSame( 'Closed', $this->store->meta[6]['_ticket_status'] );
		$this->assertContains( array( 'swh_ticket_closed', 7 ), $fired, 'The next ticket still fires its hooks.' );
	}

	public function test_close_stores_configured_closed_label_and_fires_closed_once(): void {
		$this->ticket( 5 );
		$this->options->seed(
			'swh_settings_general',
			array(
				'closed_status'   => 'Done',
				'resolved_status' => 'Resolved',
			)
		);
		$this->options->seed( 'swh_ticket_statuses', 'Open, Resolved, Done' );

		$data = $this->run_bulk( 'close', array(), array( 5 ) );

		$this->assertSame( array( 5 ), $data['succeeded'] );
		$this->assertSame( 'Done', $this->store->meta[5]['_ticket_status'] );
		$this->assertSame( 1, count( array_keys( $this->store->action_names(), 'swh_ticket_closed', true ) ) );
		$this->assertSame( 1, count( array_keys( $this->store->action_names(), 'swh_ticket_status_changed', true ) ) );
		$this->assertSame( array( 2 ), $this->version_writes( 5 ) );
	}

	public function test_close_uses_first_of_several_closed_statuses(): void {
		$this->ticket( 5 );
		$this->options->seed( 'swh_settings_general', array( 'closed_status' => array( 'Closed', 'Done' ) ) );
		$this->run_bulk( 'close', array(), array( 5 ) );
		$this->assertSame( 'Closed', $this->store->meta[5]['_ticket_status'] );
	}

	public function test_close_on_already_closed_ticket_fires_nothing(): void {
		$this->ticket( 5, 'Closed' );
		$data = $this->run_bulk( 'close', array(), array( 5 ) );
		$this->assertSame( array( 5 ), $data['succeeded'] );
		$this->assertSame( array(), $this->store->actions() );
		$this->assertSame( array( 2 ), $this->version_writes( 5 ), 'The version was claimed, once.' );
	}

	public function test_two_bulk_writers_with_the_same_version_one_gets_a_conflict(): void {
		$this->ticket( 5 );
		$GLOBALS['wpdb']->before_query = function (): void {
			// Another request takes version 1 first.
			$this->as_another_request( fn() => $this->assertSame( array( 5 ), $this->run_bulk( 'priority', array( 'priority' => 'High' ), array( 5 ) )['succeeded'] ) );
		};

		$data = $this->run_bulk_with_map( 'priority', array( 'priority' => 'Medium' ), array( 5 ), array( 5 => 1 ) );

		$this->assertSame( array(), $data['succeeded'] );
		$this->assertSame( array( array( 'id' => 5, 'version_now' => 2 ) ), $data['conflicts'] );
		$this->assertSame( 'High', $this->store->meta[5]['_ticket_priority'], 'The loser wrote nothing.' );
		$this->assertSame( array( 2 ), $this->version_writes( 5 ) );
	}

	/** One ticket's write throws: its claim ends with it and the batch stops, so neither ticket keeps a claim. */
	public function test_the_claim_is_released_after_each_ticket_even_when_the_write_throws(): void {
		$this->ticket( 5 );
		$this->ticket( 6 );
		WP_Mock::userFunction(
			'wp_set_post_terms',
			array(
				'return' => static function (): void {
					throw new \LogicException( 'terms failed' );
				},
			)
		);

		try {
			$this->run_bulk( 'tag', array( 'tags' => array( 'Billing' ) ), array( 5, 6 ) );
			$this->fail( 'The exception reaches the caller.' );
		} catch ( \LogicException $e ) {
			$this->assertSame( 'terms failed', $e->getMessage() );
		}

		$this->assertFalse( \SWH\Concurrency\TicketVersion::claimed( 5 ) );
		$this->assertFalse( \SWH\Concurrency\TicketVersion::claimed( 6 ) );
		$this->assertSame( array( 2 ), $this->version_writes( 5 ), 'The first ticket was claimed once.' );
		swh_set_ticket_status( 5, 'Closed' );
		$this->assertSame( array( 2, 3 ), $this->version_writes( 5 ), 'A later write bumps again.' );
	}

	public function test_a_database_error_while_claiming_is_reported_per_ticket_and_writes_nothing(): void {
		$this->ticket( 5 );
		$GLOBALS['wpdb']->fails = true;
		$prev_log               = ini_set( 'error_log', '/dev/null' );

		$data = $this->run_bulk( 'priority', array( 'priority' => 'High' ), array( 5 ) );

		ini_set( 'error_log', (string) $prev_log );
		$this->assertSame( array(), $data['succeeded'] );
		$this->assertSame( 'server_error', $data['conflicts'][0]['error'] );
		$this->assertSame(
			'The ticket could not be updated because of a database error. Try again.',
			$data['conflicts'][0]['message']
		);
		$this->assertSame( 'Low', $this->store->meta[5]['_ticket_priority'] );
	}

	public function test_status_token_maps_to_label_and_resolved_sets_timestamp(): void {
		$this->ticket( 6 );
		$this->run_bulk( 'status', array( 'status' => 'resolved' ), array( 6 ) );
		$this->assertSame( 'Resolved', $this->store->meta[6]['_ticket_status'] );
		$this->assertArrayHasKey( '_resolved_timestamp', $this->store->meta[6] );
		$this->assertSame( array( 2 ), $this->version_writes( 6 ) );
	}

	public function test_unknown_status_is_refused_per_ticket_and_nothing_stored(): void {
		$this->ticket( 7 );
		$this->ticket( 8 );
		$data = $this->run_bulk( 'status', array( 'status' => 'bogus' ), array( 7, 8 ) );

		$this->assertSame( array(), $data['succeeded'] );
		$this->assertCount( 2, $data['conflicts'] );
		$this->assertSame( 'invalid_value', $data['conflicts'][0]['error'] );
		$this->assertNotSame( '', $data['conflicts'][0]['message'] );
		$this->assertSame( 'Open', $this->store->meta[7]['_ticket_status'] );
		$this->assertSame( array(), $this->store->writes, 'A refused value claims no version and stores nothing.' );
		$this->assertSame( array(), $this->store->actions() );
	}

	public function test_removed_status_is_refused(): void {
		$this->ticket( 7 );
		$this->options->seed( 'swh_ticket_statuses', 'Open, Closed' );
		$data = $this->run_bulk( 'status', array( 'status' => 'in_progress' ), array( 7 ) );
		$this->assertSame( array(), $data['succeeded'] );
		$this->assertSame( 'Open', $this->store->meta[7]['_ticket_status'] );
	}

	public function test_missing_status_param_is_refused(): void {
		$this->ticket( 7 );
		$data = $this->run_bulk( 'status', array(), array( 7 ) );
		$this->assertSame( array(), $data['succeeded'] );
		$this->assertSame( array(), $this->store->writes, 'A refused value claims no version.' );
	}

	public function test_priority_is_stored_as_configured_label_with_one_bump(): void {
		$this->ticket( 9 );
		$data = $this->run_bulk( 'priority', array( 'priority' => 'high' ), array( 9 ) );
		$this->assertSame( array( 9 ), $data['succeeded'] );
		$this->assertSame( 'High', $this->store->meta[9]['_ticket_priority'] );
		$this->assertSame( array( 2 ), $this->version_writes( 9 ) );
	}

	public function test_unchanged_priority_is_still_one_claim(): void {
		$this->ticket( 9, 'Open', 'High' );
		$this->run_bulk( 'priority', array( 'priority' => 'High' ), array( 9 ) );
		$this->assertSame( array( 2 ), $this->version_writes( 9 ) );
	}

	public function test_unknown_priority_is_refused_and_not_stored(): void {
		$this->ticket( 9 );
		$data = $this->run_bulk( 'priority', array( 'priority' => 'Critical' ), array( 9 ) );
		$this->assertSame( array(), $data['succeeded'] );
		$this->assertSame( 'invalid_value', $data['conflicts'][0]['error'] );
		$this->assertSame( 'Low', $this->store->meta[9]['_ticket_priority'] );
		$this->assertSame( array(), $this->store->writes, 'A refused value claims no version and stores nothing.' );
	}

	public function test_a_refused_assignee_claims_no_version(): void {
		$this->ticket( 10 );
		$this->store->users[4] = array( 'subscriber' );
		$data                  = $this->run_bulk( 'assign', array( 'assignee' => 4 ), array( 10 ) );
		$this->assertSame( 'invalid_value', $data['conflicts'][0]['error'] );
		$this->assertSame( array(), $this->store->writes );
	}

	public function test_assign_fires_assigned_once_and_bumps_once(): void {
		$this->ticket( 10 );
		$this->store->users[3] = array( 'technician' );
		$data                  = $this->run_bulk( 'assign', array( 'assignee' => 3 ), array( 10 ) );
		$this->assertSame( array( 10 ), $data['succeeded'] );
		$this->assertSame( 3, $this->store->meta[10]['_ticket_assigned_to'] );
		$this->assertSame( array( array( 'swh_ticket_assigned', 10, 0, 3 ) ), $this->store->actions() );
		$this->assertSame( array( 2 ), $this->version_writes( 10 ) );

		// Same assignee again: no event; the version is claimed once more.
		$this->store->reset_recording();
		$this->store->meta[10]['_swh_version'] = 2;
		\SWH\Concurrency\TicketVersion::forget_claims();
		$this->run_bulk( 'assign', array( 'assignee' => 3 ), array( 10 ) );
		$this->assertSame( array(), $this->store->actions() );
		$this->assertSame( array( 3 ), $this->version_writes( 10 ) );
	}

	public function test_assign_to_non_staff_user_is_refused(): void {
		$this->ticket( 10 );
		$this->store->users[4] = array( 'subscriber' );
		$data                  = $this->run_bulk( 'assign', array( 'assignee' => 4 ), array( 10 ) );
		$this->assertSame( array(), $data['succeeded'] );
		$this->assertArrayNotHasKey( '_ticket_assigned_to', $this->store->meta[10] );
	}

	public function test_mixed_batch_reports_each_ticket(): void {
		$this->ticket( 11 );
		$this->ticket( 12, 'Closed' );
		$data = $this->run_bulk( 'status', array( 'status' => 'closed' ), array( 11, 12 ) );
		$this->assertSame( array( 11, 12 ), $data['succeeded'] );
		$this->assertSame( 'Closed', $this->store->meta[11]['_ticket_status'] );
	}

	/** @return array<string, array{string, string, string}> status list, token the client sends, expected label */
	public static function foreign_labels(): array {
		return array(
			'cyrillic'              => array( 'Открыт, В работе, Закрыт', 'открыт', 'Открыт' ),
			'cyrillic label itself' => array( 'Открыт, В работе, Закрыт', 'В работе', 'В работе' ),
			'cyrillic with space'   => array( 'Открыт, В работе, Закрыт', 'в_работе', 'В работе' ),
			'german'                => array( 'Offen, Überfällig, Erledigt', 'überfällig', 'Überfällig' ),
			'french'                => array( 'Ouvert, Élevée, Fermé', 'élevée', 'Élevée' ),
			'several separators'    => array( 'Open, In - Progress, Done', 'in_progress', 'In - Progress' ),
			'separator runs'        => array( 'Open, In Progress, Done', 'in -  _progress', 'In Progress' ),
		);
	}

	/** @dataProvider foreign_labels */
	public function test_bulk_status_matches_labels_with_non_ascii_capitals( string $list, string $sent, string $expected ): void {
		$this->options->seed( 'swh_ticket_statuses', $list );
		$this->ticket( 20, explode( ', ', $list )[0] );
		$data = $this->run_bulk( 'status', array( 'status' => $sent ), array( 20 ) );
		$this->assertSame( array( 20 ), $data['succeeded'], json_encode( $data ) );
		$this->assertSame( $expected, $this->store->meta[20]['_ticket_status'] );
	}

	/** @dataProvider foreign_labels */
	public function test_bulk_priority_matches_labels_with_non_ascii_capitals( string $list, string $sent, string $expected ): void {
		$this->options->seed( 'swh_ticket_priorities', $list );
		$this->ticket( 21, 'Open', 'zzz' );
		$data = $this->run_bulk( 'priority', array( 'priority' => $sent ), array( 21 ) );
		$this->assertSame( array( 21 ), $data['succeeded'], json_encode( $data ) );
		$this->assertSame( $expected, $this->store->meta[21]['_ticket_priority'] );
	}

	/** @dataProvider foreign_labels */
	public function test_drawer_save_goes_through_the_same_matching( string $list, string $sent, string $expected ): void {
		$this->options->seed( 'swh_ticket_statuses', $list );
		$this->ticket( 22, explode( ', ', $list )[0] );
		$result = swh_update_ticket_fields( 22, array( 'status' => $sent ) );
		$this->assertSame( array(), $result['errors'] );
		$this->assertSame( $expected, $this->store->meta[22]['_ticket_status'] );
	}

	public function test_an_exact_label_wins_even_when_two_labels_normalise_alike(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Open, On Hold, On-Hold' );
		$this->ticket( 23 );
		$this->run_bulk( 'status', array( 'status' => 'On-Hold' ), array( 23 ) );
		$this->assertSame( 'On-Hold', $this->store->meta[23]['_ticket_status'] );
	}

	public function test_an_ambiguous_token_matches_nothing(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Open, On Hold, On-Hold' );
		$this->ticket( 24 );
		$data = $this->run_bulk( 'status', array( 'status' => 'on_hold' ), array( 24 ) );
		$this->assertSame( array(), $data['succeeded'] );
		$this->assertSame( 'Open', $this->store->meta[24]['_ticket_status'] );
	}

	public function test_invalid_utf8_matches_nothing(): void {
		$this->options->seed( 'swh_ticket_statuses', 'Open, Closed' );
		$this->ticket( 25 );
		$data = $this->run_bulk( 'status', array( 'status' => "clos\xE9d" ), array( 25 ) );
		$this->assertSame( array(), $data['succeeded'] );
	}
}
