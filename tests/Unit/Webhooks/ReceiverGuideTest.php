<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\OptionStore;
use SWH\Tests\Support\SqliteWpdb;
use SWH\Webhooks\Payload;
use SWH\Webhooks\Subscriptions;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/OptionStore.php';
require_once dirname( __DIR__, 2 ) . '/Support/FakeWpdb.php';
require_once dirname( __DIR__, 2 ) . '/Support/SqliteWpdb.php';

/**
 * The receiver guide (#377) says what the code does. This test keeps two promises:
 * the three verify examples in the guide are the files in tests/webhook-examples/,
 * word for word, and every sample payload in the guide is what the real
 * {@see Payload} builder makes for the same data.
 *
 * When a sample is out of date, the failure message holds the new one to paste in.
 *
 * @covers \SWH\Webhooks\Payload
 */
final class ReceiverGuideTest extends TestCase {

	private const GUIDE = 'docs/developer/webhooks.md';

	/** @var array<int, array<string, mixed>> */
	private array $post_meta = array();

	/** @var array<int, array<string, mixed>> */
	private array $comment_meta = array();

	/** @var array<int, mixed> */
	private array $posts = array();

	/** @var array<int, mixed> */
	private array $comments = array();

	private SqliteWpdb $db;

	/** @var mixed */
	private $previous_wpdb;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';

		$this->db               = new SqliteWpdb( new OptionStore() );
		$this->db->comment_meta = fn() => $this->comment_meta;
		$this->previous_wpdb    = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']        = $this->db;

