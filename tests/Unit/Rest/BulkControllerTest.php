<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Rest;

use SWH\Rest\BulkController;
use SWH\Tests\Support\PlainTicketWrites;
use WP_Mock;
use WP_REST_Request;
use PHPUnit\Framework\TestCase;

require_once dirname( __DIR__, 2 ) . '/Support/PlainTicketWrites.php';

final class BulkControllerTest extends TestCase {
	use PlainTicketWrites;

	private ?\SWH\Tests\Support\MetaStore $store = null;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->use_plain_ticket_writes();
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';
	}
	protected function tearDown(): void {
		if ( null !== $this->store ) {
			$this->store->uninstall();
		}
		WP_Mock::tearDown(); }

	public function test_register_route_registers_post_bulk_action(): void {
		WP_Mock::userFunction(
			'register_rest_route',
			array(
				'args'  => array( 'swh/v1', '/bulk-action', WP_Mock\Functions::type( 'array' ) ),
				'times' => 1,
			)
		);
		( new BulkController() )->register_routes();
		$this->addToAssertionCount( 1 );
	}

	/**
	 * Real helpers on in-memory meta/options (the apply path now runs
	 * swh_update_ticket_fields()).
	 *
	 * @param int[] $ids Ticket ids to create.
	 */
	private function stack( array $ids, array $versions ): \SWH\Tests\Support\MetaStore {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		require_once SWH_PLUGIN_DIR . 'includes/ticket-update-fields.php';
		$options = new \SWH\Tests\Support\OptionStore();
		$options->install();
		$options->seed( 'swh_ticket_statuses', 'Open, In Progress, Resolved, Closed' );
		$options->seed( 'swh_resolved_status', 'Resolved' );
		$store = new \SWH\Tests\Support\MetaStore();
		$store->install();
		$this->store = $store;
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		foreach ( $ids as $i => $id ) {
			$store->posts[ $id ]                    = 'helpdesk_ticket';
			$store->meta[ $id ]['_ticket_status']   = 'Open';
			$store->meta[ $id ]['_swh_version']     = $versions[ $i ];
		}
		return $store;
	}

	public function test_bulk_action_applies_status_to_all_matching_versions(): void {
		$store = $this->stack( array( 10, 11, 12 ), array( 1, 2, 3 ) );

		$req = new WP_REST_Request( 'POST', '/swh/v1/bulk-action' );
		$req->set_param( 'action', 'status' );
		$req->set_param( 'params', array( 'status' => 'resolved' ) );
		$req->set_param( 'ticket_ids', array( 10, 11, 12 ) );
		$req->set_param( 'version_map', array( 10 => 1, 11 => 2, 12 => 3 ) );

		$response = ( new BulkController() )->bulk_action( $req );
		$data     = $response->get_data();

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( 10, 11, 12 ), $data['succeeded'] );
		$this->assertSame( array(), $data['conflicts'] );
		foreach ( array( 10, 11, 12 ) as $id ) {
			$this->assertSame( 'Resolved', $store->meta[ $id ]['_ticket_status'] );
		}
	}

	public function test_bulk_action_separates_conflicts(): void {
		$store = $this->stack( array( 10, 11, 12 ), array( 1, 99, 3 ) );

		$req = new WP_REST_Request( 'POST', '/swh/v1/bulk-action' );
		$req->set_param( 'action', 'status' );
		$req->set_param( 'params', array( 'status' => 'resolved' ) );
		$req->set_param( 'ticket_ids', array( 10, 11, 12 ) );
		$req->set_param( 'version_map', array( 10 => 1, 11 => 2, 12 => 3 ) );

		$response = ( new BulkController() )->bulk_action( $req );
		$data     = $response->get_data();

		$this->assertSame( array( 10, 12 ), $data['succeeded'] );
		$this->assertCount( 1, $data['conflicts'] );
		$this->assertSame( 11, $data['conflicts'][0]['id'] );
		$this->assertSame( 99, $data['conflicts'][0]['version_now'] );
		$this->assertSame( 'Open', $store->meta[11]['_ticket_status'], 'A conflicting ticket is not changed.' );
	}

	public function test_bulk_action_rejects_over_200_tickets(): void {
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );

		$req = new WP_REST_Request( 'POST', '/swh/v1/bulk-action' );
		$req->set_param( 'action', 'status' );
		$req->set_param( 'params', array( 'status' => 'resolved' ) );
		$req->set_param( 'ticket_ids', range( 1, 201 ) );
		$req->set_param( 'version_map', array_combine( range( 1, 201 ), array_fill( 0, 201, 1 ) ) );

		$response = ( new BulkController() )->bulk_action( $req );
		$this->assertSame( 400, $response->get_status() );
		$this->assertSame( 'too_many_tickets', $response->get_data()['error'] );
	}
}
