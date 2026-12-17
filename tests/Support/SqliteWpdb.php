<?php
/**
 * A `$wpdb` stand-in that runs the plugin's real SQL on an in-memory SQLite
 * database, so tests check which rows a query finds and not how it is written.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

final class SqliteWpdb {
	public string $posts    = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public string $options  = 'wp_options';
	public string $comments = 'wp_comments';

	private \PDO $db;

	public function __construct() {
		$this->db = new \PDO( 'sqlite::memory:' );
		$this->db->setAttribute( \PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION );
		// MySQL's default collations ignore case and accents.
		$this->db->sqliteCreateCollation( 'MYSQL_CI', fn( $a, $b ) => strcmp( self::fold( $a ), self::fold( $b ) ) );
		$this->db->exec( 'CREATE TABLE wp_posts (ID INTEGER PRIMARY KEY, post_type TEXT, post_status TEXT, post_modified TEXT)' );
		$this->db->exec( 'CREATE TABLE wp_postmeta (post_id INTEGER, meta_key TEXT, meta_value TEXT COLLATE MYSQL_CI)' );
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

	/** @return array<int, mixed> */
	public function get_col( string $sql ): array {
		return $this->db->query( $this->translate( $sql ) )->fetchAll( \PDO::FETCH_COLUMN );
	}

	/** @return int|bool */
	public function query( string $sql ) {
		if ( str_starts_with( $sql, 'UPDATE' ) ) {
			return 0; // The upgrade routine's multi-table UPDATE is MySQL only.
		}
		return $this->db->exec( $this->translate( $sql ) );
	}

	/** @param array<int, mixed> $values */
	public function run( string $sql, array $values = array() ): void {
		$this->db->prepare( $sql )->execute( $values );
	}

	/** MySQL uses the backslash as the LIKE escape character by default. */
	private function translate( string $sql ): string {
		return (string) preg_replace( "/LIKE ('(?:[^']|'')*')/", "LIKE $1 ESCAPE '\\'", $sql );
	}
}
