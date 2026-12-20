<?php
/**
 * Fixtures for tests of the ticket version: a SQLite-backed `$wpdb` holding only `wp_postmeta`
 * rows, and helpers that read and write the `_swh_version` rows directly, as another process would.
 *
 * Tests call these instead of writing SQL against `$this->db->pdo`.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

use WP_Mock;

require_once __DIR__ . '/OptionStore.php';
require_once __DIR__ . '/FakeWpdb.php';
require_once __DIR__ . '/SqliteWpdb.php';

trait TicketVersionFixtures {

	private OptionStore $store;
	private SqliteWpdb $db;

	/** When true, add_post_meta() fails with a database error (it returns false and leaves the error on $wpdb). */
	private bool $add_meta_fails = false;

	/** File that receives error_log() output during the test. */
	private string $log_file = '';

	/** @var mixed */
	private $previous_wpdb;

	private string $previous_log = '';

	/** True once boot_version_db() has replaced $GLOBALS['wpdb']. */
	private bool $wpdb_swapped = false;

	/** @var array<string,string> This process's post meta cache, by post ID and cache generation. */
	private array $meta_cache = array();

	/** Boots the fake `$wpdb`, the option store and the two post meta functions the version class calls. */
	private function boot_version_db(): void {
		WP_Mock::setUp();
		$this->store = new OptionStore();
		$this->store->install();
		$this->db            = new SqliteWpdb( $this->store );
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = $this->db;
		$this->wpdb_swapped  = true;
		$this->log_file      = (string) tempnam( sys_get_temp_dir(), 'swh' );
		$this->previous_log  = (string) ini_set( 'error_log', $this->log_file );

		$stubs = array(
			// Cached until the code drops the cache, so a write by "another process" stays invisible to code that does not.
			'get_post_meta' => function ( $id, $key = '', $single = false ) {
				$drops = count( array_filter( $this->store->calls_to( 'wp_cache_delete' ), fn( $c ) => (int) $id === $c[1] && 'post_meta' === $c[2] ) );
				$value = $this->meta_cache[ "$id/$drops" ] ??= $this->version_rows( (int) $id )[0] ?? '';
				return $value;
			},
			'add_post_meta' => function ( $id, $key, $value, $unique = false ) {
				if ( $this->add_meta_fails ) {
					$this->db->last_error = 'simulated database error';
					return false;
				}
				if ( $unique && array() !== $this->version_rows( (int) $id ) ) {
					return false;
				}
				$this->add_version_row( (int) $id, (string) $value );
				$this->meta_cache = array();
				return true;
			},
		);
		foreach ( $stubs as $name => $callback ) {
			WP_Mock::userFunction( $name, array( 'return' => $callback ) );
		}
	}

	/** Restores what boot_version_db() changed; safe on a fixture that never finished booting. */
	private function shut_down_version_db(): void {
		if ( '' !== $this->log_file ) {
			ini_set( 'error_log', $this->previous_log );
			if ( file_exists( $this->log_file ) ) {
				unlink( $this->log_file );
			}
		}
		if ( $this->wpdb_swapped ) {
			if ( null === $this->previous_wpdb ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $this->previous_wpdb;
			}
			$this->wpdb_swapped = false;
		}
		WP_Mock::tearDown();
	}

	private function log(): string {
		return (string) file_get_contents( $this->log_file );
	}

	/** Removes every `_swh_version` row of the ticket. */
	private function delete_version_row( int $id = 42 ): void {
		$this->db->pdo->prepare( "DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = '_swh_version'" )->execute( array( $id ) );
	}

	/** Overwrites the value of every `_swh_version` row of the ticket, as another process would. */
	private function set_version_raw( int $id, string $value ): void {
		$this->db->pdo->prepare( "UPDATE wp_postmeta SET meta_value = ? WHERE post_id = ? AND meta_key = '_swh_version'" )->execute( array( $value, $id ) );
	}

	/**
	 * Adds one more `_swh_version` row and returns its `meta_id`.
	 *
	 * @param int|null $meta_id A fixed `meta_id`: a lower one than an existing row shows a duplicate that committed late.
	 */
	private function add_version_row( int $id, string $value, ?int $meta_id = null ): int {
		$row = array( 'post_id' => $id, 'meta_key' => '_swh_version', 'meta_value' => $value );
		return $this->db->seed( 'wp_postmeta', null === $meta_id ? $row : array( 'meta_id' => $meta_id ) + $row );
	}

	/** @return list<string> The values of the ticket's `_swh_version` rows, by `meta_id`. */
	private function version_rows( int $id ): array {
		$statement = $this->db->pdo->prepare( "SELECT meta_value FROM wp_postmeta WHERE post_id = ? AND meta_key = '_swh_version' ORDER BY meta_id" );
		$statement->execute( array( $id ) );
		return array_map( 'strval', $statement->fetchAll( \PDO::FETCH_COLUMN ) );
	}

	/** The first `_swh_version` row's value, or null when the ticket has none. */
	private function stored_version( int $id = 42 ): ?string {
		return $this->version_rows( $id )[0] ?? null;
	}
}
