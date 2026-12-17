<?php
/**
 * A $wpdb that runs the plugin's real SQL against an in-memory SQLite copy of
 * the posts and postmeta tables, and records every query.
 *
 * It proves what the statements select and change. It cannot prove MySQL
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

	/** @var array<int, string> Every statement, placeholders filled in. */
	public array $queries = array();

	/** @var (callable(string): void)|null Runs before each statement, to act as another process. */
	public $before_query = null;

	public \PDO $pdo;

	private FakeWpdb $option_queries;

	public function __construct( OptionStore $store ) {
		$this->option_queries = new FakeWpdb( $store );
		$this->pdo            = new \PDO( 'sqlite::memory:' );
		$this->pdo->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		$this->pdo->setAttribute( \PDO::ATTR_STRINGIFY_FETCHES, true );
		$this->pdo->exec( "CREATE TABLE wp_posts ( ID INTEGER PRIMARY KEY AUTOINCREMENT, post_author INTEGER DEFAULT 0, post_date TEXT DEFAULT '', post_date_gmt TEXT DEFAULT '', post_content TEXT DEFAULT '', post_title TEXT DEFAULT '', post_status TEXT DEFAULT 'publish', post_name TEXT DEFAULT '', post_modified TEXT DEFAULT '', post_modified_gmt TEXT DEFAULT '', post_parent INTEGER DEFAULT 0, post_type TEXT DEFAULT 'post', comment_status TEXT DEFAULT '', ping_status TEXT DEFAULT '' )" );
		$this->pdo->exec( 'CREATE TABLE wp_postmeta ( meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT )' );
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

	/** @return int|false Rows affected. */
	public function query( string $sql ) {
		if ( str_contains( $sql, $this->options ) ) {
			return $this->option_queries->query( $sql );
		}
		return $this->run( $sql )->rowCount();
	}

	/** @return array<int, string> */
	public function get_col( string $sql ): array {
		if ( str_contains( $sql, $this->options ) ) {
			return $this->option_queries->get_col( $sql );
		}
		return $this->run( $sql )->fetchAll( \PDO::FETCH_COLUMN );
	}

	/** @return string|null */
	public function get_var( string $sql ) {
		$value = $this->run( $sql )->fetchColumn();
		return false === $value ? null : $value;
	}

	/** @return object|null */
	public function get_row( string $sql ) {
		$row = $this->run( $sql )->fetch( \PDO::FETCH_OBJ );
		return false === $row ? null : $row;
	}

	/** @return array<int, object> */
	public function get_results( string $sql ): array {
		return $this->run( $sql )->fetchAll( \PDO::FETCH_OBJ );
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

	private function run( string $sql ): \PDOStatement {
		if ( null !== $this->before_query ) {
			( $this->before_query )( $sql );
		}
		$this->queries[] = $sql;
		return $this->pdo->query( $sql );
	}
}
