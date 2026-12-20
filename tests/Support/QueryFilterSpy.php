<?php
/**
 * Stands in for add_filter() / remove_filter() inside the SWH\Concurrency namespace, so a test can drive the
 * `query` filter the way core does: before every statement, ahead of the last error being cleared.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support {

	final class QueryFilterSpy {

		/** @var callable|null The callback a run registered on the `query` filter. */
		public static $callback = null;

		/** How many times a `query` callback was removed. */
		public static int $removed = 0;

		public static function reset(): void {
			self::$callback = null;
			self::$removed  = 0;
		}

		/** Applies the registered callback to a statement, as core's wpdb::query() does first. */
		public static function apply( string $sql ): void {
			if ( null !== self::$callback ) {
				( self::$callback )( $sql );
			}
		}
	}
}

namespace SWH\Concurrency {

	function add_filter( $hook, $callback, $priority = 10, $args = 1 ) {
		if ( 'query' === $hook ) {
			\SWH\Tests\Support\QueryFilterSpy::$callback = $callback;
			return true;
		}
		return \add_filter( $hook, $callback, $priority, $args );
	}

	function remove_filter( $hook, $callback, $priority = 10 ) {
		if ( 'query' === $hook ) {
			\SWH\Tests\Support\QueryFilterSpy::$callback = null;
			++\SWH\Tests\Support\QueryFilterSpy::$removed;
			return true;
		}
		return \remove_filter( $hook, $callback, $priority );
	}
}
