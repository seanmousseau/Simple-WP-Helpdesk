<?php
declare(strict_types=1);

namespace SWH\Webhooks;

/**
 * Decides whether an outbound webhook URL may be contacted.
 *
 * An administrator chooses the URL, so without this check a webhook could be
 * used to reach the site's private network (SSRF). Only HTTPS URLs whose every
 * address is public pass. Anything that cannot be decided is rejected.
 *
 * Checking alone does not stop DNS rebinding, where a name resolves differently
 * the second time. {@see Transport} connects to the address returned here.
 *
 * Functions are called unqualified and not imported, so that unit tests can
 * stand in for DNS from inside this namespace.
 *
 * @since 4.2.0
 */
final class UrlGuard {

	/** IPv4 ranges that are never contacted. */
	private const BLOCKED_IPV4 = array(
		'0.0.0.0/8',       // This network.
		'10.0.0.0/8',      // Private.
		'100.64.0.0/10',   // Carrier-grade NAT.
		'127.0.0.0/8',     // Loopback.
		'169.254.0.0/16',  // Link-local, including cloud metadata.
		'172.16.0.0/12',   // Private.
		'192.0.0.0/24',    // Protocol assignments.
		'192.0.2.0/24',    // Documentation.
		'192.168.0.0/16',  // Private.
		'198.18.0.0/15',   // Benchmarking.
		'198.51.100.0/24', // Documentation.
		'203.0.113.0/24',  // Documentation.
		'224.0.0.0/4',     // Multicast.
		'240.0.0.0/4',     // Reserved and broadcast.
	);

	/** The only IPv6 range in public use. Everything outside it is rejected. */
	private const PUBLIC_IPV6 = array( '2000::/3' );

	/** Parts of the public range that carry an IPv4 address or are not routed. */
	private const BLOCKED_IPV6 = array(
		'2001::/32',     // Teredo.
		'2001:db8::/32', // Documentation.
		'2002::/16',     // 6to4.
	);

	private const LOOPBACK = array( '127.0.0.0/8', '::1/128' );

	/**
	 * Check a URL and resolve its host.
	 *
	 * Error codes: `invalid_url`, `https_required`, `blocked_address`, `dns_failure`.
	 * No field ever holds the path or query, which may contain a secret.
	 *
	 * @param string        $url      Webhook URL.
	 * @param callable|null $resolver Maps a host to a list of IPs. Defaults to DNS.
	 * @return array{ok: bool, error: string, host: string, port: int, ip: string}
	 */
	public static function check( string $url, ?callable $resolver = null ): array {
		$parts = self::parse( $url );
		if ( null === $parts ) {
			return self::result( 'invalid_url' );
		}
		$host = $parts['host'];
		$port = $parts['port'];

		$allowed  = in_array( $host, self::allowed_hosts(), true );
		$loopback = ! $allowed && self::is_debug_localhost( $host );

		if ( 'https' !== $parts['scheme'] && ! $allowed && ! $loopback ) {
			return self::result( 'https_required', $host, $port );
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			$ips = array( $host );
		} elseif ( self::looks_numeric( $host ) ) {
			// 2130706433, 0x7f.1, 0177.0.0.1: some resolvers read these as IPv4.
			return self::result( 'blocked_address', $host, $port );
		} else {
			$ips = null === $resolver ? self::resolve( $host ) : $resolver( $host );
		}
		if ( ! is_array( $ips ) || array() === $ips ) {
			return self::result( 'dns_failure', $host, $port );
		}

		$ipv4 = array();
		$ipv6 = array();
		foreach ( $ips as $ip ) {
			$valid = is_string( $ip ) && false !== filter_var( $ip, FILTER_VALIDATE_IP );
			if ( ! $valid || ! self::may_contact( $ip, $allowed, $loopback ) ) {
				return self::result( 'blocked_address', $host, $port );
			}
			if ( self::is_ipv6( $ip ) ) {
				$ipv6[] = self::canonical_ip( $ip );
			} else {
				$ipv4[] = $ip;
			}
		}

		return self::result( '', $host, $port, $ipv4[0] ?? $ipv6[0] );
	}

