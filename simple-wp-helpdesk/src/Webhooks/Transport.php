<?php
declare(strict_types=1);

namespace SWH\Webhooks;

/**
 * Sends one webhook to the address that {@see UrlGuard} checked.
 *
 * The connection is pinned to that address, so a name that resolves differently
 * a moment later (DNS rebinding) cannot redirect the request. If the pin cannot
 * be applied, nothing is sent.
 *
 * Each send marks its own request with a random fragment on the URL, which is
 * never sent to the receiver. The hooks below are global, and the mark keeps them
 * off every other request that runs while they are attached. WordPress passes the
 * URL to each hook itself, so a filter that rebuilds the arguments cannot remove it.
 *
 * The hooks run last. They put back the request limits and the cURL options that
 * decide where the connection goes and whether TLS is checked. They are no defence
 * against code that sets out to defeat them, such as a later hook or a plugin that
 * sends the request itself.
 *
 * Functions are called unqualified and not imported, so that unit tests can
 * stand in for cURL and the HTTP API from inside this namespace.
 *
 * @since 4.2.0
 */
final class Transport {

	private const TIMEOUT       = 10;
	private const MAX_RESPONSE  = 1048576;
	private const MAX_HEADERS   = 262144;
	private const LAST          = PHP_INT_MAX;
	private const PIN_ERROR     = 'pin_unavailable';
	private const REDIRECTED    = 'redirect_refused';
	private const CURL_CLASSES  = array( 'WpOrg\Requests\Transport\Curl', 'Requests_Transport_cURL' );
	private const CURL_RESOLVE  = 0x071503; // 7.21.3 added CURLOPT_RESOLVE.
	private const CURL_BRACKETS = 0x073900; // 7.57.0 added [IPv6] addresses; older versions skip the entry.

	/**
	 * Checked URL.
	 *
	 * @var string
	 */
	private string $url;

	/**
	 * CURLOPT_RESOLVE entry, or '' when the host is an IPv6 literal.
	 *
	 * @var string
	 */
	private string $pin;

	/**
	 * Whether a WordPress HTTP proxy applies to the URL.
	 *
	 * @var bool
	 */
	private bool $proxied;

	/**
	 * URL fragment that marks this request.
	 *
	 * @var string
	 */
	private string $mark;

	/**
	 * Whether one trip to the network is allowed. Used up by the pin.
	 *
	 * @var bool
	 */
	private bool $armed = false;

	private function __construct( string $url, string $pin, bool $proxied ) {
		$this->url     = $url;
		$this->pin     = $pin;
		$this->proxied = $proxied;
		$this->mark    = '#swh-' . bin2hex( random_bytes( 16 ) );
	}

	/**
	 * Check a URL and POST a body to it.
	 *
	 * Outcomes: `delivered` (2xx), `retry` (429, 5xx, DNS and transport errors) and
	 * `failed` (everything else, including redirects). `error` is a short code and
	 * never contains the URL.
	 *
	 * @param string                $url     Webhook URL.
	 * @param string                $body    Request body, sent unchanged.
	 * @param array<string, string> $headers Request headers.
	 * @return array{outcome: string, code: int, duration_ms: int, error: string}
	 */
	public static function send( string $url, string $body, array $headers ): array {
		$started = hrtime( true );
		$target  = UrlGuard::normalize( $url );
		$check   = UrlGuard::check( $target );
		if ( ! $check['ok'] ) {
			return self::result( 'dns_failure' === $check['error'] ? 'retry' : 'failed', 0, $started, $check['error'] );
		}

		if ( ! self::can_pin( $check['host'], $check['ip'] ) ) {
			return self::result( 'failed', 0, $started, self::PIN_ERROR );
		}

		$pin      = self::pin_entry( $check['host'], $check['port'], $check['ip'] );
		$request  = new self( $target, $pin, self::uses_proxy( $target ) );
		$response = $request->post( $body, $headers );
		if ( is_wp_error( $response ) ) {
			// A refusal is read from this request's own response, so refusing a copy of it cannot hide the real result.
			$error   = self::error_code( $response );
			$refused = in_array( $error, array( self::PIN_ERROR, self::REDIRECTED ), true );
			return self::result( $refused ? 'failed' : 'retry', 0, $started, $error );
		}

		$code = self::status_code( $response );
		if ( $code >= 200 && $code < 300 ) {
			return self::result( 'delivered', $code, $started, '' );
		}
		$retry = 429 === $code || ( $code >= 500 && $code < 600 );
		return self::result( $retry ? 'retry' : 'failed', $code, $started, 'http_' . $code );
	}

