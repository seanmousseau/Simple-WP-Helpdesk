<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\OptionStore;
use SWH\Tests\Support\SqliteWpdb;
use SWH\Webhooks\Payload;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/OptionStore.php';
require_once dirname( __DIR__, 2 ) . '/Support/FakeWpdb.php';
require_once dirname( __DIR__, 2 ) . '/Support/SqliteWpdb.php';

/**
 * Event body and ticket data (#372).
 *
 * @covers \SWH\Webhooks\Payload
 */
final class PayloadTest extends TestCase {

	private const DELIVERY = '6f1c2b9e-3a4d-4e5f-8a7b-9c0d1e2f3a4b';

	/** @var array<int, array<string, mixed>> */
	private array $post_meta = array();

	/** @var array<int, array<string, mixed>> */
	private array $comment_meta = array();

	private SqliteWpdb $db;

	/** @var mixed */
	private $previous_wpdb;

	/** @var array<int, mixed> Posts by ID. */
	private array $posts = array();

	/** @var array<int, mixed> Comments by ID. */
	private array $comments = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketVersion.php';

		$this->post_meta    = array(
			42 => array(
				'_ticket_status' => 'Open',
				'_ticket_email'  => 'c@example.com',
			),
		);
		$this->comment_meta = array();

		$this->db               = new SqliteWpdb( new OptionStore() );
		$this->db->comment_meta = fn() => $this->comment_meta;
		$this->previous_wpdb    = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']        = $this->db;
		$this->posts            = array(
			42 => new \WP_Post(
				array(
					'ID'         => 42,
					'post_type'  => 'helpdesk_ticket',
					'post_title' => 'Subject',
				)
			),
		);
		$this->comments         = array();

		// Like core, get_post( 0 ) and get_post( -1 ) fall back to the current post, here a ticket.
		WP_Mock::userFunction( 'get_post', array( 'return' => fn( $id = 0 ) => $id > 0 ? ( $this->posts[ $id ] ?? null ) : $this->posts[42] ) );
		WP_Mock::userFunction( 'get_comment', array( 'return' => fn( $id = 0 ) => $this->comments[ $id ] ?? null ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $this->post_meta[ $id ][ $key ] ?? '' ) );
		// A ticket with no version row is seeded on first read.
		WP_Mock::userFunction( 'add_post_meta', array( 'return' => false ) );
		WP_Mock::userFunction( 'get_comment_meta', array( 'return' => fn( $id, $key = '', $single = false ) => $this->comment_meta[ $id ][ $key ] ?? '' ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => $fallback ) );
		WP_Mock::userFunction( 'get_userdata', array( 'return' => fn( $id ) => false ) );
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

	private function add_comment( int $id, int $ticket, string $type = 'helpdesk_reply', string $internal = '' ): void {
		$comment                   = new \WP_Comment();
		$comment->comment_ID       = (string) $id;
		$comment->comment_post_ID  = (string) $ticket;
		$comment->comment_type     = $type;
		$comment->comment_content  = 'Hello';
		$this->comments[ $id ]     = $comment;
		$this->comment_meta[ $id ] = '' === $internal ? array() : array( '_is_internal_note' => $internal );
	}

	// ---- build() -----------------------------------------------------------

	public function test_body_round_trips_html_quotes_backslashes_and_emoji(): void {
		$text = '<b>"C:\\tmp"</b> 🎉';

		$body = Payload::build( 'ticket.replied', self::DELIVERY, 100, array( 'reply' => array( 'body' => $text ) ) );

		$decoded = json_decode( $body, true, 512, JSON_THROW_ON_ERROR );
		$this->assertSame( $text, $decoded['data']['reply']['body'] );
		$this->assertStringContainsString( '🎉', $body, 'JSON_UNESCAPED_UNICODE: emoji is sent as UTF-8, not as \u escapes.' );
		$this->assertStringNotContainsString( '\\/', $body, 'JSON_UNESCAPED_SLASHES' );
	}

	public function test_body_keys_are_in_order_and_changes_is_omitted_when_empty(): void {
		$body = Payload::build( 'ticket.created', self::DELIVERY, 1700000000, array( 'id' => 42 ) );

		$this->assertSame( array( 'version', 'event', 'delivery_id', 'timestamp', 'data' ), array_keys( json_decode( $body, true ) ) );
		$this->assertSame(
			'{"version":"1","event":"ticket.created","delivery_id":"' . self::DELIVERY . '","timestamp":1700000000,"data":{"id":42}}',
			$body
		);

		$with = Payload::build(
			'ticket.status_changed',
			self::DELIVERY,
			1,
			array( 'id' => 42 ),
			array(
				'status' => array(
					'from' => 'Open',
					'to'   => 'Closed',
				),
			)
		);
		$this->assertSame( array( 'version', 'event', 'delivery_id', 'timestamp', 'data', 'changes' ), array_keys( json_decode( $with, true ) ) );
	}

