<?php
/**
 * Real hook dispatch for tests: add_action() stores the callback and
 * do_action() calls it, in priority order. Every fired action is recorded.
 *
 * WP_Mock's own actions only compare arguments and never call what the code
 * under test registered, so a listener that was never hooked would go unnoticed.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

use WP_Mock;

final class HookBus extends \WP_Mock\EventManager {

	/** @var array<string, array<int, array{priority: int, args: int, callback: callable}>> */
	public array $listeners = array();

	/** @var array<int, array<int, mixed>> [ hook, args ] in the order fired. */
	public array $fired = array();

	/** @var array<int, string> Hooks being run, innermost last. */
	private array $stack = array();

	/** Use this bus until the next WP_Mock::setUp(), and answer current_action(). */
	public static function install(): self {
		$bus     = new self();
		$manager = ( new \ReflectionClass( WP_Mock::class ) )->getProperty( 'event_manager' );
		$manager->setAccessible( true );
		$manager->setValue( null, $bus );
		WP_Mock::userFunction( 'current_action', array( 'return' => fn() => end( $bus->stack ) ) );
		return $bus;
	}

	public function action( $name ) {
		return new class( $name, $this ) extends \WP_Mock\Action {
			private HookBus $bus;

			public function __construct( string $name, HookBus $bus ) {
				parent::__construct( $name );
				$this->bus = $bus;
			}

			public function react( $args ) {
				$this->bus->dispatch( $this->name, $args );
			}
		};
	}

	public function callback( $name, $type = 'filter' ) {
		return new class( $name, $this ) extends \WP_Mock\HookedCallback {
			private HookBus $bus;

			public function __construct( string $name, HookBus $bus ) {
				parent::__construct( $name );
				$this->bus = $bus;
			}

			public function react( $callback, $priority, $argument_count ) {
				$this->bus->listeners[ $this->name ][] = array( 'priority' => $priority, 'args' => $argument_count, 'callback' => $callback );
			}
		};
	}

	/** @param array<int, mixed> $args */
	public function dispatch( string $hook, array $args ): void {
		$this->fired[] = array( $hook, $args );
		$listeners     = $this->listeners[ $hook ] ?? array();
		usort( $listeners, fn( $a, $b ) => $a['priority'] <=> $b['priority'] );
		$this->stack[] = $hook;
		try {
			foreach ( $listeners as $listener ) {
				call_user_func_array( $listener['callback'], array_slice( $args, 0, $listener['args'] ) );
			}
		} finally {
			array_pop( $this->stack );
		}
	}

	/** @return array<int, array<int, mixed>> Arguments of every call to one action. */
	public function calls_to( string $hook ): array {
		return array_values( array_map( fn( $f ) => $f[1], array_filter( $this->fired, fn( $f ) => $hook === $f[0] ) ) );
	}
}
