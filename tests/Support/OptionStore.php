<?php
/**
 * In-memory fake of the WordPress options API that records every call.
 *
 * It mimics core where it matters for these tests: autoload is decided when an
 * option is created and again whenever update_option() changes the value with a
 * non-null autoload argument (WordPress 6.0 and current both do this),
 * update_option() returns false when the value is unchanged, and get_option()
 * returns the default for a missing option. `$writes_fail` makes writes fail the
 * way a rejected database write does (nothing is stored, the call returns false). It also keeps core's per-process cache: a read is served from
 * the cache until wp_cache_delete() drops it, so a write made by "another
 * process" with {@see external_write()} stays invisible to a caller that does
 * not bypass the cache. A missing option is remembered like core's `notoptions`.
 * Tests assert on `$calls`, `$options` and `$autoload` instead of Mockery `times` expectations, which fall through to permissive stubs once used up.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

use WP_Mock;

final class OptionStore {

	/** @var array<string, mixed> */
	public array $options = array();

	/** @var array<string, string> 'yes' or 'no', set when the option is created. */
	public array $autoload = array();

	/** @var bool When true, update_option() and add_option() store nothing and return false. */
	public bool $writes_fail = false;

	/** @var string|null Limit `$writes_fail` to option names starting with this. */
	public ?string $fail_prefix = null;

	/** @var string|null delete_option() leaves options whose name starts with this, as a failed DELETE does. */
	public ?string $deletes_fail_prefix = null;

	/** @var string|null Database reads of options starting with this fail: core then returns the default and leaves an error on $wpdb. */
	public ?string $read_fails_prefix = null;

	/** @var bool When true, only the first failing read fails: the prefix is cleared after it. */
	public bool $read_fails_once = false;

	/** @var array<string, mixed> Per-process cache of options that exist. */
	public array $cache = array();

	/** @var array<string, true> Options remembered as missing (core's `notoptions`). */
	public array $missing = array();

	/** @var array<int, array<int, mixed>> Every call: [ function, option, ...arguments ]. */
	public array $calls = array();

	/** @var (callable(string): void)|null Runs after every update_option(), add_option() and conditional UPDATE sent through the fake $wpdb, to simulate a concurrent request. */
	public $after_update = null;

	/** @var (callable(string): void)|null Runs at the start of every update_option(), add_option(), delete_option() and conditional UPDATE sent through the fake $wpdb, to simulate a concurrent request. */
	public $before_write = null;

	/** @var (callable(string): void)|null Runs at the start of every get_option() and every option SELECT sent through the fake $wpdb, to simulate a concurrent request. */
	public $before_get = null;

	/** Register the fake as get_option, update_option, add_option and delete_option. */
	public function install(): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $key, $fallback = false ) {
					$this->calls[] = array( 'get_option', $key );
					if ( null !== $this->before_get ) {
						( $this->before_get )( (string) $key );
					}
					if ( array_key_exists( $key, $this->cache ) ) {
						return $this->cache[ $key ];
					}
					if ( isset( $this->missing[ $key ] ) ) {
						return $fallback;
					}
					$fails = $this->read_fails( (string) $key );
					if ( isset( $GLOBALS['wpdb']->last_error ) ) {
						$GLOBALS['wpdb']->last_error = $fails ? 'simulated database error' : '';
					}
					if ( ! $fails && array_key_exists( $key, $this->options ) ) {
						$this->cache[ $key ] = $this->options[ $key ];
						return $this->options[ $key ];
					}
					$this->missing[ $key ] = true;
					return $fallback;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_cache_delete',
			array(
				'return' => function ( $key, $group = '' ) {
					$this->calls[] = array( 'wp_cache_delete', $key, $group );
					if ( 'options' === $group ) {
						if ( 'notoptions' === $key ) {
							$this->missing = array();
						} else {
							unset( $this->cache[ $key ] );
						}
					}
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_cache_get',
			array(
				'return' => function ( $key, $group = '' ) {
					$this->calls[] = array( 'wp_cache_get', $key, $group );
					return ( 'notoptions' === $key && 'options' === $group ) ? $this->missing : false;
				},
			)
		);
		WP_Mock::userFunction(
			'wp_cache_set',
			array(
				'return' => function ( $key, $value, $group = '' ) {
					$this->calls[] = array( 'wp_cache_set', $key, $value, $group );
					if ( 'notoptions' === $key && 'options' === $group ) {
						$this->missing = $value;
					}
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'update_option',
			array(
				'return' => function ( $key, $value, $autoload = null ) {
					$this->calls[] = array( 'update_option', $key, $value, $autoload );
					if ( null !== $this->before_write ) {
						( $this->before_write )( (string) $key );
					}
					if ( $this->fails( (string) $key ) ) {
						return false;
					}
					if ( ! array_key_exists( $key, $this->options ) ) {
						$changed = $this->create( $key, $value, $autoload );
					} elseif ( $this->options[ $key ] === $value ) {
						$changed = false;
					} else {
						$this->options[ $key ] = $value;
						$this->cache[ $key ]   = $value;
						if ( null !== $autoload ) {
							$this->autoload[ $key ] = ( false === $autoload || 'no' === $autoload ) ? 'no' : 'yes';
						}
						$changed = true;
					}
					if ( null !== $this->after_update ) {
						( $this->after_update )( $key );
					}
					return $changed;
				},
			)
		);
		WP_Mock::userFunction(
			'add_option',
			array(
				'return' => function ( $key, $value = '', $deprecated = '', $autoload = 'yes' ) {
					$this->calls[] = array( 'add_option', $key, $value, $autoload );
					if ( null !== $this->before_write ) {
						( $this->before_write )( (string) $key );
					}
					if ( $this->fails( (string) $key ) ) {
						return false;
					}
					if ( array_key_exists( $key, $this->options ) ) {
						return false;
					}
					$created = $this->create( $key, $value, $autoload );
					if ( null !== $this->after_update ) {
						( $this->after_update )( $key );
					}
					return $created;
				},
			)
		);
		WP_Mock::userFunction(
			'delete_option',
			array(
				'return' => function ( $key ) {
					$this->calls[] = array( 'delete_option', $key );
					if ( null !== $this->before_write ) {
						( $this->before_write )( (string) $key );
					}
					if ( null !== $this->deletes_fail_prefix && 0 === strpos( (string) $key, $this->deletes_fail_prefix ) ) {
						return false;
					}
					unset( $this->options[ $key ], $this->autoload[ $key ], $this->cache[ $key ] );
					$this->missing[ $key ] = true;
					return true;
				},
			)
		);
	}

	/** Seed an option without recording a call, as if the process had just started. */
	public function seed( string $key, $value ): void {
		$this->options[ $key ] = $value;
		unset( $this->cache[ $key ], $this->missing[ $key ] );
	}

	/** Another process writes an option. This process's cache keeps the old value. */
	public function external_write( string $key, $value ): void {
		$this->options[ $key ] = $value;
	}

	/** @return array<int, array<int, mixed>> Calls to one function, in order. */
	public function calls_to( string $function ): array {
		return array_values( array_filter( $this->calls, fn( $c ) => $function === $c[0] ) );
	}

	/** Whether a database read of this option fails now. With `$read_fails_once`, only the first one does. */
	public function read_fails( string $key ): bool {
		$fails = null !== $this->read_fails_prefix && 0 === strpos( $key, $this->read_fails_prefix );
		if ( $fails && $this->read_fails_once ) {
			$this->read_fails_prefix = null;
			$this->read_fails_once   = false;
		}
		return $fails;
	}

	/** Whether a write to this option is rejected now (`$writes_fail`, narrowed by `$fail_prefix`). */
	public function write_fails( string $key ): bool {
		return $this->fails( $key );
	}

	private function fails( string $key ): bool {
		return $this->writes_fail && ( null === $this->fail_prefix || 0 === strpos( $key, $this->fail_prefix ) );
	}

	/** @param mixed $autoload As given by the caller (null, bool, 'yes' or 'no'). */
	private function create( string $key, $value, $autoload ): bool {
		$this->options[ $key ]  = $value;
		$this->cache[ $key ]    = $value;
		unset( $this->missing[ $key ] );
		$this->autoload[ $key ] = ( false === $autoload || 'no' === $autoload ) ? 'no' : 'yes';
		return true;
	}
}
