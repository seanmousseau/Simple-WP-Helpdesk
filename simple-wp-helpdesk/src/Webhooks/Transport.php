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
 * Each send marks its own request with a random token in the HTTP API arguments.
 * The hooks below are global, and the token keeps them off every other request
 * that runs while they are attached. They run last, so they also undo looser
 * settings from other code.
 *
 * Functions are called unqualified and not imported, so that unit tests can
 * stand in for cURL and the HTTP API from inside this namespace.
 *
 * @since 4.2.0
 */
final class Transport {

	private const TIMEOUT       = 10;
	private const MAX_RESPONSE  = 1048576;
	private const TOKEN_ARG     = 'swh_webhook_token';
	private const LAST          = PHP_INT_MAX;
	private const PIN_ERROR     = 'pin_unavailable';
	private const CURL_CLASSES  = array( 'WpOrg\Requests\Transport\Curl', 'Requests_Transport_cURL' );
	private const CURL_RESOLVE  = 0x071503; // 7.21.3 added CURLOPT_RESOLVE.
	private const CURL_BRACKETS = 0x073900; // 7.57.0 added [IPv6] addresses; older versions skip the entry.

	/**
	 * Checked URL, exactly as passed to the HTTP API.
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
	 * Marks the HTTP API arguments of this request.
	 *
	 * @var string
	 */
	private string $token;

	/**
	 * Whether this request has passed the final gate at least once.
	 *
	 * @var bool
	 */
	private bool $seen = false;

	/**
	 * Whether one trip to the network is allowed. Used up by the pin.
	 *
	 * @var bool
	 */
	private bool $armed = false;

	/**
	 * Whether the request was stopped because it could not be pinned.
	 *
	 * @var bool
	 */
	private bool $refused = false;