	public function test_body_is_deterministic(): void {
		$data = array(
			'b' => array(
				'x' => 1.5,
				'y' => null,
			),
			'a' => '<é>',
		);

		$this->assertSame(
			Payload::build( 'ticket.created', self::DELIVERY, 5, $data ),
			Payload::build( 'ticket.created', self::DELIVERY, 5, $data )
		);
	}

	public function test_body_timestamp_is_the_event_time(): void {
		$body = json_decode( Payload::build( 'ticket.created', self::DELIVERY, 1234567, array() ), true );

		$this->assertSame( 1234567, $body['timestamp'] );
	}

	public function test_empty_data_is_an_object_not_a_list(): void {
		$this->assertStringContainsString( '"data":{}', Payload::build( 'ping', self::DELIVERY, 1, array() ) );
	}

	public function test_ping_builds_though_it_is_not_a_subscribable_event(): void {
		$body = json_decode( Payload::build( 'ping', self::DELIVERY, 1, array( 'ok' => true ) ), true );

		$this->assertSame( 'ping', $body['event'] );
		$this->assertNotContains( 'ping', \SWH\Webhooks\Subscriptions::EVENTS );
	}

	public function test_unknown_event_and_bad_delivery_id_are_refused(): void {
		foreach ( array( array( 'ticket.deleted', self::DELIVERY ), array( '', self::DELIVERY ), array( 'ticket.created', 'nope' ), array( 'ticket.created', '' ) ) as $case ) {
			try {
				Payload::build( $case[0], $case[1], 1, array() );
				$this->fail( 'Expected an exception for ' . $case[0] . ' / ' . $case[1] );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertNotSame( '', $e->getMessage() );
			}
		}
	}

	public function test_encoding_failure_throws_instead_of_returning_false(): void {
		$this->expectException( \JsonException::class );

		Payload::build( 'ticket.created', self::DELIVERY, 1, array( 'score' => INF ) );
	}

	public function test_invalid_utf8_is_substituted_not_fatal(): void {
		$body = Payload::build( 'ticket.created', self::DELIVERY, 1, array( 'subject' => "bad \xB1 byte" ) );

		$this->assertSame( "bad \u{FFFD} byte", json_decode( $body, true )['data']['subject'] );
	}

	public function test_body_matches_the_signature_fixture_byte_for_byte(): void {
		$f = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/webhook-signature.json' ), true );

		$body = Payload::build( 'ping', self::DELIVERY, 1765999990, array( 'note' => '<b>"C:\\tmp"</b> 🎉 café' ) );

		$this->assertSame( $f['body'], $body );
	}

	// ---- ticket_data() -----------------------------------------------------

	public function test_ticket_data_is_the_rest_ticket(): void {
		$data = Payload::ticket_data( 42 );

		$this->assertSame( 42, $data['id'] );
		$this->assertSame( 'Open', $data['status'] );
		$this->assertArrayNotHasKey( 'reply', $data );
		$this->assertSame( array_keys( \SWH\Rest\V1\Schemas\Ticket::from_post( $this->posts[42] ) ), array_keys( $data ) );
	}

	public function test_ticket_data_adds_the_reply_for_a_public_reply(): void {
		$this->add_comment( 900, 42 );

		$data = Payload::ticket_data( 42, 900 );

		$this->assertSame( 900, $data['reply']['id'] );
		$this->assertSame( 'Hello', $data['reply']['body'] );
		$this->assertFalse( $data['reply']['is_internal_note'] );
	}

