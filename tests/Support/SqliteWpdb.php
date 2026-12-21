<?php
/**
 * A $wpdb that runs the plugin's real SQL against an in-memory SQLite copy of
 * the posts and postmeta tables, and records every query.
 *
 * It proves what the statements select and change. `SET autocommit = 0` opens a SQLite transaction that
 * COMMIT and ROLLBACK end; `SET autocommit = 1` does nothing. It cannot prove MySQL
 * locking, strict modes or post status registration; those were checked once
 * against real WordPress. Queries on the options table go to {@see FakeWpdb}.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

final class SqliteWpdb {

	public string $posts    = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public string $options  = 'wp_options';

	public string $term_relationships = 'wp_term_relationships';
	public string $term_taxonomy      = 'wp_term_taxonomy';

	public string $comments    = 'wp_comments';
	public string $commentmeta = 'wp_commentmeta';

	/** Error of the last statement, '' when it worked. Like core, every statement resets it. */
	public string $last_error = '';

	/** @var (callable(string): bool)|null Statements for which this returns true fail the way a database error does. */
	public $fails = null;

	/** @var (callable(): array<int, array<string, mixed>>)|null Comment meta by comment ID, copied into the table before each query on it. */
	public $comment_meta = null;

	/** @var array<int, string> Every statement, placeholders filled in. */
	public array $queries = array();

	/** @var (callable(string): void)|null Runs before each statement, to act as another process. */
	public $before_query = null;

	/** How many times the connection was closed and opened again. */
	public int $reconnects = 0;

	/** What db_connect() returns. */
	public bool $connects = true;

	/** @var object|null The connection: tests give it an `errno` to stand for the last statement's MySQL error number. */
	public ?object $dbh = null;

	public \PDO $pdo;

	private FakeWpdb $option_queries;

	/** @var array<int, string> First column of the last SELECT sent through query(). */
	private array $last_result = array();

	public function __construct( OptionStore $store ) {
		$this->option_queries = new FakeWpdb( $store );
		$this->pdo            = new \PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		$this->pdo->setAttribute( \PDO::ATTR_STRINGIFY_FETCHES, true );
		$this->pdo->exec( "CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY AUTOINCREMENT, post_author INTEGER DEFAULT 0, post_date TEXT DEFAULT '', post_date_gmt TEXT DEFAULT '', post_content TEXT DEFAULT '', post_title TEXT DEFAULT '', post_status TEXT DEFAULT 'publish', post_name TEXT DEFAULT '', post_modified TEXT DEFAULT '', post_modified_gmt TEXT DEFAULT '', post_parent INTEGER DEFAULT 0, post_type TEXT DEFAULT 'post', comment_status TEXT DEFAULT '', ping_status TEXT DEFAULT '' )" );
		$this->pdo->exec( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
		$this->pdo->exec( 'CREATE TABLE wp_commentmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, comment_id INTEGER, meta_key TEXT, meta_value TEXT )' );
	}

	/** Drops the connection (the stand-in keeps its data: it is the server that rolls an open transaction back). */
	public function close(): bool {
		return true;
	}

	/** Opens the connection again. */
	public function db_connect( bool $allow_bail = true ): bool {
		++$this->reconnects;
		return $this->connects;
	}

	/** Like core: returns the previous setting. */
	public function suppress_errors( bool $suppress = true ): bool {
		return false;
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/** @param mixed ...$args Values for %d and %s. */
	public function prepare( string $query, ...$args ): string {
		return (string) preg_replace_callback(
			'/%[ds]/',
			function ( $m ) use ( &$args ) {
				$value = array_shift( $args );
				return '%d' === $m[0] ? (string) (int) $value : $this->pdo->quote( (string) $value );
			},
			$query
		);
	}

	/** @return int|false Rows affected, or found by a SELECT. */
	public function query( string $sql ) {
		$this->last_result = array();
		if ( str_contains( $sql, $this->options ) ) {
			$this->queries[]  = $sql;
			$this->last_error = '';
			if ( null !== $this->fails && ( $this->fails )( $sql ) ) {
				$this->last_error = 'simulated database error';
				return false;
			}
			$rows             = $this->option_queries->query( $sql );
			$this->last_error = $this->option_queries->last_error;
			return $rows;
		}
		if ( str_starts_with( $sql, "UPDATE {$this->comments} " ) ) {
			return 0; // The upgrade routine's multi-table UPDATE is MySQL only.
		}
		// SQLite has no DUAL table: a SELECT without FROM does the same.
		$sql    = str_replace( ' FROM DUAL', '', $sql );
		$result = $this->run( $sql );
		if ( null !== $result && str_starts_with( $sql, 'SELECT' ) ) {
			$this->last_result = $result->fetchAll( \PDO::FETCH_COLUMN );
			return count( $this->last_result );
		}
		return null === $result ? false : $result->rowCount();
	}

	/**
	 * @param string|null $sql Null reads the result of the last query(), like core.
	 * @return array<int, string>
	 */
	public function get_col( ?string $sql = null ): array {
		if ( null === $sql ) {
			return $this->last_result;
		}
		if ( str_contains( $sql, $this->options ) ) {
			return $this->option_read( fn( FakeWpdb $db ) => $db->get_col( $sql ), $sql, array() );
		}
		$result = $this->run( $sql );
		return null === $result ? array() : $result->fetchAll( \PDO::FETCH_COLUMN );
	}

	/** @return string|null */
	public function get_var( string $sql ) {
		if ( str_contains( $sql, $this->options ) ) {
			return $this->option_read( fn( FakeWpdb $db ) => $db->get_var( $sql ), $sql, null );
		}
		$result = $this->run( $sql );
		$value  = null === $result ? false : $result->fetchColumn();
		return false === $value ? null : $value;
	}

	/** @return object|null */
	public function get_row( string $sql ) {
		$result = $this->run( $sql );
		$row    = null === $result ? false : $result->fetch( \PDO::FETCH_OBJ );
		return false === $row ? null : $row;
	}

	/** @return array<int, object> */
	public function get_results( string $sql ): array {
		$result = $this->run( $sql );
		return null === $result ? array() : $result->fetchAll( \PDO::FETCH_OBJ );
	}

	/**
	 * Write straight to a table, as another process or a fixture would.
	 *
	 * @param array<string, mixed> $row Column values.
	 */
	public function seed( string $table, array $row ): int {
		$columns   = implode( ', ', array_keys( $row ) );
		$statement = $this->pdo->prepare( "INSERT INTO $table ( $columns ) VALUES ( " . implode( ', ', array_fill( 0, count( $row ), '?' ) ) . ' )' );
		$statement->execute( array_values( $row ) );
		return (int) $this->pdo->lastInsertId();
	}

	/** @return array<int, string> Statements that start with the given text. */
	public function queries_like( string $start ): array {
		return array_values( array_filter( $this->queries, fn( $q ) => 0 === strpos( $q, $start ) ) );
	}

	/**
	 * A read of the options table, answered from the option store. `$fails` applies to it too.
	 *
	 * @param callable(FakeWpdb): mixed $read     Asks the option store.
	 * @param mixed                     $on_error What a failed query returns.
	 * @return mixed
	 */
	private function option_read( callable $read, string $sql, $on_error ) {
		$this->queries[]  = $sql;
		$this->last_error = '';
		if ( null !== $this->fails && ( $this->fails )( $sql ) ) {
			$this->last_error = 'simulated database error';
			return $on_error;
		}
		$result           = $read( $this->option_queries );
		$this->last_error = $this->option_queries->last_error;
		return $result;
	}

	/** Null stands for a database error. */
	private function run( string $sql ): ?\PDOStatement {
		if ( null !== $this->before_query ) {
			( $this->before_query )( $sql );
		}
		$this->queries[]  = $sql;
		$this->last_error = '';
		if ( null !== $this->fails && ( $this->fails )( $sql ) ) {
			$this->last_error = 'simulated database error';
			return null;
		}
		if ( null !== $this->comment_meta && str_contains( $sql, $this->commentmeta ) ) {
			$this->pdo->exec( 'DELETE FROM wp_commentmeta' );
			foreach ( ( $this->comment_meta )() as $comment_id => $meta ) {
				foreach ( $meta as $key => $value ) {
					$this->seed( 'wp_commentmeta', array( 'comment_id' => $comment_id, 'meta_key' => $key, 'meta_value' => is_scalar( $value ) ? (string) $value : serialize( $value ) ) );
				}
			}
		}
		$control = self::transaction_control( $sql );
		if ( null !== $control ) {
			// Like the server: the statement is recorded above, ROLLBACK and COMMIT outside a transaction do nothing.
			if ( 'BEGIN' === $control && ! $this->pdo->inTransaction() ) {
				$this->pdo->beginTransaction();
			} elseif ( 'COMMIT' === $control && $this->pdo->inTransaction() ) {
				$this->pdo->commit();
			} elseif ( 'ROLLBACK' === $control && $this->pdo->inTransaction() ) {
				$this->pdo->rollBack();
			}
			return $this->pdo->query( 'SELECT 1' );
		}
		return $this->pdo->query( $sql );
	}

	/** BEGIN for `SET autocommit = 0`, COMMIT, ROLLBACK, and NOOP for `SET autocommit = 1`; null for any other statement. */
	private static function transaction_control( string $sql ): ?string {
		switch ( $sql ) {
			case 'SET autocommit = 0':
				return 'BEGIN';
			case 'SET autocommit = 1':
				return 'NOOP';
			case 'COMMIT':
			case 'ROLLBACK':
				return $sql;
			default:
				return null;
		}
	}
}
