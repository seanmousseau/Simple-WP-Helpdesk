<?php
/**
 * Mock webhook receiver for the Docker test stack. Test tooling only.
 *
 * Run with: php -S 0.0.0.0:8090 router.php
 *
 *   POST /hook             Record the raw body and headers. Answer with the next scripted
 *                          response, or 200 when the script is empty.
 *   POST /control/script   Body: JSON list. Each item is an HTTP status code, or an object
 *                          {"code": 302, "location": "/elsewhere"}. Replaces the script.
 *   GET  /control/requests Every recorded request, oldest first.
 *   POST /control/reset    Clear the script and the recorded requests.
 *
 * Any other path is recorded too and answers 200, so a test can prove that a
 * redirect target was never requested.
 */

declare(strict_types=1);

const STATE_FILE = '/tmp/swh-webhook-receiver.json';

/**
 * Read the state, run $change on it and save it, holding one lock throughout.
 *
 * @param callable(array): array $change Receives the state, returns the new state.
 * @return array The new state.
 */
function swh_receiver_state( callable $change ): array {
	$handle = fopen( STATE_FILE, 'c+' );
	if ( false === $handle ) {
		http_response_code( 500 );
		exit( 'state file unavailable' );
	}
	flock( $handle, LOCK_EX );
	$raw   = stream_get_contents( $handle );
	$state = is_string( $raw ) && '' !== $raw ? json_decode( $raw, true ) : null;
	if ( ! is_array( $state ) ) {
		$state = array(
			'script'   => array(),
			'requests' => array(),
		);
	}
	$state = $change( $state );
	ftruncate( $handle, 0 );
	rewind( $handle );
	fwrite( $handle, (string) json_encode( $state ) );
	fflush( $handle );
	flock( $handle, LOCK_UN );
	fclose( $handle );
	return $state;
}

function swh_receiver_json( $data, int $status = 200 ): void {
	http_response_code( $status );
	header( 'Content-Type: application/json' );
	echo json_encode( $data );
}

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path   = (string) parse_url( $_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH );
$body   = (string) file_get_contents( 'php://input' );

if ( 0 === strpos( $path, '/control/' ) ) {
	if ( '/control/requests' === $path && 'GET' === $method ) {
		$state = swh_receiver_state( static fn ( array $s ): array => $s );
		swh_receiver_json( $state['requests'] );
	} elseif ( '/control/script' === $path && 'POST' === $method ) {
		$list = json_decode( $body, true );
		if ( ! is_array( $list ) ) {
			swh_receiver_json( array( 'error' => 'list expected' ), 400 );
		} else {
			swh_receiver_state( static function ( array $s ) use ( $list ): array {
				$s['script'] = array_values( $list );
				return $s;
			} );
			swh_receiver_json( array( 'ok' => true ) );
		}
	} elseif ( '/control/reset' === $path && 'POST' === $method ) {
		swh_receiver_state( static fn ( array $s ): array => array(
			'script'   => array(),
			'requests' => array(),
		) );
		swh_receiver_json( array( 'ok' => true ) );
	} else {
		swh_receiver_json( array( 'error' => 'unknown control path' ), 404 );
	}
	return;
}

$headers = array();
foreach ( getallheaders() as $name => $value ) {
	$headers[ strtolower( (string) $name ) ] = (string) $value;
}

$answer = array( 'code' => 200 );
swh_receiver_state( static function ( array $s ) use ( $method, $path, $headers, $body, &$answer ): array {
	$s['requests'][] = array(
		'method'   => $method,
		'path'     => $path,
		'headers'  => $headers,
		'body_b64' => base64_encode( $body ),
		'at'       => microtime( true ),
	);
	if ( '/hook' === $path && 'POST' === $method && array() !== $s['script'] ) {
		$next   = array_shift( $s['script'] );
		$answer = is_array( $next ) ? $next : array( 'code' => (int) $next );
	}
	return $s;
} );

http_response_code( (int) ( $answer['code'] ?? 200 ) );
if ( isset( $answer['location'] ) ) {
	header( 'Location: ' . $answer['location'] );
}
echo 'ok';
