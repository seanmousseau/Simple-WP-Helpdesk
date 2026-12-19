<?php
/**
 * One side of DbTestCase::run_pair().
 *
 * Started by the parent test with proc_open(); reads a JSON spec on stdin:
 *   { "config": path to wp-tests-config.php, "callable": "Class::method",
 *     "file": file declaring Class, "args": [...], "lock": barrier lock name }
 *
 * Boots the same WordPress test install the parent uses (same config, the
 * plugin loaded on muplugins_loaded) WITHOUT re-installing it or deleting
 * any data, then blocks on SELECT GET_LOCK(lock) until the parent releases
 * the barrier, runs the callable with the args and prints one line:
 *   SWH_RACE_RESULT {"ok":true,"result":...}
 *   SWH_RACE_RESULT {"ok":false,"error":{"error":class,"message":...,"db_errno":int}}
 *
 * Not a test file: phpunit never loads it (no Test suffix).
 *
 * @package Simple_WP_Helpdesk
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

$swh_race_marker = 'SWH_RACE_RESULT ';

/**
 * Prints the result line and exits.
 *
 * @param array<string, mixed> $payload Result envelope.
 */
function swh_race_emit( array $payload ): void {
	global $swh_race_marker;
	$json = json_encode( $payload, JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE );
	if ( false === $json ) {
		$json = json_encode(
			array(
				'ok'    => false,
				'error' => array(
					'error'    => 'JsonException',
					'message'  => 'The side returned a value that cannot be JSON-encoded: ' . json_last_error_msg(),
					'db_errno' => 0,
				),
			)
		);
	}
	fwrite( STDOUT, "\n" . $swh_race_marker . $json . "\n" );
	exit( 0 );
}

/**
 * The error entry for a throwable from a side.
 *
 * @param Throwable $e The throwable.
 * @return array{error: string, message: string, db_errno: int}
 */
function swh_race_error( Throwable $e ): array {
	global $wpdb;
	$errno = 0;
	if ( $e instanceof mysqli_sql_exception ) {
		$errno = (int) $e->getCode();
	} elseif ( isset( $wpdb ) && $wpdb instanceof wpdb && $wpdb->dbh instanceof mysqli ) {
		$errno = (int) mysqli_errno( $wpdb->dbh );
	}
	return array(
		'error'    => get_class( $e ),
		'message'  => $e->getMessage(),
		'db_errno' => $errno,
	);
}

$swh_race_spec = json_decode( (string) stream_get_contents( STDIN ), true );
if ( ! is_array( $swh_race_spec ) || ! is_string( $swh_race_spec['config'] ?? null ) || ! is_string( $swh_race_spec['callable'] ?? null )
	|| ! is_string( $swh_race_spec['lock'] ?? null ) || ! is_array( $swh_race_spec['args'] ?? null ) ) {
	fwrite( STDERR, "race-child.php: bad spec on stdin\n" );
	exit( 2 );
}

$swh_root      = dirname( __DIR__, 3 );
$swh_tests_dir = $swh_root . '/vendor/wp-phpunit/wp-phpunit';

// The same steps as tests/Integration/bootstrap.php and wp-phpunit's
// includes/bootstrap.php, minus the install (which drops every table) and
// _delete_all_posts(): the parent's data must survive.
require_once $swh_root . '/vendor/autoload.php';
require $swh_race_spec['config'];
require_once $swh_tests_dir . '/includes/functions.php';

tests_reset__SERVER();
define( 'WP_TESTS_TABLE_PREFIX', $table_prefix );
define( 'DIR_TESTDATA', $swh_tests_dir . '/data' );
define( 'DIR_TESTROOT', $swh_tests_dir );
define( 'WP_LANG_DIR', (string) realpath( DIR_TESTDATA . '/languages' ) );
define( 'DISABLE_WP_CRON', true );
define( 'WP_MEMORY_LIMIT', -1 );
define( 'WP_MAX_MEMORY_LIMIT', -1 );
$_SERVER['PHP_SELF'] = '/index.php';
$PHP_SELF            = '/index.php';

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $swh_root ) {
		require $swh_root . '/simple-wp-helpdesk/simple-wp-helpdesk.php';
	}
);
tests_add_filter( 'automatic_updater_disabled', '__return_true' );
tests_add_filter( 'async_update_translation', '__return_false' );

require_once ABSPATH . 'wp-settings.php';

// Test classes (the usual home of the race sides) extend WP_UnitTestCase.
if ( version_compare( tests_get_phpunit_version(), '6.0', '>=' ) ) {
	require $swh_tests_dir . '/includes/phpunit6/compat.php';
}
require $swh_tests_dir . '/includes/phpunit-adapter-testcase.php';
require $swh_tests_dir . '/includes/abstract-testcase.php';
require $swh_tests_dir . '/includes/testcase.php';

try {
	list( $swh_race_class ) = explode( '::', $swh_race_spec['callable'], 2 );
	$swh_race_file          = $swh_race_spec['file'] ?? '';
	if ( ! class_exists( $swh_race_class ) && is_string( $swh_race_file ) && '' !== $swh_race_file ) {
		require_once $swh_race_file;
	}
	if ( ! is_callable( $swh_race_spec['callable'] ) ) {
		throw new InvalidArgumentException( 'race-child.php: not callable here: ' . $swh_race_spec['callable'] );
	}

	$swh_race_got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $swh_race_spec['lock'], 10 ) );
	if ( '1' !== (string) $swh_race_got ) {
		throw new RuntimeException( 'race-child.php: timed out waiting on the barrier ' . $swh_race_spec['lock'] );
	}
	// Let the other side through at once: the barrier only lines up the start.
	$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $swh_race_spec['lock'] ) );
} catch ( Throwable $e ) {
	swh_race_emit(
		array(
			'ok'    => false,
			'error' => swh_race_error( $e ),
		)
	);
}

try {
	$swh_race_result = call_user_func_array( $swh_race_spec['callable'], array_values( $swh_race_spec['args'] ) );
} catch ( Throwable $e ) {
	swh_race_emit(
		array(
			'ok'    => false,
			'error' => swh_race_error( $e ),
		)
	);
}

swh_race_emit(
	array(
		'ok'     => true,
		'result' => $swh_race_result,
	)
);
