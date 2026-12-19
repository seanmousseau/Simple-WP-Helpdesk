<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\WebhookHttpHarness;
use SWH\Webhooks\Transport;
use WP_Error;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/WebhookHttpHarness.php';
require_once SWH_PLUGIN_DIR . 'includes/helpers.php';

/**
 * Sending one webhook: pinning, request limits and outcomes (#374).
 *
 * @covers \SWH\Webhooks\Transport
 */
final class TransportTest extends TestCase {

	private const URL = 'https://93.184.216.34/';

	private WebhookHttpHarness $http;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->http      = WebhookHttpHarness::start();
		$this->http->dns = array(
			'hook.example'  => array( array( '93.184.216.34' ), array() ),
			'v6.example'    => array( false, array( array( 'ipv6' => '2606:4700::1111' ) ) ),
			'inner.example' => array( array( '10.0.0.1' ), array() ),
			'gone.example'  => array( false, false ),
		);
	}

	protected function tearDown(): void {
		WebhookHttpHarness::stop();
		WP_Mock::tearDown();
	}

	/** @return array{outcome: string, code: int, duration_ms: int, error: string} */
	private function send( string $url = self::URL ): array {
		return Transport::send( $url, '{"a":1}', array( 'X-Test' => 'yes' ) );
	}

	private function assert_result( string $outcome, int $code, string $error, array $result ): void {
		$this->assertSame( array( 'outcome', 'code', 'duration_ms', 'error' ), array_keys( $result ) );
		$this->assertSame( array( $outcome, $code, $error ), array( $result['outcome'], $result['code'], $result['error'] ) );
		$this->assertGreaterThanOrEqual( 0, $result['duration_ms'] );
	}

	private function assert_not_sent( string $error, array $result ): void {
		$this->assert_result( 'failed', 0, $error, $result );
		$this->assertSame( array(), $this->http->sent, 'nothing may reach the wire' );
		$this->assertSame( 0, $this->http->hook_count(), 'no hook may be left behind' );
	}

	public function test_blocked_url_never_calls_wp_remote_post(): void {
		$this->assert_not_sent( 'blocked_address', $this->send( 'https://10.0.0.1/' ) );
		$this->assert_not_sent( 'blocked_address', $this->send( 'https://inner.example/' ) );
		$this->assert_not_sent( 'https_required', $this->send( 'http://93.184.216.34/' ) );
		$this->assert_not_sent( 'invalid_url', $this->send( 'https://u:p@93.184.216.34/' ) );
		$this->assertSame( array(), $this->http->posts );
	}

	public function test_dns_failure_is_retried_and_never_calls_wp_remote_post(): void {
		$this->assert_result( 'retry', 0, 'dns_failure', $this->send( 'https://gone.example/' ) );
		$this->assertSame( array(), $this->http->posts );
	}

	public function test_sends_the_url_that_was_checked(): void {
		$this->assertSame( 'delivered', $this->send( 'HTTPS://HOOK.example.:443/in?x=1' )['outcome'] );
		$this->assertSame( 'https://hook.example/in?x=1', strtok( $this->http->posts[0]['url'], '#' ) );
		$this->assertSame( 'https://hook.example/in?x=1', $this->http->sent[0]['curl'][ CURLOPT_URL ] );
		$this->assertSame( array( 'hook.example', 'hook.example' ), $this->http->lookups, 'one A and one AAAA lookup' );
		$this->assertSame( '{"a":1}', $this->http->posts[0]['args']['body'] );
		$this->assertSame( array( 'X-Test' => 'yes' ), $this->http->posts[0]['args']['headers'] );
	}

	public function test_request_disables_redirects_and_caps_response(): void {
		$this->send();
		$args = $this->http->posts[0]['args'];
		$this->assertSame( 10, $args['timeout'] );
		$this->assertSame( 0, $args['redirection'] );
		$this->assertSame( 1048576, $args['limit_response_size'] );
		$this->assertTrue( $args['sslverify'] );
		$this->assertFalse( $this->http->sent[0]['curl'][ CURLOPT_FOLLOWLOCATION ] );
	}

	public function test_other_filters_cannot_relax_the_request(): void {
		$this->http->add(
			'http_request_args',
			static fn ( array $args ) => array_merge(
				$args,
				array(
					'method'              => 'GET',
					'timeout'             => 600,
					'redirection'         => 5,
					'_redirection'        => 5,
					'limit_response_size' => null,
					'sslverify'           => false,
					'sslcertificates'     => false,
					'blocking'            => false,
					'stream'              => true,
				)
			),
			PHP_INT_MAX
		);
		$this->http->add( 'https_ssl_verify', static fn () => false, PHP_INT_MAX );

		$this->assertSame( 'delivered', $this->send()['outcome'] );

		$sent = $this->http->sent[0];
		$this->assertSame( 'POST', $sent['args']['method'] );
		$this->assertSame( 10, $sent['args']['timeout'] );
		$this->assertSame( 0, $sent['args']['redirection'] );
		$this->assertSame( 0, $sent['args']['_redirection'] );
		$this->assertSame( 1048576, $sent['args']['limit_response_size'] );
		$this->assertTrue( $sent['args']['sslverify'] );
		$this->assertTrue( $sent['args']['blocking'] );
		$this->assertFalse( $sent['args']['stream'] );
		$this->assertSame( ABSPATH . 'wp-includes/certificates/ca-bundle.crt', $sent['verify'] );
	}

	public function test_a_custom_certificate_bundle_is_kept(): void {
		$this->http->add( 'https_ssl_verify', static fn () => '/etc/ssl/corporate.pem', 10 );
		$this->send();
		$this->assertSame( '/etc/ssl/corporate.pem', $this->http->sent[0]['verify'] );
	}

	/** @return array<string, array{0: string, 1: array<int, string>}> */
	public function pins(): array {
		return array(
			'name to IPv4'  => array( 'https://hook.example/', array( 'hook.example:443:93.184.216.34' ) ),
			'other port'    => array( 'https://hook.example:8443/', array( 'hook.example:8443:93.184.216.34' ) ),
			'name to IPv6'  => array( 'https://v6.example/', array( 'v6.example:443:[2606:4700::1111]' ) ),
			'IPv4 literal'  => array( self::URL, array( '93.184.216.34:443:93.184.216.34' ) ),
			// No lookup happens, and older cURL cannot parse an IPv6 host here.
			'IPv6 literal'  => array( 'https://[2606:4700::1111]/', array() ),
		);
	}

	/**
	 * @dataProvider pins
	 * @param array<int, string> $pin Expected CURLOPT_RESOLVE value.
	 */
	public function test_connection_is_pinned_to_the_checked_address( string $url, array $pin ): void {
		$this->assertSame( 'delivered', $this->send( $url )['outcome'] );
		$this->assertCount( 1, $this->http->sent );
		$this->assertSame( $pin, $this->http->sent[0]['curl'][ CURLOPT_RESOLVE ] ?? array() );
		// '' also stops cURL from using a proxy named in the environment, which would do its own DNS lookup.
		$this->assertSame( '', $this->http->sent[0]['curl'][ CURLOPT_PROXY ] );
	}

	public function test_pin_leaves_other_requests_alone(): void {
		$nested = function ( $value ) {
			static $done = false;
			if ( ! $done ) {
				$done = true;
				$this->http->request( 'https://api.example/', array( 'redirection' => 3, 'sslverify' => false ) );
			}
			return $value;
		};
		$this->http->add( 'http_request_args', $nested, 1 );
		$this->http->response = function ( WebhookHttpHarness $http ) {
			if ( 2 === count( $http->sent ) ) {
				$http->request( self::URL, array( 'redirection' => 4 ) ); // Same URL, after ours was sent.
			}
			return array( 'response' => array( 'code' => 200 ) );
		};

		$this->assertSame( 'delivered', $this->send()['outcome'] );

		$this->assertSame( array( 'https://api.example/', self::URL, self::URL ), array_map( static fn ( $sent ) => strtok( $sent['url'], '#' ), $this->http->sent ) );
		$this->assertSame( array( 'redirection' => 3, 'sslverify' => false ), $this->http->sent[0]['args'] );
		$this->assertSame( array(), $this->http->sent[0]['curl'] );
		$this->assertFalse( $this->http->sent[0]['verify'] );
		$this->assertNotSame( array(), $this->http->sent[1]['curl'] );
		$this->assertSame( array( 'redirection' => 4 ), $this->http->sent[2]['args'] );
		$this->assertSame( array(), $this->http->sent[2]['curl'] );
	}

	/** @return array<string, array{0: callable( WebhookHttpHarness ): void}> */
	public function unpinnable(): array {
		return array(
			'no curl_init'            => array( static fn ( $h ) => $h->missing_functions = array( 'curl_init' ) ),
			'no curl_exec'            => array( static fn ( $h ) => $h->missing_functions = array( 'curl_exec' ) ),
			'no curl_setopt'          => array( static fn ( $h ) => $h->missing_functions = array( 'curl_setopt' ) ),
			'no SSL'                  => array( static fn ( $h ) => $h->curl_version['features'] = 0 ),
			'cURL without RESOLVE'    => array( static fn ( $h ) => $h->curl_version['version_number'] = 0x071502 ),
			'WP uses fsockopen (6.2)' => array( static fn () => \WpOrg\Requests\Requests::$transport[ serialize( array( 'ssl' => true ) ) ] = 'WpOrg\Requests\Transport\Fsockopen' ),
			'WP has no transport'     => array( static fn () => \WpOrg\Requests\Requests::$transport[ serialize( array( 'ssl' => true ) ) ] = '' ),
			'RESOLVE refused'         => array( static fn ( $h ) => $h->refused_options = array( CURLOPT_RESOLVE ) ),
			'PROXY refused'           => array( static fn ( $h ) => $h->refused_options = array( CURLOPT_PROXY ) ),
			'WRITEFUNCTION refused'   => array( static fn ( $h ) => $h->refused_options = array( CURLOPT_WRITEFUNCTION ) ),
			'VERIFYPEER refused'      => array( static fn ( $h ) => $h->refused_options = array( CURLOPT_SSL_VERIFYPEER ) ),
		);
	}

	/**
	 * @dataProvider unpinnable
	 * @param callable( WebhookHttpHarness ): void $arrange Setup.
	 */
	public function test_request_is_not_sent_without_a_pin( callable $arrange ): void {
		$arrange( $this->http );
		$result = $this->send();
		$this->assert_result( 'failed', 0, 'pin_unavailable', $result );
		$this->assertSame( array(), $this->http->sent );
	}

	public function test_known_curl_transports_are_accepted(): void {
		foreach ( array( 'WpOrg\Requests\Transport\Curl', 'Requests_Transport_cURL' ) as $class ) {
			\WpOrg\Requests\Requests::$transport[ serialize( array( 'ssl' => true ) ) ] = $class;
			$this->assertSame( 'delivered', $this->send()['outcome'], $class );
		}
	}

	public function test_old_curl_cannot_pin_a_name_to_ipv6(): void {
		$this->http->curl_version['version_number'] = 0x0738ff;
		$this->assert_not_sent( 'pin_unavailable', $this->send( 'https://v6.example/' ) );
		$this->assertSame( 'delivered', $this->send( 'https://hook.example/' )['outcome'] );
		$this->http->curl_version['version_number'] = 0x073900;
		$this->assertSame( 'delivered', $this->send( 'https://v6.example/' )['outcome'] );
	}

	public function test_followed_redirect_is_stopped_before_it_is_sent(): void {
		// If something turns redirects back on inside Requests, the second trip
		// reports the original URL and args, so only the trip count gives it away.
		$this->http->response = static function ( WebhookHttpHarness $http ) {
			try {
				$http->exchange( $http->sent[0]['url'], $http->sent[0]['args'] );
			} catch ( \WpOrg\Requests\Exception $e ) {
				return new WP_Error( 'http_request_failed', $e->getMessage() );
			}
			return array( 'response' => array( 'code' => 200 ) );
		};
		$this->assert_result( 'failed', 0, 'redirect_refused', $this->send() );
		$this->assertCount( 1, $this->http->sent );
	}

	public function test_rebuilt_args_cannot_shake_off_the_pin(): void {
		$this->http->add( 'http_request_args', static fn () => array( 'method' => 'POST', 'redirection' => 5 ), 10 );
		$this->assertSame( 'delivered', $this->send()['outcome'] );
		$this->assertSame( array( '93.184.216.34:443:93.184.216.34' ), $this->http->sent[0]['curl'][ CURLOPT_RESOLVE ] );
		$this->assertSame( 0, $this->http->sent[0]['args']['redirection'] );
	}

	public function test_refusal_of_a_copy_does_not_hide_the_real_result(): void {
		// A plugin repeats our request after it was answered, when cURL is no longer the transport.
		$copy                 = null;
		$this->http->response = static function ( WebhookHttpHarness $http ) use ( &$copy ) {
			$http->response = array( 'response' => array( 'code' => 200 ) ); // Answers the copy, if it is wrongly sent.
			\WpOrg\Requests\Requests::$transport[ serialize( array( 'ssl' => true ) ) ] = 'WpOrg\Requests\Transport\Fsockopen';
			$copy = $http->request( $http->sent[0]['url'], $http->sent[0]['args'] );
			return array( 'response' => array( 'code' => 200 ) );
		};
		$this->assert_result( 'delivered', 200, '', $this->send() );
		$this->assertInstanceOf( WP_Error::class, $copy );
		$this->assertCount( 1, $this->http->sent );
	}

	/** @return array<string, array{0: string}> */
	public function other_request_moments(): array {
		return array(
			'before ours is prepared' => array( 'http_request_args' ),
			'before ours is sent'     => array( 'pre_http_request' ),
			'while ours is pinned'    => array( 'http_api_curl' ),
		);
	}

	/** @dataProvider other_request_moments */
	public function test_another_request_to_the_same_url_is_left_alone( string $hook ): void {
		$args   = array( 'method' => 'GET', 'redirection' => 3, 'sslverify' => false );
		$done   = false;
		$answer = null;
		$nested = function ( $value ) use ( &$done, &$answer, $args ) {
			if ( ! $done ) {
				$done   = true;
				$answer = $this->http->request( self::URL, $args );
			}
			return $value;
		};
		$this->http->add( $hook, $nested, 1 );

		$this->assert_result( 'delivered', 200, '', $this->send() );

		$this->assertIsArray( $answer, 'the other request was answered' );
		$this->assertCount( 2, $this->http->sent );
		$this->assertSame( $args, $this->http->sent[0]['args'] );
		$this->assertFalse( $this->http->sent[0]['verify'] );
		$this->assertArrayNotHasKey( CURLOPT_RESOLVE, $this->http->sent[0]['curl'] );
		$this->assertArrayHasKey( CURLOPT_RESOLVE, $this->http->sent[1]['curl'] );
	}

	public function test_earlier_curl_options_are_put_back(): void {
		$this->http->add(
			'http_api_curl',
			function ( $handle ) {
				foreach ( array(
					CURLOPT_URL              => 'https://10.0.0.1/',
					CURLOPT_PORT             => 8443,
					CURLOPT_CONNECT_TO       => array( '::10.0.0.1:' ),
					CURLOPT_UNIX_SOCKET_PATH => '/run/docker.sock',
					CURLOPT_PROXY            => 'http://10.0.0.1',
					CURLOPT_PRE_PROXY        => 'socks5://10.0.0.1',
					CURLOPT_FOLLOWLOCATION   => true,
					CURLOPT_SSL_VERIFYPEER   => false,
					CURLOPT_SSL_VERIFYHOST   => 0,
				) as $option => $value ) {
					$this->http->curl_setopt( $option, $value );
				}
				return $handle;
			},
			10
		);
		$this->send();
		$curl = $this->http->sent[0]['curl'];
		$this->assertSame( self::URL, $curl[ CURLOPT_URL ] );
		$this->assertSame( 0, $curl[ CURLOPT_PORT ] );
		$this->assertSame( array(), $curl[ CURLOPT_CONNECT_TO ] );
		$this->assertNull( $curl[ CURLOPT_UNIX_SOCKET_PATH ] );
		$this->assertSame( '', $curl[ CURLOPT_PROXY ] );
		$this->assertSame( '', $curl[ CURLOPT_PRE_PROXY ] );
		$this->assertFalse( $curl[ CURLOPT_FOLLOWLOCATION ] );
		$this->assertTrue( $curl[ CURLOPT_SSL_VERIFYPEER ] );
		$this->assertSame( 2, $curl[ CURLOPT_SSL_VERIFYHOST ] );
	}

	/** @return array<string, array{0: string}> Options that PHP only defines for a newer libcurl than can_pin() needs. */
	public function newer_curl_options(): array {
		return array(
			'libcurl below 7.40' => array( 'CURLOPT_UNIX_SOCKET_PATH' ),
			'libcurl below 7.49' => array( 'CURLOPT_CONNECT_TO' ),
			'libcurl below 7.52' => array( 'CURLOPT_PRE_PROXY' ),
		);
	}

	/** @dataProvider newer_curl_options */
	public function test_option_unknown_to_an_older_libcurl_is_not_used( string $name ): void {
		$this->http->missing_constants = array( $name );
		$this->assertSame( 'delivered', $this->send()['outcome'] );
		$this->assertArrayNotHasKey( constant( $name ), $this->http->sent[0]['curl'] );
		$this->assertArrayHasKey( CURLOPT_RESOLVE, $this->http->sent[0]['curl'] );
	}

	public function test_only_the_unix_socket_option_may_be_refused(): void {
		$this->send();
		$this->assertArrayHasKey( CURLOPT_UNIX_SOCKET_PATH, $this->http->sent[0]['curl'] );
		foreach ( array_keys( $this->http->sent[0]['curl'] ) as $option ) {
			$this->http->refused_options = array( $option );
			$this->assertSame(
				CURLOPT_UNIX_SOCKET_PATH === $option ? '' : 'pin_unavailable',
				$this->send()['error'],
				"option {$option} refused"
			);
		}
	}

	public function test_receiver_gets_no_referer(): void {
		// WordPress before 6.2 sets it to the URL it was given, which carries our mark.
		$this->http->add(
			'http_api_curl',
			function ( $handle, $args, $url ) {
				$this->http->curl_setopt( CURLOPT_REFERER, $url );
				return $handle;
			},
			1,
			3
		);
		$this->send();
		$this->assertSame( '', $this->http->sent[0]['curl'][ CURLOPT_REFERER ] );
		// cURL leaves out a header that is passed with a blank value.
		$this->assertSame( array( 'X-Test' => 'yes', 'Referer' => '' ), $this->http->sent[0]['args']['headers'] );
	}

	public function test_a_lower_case_referer_header_from_a_filter_is_removed(): void {
		$this->http->add( 'http_request_args', static function ( $args ) {
			$args['headers']['referer'] = 'https://elsewhere.example/';
			$args['headers']['REFERER'] = 'https://elsewhere.example/';
			return $args;
		}, 20 );

		$this->send();

		$this->assertSame( array( 'X-Test' => 'yes', 'Referer' => '' ), $this->http->sent[0]['args']['headers'] );
	}

	public function test_response_body_is_never_kept_or_decoded(): void {
		// Requests decodes whatever it keeps, with no size limit (gzip, deflate and compress).
		$this->http->wire_body = (string) gzencode( (string) gzencode( str_repeat( "\0", 100000 ) ) );
		$this->send();
		$this->assertSame( '', $this->http->sent[0]['kept'] );
		$curl = $this->http->sent[0]['curl'];
		$this->assertArrayHasKey( CURLOPT_ENCODING, $curl );
		$this->assertNull( $curl[ CURLOPT_ENCODING ], 'cURL neither asks for compression nor decodes it' );
	}

	public function test_oversized_response_headers_stop_the_transfer(): void {
		$this->send();
		$curl = $this->http->sent[0]['curl'];
		$this->assertFalse( $curl[ CURLOPT_NOPROGRESS ] );
		$this->http->header_size = 262144;
		$this->assertSame( 0, $curl[ CURLOPT_PROGRESSFUNCTION ]( curl_init(), 0, 0, 0, 0 ) );
		$this->http->header_size = 262145;
		$this->assertSame( 1, $curl[ CURLOPT_PROGRESSFUNCTION ]( curl_init(), 0, 0, 0, 0 ) );
	}

	public function test_short_circuit_by_another_plugin_is_respected(): void {
		$this->http->add( 'pre_http_request', static fn () => new WP_Error( 'blocked', 'No outbound HTTP' ), 10 );
		$this->assert_result( 'retry', 0, 'transport_error', $this->send() );
		$this->assertSame( array(), $this->http->sent );
	}

	public function test_gate_judges_only_our_own_unanswered_request(): void {
		\WpOrg\Requests\Requests::$transport[ serialize( array( 'ssl' => true ) ) ] = 'WpOrg\Requests\Transport\Fsockopen';

		$other = null;
		$this->http->add(
			'pre_http_request',
			function ( $pre, $args, $url ) use ( &$other ) {
				if ( null === $other ) {
					$other = false;
					$other = $this->http->request( self::URL, array( 'method' => 'GET' ) );
				}
				// Another plugin answers our request, so no transport is needed.
				return false === strpos( $url, '#' ) ? $pre : array( 'response' => array( 'code' => 202 ) );
			},
			10,
			3
		);

		$this->assert_result( 'delivered', 202, '', $this->send() );
		$this->assertIsArray( $other, 'a request that is not ours may use fsockopen' );
		$this->assertCount( 1, $this->http->sent );
	}

	public function test_proxy_keeps_the_address_check_and_still_needs_curl(): void {
		\WP_HTTP_Proxy::$applies = true;
		$this->assertSame( 'delivered', $this->send( 'https://hook.example/' )['outcome'] );
		$this->assertSame( 0, $this->http->posts[0]['args']['redirection'] );

		$this->assertSame( 'blocked_address', $this->send( 'https://inner.example/' )['error'] );
		$this->assertSame( 'blocked_address', $this->send( 'https://10.0.0.1/' )['error'] );

		$this->http->missing_functions = array( 'curl_init' );
		$this->assertSame( 'pin_unavailable', $this->send( 'https://hook.example/' )['error'] );
		$this->assertCount( 1, $this->http->posts );
	}

	public function test_proxy_setting_is_kept_when_the_proxy_applies(): void {
		\WP_HTTP_Proxy::$applies = true;
		$this->send( 'https://hook.example/' );
		$this->assertArrayNotHasKey( CURLOPT_PROXY, $this->http->sent[0]['curl'] );
		$this->assertArrayNotHasKey( CURLOPT_PRE_PROXY, $this->http->sent[0]['curl'] );
	}

	public function test_redirect_response_is_failed(): void {
		foreach ( array( 301, 302, 307, 308 ) as $code ) {
			$this->http->response = array( 'response' => array( 'code' => $code ) );
			$this->assert_result( 'failed', $code, "http_{$code}", $this->send() );
		}
	}

	/** @return array<string, array{0: mixed, 1: string, 2: int, 3: string}> */
	public function outcomes(): array {
		$http = static fn ( $code ) => array( 'response' => array( 'code' => $code ) );
		return array(
			'199'        => array( $http( 199 ), 'failed', 199, 'http_199' ),
			'200'        => array( $http( 200 ), 'delivered', 200, '' ),
			'204'        => array( $http( 204 ), 'delivered', 204, '' ),
			'299'        => array( $http( 299 ), 'delivered', 299, '' ),
			'300'        => array( $http( 300 ), 'failed', 300, 'http_300' ),
			'400'        => array( $http( 400 ), 'failed', 400, 'http_400' ),
			'410'        => array( $http( 410 ), 'failed', 410, 'http_410' ),
			'428'        => array( $http( 428 ), 'failed', 428, 'http_428' ),
			'429'        => array( $http( 429 ), 'retry', 429, 'http_429' ),
			'430'        => array( $http( 430 ), 'failed', 430, 'http_430' ),
			'499'        => array( $http( 499 ), 'failed', 499, 'http_499' ),
			'500'        => array( $http( 500 ), 'retry', 500, 'http_500' ),
			'599'        => array( $http( 599 ), 'retry', 599, 'http_599' ),
			'600'        => array( $http( 600 ), 'failed', 600, 'http_600' ),
			'no code'    => array( array( 'response' => array() ), 'failed', 0, 'http_0' ),
			'empty'      => array( array(), 'failed', 0, 'http_0' ),
			'WP_Error'   => array( new WP_Error( 'http_request_failed', 'Something broke' ), 'retry', 0, 'transport_error' ),
			'cURL error' => array( new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ), 'retry', 0, 'curl_error_28' ),
		);
	}

	/**
	 * @dataProvider outcomes
	 * @param mixed $response What the HTTP API returns.
	 */
	public function test_outcome_classification( $response, string $outcome, int $code, string $error ): void {
		$this->http->response = $response;
		$this->assert_result( $outcome, $code, $error, $this->send() );
	}

	public function test_result_never_contains_path_or_query(): void {
		$this->http->response = new WP_Error( 'https://hook.example/s3cret', 'User has blocked requests through HTTP to the URL: https://hook.example/s3cret?k=s3cret.' );
		foreach ( array( 'https://hook.example/s3cret?k=s3cret', 'https://10.0.0.1/s3cret', 'http://hook.example/s3cret' ) as $url ) {
			$this->assertStringNotContainsString( 's3cret', (string) json_encode( $this->send( $url ) ) );
		}
	}

	public function test_hooks_are_removed_after_success_and_error(): void {
		$this->http->response = function ( WebhookHttpHarness $http ) {
			$this->assertGreaterThan( 0, $http->hook_count() );
			return new WP_Error( 'http_request_failed', 'x' );
		};
		$this->send();
		$this->assertSame( 0, $this->http->hook_count() );
		$this->http->response = array( 'response' => array( 'code' => 200 ) );
		$this->send();
		$this->assertSame( 0, $this->http->hook_count() );
	}

	public function test_pin_action_is_removed_after_exception(): void {
		$attached             = 0;
		$this->http->response = static function ( WebhookHttpHarness $http ) use ( &$attached ) {
			$attached = $http->hook_count();
			throw new \RuntimeException( 'boom' );
		};
		try {
			$this->send();
			$this->fail( 'exception was swallowed' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertGreaterThan( 0, $attached );
		$this->assertSame( 0, $this->http->hook_count() );
	}
}
