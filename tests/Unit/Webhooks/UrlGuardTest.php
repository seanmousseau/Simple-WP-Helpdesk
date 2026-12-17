<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Webhooks;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\WebhookHttpHarness;
use SWH\Webhooks\UrlGuard;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/WebhookHttpHarness.php';
require_once SWH_PLUGIN_DIR . 'includes/helpers.php';

/**
 * SSRF rules for outbound webhook URLs (#374).
 *
 * @covers \SWH\Webhooks\UrlGuard
 */
final class UrlGuardTest extends TestCase {

	private WebhookHttpHarness $http;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->http = WebhookHttpHarness::start();
	}

	protected function tearDown(): void {
		WebhookHttpHarness::stop();
		WP_Mock::tearDown();
	}

	/**
	 * Check a URL whose host resolves to the given addresses.
	 *
	 * @param mixed $ips Resolver result.
	 * @return array{ok: bool, error: string, host: string, port: int, ip: string}
	 */
	private function check( string $url, $ips = array( '93.184.216.34' ) ): array {
		return UrlGuard::check( $url, static fn ( string $host ) => $ips );
	}

	private function assert_rejected( string $error, array $result, string $message = '' ): void {
		$this->assertFalse( $result['ok'], $message );
		$this->assertSame( $error, $result['error'], $message );
		$this->assertSame( '', $result['ip'], $message );
	}

	/** @return array<string, array{0: string}> */
	public function blocked_addresses(): array {
		return $this->keyed(
			array(
				// First and last address of each blocked IPv4 range.
				'0.0.0.0', '0.255.255.255',
				'10.0.0.0', '10.255.255.255',
				'100.64.0.0', '100.127.255.255',
				'127.0.0.0', '127.0.0.1', '127.255.255.255',
				'169.254.0.0', '169.254.169.254', '169.254.255.255',
				'172.16.0.0', '172.31.255.255',
				'192.0.0.0', '192.0.0.255',
				'192.0.2.0', '192.0.2.255',
				'192.168.0.0', '192.168.255.255',
				'198.18.0.0', '198.19.255.255',
				'198.51.100.0', '198.51.100.255',
				'203.0.113.0', '203.0.113.255',
				'224.0.0.0', '239.255.255.255',
				'240.0.0.0', '255.255.255.255',
				// IPv6: outside 2000::/3, including the addresses next to it.
				'::', '::1', 'fc00::1', 'fdff::1', 'fe80::1', 'ff02::1',
				'1fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff', '4000::',
				'::ffff:10.0.0.1', '::ffff:8.8.8.8', '::10.0.0.1', '64:ff9b::a00:1',
				// First and last address of each excluded IPv6 range.
				'2001::', '2001:0:ffff:ffff:ffff:ffff:ffff:ffff',
				'2001:db8::', '2001:db8::1', '2001:db8:ffff:ffff:ffff:ffff:ffff:ffff',
				'2002::', '2002:a00:1::1', '2002:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
			)
		);
	}

	/** @return array<string, array{0: string}> Addresses just outside each blocked range. */
	public function allowed_addresses(): array {
		return $this->keyed(
			array(
				'1.0.0.0', '9.255.255.255', '11.0.0.0',
				'100.63.255.255', '100.128.0.0',
				'126.255.255.255', '128.0.0.0',
				'169.253.255.255', '169.255.0.0',
				'172.15.255.255', '172.32.0.0',
				'191.255.255.255', '192.0.1.0', '192.0.1.255', '192.0.3.0',
				'192.167.255.255', '192.169.0.0',
				'198.17.255.255', '198.20.0.0',
				'198.51.99.255', '198.51.101.0',
				'203.0.112.255', '203.0.114.0',
				'223.255.255.255',
				'2000::', '2000:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
				'2001:1::', '2001:db7:ffff:ffff:ffff:ffff:ffff:ffff', '2001:db9::',
				'2001:ffff:ffff:ffff:ffff:ffff:ffff:ffff', '2003::',
				'3fff:ffff:ffff:ffff:ffff:ffff:ffff:ffff',
			)
		);
	}

	/** @dataProvider blocked_addresses */
	public function test_blocked_address_is_rejected( string $ip ): void {
		$this->assert_rejected( 'blocked_address', $this->check( 'https://hook.example/', array( $ip ) ), 'from DNS' );
		$this->assert_rejected( 'blocked_address', $this->check( $this->literal_url( $ip ) ), 'as a literal' );
	}

	/** @dataProvider allowed_addresses */
	public function test_address_next_to_a_blocked_range_is_accepted( string $ip ): void {
		$this->assertSame( $ip, $this->check( 'https://hook.example/', array( $ip ) )['ip'], 'from DNS' );
		$this->assertSame( $ip, $this->check( $this->literal_url( $ip ) )['ip'], 'as a literal' );
	}

	/** @return array<string, array{0: string, 1: string}> */
	public function unusual_hosts(): array {
		$cases = array(
			'https://localhost./'                  => 'blocked_address',
			'https://LOCALHOST/'                   => 'blocked_address',
			'https://[::1]/'                       => 'blocked_address',
			'https://[::ffff:10.0.0.1]/'           => 'blocked_address',
			'https://[0:0:0:0:0:ffff:a00:1]/'      => 'blocked_address',
			'https://127.0.0.1./'                  => 'blocked_address',
			// Numeric forms that inet_aton() reads as 127.0.0.1.
			'https://2130706433/'                  => 'blocked_address',
			'https://0177.0.0.1/'                  => 'blocked_address',
			'https://0x7f.1/'                      => 'blocked_address',
			'https://0x7f000001/'                  => 'blocked_address',
			'https://127.1/'                       => 'blocked_address',
			'https://127.0.0.0x1/'                 => 'blocked_address',
			'https://1.2.3.256/'                   => 'blocked_address',
			'https://hook.example.1/'              => 'blocked_address',
			// Parser confusion.
			'https://hook.example\\@10.0.0.1/'     => 'invalid_url',
			'https://hook.example\\.evil.test/'    => 'invalid_url',
			'https://hook.example/a\\b'            => 'invalid_url',
			'https://hook.example#@10.0.0.1/'      => 'invalid_url',
			'https://hook.example/#fragment'       => 'invalid_url',
			'https://hook.example/a b'             => 'invalid_url',
			' https://hook.example/'               => 'invalid_url',
			"https://hook.example/\n"              => 'invalid_url',
			"https://hook.example\t/"              => 'invalid_url',
			"https://hook.example\0.evil.test/"    => 'invalid_url',
			'https://127%2e0%2e0%2e1/'             => 'invalid_url',
			'https://%6c%6f%63%61lhost/'           => 'invalid_url',
			"https://\u{FF11}\u{FF12}\u{FF17}.0.0.1/" => 'invalid_url',
			"https://loc\u{24D0}lhost/"            => 'invalid_url',
			"https://127\u{3002}0.0.1/"            => 'invalid_url',
			'https://[fe80::1%25eth0]/'            => 'invalid_url',
			'https://[fe80::1%eth0]/'              => 'invalid_url',
			'https://[::1/'                        => 'invalid_url',
			'https://::1/'                         => 'invalid_url',
			'https://[10.0.0.1]/'                  => 'invalid_url',
			'https://[::1].hook.example/'          => 'invalid_url',
			'https://hook.example../'              => 'invalid_url',
			'https://.hook.example/'               => 'invalid_url',
			'https://hook..example/'               => 'invalid_url',
			'https://./'                           => 'invalid_url',
			'https://-hook.example/'               => 'invalid_url',
			'https:///hook.example/'               => 'invalid_url',
			'https://'                             => 'invalid_url',
			'https:hook.example/'                  => 'invalid_url',
			'//hook.example/'                      => 'invalid_url',
			'ftp://hook.example/'                  => 'invalid_url',
			'file:///etc/passwd'                   => 'invalid_url',
			'gopher://hook.example/'               => 'invalid_url',
			''                                     => 'invalid_url',
			'https://hook.example:/'               => 'invalid_url',
			'https://hook.example:0/'              => 'invalid_url',
			'https://hook.example:65536/'          => 'invalid_url',
			'https://hook.example:99999999999999/' => 'invalid_url',
			'https://hook.example:443:80/'         => 'invalid_url',
			'https://hook.example:+80/'            => 'invalid_url',
		);
		$out   = array();
		foreach ( $cases as $url => $error ) {
			$out[ (string) json_encode( $url ) ] = array( $url, $error );
		}
		return $out;
	}

	/** @dataProvider unusual_hosts */
	public function test_unusual_hosts_are_rejected( string $url, string $error ): void {
		// Anything that is wrongly treated as a name resolves to a public address,
		// so only the rule under test can reject it.
		$resolver = static fn ( string $host ) => 'localhost' === $host ? array( '127.0.0.1' ) : array( '93.184.216.34' );
		$this->assert_rejected( $error, UrlGuard::check( $url, $resolver ) );
	}

	public function test_overlong_host_is_rejected(): void {
		$label = str_repeat( 'a', 63 );
		$this->assertTrue( $this->check( "https://{$label}.example/" )['ok'] );
		$this->assert_rejected( 'invalid_url', $this->check( "https://{$label}a.example/" ) );
		$this->assert_rejected( 'invalid_url', $this->check( "https://{$label}.{$label}.{$label}.{$label}/" ) );
	}

	public function test_mixed_public_and_private_dns_is_rejected(): void {
		$this->assert_rejected( 'blocked_address', $this->check( 'https://hook.example/', array( '93.184.216.34', '10.0.0.1' ) ) );
		$this->assert_rejected( 'blocked_address', $this->check( 'https://hook.example/', array( '10.0.0.1', '93.184.216.34' ) ) );
		$this->assert_rejected( 'blocked_address', $this->check( 'https://hook.example/', array( '93.184.216.34', '::1' ) ) );
	}

	/** @return array<string, array{0: mixed, 1: string}> */
	public function odd_resolver_results(): array {
		return array(
			'nothing found'    => array( array(), 'dns_failure' ),
			'false'            => array( false, 'dns_failure' ),
			'null'             => array( null, 'dns_failure' ),
			'string'           => array( '93.184.216.34', 'dns_failure' ),
			'junk entry'       => array( array( '93.184.216.34', 'junk' ), 'blocked_address' ),
			'non-string entry' => array( array( '93.184.216.34', null ), 'blocked_address' ),
			'zone id'          => array( array( 'fe80::1%eth0' ), 'blocked_address' ),
			'octal quad'       => array( array( '010.0.0.1' ), 'blocked_address' ),
			'CIDR'             => array( array( '93.184.216.34/32' ), 'blocked_address' ),
		);
	}

	/**
	 * @dataProvider odd_resolver_results
	 * @param mixed $ips Resolver result.
	 */
	public function test_odd_resolver_result_is_rejected( $ips, string $error ): void {
		$this->assert_rejected( $error, $this->check( 'https://hook.example/', $ips ) );
	}

	public function test_http_is_rejected(): void {
		$this->assert_rejected( 'https_required', $this->check( 'http://hook.example/' ) );
		$this->assert_rejected( 'https_required', $this->check( 'http://localhost/', array( '127.0.0.1' ) ) );
	}

	public function test_url_with_credentials_is_rejected(): void {
		foreach ( array( 'user:pass@', 'user@', '@', ':@', 'a@b@' ) as $userinfo ) {
			$this->assert_rejected( 'invalid_url', $this->check( "https://{$userinfo}hook.example/" ), $userinfo );
		}
		$this->assertTrue( $this->check( 'https://hook.example/@name?to=a@b.test' )['ok'], '@ after the host is not a credential' );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_localhost_http_allowed_only_with_wp_debug(): void {
		$this->assert_rejected( 'https_required', $this->check( 'http://localhost/', array( '127.0.0.1' ) ) );
		$this->assert_rejected( 'https_required', $this->check( 'http://127.0.0.1/' ) );

		define( 'WP_DEBUG', true );

		$this->assertSame( '127.0.0.1', $this->check( 'http://localhost:8080/', array( '127.0.0.1' ) )['ip'] );
		$this->assertSame( '::1', $this->check( 'https://localhost/', array( '::1' ) )['ip'] );
		$this->assertSame( 80, $this->check( 'http://127.0.0.1/' )['port'] );

		// Debug mode opens those two hosts on loopback, and nothing else.
		$this->assert_rejected( 'blocked_address', $this->check( 'http://localhost/', array( '10.0.0.1' ) ) );
		$this->assert_rejected( 'blocked_address', $this->check( 'http://localhost/', array( '127.0.0.1', '10.0.0.1' ) ) );
		$this->assert_rejected( 'https_required', $this->check( 'http://127.0.0.2/' ) );
		$this->assert_rejected( 'https_required', $this->check( 'http://[::1]/' ) );
		$this->assert_rejected( 'https_required', $this->check( 'http://hook.example/' ) );
		$this->assert_rejected( 'blocked_address', $this->check( 'https://10.0.0.1/' ) );
		$this->assert_rejected( 'blocked_address', $this->check( 'https://a.localhost/', array( '127.0.0.1' ) ) );
		$this->assert_rejected( 'invalid_url', $this->check( 'http://user@localhost/', array( '127.0.0.1' ) ) );
	}

	/**
	 * @runInSeparateProcess
	 * @preserveGlobalState disabled
	 */
	public function test_wp_debug_false_does_not_open_localhost(): void {
		define( 'WP_DEBUG', false );
		$this->assert_rejected( 'https_required', $this->check( 'http://localhost/', array( '127.0.0.1' ) ) );
	}

	public function test_allowed_hosts_filter_is_exact_match(): void {
		WP_Mock::onFilter( 'swh_webhook_allowed_hosts' )->with( array() )->reply( array( 'hook.test', '10.1.2.3' ) );

		$result = $this->check( 'http://HOOK.test.:8080/in', array( '10.0.0.1' ) );
		$this->assertSame(
			array(
				'ok'    => true,
				'error' => '',
				'host'  => 'hook.test',
				'port'  => 8080,
				'ip'    => '10.0.0.1',
			),
			$result
		);
		$this->assertTrue( $this->check( 'http://10.1.2.3/' )['ok'] );

		foreach ( array( 'a.hook.test', 'hook.test.evil.example', 'xhook.test', 'hook' ) as $host ) {
			$this->assert_rejected( 'blocked_address', $this->check( "https://{$host}/", array( '10.0.0.1' ) ), $host );
			$this->assert_rejected( 'https_required', $this->check( "http://{$host}/" ), $host );
		}
		$this->assert_rejected( 'blocked_address', $this->check( 'https://10.1.2.4/' ) );
		$this->assert_rejected( 'invalid_url', $this->check( 'http://user@hook.test/' ) );
		$this->assert_rejected( 'dns_failure', $this->check( 'http://hook.test/', array() ) );
		$this->assert_rejected( 'blocked_address', $this->check( 'http://hook.test/', array( 'junk' ) ) );
	}

	/** @return array<string, array{0: string, 1: bool}> Entry, and whether it allows fd00::1. */
	public function ipv6_allowed_hosts(): array {
		return array(
			'canonical'         => array( 'fd00::1', true ),
			'long form'         => array( 'FD00:0::1', true ),
			'brackets'          => array( '[fd00:0::1]', true ),
			'neighbour'         => array( 'fd00::2', false ),
			'prefix'            => array( 'fd00::', false ),
			'CIDR'              => array( 'fd00::/8', false ),
			'zone ID'           => array( 'fd00::1%eth0', false ),
			'one bracket'       => array( '[fd00::1', false ),
			'with port'         => array( '[fd00::1]:443', false ),
			'double brackets'   => array( '[[fd00::1]]', false ),
		);
	}

	/** @dataProvider ipv6_allowed_hosts */
	public function test_allowed_ipv6_host_matches_in_any_spelling( string $entry, bool $matches ): void {
		WP_Mock::onFilter( 'swh_webhook_allowed_hosts' )->with( array() )->reply( array( $entry ) );
		$this->assertSame( $matches, $this->check( 'http://[fd00:0:0::1]/' )['ok'] );
		$this->assertFalse( $this->check( 'https://[fd00::3]/' )['ok'] );
	}

	public function test_allowed_ipv4_and_names_are_not_reinterpreted(): void {
		WP_Mock::onFilter( 'swh_webhook_allowed_hosts' )->with( array() )->reply( array( '[10.0.0.1]', '[hook.test]', '::ffff:10.0.0.1' ) );
		$this->assertFalse( $this->check( 'https://10.0.0.1/' )['ok'] );
		$this->assertFalse( $this->check( 'https://hook.test/', array( '10.0.0.1' ) )['ok'] );
		$this->assertTrue( $this->check( 'https://[::ffff:a00:1]/' )['ok'] );
	}

	/** @return array<string, array{0: mixed}> */
	public function bad_allowed_hosts(): array {
		return array(
			'string'         => array( 'hook.test' ),
			'null'           => array( null ),
			'true'           => array( true ),
			'mixed junk'     => array( array( true, 0, null, '', '*', '*.test', array( 'hook.test' ) ) ),
			'wildcard cidr'  => array( array( '10.0.0.0/8', '0.0.0.0/0' ) ),
		);
	}

	/**
	 * @dataProvider bad_allowed_hosts
	 * @param mixed $value Filter result.
	 */
	public function test_malformed_allowed_hosts_exempt_nothing( $value ): void {
		WP_Mock::onFilter( 'swh_webhook_allowed_hosts' )->with( array() )->reply( $value );
		$this->assert_rejected( 'blocked_address', $this->check( 'https://hook.test/', array( '10.0.0.1' ) ) );
	}

	public function test_public_address_returns_ip_and_port(): void {
		$this->assertSame(
			array(
				'ok'    => true,
				'error' => '',
				'host'  => 'hook.example',
				'port'  => 443,
				'ip'    => '93.184.216.34',
			),
			$this->check( 'HTTPS://Hook.Example./path?x=1', array( '2606:4700::1111', '93.184.216.34', '1.1.1.1' ) )
		);
		$this->assertSame( 8443, $this->check( 'https://hook.example:8443/' )['port'] );
		$this->assertSame( '2606:4700::1111', $this->check( 'https://hook.example/', array( '2606:4700:0::1111' ) )['ip'] );
		$this->assertSame( '2606:4700::1111', $this->check( 'https://[2606:4700:0::1111]/' )['host'] );
	}

	public function test_ip_literal_is_not_looked_up(): void {
		$resolver = function ( string $host ): array {
			$this->fail( "Looked up {$host}" );
		};
		$this->assertTrue( UrlGuard::check( 'https://93.184.216.34/', $resolver )['ok'] );
		$this->assertTrue( UrlGuard::check( 'https://[2606:4700::1111]/', $resolver )['ok'] );
	}

	public function test_default_resolver_checks_ipv4_and_ipv6(): void {
		$this->http->dns = array(
			'both.example'   => array( array( '93.184.216.34' ), array( array( 'ipv6' => '2606:4700::1111' ) ) ),
			'v6.example'     => array( false, array( array( 'ipv6' => '2606:4700::1111' ) ) ),
			'v4.example'     => array( array( '93.184.216.34' ), false ),
			'hidden.example' => array( array( '93.184.216.34' ), array( array( 'ipv6' => '::1' ) ) ),
			'odd.example'    => array( array( '93.184.216.34' ), array( array( 'type' => 'AAAA' ) ) ),
			'none.example'   => array( false, false ),
		);
		$this->assertSame( '93.184.216.34', UrlGuard::check( 'https://both.example/' )['ip'] );
		$this->assertSame( '2606:4700::1111', UrlGuard::check( 'https://v6.example/' )['ip'] );
		$this->assertSame( '93.184.216.34', UrlGuard::check( 'https://v4.example/' )['ip'] );
		$this->assert_rejected( 'blocked_address', UrlGuard::check( 'https://hidden.example/' ) );
		$this->assert_rejected( 'blocked_address', UrlGuard::check( 'https://odd.example/' ) );
		$this->assert_rejected( 'dns_failure', UrlGuard::check( 'https://none.example/' ) );
	}

	public function test_normalize_rebuilds_the_authority_that_was_checked(): void {
		$this->assertSame( 'https://hook.example/Path?Q=A@b', UrlGuard::normalize( 'HTTPS://HOOK.example.:443/Path?Q=A@b' ) );
		$this->assertSame( 'https://hook.example:80/', UrlGuard::normalize( 'https://hook.example:80' ) );
		$this->assertSame( 'https://hook.example/?x=1', UrlGuard::normalize( 'https://hook.example?x=1' ) );
		$this->assertSame( 'https://[2606:4700::1111]:8443/', UrlGuard::normalize( 'https://[2606:4700:0::1111]:8443/' ) );
		$this->assertSame( 'https://hook.example/%22%3C%3E%5E%60%7B%7C%7D/%41', UrlGuard::normalize( 'https://hook.example/"<>^`{|}/%41' ) );
		$this->assertSame( '', UrlGuard::normalize( 'https://user@hook.example/' ) );
	}

	public function test_result_never_contains_path_or_query(): void {
		foreach ( array( 'https://hook.example/s3cret?k=s3cret', 'http://hook.example/s3cret', 'https://u:s3cret@hook.example/', 'https://10.0.0.1/s3cret' ) as $url ) {
			$this->assertStringNotContainsString( 's3cret', (string) json_encode( $this->check( $url ) ) );
		}
	}

	private function literal_url( string $ip ): string {
		return false === strpos( $ip, ':' ) ? "https://{$ip}/" : "https://[{$ip}]/";
	}

	/**
	 * @param list<string> $values Values.
	 * @return array<string, array{0: string}>
	 */
	private function keyed( array $values ): array {
		return array_combine( $values, array_map( static fn ( $v ) => array( $v ), $values ) );
	}
}
