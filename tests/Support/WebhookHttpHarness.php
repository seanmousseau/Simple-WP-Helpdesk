<?php
/**
 * Stand-in for the WordPress HTTP API, DNS and cURL, for SWH\Webhooks tests.
 *
 * Nothing here opens a socket or does a DNS lookup. The classes in SWH\Webhooks
 * call global functions unqualified, so the same-named functions at the bottom
 * of this file are used instead. While no harness is active they pass straight
 * through to the real function.
 *
 * Every call is recorded and tests assert on the record. Mockery call counts
 * are avoided on purpose: a `times => 0` expectation falls through to any
 * permissive stub for the same function, so it can pass when it should fail.
 *
 * @package Simple_WP_Helpdesk
 */

// phpcs:disable

namespace WpOrg\Requests {
	if ( ! class_exists( Exception::class ) ) {
		class Exception extends \Exception {
			public function __construct( $message, $type, $data = null, $code = 0 ) {
				parent::__construct( $message, $code );
			}
		}
	}
	if ( ! class_exists( Requests::class ) ) {
		class Requests {
			public static $transport = array();
		}
	}
}

namespace {
	if ( ! class_exists( 'WP_HTTP_Proxy' ) ) {
		class WP_HTTP_Proxy {
			public static bool $applies = false;
			public function is_enabled() {
				return self::$applies;
			}
			public function send_through_proxy( $uri ) {
				return self::$applies;
			}
		}
	}
}

namespace SWH\Tests\Support {

	final class WebhookHttpHarness {

		public static ?self $active = null;

		/** @var array<string, array<int, array<int, array{0: callable, 1: int}>>> Hook => priority => callback and accepted_args. */
		public array $hooks = array();

		/** @var array<int, array{url: string, args: array<string, mixed>}> Every wp_remote_post() call. */
		public array $posts = array();

		/** @var array<int, array{url: string, args: array<string, mixed>, curl: array<int, mixed>, verify: mixed, kept: string}> Every request that reached the wire. */
		public array $sent = array();

		/** @var mixed Response, or a callable( self ): mixed. */
		public $response = array( 'response' => array( 'code' => 200 ) );

		/** Response body on the wire. Sent to CURLOPT_WRITEFUNCTION, or kept as Requests would. */
		public string $wire_body = '';

		/** @var array<string, array{0: list<string>|false, 1: mixed}> Host => gethostbynamel() and dns_get_record() results. */
		public array $dns = array();

		/** @var (callable(): void)|null Runs during each lookup, for example to let time pass. */
		public $on_dns = null;

		/** @var list<string> Hosts looked up. */
		public array $lookups = array();

		/** @var list<string> Functions reported as missing. */
		public array $missing_functions = array();

		/** @var list<string> Constants reported as undefined, as on a PHP built with an older libcurl. */
		public array $missing_constants = array();

		/** @var list<int> cURL options that curl_setopt() refuses. */
		public array $refused_options = array();

		/** @var array<string, mixed> */
		public array $curl_version = array(
			'version_number' => 0x080000,
			'features'       => CURL_VERSION_SSL,
		);

		/** What curl_getinfo() reports for CURLINFO_HEADER_SIZE. */
		public int $header_size = 0;

		/** @var array<int, mixed> Options set on the handle of the request in progress. */
		private array $curl_options = array();

		public static function start(): self {
			self::$active                        = new self();
			\WP_HTTP_Proxy::$applies             = false;
			\WpOrg\Requests\Requests::$transport = array();
			return self::$active;
		}

		public static function stop(): void {
			self::$active                        = null;
			\WP_HTTP_Proxy::$applies             = false;
			\WpOrg\Requests\Requests::$transport = array();
		}

		public function add( string $hook, callable $callback, int $priority, int $accepted_args = 1 ): bool {
			$this->hooks[ $hook ][ $priority ][] = array( $callback, $accepted_args );
			return true;
		}

		public function remove( string $hook, callable $callback, int $priority ): bool {
			foreach ( $this->hooks[ $hook ][ $priority ] ?? array() as $i => $candidate ) {
				if ( $candidate[0] === $callback ) {
					unset( $this->hooks[ $hook ][ $priority ][ $i ] );
					return true;
				}
			}
			return false;
		}

		public function hook_count(): int {
			$count = 0;
			foreach ( $this->hooks as $priorities ) {
				$count += array_sum( array_map( 'count', $priorities ) );
			}
			return $count;
		}

		/** Run a filter in priority order, with each callback's accepted_args, like WP_Hook. */
		public function filter( string $hook, $value, ...$rest ) {
			$priorities = $this->hooks[ $hook ] ?? array();
			ksort( $priorities );
			foreach ( $priorities as $callbacks ) {
				foreach ( $callbacks as list( $callback, $accepted_args ) ) {
					$value = $callback( ...array_slice( array( $value, ...$rest ), 0, $accepted_args ) );
				}
			}
			return $value;
		}

