<?php
/**
 * A $wpdb for tests that keep post meta in an array: it understands the row-id read
 * and the one UPDATE (after a plain read of the row id) TicketVersion issues and hands it to a callback.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

final class VersionWpdb {

	public string $postmeta = 'wp_postmeta';

	public string $last_error = '';

	/** @var array<int, string> Every statement, placeholders filled in. */
	public array $queries = array();

	/** @var callable(string): void|null Runs before a statement is applied, as another request would between this one's read and write. */
	public $before_query = null;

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

	/**
	 * The canonical-row read. The fake keeps no meta_id, so the post ID stands in for it.
	 *
	 * @return string|null
	 */
	public function get_var( string $sql ) {
		$this->queries[]  = $sql;
		$this->last_error = '';
		if ( $this->fails ) {
			$this->last_error = 'forced failure';
			return null;
		}
		if ( 1 !== preg_match( "/^SELECT MIN\( meta_id \) FROM \S+ WHERE post_id = (\d+) AND meta_key = '_swh_version'\$/", $sql, $m ) ) {
			$this->last_error = 'unexpected statement';
			return null;
		}
		return $m[1];
	}

	/** @return int|false Rows changed. */
	public function query( string $sql ) {
		if ( is_callable( $this->before_query ) ) {
			$hook               = $this->before_query;
			$this->before_query = null; // One shot: the interloper acts once.
			$hook( $sql );
		}
		$this->queries[]  = $sql;
		$this->last_error = '';
		if ( $this->fails ) {
			$this->last_error = 'forced failure';
			return false;
		}
		if ( 1 !== preg_match( "/^UPDATE \S+ SET meta_value = meta_value \+ 1 WHERE meta_id = (\d+)(?: AND meta_value = '(.*)')?\$/", $sql, $m ) ) {
			$this->last_error = 'unexpected statement';
			return false;
		}
		return ( $this->apply )( (int) $m[1], $m[2] ?? null );
	}
}
