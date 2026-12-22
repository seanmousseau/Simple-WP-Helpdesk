<?php
/**
 * A $wpdb for tests that keep post meta in an array: it understands the version-row read
 * and the one UPDATE (after a plain read of the row id) TicketVersion issues and hands it to a callback.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

final class VersionWpdb {

	public string $prefix = 'wp_';

	public string $postmeta = 'wp_postmeta';

	public string $posts = 'wp_posts';

	public string $term_relationships = 'wp_term_relationships';

	public string $term_taxonomy = 'wp_term_taxonomy';

	public string $last_error = '';

	/** @var array<int, string> Every statement, placeholders filled in. */
	public array $queries = array();

	/** @var callable(string): void|null Runs before a statement is applied, as another request would between this one's read and write. */
	public $before_query = null;

	/** @var callable(string): void|null Runs before every statement, at each one: lets a test see what was stored when the statement arrived. */
	public $watch = null;

	/** When true every statement fails with a database error. */
	public bool $fails = false;

	/** @var callable(int, ?string): int Receives the post ID (get_var()'s stand-in: the post id is used as meta_id) and the expected version (null for an unconditional bump); returns the rows it changed. */
	private $apply;

	/** @param callable(int, ?string): int $apply Applies the version change to the test's store. */
	public function __construct( callable $apply ) {
		$this->apply = $apply;
	}

	/** @param mixed ...$args Values for %d and %s. */
	public function prepare( string $query, ...$args ): string {
		return (string) preg_replace_callback(
			'/%[ds]/',
			function ( $m ) use ( &$args ) {
				$value = array_shift( $args );
				return '%d' === $m[0] ? (string) (int) $value : "'" . addslashes( (string) $value ) . "'";
			},
			$query
		);
	}

	/** The rating lock a reopen takes: GET_LOCK and RELEASE_LOCK both succeed. Not logged with the version statements. */
	public function get_var( string $sql ): ?string {
		return 1 === preg_match( '/^SELECT (GET|RELEASE)_LOCK\(/', $sql ) ? '1' : null;
	}

	/**
	 * The version row read. The fake keeps no meta_id, so the post ID stands in for it, and the value is
	 * the test's `get_post_meta()` answer for the ticket (1 when the test keeps none, or a value that is not a positive integer).
	 *
	 * @return array<int, object>|null
	 */
	public function get_results( string $sql ) {
		$this->queries[]  = $sql;
		$this->last_error = '';
		if ( $this->fails ) {
			$this->last_error = 'forced failure';
			return null;
		}
		if ( 1 !== preg_match( "/^SELECT meta_id, meta_value FROM \S+ WHERE post_id = (\d+) AND meta_key = '_swh_version' ORDER BY meta_id ASC LIMIT 2\$/", $sql, $m ) ) {
			$this->last_error = 'unexpected statement';
			return null;
		}
		$value = function_exists( 'get_post_meta' ) ? get_post_meta( (int) $m[1], '_swh_version', true ) : '';
		return array( (object) array( 'meta_id' => $m[1], 'meta_value' => is_scalar( $value ) && 1 === preg_match( '/\A[1-9][0-9]*\z/', (string) $value ) ? (string) $value : '1' ) );
	}

	/**
	 * The read TicketTransaction makes after the writes: the claimed row, with the value the store holds now.
	 *
	 * @return object|null
	 */
	public function get_row( string $sql ) {
		$this->queries[]  = $sql;
		$this->last_error = '';
		if ( 1 !== preg_match( "/^SELECT meta_id, meta_value FROM \S+ WHERE post_id = (\d+) AND meta_key = '_swh_version' ORDER BY meta_id ASC LIMIT 1\$/", $sql, $m ) ) {
			$this->last_error = 'unexpected statement';
			return null;
		}
		$value = function_exists( 'get_post_meta' ) ? get_post_meta( (int) $m[1], '_swh_version', true ) : '';
		return (object) array( 'meta_id' => $m[1], 'meta_value' => is_scalar( $value ) ? (string) $value : '1' );
	}

	/** @return int|false Rows changed. */
	public function query( string $sql ) {
		if ( is_callable( $this->before_query ) ) {
			$hook               = $this->before_query;
			$this->before_query = null; // One shot: the interloper acts once.
			$hook( $sql );
		}
		if ( is_callable( $this->watch ) ) {
			( $this->watch )( $sql );
		}
		$this->queries[]  = $sql;
		$this->last_error = '';
		if ( $this->fails ) {
			$this->last_error = 'forced failure';
			return false;
		}
		if ( in_array( $sql, array( 'SET autocommit = 0', 'SET autocommit = 1', 'COMMIT', 'ROLLBACK' ), true ) ) {
			return 0; // TicketTransaction's statements: recorded in $queries, nothing to apply.
		}
		if ( 1 !== preg_match( "/^UPDATE \S+ SET meta_value = meta_value \+ 1 WHERE meta_id = (\d+)(?: AND meta_value = '(.*)')?\$/", $sql, $m ) ) {
			$this->last_error = 'unexpected statement';
			return false;
		}
		return ( $this->apply )( (int) $m[1], $m[2] ?? null );
	}
}