		/** Run an action: unlike a filter, every callback gets the same arguments. */
		public function action( string $hook, ...$args ): void {
			$priorities = $this->hooks[ $hook ] ?? array();
			ksort( $priorities );
			foreach ( $priorities as $callbacks ) {
				foreach ( $callbacks as list( $callback, $accepted_args ) ) {
					$callback( ...array_slice( $args, 0, $accepted_args ) );
				}
			}
		}

		public function wp_remote_post( string $url, array $args ) {
			$this->posts[] = array(
				'url'  => $url,
				'args' => $args,
			);
			return $this->request( $url, array_merge( array( 'method' => 'POST' ), $args ) );
		}

		/** The order of steps in WP_Http::request() and Requests' cURL transport. */
		public function request( string $url, array $args ) {
			$args = $this->filter( 'http_request_args', $args, $url );
			$pre  = $this->filter( 'pre_http_request', false, $args, $url );
			if ( false !== $pre ) {
				return $pre;
			}
			$verify = empty( $args['sslverify'] ) ? false : ( $args['sslcertificates'] ?? 'ca-bundle' );
			$verify = $this->filter( 'https_ssl_verify', $verify, $url );
			try {
				$this->exchange( $url, $args, $verify );
			} catch ( \WpOrg\Requests\Exception $e ) {
				return new \WP_Error( 'http_request_failed', $e->getMessage() );
			}
			return is_callable( $this->response ) ? ( $this->response )( $this ) : $this->response;
		}

		/** One trip to the wire. Requests makes another one per redirect it follows. */
		public function exchange( string $url, array $args, $verify = 'ca-bundle' ): void {
			$this->curl_options = array();
			$this->action( 'http_api_curl', curl_init(), $args, $url );
			$kept  = $this->wire_body;
			$write = $this->curl_options[ CURLOPT_WRITEFUNCTION ] ?? null;
			if ( null !== $write ) {
				$kept = '';
				if ( strlen( $this->wire_body ) !== $write( null, $this->wire_body ) ) {
					throw new \LogicException( 'cURL would stop, and Requests would send the request again' );
				}
			}
			$this->sent[] = array(
				'url'    => $url,
				'args'   => $args,
				'curl'   => $this->curl_options,
				'verify' => $verify,
				'kept'   => $kept,
			);
		}

		public function curl_setopt( int $option, $value ): bool {
			if ( in_array( $option, $this->refused_options, true ) ) {
				return false;
			}
			$this->curl_options[ $option ] = $value;
			return true;
		}

		public function lookup( string $host, int $index ) {
			if ( null !== $this->on_dns ) {
				( $this->on_dns )();
			}
			if ( ! isset( $this->dns[ $host ] ) ) {
				throw new \LogicException( "Unexpected DNS lookup for {$host}" );
			}
			$this->lookups[] = $host;
			return $this->dns[ $host ][ $index ];
		}
	}
}

namespace SWH\Webhooks {

	use SWH\Tests\Support\WebhookHttpHarness as Harness;

	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		return Harness::$active ? Harness::$active->add( $hook, $callback, $priority, $args ) : \add_filter( $hook, $callback, $priority, $args );
	}
	function add_action( $hook, $callback, $priority = 10, $args = 1 ) {
		return Harness::$active ? Harness::$active->add( $hook, $callback, $priority, $args ) : \add_action( $hook, $callback, $priority, $args );
	}
	function remove_filter( $hook, $callback, $priority = 10 ) {
		return Harness::$active ? Harness::$active->remove( $hook, $callback, $priority ) : \remove_filter( $hook, $callback, $priority );
	}
	function remove_action( $hook, $callback, $priority = 10 ) {
		return Harness::$active ? Harness::$active->remove( $hook, $callback, $priority ) : \remove_action( $hook, $callback, $priority );
	}
	function wp_remote_post( $url, $args = array() ) {
		return Harness::$active ? Harness::$active->wp_remote_post( $url, $args ) : \wp_remote_post( $url, $args );
	}
	function gethostbynamel( $host ) {
		return Harness::$active ? Harness::$active->lookup( $host, 0 ) : \gethostbynamel( $host );
	}
	function dns_get_record( $host, $type = DNS_ANY ) {
		return Harness::$active ? Harness::$active->lookup( $host, 1 ) : \dns_get_record( $host, $type );
	}
	function function_exists( $name ) {
		if ( Harness::$active && in_array( $name, Harness::$active->missing_functions, true ) ) {
			return false;
		}
		return \function_exists( $name );
	}
	function defined( $name ) {
		if ( Harness::$active && in_array( $name, Harness::$active->missing_constants, true ) ) {
			return false;
		}
		return \defined( $name );
	}
	function curl_version() {
		return Harness::$active ? Harness::$active->curl_version : \curl_version();
	}
	function curl_getinfo( $handle, $option = null ) {
		return Harness::$active ? Harness::$active->header_size : \curl_getinfo( $handle, $option );
	}
	function curl_setopt( $handle, $option, $value ) {
		return Harness::$active ? Harness::$active->curl_setopt( $option, $value ) : \curl_setopt( $handle, $option, $value );
	}
}