	private function __construct( string $url, string $pin, bool $proxied ) {
		$this->url     = $url;
		$this->pin     = $pin;
		$this->proxied = $proxied;
		$this->token   = bin2hex( random_bytes( 16 ) );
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

		$proxied = self::uses_proxy( $target );
		if ( ! $proxied && ! self::can_pin( $check['host'], $check['ip'] ) ) {
			return self::result( 'failed', 0, $started, self::PIN_ERROR );
		}

		$request  = new self( $target, self::pin_entry( $check['host'], $check['port'], $check['ip'] ), $proxied );
		$response = $request->post( $body, $headers );
		if ( $request->refused ) {
			return self::result( 'failed', 0, $started, self::PIN_ERROR );
		}
		if ( is_wp_error( $response ) ) {
			return self::result( 'retry', 0, $started, self::error_code( $response ) );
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
		$args            = $this->settings();
		$args['body']    = $body;
		$args['headers'] = $headers;

		add_filter( 'http_request_args', array( $this, 'lock_args' ), self::LAST );
		add_filter( 'pre_http_request', array( $this, 'gate' ), self::LAST, 3 );
		add_filter( 'https_ssl_verify', array( $this, 'lock_tls' ), self::LAST, 2 );
		add_action( 'http_api_curl', array( $this, 'pin' ), self::LAST, 3 );
		try {
			return wp_remote_post( $this->url, $args );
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
	 * @return mixed
	 */
	public function lock_args( $args ) {
		return is_array( $args ) && $this->owns( $args ) ? array_merge( $args, $this->settings() ) : $args;
	}

	/**
	 * Last stop before WordPress picks a transport: refuse what cannot be pinned.
	 *
	 * @param mixed $pre  Response from another filter, or false.
	 * @param mixed $args HTTP API arguments.
	 * @param mixed $url  Request URL.
	 * @return mixed
	 */
	public function gate( $pre, $args, $url ) {
		if ( ! $this->owns( $args ) ) {
			// Same URL before ours was seen: a filter rebuilt the arguments and dropped the token.
			return ! $this->seen && $url === $this->url ? $this->refuse() : $pre;
		}
		$this->seen = true;
		if ( $url !== $this->url ) {
			return $this->refuse();
		}
		if ( ! $this->proxied && ! self::wordpress_uses_curl( $this->url ) ) {
			return $this->refuse();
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
		if ( ! $this->armed || $url !== $this->url || ! empty( $verify ) ) {
			return $verify;
		}
		return ABSPATH . 'wp-includes/certificates/ca-bundle.crt';
	}

	/**
	 * Pin this request's cURL handle to the checked address.
	 *
	 * Requests reports the original URL and arguments again when it follows a
	 * redirect, so each send is allowed one trip only.
	 *
	 * @param mixed $handle cURL handle.
	 * @param mixed $args   HTTP API arguments.
	 * @param mixed $url    Request URL.
	 * @return void
	 * @throws \Exception Requests' own exception, when the request cannot be pinned.
	 */
	public function pin( $handle, $args, $url ) {
		if ( ! $this->owns( $args ) ) {
			return;
		}
		$pinned      = $this->armed && $url === $this->url && $handle instanceof \CurlHandle && $this->apply_pin( $handle );
		$this->armed = false;
		if ( $pinned ) {
			return;
		}

		$this->refused = true;
		throw self::pin_exception();
	}

	/**
	 * Build the exception that stops a request inside Requests. WP_Http only
	 * catches the library's own class, which was renamed in WordPress 6.2.
	 */
	private static function pin_exception(): \Exception {
		/** @var class-string<\Exception> $class */ // phpcs:ignore Generic.Commenting.DocComment.MissingShort
		$class = class_exists( 'WpOrg\Requests\Exception' ) ? 'WpOrg\Requests\Exception' : 'Requests_Exception';
		return ( new \ReflectionClass( $class ) )->newInstance( self::PIN_ERROR, 'swh_' . self::PIN_ERROR );
	}

	// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt, WordPress.WP.AlternativeFunctions.curl_curl_version -- The HTTP API has no way to pin an address.

	private function apply_pin( \CurlHandle $handle ): bool {
		$options = array( CURLOPT_FOLLOWLOCATION => false );
		if ( '' !== $this->pin ) {
			$options[ CURLOPT_RESOLVE ] = array( $this->pin );
		}
		if ( ! $this->proxied ) {
			// cURL also reads proxies from the environment, and a proxy does its own DNS lookup.
			$options[ CURLOPT_PROXY ] = '';
		}
		foreach ( $options as $option => $value ) {
			if ( ! curl_setopt( $handle, $option, $value ) ) {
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
		foreach ( array( 'curl_init', 'curl_exec', 'curl_setopt', 'curl_version' ) as $name ) {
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
	 * lookup, so the pin cannot protect the request. See security-model.md.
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
	 * @return array{method: string, timeout: int, redirection: int, _redirection: int, limit_response_size: int, sslverify: bool, blocking: bool, stream: bool, swh_webhook_token: string}
	 */
	private function settings(): array {
		return array(
			'method'              => 'POST',
			'timeout'             => self::TIMEOUT,
			'redirection'         => 0,
			'_redirection'        => 0,
			'limit_response_size' => self::MAX_RESPONSE,
			'sslverify'           => true,
			'blocking'            => true,
			'stream'              => false,
			self::TOKEN_ARG       => $this->token,
		);
	}

	/**
	 * Whether these HTTP API arguments belong to this request.
	 *
	 * @param mixed $args HTTP API arguments.
	 */
	private function owns( $args ): bool {
		return is_array( $args ) && ( $args[ self::TOKEN_ARG ] ?? null ) === $this->token;
	}

	private function refuse(): \WP_Error {
		$this->refused = true;
		return new \WP_Error( self::PIN_ERROR, self::PIN_ERROR );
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
		$known = preg_match( '/\AcURL error (\d{1,3}):/', $error->get_error_message(), $match );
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
