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
	 * @return array<int, string|null>
	 */
	public function get_col( ?string $query = null ): array {
		if ( null === $query ) {
			return array();
		}
		if ( 1 === preg_match( "/^SELECT option_value FROM {$this->options} WHERE option_name = '([^']*)'\$/", $query, $m ) ) {
			$value = $this->read_option( $query, $m[1] );
			// As core's wpdb::get_col(): each element comes from get_var(), so a stored '' is null.
			return null === $value ? array() : array( '' === $value ? null : $value );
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
		if ( 1 === preg_match( "/^SELECT option_value FROM {$this->options} WHERE option_name = '([^']*)'\$/", $query, $m ) ) {
			// As core's wpdb::get_var(): a stored '' comes back as null, the same as no row.
			$value = $this->read_option( $query, $m[1] );
			return '' === $value ? null : $value;
		}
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

	/**
	 * Only the statement shapes the plugin issues are accepted; anything else is a test bug.
	 *
	 * @return int|false Rows changed, as MySQL counts them (a value set to itself is 0), or false after an error.
	 */
	public function query( string $sql ) {
		if ( 1 === preg_match( "/^UPDATE {$this->options} SET option_value = '(.*)' WHERE option_name = '([^']*)' AND CAST\\( option_value AS BINARY \\) = CAST\\( '(.*)' AS BINARY \\)\$/s", $sql, $m ) ) {
			return $this->update_option_if( $sql, $m[2], $m[1], $m[3] );
		}
		if ( 1 === preg_match( "/^INSERT IGNORE INTO {$this->options} \\(option_name, option_value, autoload\\) VALUES \\('([^']*)', '(.*)', 'no'\\)\$/s", $sql, $m ) ) {
			return $this->insert_option_ignore( $sql, $m[1], $m[2] );
		}
		if ( str_starts_with( $sql, "UPDATE {$this->options}" ) || str_starts_with( $sql, "INSERT" ) || str_starts_with( $sql, "SELECT option_value FROM {$this->options}" ) ) {
			throw new \LogicException( 'FakeWpdb does not know this statement: ' . $sql );
		}
		$this->queries[] = $sql;
		return 0;
	}

	/**
	 * The serialized value as the options table holds it: arrays and objects serialized, anything else as it is.
	 *
	 * @param mixed $value Option value.
	 */
	private function stored( $value ): string {
		return is_array( $value ) || is_object( $value ) ? serialize( $value ) : (string) $value;
	}

	/** One option's stored value, or null when it does not exist or the read fails. */
	private function read_option( string $query, string $name ): ?string {
		$this->queries[] = $query;
		if ( null !== $this->store->before_get ) {
			( $this->store->before_get )( $name );
		}
		if ( $this->failed( $query ) || $this->store->read_fails( $name ) ) {
			$this->last_error = 'simulated database error';
			return null;
		}
		return array_key_exists( $name, $this->store->options ) ? $this->stored( $this->store->options[ $name ] ) : null;
	}

	/** UPDATE ... SET option_value = new WHERE option_name = name AND CAST( option_value AS BINARY ) = CAST( old AS BINARY ). Leaves the object cache alone, as the database does. */
	/**
	 * INSERT IGNORE of a new, non-autoloaded option: 1 row when created, 0 when the name exists. Leaves the object cache alone.
	 *
	 * @return int|false
	 */
	private function insert_option_ignore( string $sql, string $name, string $value ) {
		$this->queries[]      = $sql;
		$this->store->calls[] = array( 'cas_insert', $name, $value );
		if ( null !== $this->store->before_write ) {
			( $this->store->before_write )( $name );
		}
		if ( $this->failed( $sql ) || $this->store->write_fails( $name ) ) {
			$this->last_error = 'simulated database error';
			return false;
		}
		if ( array_key_exists( $name, $this->store->options ) ) {
			return 0;
		}
		$this->store->options[ $name ]  = unserialize( $value, array( 'allowed_classes' => false ) );
		$this->store->autoload[ $name ] = 'no';
		if ( null !== $this->store->after_update ) {
			( $this->store->after_update )( $name );
		}
		return 1;
	}

	/** @return int|false */
	private function update_option_if( string $sql, string $name, string $new, string $old ) {
		$this->queries[]      = $sql;
		$this->store->calls[] = array( 'cas_update', $name, $new );
		if ( null !== $this->store->before_write ) {
			( $this->store->before_write )( $name );
		}
		if ( $this->failed( $sql ) || $this->store->write_fails( $name ) ) {
			$this->last_error = 'simulated database error';
			return false;
		}
		if ( ! array_key_exists( $name, $this->store->options ) || $this->stored( $this->store->options[ $name ] ) !== $old || $new === $old ) {
			return 0;
		}
		$this->store->options[ $name ] = unserialize( $new, array( 'allowed_classes' => false ) );
		if ( null !== $this->store->after_update ) {
			( $this->store->after_update )( $name );
		}
		return 1;
	}
}
