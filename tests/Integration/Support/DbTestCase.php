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
	 * Post ids to delete in tear_down().
	 *
	 * @var list<int>
	 */
	private array $tracked_posts = array();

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
	 * Restores engines, deletes tracked posts and every swh_% option, closes
	 * the extra connections, then runs the stock tear_down. Fails the test if
	 * an interleave() never fired.
	 */
	public function tear_down(): void {
		global $wpdb;

		$unfired = $this->unfired();

		try {
			foreach ( $this->interleaves as $interleave ) {
				remove_filter( 'query', $interleave['filter'], PHP_INT_MAX );
			}
			$this->interleaves = array();

			foreach ( array_keys( $this->myisam_tables ) as $table ) {
				$this->alter_engine( $table, 'InnoDB' );
			}
			$this->myisam_tables = array();

			foreach ( $this->tracked_posts as $post_id ) {
				wp_delete_post( $post_id, true );
			}
			$this->tracked_posts = array();

			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'swh_' ) . '%' ) );
			wp_cache_flush();

			if ( null !== $this->second ) {
				$this->second->close();
				$this->second = null;
			}
			foreach ( $this->connections as $connection ) {
				$connection->close();
			}
			$this->connections = array();
			if ( null !== $this->barrier ) {
				$this->barrier->close();
				$this->barrier = null;
			}
		} finally {
			parent::tear_down();
		}

		if ( array() !== $unfired ) {
			$this->fail( 'interleave() never fired for: ' . implode( ', ', $unfired ) );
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
	 * until both are blocked on it, release, collect.
	 *
	 * @param array{0: array{callable: string, file: string}, 1: array{callable: string, file: string}} $sides Both sides.
	 * @param string                                                                                    $args  JSON args.
	 * @param string                                                                                    $lock  Barrier lock name.
	 * @return array{0: mixed, 1: mixed}
	 * @throws \RuntimeException When the barrier or a child fails.
	 */
	private function race_once( array $sides, string $args, string $lock ): array {
		if ( null === $this->barrier ) {
			$this->barrier = $this->open_mysqli();
		}
		$barrier = $this->barrier;
		$quoted  = "'" . $barrier->real_escape_string( $lock ) . "'";

		$res = $barrier->query( "SELECT GET_LOCK($quoted, 0)" );
		if ( ! $res instanceof \mysqli_result || '1' !== (string) ( $res->fetch_row()[0] ?? '' ) ) {
			throw new \RuntimeException( "run_pair(): could not take the barrier lock $lock" );
		}

		$children = array();
		try {
			foreach ( $sides as $side ) {
				$children[] = $this->spawn_child( $side, $args, $lock );
			}
			$this->wait_for_barrier( $barrier, $quoted, $children );
		} catch ( \Throwable $e ) {
			foreach ( $children as $child ) {
				proc_terminate( $child['proc'] );
				fclose( $child['stdout'] );
				proc_close( $child['proc'] );
				if ( is_file( $child['stderr'] ) ) {
					unlink( $child['stderr'] );
				}
			}
			throw $e;
		} finally {
			$barrier->query( "SELECT RELEASE_LOCK($quoted)" );
		}

		return array( $this->collect_child( $children[0] ), $this->collect_child( $children[1] ) );
	}

	/**
	 * Starts one race-child.php process and hands it its spec on stdin.
	 *
	 * @param array{callable: string, file: string} $side Side to run.
	 * @param string                                $args JSON args.
	 * @param string                                $lock Barrier lock name.
	 * @return array{proc: resource, stdout: resource, stderr: string}
	 * @throws \RuntimeException When the process cannot start.
	 */
	private function spawn_child( array $side, string $args, string $lock ): array {
		$stderr = (string) tempnam( sys_get_temp_dir(), 'swh-race-' );
		$spec   = json_encode(
			array(
				'config'   => WP_TESTS_CONFIG_FILE_PATH,
				'callable' => $side['callable'],
				'file'     => $side['file'],
				'args'     => json_decode( $args, true ),
				'lock'     => $lock,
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

		return array(
			'proc'   => $proc,
			'stdout' => $pipes[1],
			'stderr' => $stderr,
		);
	}

	/**
	 * Polls until both children are blocked in GET_LOCK on the barrier.
	 *
	 * @param \mysqli                                                       $barrier  Barrier connection.
	 * @param string                                                        $quoted   Quoted lock name.
	 * @param list<array{proc: resource, stdout: resource, stderr: string}> $children The children.
	 * @throws \RuntimeException When a child exits early or the wait times out.
	 */
	private function wait_for_barrier( \mysqli $barrier, string $quoted, array $children ): void {
		$deadline = microtime( true ) + self::BARRIER_WAIT_SECONDS;
		$sql      = 'SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() '
			. "AND INSTR(INFO, 'GET_LOCK') > 0 AND INSTR(INFO, $quoted) > 0";

		while ( true ) {
			$res = $barrier->query( $sql );
			if ( $res instanceof \mysqli_result && 2 <= (int) ( $res->fetch_row()[0] ?? 0 ) ) {
				return;
			}
			foreach ( $children as $child ) {
				$status = proc_get_status( $child['proc'] );
				if ( ! $status['running'] ) {
					$output = (string) stream_get_contents( $child['stdout'] );
					throw new \RuntimeException( "run_pair(): a child exited before the barrier.\n" . $this->child_diagnostics( $output, $child['stderr'] ) );
				}
			}
			if ( microtime( true ) > $deadline ) {
				throw new \RuntimeException( 'run_pair(): the children did not reach the barrier within ' . self::BARRIER_WAIT_SECONDS . 's' );
			}
			usleep( 5000 );
		}
	}

	/**
	 * Reads a child's result line and reaps it.
	 *
	 * @param array{proc: resource, stdout: resource, stderr: string} $child The child.
	 * @return mixed The side's decoded return value, or its error entry.
	 * @throws \RuntimeException When the child printed no result.
	 */
	private function collect_child( array $child ) {
		$output = (string) stream_get_contents( $child['stdout'] );
		fclose( $child['stdout'] );
		$exit = proc_close( $child['proc'] );

		$line = null;
		foreach ( explode( "\n", $output ) as $candidate ) {
			if ( str_starts_with( $candidate, self::RACE_RESULT_MARKER ) ) {
				$line = substr( $candidate, strlen( self::RACE_RESULT_MARKER ) );
			}
		}
		if ( null === $line ) {
			throw new \RuntimeException( "run_pair(): a child (exit $exit) printed no result.\n" . $this->child_diagnostics( $output, $child['stderr'] ) );
		}
		$stderr_file = $child['stderr'];
		if ( is_file( $stderr_file ) ) {
			unlink( $stderr_file );
		}

		$decoded = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
		if ( ! is_array( $decoded ) || ! array_key_exists( 'ok', $decoded ) ) {
			throw new \RuntimeException( "run_pair(): malformed child result: $line" );
		}
		return $decoded['ok'] ? ( $decoded['result'] ?? null ) : $decoded['error'];
	}

	/**
	 * Stdout and the tail of stderr of a failed child, for the exception message.
	 *
	 * @param string $stdout      What the child printed.
	 * @param string $stderr_file Its stderr file (deleted here).
	 */
	private function child_diagnostics( string $stdout, string $stderr_file ): string {
		$stderr = is_file( $stderr_file ) ? (string) file_get_contents( $stderr_file ) : '';
		if ( is_file( $stderr_file ) ) {
			unlink( $stderr_file );
		}
		return 'stdout: ' . substr( $stdout, -2000 ) . "\nstderr: " . substr( $stderr, -2000 );
	}
}
