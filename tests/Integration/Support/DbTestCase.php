<?php
/**
 * Real-database race harness for integration tests.
 *
 * The stock WP_UnitTestCase wraps every test in a transaction it rolls back,
 * which a second connection can never see. DbTestCase turns that off (writes
 * commit for real), cleans up after itself, and gives a test two ways to race
 * plugin code against itself:
 *
 * - interleave(): deterministic. Just before the next query matching a regex,
 *   run a callback as "process B" on a second connection. No threads, no sleeps.
 * - run_pair(): true concurrency. Two child PHP processes, each with its own
 *   connection, released together by a GET_LOCK barrier. For deadlocks and
 *   lost updates that only show up under real parallelism.
 *
 * See tests/Integration/README.md, "Writing race tests".
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Support;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group db
 */
abstract class DbTestCase extends \WP_UnitTestCase {

	/**
	 * Marker that prefixes the result line a race-child.php process prints.
	 */
	public const RACE_RESULT_MARKER = 'SWH_RACE_RESULT ';

	/**
	 * Seconds run_pair() waits for both children to reach the barrier.
	 */
	private const BARRIER_WAIT_SECONDS = 30;

	/**
	 * Marker of the line a race-child.php prints when the harness itself
	 * failed (barrier timeout, side not callable). run_pair() throws on it.
	 */
	public const RACE_HARNESS_ERROR_MARKER = 'SWH_RACE_HARNESS_ERROR ';

	/**
	 * Seconds one run_pair() iteration may run after the barrier opens before
	 * both children are killed and the pair fails. Lower it in a test that
	 * needs a shorter bound.
	 *
	 * @var float
	 */
	protected float $race_timeout = 60.0;

	/**
	 * Post ids to delete in tear_down().
	 *
	 * @var list<int>
	 */
	private array $tracked_posts = array();

	/**
	 * Every swh_% row of the options table as set_up() found it, by name.
	 *
	 * @var array<string, array{option_value: string, autoload: string}>|null
	 */
	private ?array $option_snapshot = null;

	/**
	 * Tables switched to MyISAM, restored to InnoDB in tear_down().
	 *
	 * @var array<string, true>
	 */
	private array $myisam_tables = array();

	/**
	 * Registered interleaves: pattern, fired flag and the filter callback.
	 *
	 * @var list<array{pattern: string, fired: bool, filter: \Closure}>
	 */
	private array $interleaves = array();

	/**
	 * Lazily opened second wpdb.
	 *
	 * @var \wpdb|null
	 */
	private ?\wpdb $second = null;

	/**
	 * How deep we are inside on_second_connection() (interleaves ignore B's own queries).
	 *
	 * @var int
	 */
	private int $second_depth = 0;

	/**
	 * Named raw connections from connection().
	 *
	 * @var array<string, \mysqli>
	 */
	private array $connections = array();

	/**
	 * Raw connection that holds run_pair()'s barrier lock.
	 *
	 * @var \mysqli|null
	 */
	private ?\mysqli $barrier = null;

	/**
	 * No-op: the stock test case's rolled-back transaction would hide every
	 * write from a second connection. Writes in a DbTestCase commit for real.
	 */
	public function start_transaction(): void {
	}

