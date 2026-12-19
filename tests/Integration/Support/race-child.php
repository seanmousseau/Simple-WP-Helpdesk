<?php
/**
 * One side of DbTestCase::run_pair().
 *
 * Started by the parent test with proc_open(); reads a JSON spec on stdin:
 *   { "config": path to wp-tests-config.php, "callable": "Class::method",
 *     "file": file declaring Class, "args": [...], "lock": barrier lock name,
 *     "barrier_timeout": seconds }
 *
 * Boots the same WordPress test environment the parent's tests see (same
 * config, the plugin on muplugins_loaded, wp-phpunit's filters, mock mailer
 * and the WP_UnitTestCase die handler) WITHOUT re-installing it or deleting
 * any data, then blocks on SELECT GET_LOCK(lock) until the parent releases
 * the barrier, runs the callable with the args and prints one line:
 *   SWH_RACE_RESULT {"ok":true,"result":...}
 *   SWH_RACE_RESULT {"ok":false,"error":{"error":class,"message":...,"db_errno":int}}
 * When the harness itself fails (bad spec, side not callable, barrier
 * timeout) it prints SWH_RACE_HARNESS_ERROR {"message":...} and exits 3;
 * the parent throws on that instead of returning it as a side's result.
 *
 * Not a test file: phpunit never loads it (no Test suffix).
 *
 * @package Simple_WP_Helpdesk
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.GlobalVariablesOverride.Prohibited

if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

const SWH_RACE_RESULT_MARKER        = 'SWH_RACE_RESULT ';
const SWH_RACE_HARNESS_ERROR_MARKER = 'SWH_RACE_HARNESS_ERROR ';
const SWH_RACE_HARNESS_EXIT         = 3;

/**
 * Prints the side's result line and exits 0.
 *
 * @param array<string, mixed> $payload Result envelope.
 */
function swh_race_emit( array $payload ): void {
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
	fwrite( STDOUT, "\n" . SWH_RACE_RESULT_MARKER . $json . "\n" );
	exit( 0 );
}

/**
 * Prints a harness-error line and exits non-zero.
 *
 * @param string $message What went wrong.
 */
function swh_race_harness_error( string $message ): void {
	fwrite( STDOUT, "\n" . SWH_RACE_HARNESS_ERROR_MARKER . json_encode( array( 'message' => $message ), JSON_INVALID_UTF8_SUBSTITUTE ) . "\n" );
	exit( SWH_RACE_HARNESS_EXIT );
}

/**
 * The error entry for a throwable from a side. db_errno is the errno of the
 * side's LAST query (or the mysqli_sql_exception code).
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

/**
 * The die handler WP_UnitTestCase installs in set_up(): wp_die() throws.
 *
 * @param string|WP_Error $message The wp_die() message.
 * @param string          $title   The wp_die() title.
 * @param string|array    $args    The wp_die() arguments.
 * @throws WPDieException Always.
 */
function swh_race_wp_die_handler( $message, $title = '', $args = array() ) {
	if ( is_wp_error( $message ) ) {
		$message = $message->get_error_message();
	}
	if ( ! is_scalar( $message ) ) {
		$message = '0';
	}
	$code = is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 0;
	throw new WPDieException( (string) $message, $code );
}

$swh_race_spec = json_decode( (string) stream_get_contents( STDIN ), true );
if ( ! is_array( $swh_race_spec ) || ! is_string( $swh_race_spec['config'] ?? null ) || ! is_string( $swh_race_spec['callable'] ?? null )
	|| ! is_string( $swh_race_spec['lock'] ?? null ) || ! is_array( $swh_race_spec['args'] ?? null ) || ! is_int( $swh_race_spec['barrier_timeout'] ?? null ) ) {
	swh_race_harness_error( 'bad spec on stdin' );
}

$swh_root      = dirname( __DIR__, 3 );
$swh_tests_dir = $swh_root . '/vendor/wp-phpunit/wp-phpunit';

/*
 * Mirrors tests/Integration/bootstrap.php and wp-phpunit's
 * includes/bootstrap.php, minus the install (which drops every table),
 * _delete_all_posts() (the parent's data must survive) and the
 * PHPUnit-runner parts (argv parsing, group notices).
 */
require_once $swh_root . '/vendor/autoload.php';
require $swh_race_spec['config'];
require_once $swh_tests_dir . '/includes/functions.php';

tests_reset__SERVER();

