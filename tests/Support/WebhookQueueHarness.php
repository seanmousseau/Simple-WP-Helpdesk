<?php
/**
 * In-memory WordPress for the webhook queue: posts and post meta in SQLite,
 * options in {@see OptionStore}, real hook dispatch through {@see HookBus}.
 *
 * Everything is recorded; tests assert on the stored rows and the records.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

use SWH\Webhooks\Deliveries;
use SWH\Webhooks\Events;
use SWH\Webhooks\Subscriptions;
use WP_Mock;

require_once __DIR__ . '/OptionStore.php';
require_once __DIR__ . '/FakeWpdb.php';
require_once __DIR__ . '/SqliteWpdb.php';
require_once __DIR__ . '/HookBus.php';

trait WebhookQueueHarness {

	private OptionStore $store;
	private SqliteWpdb $db;
	private HookBus $bus;

	/** @var array<string, array<string, array<int, string>>> This process's post meta cache, by post ID and cache generation. */
	private array $meta_cache = array();

	/** @var array<int, array<string, mixed>> Comments by ID. */
	private array $comments = array();

	/** @var array<int, array<string, mixed>> Comment meta by comment ID. */
	private array $comment_meta = array();

	/** @var array<int, array<string, mixed>> Arguments of each wp_insert_post() call. */
	private array $inserts = array();

	/** @var (callable(array<string, mixed>): mixed)|null Changes the post data like wp_insert_post_data, or returns false to refuse it. */
	private $insert_filter = null;

	/** @var (callable(int): void)|null Runs at the end of wp_insert_post(), like a save_post listener. */
	private $after_insert = null;

	/** @var (callable(int, string): bool)|null Post meta writes for which this returns true fail and store nothing. */
	private $meta_write_fails = null;

	/** Seconds by which core gets post_date_gmt wrong when it has to derive it from the local time, as in the repeated hour in autumn. */
	private int $gmt_drift = 0;

	/** When true, add_post_meta() fails with a database error (it returns false and leaves the error on $wpdb). */
	private bool $add_meta_fails = false;

	/** When true, post meta cannot be read: core then returns '' and leaves an error on $wpdb. */
	private bool $meta_reads_fail = false;

	/** File that receives error_log() output during the test. */
	private string $log_file = '';

	/** @var mixed */
	private $previous_wpdb;

	private string $previous_log = '';

	/** True once boot_queue() has replaced $GLOBALS['wpdb']. */
	private bool $wpdb_swapped = false;

	/** @var array<string, mixed> Transients set during the test. */
	private array $transients = array();

	private function boot_queue(): void {
		WP_Mock::setUp();
		$this->bus   = HookBus::install();
		$this->store = new OptionStore();
		$this->store->install();
		$this->db            = new SqliteWpdb( $this->store );
		$this->db->comment_meta = fn() => $this->comment_meta;
		$this->previous_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']     = $this->db;
		$this->wpdb_swapped  = true;
		$this->log_file      = (string) tempnam( sys_get_temp_dir(), 'swh' );
		$this->previous_log  = (string) ini_set( 'error_log', $this->log_file );

		self::reset_webhook_statics();

		$stubs = array(
			'wp_insert_post'     => fn( $args, $wp_error = false ) => $this->insert_post( $args ),
			'get_post'           => function ( $id = 0 ) {
				$row = $this->db->pdo->query( 'SELECT * FROM wp_posts WHERE ID = ' . (int) $id )->fetch( \PDO::FETCH_ASSOC );
				return false === $row ? null : new \WP_Post( array_merge( $row, array( 'ID' => (int) $row['ID'] ) ) );
			},
			'get_post_meta'      => function ( $id, $key = '', $single = false ) {
				if ( $this->meta_reads_fail ) {
					$this->db->last_error = 'simulated database error';
					return '';
				}
				return $this->cached_meta( (int) $id )[ $key ][0] ?? '';
			},
			'update_post_meta'   => function ( $id, $key, $value ) {
				if ( null !== $this->meta_write_fails && ( $this->meta_write_fails )( (int) $id, $key ) ) {
					return false;
				}
				$changed          = $this->write_meta( (int) $id, $key, $value );
				$this->meta_cache = array();
				return $changed;
			},
			'add_post_meta'      => function ( $id, $key, $value, $unique = false ) {
				if ( $this->add_meta_fails ) {
					$this->db->last_error = 'simulated database error';
					return false;
				}
				if ( $unique && isset( $this->read_meta( (int) $id )[ $key ] ) ) {
					return false;
				}
				$this->db->seed( 'wp_postmeta', array( 'post_id' => (int) $id, 'meta_key' => $key, 'meta_value' => (string) $value ) );
				$this->meta_cache = array();
				return true;
			},
			'update_meta_cache'  => fn() => true,
			'get_comment'        => fn( $id = 0 ) => isset( $this->comments[ $id ] ) ? new \WP_Comment( $this->comments[ $id ] ) : null,
			'get_comment_meta'   => fn( $id, $key = '', $single = false ) => $this->comment_meta[ $id ][ $key ] ?? '',
			'get_date_from_gmt'  => fn( $gmt ) => $gmt,
			'sanitize_text_field' => fn( $v ) => trim( strip_tags( (string) $v ) ),
			'is_wp_error'        => fn( $v ) => $v instanceof \WP_Error,
			'get_userdata'       => fn( $id ) => (object) array( 'display_name' => 'Tech ' . $id ),
			'wp_get_post_terms'  => fn() => array(),
			// Like core: the priority when the callback is hooked, false otherwise.
			'has_filter'         => function ( $hook, $callback = false ) {
				foreach ( $this->bus->listeners[ $hook ] ?? array() as $listener ) {
					if ( false === $callback || $listener['callback'] === $callback ) {
						return $listener['priority'];
					}
				}
				return false;
			},
			'rest_url'           => fn( $path = '' ) => 'https://example.com/wp-json/' . ltrim( $path, '/' ),
			'get_transient'      => fn( $key ) => $this->transients[ $key ] ?? false,
			'set_transient'      => function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			},
			'register_post_type' => fn() => true,
			'register_post_status' => fn() => true,
		);
		foreach ( $stubs as $name => $callback ) {
			WP_Mock::userFunction( $name, array( 'return' => $callback ) );
		}
	}

	/** Empty the webhook classes' static state, so one test cannot see another's. */
	public static function reset_webhook_statics(): void {
		foreach ( array( Events::class => array( 'records' => array(), 'active' => array() ), Deliveries::class => array( 'claims' => array() ) ) as $class => $statics ) {
			foreach ( $statics as $name => $value ) {
				( new \ReflectionProperty( $class, $name ) )->setValue( null, $value );
			}
		}
	}

	/** Restore what boot_queue() changed; safe on a harness that never finished booting. */
	private function shut_down_queue(): void {
		if ( isset( $this->log_file ) && '' !== $this->log_file ) {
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
		self::reset_webhook_statics();
		WP_Mock::tearDown();
	}

	private function log(): string {
		return (string) file_get_contents( $this->log_file );
	}

	/**
	 * @param array<string, mixed> $args
	 * @return int|\WP_Error
	 */
	private function insert_post( array $args ) {
		$this->inserts[] = $args;
		if ( null !== $this->insert_filter ) {
			$args = ( $this->insert_filter )( $args );
			if ( ! is_array( $args ) ) {
				return $args;
			}
		}
		$meta = $args['meta_input'] ?? array();
		unset( $args['meta_input'] );
		$now     = gmdate( 'Y-m-d H:i:s' );
		$derived = gmdate( 'Y-m-d H:i:s', time() - $this->gmt_drift );
		// Core copies post_date(_gmt) to post_modified(_gmt) for a new post.
		$args += array( 'post_date' => $now, 'post_date_gmt' => $derived );
		// Core unslashes what it stores.
		$args = array_map( fn( $v ) => is_string( $v ) ? stripslashes( $v ) : $v, $args );
		$id   = $this->db->seed( 'wp_posts', $args + array( 'post_modified' => $args['post_date'], 'post_modified_gmt' => $args['post_date_gmt'] ) );
		foreach ( $meta as $key => $value ) {
			$this->write_meta( $id, $key, $value );
		}
		if ( null !== $this->after_insert ) {
			( $this->after_insert )( $id );
		}
		return $id;
	}

	/**
	 * Post meta as this process sees it: cached until the code drops the cache, so
	 * a {@see write_meta()} by "another process" stays invisible to code that does not.
	 *
	 * @return array<string, array<int, string>>
	 */
	private function cached_meta( int $id ): array {
		$drops = count( array_filter( $this->store->calls_to( 'wp_cache_delete' ), fn( $c ) => $id === $c[1] && 'post_meta' === $c[2] ) );
		return $this->meta_cache[ "$id/$drops" ] ??= $this->read_meta( $id );
	}

	/** @return array<string, array<int, string>> */
	private function read_meta( int $id ): array {
		$out = array();
		foreach ( $this->db->pdo->query( "SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = $id ORDER BY meta_id" )->fetchAll( \PDO::FETCH_NUM ) as $row ) {
			$out[ $row[0] ][] = (string) $row[1];
		}
		return $out;
	}

	/** @param mixed $value */
	private function write_meta( int $id, string $key, $value ): bool {
		$value    = is_string( $value ) ? stripslashes( $value ) : (string) $value;
		$existing = $this->read_meta( $id );
		if ( isset( $existing[ $key ] ) && array( $value ) === $existing[ $key ] ) {
			return false; // Core reports an unchanged value as false.
		}
		if ( isset( $existing[ $key ] ) ) {
			$this->db->pdo->prepare( 'UPDATE wp_postmeta SET meta_value = ? WHERE post_id = ? AND meta_key = ?' )->execute( array( $value, $id, $key ) );
		} else {
			$this->db->seed( 'wp_postmeta', array( 'post_id' => $id, 'meta_key' => $key, 'meta_value' => $value ) );
		}
		return true;
	}

	/** @param array<string, mixed> $meta */
	private function add_ticket( int $id = 42, array $meta = array() ): int {
		$this->db->seed( 'wp_posts', array( 'ID' => $id, 'post_type' => 'helpdesk_ticket', 'post_title' => 'Printer', 'post_date_gmt' => '2026-12-01 10:00:00' ) );
		foreach ( $meta + array( '_ticket_status' => 'Open', '_ticket_email' => 'c@example.com', '_swh_version' => '3' ) as $key => $value ) {
			$this->write_meta( $id, $key, $value );
		}
		return $id;
	}

	/** @param array<string, mixed> $meta */
	private function add_reply( int $id, int $ticket_id = 42, array $meta = array() ): int {
		$this->comments[ $id ]     = array( 'comment_ID' => $id, 'comment_post_ID' => $ticket_id, 'comment_type' => 'helpdesk_reply', 'comment_content' => 'Hello', 'comment_date_gmt' => '2026-12-01 10:05:00' );
		$this->comment_meta[ $id ] = $meta;
		return $id;
	}

	/**
	 * @param array<int, string> $events
	 * @return array<string, mixed> The stored subscription, secret included.
	 */
	private function subscribe( array $events = Subscriptions::EVENTS, bool $enabled = true ): array {
		$id  = Subscriptions::create( 'CRM', 'https://hooks.example.com/x', $events, $enabled )['subscription']['id'];
		$sub = Subscriptions::find( $id );
		$this->assertNotNull( $sub );
		return $sub;
	}

	/** @return array<int, array<string, mixed>> Every stored delivery row, oldest first. */
	private function rows(): array {
		return $this->db->pdo->query( "SELECT * FROM wp_posts WHERE post_type = 'swh_webhook_delivery' ORDER BY ID" )->fetchAll( \PDO::FETCH_ASSOC );
	}

	private function status_of( int $id ): ?string {
		$status = $this->db->pdo->query( 'SELECT post_status FROM wp_posts WHERE ID = ' . $id )->fetchColumn();
		return false === $status ? null : (string) $status;
	}

	/** @param mixed $value */
	private function set_column( int $id, string $column, $value ): void {
		$this->db->pdo->prepare( "UPDATE wp_posts SET $column = ? WHERE ID = ?" )->execute( array( $value, $id ) );
	}

	/** @return array<int, array<string, mixed>> Decoded bodies, in queue order. */
	private function bodies(): array {
		return array_map( fn( $row ) => json_decode( (string) base64_decode( $row['post_content'], true ), true ), $this->rows() );
	}
}
