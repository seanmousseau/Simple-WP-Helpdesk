<?php
/**
 * In-memory post meta, user and action recorder for unit tests that run real
 * plugin helpers. Tests assert on stored state and on `$actions`, not on
 * Mockery expectations (which fall through to permissive stubs).
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

use WP_Mock;

require_once __DIR__ . '/VersionWpdb.php';

final class MetaStore {

	/** @var array<int, array<string, mixed>> post id => key => value */
	public array $meta = array();

	/** @var array<int, string> post id => post type */
	public array $posts = array();

	/** @var HookBus real hook dispatch; records every fired action. */
	public HookBus $bus;

	/** @var array<int, array<int, mixed>> every update_post_meta call */
	public array $writes = array();

	/** @var array<int, string[]> user id => roles */
	public array $users = array();

	/** @var array<int, mixed>|null The $wpdb global from before install(), in a one-element list. */
	private ?array $saved_wpdb = null;

	/** Put the $wpdb global back; call from tearDown(). */
	public function uninstall(): void {
		if ( null !== $this->saved_wpdb ) {
			if ( null === $this->saved_wpdb[0] ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $this->saved_wpdb[0];
			}
			$this->saved_wpdb = null;
		}
	}

	public function install(): void {
		if ( class_exists( '\\SWH\\Concurrency\\TicketVersion' ) ) {
			\SWH\Concurrency\TicketVersion::forget_claims();
		}
		WP_Mock::userFunction(
			'get_post',
			array(
				'return' => function ( $id ) {
					return isset( $this->posts[ (int) $id ] ) ? (object) array( 'ID' => (int) $id, 'post_type' => $this->posts[ (int) $id ] ) : null;
				},
			)
		);
		WP_Mock::userFunction(
			'get_post_meta',
			array(
				'return' => function ( $id, $key = '', $single = false ) {
					$v = $this->meta[ (int) $id ][ $key ] ?? '';
					return $single ? $v : ( '' === $v ? array() : array( $v ) );
				},
			)
		);
		WP_Mock::userFunction(
			'update_post_meta',
			array(
				'return' => function ( $id, $key, $value ) {
					$this->writes[] = array( (int) $id, $key, $value );
					$this->meta[ (int) $id ][ $key ] = $value;
					return true;
				},
			)
		);
		// Seeding the version row is not a write the tests count.
		WP_Mock::userFunction(
			'add_post_meta',
			array(
				'return' => function ( $id, $key, $value, $unique = false ) {
					if ( $unique && isset( $this->meta[ (int) $id ][ $key ] ) ) {
						return false;
					}
					$this->meta[ (int) $id ][ $key ] = $value;
					return true;
				},
			)
		);
		WP_Mock::userFunction( 'wp_cache_delete', array( 'return' => true ) );
		// TicketVersion changes the version in one SQL statement; apply it here and record it as a write.
		$this->saved_wpdb = array( $GLOBALS['wpdb'] ?? null );
		$GLOBALS['wpdb']  = new VersionWpdb(
			function ( int $id, ?string $expected ): int {
				if ( ! isset( $this->meta[ $id ]['_swh_version'] ) || ( null !== $expected && (string) $this->meta[ $id ]['_swh_version'] !== $expected ) ) {
					return 0;
				}
				$next                                = (int) $this->meta[ $id ]['_swh_version'] + 1;
				$this->meta[ $id ]['_swh_version']   = $next;
				$this->writes[]                      = array( $id, '_swh_version', $next );
				return 1;
			}
		);
		WP_Mock::userFunction(
			'delete_post_meta',
			array(
				'return' => function ( $id, $key ) {
					unset( $this->meta[ (int) $id ][ $key ] );
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'get_userdata',
			array(
				'return' => function ( $uid ) {
					return isset( $this->users[ (int) $uid ] ) ? (object) array( 'roles' => $this->users[ (int) $uid ] ) : false;
				},
			)
		);
		$this->bus = HookBus::install();
		WP_Mock::userFunction( 'apply_filters', array( 'return' => function ( $tag, $value ) {
			return $value;
		} ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => function ( $tag, $args ) {
			return $args[0];
		} ) );
		WP_Mock::userFunction( 'has_filter', array( 'return' => false ) );
		WP_Mock::userFunction( '_deprecated_hook', array( 'return' => null ) );
		WP_Mock::userFunction( 'get_current_user_id', array( 'return' => 1 ) );
	}

	/** @return array<int, array<int, mixed>> actions fired, each [ tag, ...args ] */
	public function actions(): array {
		return array_map( static fn( $f ) => array_merge( array( $f[0] ), $f[1] ), $this->bus->fired );
	}

	/** @return string[] names of actions fired, in order */
	public function action_names(): array {
		return array_map( static fn( $f ) => (string) $f[0], $this->bus->fired );
	}

	public function reset_recording(): void {
		$this->bus->fired = array();
		$this->writes     = array();
	}
}
