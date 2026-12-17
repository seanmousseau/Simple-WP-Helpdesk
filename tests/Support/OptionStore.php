<?php
/**
 * In-memory fake of the WordPress options API that records every call.
 *
 * It mimics core where it matters for these tests: autoload is decided when an
 * option is first created and ignored afterwards, update_option() returns false
 * when the value is unchanged, and get_option() returns the default for a
 * missing option. Tests assert on `$calls`, `$options` and `$autoload` instead of
 * Mockery `times` expectations, which fall through to permissive stubs once used up.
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

	/** @var array<int, array<int, mixed>> Every call: [ function, option, ...arguments ]. */
	public array $calls = array();

	/** @var (callable(string): void)|null Runs after every update_option(), to simulate a concurrent request. */
	public $after_update = null;

	/** Register the fake as get_option, update_option, add_option and delete_option. */
	public function install(): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( $key, $fallback = false ) {
					$this->calls[] = array( 'get_option', $key );
					return array_key_exists( $key, $this->options ) ? $this->options[ $key ] : $fallback;
				},
			)
		);
		WP_Mock::userFunction(
			'update_option',
			array(
				'return' => function ( $key, $value, $autoload = null ) {
					$this->calls[] = array( 'update_option', $key, $value, $autoload );
					if ( ! array_key_exists( $key, $this->options ) ) {
						$changed = $this->create( $key, $value, $autoload );
					} elseif ( $this->options[ $key ] === $value ) {
						$changed = false;
					} else {
						$this->options[ $key ] = $value;
						$changed               = true;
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
					if ( array_key_exists( $key, $this->options ) ) {
						return false;
					}
					return $this->create( $key, $value, $autoload );
				},
			)
		);
		WP_Mock::userFunction(
			'delete_option',
			array(
				'return' => function ( $key ) {
					$this->calls[] = array( 'delete_option', $key );
					unset( $this->options[ $key ], $this->autoload[ $key ] );
					return true;
				},
			)
		);
	}

	/** Seed an option without recording a call. */
	public function seed( string $key, $value ): void {
		$this->options[ $key ] = $value;
	}

	/** @return array<int, array<int, mixed>> Calls to one function, in order. */
	public function calls_to( string $function ): array {
		return array_values( array_filter( $this->calls, fn( $c ) => $function === $c[0] ) );
	}

	/** @param mixed $autoload As given by the caller (null, bool, 'yes' or 'no'). */
	private function create( string $key, $value, $autoload ): bool {
		$this->options[ $key ]  = $value;
		$this->autoload[ $key ] = ( false === $autoload || 'no' === $autoload ) ? 'no' : 'yes';
		return true;
	}
}