define( 'WP_TESTS_TABLE_PREFIX', $table_prefix );
define( 'DIR_TESTDATA', $swh_tests_dir . '/data' );
define( 'DIR_TESTROOT', $swh_tests_dir );
define( 'WP_LANG_DIR', (string) realpath( DIR_TESTDATA . '/languages' ) );
if ( ! defined( 'WP_TESTS_FORCE_KNOWN_BUGS' ) ) {
	define( 'WP_TESTS_FORCE_KNOWN_BUGS', false );
}
define( 'DISABLE_WP_CRON', true );
define( 'WP_MEMORY_LIMIT', -1 );
define( 'WP_MAX_MEMORY_LIMIT', -1 );
define( 'REST_TESTS_IMPOSSIBLY_HIGH_NUMBER', 99999999 );

$PHP_SELF            = '/index.php';
$GLOBALS['PHP_SELF'] = '/index.php';
$_SERVER['PHP_SELF'] = '/index.php';

if ( ! defined( 'WP_DEFAULT_THEME' ) ) {
	define( 'WP_DEFAULT_THEME', 'default' );
}
$wp_theme_directories = array();
if ( file_exists( DIR_TESTDATA . '/themedir1' ) ) {
	$wp_theme_directories[] = DIR_TESTDATA . '/themedir1';
}

tests_add_filter(
	'muplugins_loaded',
	static function () use ( $swh_root ) {
		require $swh_root . '/simple-wp-helpdesk/simple-wp-helpdesk.php';
	}
);

$GLOBALS['_wp_die_disabled'] = false;
tests_add_filter( 'wp_die_handler', '_wp_die_handler_filter' );
tests_add_filter( 'wp_rest_server_class', '_wp_rest_server_class_filter' );
tests_add_filter( 'async_update_translation', '__return_false' );
tests_add_filter( 'automatic_updater_disabled', '__return_true' );

if ( isset( $GLOBALS['wp_tests_options'] ) ) {
	/**
	 * Same as wp-phpunit's wp_tests_options(): presets options from the config.
	 *
	 * @param mixed $value Unused.
	 * @return mixed
	 */
	function wp_tests_options( $value ) {
		$key = substr( current_filter(), strlen( 'pre_option_' ) );
		return $GLOBALS['wp_tests_options'][ $key ];
	}

	foreach ( array_keys( $GLOBALS['wp_tests_options'] ) as $swh_race_key ) {
		tests_add_filter( 'pre_option_' . $swh_race_key, 'wp_tests_options' );
	}
}

require_once ABSPATH . 'wp-settings.php';

// No real mail: the same capturing mailer the parent uses.
require_once $swh_tests_dir . '/includes/mock-mailer.php';
$phpmailer = new MockPHPMailer( true );

// Test classes (the usual home of the race sides) extend WP_UnitTestCase.
if ( version_compare( tests_get_phpunit_version(), '6.0', '>=' ) ) {
	require $swh_tests_dir . '/includes/phpunit6/compat.php';
}
require $swh_tests_dir . '/includes/phpunit-adapter-testcase.php';
require $swh_tests_dir . '/includes/abstract-testcase.php';
require $swh_tests_dir . '/includes/testcase.php';
require $swh_tests_dir . '/includes/testcase-rest-api.php';
require $swh_tests_dir . '/includes/exceptions.php';
require $swh_tests_dir . '/includes/spy-rest-server.php';

// What a test sees after WP_UnitTestCase::set_up(): wp_die() throws WPDieException.
add_filter(
	'wp_die_handler',
	static function () {
		return 'swh_race_wp_die_handler';
	}
);

list( $swh_race_class ) = explode( '::', $swh_race_spec['callable'], 2 );
$swh_race_file          = $swh_race_spec['file'] ?? '';
if ( ! class_exists( $swh_race_class ) && is_string( $swh_race_file ) && '' !== $swh_race_file ) {
	require_once $swh_race_file;
}
if ( ! is_callable( $swh_race_spec['callable'] ) ) {
	swh_race_harness_error( 'not callable here: ' . $swh_race_spec['callable'] );
}

$swh_race_got = $wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, %d)', $swh_race_spec['lock'], $swh_race_spec['barrier_timeout'] ) );
if ( '1' !== (string) $swh_race_got ) {
	swh_race_harness_error( 'timed out after ' . $swh_race_spec['barrier_timeout'] . 's waiting on the barrier ' . $swh_race_spec['lock'] );
}
// Let the other side through at once: the barrier only lines up the start.
$wpdb->query( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $swh_race_spec['lock'] ) );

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