	/**
	 * POST with the hooks attached, and detach them whatever happens.
	 *
	 * @param string                $body    Request body.
	 * @param array<string, string> $headers Request headers.
	 * @return array<mixed>|\WP_Error
	 */
	private function post( string $body, array $headers ) {
		$args            = self::settings();
		$args['body']    = $body;
		$args['headers'] = $headers;

		add_filter( 'http_request_args', array( $this, 'lock_args' ), self::LAST, 2 );
		add_filter( 'pre_http_request', array( $this, 'gate' ), self::LAST, 3 );
		add_filter( 'https_ssl_verify', array( $this, 'lock_tls' ), self::LAST, 2 );
		add_action( 'http_api_curl', array( $this, 'pin' ), self::LAST, 3 );
		try {
			return wp_remote_post( $this->url . $this->mark, $args );
		} finally {
			remove_filter( 'http_request_args', array( $this, 'lock_args' ), self::LAST );
			remove_filter( 'pre_http_request', array( $this, 'gate' ), self::LAST );
			remove_filter( 'https_ssl_verify', array( $this, 'lock_tls' ), self::LAST );
			remove_action( 'http_api_curl', array( $this, 'pin' ), self::LAST );
		}
	}

	/**
	 * Put back this request's settings after other `http_request_args` filters ran.
	 *
	 * @param mixed $args HTTP API arguments.
	 * @param mixed $url  Request URL.
	 * @return mixed
	 */
	public function lock_args( $args, $url ) {
		if ( ! is_array( $args ) || ! $this->owns( $url ) ) {
			return $args;
		}
		$args    = array_merge( $args, self::settings() );
		$headers = $args['headers'] ?? array();
		if ( is_array( $headers ) ) {
			// A blank value makes cURL leave the header out. See CURLOPT_REFERER in apply_pin().
			// Header names are case-insensitive: a filter's `referer` would otherwise be sent next to ours.
			foreach ( array_keys( $headers ) as $name ) {
				if ( 'referer' === strtolower( (string) $name ) ) {
					unset( $headers[ $name ] );
				}
			}
			$args['headers'] = array_merge( $headers, array( 'Referer' => '' ) );
		}
		return $args;
	}

	/**
	 * Last stop before WordPress picks a transport: refuse one that cannot be pinned.
	 *
	 * @param mixed $pre  Response from another filter, or false.
	 * @param mixed $args HTTP API arguments.
	 * @param mixed $url  Request URL.
	 * @return mixed
	 */
	public function gate( $pre, $args, $url ) {
		if ( ! $this->owns( $url ) || false !== $pre ) {
			return $pre;
		}
		if ( ! self::wordpress_uses_curl( $this->url ) ) {
			return new \WP_Error( self::PIN_ERROR, self::PIN_ERROR );
		}
		$this->armed = true;
		return $pre;
	}

	/**
	 * Keep TLS verification on. A custom certificate bundle is left alone.
	 *
	 * @param mixed $verify Path to a certificate bundle, or a boolean.
	 * @param mixed $url    Request URL.
	 * @return mixed
	 */
	public function lock_tls( $verify, $url ) {
		if ( ! $this->owns( $url ) || ! empty( $verify ) ) {
			return $verify;
		}
		return ABSPATH . 'wp-includes/certificates/ca-bundle.crt';
	}