	/**
	 * Rebuild a URL around the host and port that {@see self::check()} looks at.
	 *
	 * Sending this instead of the original leaves no room for the HTTP client to
	 * read the host differently.
	 *
	 * @param string $url Webhook URL.
	 * @return string Empty string when the URL is invalid.
	 */
	public static function normalize( string $url ): string {
		$parts = self::parse( $url );
		if ( null === $parts ) {
			return '';
		}
		$host    = self::is_ipv6( $parts['host'] ) ? '[' . $parts['host'] . ']' : $parts['host'];
		$default = 'https' === $parts['scheme'] ? 443 : 80;
		$port    = $default === $parts['port'] ? '' : ':' . $parts['port'];
		$rest    = '' === $parts['rest'] || '/' !== $parts['rest'][0] ? '/' . $parts['rest'] : $parts['rest'];

		// Characters that a URL may not contain. Encoding them here means the HTTP client has nothing to rewrite.
		$rest = (string) preg_replace_callback( '/["<>^`{|}]/', static fn ( array $m ): string => rawurlencode( $m[0] ), $rest );
		return $parts['scheme'] . '://' . $host . $port . $rest;
	}

	/**
	 * Split a URL, accepting only forms that every parser reads the same way.
	 *
	 * Spaces, control characters, non-ASCII characters, backslashes, fragments,
	 * credentials and percent-encoded hosts are refused. Internationalised names
	 * must be given in their `xn--` form.
	 *
	 * @param string $url URL.
	 * @return array{scheme: string, host: string, port: int, rest: string}|null
	 */
	private static function parse( string $url ): ?array {
		if ( 1 !== preg_match( '/\A[\x21-\x7E]+\z/', $url ) || false !== strpbrk( $url, '\\#' ) ) {
			return null;
		}
		if ( 1 !== preg_match( '~\A(https?)://(\[[0-9a-f:.]+\]|[a-z0-9._-]+)(?::([0-9]{1,5}))?([/?].*)?\z~i', $url, $match ) ) {
			return null;
		}

		$scheme = strtolower( $match[1] );
		$host   = strtolower( $match[2] );
		if ( '[' === $host[0] ) {
			$host = substr( $host, 1, -1 );
			if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
				return null;
			}
			$host = self::canonical_ip( $host );
		} else {
			$host  = self::strip_trailing_dot( $host );
			$label = '[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9_])?';
			if ( strlen( $host ) > 253 || 1 !== preg_match( "/\\A{$label}(?:\\.{$label})*\\z/", $host ) ) {
				return null;
			}
		}

		$port = $match[3] ?? '';
		$port = '' === $port ? ( 'https' === $scheme ? 443 : 80 ) : (int) $port;
		if ( $port < 1 || $port > 65535 ) {
			return null;
		}