	public function test_webhook_reply_payload_carries_the_rest_url(): void {
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		$base = sys_get_temp_dir() . '/swh-payload-' . bin2hex( random_bytes( 6 ) );
		mkdir( $base . '/swh-helpdesk', 0777, true );
		touch( $base . '/swh-helpdesk/a.txt' );
		touch( $base . '/library.txt' );
		WP_Mock::userFunction(
			'wp_get_upload_dir',
			array(
				'return' => array(
					'basedir' => $base,
					'baseurl' => 'https://example.com/wp-content/uploads',
				),
			)
		);
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $s ) => rtrim( (string) $s, '/' ) . '/' ) );
		$this->add_comment( 900, 42 );
		$this->comment_meta[900]['_attachments'] = array( 'https://example.com/wp-content/uploads/swh-helpdesk/a.txt', 'https://example.com/wp-content/uploads/library.txt' );

		$data = Payload::ticket_data( 42, 900 );

		unlink( $base . '/swh-helpdesk/a.txt' );
		unlink( $base . '/library.txt' );
		rmdir( $base . '/swh-helpdesk' );
		rmdir( $base );
		$this->assertSame( 'https://example.com/wp-json/swh/v1/tickets/42/replies/900/attachments/0', $data['reply']['attachments'][0]['url'] );
		$this->assertSame( 'https://example.com/wp-content/uploads/library.txt', $data['reply']['attachments'][1]['url'], 'A Media Library file has no route; its own address stays.' );
	}

	/** @return array<string, array<int, mixed>> */
	public static function internal_flags(): array {
		return array(
			'1'     => array( '1' ),
			'int 1' => array( 1 ),
			'true'  => array( true ),
			'yes'   => array( 'yes' ),
			'on'    => array( 'on' ),
			'2'     => array( '2' ),
		);
	}

	/** @dataProvider internal_flags
	 * @param mixed $flag Stored `_is_internal_note` value. */
	public function test_ticket_data_never_returns_an_internal_note( $flag ): void {
		$this->add_comment( 900, 42 );
		$this->comment_meta[900]['_is_internal_note'] = $flag;

		try {
			Payload::ticket_data( 42, 900 );
			$this->fail( 'An internal note was returned.' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertSame( 'internal_note', $e->getMessage() );
		}
	}

	public function test_a_reply_whose_internal_flag_cannot_be_read_is_refused(): void {
		$this->add_comment( 900, 42 );
		$this->db->fails = fn( $sql ) => str_contains( $sql, 'wp_commentmeta' );

		$this->expectException( \RuntimeException::class );
		$this->expectExceptionMessage( 'note_unreadable' );
		Payload::ticket_data( 42, 900 );
	}

	/** @return array<string, array<int, mixed>> */
	public static function public_flags(): array {
		return array(
			'missing'  => array( null ),
			'empty'    => array( '' ),
			'zero'     => array( '0' ),
			'int zero' => array( 0 ),
			'false'    => array( false ),
		);
	}

	/** @dataProvider public_flags
	 * @param mixed $flag Stored `_is_internal_note` value. */
	public function test_a_reply_without_the_internal_flag_is_returned( $flag ): void {
		$this->add_comment( 900, 42 );
		if ( null !== $flag ) {
			$this->comment_meta[900]['_is_internal_note'] = $flag;
		}

		$this->assertSame( 900, Payload::ticket_data( 42, 900 )['reply']['id'] );
	}

	public function test_ticket_data_rejects_a_bad_ticket(): void {
		$this->posts[43] = new \WP_Post(
			array(
				'ID'        => 43,
				'post_type' => 'post',
			)
		);

		foreach ( array( 0, -1, 999, 43 ) as $id ) {
			try {
				Payload::ticket_data( $id );
				$this->fail( "Ticket id $id accepted" );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertSame( 'invalid_ticket', $e->getMessage() );
			}
		}
	}

	public function test_ticket_data_rejects_a_bad_comment(): void {
		$this->add_comment( 901, 42, 'comment' );
		$this->add_comment( 902, 99 );
		$this->posts[99] = new \WP_Post(
			array(
				'ID'        => 99,
				'post_type' => 'helpdesk_ticket',
			)
		);

		foreach ( array(
			'missing'      => 777,
			'wrong type'   => 901,
			'other ticket' => 902,
			'negative'     => -4,
		) as $why => $comment_id ) {
			try {
				Payload::ticket_data( 42, $comment_id );
				$this->fail( "Comment accepted: $why" );
			} catch ( \InvalidArgumentException $e ) {
				$this->assertSame( 'invalid_reply', $e->getMessage(), $why );
			}
		}
	}

	public function test_exceptions_carry_no_ticket_or_reply_content(): void {
		$this->add_comment( 900, 42, 'helpdesk_reply', '1' );
		$this->comments[900]->comment_content = 'SECRET-NOTE-TEXT c@example.com';

		try {
			Payload::ticket_data( 42, 900 );
			$this->fail( 'expected exception' );
		} catch ( \InvalidArgumentException $e ) {
			$this->assertStringNotContainsString( 'SECRET', $e->getMessage() );
			$this->assertStringNotContainsString( 'example.com', $e->getMessage() );
		}
	}
}
