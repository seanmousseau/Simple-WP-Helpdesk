<?php
/**
 * Every tool that deletes data: the per-email delete, "purge all tickets", factory
 * reset, uninstall and the two retention jobs. Deleting cannot be undone, so these
 * tests check what is left as well as what is gone.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\RequestEnded;
use SWH\Tests\Support\TicketTablesWpdb;
use WP_Mock;

require_once dirname( __DIR__ ) . '/Support/ReplyPathHarness.php';
require_once dirname( __DIR__ ) . '/Support/TicketTablesWpdb.php';

final class DataDeletionTest extends TestCase {

	private const OLD  = '2020-01-01 00:00:00';
	private const ZERO = '0000-00-00 00:00:00';
	private const URL  = 'https://example.com/up/';

	private TicketTablesWpdb $db;

	/** @var int[] Media Library items deleted through core. */
	private array $deleted_items = array();

	/** @var array<string, true> Stale meta cache entries, by core cache group: `post_meta:ID` or `comment_meta:ID`. */
	private array $stale_meta = array();

	/** @var array<string, true> Transients that are set. */
	private array $locks = array();

	/** @var string[] Cleared cron hooks. */
	private array $cleared_hooks = array();

	private string $uploads;

	/** Current address of the uploads folder. */
	private string $base_url = 'https://example.com/up';

	private string $log;

	/** A ticket that the database refuses to delete. */
	private int $undeletable = 0;

	/** @var string[] Names (as `swh-helpdesk/a.txt`) of files that stay on disk when deleted. */
	private array $stuck_files = array();

	/** @var callable|null Runs once, the first time the uploads folder is asked for. */
	private $on_first_upload_dir = null;

	/** When true, every `update_post_meta()` and `update_comment_meta()` fails. */
	private bool $all_meta_writes_fail = false;

	/** When true, `update_comment_meta()` fails for attachment lists. */
	private bool $comment_write_fails = false;

	/** When true, `update_post_meta()` fails for attachment lists. */
	private bool $post_meta_write_fails = false;

	/** When true, a retention marker above 0 cannot be written (the park write fails). */
	private bool $park_write_fails = false;

	/** When true, `delete_post_meta()` fails for attachment keys. */
	private bool $key_delete_fails = false;

	/** @var int[] Posts whose retention marker `delete_post_meta()` never removes. */
	private array $stuck_markers = array();

	/** @var array<string, mixed> Transient values, by name. */
	private array $transients = array();

	/** @var string[] Options that `delete_option()` leaves in place. */
	private array $stuck_options = array();

	/** When true, `wp_delete_post()` returns null, as when a hook cancels it. */
	private bool $post_delete_returns_null = false;

	/** When true, the `wp_delete_post()` stub runs the hook that core runs before it deletes a post. */
	private bool $fire_delete_hook = false;

	/** @var array<int, array<int, mixed>> Calls to `delete_metadata()`. */
	private array $metadata_deleted = array();

	/** @var int[] Category term IDs that exist. */
	private array $category_terms = array();

	/** @var int[] Term IDs `wp_delete_term()` was asked to delete. */
	private array $terms_deleted = array();

	/** @var int[] Term IDs `wp_delete_term()` fails for. */
	private array $undeletable_terms = array();

	/** Whether the category taxonomy is registered. */
	private bool $taxonomy_registered = true;

	/** Whether the taxonomy was registered by the uninstall. */
	private bool $taxonomy_registered_by_uninstall = false;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'helpers', 'deprecations', 'class-ticket', 'class-cron', 'class-installer' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		require_once SWH_PLUGIN_DIR . 'admin/class-settings.php';

		$this->db        = new TicketTablesWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->uploads   = sys_get_temp_dir() . '/swh-deletion-' . getmypid();
		mkdir( $this->uploads . '/swh-helpdesk', 0755, true );
		$this->log = $this->uploads . '.log';
		ini_set( 'error_log', $this->log );

		WP_Mock::userFunction( 'is_multisite', array( 'return' => false ) );
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => fn( $tag, $args ) => $args[0] ) );
		$stubs = array(
			'get_post_meta'           => fn( $id, $key, $single = false ) => $this->meta( 'post', $id, $key ),
			'update_post_meta'        => fn( $id, $key, $value ) => ! $this->all_meta_writes_fail && ! ( $this->park_write_fails && '_swh_retention_retry_after' === $key && 0 < $value ) && ! ( $this->post_meta_write_fails && str_starts_with( $key, '_ticket_attachment' ) ) && $this->set_meta( 'post', $id, $key, wp_unslash( $value ) ),
			// A stale object cache hides a key until the cache of that object is dropped.
			'wp_cache_delete'         => function ( $id, $group ) {
				unset( $this->stale_meta[ $group . ':' . $id ] );
				return true;
			},
			'metadata_exists'         => fn( $type, $id, $key ) => ! isset( $this->stale_meta[ $type . '_meta:' . $id ] ) && 0 < (int) $this->db->get_col( $this->db->prepare( "SELECT COUNT(*) FROM wp_{$type}meta WHERE {$type}_id = %d AND meta_key = %s", $id, $key ) )[0],
			'delete_post_meta'        => fn( $id, $key ) => ! ( $this->key_delete_fails && str_starts_with( $key, '_ticket_attachment' ) ) && ! ( '_swh_retention_retry_after' === $key && in_array( $id, $this->stuck_markers, true ) ) && $this->delete_meta( 'post', $id, $key ),
			'get_comment_meta'        => fn( $id, $key, $single = false ) => $this->meta( 'comment', $id, $key ),
			'update_comment_meta'     => fn( $id, $key, $value ) => ! $this->all_meta_writes_fail && ! ( $this->park_write_fails && '_swh_retention_retry_after' === $key && 0 < $value ) && ! ( $this->comment_write_fails && '_attachments' === $key ) && $this->set_meta( 'comment', $id, $key, wp_unslash( $value ) ),
			'delete_comment_meta'     => fn( $id, $key ) => $this->delete_meta( 'comment', $id, $key ),
			'maybe_unserialize'       => fn( $v ) => is_string( $v ) && preg_match( '/^a:.*\}$/s', $v ) ? @unserialize( $v ) : $v,
			// No clean-up may rewrite a reply.
			'wp_update_comment'       => fn( $args ) => $this->fail( 'Changed a comment: ' . json_encode( $args ) ),
			'wp_insert_comment'       => function ( $args ) {
				return $this->add_reply( (int) $args['comment_post_ID'], gmdate( 'Y-m-d H:i:s' ), array(), array( 'content' => $args['comment_content'] ) );
			},
			'get_post'                => function ( $id ) {
				$row = $this->db->get_col( "SELECT post_type FROM wp_posts WHERE ID = $id" );
				return array() === $row ? null : (object) array(
					'ID'          => $id,
					'post_type'   => $row[0],
					'post_parent' => $this->meta( 'post', $id, 'parent' ),
				);
			},
			'wp_get_attachment_url'   => fn( $id ) => self::URL . $this->meta( 'post', $id, '_wp_attached_file' ),
			'wp_delete_attachment'    => function ( $id ) {
				$this->deleted_items[] = $id;
				return true;
			},
			'wp_delete_post'          => function ( $id, $force = false ) {
				$this->assertTrue( $force );
				if ( $id === $this->undeletable ) {
					return false;
				}
				if ( $this->post_delete_returns_null ) {
					return null;
				}
				if ( $this->fire_delete_hook ) {
					// Core runs this before it removes the post, its comments and its meta.
					swh_delete_files_before_ticket_delete(
						$id,
						new \WP_Post(
							array(
								'ID'        => $id,
								'post_type' => (string) $this->db->get_col( "SELECT post_type FROM wp_posts WHERE ID = $id" )[0],
							)
						)
					);
				}
				$this->db->run( 'DELETE FROM wp_posts WHERE ID = ?', array( $id ) );
				$this->db->run( 'DELETE FROM wp_postmeta WHERE post_id = ?', array( $id ) );
				$this->db->run( 'DELETE FROM wp_commentmeta WHERE comment_id IN (SELECT comment_ID FROM wp_comments WHERE comment_post_ID = ?)', array( $id ) );
				$this->db->run( 'DELETE FROM wp_comments WHERE comment_post_ID = ?', array( $id ) );
				$post     = new \WP_Post();
				$post->ID = $id;
				return $post;
			},
			'wp_delete_file'          => function ( $path ) {
				foreach ( $this->stuck_files as $name ) {
					if ( str_ends_with( $path, '/' . $name ) ) {
						return null;
					}
				}
				return unlink( $path );
			},
			'wp_date'                 => fn( $format, $time ) => gmdate( 'Y-m-d', $time ),
			'get_comment'             => function ( $id ) {
				$comment                   = new \WP_Comment( array() );
				$comment->comment_ID       = (string) $id;
				$comment->comment_post_ID  = (string) $this->db->get_col( "SELECT comment_post_ID FROM wp_comments WHERE comment_ID = $id" )[0];
				$comment->comment_date_gmt = (string) $this->db->get_col( "SELECT comment_date_gmt FROM wp_comments WHERE comment_ID = $id" )[0];
				return $comment;
			},
			'wp_get_upload_dir'       => function () {
				if ( null !== $this->on_first_upload_dir ) {
					$run                       = $this->on_first_upload_dir;
					$this->on_first_upload_dir = null;
					$run();
				}
				return array(
					'basedir' => $this->uploads,
					'baseurl' => $this->base_url,
				);
			},
			'get_option'              => function ( $key, $fallback = false ) {
				$rows = $this->db->get_col( $this->db->prepare( 'SELECT option_value FROM wp_options WHERE option_name = %s', $key ) );
				return array() === $rows ? $fallback : unserialize( $rows[0] );
			},
			'update_option'           => function ( $key, $value ) {
				$this->db->run( 'REPLACE INTO wp_options VALUES (?, ?)', array( $key, serialize( $value ) ) );
				return true;
			},
			'add_option'              => function ( $key, $value ) {
				$this->db->run( 'INSERT OR IGNORE INTO wp_options VALUES (?, ?)', array( $key, serialize( $value ) ) );
				return true;
			},
			'delete_option'           => function ( $key ) {
				if ( in_array( $key, $this->stuck_options, true ) ) {
					return false;
				}
				$this->db->run( 'DELETE FROM wp_options WHERE option_name = ?', array( $key ) );
				return true;
			},
			'get_transient'           => fn( $key ) => $this->locks[ $key ] ?? ( $this->transients[ $key ] ?? false ),
			'set_transient'           => function ( $key, $value = 1 ) {
				if ( 'swh_orphan_marker_cursor' === $key ) {
					$this->transients[ $key ] = $value;
					return true;
				}
				return $this->locks[ $key ] = true;
			},
			'delete_transient'        => function ( $key ) {
				unset( $this->locks[ $key ], $this->transients[ $key ] );
				return true;
			},
			'wp_clear_scheduled_hook' => function ( $hook ) {
				$this->cleared_hooks[] = $hook;
				return 1;
			},
			'wp_next_scheduled'       => fn() => 1,
			'delete_metadata'         => function ( ...$args ) {
				$this->metadata_deleted[] = $args;
				return true;
			},
			'taxonomy_exists'         => fn() => $this->taxonomy_registered,
			'register_taxonomy'       => function () {
				$this->taxonomy_registered           = true;
				$this->taxonomy_registered_by_uninstall = true;
			},
			'get_terms'               => fn() => $this->taxonomy_registered ? $this->category_terms : new \WP_Error( 'invalid_taxonomy' ),
			'wp_delete_term'          => function ( $id ) {
				$this->terms_deleted[] = $id;
				return in_array( $id, $this->undeletable_terms, true ) ? new \WP_Error( 'x', 'secret message' ) : true;
			},
			'get_users'               => fn() => array(),
			'remove_role'             => fn() => null,
			'trailingslashit'         => fn( $path ) => rtrim( (string) $path, '/' ) . '/',
			'current_user_can'        => fn() => true,
			'wp_verify_nonce'         => fn() => 1,
			'sanitize_text_field'     => fn( $v ) => trim( (string) $v ),
			'sanitize_email'          => fn( $v ) => trim( (string) $v ),
			'wp_unslash'              => fn( $v ) => $v,
			'admin_url'               => fn( $path = '' ) => 'https://example.com/wp-admin/' . $path,
			'add_query_arg'           => fn( $args, $url ) => $url . '&' . http_build_query( $args ),
			'wp_safe_redirect'        => function ( $url ) {
				throw new RequestEnded( 'redirect', $url, 302 );
			},
		);
		WP_Mock::userFunction( 'wp_die', array( 'return' => fn( $message ) => throw new RequestEnded( 'die', $message, 500 ) ) );
		foreach ( $stubs as $name => $callback ) {
			WP_Mock::userFunction( $name, array( 'return' => $callback ) );
		}
		swh_file_search_dirs( true );
	}

	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['wpdb'] );
		ini_restore( 'error_log' );
		is_file( $this->log ) && unlink( $this->log );
		$found = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->uploads, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $found as $file ) {
			$file->isDir() ? rmdir( (string) $file ) : unlink( (string) $file );
		}
		if ( is_dir( $this->uploads ) ) {
			rmdir( $this->uploads );
		}
		if ( is_dir( WP_CONTENT_DIR ) ) {
			$left = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( WP_CONTENT_DIR, \FilesystemIterator::SKIP_DOTS ), \RecursiveIteratorIterator::CHILD_FIRST );
			foreach ( $left as $file ) {
				$file->isLink() || ! $file->isDir() ? unlink( (string) $file ) : rmdir( (string) $file );
			}
			rmdir( WP_CONTENT_DIR );
		}
		WP_Mock::tearDown();
	}

	/** @return mixed */
	private function meta( string $type, int $id, string $key ) {
		$rows = $this->db->get_col( $this->db->prepare( "SELECT meta_value FROM wp_{$type}meta WHERE {$type}_id = %d AND meta_key = %s", $id, $key ) );
		return array() === $rows ? '' : maybe_unserialize( $rows[0] );
	}

	/** @param mixed $value */
	private function set_meta( string $type, int $id, string $key, $value ): bool {
		$this->delete_meta( $type, $id, $key );
		$this->db->run( "INSERT INTO wp_{$type}meta ({$type}_id, meta_key, meta_value) VALUES (?, ?, ?)", array( $id, $key, is_array( $value ) ? serialize( $value ) : $value ) );
		return true;
	}

	private function delete_meta( string $type, int $id, string $key ): bool {
		$this->db->run( "DELETE FROM wp_{$type}meta WHERE {$type}_id = ? AND meta_key = ?", array( $id, $key ) );
		return true;
	}

	/** Put a file on disk, for example `swh-helpdesk/a.txt`, and return its URL. */
	private function file( string $name ): string {
		$path = $this->uploads . '/' . $name;
		is_dir( dirname( $path ) ) || mkdir( dirname( $path ), 0755, true );
		touch( $path );
		return self::URL . $name;
	}

	/** @return string[] Every file left in the uploads folder. */
	private function files_left(): array {
		$out = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $this->uploads, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$out[] = substr( (string) $file, strlen( $this->uploads ) + 1 );
		}
		sort( $out );
		return $out;
	}

	/**
	 * Add a post.
	 *
	 * @param array<string, mixed> $meta Post meta.
	 */
	private function add_post( int $id, string $gmt = self::OLD, array $meta = array(), string $local = '', string $type = 'helpdesk_ticket', string $status = 'publish' ): void {
		$this->db->run( 'INSERT INTO wp_posts VALUES (?, ?, ?, ?, ?)', array( $id, $type, $status, '' === $local ? $gmt : $local, $gmt ) );
		foreach ( $meta as $key => $value ) {
			$this->set_meta( 'post', $id, $key, $value );
		}
	}

	/**
	 * Add a reply and return its ID.
	 *
	 * @param string[]              $urls Attachment URLs.
	 * @param array<string, string> $more `content`, `status` or `local` date.
	 */
	private function add_reply( int $ticket_id, string $gmt = self::OLD, array $urls = array(), array $more = array() ): int {
		$this->db->run(
			"INSERT INTO wp_comments (comment_post_ID, comment_type, comment_approved, comment_content, comment_date, comment_date_gmt) VALUES (?, 'helpdesk_reply', ?, ?, ?, ?)",
			array( $ticket_id, $more['status'] ?? '1', $more['content'] ?? 'Text', $more['local'] ?? $gmt, $gmt )
		);
		$id = (int) $this->db->get_col( 'SELECT MAX(comment_ID) FROM wp_comments' )[0];
		if ( array() !== $urls ) {
			$this->set_meta( 'comment', $id, '_attachments', $urls );
		}
		return $id;
	}

	/** @return string[] Comment texts of a ticket. */
	private function texts( int $ticket_id ): array {
		return $this->db->get_col( "SELECT comment_content FROM wp_comments WHERE comment_post_ID = $ticket_id ORDER BY comment_ID" );
	}

	private static function days_ago( float $days ): string {
		return gmdate( 'Y-m-d H:i:s', time() - (int) ( $days * 86400 ) );
	}

	private function run_retention( string $job, int $days = 30 ): void {
		update_option( "swh_retention_{$job}_days", $days );
		for ( $i = 0; $i < 10; $i++ ) {
			( 'tickets' === $job ) ? swh_process_retention_tickets() : swh_process_retention_attachments();
		}
	}

	/** Add a post with one file of its own and one reply with a file, both on disk. */
	private function add( int $id, string $status, string $email = 'client@example.com', string $type = 'helpdesk_ticket', string $modified = self::OLD ): void {
		$meta = array(
			'_ticket_email'       => $email,
			'_ticket_attachments' => array( $this->file( "swh-helpdesk/root$id.txt" ) ),
		);
		$this->add_post( $id, $modified, $meta, '', $type, $status );
		$this->add_reply( $id, $modified, array( $this->file( "swh-helpdesk/reply$id.txt" ) ), array( 'status' => 'trash' === $status ? 'post-trashed' : '1' ) );
	}

	/** One ticket per status, 1 to 8, and things that must survive every tool. */
	private function seed(): void {
		foreach ( array( 'publish', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit', 'from-a-removed-plugin' ) as $i => $status ) {
			$this->add( $i + 1, $status );
		}
		$this->add( 50, 'publish', 'client@example.com', 'page' );
		$this->add( 51, 'trash', 'client@example.com', 'shop_order' );
	}

	/** @return int[] */
	private function remaining(): array {
		return array_map( 'intval', $this->db->get_col( 'SELECT ID FROM wp_posts ORDER BY ID' ) );
	}

	/** @param int[] $ids */
	private function assert_only_files_left( array $ids ): void {
		$expected = array();
		foreach ( $ids as $id ) {
			array_push( $expected, "reply$id.txt", "root$id.txt" );
		}
		sort( $expected );
		$actual = array_map( 'basename', (array) glob( $this->uploads . '/swh-helpdesk/*.txt' ) );
		sort( $actual );
		$this->assertSame( $expected, $actual );
	}

	/** @param array<string, string> $fields */
	private function press( string $button, array $fields = array() ): string {
		$_POST = array(
			$button            => '1',
			'swh_danger_nonce' => 'n',
		) + $fields;
		try {
			swh_handle_settings_save();
		} catch ( RequestEnded $e ) {
			return (string) $e->payload;
		}
		$this->fail( 'The handler must redirect.' );
	}

	public function test_client_delete_finds_every_status_and_counts_it(): void {
		$this->seed();
		$url = $this->press( 'swh_gdpr_delete', array( 'swh_gdpr_email' => 'client@example.com' ) );

		$this->assertSame( array( 50, 51 ), $this->remaining(), 'Other post types with the same meta must survive.' );
		$this->assertStringContainsString( 'swh_count=8', $url );
		$this->assert_only_files_left( array( 50, 51 ) );
	}

	public function test_client_delete_matches_only_that_address(): void {
		$others = array( 'a.client@example.com', 'client@example.com.au', 'cliént@example.com', 'client@example.co', 'cl_ent@example.com', 'cl%@example.com', '' );
		foreach ( $others as $i => $email ) {
			$this->add( 10 + $i, 0 === $i % 2 ? 'trash' : 'publish', $email );
		}
		$this->add( 1, 'trash', 'Client@Example.com' );
		$survivors = range( 10, 16 );

		$url = $this->press( 'swh_gdpr_delete', array( 'swh_gdpr_email' => 'client@example.com' ) );
		$this->assertSame( $survivors, $this->remaining() );
		$this->assertStringContainsString( 'swh_count=1&', $url );
		$this->assert_only_files_left( $survivors );

		// The query alone is exact too, without the second comparison in PHP.
		$this->assertSame(
			array( 15 ),
			swh_find_ticket_ids_in_any_status(
				array(
					'meta_key'   => '_ticket_email',
					'meta_value' => 'cl%@example.com',
				)
			)
		);
		$this->press( 'swh_gdpr_delete', array( 'swh_gdpr_email' => 'cl_ent@example.com' ) );
		$this->press( 'swh_gdpr_delete', array( 'swh_gdpr_email' => '%' ) );
		$this->assertSame( array( 10, 11, 12, 13, 15, 16 ), $this->remaining(), 'Wildcards are ordinary characters.' );
	}

	public function test_client_delete_without_an_address_deletes_nothing(): void {
		$this->add( 1, 'publish', '' );
		$this->add( 2, 'trash' );
		$this->assertStringContainsString( 'gdpr_fail', $this->press( 'swh_gdpr_delete', array( 'swh_gdpr_email' => ' ' ) ) );
		$this->assertSame( array(), swh_find_client_ticket_ids( '' ) );
		$this->assertSame( array( 1, 2 ), $this->remaining() );
	}

	public function test_purge_deletes_tickets_in_every_status(): void {
		$this->seed();
		$this->press( 'swh_purge_tickets' );
		$this->assertSame( array( 50, 51 ), $this->remaining() );
		$this->assert_only_files_left( array( 50, 51 ) );
	}

	private function seed_settings(): void {
		update_option( 'swh_db_version', '4.1.1' );
		update_option( 'swh_closed_status', 'Done' );
		update_option( 'swh_settings_general', array( 'closed_status' => 'Done' ) );
		update_option(
			'swh_settings_tools',
			array(
				'spam_method'         => 'turnstile',
				'delete_on_uninstall' => 'yes',
			)
		);
		update_option(
			'swh_settings_integrations',
			array(
				'inbound_secret' => 'SECRET',
				'api_keys'       => array( array( 'hash' => 'HASH' ) ),
			)
		);
		update_option( 'swh_settings_added_later', array( 'x' => 1 ) );
		update_option( 'swh_global_views', array( array( 'id' => 'v' ) ) );
		update_option( 'swh_rl_abc', 1 );
		update_option( '_swh_rl_swh_rl_ip_abc', array( 1 ) );
		// Not ours: in LIKE, an unescaped `_` matches any character.
		update_option( 'swhXsettings_other', 'keep' );
		update_option( 'my_swh_settings_copy', 'keep' );
		update_option( 'xswh_rl_abc', 'keep' );
	}

	/** @return string[] */
	private function option_names(): array {
		return $this->db->get_col( 'SELECT option_name FROM wp_options ORDER BY option_name' );
	}

	public function test_factory_reset_restores_every_default(): void {
		$this->seed();
		$this->seed_settings();
		$this->press( 'swh_factory_reset' );

		$this->assertSame( array( 50, 51 ), $this->remaining() );
		$this->assert_only_files_left( array( 50, 51 ) );
		$stored = implode( "\n", $this->db->get_col( "SELECT option_value FROM wp_options WHERE option_name LIKE 'swh%'" ) );
		foreach ( array( 'SECRET', 'HASH', 'turnstile"', 'Done' ) as $old ) {
			$this->assertStringNotContainsString( $old, $stored );
		}
		$this->assertNotContains( 'swh_global_views', $this->option_names() );
		$this->assertNotContains( 'swh_settings_added_later', $this->option_names() );

		// Both storage layouts hold the same default for every setting.
		foreach ( swh_get_defaults() as $key => $default ) {
			$this->assertSame( $default, get_option( $key, 'missing' ), $key );
			$entry = \SWH\Settings\Migration::group_for( $key );
			$this->assertNotNull( $entry, $key );
			$this->assertSame( $default, swh_get_option( $entry[0], $entry[1], 'missing' ), $key );
		}
		$this->assertSame( array(), swh_get_option( 'integrations', 'api_keys', 'missing' ) );

		// The next request starts from a finished migration and changes nothing.
		$before = $this->db->get_col( 'SELECT option_name || option_value FROM wp_options ORDER BY 1' );
		( new \SWH\Settings\Migration() )->run();
		swh_run_upgrade_routine();
		$this->assertSame( $before, $this->db->get_col( 'SELECT option_name || option_value FROM wp_options ORDER BY 1' ) );
	}

	public function test_uninstall_leaves_no_ticket_file_or_option(): void {
		$this->seed();
		$this->seed_settings();
		foreach ( swh_get_defaults() as $key => $value ) {
			add_option( $key, $value );
		}
		swh_uninstall();

		$this->assertSame( array( 50, 51 ), $this->remaining() );
		$this->assert_only_files_left( array( 50, 51 ) );
		$this->assertSame( array( 'my_swh_settings_copy', 'swhXsettings_other', 'xswh_rl_abc' ), $this->option_names() );
		$this->assertContains( 'swh_sla_check_event', $this->cleared_hooks );
	}

	public function test_uninstall_removes_personal_view_user_meta_for_every_user(): void {
		$this->seed_settings();
		swh_uninstall();

		$this->assertSame(
			array(
				array( 'user', 0, 'swh_personal_views', '', true ),
				array( 'user', 0, 'swh_hidden_global_views', '', true ),
				array( 'user', 0, 'swh_default_view', '', true ),
			),
			$this->metadata_deleted
		);
	}

	public function test_uninstall_leaves_user_views_when_the_opt_in_is_off(): void {
		$this->taxonomy_registered = true;
		$this->category_terms      = array( 7 );
		update_option( 'swh_settings_tools', array( 'delete_on_uninstall' => 'no' ) );
		swh_uninstall();

		$this->assertSame( array(), $this->metadata_deleted );
		$this->assertSame( array(), $this->terms_deleted );
	}

	public function test_uninstall_removes_helpdesk_category_terms(): void {
		$this->seed_settings();
		$this->category_terms = array( 7, 9, 12 );
		swh_uninstall();

		$this->assertSame( array( 7, 9, 12 ), $this->terms_deleted );
	}

	public function test_uninstall_registers_the_taxonomy_when_it_is_not_registered(): void {
		$this->seed_settings();
		$this->taxonomy_registered = false;
		$this->category_terms      = array( 7 );
		swh_uninstall();

		$this->assertTrue( $this->taxonomy_registered_by_uninstall );
		$this->assertSame( array( 7 ), $this->terms_deleted );
	}

	public function test_a_failed_term_delete_does_not_stop_the_uninstall(): void {
		$this->seed_settings();
		$this->category_terms    = array( 7, 9 );
		$this->undeletable_terms = array( 7 );
		swh_uninstall();

		$this->assertSame( array( 7, 9 ), $this->terms_deleted, 'The next term is still tried.' );
		$log = (string) file_get_contents( $this->log );
		$this->assertStringContainsString( 'category 7', $log, 'The log names the term ID.' );
		$this->assertStringNotContainsString( 'secret message', $log );
		$this->assertNotContains( 'swh_settings_tools', $this->option_names(), 'The settings are still deleted at the end.' );
	}

	/** Puts the two folder-protection files in place and returns their paths. */
	private function protect_folder(): array {
		$paths = array( $this->uploads . '/swh-helpdesk/.htaccess', $this->uploads . '/swh-helpdesk/index.php' );
		foreach ( $paths as $path ) {
			touch( $path );
		}
		return $paths;
	}

	public function test_uninstall_removes_the_folder_protection_when_every_file_is_gone(): void {
		$this->add( 1, 'publish' );
		$this->seed_settings();
		$paths = $this->protect_folder();

		swh_uninstall();

		foreach ( $paths as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
		$this->assertFileDoesNotExist( $this->uploads . '/swh-helpdesk', 'The empty folder goes too.' );
	}

	public function test_uninstall_keeps_the_folder_protection_when_a_file_is_left(): void {
		$this->add( 1, 'publish' );
		$this->seed_settings();
		$paths             = $this->protect_folder();
		$this->stuck_files = array( 'swh-helpdesk/root1.txt' );

		swh_uninstall();

		foreach ( $paths as $path ) {
			$this->assertFileExists( $path, 'A private file is still in the folder, so it stays protected.' );
		}
		$log = (string) file_get_contents( $this->log );
		$this->assertStringContainsString( 'folder protection kept', $log );
		$line = array_values( array_filter( explode( "\n", $log ), fn( $l ) => str_contains( $l, 'folder protection kept' ) ) )[0];
		$this->assertStringContainsString( $this->uploads, $line, 'The log names the folder.' );
		$this->assertDoesNotMatchRegularExpression( '/\d|\.txt/', str_replace( realpath( $this->uploads ) ?: $this->uploads, '', substr( $line, (int) strpos( $line, 'Simple WP Helpdesk' ) ) ), 'No ticket ID or file name.' );
	}

	public function test_an_uninstall_retry_keeps_the_folder_protection_while_a_file_is_still_there(): void {
		// The first run deleted the tickets but left a file. The retry has no ticket to blame.
		$this->seed_settings();
		$paths = $this->protect_folder();
		$this->file( 'swh-helpdesk/left.txt' );

		swh_uninstall();

		foreach ( $paths as $path ) {
			$this->assertFileExists( $path, 'The guards stay while a private file is in the folder.' );
		}
		$this->assertFileExists( $this->uploads . '/swh-helpdesk/left.txt' );
	}

	public function test_an_uninstall_with_an_empty_folder_removes_the_guards(): void {
		$this->seed_settings();
		$paths = $this->protect_folder();

		swh_uninstall();

		foreach ( $paths as $path ) {
			$this->assertFileDoesNotExist( $path );
		}
	}

	public function test_uninstall_does_not_say_files_are_deleted_when_one_is_left(): void {
		$this->add( 1, 'publish' );
		$this->seed_settings();
		$this->stuck_files   = array( 'swh-helpdesk/root1.txt' );
		$this->stuck_options = array( 'swh_global_views' );
		try {
			swh_uninstall();
			$this->fail( 'Uninstall must stop.' );
		} catch ( RequestEnded $e ) {
			$this->assertStringContainsString( 'helpdesk settings', (string) $e->payload );
			$this->assertStringNotContainsString( 'and files are deleted', (string) $e->payload );
			$this->assertStringContainsString( 'files are left', (string) $e->payload );
		}
	}

	public function test_factory_reset_that_stops_in_the_settings_step_says_so_and_keeps_the_files_notice(): void {
		$this->reset_tickets();
		$this->seed_settings();
		$this->stuck_files   = array( 'swh-helpdesk/root1.txt' );
		$this->stuck_options = array( 'swh_global_views' );
		$url                 = $this->press( 'swh_factory_reset' );
		$this->assertStringContainsString( 'swh_notice=reset_incomplete', $url );
		$this->assertStringContainsString( 'swh_files_left=1', $url );
		$this->assertStringNotContainsString( 'swh_notice=delete_failed', $url );
		$this->assertSame( array(), $this->remaining(), 'The tickets were deleted before the step stopped.' );
	}

	public function test_uninstall_keeps_everything_when_not_asked_to_delete(): void {
		$this->seed();
		$this->seed_settings();
		swh_set_option( 'tools', 'delete_on_uninstall', 'no' );
		$before = $this->option_names();
		swh_uninstall();
		$this->assertCount( 10, $this->remaining() );
		$this->assertSame( $before, $this->option_names() );
	}

	public function test_ticket_retention_deletes_old_tickets_in_every_status(): void {
		$this->seed();
		$this->add( 20, 'trash', 'client@example.com', 'helpdesk_ticket', gmdate( 'Y-m-d H:i:s' ) );
		update_option( 'swh_retention_tickets_days', 30 );

		swh_process_retention_tickets();
		$this->assertCount( 10, $this->remaining(), 'One ticket per run.' );
		for ( $i = 0; $i < 10; $i++ ) {
			swh_process_retention_tickets();
		}
		$this->assertSame( array( 20, 50, 51 ), $this->remaining(), 'Recent tickets and other post types must survive.' );
		$this->assert_only_files_left( array( 20, 50, 51 ) );
	}

	public function test_attachment_retention_deletes_old_files_in_every_status(): void {
		$this->seed();
		$this->add( 20, 'trash', 'client@example.com', 'helpdesk_ticket', gmdate( 'Y-m-d H:i:s' ) );
		$this->run_retention( 'attachments' );
		$this->assertCount( 11, $this->remaining(), 'This job deletes files, never tickets.' );
		$this->assert_only_files_left( array( 20, 50, 51 ) );
	}

	public function test_retention_deletes_a_file_that_lives_in_a_fallback_folder(): void {
		$fallback = WP_CONTENT_DIR . '/uploads/swh-helpdesk';
		mkdir( $fallback, 0755, true );
		touch( $fallback . '/moved.txt' );
		// A decoy next to the tree, and one a `..` URL points to: neither may go.
		touch( WP_CONTENT_DIR . '/uploads/decoy.txt' );
		swh_file_search_dirs( true );
		$this->add_post(
			1,
			self::OLD,
			array(
				'_ticket_email'       => 'a@example.com',
				'_ticket_attachments' => array( self::URL . 'swh-helpdesk/moved.txt', self::URL . 'swh-helpdesk/../decoy.txt' ),
			),
			'',
			'helpdesk_ticket',
			'publish'
		);
		$this->run_retention( 'attachments' );
		$this->assertFileDoesNotExist( $fallback . '/moved.txt', 'The file in the fallback folder is deleted with its ticket.' );
		$this->assertFileExists( WP_CONTENT_DIR . '/uploads/decoy.txt', 'Nothing outside the swh-helpdesk tree is deleted.' );
	}

	public function test_uninstall_does_not_touch_a_swh_helpdesk_folder_that_is_a_link(): void {
		$this->add( 1, 'publish' );
		$this->seed_settings();
		$elsewhere = $this->uploads . '-linked';
		mkdir( $elsewhere, 0755, true );
		touch( $elsewhere . '/index.php' );
		mkdir( WP_CONTENT_DIR . '/uploads', 0755, true );
		symlink( $elsewhere, WP_CONTENT_DIR . '/uploads/swh-helpdesk' );
		swh_file_search_dirs( true );
		swh_uninstall();
		$this->assertFileExists( $elsewhere . '/index.php', 'A linked folder is left alone.' );
		unlink( $elsewhere . '/index.php' );
		rmdir( $elsewhere );
	}

	/** Tickets merged by an earlier version both list the file. */
	public function test_a_shared_file_stays_until_nothing_refers_to_it(): void {
		$shared = $this->file( 'swh-helpdesk/shared.txt' );
		$quoted = $this->file( 'swh-helpdesk/quoted.txt' );
		$this->add_post(
			1,
			self::OLD,
			array(
				'_ticket_email'       => 'a@example.com',
				'_ticket_attachments' => array( $shared ),
			)
		);
		$this->add_reply( 1, self::OLD, array( $quoted ) );
		// The site has moved to https since the second ticket was made.
		$this->add_post(
			2,
			self::OLD,
			array(
				'_ticket_email'       => 'b@example.com',
				'_ticket_attachments' => array( str_replace( 'https:', 'http:', $shared ) ),
			),
			'',
			'helpdesk_ticket',
			'trash'
		);
		$this->add_reply( 2, self::OLD, array( $quoted ), array( 'status' => 'post-trashed' ) );

		$this->press( 'swh_gdpr_delete', array( 'swh_gdpr_email' => 'a@example.com' ) );
		$this->assertSame( array( 2 ), $this->remaining() );
		$this->assertSame( array( 'swh-helpdesk/quoted.txt', 'swh-helpdesk/shared.txt' ), $this->files_left() );

		$this->set_meta( 'post', 2, '_ticket_attachments', array( $shared ) );
		$this->press( 'swh_purge_tickets' );
		$this->assertSame( array(), $this->files_left() );
	}

	public function test_only_an_exact_reference_from_a_ticket_keeps_a_file(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/a_1.txt' ) ) ) );
		$this->add_post( 2, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/a_1.txt2' ), $this->file( 'swh-helpdesk/aa_1.txt' ), $this->file( 'swh-helpdesk/ab1.txt' ) ) ) );
		$this->add_post( 3, self::OLD, array( '_ticket_attachments' => array( self::URL . 'swh-helpdesk/a_1.txt' ) ), '', 'page' );
		swh_delete_ticket_and_files( 1 );
		$this->assertSame( array( 'swh-helpdesk/a_1.txt2', 'swh-helpdesk/aa_1.txt', 'swh-helpdesk/ab1.txt' ), $this->files_left() );
	}

	public function test_attachment_retention_keeps_a_file_that_a_newer_ticket_or_reply_uses(): void {
		$now = gmdate( 'Y-m-d H:i:s' );
		foreach ( array( 'merged', 'own', 'answer' ) as $name ) {
			$url[ $name ] = $this->file( "swh-helpdesk/$name.txt" );
		}
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $url['merged'], $url['own'] ) ) );
		$this->add_reply( 1, $now, array( $url['own'] ) );
		$old = $this->add_reply( 1, self::OLD, array( $url['answer'] ) );
		$this->add_post( 2, $now, array( '_ticket_attachments' => array( $url['merged'] ) ) );
		$this->add_reply( 2, $now, array( $url['answer'] ) );

		$this->run_retention( 'attachments' );
		$this->assertSame( array( 'swh-helpdesk/answer.txt', 'swh-helpdesk/merged.txt', 'swh-helpdesk/own.txt' ), $this->files_left() );
		$this->assertSame( '', get_post_meta( 1, '_ticket_attachments', true ), 'The old ticket lets go of the file.' );
		$this->assertSame( '', get_comment_meta( $old, '_attachments', true ) );

		$this->db->run( 'UPDATE wp_posts SET post_modified_gmt = ?', array( self::OLD ) );
		$this->db->run( 'UPDATE wp_comments SET comment_date_gmt = ?', array( self::OLD ) );
		$this->run_retention( 'attachments' );
		$this->assertSame( array(), $this->files_left(), 'The last one to expire deletes it.' );
	}

	/** @dataProvider ways_to_delete_files */
	public function test_media_library_files_are_never_deleted( string $way ): void {
		// The second item was edited in WordPress, which keeps the original under `full-orig`.
		$logo   = $this->file( '2026/01/logo.png' );
		$photo  = $this->file( '2026/01/photo.jpg' );
		$legacy = $this->file( '2024/03/uploaded-by-v1.7.txt' );
		// Outside the uploads folder.
		$outside = $this->uploads . '-outside.txt';
		touch( $outside );
		$this->add_post( 900, self::OLD, array( '_wp_attached_file' => '2026/01/logo.png' ), '', 'attachment', 'inherit' );
		$this->add_post(
			901,
			self::OLD,
			array(
				'_wp_attached_file'           => '2026/01/photo-e17.jpg',
				'_wp_attachment_backup_sizes' => array( 'full-orig' => array( 'file' => 'photo.jpg' ) ),
			),
			'',
			'attachment',
			'inherit'
		);
		$this->add_post( 1 );
		$reply = $this->add_reply( 1, self::OLD, array( $logo, $photo, $legacy, $this->file( 'swh-helpdesk/own.txt' ), self::URL . 'swh-helpdesk/../../' . basename( $outside ) ) );
		swh_delete_file_by_url( $legacy );
		$this->assertContains( '2024/03/uploaded-by-v1.7.txt', $this->files_left(), 'The helper for new uploads only touches its own folder.' );

		'delete' === $way ? swh_delete_ticket_and_files( 1 ) : $this->run_retention( 'attachments' );
		$survived = file_exists( $outside ) && unlink( $outside );
		$this->assertTrue( $survived );
		$this->assertSame( '', get_comment_meta( $reply, '_attachments', true ) );
		$this->assertSame( array( '2026/01/logo.png', '2026/01/photo.jpg' ), $this->files_left(), 'Files the plugin uploaded itself do go.' );
	}

	/** @return array<string, array{string}> */
	public static function ways_to_delete_files(): array {
		return array(
			'ticket delete'        => array( 'delete' ),
			'attachment retention' => array( 'retention' ),
		);
	}

	/** A library file is recognised by its folder and its exact name, not by a similar name. */
	public function test_library_items_are_matched_exactly(): void {
		$items = array(
			array( '_wp_attached_file' => '2026/01/2026-passport-scan.pdf' ),
			array(
				'_wp_attached_file'       => '2018/05/scan.pdf',
				'_wp_attachment_metadata' => array( 'file' => '2018/05/scan.pdf' ),
			),
			array(
				'_wp_attached_file'       => '2019/05/my-scan.pdf',
				'_wp_attachment_metadata' => array( 'sizes' => array( 'full' => array( 'file' => 'my-scan.pdf' ) ) ),
			),
			array(
				'_wp_attached_file'       => '2019/05/deeper/other.pdf',
				'_wp_attachment_metadata' => array( 'original_image' => 'scan.pdf' ),
			),
			array(
				'_wp_attached_file'       => 'x2019/05/other.pdf',
				'_wp_attachment_metadata' => array( 'original_image' => 'scan.pdf' ),
			),
			array(
				'_wp_attached_file'       => '2019/05/big-scaled.jpg',
				'_wp_attachment_metadata' => array(
					'original_image' => 'big.jpg',
					'sizes'          => array( 'thumbnail' => array( 'file' => 'big-150x150.jpg' ) ),
				),
			),
			array(
				'_wp_attached_file'       => '2019/05/torn.jpg',
				'_wp_attachment_metadata' => 'a:1:{s:14:"original_image";s:99:"torn-original.jpg";}',
			),
			array( '_wp_attached_file' => $this->uploads . '/2017/01/full-path.jpg' ),
			array(
				'_wp_attached_file'       => 'root-scaled.jpg',
				'_wp_attachment_metadata' => array( 'original_image' => 'root.jpg' ),
			),
		);
		foreach ( $items as $i => $meta ) {
			$this->add_post( 900 + $i, self::OLD, $meta, '', 'attachment', 'inherit' );
		}
		$library = array( '2017/01/full-path.jpg', '2019/05/big-150x150.jpg', '2019/05/big.jpg', '2019/05/torn-original.jpg', 'root.jpg' );
		$client  = array( '2019/05/scan.pdf', '2019/06/big.jpg', '2019/05/root.jpg' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array_map( fn( $n ) => $this->file( $n ), array_merge( $library, $client ) ) ) );
		$this->assertTrue( swh_delete_ticket_and_files( 1 ) );
		$this->assertSame( $library, $this->files_left() );
	}

	/**
	 * @dataProvider moved_sites
	 * @param string[] $names Files stored under the old address.
	 */
	public function test_files_are_found_after_the_site_address_changes( string $old, string $new, array $names ): void {
		$this->base_url = $new;
		foreach ( array( 'delete', 'retention' ) as $way ) {
			$outside = $this->uploads . '-outside.txt';
			touch( $outside );
			array_map( fn( $n ) => $this->file( $n ), $names );
			$urls = array_map( fn( $n ) => $old . $n, array_merge( $names, array( 'swh-helpdesk/../../' . basename( $outside ), '../' . basename( $outside ) ) ) );
			$this->add_post( 1, self::OLD, array( '_ticket_attachments' => $urls ) );
			'delete' === $way ? swh_delete_ticket_and_files( 1 ) : $this->run_retention( 'attachments' );
			$this->assertTrue( file_exists( $outside ) && unlink( $outside ), 'Outside the uploads folder.' );
			$this->assertSame( array(), $this->files_left(), $way );
		}
	}

	/** @return array<string, array{string, string, string[]}> */
	public static function moved_sites(): array {
		$both = array( '2019/05/y.txt', 'swh-helpdesk/x.txt' );
		$std  = 'https://new.example.org/wp-content/uploads';
		return array(
			'https'                         => array( 'http://new.example.org/wp-content/uploads/', $std, $both ),
			'other domain and port'         => array( 'http://old.example.com:8080/wp-content/uploads/', $std, $both ),
			'out of a subfolder'            => array( 'https://old.example.com/blog/wp-content/uploads/', $std, $both ),
			'into a subfolder'              => array( 'https://old.example.com/wp-content/uploads/', 'https://new.example.org/shop/wp-content/uploads', $both ),
			'site folder called uploads'    => array( 'https://old.example.com/uploads/wp-content/uploads/', $std, $both ),
			'other content folder'          => array( 'https://old.example.com/wp-content/uploads/', 'https://new.example.org/app/uploads', $both ),
			'uploads folder has a new name' => array( 'https://old.example.com/wp-content/uploads/', 'https://new.example.org/files', array( 'swh-helpdesk/x.txt' ) ),
		);
	}

	public function test_a_damaged_list_of_another_ticket_keeps_the_file(): void {
		// A plain search and replace of the address leaves the string lengths wrong.
		$torn = fn( $name ) => 'a:1:{i:0;s:9:"https://example.com/up/swh-helpdesk/' . $name . '";}';
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/a.txt' ), $this->file( 'swh-helpdesk/b.txt' ), $this->file( 'swh-helpdesk/c.txt' ) ) ) );
		$this->add_post( 2, self::OLD, array( '_ticket_attachments' => $torn( 'a.txt' ) ) );
		$reply = $this->add_reply( 2 );
		// Cut off.
		$this->set_meta( 'comment', $reply, '_attachments', substr( $torn( 'b.txt' ), 0, -2 ) );
		swh_delete_ticket_and_files( 1 );
		$this->assertSame( array( 'swh-helpdesk/a.txt', 'swh-helpdesk/b.txt' ), $this->files_left() );
	}

	/** @dataProvider damaged_places */
	public function test_a_damaged_list_is_reported( string $place ): void {
		$torn = 'a:1:{i:0;s:9:"https://example.com/up/swh-helpdesk/private-name.txt";}';
		$seed = function () use ( $place, $torn ) {
			$this->file( 'swh-helpdesk/private-name.txt' );
			$this->add_post( 7, self::OLD, array( '_ticket_email' => 'client@example.com' ) );
			$reply = $this->add_reply( 7 );
			'post' === $place ? $this->set_meta( 'post', 7, '_ticket_attachments', $torn ) : $this->set_meta( 'comment', $reply, '_attachments', $torn );
		};
		foreach ( array( 'swh_gdpr_delete', 'swh_purge_tickets', 'swh_factory_reset' ) as $button ) {
			$seed();
			$url = $this->press( $button, array( 'swh_gdpr_email' => 'client@example.com' ) );
			$this->assertStringContainsString( 'swh_files_left=1', $url, $button );
			$this->assertSame( array(), $this->remaining() );
		}
		$seed();
		$this->run_retention( 'attachments' );
		$notes = array_slice( $this->texts( 7 ), 1 );
		$this->assertCount( 1, $notes, 'One note, and the job does not get stuck.' );
		$this->assertStringContainsString( 'files may remain', $notes[0] );

		$log = (string) file_get_contents( $this->log );
		$this->assertSame( 4, substr_count( $log, 'ticket 7' ) );
		$this->assertStringNotContainsString( 'private-name', $log );
		$this->assertStringNotContainsString( 'client@', $log );
	}

	/** @return array<string, array{string}> */
	public static function damaged_places(): array {
		return array(
			'ticket' => array( 'post' ),
			'reply'  => array( 'comment' ),
		);
	}

	public function test_readable_lists_give_no_warning(): void {
		$this->add( 1, 'publish' );
		$this->assertStringNotContainsString( 'swh_files_left', $this->press( 'swh_purge_tickets' ) );
	}

	/** Before 1.0 a file was stored as a Media Library item or as one URL. */
	public function test_attachments_in_the_oldest_formats(): void {
		$this->add_post(
			910,
			self::OLD,
			array(
				'_wp_attached_file' => '2023/01/a.txt',
				'parent'            => 1,
			),
			'',
			'attachment',
			'inherit'
		);
		$this->add_post(
			911,
			self::OLD,
			array(
				'_wp_attached_file' => '2023/01/b.txt',
				'parent'            => 50,
			),
			'',
			'attachment',
			'inherit'
		);
		$this->add_post(
			912,
			self::OLD,
			array(
				'_wp_attached_file' => '2023/01/c.txt',
				'parent'            => 0,
			),
			'',
			'attachment',
			'inherit'
		);
		$this->file( '2023/01/c.txt' );
		$this->add_post(
			1,
			self::OLD,
			array(
				'_ticket_attachment_id'  => '910',
				'_ticket_attachment_url' => $this->file( 'swh-helpdesk/one.txt' ),
			)
		);
		$this->add_post( 2, self::OLD, array( '_ticket_attachment_id' => '911' ) );
		$this->add_post( 3, self::OLD, array( '_ticket_attachment_id' => '912' ) );
		$this->add_post( 4 );
		$this->add_reply( 4, self::OLD, array( self::URL . '2023/01/c.txt' ) );
		$reply = $this->add_reply( 1 );
		$this->set_meta( 'comment', $reply, '_attachment_url', $this->file( 'swh-helpdesk/two.txt' ) );
		foreach ( array( 1, 2, 3 ) as $id ) {
			swh_delete_ticket_and_files( $id );
		}
		$this->assertSame( array( 910 ), $this->deleted_items, 'Kept: an item of another post, and one another reply uses.' );
		$this->assertSame( array( '2023/01/c.txt' ), $this->files_left() );
	}

	public function test_attachment_retention_records_the_clean_up_without_changing_the_reply(): void {
		$text = 'C:\\temp <b class="x">"quoted"</b>';
		$this->add_post( 1 );
		$this->add_reply( 1, self::OLD, array( $this->file( 'swh-helpdesk/a.txt' ) ), array( 'content' => $text ) );
		$this->run_retention( 'attachments' );

		$this->assertSame( array(), $this->files_left() );
		$texts = $this->texts( 1 );
		$this->assertCount( 2, $texts, 'One note, not one per run.' );
		$this->assertSame( $text, $texts[0] );
		$this->assertSame( 'Attachments of the reply from 2020-01-01 automatically purged (older than 30 days).', $texts[1] );
		$this->assertSame( '1', get_comment_meta( 2, '_is_internal_note', true ), 'The client must not see it.' );
	}

	public function test_attachment_retention_keeps_files_of_recent_replies(): void {
		$this->add_post( 1 );
		$this->add_reply( 1, self::days_ago( 29 ), array( $this->file( 'swh-helpdesk/recent.txt' ) ) );
		$this->add_reply( 1, self::days_ago( 31 ), array( $this->file( 'swh-helpdesk/old.txt' ) ) );
		$this->run_retention( 'attachments' );
		$this->assertSame( array( 'swh-helpdesk/recent.txt' ), $this->files_left() );
	}

	/** Site time is up to 12 hours behind UTC, so a local date looks older than it is. */
	public function test_retention_counts_in_utc(): void {
		$name = fn( $n ) => array( '_ticket_attachments' => array( $this->file( "swh-helpdesk/$n.txt" ) ) );
		// 29.8 days old, on a site 8 hours behind UTC.
		$this->add_post( 1, self::days_ago( 29.8 ), $name( 1 ), self::days_ago( 29.8 + 8 / 24 ) );
		$this->add_reply( 1, self::days_ago( 29.8 ), array( $this->file( 'swh-helpdesk/r1.txt' ) ), array( 'local' => self::days_ago( 29.8 + 8 / 24 ) ) );
		// 30.2 days old, on a site 10 hours ahead.
		$this->add_post( 2, self::days_ago( 30.2 ), $name( 2 ), self::days_ago( 30.2 - 10 / 24 ) );
		$this->add_reply( 2, self::days_ago( 30.2 ), array( $this->file( 'swh-helpdesk/r2.txt' ) ), array( 'local' => self::days_ago( 30.2 - 10 / 24 ) ) );
		// Drafts have no UTC date. 12 hours are added, so they are never early.
		$this->add_post( 3, self::ZERO, $name( 3 ), self::days_ago( 29.8 + 12 / 24 ) );
		$this->add_post( 4, self::ZERO, $name( 4 ), self::days_ago( 30.6 ) );
		$this->add_post( 5, self::ZERO, $name( 5 ), self::ZERO );
		$this->add_reply( 3, self::ZERO, array( $this->file( 'swh-helpdesk/r3.txt' ) ), array( 'local' => self::days_ago( 29.8 + 12 / 24 ) ) );

		$this->run_retention( 'attachments' );
		$kept = array_map( fn( $n ) => "swh-helpdesk/$n.txt", array( 1, 3, 5, 'r1', 'r3' ) );
		$this->assertSame( $kept, $this->files_left() );
		$this->db->run( 'DELETE FROM wp_comments' );
		$this->run_retention( 'tickets' );
		$this->assertSame( array( 1, 3, 5 ), $this->remaining() );
	}

	public function test_ticket_retention_keeps_tickets_with_a_recent_reply(): void {
		foreach ( range( 1, 5 ) as $id ) {
			$this->add_post( $id );
			$this->add_reply( $id );
		}
		$this->add_reply( 1, self::days_ago( 1 ) );
		$this->add_reply( 2, self::days_ago( 1 ), array(), array( 'status' => 'post-trashed' ) );
		$this->add_reply( 3, self::ZERO, array(), array( 'local' => self::days_ago( 30.2 ) ) );
		$this->add_reply( 4, self::days_ago( 31 ) );
		$this->run_retention( 'tickets' );
		$this->assertSame( array( 1, 2, 3 ), $this->remaining() );
	}

	public function test_clean_up_notes_do_not_keep_a_ticket(): void {
		$this->add( 1, 'publish' );
		$this->run_retention( 'attachments' );
		$this->assertCount( 3, $this->texts( 1 ), 'The reply and two notes of today.' );
		$this->run_retention( 'tickets' );
		$this->assertSame( array(), $this->remaining() );
	}

	/** @dataProvider failing_queries */
	public function test_a_database_error_stops_every_tool( string $fail_on ): void {
		$fields = array( 'swh_gdpr_email' => 'client@example.com' );
		foreach ( array( 'swh_gdpr_delete', 'swh_purge_tickets', 'swh_factory_reset' ) as $button ) {
			$this->reset_tickets();
			$this->seed_settings();
			$before            = $this->db->get_col( 'SELECT option_name || option_value FROM wp_options ORDER BY 1' );
			$this->db->fail_on = $fail_on;
			$url               = $this->press( $button, $fields );
			$this->db->fail_on = '';
			$this->assertStringContainsString( 'swh_notice=delete_failed', $url, $button );
			$this->assertStringNotContainsString( 'swh_count', $url );
			$this->assertSame( array( 1, 2 ), $this->remaining(), $button );
			$this->assert_only_files_left( array( 1, 2 ) );
			$this->assertSame( $before, $this->db->get_col( 'SELECT option_name || option_value FROM wp_options ORDER BY 1' ), $button );
		}

		$this->db->fail_on = $fail_on;
		$this->run_retention( 'tickets' );
		try {
			swh_uninstall();
			$this->fail( 'Uninstall must stop, so that WordPress keeps the plugin.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( 'die', $e->how );
		}
		$this->db->fail_on = '';
		$this->assertSame( array( 1, 2 ), $this->remaining() );
		$this->assert_only_files_left( array( 1, 2 ) );
		$this->assertSame( array(), $this->cleared_hooks );
		$this->assertSame( 'SECRET', swh_get_option( 'integrations', 'inbound_secret' ) );
	}

	/** @return array<string, array{string}> */
	public static function failing_queries(): array {
		return array(
			'finding tickets'         => array( 'SELECT DISTINCT p.ID' ),
			'listing ticket files'    => array( "meta_key IN ('_ticket_attachments', '_ticket_attachment_url')" ),
			'listing reply files'     => array( "meta_key IN ('_attachments', '_attachment_url')" ),
			'looking for other users' => array( 'LIKE' ),
		);
	}

	private function reset_tickets(): void {
		foreach ( array( 'posts', 'postmeta', 'comments', 'commentmeta' ) as $table ) {
			$this->db->run( "DELETE FROM wp_$table" );
		}
		$this->add( 1, 'publish' );
		$this->add( 2, 'trash' );
	}

	public function test_a_ticket_that_cannot_be_deleted_stops_factory_reset(): void {
		$this->reset_tickets();
		$this->seed_settings();
		$this->undeletable = 1;
		$this->assertStringContainsString( 'delete_failed', $this->press( 'swh_factory_reset' ) );
		$this->assertSame( array( 1, 2 ), $this->remaining() );
		$this->assertSame( 'SECRET', swh_get_option( 'integrations', 'inbound_secret' ) );
	}

	/** Tickets and replies that keep only the oldest keys are cleaned up too, once, and never picked again (#51). */
	public function test_attachment_retention_cleans_legacy_only_tickets_and_replies(): void {
		$this->add_post(
			910,
			self::OLD,
			array(
				'_wp_attached_file' => '2023/01/a.txt',
				'parent'            => 2,
			),
			'',
			'attachment',
			'inherit'
		);
		$this->file( '2023/01/a.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachment_url' => $this->file( 'swh-helpdesk/url-only.txt' ) ) );
		$this->add_post( 2, self::OLD, array( '_ticket_attachment_id' => '910' ) );
		$this->add_post( 3, self::OLD );
		$reply = $this->add_reply( 3 );
		$this->set_meta( 'comment', $reply, '_attachment_url', $this->file( 'swh-helpdesk/reply-url-only.txt' ) );
		$kept = $this->add_reply( 3, self::days_ago( 1 ) );
		$this->set_meta( 'comment', $kept, '_attachment_url', $this->file( 'swh-helpdesk/recent.txt' ) );

		$this->run_retention( 'attachments' );

		$this->assertSame( array( 'swh-helpdesk/recent.txt' ), array_values( array_diff( $this->files_left(), array( '2023/01/a.txt' ) ) ) );
		$this->assertSame( array( 910 ), $this->deleted_items );
		foreach ( array(
			1 => '_ticket_attachment_url',
			2 => '_ticket_attachment_id',
		) as $id => $key ) {
			$this->assertFalse( metadata_exists( 'post', $id, $key ), "Ticket $id keeps $key." );
			$this->assertCount( 1, $this->texts( $id ), "Ticket $id gets one note." );
		}
		$this->assertFalse( metadata_exists( 'comment', $reply, '_attachment_url' ) );
		$this->assertTrue( metadata_exists( 'comment', $kept, '_attachment_url' ), 'A recent reply keeps its file.' );
		$before = $this->db->get_col( 'SELECT COUNT(*) FROM wp_comments' )[0];
		$this->run_retention( 'attachments' );
		$this->assertSame( $before, $this->db->get_col( 'SELECT COUNT(*) FROM wp_comments' )[0], 'A cleaned candidate is not picked again.' );
	}

	/** A stale meta cache that hides the key neither blocks the queue nor adds a second note (#51). */
	public function test_attachment_retention_does_not_trust_a_stale_meta_cache(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachment_url' => $this->file( 'swh-helpdesk/stale.txt' ) ) );
		$this->add_post( 2, self::OLD );
		$reply = $this->add_reply( 2 );
		$this->set_meta( 'comment', $reply, '_attachment_url', $this->file( 'swh-helpdesk/stale-reply.txt' ) );
		$this->stale_meta = array(
			'post_meta:1'            => true,
			'comment_meta:' . $reply => true,
		);

		$this->run_retention( 'attachments' );

		$this->stale_meta = array();
		$this->assertFalse( metadata_exists( 'post', 1, '_ticket_attachment_url' ), 'The key is cleared although the cache hid it.' );
		$this->assertFalse( metadata_exists( 'comment', $reply, '_attachment_url' ) );
		$this->assertCount( 1, $this->texts( 1 ), 'One note.' );
		$this->run_retention( 'attachments' );
		$this->assertCount( 1, $this->texts( 1 ), 'No second note.' );
	}

	public function test_attachment_retention_keeps_references_on_a_database_error(): void {
		$this->reset_tickets();
		foreach ( array( 'SELECT DISTINCT p.ID', 'SELECT c.comment_ID', 'LIKE' ) as $fail_on ) {
			$this->db->fail_on = $fail_on;
			if ( 'SELECT c.comment_ID' === $fail_on ) {
				$this->delete_meta( 'post', 1, '_ticket_attachments' );
				$this->delete_meta( 'post', 2, '_ticket_attachments' );
			}
			$this->run_retention( 'attachments' );
			$this->db->fail_on = '';
			$this->assert_only_files_left( array( 1, 2 ) );
			$this->assertNotSame( '', get_comment_meta( 1, '_attachments', true ), $fail_on );
		}
		$this->assertSame( array(), $this->locks, 'The lock is released for the next run.' );
	}

	public function test_a_file_that_cannot_be_deleted_makes_ticket_delete_report_files_left(): void {
		$this->add( 1, 'publish' );
		$this->stuck_files = array( 'swh-helpdesk/root1.txt' );
		$this->assertFalse( swh_delete_ticket_and_files( 1 ) );
		$this->assertSame( array(), $this->remaining(), 'The ticket is deleted anyway.' );
		$this->assertSame( array( 'swh-helpdesk/root1.txt' ), $this->files_left() );
	}

	public function test_a_stuck_file_shows_the_files_left_notice_on_every_button(): void {
		foreach ( array( 'swh_gdpr_delete', 'swh_purge_tickets', 'swh_factory_reset' ) as $button ) {
			$this->reset_tickets();
			$this->stuck_files = array( 'swh-helpdesk/root1.txt' );
			$url               = $this->press( $button, array( 'swh_gdpr_email' => 'client@example.com' ) );
			$this->assertStringContainsString( 'swh_files_left=1', $url, $button );
		}
	}

	public function test_cron_attachment_retention_keeps_the_reference_of_a_file_it_could_not_delete(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/stuck.txt' ) ) ) );
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		$this->run_retention( 'attachments' );
		$this->assertTrue( metadata_exists( 'post', 1, '_ticket_attachments' ), 'The reference stays, so that the file stays findable.' );
		$this->assertSame( array(), $this->texts( 1 ), 'No note about a purge that did not happen.' );
		$this->assertStringContainsString( 'could not be deleted; retention will try again in a day', (string) file_get_contents( $this->log ) );

		$this->assertStringContainsString( 'ticket 1', (string) file_get_contents( $this->log ), 'The ID is logged.' );
		$this->stuck_files = array();
		$this->run_retention( 'attachments' );
		$this->assertTrue( metadata_exists( 'post', 1, '_ticket_attachments' ), 'Parked for a day.' );
		$this->set_meta( 'post', 1, '_swh_retention_retry_after', time() - 1 );
		$this->run_retention( 'attachments' );
		$this->assertSame( array(), $this->files_left() );
		$this->assertFalse( metadata_exists( 'post', 1, '_ticket_attachments' ) );
		$this->assertFalse( metadata_exists( 'post', 1, '_swh_retention_retry_after' ), 'The marker goes with the references.' );
		$this->assertCount( 1, $this->texts( 1 ), 'The note comes once, after the file is gone.' );
	}

	public function test_a_file_that_cannot_be_deleted_does_not_stop_retention_for_other_tickets(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/stuck.txt' ) ) ) );
		$this->add_post( 2, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/fine.txt' ) ) ) );
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		update_option( 'swh_retention_attachments_days', 30 );
		swh_process_retention_attachments();
		$this->assertFalse( metadata_exists( 'post', 2, '_ticket_attachments' ), 'The second ticket is done in the same run.' );
		$this->assertTrue( metadata_exists( 'post', 1, '_ticket_attachments' ) );
		$this->assertSame( array( 'swh-helpdesk/stuck.txt' ), $this->files_left() );

		$this->stuck_files = array();
		swh_process_retention_attachments();
		$this->assertTrue( metadata_exists( 'post', 1, '_ticket_attachments' ), 'Not before the retry window is over.' );
		$this->set_meta( 'post', 1, '_swh_retention_retry_after', time() - 1 );
		swh_process_retention_attachments();
		$this->assertSame( array(), $this->files_left() );
		$this->assertFalse( metadata_exists( 'post', 1, '_ticket_attachments' ) );
	}

	public function test_a_reply_whose_file_cannot_be_deleted_does_not_stop_retention_for_other_replies(): void {
		$this->add_post( 1 );
		$first             = $this->add_reply( 1, self::OLD, array( $this->file( 'swh-helpdesk/stuck.txt' ) ) );
		$second            = $this->add_reply( 1, self::OLD, array( $this->file( 'swh-helpdesk/fine.txt' ) ) );
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		update_option( 'swh_retention_attachments_days', 30 );
		swh_process_retention_attachments();
		$this->assertFalse( metadata_exists( 'comment', $second, '_attachments' ) );
		$this->assertTrue( metadata_exists( 'comment', $first, '_attachments' ) );
		$this->stuck_files = array();
		$this->set_meta( 'comment', $first, '_swh_retention_retry_after', time() - 1 );
		swh_process_retention_attachments();
		$this->assertFalse( metadata_exists( 'comment', $first, '_attachments' ) );
		$this->assertSame( array(), $this->files_left() );
	}

	public function test_a_file_left_behind_is_logged_with_the_ticket_id_only(): void {
		$this->add( 7, 'publish' );
		$this->stuck_files = array( 'swh-helpdesk/root7.txt' );
		swh_delete_ticket_and_files( 7 );
		$log = (string) file_get_contents( $this->log );
		$this->assertStringContainsString( 'a file of ticket 7 could not be deleted', $log );
		$this->assertStringNotContainsString( 'root7', $log );
	}

	public function test_cron_reply_retention_keeps_the_list_of_a_file_it_could_not_delete(): void {
		$this->add_post( 1 );
		$reply             = $this->add_reply( 1, self::OLD, array( $this->file( 'swh-helpdesk/stuck.txt' ) ) );
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		$this->run_retention( 'attachments' );
		$this->assertTrue( metadata_exists( 'comment', $reply, '_attachments' ) );
		$this->stuck_files = array();
		$this->set_meta( 'comment', $reply, '_swh_retention_retry_after', time() - 1 );
		$this->run_retention( 'attachments' );
		$this->assertFalse( metadata_exists( 'comment', $reply, '_attachments' ) );
		$this->assertSame( array(), $this->files_left() );
	}

	public function test_a_failed_trim_keeps_the_marker_and_logs_the_id(): void {
		$gone  = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck = $this->file( 'swh-helpdesk/stuck.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $gone, $stuck ) ) );
		$this->stuck_files           = array( 'swh-helpdesk/stuck.txt' );
		$this->post_meta_write_fails = true;
		$this->run_retention( 'attachments' );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS - 60, (int) $this->meta( 'post', 1, '_swh_retention_retry_after' ), 'The marker is one day ahead.' );
		$log = (string) file_get_contents( $this->log );
		$this->assertStringContainsString( 'ticket 1', $log );
		$this->assertStringNotContainsString( 'gone.txt', $log, 'The log names no file.' );

		$this->add_post( 2 );
		$one                       = $this->file( 'swh-helpdesk/one.txt' );
		$two                       = $this->file( 'swh-helpdesk/two.txt' );
		$reply                     = $this->add_reply( 2, self::OLD, array( $one, $two ) );
		$this->stuck_files         = array( 'swh-helpdesk/two.txt' );
		$this->comment_write_fails = true;
		$this->run_retention( 'attachments' );
		$this->assertGreaterThan( time() + DAY_IN_SECONDS - 60, (int) $this->meta( 'comment', $reply, '_swh_retention_retry_after' ) );
		$log = (string) file_get_contents( $this->log );
		$this->assertStringContainsString( sprintf( 'reply %d', $reply ), $log );
		$this->assertStringNotContainsString( 'one.txt', $log );
	}

	public function test_a_later_marker_update_failure_leaves_the_files_hidden(): void {
		$gone  = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck = $this->file( 'swh-helpdesk/stuck.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $gone, $stuck ) ) );
		$this->stuck_files      = array( 'swh-helpdesk/stuck.txt' );
		$this->park_write_fails = true;
		swh_purge_ticket_attachments( 1, 30 );
		$this->assertSame( 0, (int) $this->meta( 'post', 1, '_swh_retention_retry_after' ), 'The write-ahead marker stays.' );
		$this->assertTrue( metadata_exists( 'post', 1, '_swh_retention_retry_after' ) );
		$this->add_post( 2, gmdate( 'Y-m-d H:i:s' ), array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/gone.txt' ) ) ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'gone.txt' ), 'A token still gets no file.' );
		$this->assertFalse( swh_ticket_has_file( 1, 'stuck.txt' ) );
	}

	public function test_a_key_delete_failure_keeps_the_marker(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/one.txt' ) ) ) );
		$this->key_delete_fails = true;
		$this->assertTrue( swh_purge_ticket_attachments( 1, 30 ) );
		$this->assertTrue( metadata_exists( 'post', 1, '_swh_retention_retry_after' ), 'The marker stays while the list stays.' );
		$this->assertTrue( metadata_exists( 'post', 1, '_ticket_attachments' ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'one.txt' ) );
	}

	public function test_the_orphan_sweep_moves_past_a_row_whose_marker_delete_keeps_failing(): void {
		for ( $id = 1; $id <= 11; $id++ ) {
			$this->add_post( $id, self::OLD, array( '_swh_retention_retry_after' => 0 ) );
		}
		$this->stuck_markers = array( 1 );
		swh_clear_orphan_retention_markers();
		swh_clear_orphan_retention_markers();
		$left = $this->db->get_col( "SELECT post_id FROM wp_postmeta WHERE meta_key = '_swh_retention_retry_after'" );
		$this->assertSame( array( '1' ), array_map( 'strval', $left ), 'Only the stuck row is left.' );
		$this->assertStringContainsString( 'ticket 1 could not be removed', (string) file_get_contents( $this->log ) );
	}

	public function test_ten_stuck_orphan_markers_do_not_starve_the_rows_behind_them(): void {
		for ( $id = 1; $id <= 12; $id++ ) {
			$this->add_post( $id, self::OLD, array( '_swh_retention_retry_after' => 0 ) );
		}
		$this->stuck_markers = range( 1, 10 );
		swh_clear_orphan_retention_markers();
		swh_clear_orphan_retention_markers();
		$left = array_map( 'intval', $this->db->get_col( "SELECT post_id FROM wp_postmeta WHERE meta_key = '_swh_retention_retry_after' ORDER BY post_id" ) );
		$this->assertSame( range( 1, 10 ), $left, 'Rows 11 and 12 are cleared although ten rows ahead of them keep failing.' );
	}

	public function test_a_failed_trim_is_logged_once(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/gone.txt' ), $this->file( 'swh-helpdesk/stuck.txt' ) ) ) );
		$this->stuck_files           = array( 'swh-helpdesk/stuck.txt' );
		$this->post_meta_write_fails = true;
		swh_purge_ticket_attachments( 1, 30 );
		$log = (string) file_get_contents( $this->log );
		$this->assertSame( 1, substr_count( $log, 'cut down' ), 'One line for one failed trim.' );
		$this->assertStringContainsString( 'ticket 1', $log );
	}

	public function test_a_reply_whose_file_cannot_be_deleted_is_parked_and_keeps_its_marker(): void {
		$this->add_post( 1 );
		$reply             = $this->add_reply( 1, self::OLD, array( $this->file( 'swh-helpdesk/stuck.txt' ) ) );
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		$before            = time();
		$this->assertFalse( swh_purge_next_reply_attachments( gmdate( 'Y-m-d H:i:s' ), 30 ) );
		$marker = (int) $this->meta( 'comment', $reply, '_swh_retention_retry_after' );
		$this->assertGreaterThanOrEqual( $before + DAY_IN_SECONDS - 5, $marker, 'Parked about a day ahead.' );
		$this->assertLessThanOrEqual( time() + DAY_IN_SECONDS + 5, $marker );
		$this->assertTrue( metadata_exists( 'comment', $reply, '_attachments' ), 'The reply keeps its list.' );
		$this->assertStringContainsString( sprintf( 'reply %d (ticket 1) could not be deleted', $reply ), (string) file_get_contents( $this->log ) );
	}

	public function test_the_orphan_cursor_keeps_ticket_and_reply_positions_apart(): void {
		// Eleven orphan markers per type behind a cursor of 40 (tickets) and 7 (replies); one before it.
		foreach ( array( 30, ...range( 41, 51 ) ) as $meta_id ) {
			$this->db->run( 'INSERT INTO wp_postmeta (meta_id, post_id, meta_key, meta_value) VALUES (?, ?, ?, ?)', array( $meta_id, 100 + $meta_id, '_swh_retention_retry_after', '0' ) );
		}
		foreach ( array( 5, ...range( 8, 18 ) ) as $meta_id ) {
			$this->db->run( 'INSERT INTO wp_commentmeta (meta_id, comment_id, meta_key, meta_value) VALUES (?, ?, ?, ?)', array( $meta_id, 200 + $meta_id, '_swh_retention_retry_after', '0' ) );
		}
		$this->transients['swh_orphan_marker_cursor'] = array(
			'post'    => 40,
			'comment' => 7,
		);
		swh_clear_orphan_retention_markers();
		$this->assertTrue( metadata_exists( 'post', 130, '_swh_retention_retry_after' ), 'A ticket row before its cursor is not visited.' );
		$this->assertTrue( metadata_exists( 'comment', 205, '_swh_retention_retry_after' ), 'A reply row before its cursor is not visited.' );
		$this->assertFalse( metadata_exists( 'post', 141, '_swh_retention_retry_after' ) );
		$this->assertFalse( metadata_exists( 'comment', 208, '_swh_retention_retry_after' ) );
		$this->assertTrue( metadata_exists( 'post', 151, '_swh_retention_retry_after' ), 'Ten rows per run: the eleventh waits.' );
		$this->assertTrue( metadata_exists( 'comment', 218, '_swh_retention_retry_after' ) );
		$this->assertSame(
			array(
				'post'    => 50,
				'comment' => 17,
			),
			$this->transients['swh_orphan_marker_cursor'],
			'Each type writes back its own last id.'
		);
	}

	public function test_a_trimmed_name_map_keeps_the_backslashes_of_the_names_left(): void {
		$gone  = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck = $this->file( 'swh-helpdesk/stuck.txt' );
		$this->add_post(
			1,
			self::OLD,
			array(
				'_ticket_attachments'       => array( $gone, $stuck ),
				'_swh_attachment_orignames' => array(
					$gone  => 'C:\\temp\\gone.txt',
					$stuck => 'C:\\temp\\stuck.txt',
				),
			)
		); // phpcs:ignore Universal.Arrays.MixedKeyedUnkeyedArray
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		$this->run_retention( 'attachments' );
		// The write goes through core's unslash (stubbed in update_post_meta).
		$this->assertSame( array( $stuck => 'C:\\temp\\stuck.txt' ), $this->meta( 'post', 1, '_swh_attachment_orignames' ) );
	}

	public function test_a_parked_ticket_keeps_only_the_files_that_are_still_there(): void {
		$gone  = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck = $this->file( 'swh-helpdesk/stuck.txt' );
		$this->add_post(
			1,
			self::OLD,
			array(
				'_ticket_attachments'       => array( $gone, $stuck ),
				'_swh_attachment_orignames' => array(
					$gone  => 'Gone.txt',
					$stuck => 'Stuck.txt',
				),
			)
		); // phpcs:ignore Universal.Arrays.MixedKeyedUnkeyedArray
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		$this->run_retention( 'attachments' );
		$this->assertSame( array( $stuck ), $this->meta( 'post', 1, '_ticket_attachments' ), 'The deleted file is no longer listed.' );
		$this->assertSame( array( $stuck => 'Stuck.txt' ), $this->meta( 'post', 1, '_swh_attachment_orignames' ) );
		$this->assertTrue( swh_ticket_has_file( 1, 'stuck.txt', true ), 'Staff still see the file that is left.' );
		$this->assertFalse( swh_ticket_has_file( 1, 'gone.txt', true ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'stuck.txt' ), 'A parked ticket serves nothing to its token.' );
	}

	public function test_a_token_cannot_open_a_file_that_took_the_name_of_a_deleted_one(): void {
		$gone  = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck = $this->file( 'swh-helpdesk/stuck.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $gone, $stuck ) ) );
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		$this->run_retention( 'attachments' );
		// Another ticket uploads a file that gets the freed name.
		$this->add_post( 2, gmdate( 'Y-m-d H:i:s' ), array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/gone.txt' ) ) ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'gone.txt' ), 'The first ticket does not own the new file.' );
		$this->assertTrue( swh_ticket_has_file( 2, 'gone.txt' ) );
	}

	public function test_a_database_error_after_one_file_is_gone_cuts_the_list_before_it_stops(): void {
		$one = $this->file( 'swh-helpdesk/one.txt' );
		$two = $this->file( 'swh-helpdesk/two.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $one, $two ) ) );
		$this->db->fail_on = 'two.txt';
		try {
			swh_purge_ticket_attachments( 1, 30 );
			$this->fail( 'The database error must stop the purge.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Database error', $e->getMessage() );
		}
		$this->db->fail_on = '';
		$this->assertSame( array( 'swh-helpdesk/two.txt' ), $this->files_left() );
		$this->assertSame( array( $two ), $this->meta( 'post', 1, '_ticket_attachments' ), 'The deleted file is no longer listed.' );
	}

	public function test_a_row_parked_only_for_its_legacy_item_cuts_its_list_without_an_error_log(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachment_id' => '910' ) );
		$this->assertTrue( swh_keep_only_failed_files( 'post', 1, array() ) );
		$this->assertStringNotContainsString( 'could not be cut down', is_file( $this->log ) ? (string) file_get_contents( $this->log ) : '' );
	}

	public function test_the_single_url_key_of_a_file_that_is_still_there_stays(): void {
		$url = $this->file( 'swh-helpdesk/stuck.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachment_url' => $url ) );
		$this->post_meta_write_fails = true;
		$this->assertTrue( swh_keep_only_failed_files( 'post', 1, array( $url ) ) );
		$this->assertSame( $url, $this->meta( 'post', 1, '_ticket_attachment_url' ), 'Retention can still find the file.' );
	}

	public function test_a_damaged_key_is_left_alone_and_the_readable_key_is_still_cut(): void {
		$gone    = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck   = $this->file( 'swh-helpdesk/stuck.txt' );
		$damaged = 'a:1:{i:0;s:99:"' . self::URL . 'swh-helpdesk/cut-off.txt';
		$this->add_post(
			1,
			self::OLD,
			array(
				'_ticket_attachments'    => array( $gone, $stuck ),
				'_ticket_attachment_url' => $damaged,
			)
		);
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		$this->run_retention( 'attachments' );
		$this->assertSame( array( $stuck ), $this->meta( 'post', 1, '_ticket_attachments' ), 'The deleted name is gone from the readable list.' );
		$this->assertSame( $damaged, $this->meta( 'post', 1, '_ticket_attachment_url' ), 'The damaged value is not touched.' );
		$this->assertFalse( swh_ticket_has_file( 1, 'gone.txt' ) );
	}

	public function test_a_parked_ticket_whose_list_could_not_be_cut_serves_no_file_to_its_token(): void {
		$gone  = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck = $this->file( 'swh-helpdesk/stuck.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $gone, $stuck ) ) );
		$this->stuck_files           = array( 'swh-helpdesk/stuck.txt' );
		$this->post_meta_write_fails = true;
		$this->run_retention( 'attachments' );
		$this->assertSame( array( $gone, $stuck ), $this->meta( 'post', 1, '_ticket_attachments' ), 'The list write failed, so the old list stays.' );
		$this->post_meta_write_fails = false;
		$this->add_post( 2, gmdate( 'Y-m-d H:i:s' ), array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/gone.txt' ) ) ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'gone.txt' ), 'The old token cannot fetch the new file.' );
		$this->assertTrue( swh_ticket_has_file( 1, 'gone.txt', true ), 'Staff access is unchanged.' );
		$this->assertTrue( swh_ticket_has_file( 2, 'gone.txt' ) );
	}

	public function test_a_parked_reply_whose_list_could_not_be_cut_serves_no_file_to_its_token(): void {
		$this->add_post( 1 );
		$gone                      = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck                     = $this->file( 'swh-helpdesk/stuck.txt' );
		$reply                     = $this->add_reply( 1, self::OLD, array( $gone, $stuck ) );
		$this->stuck_files         = array( 'swh-helpdesk/stuck.txt' );
		$this->comment_write_fails = true;
		$this->run_retention( 'attachments' );
		$this->assertSame( array( $gone, $stuck ), $this->meta( 'comment', $reply, '_attachments' ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'gone.txt' ), 'A parked reply is not trusted on the client path.' );
		$this->assertTrue( swh_ticket_has_file( 1, 'gone.txt', true ) );
	}

	public function test_an_unparked_ticket_still_serves_its_own_file(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/own.txt' ) ) ) );
		$this->assertTrue( swh_ticket_has_file( 1, 'own.txt' ) );
		$reply = $this->add_reply( 1, self::OLD, array( $this->file( 'swh-helpdesk/reply.txt' ) ) );
		$this->assertTrue( swh_ticket_has_file( 1, 'reply.txt' ) );
		$this->assertGreaterThan( 0, $reply );
	}

	public function test_when_no_marker_can_be_written_no_file_is_deleted(): void {
		$one = $this->file( 'swh-helpdesk/one.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $one ) ) );
		$this->add_post( 2 );
		$reply                      = $this->add_reply( 2, self::OLD, array( $this->file( 'swh-helpdesk/two.txt' ) ) );
		$this->all_meta_writes_fail = true;
		$this->run_retention( 'attachments' );
		$this->assertSame( array( 'swh-helpdesk/one.txt', 'swh-helpdesk/two.txt' ), $this->files_left() );
		$this->assertSame( array( $one ), $this->meta( 'post', 1, '_ticket_attachments' ) );
		$this->assertFalse( metadata_exists( 'post', 1, '_swh_retention_retry_after' ) );
		$this->assertTrue( metadata_exists( 'comment', $reply, '_attachments' ) );
		$this->assertFalse( metadata_exists( 'comment', $reply, '_swh_retention_retry_after' ) );
		$this->assertStringContainsString( 'could not be marked; no file was deleted', (string) file_get_contents( $this->log ) );
	}

	public function test_a_database_error_after_a_deleted_file_hides_the_ticket_even_when_the_list_cannot_be_cut(): void {
		$one = $this->file( 'swh-helpdesk/one.txt' );
		$two = $this->file( 'swh-helpdesk/two.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $one, $two ) ) );
		$this->post_meta_write_fails = true;
		$this->db->fail_on           = 'two.txt';
		try {
			swh_purge_ticket_attachments( 1, 30 );
			$this->fail( 'The database error must stop the purge.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Database error', $e->getMessage() );
		}
		$this->db->fail_on = '';
		$this->assertSame( array( $one, $two ), $this->meta( 'post', 1, '_ticket_attachments' ), 'The list could not be cut.' );
		$this->add_post( 2, gmdate( 'Y-m-d H:i:s' ), array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/one.txt' ) ) ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'one.txt' ), 'The old token cannot fetch the new file.' );
		$this->assertTrue( swh_ticket_has_file( 2, 'one.txt' ) );
	}

	public function test_a_database_error_after_a_deleted_file_hides_the_reply_even_when_the_list_cannot_be_cut(): void {
		$this->add_post( 1 );
		$one                       = $this->file( 'swh-helpdesk/one.txt' );
		$two                       = $this->file( 'swh-helpdesk/two.txt' );
		$reply                     = $this->add_reply( 1, self::OLD, array( $one, $two ) );
		$this->comment_write_fails = true;
		$this->db->fail_on         = 'two.txt';
		try {
			update_option( 'swh_retention_attachments_days', 30 );
			swh_process_retention_attachments();
		} catch ( \Throwable $e ) {
			$this->fail( 'The job catches the database error.' );
		}
		$this->db->fail_on = '';
		$this->assertSame( array( $one, $two ), $this->meta( 'comment', $reply, '_attachments' ) );
		$this->add_post( 2, gmdate( 'Y-m-d H:i:s' ), array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/one.txt' ) ) ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'one.txt' ), 'The old token cannot fetch the new file.' );
	}

	public function test_a_marker_that_stays_after_the_keys_are_gone_is_removed_by_a_later_run(): void {
		$this->add_post( 1, self::OLD, array( '_swh_retention_retry_after' => 0 ) );
		$this->add_post(
			2,
			self::OLD,
			array(
				'_swh_retention_retry_after' => time() + 3600,
				'_ticket_attachments'        => array( $this->file( 'swh-helpdesk/keep.txt' ) ),
			)
		);
		$this->add_post( 3, self::OLD );
		$reply = $this->add_reply( 3 );
		$this->set_meta( 'comment', $reply, '_swh_retention_retry_after', time() - 5 );
		$this->run_retention( 'attachments' );
		$this->assertFalse( metadata_exists( 'post', 1, '_swh_retention_retry_after' ), 'A marker with nothing left to protect goes.' );
		$this->assertFalse( metadata_exists( 'comment', $reply, '_swh_retention_retry_after' ) );
		$this->assertTrue( metadata_exists( 'post', 2, '_swh_retention_retry_after' ), 'A parked row that still has keys is left to the purge.' );
	}

	public function test_a_future_marker_without_keys_waits_until_it_is_due(): void {
		$this->add_post( 1, self::OLD, array( '_swh_retention_retry_after' => time() + 3600 ) );
		$this->run_retention( 'attachments' );
		$this->assertTrue( metadata_exists( 'post', 1, '_swh_retention_retry_after' ) );
	}

	public function test_a_parked_reply_keeps_only_the_files_that_are_still_there(): void {
		$this->add_post( 1 );
		$gone  = $this->file( 'swh-helpdesk/gone.txt' );
		$stuck = $this->file( 'swh-helpdesk/stuck.txt' );
		$reply = $this->add_reply( 1, self::OLD, array( $gone, $stuck ) );
		$this->set_meta(
			'comment',
			$reply,
			'_swh_reply_orignames',
			array(
				$gone  => 'Gone.txt',
				$stuck => 'Stuck.txt',
			)
		);
		$this->stuck_files = array( 'swh-helpdesk/stuck.txt' );
		$this->run_retention( 'attachments' );
		$this->assertSame( array( $stuck ), $this->meta( 'comment', $reply, '_attachments' ) );
		$this->assertSame( array( $stuck => 'Stuck.txt' ), $this->meta( 'comment', $reply, '_swh_reply_orignames' ) );
		$this->assertFalse( swh_ticket_has_file( 1, 'gone.txt', true ) );
	}

	public function test_an_in_use_check_that_fails_on_the_second_file_deletes_nothing(): void {
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $this->file( 'swh-helpdesk/one.txt' ), $this->file( 'swh-helpdesk/two.txt' ) ) ) );
		// The check for the second file is the one that fails.
		$this->db->fail_on = 'two.txt';
		try {
			swh_delete_ticket_and_files( 1 );
			$this->fail( 'A failed check must stop the delete.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'Database error', $e->getMessage() );
		}
		$this->db->fail_on = '';
		$this->assertSame( array( 'swh-helpdesk/one.txt', 'swh-helpdesk/two.txt' ), $this->files_left() );
		$this->assertSame( array( 1 ), $this->remaining() );
	}

	public function test_wp_delete_post_returning_null_is_a_failure(): void {
		$this->add( 1, 'publish' );
		$this->post_delete_returns_null = true;
		$this->expectException( \RuntimeException::class );
		swh_delete_ticket_and_files( 1 );
	}

	public function test_wp_delete_post_on_a_ticket_deletes_its_files(): void {
		$this->add( 1, 'trash' );
		$this->add( 2, 'publish' );
		$this->fire_delete_hook = true;
		wp_delete_post( 1, true );
		$this->assertSame( array( 2 ), $this->remaining() );
		$this->assert_only_files_left( array( 2 ) );
	}

	public function test_the_hook_deletes_files_of_internal_notes_and_the_legacy_keys(): void {
		$note = $this->file( 'swh-helpdesk/note.txt' );
		$old  = $this->file( 'swh-helpdesk/old.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachment_url' => $old ) );
		$id = $this->add_reply( 1, self::OLD, array( $note ) );
		$this->set_meta( 'comment', $id, '_is_internal_note', '1' );
		$this->fire_delete_hook = true;
		wp_delete_post( 1, true );
		$this->assertSame( array(), $this->files_left() );
	}

	public function test_a_file_shared_with_another_ticket_stays_when_one_ticket_is_deleted(): void {
		$shared = $this->file( 'swh-helpdesk/shared.txt' );
		$own    = $this->file( 'swh-helpdesk/own.txt' );
		$this->add_post( 1, self::OLD, array( '_ticket_attachments' => array( $shared, $own ) ) );
		$this->add_post( 2, self::OLD, array( '_ticket_attachments' => array( $shared ) ) );
		$this->fire_delete_hook = true;
		wp_delete_post( 1, true );
		$this->assertSame( array( 'swh-helpdesk/shared.txt' ), $this->files_left() );
		wp_delete_post( 2, true );
		$this->assertSame( array(), $this->files_left() );
	}

	public function test_the_hook_is_registered_on_deleting_and_not_on_trashing(): void {
		$source = (string) file_get_contents( SWH_PLUGIN_DIR . 'includes/class-ticket.php' );
		$this->assertStringContainsString( "add_action( 'before_delete_post', 'swh_delete_files_before_ticket_delete', 9, 2 )", $source );
		$this->assertStringNotContainsString( "'wp_trash_post', 'swh_delete", $source );
	}

	public function test_the_hook_does_not_run_twice_for_swh_delete_ticket_and_files(): void {
		$this->add( 7, 'publish' );
		$this->stuck_files      = array( 'swh-helpdesk/root7.txt' );
		$this->fire_delete_hook = true;
		swh_delete_ticket_and_files( 7 );
		$this->assertSame( 1, substr_count( (string) file_get_contents( $this->log ), 'a file of ticket 7 could not be deleted' ) );
		// The flag is gone once the call has ended: a later delete of another ticket runs the hook.
		$this->add( 8, 'publish' );
		wp_delete_post( 8, true );
		$this->assertFalse( in_array( 'swh-helpdesk/root8.txt', $this->files_left(), true ) );
	}

	public function test_the_re_entry_flag_is_cleared_when_the_delete_fails(): void {
		$this->add( 7, 'publish' );
		$this->post_delete_returns_null = true;
		try {
			swh_delete_ticket_and_files( 7 );
			$this->fail( 'The delete must throw.' );
		} catch ( \RuntimeException $e ) {
			$this->assertStringContainsString( 'could not be deleted', $e->getMessage() );
		}
		$this->post_delete_returns_null = false;
		$this->add( 8, 'publish' );
		$this->fire_delete_hook = true;
		wp_delete_post( 8, true );
		$this->assertNotContains( 'swh-helpdesk/root8.txt', $this->files_left() );
	}

	public function test_a_database_error_in_the_hook_does_not_stop_the_delete(): void {
		$this->add( 1, 'publish' );
		$this->fire_delete_hook = true;
		$this->db->fail_on      = "meta_key IN ('_ticket_attachments', '_ticket_attachment_url')";
		$result                 = wp_delete_post( 1, true );
		$this->db->fail_on      = '';
		$this->assertInstanceOf( \WP_Post::class, $result );
		$this->assertSame( array(), $this->remaining() );
		$this->assert_only_files_left( array( 1 ) ); // Nothing was deleted: the files stay for a manual clean-up.
		$log = (string) file_get_contents( $this->log );
		$this->assertStringContainsString( 'ticket 1', $log );
		$this->assertStringNotContainsString( 'root1', $log );
	}

	public function test_a_hook_for_another_post_type_does_nothing(): void {
		$this->add( 50, 'publish', 'client@example.com', 'page' );
		$this->fire_delete_hook = true;
		wp_delete_post( 50, true );
		$this->assert_only_files_left( array( 50 ) );
	}

	public function test_proceed_returning_false_leaves_everything_as_it_was(): void {
		$this->add( 1, 'publish' );
		$this->assertTrue( swh_delete_ticket_and_files( 1, fn() => false ) );
		$this->assertSame( array( 1 ), $this->remaining() );
		$this->assert_only_files_left( array( 1 ) );
	}

	public function test_ticket_retention_keeps_a_ticket_that_got_a_reply_while_it_was_being_checked(): void {
		$this->add( 1, 'publish' );
		// The reply arrives while the files are being planned.
		$this->on_first_upload_dir = function () {
			$this->add_reply( 1, gmdate( 'Y-m-d H:i:s' ) );
		};
		update_option( 'swh_retention_tickets_days', 30 );
		swh_process_retention_tickets();
		$this->assertSame( array( 1 ), $this->remaining() );
		$this->assert_only_files_left( array( 1 ) );
	}

	public function test_factory_reset_stops_when_setting_names_cannot_be_read(): void {
		$this->reset_tickets();
		$this->seed_settings();
		$this->db->fail_on = 'option_name LIKE';
		$url               = $this->press( 'swh_factory_reset' );
		$this->db->fail_on = '';
		$this->assertStringContainsString( 'swh_notice=reset_incomplete', $url );
		$this->assertStringNotContainsString( 'swh_notice=reset&', $url );
		$this->assertSame( 'SECRET', swh_get_option( 'integrations', 'inbound_secret' ), 'Nothing was deleted from the settings.' );
	}

	public function test_deleting_settings_reports_an_option_that_stays(): void {
		$this->seed_settings();
		$this->db->fail_on = 'option_name LIKE';
		$this->assertFalse( swh_delete_all_settings() );
		$this->db->fail_on = '';
		$this->assertTrue( swh_delete_all_settings() );
	}

	public function test_an_option_that_stays_fails_the_delete_and_keeps_the_uninstall_switch(): void {
		$this->seed_settings();
		$this->stuck_options = array( 'swh_global_views' );
		update_option( 'swh_global_views', array( 'x' ) );
		$this->assertFalse( swh_delete_all_settings() );
		$this->assertSame( 'yes', swh_get_option( 'tools', 'delete_on_uninstall' ), 'The Tools group goes last, so a retry still uninstalls.' );
		$this->stuck_options = array();
		$this->assertTrue( swh_delete_all_settings() );
	}

	public function test_a_flat_uninstall_switch_that_stays_keeps_the_grouped_one(): void {
		$this->seed_settings();
		update_option( 'swh_delete_on_uninstall', 'yes' );
		$this->stuck_options = array( 'swh_delete_on_uninstall' );
		$this->assertFalse( swh_delete_all_settings() );
		$this->assertSame( 'yes', swh_get_option( 'tools', 'delete_on_uninstall' ), 'The grouped switch stays until the flat one is gone, so a retry still uninstalls.' );
	}

	public function test_uninstall_stops_with_a_settings_message_when_an_option_stays(): void {
		$this->seed_settings();
		$this->stuck_options = array( 'swh_global_views' );
		update_option( 'swh_global_views', array( 'x' ) );
		try {
			swh_uninstall();
			$this->fail( 'Uninstall must stop.' );
		} catch ( RequestEnded $e ) {
			$this->assertSame( 'die', $e->how );
			$this->assertStringContainsString( 'helpdesk settings', (string) $e->payload );
			$this->assertStringNotContainsString( 'tickets or files may be left', (string) $e->payload );
		}
		$this->assertSame( 'yes', swh_get_option( 'tools', 'delete_on_uninstall' ) );
	}

	private const TORN = 'a:1:{i:0;s:9:"https://example.com/up/swh-helpdesk/private-name.txt";}';

	/** @return array<int, array{ticket_id:int, at:int, deleted:bool}> */
	private function damaged_record(): array {
		$value = get_option( 'swh_damaged_attachment_lists', array() );
		return is_array( $value ) ? $value : array();
	}

	public function test_a_damaged_attachment_list_is_recorded_for_site_health(): void {
		$this->add_post(
			7,
			self::OLD,
			array(
				'_ticket_email'       => 'client@example.com',
				'_ticket_attachments' => self::TORN,
			)
		);
		$this->add_post( 8, self::OLD, array( '_ticket_email' => 'client@example.com' ) );
		$reply = $this->add_reply( 8 );
		$this->set_meta( 'comment', $reply, '_attachments', self::TORN );
		$this->run_retention( 'attachments' );
		$record = $this->damaged_record();
		$this->assertSame( array( 7, 8 ), array_column( $record, 'ticket_id' ) );
		$this->assertSame( array( false, false ), array_column( $record, 'deleted' ) );
		$this->assertEqualsWithDelta( time(), $record[0]['at'], 5 );
		$this->assertStringNotContainsString( 'private-name', (string) json_encode( $record ) );
	}

	public function test_a_readable_list_records_nothing(): void {
		$this->add( 1, 'publish' );
		$this->run_retention( 'attachments' );
		$this->assertSame( array(), $this->damaged_record() );
	}

	public function test_the_record_is_capped_at_50(): void {
		for ( $i = 1; $i <= 55; $i++ ) {
			swh_record_damaged_attachment_list( $i, false );
		}
		swh_record_damaged_attachment_list( 54, true ); // The same ticket twice is one entry, and the newest.
		$record = $this->damaged_record();
		$this->assertCount( 50, $record );
		$ids = array_column( $record, 'ticket_id' );
		$this->assertSame( 6, $ids[0], 'The oldest are dropped.' );
		$this->assertSame( 54, $ids[49] );
		$this->assertTrue( $record[49]['deleted'] );
		$this->assertCount( 50, array_unique( $ids ) );
	}

	public function test_emptying_the_trash_records_a_damaged_list(): void {
		$this->add_post( 7, self::OLD, array( '_ticket_attachments' => self::TORN ), '', 'helpdesk_ticket', 'trash' );
		$this->fire_delete_hook = true;
		wp_delete_post( 7, true );
		$record = $this->damaged_record();
		$this->assertSame( array( 7 ), array_column( $record, 'ticket_id' ) );
		$this->assertSame( array( true ), array_column( $record, 'deleted' ) );
	}

	public function test_a_readable_ticket_deleted_for_good_records_nothing(): void {
		$this->add( 1, 'trash' );
		$this->fire_delete_hook = true;
		wp_delete_post( 1, true );
		$this->assertSame( array(), $this->damaged_record() );
	}

	public function test_uninstall_still_logs_and_keeps_guards_for_a_damaged_list(): void {
		$this->seed_settings();
		$guards = $this->protect_folder();
		$this->add_post( 7, self::OLD, array( '_ticket_attachments' => self::TORN ) );
		$this->file( 'swh-helpdesk/private-name.txt' );
		swh_uninstall();
		$log = (string) file_get_contents( $this->log );
		$this->assertStringContainsString( 'ticket 7', $log );
		$this->assertStringNotContainsString( 'private-name', $log );
		$this->assertFileExists( $guards[0] );
		$this->assertFileExists( $guards[1] );
		$this->assertNotContains( 'swh_damaged_attachment_lists', $this->option_names(), 'Nothing is left behind to show.' );
	}

	public function test_factory_reset_and_uninstall_remove_the_option(): void {
		$this->seed_settings();
		swh_record_damaged_attachment_list( 3, false );
		$this->press( 'swh_factory_reset' );
		$this->assertNotContains( 'swh_damaged_attachment_lists', $this->option_names() );
		swh_record_damaged_attachment_list( 3, false );
		$this->assertTrue( swh_delete_all_settings() );
		$this->assertNotContains( 'swh_damaged_attachment_lists', $this->option_names() );
	}
}
