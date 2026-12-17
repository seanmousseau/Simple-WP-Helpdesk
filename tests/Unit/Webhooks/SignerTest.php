<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Webhooks\Signer;

/**
 * Request signing and headers (#372). The fixture's signature was produced by
 * `openssl dgst -sha256 -hmac`, not by the code under test; see the `_comment`
 * field in tests/fixtures/webhook-signature.json.
 *
 * @covers \SWH\Webhooks\Signer
 */
final class SignerTest extends TestCase {

	private const SUB      = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
	private const DELIVERY = '6f1c2b9e-3a4d-4e5f-8a7b-9c0d1e2f3a4b';

	/** @return array{secret: string, timestamp: int, body: string, signature: string} */
	private function fixture(): array {
		$data = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/fixtures/webhook-signature.json' ), true );
		$this->assertIsArray( $data );
		return $data;
	}

	public function test_signature_matches_fixture(): void {
		$f = $this->fixture();

		$this->assertSame( $f['signature'], Signer::signature( $f['body'], $f['secret'], $f['timestamp'] ) );
	}

	public function test_signature_covers_timestamp_body_and_secret(): void {
		$f    = $this->fixture();
		$base = Signer::signature( $f['body'], $f['secret'], $f['timestamp'] );

		$this->assertNotSame( $base, Signer::signature( $f['body'], $f['secret'], $f['timestamp'] + 1 ), 'timestamp' );
		$this->assertNotSame( $base, Signer::signature( $f['body'] . ' ', $f['secret'], $f['timestamp'] ), 'body' );
		$this->assertNotSame( $base, Signer::signature( $f['body'], $f['secret'] . 'x', $f['timestamp'] ), 'secret' );
		$this->assertMatchesRegularExpression( '/^sha256=[0-9a-f]{64}$/', $base );
	}

	public function test_empty_secret_is_refused_without_echoing_it(): void {
		$this->expectException( \InvalidArgumentException::class );
		$this->expectExceptionMessage( 'invalid_secret' );

		Signer::signature( '{}', '', 1 );
	}

	public function test_headers_match_spec(): void {
		$f       = $this->fixture();
		$headers = Signer::headers( 'ticket.created', self::DELIVERY, self::SUB, $f['body'], $f['secret'], $f['timestamp'] );

		$this->assertSame(
			array(
				'Content-Type'          => 'application/json',
				'User-Agent'            => 'Simple-WP-Helpdesk/' . SWH_VERSION,
				'X-SWH-Event'           => 'ticket.created',
				'X-SWH-Delivery-ID'     => self::DELIVERY,
				'X-SWH-Subscription-ID' => self::SUB,
				'X-SWH-Timestamp'       => (string) $f['timestamp'],
				'X-SWH-Signature'       => $f['signature'],
			),
			$headers
		);
	}

	public function test_headers_sign_the_header_timestamp_not_the_event_time(): void {
		$f = $this->fixture();
		// The body's own timestamp (1765999990) differs from the signing time.
		$headers = Signer::headers( 'ping', self::DELIVERY, self::SUB, $f['body'], $f['secret'], $f['timestamp'] );

		$this->assertSame( (string) $f['timestamp'], $headers['X-SWH-Timestamp'] );
		$this->assertNotSame( (string) 1765999990, $headers['X-SWH-Timestamp'] );
	}

	public function test_ping_can_be_signed_though_it_cannot_be_subscribed_to(): void {
		$headers = Signer::headers( 'ping', self::DELIVERY, self::SUB, '{}', 'swhs_' . str_repeat( 'a', 40 ), 5 );

		$this->assertSame( 'ping', $headers['X-SWH-Event'] );
	}

	/** @return array<string, array<int, string>> */
	public static function bad_header_values(): array {
		return array(
			'unknown event'          => array( 'ticket.deleted', self::DELIVERY, self::SUB ),
			'newline in event'       => array( "ping\r\nX-Evil: 1", self::DELIVERY, self::SUB ),
			'delivery not a uuid'    => array( 'ping', "abc\r\nX-Evil: 1", self::SUB ),
			'subscription not uuid'  => array( 'ping', self::DELIVERY, 'sub-1' ),
			'delivery id plus newline' => array( 'ping', self::DELIVERY . "\n", self::SUB ),
			'subscription id plus newline' => array( 'ping', self::DELIVERY, self::SUB . "\n" ),
		);
	}

	/** @dataProvider bad_header_values */
	public function test_headers_refuse_values_that_could_inject_a_header( string $event, string $delivery, string $sub ): void {
		$this->expectException( \InvalidArgumentException::class );

		Signer::headers( $event, $delivery, $sub, '{}', 'swhs_' . str_repeat( 'a', 40 ), 5 );
	}

	public function test_secret_parameters_are_marked_sensitive(): void {
		foreach ( array( 'signature', 'headers' ) as $method ) {
			$param = ( new \ReflectionMethod( Signer::class, $method ) )->getParameters();
			$found = array_values( array_filter( $param, fn( $p ) => 'secret' === $p->getName() ) );
			$this->assertCount( 1, $found );
			$names = array_map( fn( $a ) => $a->getName(), $found[0]->getAttributes() );
			if ( PHP_VERSION_ID >= 80200 ) {
				$this->assertContains( 'SensitiveParameter', $names, "$method() secret must not appear in stack traces." );
			}
			$source = (string) file_get_contents( SWH_PLUGIN_DIR . 'src/Webhooks/Signer.php' );
			$this->assertSame( 2, substr_count( $source, '#[\SensitiveParameter] string $secret' ) );
		}
	}
}