		return array(
			'scheme' => $scheme,
			'host'   => $host,
			'port'   => $port,
			'rest'   => $match[4] ?? '',
		);
	}

	/**
	 * Whether the last label is a number, which marks the host as an IPv4 address
	 * written in an unusual way. No real top-level domain is numeric.
	 *
	 * @param string $host Normalised host that is not a valid IP.
	 */
	private static function looks_numeric( string $host ): bool {
		return 1 === preg_match( '/(?:\A|\.)(?:[0-9]+|0x[0-9a-f]*)\z/', $host );
	}

	/**
	 * Apply the address rules to one valid IP.
	 *
	 * `swh_ip_in_list()` returns false for anything it cannot compare, which is
	 * right for an allow-list but would let an address through a block list. It is
	 * safe here because the address is validated first, the ranges are constants,
	 * and each family is only compared with its own ranges.
	 *
	 * @param string $ip       Valid IP address.
	 * @param bool   $allowed  Host is in the allowed-hosts filter.
	 * @param bool   $loopback Host is localhost in debug mode.
	 */
	private static function may_contact( string $ip, bool $allowed, bool $loopback ): bool {
		if ( $allowed ) {
			return true;
		}
		if ( $loopback ) {
			return swh_ip_in_list( $ip, self::LOOPBACK );
		}
		if ( self::is_ipv6( $ip ) ) {
			return swh_ip_in_list( $ip, self::PUBLIC_IPV6 ) && ! swh_ip_in_list( $ip, self::BLOCKED_IPV6 );
		}
		return ! swh_ip_in_list( $ip, self::BLOCKED_IPV4 );
	}

	/**
	 * Hosts that site code exempts from the HTTPS and address rules.
	 *
	 * @return list<string>
	 */
	private static function allowed_hosts(): array {
		/**
		 * Filters the hosts that outbound webhooks may reach without HTTPS and at a
		 * private address. Exact match only: no wildcards, subdomains or CIDR blocks.
		 *
		 * @since 4.2.0
		 *
		 * @param string[] $hosts Hostnames or IP addresses. Default empty.
		 */
		$hosts = apply_filters( 'swh_webhook_allowed_hosts', array() );
		$out   = array();
		foreach ( is_array( $hosts ) ? $hosts : array() as $host ) {
			if ( is_string( $host ) ) {
				$host = self::strip_trailing_dot( strtolower( $host ) );
				// parse() gives IPv6 hosts in one canonical spelling, so do the same here.
				$ipv6  = 1 === preg_match( '/\A\[([^\[\]]+)\]\z/', $host, $match ) ? $match[1] : $host;
				$out[] = false === filter_var( $ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ? $host : self::canonical_ip( $ipv6 );
			}
		}
		return $out;
	}

	private static function is_debug_localhost( string $host ): bool {
		return defined( 'WP_DEBUG' ) && WP_DEBUG && in_array( $host, array( 'localhost', '127.0.0.1' ), true );
	}

	/**
	 * Look up every IPv4 and IPv6 address of a host.
	 *
	 * @param string $host Hostname.
	 * @return array<mixed>
	 */
	private static function resolve( string $host ): array {
		$ipv4 = function_exists( 'gethostbynamel' ) ? gethostbynamel( $host ) : false;
		$ips  = is_array( $ipv4 ) ? $ipv4 : array();

		// A failed lookup emits a warning and returns false.
		$records = function_exists( 'dns_get_record' ) ? @dns_get_record( $host, DNS_AAAA ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		foreach ( is_array( $records ) ? $records : array() as $record ) {
			// A record without an address is kept as null, so check() rejects the host.
			$ips[] = $record['ipv6'] ?? null;
		}
		return $ips;
	}

	private static function is_ipv6( string $ip ): bool {
		return false !== strpos( $ip, ':' );
	}

	private static function canonical_ip( string $ip ): string {
		$packed = inet_pton( $ip );
		$text   = false === $packed ? false : inet_ntop( $packed );
		return false === $text ? $ip : $text;
	}

	private static function strip_trailing_dot( string $host ): string {
		return '.' === substr( $host, -1 ) ? substr( $host, 0, -1 ) : $host;
	}

	/**
	 * Build the return value of {@see self::check()}.
	 *
	 * @param string $error Error code, or '' on success.
	 * @param string $host  Normalised host.
	 * @param int    $port  Port.
	 * @param string $ip    Address to connect to.
	 * @return array{ok: bool, error: string, host: string, port: int, ip: string}
	 */
	private static function result( string $error, string $host = '', int $port = 0, string $ip = '' ): array {
		return array(
			'ok'    => '' === $error,
			'error' => $error,
			'host'  => $host,
			'port'  => $port,
			'ip'    => $ip,
		);
	}
}