		WP_Mock::userFunction( 'get_post', array( 'return' => fn( $id = 0 ) => $this->posts[ $id ] ?? null ) );
		WP_Mock::userFunction( 'get_comment', array( 'return' => fn( $id = 0 ) => $this->comments[ $id ] ?? null ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $this->post_meta[ $id ][ $key ] ?? '' ) );
		// A ticket with no version row is seeded on first read.
		WP_Mock::userFunction( 'add_post_meta', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_comment_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $this->comment_meta[ $id ][ $key ] ?? '' ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => $fallback ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => fn( $id ) => 7 === $id ? (object) array( 'display_name' => 'Sam Rivera' ) : false ) );
		WP_Mock::userFunction( 'wp_get_post_terms', array( 'return' => fn() => array() ) );
		WP_Mock::userFunction( 'rest_url', array( 'return' => fn( string $path = '' ) => 'https://example.com/wp-json/' . ltrim( $path, '/' ) ) );
	}

	protected function tearDown(): void {
		if ( null === $this->previous_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->previous_wpdb;
		}
		WP_Mock::tearDown();
	}

	/**
	 * One invented ticket and two replies, so every sample is built from the same story.
	 * Dates are 2025-12-17 around 14:00 UTC.
	 *
	 * @param array<string, mixed> $meta Post meta to change.
	 */
	private function seed( array $meta = array() ): void {
		$this->posts     = array(
			42 => new \WP_Post(
				array(
					'ID'                => 42,
					'post_type'         => 'helpdesk_ticket',
					'post_title'        => 'Printer on floor 2 is offline',
					'post_date_gmt'     => '2025-12-17 14:00:00',
					'post_modified_gmt' => '2025-12-17 14:00:00',
				)
			),
		);
		$this->post_meta = array(
			42 => array_merge(
				array(
					'_ticket_status'     => 'Open',
					'_ticket_priority'   => 'Medium',
					'_ticket_name'       => 'Jordan Lee',
					'_ticket_email'      => 'jordan.lee@example.com',
					'_swh_last_activity_at' => 1765980000,
				),
				$meta
			),
		);

		$staff                          = new \WP_Comment(
			array(
				'comment_ID'           => 900,
				'comment_post_ID'      => 42,
				'comment_type'         => 'helpdesk_reply',
				'user_id'              => 7,
				'comment_author'       => 'Sam Rivera',
				'comment_author_email' => 'sam.rivera@example.com',
				'comment_content'      => 'I have restarted the print server. Can you try again?',
				'comment_date_gmt'     => '2025-12-17 14:20:00',
			)
		);
		$this->comments                 = array( 900 => $staff );
		$this->comment_meta[900]        = array();
	}

	/**
	 * The samples in the guide: event name => full request body.
	 *
	 * @return array<string, string>
	 */
	private function samples(): array {
		$out = array();

		$this->seed();
		$out['ticket.created'] = Payload::build( 'ticket.created', '0b8f2d1c-5e3a-4c7b-9a61-2f4d8e6b7c10', 1765980000, Payload::ticket_data( 42 ) );

		$this->seed( array( '_swh_last_activity_at' => 1765981200, '_ticket_first_response_at' => 1765981200 ) );
		$out['ticket.replied'] = Payload::build( 'ticket.replied', '3c9a7e52-1b04-4d86-a2f3-6e5d9c8b0a41', 1765981200, Payload::ticket_data( 42, 900 ) );

		$this->seed( array( '_ticket_status' => 'In Progress', '_swh_version' => 3, '_swh_last_activity_at' => 1765981300, '_ticket_first_response_at' => 1765981200 ) );
		$out['ticket.status_changed'] = Payload::build(
			'ticket.status_changed',
			'7d1e4b90-8a2c-4f35-b6d7-0c3a5e9f1b82',
			1765981300,
			Payload::ticket_data( 42 ),
			array( 'status' => array( 'from' => 'Open', 'to' => 'In Progress' ) )
		);

		$this->seed( array( '_ticket_assigned_to' => 7, '_swh_version' => 2, '_swh_last_activity_at' => 1765981260 ) );
		$out['ticket.assigned'] = Payload::build(
			'ticket.assigned',
			'a52f6c08-3d7e-4b19-8e40-9f1c2d3b4a65',
			1765981260,
			Payload::ticket_data( 42 ),
			array( 'assignee' => array( 'from' => null, 'to' => 7 ) )
		);

		$this->seed( array( '_ticket_status' => 'Closed', '_swh_version' => 6, '_swh_last_activity_at' => 1765990000, '_ticket_first_response_at' => 1765981200 ) );
		$out['ticket.closed'] = Payload::build( 'ticket.closed', 'e4b8a1d3-6c52-4f07-9d2e-1a7b3c5f8e96', 1765990000, Payload::ticket_data( 42 ) );

		$this->seed( array( '_ticket_status' => 'Open', '_swh_version' => 7, '_swh_last_activity_at' => 1765995000, '_ticket_first_response_at' => 1765981200 ) );
		$out['ticket.reopened'] = Payload::build( 'ticket.reopened', '1f6d3a7b-9e04-4c28-b5a1-8d2e7f4c0b53', 1765995000, Payload::ticket_data( 42 ) );

		$this->seed( array( '_ticket_sla_status' => 'breach', '_swh_version' => 2, '_swh_last_activity_at' => 1766008800 ) );
		$out['sla.breached'] = Payload::build( 'sla.breached', '58c2e9f4-0b7a-4d13-a6e8-3b5d1c7f9a24', 1766008800, Payload::ticket_data( 42 ) );

		$this->seed( array( '_ticket_status' => 'Closed', '_ticket_csat' => 5, '_swh_version' => 6, '_swh_last_activity_at' => 1765991000, '_ticket_first_response_at' => 1765981200 ) );
		$out['csat.submitted'] = Payload::build( 'csat.submitted', 'b9d4f1a6-2e83-4c70-8b5a-6f0e3d7c1a98', 1765991000, Payload::ticket_data( 42 ) );

		// The ping. Dispatcher::ping() builds this `data` itself, with these three keys.
		$out['ping'] = Payload::build(
			'ping',
			'c6e0b3d8-4f19-4a52-9c7d-2b8a5e1f3d07',
			1765980000,
			array(
				'site_url'       => 'https://helpdesk.example.com',
				'plugin_version' => '4.2.0',
				'message'        => 'Test delivery from Simple WP Helpdesk',
			)
		);

		return $out;
	}

	private function guide(): string {
		$text = file_get_contents( dirname( __DIR__, 3 ) . '/' . self::GUIDE );
		$this->assertIsString( $text, self::GUIDE . ' must exist.' );
		return $text;
	}

	/** The first fenced block after a marker comment, without its trailing newline. */
	private function block_after( string $guide, string $marker ): string {
		$found = preg_match( '/<!-- ' . preg_quote( $marker, '/' ) . ' -->\R```[a-z]*\R(.*?)\R```/s', $guide, $match );
		$this->assertSame( 1, $found, 'The guide has no fenced block after <!-- ' . $marker . ' -->.' );
		return $match[1];
	}

	public function test_sample_payloads_are_what_the_builder_makes(): void {
		$guide = $this->guide();

		$samples = $this->samples();
		$this->assertSame( array_merge( Subscriptions::EVENTS, array( 'ping' ) ), array_keys( $samples ), 'One sample per event, in the order of the catalog.' );
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR;
		foreach ( $samples as $event => $body ) {
			$shown = $this->block_after( $guide, 'sample:' . $event );
			// Strict: both are decoded to objects and written out again compactly, so a
			// different type ("1" for 1, "" for null), key order or spelling of a value fails.
			$this->assertSame(
				json_encode( json_decode( $body, false, 512, JSON_THROW_ON_ERROR ), $flags ),
				json_encode( json_decode( $shown, false, 512, JSON_THROW_ON_ERROR ), $flags ),
				'The sample for ' . $event . ' in the guide is out of date. It should be:' . "\n" . json_encode( json_decode( $body ), JSON_PRETTY_PRINT | $flags )
			);
		}
	}

	public function test_no_sample_contains_an_internal_note(): void {
		foreach ( $this->samples() as $event => $body ) {
			$this->assertStringNotContainsString( '"is_internal_note":true', $body, $event );
		}
	}

	/** @return array<string, array<int, string>> */
	public static function examples(): array {
		return array(
			'PHP verify'     => array( 'verify.php' ),
			'Node.js verify' => array( 'verify.mjs' ),
			'Python verify'  => array( 'verify.py' ),
			'PHP receiver'     => array( 'receive.php' ),
			'Node.js receiver' => array( 'receive.mjs' ),
			'Python receiver'  => array( 'receive.py' ),
		);
	}

	/**
	 * @dataProvider examples
	 * @param string $file File name in tests/webhook-examples/.
	 */
	public function test_guide_embeds_the_example_file_word_for_word( string $file ): void {
		$source = file_get_contents( dirname( __DIR__, 3 ) . '/tests/webhook-examples/' . $file );
		$this->assertIsString( $source );

		$this->assertSame( rtrim( $source, "\n" ), $this->block_after( $this->guide(), 'example:' . $file ), $file . ' in the guide differs from tests/webhook-examples/' . $file . '. Copy the file into the guide again.' );
	}
}
