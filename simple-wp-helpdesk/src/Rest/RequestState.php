<?php
/**
 * Server-side state of one REST request, kept where a client cannot write it.
 *
 * `WP_REST_Request::get_param()` also reads the client's JSON body, query string and form
 * body, so anything the server stores with `set_param()` can be forged by sending a
 * parameter of the same name. State the plugin decides on its own (the API key entry, the
 * rate-limit state, a cached permission answer) is kept here instead, in a `WeakMap`
 * keyed by the request object. It disappears with the request.
 *
 * @package Simple_WP_Helpdesk
 * @since   4.2.0
 */

declare(strict_types=1);

namespace SWH\Rest;

use WP_REST_Request;

/**
 * Request-keyed private storage. Never read a client parameter for these values.
 */
final class RequestState {

	/**
	 * State per request object.
	 *
	 * @var \WeakMap<WP_REST_Request, array<string,mixed>>|null
	 */
	private static ?\WeakMap $map = null;

	/**
	 * Store a value for this request.
	 *
	 * @param WP_REST_Request $request Request the state belongs to.
	 * @param string          $key     State name.
	 * @param mixed           $value   Value.
	 * @return void
	 */
	public static function set( WP_REST_Request $request, string $key, $value ): void {
		$map             = self::$map ??= new \WeakMap();
		$entry           = isset( $map[ $request ] ) ? $map[ $request ] : array();
		$entry[ $key ]   = $value;
		$map[ $request ] = $entry;
	}

	/**
	 * Read a value stored for this request.
	 *
	 * @param WP_REST_Request $request Request the state belongs to.
	 * @param string          $key     State name.
	 * @return mixed Null when nothing was stored.
	 */
	public static function get( WP_REST_Request $request, string $key ) {
		$map = self::$map ??= new \WeakMap();
		return isset( $map[ $request ] ) ? ( $map[ $request ][ $key ] ?? null ) : null;
	}
}
