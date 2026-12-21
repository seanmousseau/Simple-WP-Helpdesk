<?php
/**
 * The three versioned writers (V1 PATCH, drawer PATCH, bulk) commit the version claim and the field write together.
 *
 * Another connection reads the committed state while the write is open: it must not see the new version with
 * the old field. A write that throws leaves the version and the field as they were, and the ticket stays writable.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Rest;

use SWH\Concurrency\TicketTransaction;
use SWH\Concurrency\TicketVersion;
use SWH\Rest\BulkController;
use SWH\Rest\TicketController;
use SWH\Rest\V1\TicketsController;
use SWH\Tests\Integration\Support\DbTestCase;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group db
 */
class VersionedWritersTest extends DbTestCase {

	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		foreach ( array( $wpdb->postmeta, $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy ) as $table ) {
			$this->skip_unless_innodb( $table );
		}
		delete_transient( TicketTransaction::TRANSIENT );
		TicketTransaction::use_probe( null );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		update_option( 'swh_ticket_priorities', 'Low, Medium, High' ); // The writes below need a priority on the configured list.
	}

	public function tear_down(): void {
		delete_transient( TicketTransaction::TRANSIENT );
		parent::tear_down();
	}

	private function ticket(): int {
		$id = $this->track_post(
			self::factory()->post->create(
				array(
					'post_type'  => 'helpdesk_ticket',
					'post_title' => 'CLAUDE-TEST- versioned writer',
				)
			)
		);
		update_post_meta( $id, '_ticket_status', 'Open' );
		update_post_meta( $id, '_ticket_priority', 'Medium' );
		TicketVersion::forget_claims();
		return $id;
	}

	/** What another connection sees: the committed version and priority. @return array{0:string,1:string} */
	private function committed( int $id ): array {
		global $wpdb;
		$other = $this->connection( 'reader' );
		$one   = static function ( $result ): string {
			return $result instanceof \mysqli_result && ( $row = $result->fetch_row() ) ? (string) $row[0] : '';
		};
		$ver   = $other->query( sprintf( "SELECT meta_value FROM `%s` WHERE post_id = %d AND meta_key = '%s' ORDER BY meta_id LIMIT 1", $wpdb->postmeta, $id, TicketVersion::META_KEY ) );
		$prio  = $other->query( sprintf( "SELECT meta_value FROM `%s` WHERE post_id = %d AND meta_key = '_ticket_priority' ORDER BY meta_id LIMIT 1", $wpdb->postmeta, $id ) );
		return array( $one( $ver ), $one( $prio ) );
	}

	/** Records what another connection sees when the priority is written (the write is open then). @param array<int,array{0:string,1:string}> $seen */
	private function watch_priority_write( int $id, array &$seen ): void {
		add_action(
			'updated_post_meta',
			function ( $meta_id, $post_id, $key ) use ( $id, &$seen ): void {
				if ( $id === (int) $post_id && '_ticket_priority' === $key ) {
					$seen[] = $this->committed( $id );
				}
			},
			10,
			3
		);
	}

	/** Makes the priority write throw. */
	private function fail_priority_write( int $id ): void {
		add_action(
			'update_post_meta',
			static function ( $meta_id, $post_id, $key ) use ( $id ): void {
				if ( $id === (int) $post_id && '_ticket_priority' === $key ) {
					throw new \LogicException( 'CLAUDE-TEST- write failed' );
				}
			},
			10,
			3
		);
	}

	private function v1_patch( int $id, string $priority ) {
		$req = new \WP_REST_Request( 'PATCH', '/swh/v1/tickets/' . $id );
		$req->set_param( 'id', $id );
		$req->set_param( 'expected_version', 1 );
		$req->set_param( 'priority', $priority );
		return ( new TicketsController() )->update_item( $req );
	}

	private function drawer_patch( int $id, string $priority ): \WP_REST_Response {
		$req = new \WP_REST_Request( 'PATCH', '/swh-admin/v1/tickets/' . $id );
		$req->set_param( 'id', $id );
		$req->set_param( 'expected_version', 1 );
		$req->set_param( 'patch', array( 'priority' => $priority ) );
		return ( new TicketController() )->update_item( $req );
	}

	private function bulk_priority( int $id, string $priority ): \WP_REST_Response {
		$req = new \WP_REST_Request( 'POST', '/swh/v1/bulk-action' );
		$req->set_param( 'action', 'priority' );
		$req->set_param( 'params', array( 'priority' => $priority ) );
		$req->set_param( 'ticket_ids', array( $id ) );
		$req->set_param( 'version_map', array( $id => 1 ) );
		return ( new BulkController() )->bulk_action( $req );
	}

	public function test_a_won_v1_patch_commits_the_claim_and_the_fields_together(): void {
		$id   = $this->ticket();
		$seen = array();
		$this->watch_priority_write( $id, $seen );

		$response = $this->v1_patch( $id, 'High' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( array( '1', 'Medium' ) ), $seen, 'Before the COMMIT another connection saw neither the claim nor the field.' );
		$this->assertSame( array( '2', 'High' ), $this->committed( $id ) );
		$this->assertFalse( TicketVersion::claimed( $id ) );
	}

	public function test_a_v1_patch_whose_write_throws_leaves_the_version_unchanged(): void {
		$id = $this->ticket();
		$this->fail_priority_write( $id );
		$prev_log = ini_set( 'error_log', '/dev/null' );

		$err = $this->v1_patch( $id, 'High' );

		ini_set( 'error_log', (string) $prev_log );
		$this->assertInstanceOf( \WP_Error::class, $err );
		$this->assertSame( 500, $err->get_error_data()['status'] );
		$this->assertSame( array( '1', 'Medium' ), $this->committed( $id ) );
		$this->assertSame( 'Medium', get_post_meta( $id, '_ticket_priority', true ) );
		$this->assertFalse( TicketVersion::claimed( $id ) );
	}

	public function test_a_won_drawer_patch_commits_the_claim_and_the_fields_together(): void {
		$id   = $this->ticket();
		$seen = array();
		$this->watch_priority_write( $id, $seen );

		$response = $this->drawer_patch( $id, 'High' );

		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( array( '1', 'Medium' ) ), $seen );
		$this->assertSame( array( '2', 'High' ), $this->committed( $id ) );
		$this->assertSame( 2, $response->get_data()['version'], 'The response is read after the COMMIT.' );
		$this->assertFalse( TicketVersion::claimed( $id ) );
	}

	public function test_a_drawer_patch_whose_write_throws_is_a_500_and_leaves_the_version_unchanged(): void {
		$id = $this->ticket();
		$this->fail_priority_write( $id );
		$prev_log = ini_set( 'error_log', '/dev/null' );

		$response = $this->drawer_patch( $id, 'High' );

		ini_set( 'error_log', (string) $prev_log );
		$this->assertSame( 500, $response->get_status() );
		$this->assertSame( 'version_unavailable', $response->get_data()['error'] );
		$this->assertSame( array( '1', 'Medium' ), $this->committed( $id ) );
		$this->assertFalse( TicketVersion::claimed( $id ) );
	}

	public function test_a_won_bulk_write_commits_the_claim_and_the_fields_together(): void {
		$id   = $this->ticket();
		$seen = array();
		$this->watch_priority_write( $id, $seen );

		$data = $this->bulk_priority( $id, 'High' )->get_data();

		$this->assertSame( array( $id ), $data['succeeded'] );
		$this->assertSame( array( array( '1', 'Medium' ) ), $seen );
		$this->assertSame( array( '2', 'High' ), $this->committed( $id ) );
		$this->assertFalse( TicketVersion::claimed( $id ) );
	}

	public function test_a_bulk_write_that_throws_is_a_server_error_for_that_ticket_and_leaves_the_version_unchanged(): void {
		$id = $this->ticket();
		$this->fail_priority_write( $id );
		$prev_log = ini_set( 'error_log', '/dev/null' );

		$data = $this->bulk_priority( $id, 'High' )->get_data();

		ini_set( 'error_log', (string) $prev_log );
		$this->assertSame( array(), $data['succeeded'] );
		$this->assertSame( 'server_error', $data['conflicts'][0]['error'] );
		$this->assertSame(
			'The ticket could not be updated because of a database error. Try again.',
			$data['conflicts'][0]['message']
		);
		$this->assertSame( array( '1', 'Medium' ), $this->committed( $id ) );
		$this->assertFalse( TicketVersion::claimed( $id ) );
	}
}
