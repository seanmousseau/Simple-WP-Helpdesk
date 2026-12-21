<?php
/**
 * A `$wpdb` stand-in that runs the plugin's real SQL on an in-memory SQLite
 * database, so tests check which rows a query finds and not how it is written.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

final class TicketTablesWpdb {
	public string $posts       = 'wp_posts';
	public string $postmeta    = 'wp_postmeta';
	public string $options     = 'wp_options';
	public string $comments    = 'wp_comments';
	public string $commentmeta = 'wp_commentmeta';

	public string $last_error = '';

	/** Every query that contains this text fails. */
	public string $fail_on = '';

	/** @var array<int, mixed> */
	private array $last_result = array();

	private \PDO $db;

	public function __construct() {
		$this->db = new \PDO( 'sqlite::memory:' );
		$this->db->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		// MySQL's default collations ignore case and accents.
		$this->db->sqliteCreateCollation( 'MYSQL_CI', fn( $a, $b ) => strcmp( self::fold( $a ), self::fold( $b ) ) );
		$this->db->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_modified TEXT, post_modified_gmt TEXT)' );
		$this->db->exec( 'CREATE TABLE wp_postmeta (meta_id INTEGER PRIMARY KEY, post_id INTEGER, meta_key TEXT, meta_value TEXT COLLATE MYSQL_CI)' );
		$this->db->exec( 'CREATE TABLE wp_comments (comment_ID INTEGER PRIMARY KEY, comment_post_ID INTEGER, comment_type TEXT, comment_approved TEXT, comment_content TEXT, comment_date TEXT, comment_date_gmt TEXT)' );
		$this->db->exec( 'CREATE TABLE wp_commentmeta (meta_id INTEGER PRIMARY KEY, comment_id INTEGER, meta_key TEXT, meta_value TEXT COLLATE MYSQL_CI)' );
		$this->db->exec( 'CREATE TABLE wp_options (option_name TEXT PRIMARY KEY, option_value TEXT)' );
	}

	private static function fold( string $value ): string {
		return strtolower( str_replace( array( 'é', 'É' ), 'e', $value ) );
	}

	/** @param mixed ...$args Values, or one array of values. */
	public function prepare( string $sql, ...$args ): string {
		$args = 1 === count( $args ) && is_array( $args[0] ) ? $args[0] : $args;
		return (string) preg_replace_callback(
			'/%[sd]/',
			function ( $m ) use ( &$args ) {
				$value = array_shift( $args );
				return '%d' === $m[0] ? (string) (int) $value : $this->db->quote( (string) $value );
			},
			$sql
		);
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/**
	 * Like core: without a query, returns the column of the last result. A failed
	 * query looks like an empty result.
	 *
	 * @return array<int, mixed>
	 */
	public function get_col( ?string $sql = null ): array {
		if ( null !== $sql ) {
			$this->query( $sql );
		}
		return $this->last_result;
	}

	/**
	 * Like core: the first column of the first row. Null when there is none, or the query failed.
	 *
	 * @return string|null
	 */
	public function get_var( string $sql ) {
		$this->query( $sql );
		$value = $this->last_result[0] ?? null;
		return null === $value ? null : (string) $value;
	}

	/** @return array<int, object> No rows: the upgrade routine's assignee step finds nothing to move. */
	public function get_results( string $sql ): array {
		return array();
	}

	/** @return int|bool Number of rows, or false on an error. */
	public function query( string $sql ) {
		$this->last_result = array();
		$this->last_error  = '';
		if ( '' !== $this->fail_on && str_contains( $sql, $this->fail_on ) ) {
			$this->last_error = 'Lost connection to server during query';
			return false;
		}
		if ( str_starts_with( $sql, "UPDATE {$this->comments} " ) ) {
			return 0; // The upgrade routine's multi-table comment UPDATE is MySQL only. Other UPDATEs run.
		}
		try {
			if ( str_starts_with( $sql, 'SELECT' ) ) {
				$this->last_result = $this->db->query( $this->translate( $sql ) )->fetchAll( \PDO::FETCH_COLUMN );
				return count( $this->last_result );
			}
			return $this->db->exec( $this->translate( $sql ) );
		} catch ( \PDOException $e ) {
			// A mistake in the SQL. Not a RuntimeException, which the plugin handles.
			throw new \LogicException( $e->getMessage() . ' in ' . $sql );
		}
	}

	/** @param array<int, mixed> $values */
	public function run( string $sql, array $values = array() ): void {
		$this->db->prepare( $sql )->execute( $values );
	}

	/** MySQL uses the backslash as the LIKE escape character by default. */
	private function translate( string $sql ): string {
		// MySQL's CAST( x AS BINARY ) compares bytes exactly; SQLite spells that `x COLLATE BINARY`, so the fake compares like production
		// (not dropped, so a case-insensitive column in the fake could not hide a case mix-up). A quoted literal may hold `\'` or `''`.
		$sql = (string) preg_replace( "/\\bCAST\\( ((?:[a-z]\\.)?[a-z_]+|'(?:[^'\\\\]|\\\\.|'')*') AS BINARY \\)/i", '$1 COLLATE BINARY', $sql );
		if ( preg_match( '/\bAS BINARY\b/i', $sql ) ) {
			throw new \LogicException( 'The fake could not rewrite an AS BINARY cast: ' . $sql );
		}
		return (string) preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql );
	}
}
