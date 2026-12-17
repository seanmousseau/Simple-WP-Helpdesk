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
		if ( 1 !== preg_match( "/LIKE '(.*)%'\$/", $query, $m ) ) {
			return array();
		}
		$prefix = stripslashes( $m[1] );
		return array_values( array_filter( array_keys( $this->store->options ), fn( $k ) => 0 === strpos( (string) $k, $prefix ) ) );
	}

	public function query( string $sql ): int {
		$this->queries[] = $sql;
		return 0;
	}
}
