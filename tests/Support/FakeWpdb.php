<?php
/**
 * Minimal $wpdb for the one query the webhook purge runs: option names by prefix.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

final class FakeWpdb {

	/** As core's wpdb: empty unless the last query failed. */
	public string $last_error = '';

	public string $options     = 'wp_options';
	public string $posts       = 'wp_posts';
	public string $postmeta    = 'wp_postmeta';
	public string $comments    = 'wp_comments';
	public string $commentmeta = 'wp_commentmeta';

	/** @var (callable(string): bool)|null Queries for which this returns true fail like a database error: empty result, last_error set. */
	public $fails = null;

	/** @var array<int, string> Every query seen, with %s already filled in. */
	public array $queries = array();

	private OptionStore $store;

	public function __construct( OptionStore $store ) {
		$this->store = $store;
	}

	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}

	/** @param mixed ...$args Values for the %s placeholders. */
	public function prepare( string $query, ...$args ): string {
		return vsprintf( str_replace( '%s', "'%s'", $query ), $args );
	}

	/**
	 * @param string|null $query Null reads the result of the last query(), which finds no tickets.
	 * @return array<int, string>
	 */
	public function get_col( ?string $query = null ): array {
		if ( null === $query ) {
			return array();
		}
		$this->queries[] = $query;
		if ( $this->failed( $query ) ) {
			return array();
		}
		if ( 1 !== preg_match( "/LIKE '(.*)%'\$/", $query, $m ) ) {
			return array();
		}
		return $this->names_like( $m[1] );
	}

	/**
	 * The one COUNT(*) the webhook purge runs: options named by prefix (LIKE 'x%') or exactly (IN ('a', 'b')).
	 *
	 * @return string|null The count, or null after a failed query.
	 */
	public function get_var( string $query ) {
		$this->queries[] = $query;
		if ( $this->failed( $query ) ) {
			return null;
		}
		$names = array();
		if ( false !== preg_match_all( "/LIKE '(.*?)%'/", $query, $likes ) ) {
			foreach ( $likes[1] as $pattern ) {
				$names = array_merge( $names, $this->names_like( $pattern ) );
			}
		}
		if ( 1 === preg_match( '/IN \\((.*?)\\)/', $query, $in ) && false !== preg_match_all( "/'(.*?)'/", $in[1], $exact ) ) {
			foreach ( $exact[1] as $name ) {
				if ( array_key_exists( $name, $this->store->options ) ) {
					$names[] = $name;
				}
			}
		}
		return (string) count( array_unique( $names ) );
	}

	private function failed( string $query ): bool {
		$this->last_error = null !== $this->fails && ( $this->fails )( $query ) ? 'simulated database error' : '';
		return '' !== $this->last_error;
	}

	/**
	 * LIKE semantics: an escaped character is literal, an unescaped _ is any one character and % any run.
	 *
	 * @return array<int, string>
	 */
	private function names_like( string $text ): array {
		$regex = '';
		for ( $i = 0, $n = strlen( $text ); $i < $n; $i++ ) {
			$c = $text[ $i ];
			if ( '\\' === $c && $i + 1 < $n ) {
				$regex .= preg_quote( $text[ ++$i ], '/' );
			} elseif ( '_' === $c ) {
				$regex .= '.';
			} elseif ( '%' === $c ) {
				$regex .= '.*';
			} else {
				$regex .= preg_quote( $c, '/' );
			}
		}
		return array_values( array_filter( array_map( 'strval', array_keys( $this->store->options ) ), fn( $k ) => 1 === preg_match( '/^' . $regex . '/s', $k ) ) );
	}

	public function query( string $sql ): int {
		$this->queries[] = $sql;
		return 0;
	}
}
