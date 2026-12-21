<?php
/**
 * The drawer's Assignee list: administrators plus users with the `technician` role.
 *
 * The controller once asked for a role named `swh_technician`, which does not exist,
 * so the list held administrators only and a ticket assigned to a technician showed
 * no name.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Rest;

use PHPUnit\Framework\TestCase;
use SWH\Rest\TechniciansController;
use WP_Mock;

final class TechniciansControllerTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	public function test_index_asks_for_the_technician_role_the_installer_creates(): void {
		$captured = null;
		WP_Mock::userFunction( 'get_users', array( 'return' => function ( array $args ) use ( &$captured ) {
			$captured = $args;
			return array();
		} ) );

		( new TechniciansController() )->index( new \WP_REST_Request( 'GET', '/swh/v1/technicians' ) );

		$this->assertIsArray( $captured );
		$this->assertSame( array( 'administrator', 'technician' ), $captured['role__in'] );
		$this->assertStringNotContainsString( 'swh_technician', (string) json_encode( $captured ) );
	}

	public function test_index_returns_id_and_name_for_each_user(): void {
		WP_Mock::userFunction( 'get_users', array( 'return' => array(
			new \WP_User( array( 'ID' => 1, 'display_name' => 'Ada Admin' ) ),
			new \WP_User( array( 'ID' => 7, 'display_name' => 'Tom Technician' ) ),
		) ) );

		$response = ( new TechniciansController() )->index( new \WP_REST_Request( 'GET', '/swh/v1/technicians' ) );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame(
			array(
				'users' => array(
					array( 'id' => 1, 'name' => 'Ada Admin' ),
					array( 'id' => 7, 'name' => 'Tom Technician' ),
				),
			),
			$response->get_data()
		);
	}

	public function test_a_row_that_is_not_a_wp_user_is_skipped(): void {
		$user               = new \WP_User();
		$user->ID           = 3;
		$user->display_name = 'Real User';
		WP_Mock::userFunction( 'get_users', array( 'return' => array( $user, new \stdClass() ) ) );

		$response = ( new TechniciansController() )->index( new \WP_REST_Request( 'GET', '/swh/v1/technicians' ) );

		$this->assertSame(
			array( 'users' => array( array( 'id' => 3, 'name' => 'Real User' ) ) ),
			$response->get_data()
		);
	}
}