	/**
	 * Snapshots every swh_% option row, so tear_down() can put the options
	 * swh_activate() created back exactly as they were.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->option_snapshot = $this->read_swh_options();
	}

	/**
	 * Restores engines, deletes tracked posts, restores the swh_% options to
	 * the set_up() snapshot, closes
	 * the extra connections, then runs the stock tear_down. Each cleanup step
	 * is guarded, so one failure does not skip the rest; failures are thrown
	 * after the stock tear_down. Fails the test if an interleave() never fired.
	 *
	 * @throws \RuntimeException When a cleanup step failed.
	 */
	public function tear_down(): void {
		global $wpdb;

		$unfired = $this->unfired();
		$errors  = array();
		$guard   = static function ( string $step, callable $fn ) use ( &$errors ): void {
			try {
				$fn();
			} catch ( \Throwable $e ) {
				$errors[] = array( $step, $e );
			}
		};

		foreach ( $this->interleaves as $interleave ) {
			remove_filter( 'query', $interleave['filter'], PHP_INT_MAX );
		}
		$this->interleaves = array();

		foreach ( array_keys( $this->myisam_tables ) as $table ) {
			$guard( "restore InnoDB on $table", fn() => $this->alter_engine( $table, 'InnoDB' ) );
		}
		$this->myisam_tables = array();

		foreach ( $this->tracked_posts as $post_id ) {
			$guard( "delete post $post_id", static fn() => wp_delete_post( $post_id, true ) );
		}
		$this->tracked_posts = array();

		$guard(
			'restore swh_% options',
			fn() => $this->restore_swh_options()
		);

		if ( null !== $this->second ) {
			$second = $this->second;
			$guard( 'close the second wpdb', static fn() => $second->close() );
			$this->second = null;
		}
		foreach ( $this->connections as $name => $connection ) {
			$guard( "close connection('$name')", static fn() => $connection->close() );
		}
		$this->connections = array();
		if ( null !== $this->barrier ) {
			$barrier = $this->barrier;
			$guard( 'close the barrier connection', static fn() => $barrier->close() );
			$this->barrier = null;
		}

		parent::tear_down();

		if ( array() !== $errors ) {
			$lines = array();
			foreach ( $errors as list( $step, $e ) ) {
				$lines[] = "$step: " . get_class( $e ) . ': ' . $e->getMessage();
			}
			if ( array() !== $unfired ) {
				$lines[] = 'interleave() never fired for: ' . implode( ', ', $unfired );
			}
			throw new \RuntimeException( "DbTestCase::tear_down() cleanup failed:\n" . implode( "\n", $lines ), 0, $errors[0][1] );
		}
		if ( array() !== $unfired ) {
			$this->fail( 'interleave() never fired for: ' . implode( ', ', $unfired ) );
		}
	}

