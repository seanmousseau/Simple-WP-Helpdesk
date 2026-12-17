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
use SWH\Tests\Support\SqliteWpdb;
use WP_Mock;

require_once dirname( __DIR__ ) . '/Support/ReplyPathHarness.php';
require_once dirname( __DIR__ ) . '/Support/SqliteWpdb.php';

final class DataDeletionTest extends TestCase {

	private const OLD = '2020-01-01 00:00:00';

	private SqliteWpdb $db;

	/** @var array<int, array<string, mixed>> Post meta by post ID. */
	private array $meta = array();

	/** @var array<int, array{post: int, status: string, files: string[]}> Comments by ID. */
	private array $comments = array();

	/** @var string[] Deleted file names. */
	private array $deleted_files = array();

	/** @var string[] Cleared cron hooks. */
	private array $cleared_hooks = array();

	private string $uploads;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'helpers', 'deprecations', 'class-ticket', 'class-cron', 'class-installer' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		require_once SWH_PLUGIN_DIR . 'admin/class-settings.php';

		$this->db        = new SqliteWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->uploads   = sys_get_temp_dir() . '/swh-deletion-' . getmypid();
		mkdir( $this->uploads . '/swh-helpdesk', 0755, true );

		$stubs = array(
			'get_post_meta'           => fn( $id, $key, $single = false ) => $this->meta[ $id ][ $key ] ?? '',
			'delete_post_meta'        => function ( $id, $key ) {
				unset( $this->meta[ $id ][ $key ] );
				$this->db->run( 'DELETE FROM wp_postmeta WHERE post_id = ? AND meta_key = ?', array( $id, $key ) );
				return true;
			},
			'get_comment_meta'        => fn( $id, $key, $single = false ) => '_attachments' === $key ? ( $this->comments[ $id ]['files'] ?? '' ) : '',
			'delete_comment_meta'     => function ( $id ) {
				$this->comments[ $id ]['files'] = array();
				return true;
			},
			'get_comments'            => fn( $args ) => $this->get_comments( $args ),
			'wp_update_comment'       => fn() => 1,
			'wp_insert_comment'       => fn() => 999,
			'update_comment_meta'     => fn() => true,
			'wp_delete_attachment'    => fn() => true,
			'wp_delete_post'          => function ( $id, $force = false ) {
				$this->assertTrue( $force );
				$this->db->run( 'DELETE FROM wp_posts WHERE ID = ?', array( $id ) );
				$this->db->run( 'DELETE FROM wp_postmeta WHERE post_id = ?', array( $id ) );
				return true;
			},
			'wp_delete_file'          => function ( $path ) {
				$this->deleted_files[] = basename( $path );
				unlink( $path );
			},
			'wp_get_upload_dir'       => fn() => array( 'basedir' => $this->uploads, 'baseurl' => 'https://example.com/up' ),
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
				$this->db->run( 'DELETE FROM wp_options WHERE option_name = ?', array( $key ) );
				return true;
			},
			'get_transient'           => fn() => false,
			'set_transient'           => fn() => true,
			'delete_transient'        => fn() => true,
			'wp_clear_scheduled_hook' => function ( $hook ) {
				$this->cleared_hooks[] = $hook;
				return 1;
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
		foreach ( $stubs as $name => $callback ) {
			WP_Mock::userFunction( $name, array( 'return' => $callback ) );
		}
	}

	protected function tearDown(): void {
		$_POST = array();
		unset( $GLOBALS['wpdb'] );
		foreach ( array( '/swh-helpdesk/*', '/swh-helpdesk', '' ) as $path ) {
			foreach ( (array) glob( $this->uploads . $path ) as $found ) {
				is_dir( $found ) ? rmdir( $found ) : unlink( $found );
			}
		}
		WP_Mock::tearDown();
	}

	/**
	 * Like core plus swh_exclude_helpdesk_comments(): without a status only approved
	 * and pending comments, and ticket replies only for one ticket or by type.
	 *
	 * @param array<string, mixed> $args Query arguments.
	 * @return \WP_Comment[]
	 */
	private function get_comments( array $args ): array {
		$out = array();
		foreach ( $this->comments as $id => $c ) {
			$visible = isset( $args['post_id'] ) ? $args['post_id'] === $c['post'] : 'helpdesk_reply' === ( $args['type'] ?? '' );
			$status  = 'any' === ( $args['status'] ?? '' ) || in_array( $c['status'], array( '0', '1' ), true );
			$files   = ! isset( $args['meta_query'] ) || array() !== $c['files'];
			if ( $visible && $status && $files ) {
				$comment                  = new \WP_Comment( array() );
				$comment->comment_ID      = (string) $id;
				$comment->comment_content = 'Text';
				$out[]                    = $comment;
			}
		}
		return array_slice( $out, 0, $args['number'] ?? null );
	}

	/** Add a post with one file of its own and one reply with a file, both on disk. */
	private function add( int $id, string $status, string $email = 'client@example.com', string $type = 'helpdesk_ticket', string $modified = self::OLD ): void {
		$this->db->run( 'INSERT INTO wp_posts VALUES (?, ?, ?, ?)', array( $id, $type, $status, $modified ) );
		$this->meta[ $id ] = array( '_ticket_email' => $email, '_ticket_attachments' => array( "https://example.com/up/swh-helpdesk/root$id.txt" ) );
		foreach ( $this->meta[ $id ] as $key => $value ) {
			$this->db->run( 'INSERT INTO wp_postmeta VALUES (?, ?, ?)', array( $id, $key, is_array( $value ) ? serialize( $value ) : $value ) );
		}
		$this->comments[ 1000 + $id ] = array(
			'post'   => $id,
			'status' => 'trash' === $status ? 'post-trashed' : '1',
			'files'  => array( "https://example.com/up/swh-helpdesk/reply$id.txt" ),
		);
		touch( $this->uploads . "/swh-helpdesk/root$id.txt" );
		touch( $this->uploads . "/swh-helpdesk/reply$id.txt" );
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
		$_POST = array( $button => '1', 'swh_danger_nonce' => 'n' ) + $fields;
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
		$this->assertSame( array( 15 ), swh_find_ticket_ids_in_any_status( array( 'meta_key' => '_ticket_email', 'meta_value' => 'cl%@example.com' ) ) );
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
		update_option( 'swh_settings_tools', array( 'spam_method' => 'turnstile', 'delete_on_uninstall' => 'yes' ) );
		update_option( 'swh_settings_integrations', array( 'inbound_secret' => 'SECRET', 'api_keys' => array( array( 'hash' => 'HASH' ) ) ) );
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
		unset( $this->comments[1050], $this->comments[1051] ); // The stub has no post types.
		$this->add( 20, 'trash', 'client@example.com', 'helpdesk_ticket', gmdate( 'Y-m-d H:i:s' ) );
		unset( $this->comments[1020] );
		update_option( 'swh_retention_attachments_days', 30 );

		for ( $i = 0; $i < 10; $i++ ) {
			swh_process_retention_attachments();
		}
		$this->assertCount( 11, $this->remaining(), 'This job deletes files, never tickets.' );
		$this->assert_only_files_left( array( 20, 50, 51 ) );
	}
}
