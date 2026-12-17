<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Rest\V1;

use PHPUnit\Framework\TestCase;
use SWH\Rest\V1\Schemas\Ticket;
use SWH\Tests\Support\ReplyPathHarness;
use WP_Mock;

require_once dirname( __DIR__, 3 ) . '/Support/ReplyPathHarness.php';

/**
 * The public ticket payload reads real data: `sla.breached` mirrors the SLA cron's
 * `_ticket_sla_status`, `sla.due_at` is created time plus the breach threshold, and
 * `version` is the optimistic-lock counter (#565).
 */
final class TicketSchemaTest extends TestCase {
	use ReplyPathHarness;

	private const CREATED = '2026-05-22 10:00:00';

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->load_reply_path_files();
		WP_Mock::userFunction( 'rest_url', array( 'return' => fn( string $path = '' ) => 'https://example.com/wp-json/' . ltrim( $path, '/' ) ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** @param array<string,mixed> $meta */
	private function payload( array $meta = array() ): array {
		$this->fake_wordpress( array( 42 => $meta ) );
		$post = new \WP_Post( array( 'ID' => 42, 'post_type' => 'helpdesk_ticket', 'post_title' => 'S', 'post_date_gmt' => self::CREATED ) );
		return Ticket::from_post( $post );
	}

	/** @return array<string, array<int, mixed>> */
	public static function sla_statuses(): array {
		return array(
			'breach'   => array( 'breach', true ),
			'warn'     => array( 'warn', false ),
			'empty'    => array( '', false ),
			'not set'  => array( null, false ),
			'unrelated' => array( 'ok', false ),
		);
	}

	/** @dataProvider sla_statuses */
	public function test_breached_reads_sla_status_meta( ?string $status, bool $expected ): void {
		$meta = null === $status ? array() : array( '_ticket_sla_status' => $status );
		// The old, never-written key must not decide the flag.
		$meta['_ticket_sla_breached_at'] = 'breach' === $status ? '' : '1700000000';

		$this->assertSame( $expected, $this->payload( $meta )['sla']['breached'] );
	}

	public function test_due_at_is_created_plus_breach_hours(): void {
		$this->fake_wordpress( array() );
		$this->options['swh_sla_breach_hours'] = 8;
		$post                                  = new \WP_Post( array( 'ID' => 42, 'post_type' => 'helpdesk_ticket', 'post_date_gmt' => self::CREATED ) );
		$this->post_meta[42]                   = array();

		$data = Ticket::from_post( $post );

		$this->assertSame( strtotime( self::CREATED . ' UTC' ) + 28800, $data['sla']['due_at'] );
		$this->assertSame( $data['created_at'] + 28800, $data['sla']['due_at'] );
	}

	public function test_due_at_defaults_to_the_cron_default_of_8_hours(): void {
		$data = $this->payload();

		$this->assertSame( $data['created_at'] + 8 * 3600, $data['sla']['due_at'], 'Same default as swh_process_sla_check().' );
	}

	public function test_due_at_follows_the_configured_hours(): void {
		$this->fake_wordpress( array( 42 => array() ) );
		$this->options['swh_sla_breach_hours'] = '2';
		$post                                  = new \WP_Post( array( 'ID' => 42, 'post_type' => 'helpdesk_ticket', 'post_date_gmt' => self::CREATED ) );

		$data = Ticket::from_post( $post );

		$this->assertSame( $data['created_at'] + 7200, $data['sla']['due_at'] );
	}

	public function test_due_at_is_null_when_breach_tracking_off(): void {
		foreach ( array( 0, '0', -3 ) as $off ) {
			$this->fake_wordpress( array( 42 => array() ) );
			$this->options['swh_sla_breach_hours'] = $off;
			$post                                  = new \WP_Post( array( 'ID' => 42, 'post_type' => 'helpdesk_ticket', 'post_date_gmt' => self::CREATED ) );

			$this->assertNull( Ticket::from_post( $post )['sla']['due_at'], 'breach hours ' . var_export( $off, true ) );
		}
	}

	public function test_due_at_is_null_without_a_creation_time(): void {
		$this->fake_wordpress( array( 42 => array() ) );
		$post = new \WP_Post( array( 'ID' => 42, 'post_type' => 'helpdesk_ticket', 'post_date_gmt' => '' ) );

		$this->assertNull( Ticket::from_post( $post )['sla']['due_at'] );
	}

	public function test_version_is_exposed(): void {
		$this->assertSame( 7, $this->payload( array( '_swh_version' => 7 ) )['version'] );
		$this->assertSame( 1, $this->payload()['version'], 'A ticket never edited is version 1.' );
		$this->assertIsInt( $this->payload( array( '_swh_version' => '7' ) )['version'] );
	}

	public function test_version_is_in_the_documented_schema(): void {
		$props = Ticket::schema()['properties'];

		$this->assertArrayHasKey( 'version', $props );
		$this->assertSame( 'integer', $props['version']['type'] );
		$this->assertTrue( $props['version']['readonly'] );
		$this->assertEqualsCanonicalizing( array_keys( $props ), array_keys( $this->payload() ), 'from_post() returns exactly the schema keys.' );
	}
}