	/**
	 * Every swh_% row of the options table, by name.
	 *
	 * @return array<string, array{option_value: string, autoload: string}>
	 * @throws \RuntimeException When the read fails.
	 */
	private function read_swh_options(): array {
		global $wpdb;

		$rows = $wpdb->get_results(
			$wpdb->prepare( "SELECT option_name, option_value, autoload FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name", $wpdb->esc_like( 'swh_' ) . '%' ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			throw new \RuntimeException( 'Could not read the swh_% options: ' . $wpdb->last_error );
		}
		$options = array();
		foreach ( $rows as $row ) {
			$options[ (string) $row['option_name'] ] = array(
				'option_value' => (string) $row['option_value'],
				'autoload'     => (string) $row['autoload'],
			);
		}
		return $options;
	}

	/**
	 * Puts the swh_% options back to the set_up() snapshot: deletes the ones
	 * the test added, writes back the ones it changed or deleted, then clears
	 * the option caches. Every row is attempted; failures are thrown together.
	 *
	 * @throws \RuntimeException When a write failed.
	 */
	private function restore_swh_options(): void {
		global $wpdb;

		if ( null === $this->option_snapshot ) {
			return;
		}
		$snapshot = $this->option_snapshot;
		$current  = $this->read_swh_options();
		$failed   = array();
		$touched  = array();

		foreach ( array_diff_key( $current, $snapshot ) as $name => $row ) {
			$touched[] = $name;
			if ( false === $wpdb->delete( $wpdb->options, array( 'option_name' => $name ) ) ) {
				$failed[] = "delete $name: {$wpdb->last_error}";
			}
		}
		foreach ( $snapshot as $name => $row ) {
			if ( ! isset( $current[ $name ] ) ) {
				$touched[] = $name;
				if ( false === $wpdb->insert( $wpdb->options, array( 'option_name' => $name ) + $row ) ) {
					$failed[] = "re-insert $name: {$wpdb->last_error}";
				}
			} elseif ( $current[ $name ] !== $row ) {
				$touched[] = $name;
				if ( false === $wpdb->update( $wpdb->options, $row, array( 'option_name' => $name ) ) ) {
					$failed[] = "write back $name: {$wpdb->last_error}";
				}
			}
		}

		foreach ( $touched as $name ) {
			wp_cache_delete( $name, 'options' );
		}
		wp_cache_delete( 'alloptions', 'options' );
		wp_cache_delete( 'notoptions', 'options' );

		if ( array() !== $failed ) {
			throw new \RuntimeException( implode( '; ', $failed ) );
		}
	}

	/**
	 * Registers a post for cleanup in tear_down().
	 *
	 * @param int $id Post id.
	 * @return int The same id.
	 */
	public function track_post( int $id ): int {
		$this->tracked_posts[] = $id;
		return $id;
	}

	/**
	 * A second wpdb: its own socket, autocommit on, same database, prefix and table names.
	 */
	public function second_wpdb(): \wpdb {
		global $wpdb;

		if ( null === $this->second ) {
			$second = new \wpdb( DB_USER, DB_PASSWORD, DB_NAME, DB_HOST );
			$second->set_prefix( $wpdb->base_prefix );
			$second->show_errors( (bool) $wpdb->show_errors );
			$this->second = $second;
		}
		return $this->second;
	}

	/**
	 * Runs $fn as "process B": $GLOBALS['wpdb'] is second_wpdb() and the object
	 * cache starts empty. Both are put back in finally, even when $fn throws.
	 * A's object cache comes back as it was, as another process's writes
	 * would leave it: call wp_cache_flush() before reading B's writes through
	 * cached APIs.
	 *
	 * @param callable $fn Code to run on connection B.
	 * @return mixed What $fn returns.
	 */
	public function on_second_connection( callable $fn ) {
		$primary = $GLOBALS['wpdb'];
		$cache   = $GLOBALS['wp_object_cache'];

		$GLOBALS['wpdb']            = $this->second_wpdb();
		$GLOBALS['wp_object_cache'] = clone $cache;
		wp_cache_flush();
		++$this->second_depth;
		try {
			return $fn();
		} finally {
			--$this->second_depth;
			$GLOBALS['wpdb']            = $primary;
			$GLOBALS['wp_object_cache'] = $cache;
		}
	}

	/**
	 * One-shot race point: just before the next $wpdb query (on connection A)
	 * matching $sql_regex, runs $other through on_second_connection(). $other
	 * receives the matched SQL as its only argument.
	 *
	 * @param string   $sql_regex A preg pattern, delimiters included.
	 * @param callable $other     Process B's code.
	 * @throws \InvalidArgumentException When the pattern does not compile.
	 */
	public function interleave( string $sql_regex, callable $other ): void {
		if ( false === preg_match( $sql_regex, '' ) ) {
			throw new \InvalidArgumentException( "interleave(): not a valid regex: $sql_regex" );
		}

		$index  = count( $this->interleaves );
		$filter = function ( $query ) use ( $index, $sql_regex, $other ) {
			if ( $this->interleaves[ $index ]['fired'] || $this->second_depth > 0 || ! is_string( $query ) || 1 !== preg_match( $sql_regex, $query ) ) {
				return $query;
			}
			$this->interleaves[ $index ]['fired'] = true;
			remove_filter( 'query', $this->interleaves[ $index ]['filter'], PHP_INT_MAX );
			$this->on_second_connection( static fn() => $other( $query ) );
			return $query;
		};

		$this->interleaves[] = array(
			'pattern' => $sql_regex,
			'fired'   => false,
			'filter'  => $filter,
		);
		add_filter( 'query', $filter, PHP_INT_MAX );
	}

	/**
	 * The interleave() patterns registered in this test that have not fired yet.
	 *
	 * @return list<string>
	 */
	public function unfired(): array {
		$unfired = array();
		foreach ( $this->interleaves as $interleave ) {
			if ( ! $interleave['fired'] ) {
				$unfired[] = $interleave['pattern'];
			}
		}
		return $unfired;
	}

	/**
	 * Switches tables to MyISAM (no transactions); tear_down() switches them back.
	 *
	 * @param string ...$tables Full table names, e.g. $wpdb->postmeta.
	 */
	public function use_myisam( string ...$tables ): void {
		foreach ( $tables as $table ) {
			$this->myisam_tables[ $table ] = true;
			$this->alter_engine( $table, 'MyISAM' );
		}
	}

	/**
	 * The storage engine of a table in the current database.
	 *
	 * @param string $table Full table name.
	 * @throws \RuntimeException When the table does not exist.
	 */
	public function table_engine( string $table ): string {
		global $wpdb;

		$engine = $wpdb->get_var(
			$wpdb->prepare( 'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $table )
		);
		if ( ! is_string( $engine ) ) {
			throw new \RuntimeException( "table_engine(): no table $table in the current database" );
		}
		return $engine;
	}

	/**
	 * The database server under test, from SELECT VERSION().
	 *
	 * @return array{vendor: 'mysql'|'mariadb', version: string}
	 */
	public function server_info(): array {
		global $wpdb;

		$raw     = (string) $wpdb->get_var( 'SELECT VERSION()' );
		$version = preg_match( '/^\d+(?:\.\d+)*/', $raw, $m ) ? $m[0] : $raw;
		return array(
			'vendor'  => false !== stripos( $raw, 'mariadb' ) ? 'mariadb' : 'mysql',
			'version' => $version,
		);
	}

	/**
	 * Skips the test, naming the engine, when the table is not InnoDB.
	 *
	 * @param string $table Full table name.
	 */
	public function skip_unless_innodb( string $table ): void {
		$engine = $this->table_engine( $table );
		if ( 0 !== strcasecmp( 'InnoDB', $engine ) ) {
			$this->markTestSkipped( "$table uses the $engine engine, not InnoDB" );
		}
	}

	/**
	 * True concurrency: runs $a and $b at the same moment in two child PHP
	 * processes (tests/Integration/Support/race-child.php), each with its own
	 * WordPress and connection, $iterations times.
	 *
	 * $a and $b must be public static methods named as a 'Class::method'
	 * string (or array( Class, method )): closures cannot cross into a child.
	 * Each is called with $args (JSON round-tripped) and its return value
	 * comes back JSON-decoded. A side that throws comes back as
	 * array( 'error' => class, 'message' => ..., 'db_errno' => int ).
	 * $reset runs alone in this process before each iteration.
	 *
	 * @param callable          $a          Side A.
	 * @param callable          $b          Side B.
	 * @param int               $iterations How many times to race.
	 * @param callable|null     $reset      Runs before each iteration, in this process.
	 * @param array<int, mixed> $args       Arguments for both sides; must survive JSON.
	 * @return list<array{0: mixed, 1: mixed}>
	 * @throws \InvalidArgumentException When a side is not a static method.
	 * @throws \RuntimeException When a child cannot start or reach the barrier.
	 */
	public function run_pair( callable $a, callable $b, int $iterations, ?callable $reset = null, array $args = array() ): array {
		$sides = array( $this->race_target( $a ), $this->race_target( $b ) );
		$json  = json_encode( array_values( $args ), JSON_THROW_ON_ERROR );

		$results = array();
		for ( $i = 0; $i < $iterations; $i++ ) {
			if ( null !== $reset ) {
				$reset();
			}
			$results[] = $this->race_once( $sides, $json, sprintf( 'swh_race_%d_%d', getmypid(), $i ) );
		}
		return $results;
	}

	/**
	 * An extra raw connection (autocommit on), cached by name, closed in tear_down().
	 *
	 * @param string $name Cache key.
	 */
	public function connection( string $name ): \mysqli {
		if ( ! isset( $this->connections[ $name ] ) ) {
			$this->connections[ $name ] = $this->open_mysqli();
		}
		return $this->connections[ $name ];
	}

	/**
	 * Runs ALTER TABLE ... ENGINE= on a validated table name.
	 *
	 * @param string $table  Full table name.
	 * @param string $engine MyISAM or InnoDB.
	 * @throws \InvalidArgumentException When the table name is unsafe.
	 * @throws \RuntimeException When the ALTER fails.
	 */
	private function alter_engine( string $table, string $engine ): void {
		global $wpdb;

		if ( 1 !== preg_match( '/^[A-Za-z0-9_]+$/', $table ) ) {
			throw new \InvalidArgumentException( "Not a table name: $table" );
		}
		if ( false === $wpdb->query( "ALTER TABLE `$table` ENGINE=$engine" ) ) {
			throw new \RuntimeException( "ALTER TABLE $table ENGINE=$engine failed: {$wpdb->last_error}" );
		}
	}

	/**
	 * Opens a raw mysqli to the test database with autocommit on.
	 *
	 * @throws \RuntimeException When the connection fails.
	 */
	private function open_mysqli(): \mysqli {
		global $wpdb;

		$parsed = $wpdb->parse_db_host( DB_HOST );
		if ( false === $parsed ) {
			throw new \RuntimeException( 'DB_HOST could not be parsed' );
		}
		list( $host, $port, $socket, $is_ipv6 ) = $parsed;
		if ( $is_ipv6 && is_string( $host ) ) {
			$host = "[$host]";
		}

		$mysqli = mysqli_init();
		if ( false === $mysqli ) {
			throw new \RuntimeException( 'mysqli_init() failed' );
		}
		$ok = @$mysqli->real_connect( $host, DB_USER, DB_PASSWORD, DB_NAME, null === $port ? null : (int) $port, $socket ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- the failure is thrown below.
		if ( ! $ok ) {
			throw new \RuntimeException( 'Extra connection failed: ' . $mysqli->connect_error );
		}
		$mysqli->set_charset( 'utf8mb4' );
		$mysqli->autocommit( true );
		return $mysqli;
	}

	/**
	 * Validates a run_pair() side and finds the file that declares it.
	 *
	 * @param callable $fn The side.
	 * @return array{callable: string, file: string}
	 * @throws \InvalidArgumentException When it is not a named public static method.
	 */
	private function race_target( callable $fn ): array {
		if ( is_string( $fn ) && str_contains( $fn, '::' ) ) {
			list( $class, $method ) = explode( '::', $fn, 2 );
		} elseif ( is_array( $fn ) && is_string( $fn[0] ) && is_string( $fn[1] ) ) {
			list( $class, $method ) = $fn;
		} else {
			throw new \InvalidArgumentException( "run_pair() needs a static 'Class::method' string: closures and objects cannot cross into a child process." );
		}

		$ref = new \ReflectionMethod( $class, $method );
		if ( ! $ref->isStatic() || ! $ref->isPublic() || $ref->getDeclaringClass()->isAnonymous() ) {
			throw new \InvalidArgumentException( "run_pair(): $class::$method must be a public static method of a named class." );
		}
		$class_ref = new \ReflectionClass( $class );
		return array(
			'callable' => $class_ref->getName() . '::' . $method,
			'file'     => (string) $class_ref->getFileName(),
		);
	}

	/**
	 * One run_pair() iteration: hold the barrier, start both children, wait
	 * until both are blocked on it, release, collect within $race_timeout.
	 *
	 * @param array{0: array{callable: string, file: string}, 1: array{callable: string, file: string}} $sides Both sides.
	 * @param string                                                                                    $args  JSON args.
	 * @param string                                                                                    $lock  Barrier lock name.
	 * @return array{0: mixed, 1: mixed}
	 * @throws \RuntimeException When the barrier or a child fails, or the pair overruns.
	 */
	private function race_once( array $sides, string $args, string $lock ): array {
		if ( null === $this->barrier ) {
			$this->barrier = $this->open_mysqli();
		}
		$barrier = $this->barrier;
		$quoted  = "'" . $barrier->real_escape_string( $lock ) . "'";

		if ( '1' !== $this->scalar( $barrier, "SELECT GET_LOCK($quoted, 0)" ) ) {
			throw new \RuntimeException( "run_pair(): could not take the barrier lock $lock" );
		}

		$children = array();
		try {
			foreach ( $sides as $side ) {
				$children[] = $this->spawn_child( $side, $args, $lock );
			}
			$this->wait_for_barrier( $barrier, $quoted, $children );
		} catch ( \Throwable $e ) {
			$this->scalar( $barrier, "SELECT RELEASE_LOCK($quoted)" );
			$this->kill_children( $children );
			throw $e;
		}

		if ( '1' !== $this->scalar( $barrier, "SELECT RELEASE_LOCK($quoted)" ) ) {
			$this->kill_children( $children );
			throw new \RuntimeException( "run_pair(): could not release the barrier lock $lock" );
		}

		$this->read_children( $children, microtime( true ) + $this->race_timeout );
		return array( $this->child_result( $children[0] ), $this->child_result( $children[1] ) );
	}

	/**
	 * First column of the first row, as a string ('' when there is none).
	 *
	 * @param \mysqli $mysqli Connection.
	 * @param string  $sql    Query.
	 */
	private function scalar( \mysqli $mysqli, string $sql ): string {
		$res = $mysqli->query( $sql );
		if ( ! $res instanceof \mysqli_result ) {
			return '';
		}
		$row = $res->fetch_row();
		return null === $row || null === $row[0] ? '' : (string) $row[0];
	}

	/**
	 * Starts one race-child.php process and hands it its spec on stdin.
	 *
	 * @param array{callable: string, file: string} $side Side to run.
	 * @param string                                $args JSON args.
	 * @param string                                $lock Barrier lock name.
	 * @return array{proc: resource, stdout: resource, stderr: string, out: string, open: bool}
	 * @throws \RuntimeException When the process cannot start.
	 */
	private function spawn_child( array $side, string $args, string $lock ): array {
		$stderr = (string) tempnam( sys_get_temp_dir(), 'swh-race-' );
		$spec   = json_encode(
			array(
				'config'          => WP_TESTS_CONFIG_FILE_PATH,
				'callable'        => $side['callable'],
				'file'            => $side['file'],
				'args'            => json_decode( $args, true ),
				'lock'            => $lock,
				'barrier_timeout' => self::BARRIER_WAIT_SECONDS,
			),
			JSON_THROW_ON_ERROR
		);

		$pipes = array();
		$proc  = proc_open(
			array( PHP_BINARY, __DIR__ . '/race-child.php' ),
			array(
				0 => array( 'pipe', 'r' ),
				1 => array( 'pipe', 'w' ),
				2 => array( 'file', $stderr, 'w' ),
			),
			$pipes
		);
		if ( ! is_resource( $proc ) ) {
			throw new \RuntimeException( 'run_pair(): could not start race-child.php' );
		}
		fwrite( $pipes[0], $spec );
		fclose( $pipes[0] );
		stream_set_blocking( $pipes[1], false );

		return array(
			'proc'   => $proc,
			'stdout' => $pipes[1],
			'stderr' => $stderr,
			'out'    => '',
			'open'   => true,
		);
	}

	/**
	 * Polls until both children are blocked in GET_LOCK on the barrier,
	 * draining their stdout meanwhile.
	 *
	 * @param \mysqli                                                                                $barrier  Barrier connection.
	 * @param string                                                                                 $quoted   Quoted lock name.
	 * @param list<array{proc: resource, stdout: resource, stderr: string, out: string, open: bool}> $children The children.
	 * @throws \RuntimeException When a child exits early or the wait times out.
	 */
	private function wait_for_barrier( \mysqli $barrier, string $quoted, array &$children ): void {
		$deadline = microtime( true ) + self::BARRIER_WAIT_SECONDS;
		$sql      = 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() '
			. "AND INSTR(INFO, 'GET_LOCK') > 0 AND INSTR(INFO, $quoted) > 0";

		while ( true ) {
			if ( 2 <= (int) $this->scalar( $barrier, $sql ) ) {
				return;
			}
			foreach ( $children as $i => $child ) {
				$this->drain( $children[ $i ] );
				$status = proc_get_status( $child['proc'] );
				if ( ! $status['running'] ) {
					$this->drain( $children[ $i ] );
					throw new \RuntimeException( "run_pair(): a child exited before the barrier.\n" . $this->child_diagnostics( $children[ $i ] ) );
				}
			}
			if ( microtime( true ) > $deadline ) {
				throw new \RuntimeException( 'run_pair(): the children did not reach the barrier within ' . self::BARRIER_WAIT_SECONDS . "s.\n" . $this->child_diagnostics( $children[0] ) . "\n" . $this->child_diagnostics( $children[1] ) );
			}
			usleep( 5000 );
		}
	}

	/**
	 * Reads whatever a child has written so far without blocking.
	 *
	 * @param array{proc: resource, stdout: resource, stderr: string, out: string, open: bool} $child The child.
	 */
	private function drain( array &$child ): void {
		if ( ! $child['open'] ) {
			return;
		}
		while ( true ) {
			$chunk = fread( $child['stdout'], 65536 );
			if ( false === $chunk || '' === $chunk ) {
				break;
			}
			$child['out'] .= $chunk;
		}
		if ( feof( $child['stdout'] ) ) {
			fclose( $child['stdout'] );
			$child['open'] = false;
		}
	}

	/**
	 * Reads both children's stdout together until both close it, then reaps
	 * them. Past the deadline both are killed and the pair fails.
	 *
	 * @param list<array{proc: resource, stdout: resource, stderr: string, out: string, open: bool}> $children The children.
	 * @param float                                                                                  $deadline microtime() limit.
	 * @throws \RuntimeException When the deadline passes.
	 */
	private function read_children( array &$children, float $deadline ): void {
		while ( true ) {
			$streams = array();
			foreach ( $children as $child ) {
				if ( $child['open'] ) {
					$streams[] = $child['stdout'];
				}
			}
			if ( array() === $streams ) {
				break;
			}
			$left = $deadline - microtime( true );
			if ( $left <= 0 ) {
				$diagnostics = $this->child_diagnostics( $children[0] ) . "\n" . ( isset( $children[1] ) ? $this->child_diagnostics( $children[1] ) : '' );
				$this->kill_children( $children );
				throw new \RuntimeException( sprintf( "run_pair(): the pair did not finish within %ss of the barrier opening; both children were killed.\n%s", $this->race_timeout, $diagnostics ) );
			}
			$write  = null;
			$except = null;
			stream_select( $streams, $write, $except, (int) $left, (int) ( ( $left - (int) $left ) * 1000000 ) );
			foreach ( $children as $i => $child ) {
				$this->drain( $children[ $i ] );
			}
		}
		foreach ( $children as $i => $child ) {
			$children[ $i ]['exit'] = proc_close( $child['proc'] );
		}
	}

	/**
	 * Kills and reaps children, deleting their stderr files.
	 *
	 * @param list<array{proc: resource, stdout: resource, stderr: string, out: string, open: bool}> $children The children.
	 */
	private function kill_children( array $children ): void {
		foreach ( $children as $child ) {
			if ( is_resource( $child['proc'] ) ) {
				proc_terminate( $child['proc'], 9 );
			}
			if ( $child['open'] && is_resource( $child['stdout'] ) ) {
				fclose( $child['stdout'] );
			}
			if ( is_resource( $child['proc'] ) ) {
				proc_close( $child['proc'] );
			}
			if ( is_file( $child['stderr'] ) ) {
				unlink( $child['stderr'] );
			}
		}
	}

	/**
	 * A reaped child's result: the side's decoded return value or its error entry.
	 *
	 * @param array{proc: resource, stdout: resource, stderr: string, out: string, open: bool, exit?: int} $child The child.
	 * @return mixed
	 * @throws \RuntimeException On a harness error or when the child printed no result.
	 */
	private function child_result( array $child ) {
		$result  = null;
		$harness = null;
		foreach ( explode( "\n", $child['out'] ) as $line ) {
			if ( str_starts_with( $line, self::RACE_RESULT_MARKER ) ) {
				$result = substr( $line, strlen( self::RACE_RESULT_MARKER ) );
			} elseif ( str_starts_with( $line, self::RACE_HARNESS_ERROR_MARKER ) ) {
				$harness = substr( $line, strlen( self::RACE_HARNESS_ERROR_MARKER ) );
			}
		}
		$exit = $child['exit'] ?? -1;
		if ( null !== $harness ) {
			throw new \RuntimeException( "run_pair(): race-child.php harness error (exit $exit): $harness\n" . $this->child_diagnostics( $child ) );
		}
		if ( null === $result ) {
			throw new \RuntimeException( "run_pair(): a child (exit $exit) printed no result.\n" . $this->child_diagnostics( $child ) );
		}
		if ( is_file( $child['stderr'] ) ) {
			unlink( $child['stderr'] );
		}

		$decoded = json_decode( $result, true, 512, JSON_THROW_ON_ERROR );
		if ( ! is_array( $decoded ) || ! array_key_exists( 'ok', $decoded ) ) {
			throw new \RuntimeException( "run_pair(): malformed child result: $result" );
		}
		return $decoded['ok'] ? ( $decoded['result'] ?? null ) : $decoded['error'];
	}

	/**
	 * A child's stdout and the tail of its stderr, for an exception message.
	 *
	 * @param array{proc: resource, stdout: resource, stderr: string, out: string, open: bool} $child The child.
	 */
	private function child_diagnostics( array $child ): string {
		$stderr = is_file( $child['stderr'] ) ? (string) file_get_contents( $child['stderr'] ) : '';
		return 'stdout: ' . substr( $child['out'], -2000 ) . "\nstderr: " . substr( $stderr, -2000 );
	}
}