	/**
	 * Pin this request's cURL handle to the checked address.
	 *
	 * Requests reports the original URL again when it follows a redirect, so each
	 * pass through the gate allows one trip only.
	 *
	 * @param mixed $handle cURL handle.
	 * @param mixed $args   HTTP API arguments.
	 * @param mixed $url    Request URL.
	 * @return void
	 * @throws \Exception Requests' own exception, when the request must not be sent.
	 */
	public function pin( $handle, $args, $url ) {
		if ( ! $this->owns( $url ) ) {
			return;
		}
		if ( ! $this->armed ) {
			throw self::stop( self::REDIRECTED ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Constant code.
		}
		$this->armed = false;
		if ( ! $handle instanceof \CurlHandle || ! $this->apply_pin( $handle ) ) {
			throw self::stop( self::PIN_ERROR ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Constant code.
		}
	}

	/**
	 * Build the exception that stops a request inside Requests. WP_Http only
	 * catches the library's own class, which was renamed in WordPress 6.2.
	 *
	 * @param string $code Error code.
	 */
	private static function stop( string $code ): \Exception {
		/** @var class-string<\Exception> $class */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
		$class = class_exists( 'WpOrg\Requests\Exception' ) ? 'WpOrg\Requests\Exception' : 'Requests_Exception';
		return ( new \ReflectionClass( $class ) )->newInstance( $code, 'swh_' . $code );
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt, WordPress.WP.AlternativeFunctions.curl_curl_version, WordPress.WP.AlternativeFunctions.curl_curl_getinfo -- The HTTP API has no way to pin an address.

	private function apply_pin( \CurlHandle $handle ): bool {
		$options = array(
			// Where the connection goes. Earlier hooks may have changed any of these.
			CURLOPT_URL              => $this->url,
			CURLOPT_PORT             => 0,
			CURLOPT_FOLLOWLOCATION   => false,
			CURLOPT_SSL_VERIFYPEER   => true,
			CURLOPT_SSL_VERIFYHOST   => 2,
			// WordPress before 6.2 puts the marked URL here. PHP cannot unset it, and empty alone still sends a
			// bare "Referer:" line, so lock_args() also adds a blank header.
			CURLOPT_REFERER          => '',
			// Drop the body as it arrives. Requests would decompress a kept body with no size limit, so a few
			// kilobytes could exhaust memory. Dropping it also makes cURL's own decoding pointless: null turns that off.
			CURLOPT_ENCODING         => null,
			CURLOPT_WRITEFUNCTION    => static fn ( $curl, string $data ): int => strlen( $data ),
			// Requests keeps every header, and libcurl before 8.3 has no limit on their total size.
			CURLOPT_NOPROGRESS       => false,
			CURLOPT_PROGRESSFUNCTION => static fn ( $curl ): int => curl_getinfo( $curl, CURLINFO_HEADER_SIZE ) > self::MAX_HEADERS ? 1 : 0,
		);
		// PHP only defines the next options when it was built with a new enough libcurl. Without them there is nothing to reset.
		if ( defined( 'CURLOPT_UNIX_SOCKET_PATH' ) ) {
			$options[ CURLOPT_UNIX_SOCKET_PATH ] = null;
		}
		if ( defined( 'CURLOPT_CONNECT_TO' ) ) {
			$options[ CURLOPT_CONNECT_TO ] = array();
		}
		if ( '' !== $this->pin ) {
			$options[ CURLOPT_RESOLVE ] = array( $this->pin );
		}
		if ( ! $this->proxied ) {
			// cURL also reads proxies from the environment, and a proxy does its own DNS lookup.
			$options[ CURLOPT_PROXY ] = '';
			if ( defined( 'CURLOPT_PRE_PROXY' ) ) {
				$options[ CURLOPT_PRE_PROXY ] = '';
			}
		}
		foreach ( $options as $option => $value ) {
			if ( curl_setopt( $handle, $option, $value ) ) {
				continue;
			}
			// A libcurl built without Unix sockets refuses this one. It cannot use a socket path either.
			if ( ! defined( 'CURLOPT_UNIX_SOCKET_PATH' ) || CURLOPT_UNIX_SOCKET_PATH !== $option ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Whether cURL is present, has SSL, and understands the pin for this address.
	 *
	 * @param string $host Checked host.
	 * @param string $ip   Checked address.
	 */
	private static function can_pin( string $host, string $ip ): bool {
		foreach ( array( 'curl_init', 'curl_exec', 'curl_setopt', 'curl_getinfo', 'curl_version' ) as $name ) {
			if ( ! function_exists( $name ) ) {
				return false;
			}
		}
		$curl     = curl_version();
		$version  = is_array( $curl ) ? $curl['version_number'] : 0;
		$features = is_array( $curl ) ? $curl['features'] : 0;
		$needed   = self::is_ipv6( $ip ) && ! self::is_ipv6( $host ) ? self::CURL_BRACKETS : self::CURL_RESOLVE;
		return $version >= $needed && 0 !== ( $features & CURL_VERSION_SSL );
	}

	// phpcs:enable

	/**
	 * Build a CURLOPT_RESOLVE entry.
	 *
	 * An IPv6 literal gets none: cURL does no lookup for it, and older versions
	 * cannot parse an IPv6 host in this option.
	 *
	 * @param string $host Checked host.
	 * @param int    $port Port.
	 * @param string $ip   Checked address.
	 */
	private static function pin_entry( string $host, int $port, string $ip ): string {
		if ( self::is_ipv6( $host ) ) {
			return '';
		}
		return $host . ':' . $port . ':' . ( self::is_ipv6( $ip ) ? '[' . $ip . ']' : $ip );
	}

	/**
	 * Whether WordPress will use its cURL transport.
	 *
	 * WordPress tries cURL first, and can_pin() already ran the same tests. The
	 * exception is a transport that other code chose, which Requests keeps in a
	 * public cache.
	 *
	 * @param string $url Request URL.
	 */
	private static function wordpress_uses_curl( string $url ): bool {
		$key = serialize( array( 'ssl' => 0 === strpos( $url, 'https://' ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Cache key format used by Requests.

		$library = class_exists( 'WpOrg\Requests\Requests' ) ? 'WpOrg\Requests\Requests' : 'Requests';
		$cache   = class_exists( $library ) ? ( new \ReflectionClass( $library ) )->getStaticPropertyValue( 'transport', array() ) : array();
		if ( ! is_array( $cache ) || ! isset( $cache[ $key ] ) ) {
			return true;
		}
		return is_string( $cache[ $key ] ) && in_array( ltrim( $cache[ $key ], '\\' ), self::CURL_CLASSES, true );
	}

	/**
	 * Whether a WordPress HTTP proxy handles this URL. The proxy then does the DNS
	 * lookup, so the pin is still set but cannot protect the request. See
	 * security-model.md.
	 *
	 * @param string $url Request URL.
	 */
	private static function uses_proxy( string $url ): bool {
		if ( ! class_exists( 'WP_HTTP_Proxy' ) ) {
			return false;
		}
		$proxy = new \WP_HTTP_Proxy();
		return $proxy->is_enabled() && $proxy->send_through_proxy( $url );
	}

	/**
	 * Settings that other code must not change.
	 *
	 * @return array{method: string, timeout: int, redirection: int, _redirection: int, limit_response_size: int, sslverify: bool, blocking: bool, stream: bool}
	 */
	private static function settings(): array {
		return array(
			'method'              => 'POST',
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'_redirection'        => 0,
			'limit_response_size' => self::MAX_RESPONSE,
			'sslverify'           => true,
			'blocking'            => true,
			'stream'              => false,
		);
	}

	/**
	 * Whether a URL passed to one of the hooks carries this request's mark.
	 *
	 * @param mixed $url Request URL.
	 */
	private function owns( $url ): bool {
		return is_string( $url ) && false !== strpos( $url, $this->mark );
	}

	private static function is_ipv6( string $ip ): bool {
		return false !== strpos( $ip, ':' );
	}

	/**
	 * Reduce a transport error to a code. The message may contain the full URL.
	 *
	 * @param \WP_Error $error Error from the HTTP API.
	 */
	private static function error_code( \WP_Error $error ): string {
		$message = $error->get_error_message();
		if ( in_array( $message, array( self::PIN_ERROR, self::REDIRECTED ), true ) ) {
			return $message;
		}
		$known = preg_match( '/\AcURL error (\d{1,3}):/', $message, $match );
		return 1 === $known ? 'curl_error_' . $match[1] : 'transport_error';
	}

	/**
	 * Read the HTTP status.
	 *
	 * @param array<mixed> $response HTTP API response.
	 * @return int 0 when there is none.
	 */
	private static function status_code( array $response ): int {
		$status = $response['response'] ?? null;
		$code   = is_array( $status ) ? ( $status['code'] ?? 0 ) : 0;
		return is_numeric( $code ) ? (int) $code : 0;
	}

	/**
	 * Build the return value of {@see self::send()}.
	 *
	 * @param string    $outcome `delivered`, `retry` or `failed`.
	 * @param int       $code    HTTP status, or 0.
	 * @param int|float $started Start time from hrtime().
	 * @param string    $error   Error code, or ''.
	 * @return array{outcome: string, code: int, duration_ms: int, error: string}
	 */
	private static function result( string $outcome, int $code, $started, string $error ): array {
		return array(
			'outcome'     => $outcome,
			'code'        => $code,
			'duration_ms' => (int) round( ( hrtime( true ) - $started ) / 1000000 ),
			'error'       => $error,
		);
	}
}
