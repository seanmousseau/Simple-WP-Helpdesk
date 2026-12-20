<?php
/**
 * Who may open which attachment through swh_serve_file() (I2, final review).
 *
 * A valid link to one ticket must open only that ticket's own files: its own
 * attachment list (also the legacy key), the files of its public replies and
 * the files it moved away in a merge. Staff keep access to every file. The
 * SQL runs for real on SQLite; the files are real files in a temp folder.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\TicketTablesWpdb;
use WP_Mock;

require_once dirname( __DIR__ ) . '/Support/TicketTablesWpdb.php';

final class FileAccessTest extends TestCase {

	private TicketTablesWpdb $db;
	private string $uploads;
	private bool $staff      = false;
	private int $token_days  = 90;
	private bool $restricted = false;
	/** @var array<int,string> Ticket ID => assignee, for restricted mode. */
	private array $assignees = array();

	/** @var array<int, array<string, mixed>> */
	private array $meta = array();

	/** @var array<int, array<string, mixed>> Comment ID => comment meta, for the original-name lookup. */
	private array $comment_meta = array();

	/** @var array<int,int> Comment ID => the ticket it belongs to, for the comments made by reply(). */
	private array $comment_ticket = array();

	/** @var mixed The $wpdb global before the test; null when there was none. */
	private $saved_wpdb;

	private string $saved_error_log = '';

	/** Uploads folder that wp_get_upload_dir() reports now (the main site's inside switch_to_blog). */
	private string $uploads_in_use = '';

	private string $main_uploads = '';

	private bool $multisite = false;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once __DIR__ . '/_csat_absint_stub.php';
		foreach ( array( 'helpers', 'deprecations', 'class-ticket' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		$this->db        = new TicketTablesWpdb();
		$this->saved_wpdb = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb']  = $this->db;
		$this->uploads   = sys_get_temp_dir() . '/swh-fileaccess-' . getmypid();
		mkdir( $this->uploads . '/swh-helpdesk', 0755, true );
		$this->uploads_in_use = $this->uploads;
		$this->main_uploads   = $this->uploads . '-main';
		$this->multisite      = false;
		$this->staff      = false;
		$this->token_days = 90;
		$this->restricted = false;
		$this->assignees  = array();
		$this->meta         = array();
		$this->comment_meta   = array();
		$this->comment_ticket = array();

		$stubs = array(
			'get_post'            => function ( $id ) {
				$rows = $this->db->get_col( "SELECT post_type FROM wp_posts WHERE ID = $id" );
				return array() === $rows ? null : (object) array(
					'ID'        => $id,
					'post_type' => $rows[0],
				);
			},
			'get_post_meta'       => fn( $id, $key = '', $single = false ) => '_ticket_assigned_to' === $key ? ( $this->assignees[ $id ] ?? '' ) : ( $this->meta[ $id ][ $key ] ?? '' ),
			'current_user_can'    => fn( $cap ) => $this->staff && 'edit_posts' === $cap,
			'get_option'          => function ( $key, $fallback = false ) {
				if ( 'swh_settings_routing' === $key ) {
					return array( 'restrict_to_assigned' => $this->restricted ? 'yes' : 'no' );
				}
				return 'swh_token_expiration_days' === $key ? $this->token_days : $fallback;
			},
			'get_current_user_id' => fn() => 7,
			'get_userdata'        => fn( $id ) => (object) array(
				'ID'    => $id,
				'roles' => array( 'technician' ),
			),
			'get_post_type'       => fn( $id ) => 'helpdesk_ticket',
			'get_post_status'     => fn( $id ) => 'publish',
			'get_post_field'      => fn( $f, $id ) => 0,
			'maybe_unserialize'   => fn( $v ) => is_string( $v ) && preg_match( '/^a:.*\}$/s', $v ) ? @unserialize( $v ) : $v,
			'wp_get_upload_dir'   => fn() => array(
				'basedir' => $this->uploads_in_use,
				'baseurl' => 'https://example.com/up',
			),
			'trailingslashit'     => fn( $s ) => rtrim( $s, '/' ) . '/',
			'is_multisite'        => fn() => $this->multisite,
			'is_main_site'        => fn() => ! $this->multisite,
			'get_current_blog_id' => fn() => 2,
			'switch_to_blog'      => function ( $id ) {
				$this->uploads_in_use = $this->main_uploads;
				return true;
			},
			'restore_current_blog' => function () {
				$this->uploads_in_use = $this->uploads;
				return true;
			},
			'__'                  => fn( $s ) => $s,
			'get_comments'        => fn( $args = array() ) => array_keys(
				array_filter(
					$this->comment_meta,
					fn( $m, $id ) => isset( $m['_swh_reply_orignames'] ) && ( $this->comment_ticket[ $id ] ?? ( $args['post_id'] ?? 0 ) ) === ( $args['post_id'] ?? 0 ),
					ARRAY_FILTER_USE_BOTH
				)
			),
			'get_comment_meta'    => fn( $id, $key = '', $single = false ) => $this->comment_meta[ $id ][ $key ] ?? '',
		);
		foreach ( $stubs as $name => $fn ) {
			WP_Mock::userFunction( $name, array( 'return' => $fn ) );
		}
		$this->saved_error_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', $this->uploads . '.log' );
		swh_file_search_dirs( true );
	}

	protected function tearDown(): void {
		ini_set( 'error_log', $this->saved_error_log );
		if ( null === $this->saved_wpdb ) {
			unset( $GLOBALS['wpdb'] );
		} else {
			$GLOBALS['wpdb'] = $this->saved_wpdb;
		}
		WP_Mock::tearDown();
		foreach ( glob( $this->uploads . '/swh-helpdesk/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		@rmdir( $this->uploads . '/swh-helpdesk' );
		@rmdir( $this->uploads );
		@unlink( $this->uploads . '.log' );
		$this->remove_tree( $this->main_uploads );
		$this->remove_tree( WP_CONTENT_DIR );
		$this->remove_tree( $this->uploads . '-outside' );
	}

	private function remove_tree( string $dir ): void {
		if ( ! is_dir( $dir ) || is_link( $dir ) ) {
			return;
		}
		foreach ( scandir( $dir ) ?: array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$path = $dir . '/' . $entry;
			is_dir( $path ) && ! is_link( $path ) ? $this->remove_tree( $path ) : unlink( $path );
		}
		rmdir( $dir );
	}

	private function put( string $uploads, string $name, string $content ): string {
		is_dir( $uploads . '/swh-helpdesk' ) || mkdir( $uploads . '/swh-helpdesk', 0755, true );
		file_put_contents( $uploads . '/swh-helpdesk/' . $name, $content );
		return (string) realpath( $uploads . '/swh-helpdesk/' . $name );
	}

	private function allowed_ticket(): void {
		$this->ticket( 5, 'tok', array( '_ticket_attachments' => array( 'https://example.com/up/swh-helpdesk/old.txt' ) ) );
	}

	public function test_a_file_left_in_the_default_uploads_folder_is_found_after_the_uploads_folder_was_renamed(): void {
		$real = $this->put( WP_CONTENT_DIR . '/uploads', 'old.txt', 'x' );
		$this->allowed_ticket();
		swh_file_search_dirs( true );
		$r = swh_resolve_file_request( 5, 'old.txt', 'tok' );
		$this->assertSame( 200, $r['status'] );
		$this->assertSame( $real, $r['path'] );
	}

	public function test_a_file_in_the_main_site_folder_is_not_found_for_a_subsite(): void {
		$this->put( $this->main_uploads, 'old.txt', 'x' );
		$this->put( WP_CONTENT_DIR . '/uploads', 'old.txt', 'y' );
		$this->allowed_ticket();
		$this->multisite = true;
		swh_file_search_dirs( true );
		$r = swh_resolve_file_request( 5, 'old.txt', 'tok' );
		$this->assertSame( 404, $r['status'], 'another site\'s folder is never searched' );
		$this->assertNull( swh_resolve_upload_url( 'https://example.com/up/swh-helpdesk/old.txt' ), 'and nothing there can be deleted' );
		$this->assertSame( '', swh_file_fingerprint( 'old.txt' ) );
		$this->assertFileExists( $this->main_uploads . '/swh-helpdesk/old.txt' );
	}

	public function test_a_subsite_still_finds_its_files_in_blogs_dir(): void {
		$real = $this->put( WP_CONTENT_DIR . '/blogs.dir/2/files', 'old.txt', 'x' );
		$this->multisite = true;
		swh_file_search_dirs( true );
		$this->assertSame( $real, swh_locate_plugin_file( 'old.txt' ) );
		$this->assertSame( array( (string) realpath( $this->uploads ), (string) realpath( WP_CONTENT_DIR . '/blogs.dir/2/files' ) ), swh_file_search_dirs() );
	}

	public function test_the_search_list_drops_duplicates_and_missing_folders(): void {
		\WP_Mock::onFilter( 'swh_file_search_dirs' )->with( array( $this->uploads ) )->reply(
			array( $this->uploads, $this->uploads . '/../' . basename( $this->uploads ), $this->uploads . '/swh-helpdesk/..', $this->uploads . '-nowhere', '', 7 )
		);
		$this->assertSame( array( (string) realpath( $this->uploads ) ), swh_file_search_dirs( true ) );
	}

	public function test_a_path_with_dot_dot_is_never_resolved_to_a_file(): void {
		$this->put( $this->uploads, 'a.txt', 'x' );
		file_put_contents( $this->uploads . '/media.jpg', 'm' );
		$this->put( WP_CONTENT_DIR . '/uploads', 'b.txt', 'x' );
		file_put_contents( WP_CONTENT_DIR . '/uploads/media.jpg', 'm' );
		swh_file_search_dirs( true );
		foreach ( array( 'swh-helpdesk/../media.jpg', 'swh-helpdesk/..\\media.jpg', '../up/media.jpg', 'x/../media.jpg' ) as $rel ) {
			$this->assertNull( swh_resolve_upload_url( 'https://example.com/up/' . $rel ), $rel );
		}
		$this->assertNull( swh_resolve_upload_url( 'https://example.com/up/swh-helpdesk/../media.jpg' ) );
		// A plugin file is found in a fallback folder; a Media Library file only in the current one.
		$this->assertSame( 'swh-helpdesk/b.txt', swh_resolve_upload_url( 'https://example.com/up/swh-helpdesk/b.txt' )['name'] ?? null );
		$this->assertSame( 'media.jpg', swh_resolve_upload_url( 'https://example.com/up/media.jpg' )['name'] ?? null );
		unlink( $this->uploads . '/media.jpg' );
		$this->assertNull( swh_resolve_upload_url( 'https://example.com/up/media.jpg' ), 'a fallback folder is not searched for a Media Library file' );
	}

	public function test_a_swh_helpdesk_folder_that_is_a_link_serves_its_own_files_but_not_a_link_out_of_it(): void {
		$target = $this->uploads . '-outside/store';
		mkdir( $target, 0755, true );
		file_put_contents( $target . '/in.txt', 'in' );
		file_put_contents( $this->uploads . '-outside/secret.txt', 'secret' );
		symlink( $target . '/../secret.txt', $target . '/leak.txt' );
		mkdir( WP_CONTENT_DIR . '/uploads', 0755, true );
		symlink( $target, WP_CONTENT_DIR . '/uploads/swh-helpdesk' );
		swh_file_search_dirs( true );
		$this->assertSame( (string) realpath( $target . '/in.txt' ), swh_locate_plugin_file( 'in.txt' ) );
		$this->assertSame( '', swh_locate_plugin_file( 'leak.txt' ), 'a link out of the linked folder is refused' );
	}

	public function test_the_current_folder_wins_when_the_name_exists_in_both(): void {
		$current = $this->put( $this->uploads, 'old.txt', 'new' );
		$this->put( WP_CONTENT_DIR . '/uploads', 'old.txt', 'old' );
		swh_file_search_dirs( true );
		$this->assertSame( $current, swh_locate_plugin_file( 'old.txt' ) );
	}

	public function test_a_file_that_is_a_symlink_out_of_the_tree_is_refused_and_the_fallback_is_not_used(): void {
		$outside = $this->uploads . '-outside';
		mkdir( $outside, 0755, true );
		file_put_contents( $outside . '/secret.txt', 'secret' );
		// The current folder has a link to a file outside the tree; the fallback has a real copy.
		symlink( $outside . '/secret.txt', $this->uploads . '/swh-helpdesk/old.txt' );
		$this->put( WP_CONTENT_DIR . '/uploads', 'old.txt', 'copy' );
		swh_file_search_dirs( true );
		// The link exists, so the fallback is not consulted (and the link is refused).
		$this->assertSame( '', swh_locate_plugin_file( 'old.txt' ) );
	}

	public function test_a_name_that_is_not_a_bare_file_name_is_never_located(): void {
		$this->put( $this->uploads, 'a.txt', 'x' );
		foreach ( array( '', '.', '..', '../a.txt', 'sub/a.txt', 'sub\\a.txt', "a.txt\0" ) as $name ) {
			$this->assertSame( '', swh_locate_plugin_file( $name ), json_encode( $name ) );
		}
	}

	public function test_the_filter_can_add_a_folder(): void {
		$extra = $this->uploads . '-extra';
		$real  = $this->put( $extra, 'old.txt', 'x' );
		\WP_Mock::onFilter( 'swh_file_search_dirs' )->with( array( $this->uploads, WP_CONTENT_DIR . '/uploads' ) )->reply( array( $this->uploads, $extra ) );
		swh_file_search_dirs( true );
		$this->assertSame( $real, swh_locate_plugin_file( 'old.txt' ) );
		$this->remove_tree( $extra );
	}

	private function ticket( int $id, string $token = 'tok', array $meta = array() ): void {
		$this->db->run( 'INSERT INTO wp_posts (ID, post_type, post_status) VALUES (?, ?, ?)', array( $id, 'helpdesk_ticket', 'publish' ) );
		$this->meta[ $id ] = array_merge( array( '_ticket_token' => $token ), $meta );
		foreach ( $meta as $key => $value ) {
			if ( in_array( $key, array( '_ticket_attachments', '_swh_merged_files', '_ticket_attachment_url' ), true ) ) {
				$this->db->run( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)', array( $id, $key, is_array( $value ) ? serialize( $value ) : $value ) );
			}
		}
	}

	/** @param mixed $files Stored value of the reply's attachment key. */
	private function reply( int $ticket, int $comment, $files, bool $internal = false, string $key = '_attachments', string $type = 'helpdesk_reply' ): void {
		$this->comment_ticket[ $comment ] = $ticket;
		$this->db->run( 'INSERT INTO wp_comments (comment_ID, comment_post_ID, comment_type, comment_approved) VALUES (?, ?, ?, ?)', array( $comment, $ticket, $type, '1' ) );
		$this->db->run( 'INSERT INTO wp_commentmeta (comment_id, meta_key, meta_value) VALUES (?, ?, ?)', array( $comment, $key, is_array( $files ) ? serialize( $files ) : $files ) );
		if ( $internal ) {
			$this->db->run( 'INSERT INTO wp_commentmeta (comment_id, meta_key, meta_value) VALUES (?, ?, ?)', array( $comment, '_is_internal_note', '1' ) );
		}
	}

	/** Content defaults to the name, so two files differ unless a test says otherwise. */
	private function file( string $name, ?string $content = null ): void {
		file_put_contents( $this->uploads . '/swh-helpdesk/' . $name, $content ?? $name );
	}

	/** @return array{name: string, sha1: string, comment: int} A grant as swh_merge_tickets() records it. */
	private function grant( string $name, int $comment = 0, ?string $content = null ): array {
		return array(
			'name'    => $name,
			'sha1'    => sha1( $content ?? $name ),
			'comment' => $comment,
		);
	}

	private function trash_reply( int $comment, string $status ): void {
		$this->db->run( 'UPDATE wp_comments SET comment_approved = ? WHERE comment_ID = ?', array( $status, $comment ) );
	}

	private function url( string $name ): string {
		return 'https://example.com/up/swh-helpdesk/' . rawurlencode( $name );
	}

	/** @return array{status: int, message: string, path: string} */
	private function request( int $ticket, string $name, string $token = 'tok' ): array {
		return swh_resolve_file_request( $ticket, $name, $token );
	}

	public function test_own_ticket_file_opens(): void {
		$this->file( 'own.pdf' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( $this->url( 'own.pdf' ) ) ) );
		$r = $this->request( 1, 'own.pdf' );
		$this->assertSame( 200, $r['status'] );
		$this->assertSame( realpath( $this->uploads . '/swh-helpdesk/own.pdf' ), $r['path'] );
	}

	public function test_own_public_reply_file_opens(): void {
		$this->file( 'reply.pdf' );
		$this->ticket( 1 );
		$this->reply( 1, 10, array( $this->url( 'reply.pdf' ) ) );
		$this->assertSame( 200, $this->request( 1, 'reply.pdf' )['status'] );
	}

	public function test_legacy_ticket_and_reply_keys_open(): void {
		$this->file( 'old1.pdf' );
		$this->file( 'old2.pdf' );
		$this->ticket( 1, 'tok', array( '_ticket_attachment_url' => $this->url( 'old1.pdf' ) ) );
		$this->reply( 1, 10, $this->url( 'old2.pdf' ), false, '_attachment_url' );
		$this->assertSame( 200, $this->request( 1, 'old1.pdf' )['status'] );
		$this->assertSame( 200, $this->request( 1, 'old2.pdf' )['status'] );
	}

	public function test_another_tickets_file_is_refused_with_the_same_answer_as_a_missing_file(): void {
		$this->file( 'theirs.pdf' );
		$this->ticket( 1 );
		$this->ticket( 2, 'tok2', array( '_ticket_attachments' => array( $this->url( 'theirs.pdf' ) ) ) );
		$other   = $this->request( 1, 'theirs.pdf' );
		$missing = $this->request( 1, 'nothing.pdf' );
		$this->assertSame( 404, $other['status'] );
		$this->assertSame( $missing, $other, 'Not yours and does not exist must be indistinguishable.' );
		$this->assertSame( '', $other['path'] );
	}

	public function test_another_tickets_reply_file_is_refused(): void {
		$this->file( 'theirs.pdf' );
		$this->ticket( 1 );
		$this->ticket( 2, 'tok2' );
		$this->reply( 2, 20, array( $this->url( 'theirs.pdf' ) ) );
		$this->assertSame( 404, $this->request( 1, 'theirs.pdf' )['status'] );
	}

	public function test_internal_note_file_is_refused_for_the_client_but_not_for_staff(): void {
		$this->file( 'note.pdf' );
		$this->ticket( 1 );
		$this->reply( 1, 10, array( $this->url( 'note.pdf' ) ), true );
		$this->assertSame( 404, $this->request( 1, 'note.pdf' )['status'] );
		$this->staff = true;
		$this->assertSame( 200, $this->request( 1, 'note.pdf' )['status'] );
	}

	public function test_a_comment_of_another_type_does_not_count(): void {
		$this->file( 'x.pdf' );
		$this->ticket( 1 );
		$this->reply( 1, 10, array( $this->url( 'x.pdf' ) ), false, '_attachments', 'comment' );
		$this->assertSame( 404, $this->request( 1, 'x.pdf' )['status'] );
	}

	public function test_legacy_url_with_another_host_or_http_still_matches(): void {
		$this->file( 'moved.pdf' );
		$this->ticket(
			1,
			'tok',
			array( '_ticket_attachments' => array( 'http://old-domain.example/wp-content/uploads/swh-helpdesk/moved.pdf' ) )
		);
		$this->assertSame( 200, $this->request( 1, 'moved.pdf' )['status'] );
	}

	public function test_a_url_in_another_folder_with_the_same_name_does_not_match(): void {
		$this->file( 'photo.jpg' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( 'https://example.com/up/2020/01/photo.jpg' ) ) );
		$this->assertSame( 404, $this->request( 1, 'photo.jpg' )['status'] );
	}

	public function test_a_url_with_a_query_or_extra_path_does_not_match(): void {
		$this->file( 'a.pdf' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( 'https://example.com/up/swh-helpdesk/a.pdf?x=1', 'https://example.com/up/swh-helpdesk/sub/a.pdf' ) ) );
		$this->assertSame( 404, $this->request( 1, 'a.pdf' )['status'] );
	}

	public function test_file_names_with_special_characters(): void {
		foreach ( array( 'Rapport-été_v2.1.pdf', 'with space.txt', 'a+b.txt' ) as $name ) {
			$this->file( $name );
		}
		$this->ticket(
			1,
			'tok',
			array( '_ticket_attachments' => array( $this->url( 'Rapport-été_v2.1.pdf' ), $this->url( 'with space.txt' ), $this->url( 'a+b.txt' ) ) )
		);
		$this->assertSame( 200, $this->request( 1, 'Rapport-été_v2.1.pdf' )['status'] );
		$this->assertSame( 200, $this->request( 1, 'with space.txt' )['status'], 'Percent-encoded stored name.' );
		$this->assertSame( 200, $this->request( 1, 'a+b.txt' )['status'] );
		// A name that only looks similar is not the file.
		$this->assertSame( 404, $this->request( 1, 'with-space.txt' )['status'] );
		// Wildcards are not patterns.
		$this->assertSame( 404, $this->request( 1, '%.txt' )['status'] );
		$this->assertSame( 404, $this->request( 1, '_ith space.txt' )['status'] );
	}

	public function test_path_traversal_is_not_served_even_when_listed(): void {
		file_put_contents( $this->uploads . '/outside.txt', 'secret' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( 'https://example.com/up/swh-helpdesk/../outside.txt' ) ) );
		$this->assertSame( 404, $this->request( 1, '../outside.txt' )['status'] );
		$this->assertSame( 404, $this->request( 1, 'outside.txt' )['status'] );
		unlink( $this->uploads . '/outside.txt' );
	}

	public function test_a_sibling_folder_with_the_same_prefix_is_outside(): void {
		mkdir( $this->uploads . '/swh-helpdesk-old' );
		file_put_contents( $this->uploads . '/swh-helpdesk-old/a.txt', 'x' );
		$dir  = (string) realpath( $this->uploads . '/swh-helpdesk' );
		$path = (string) realpath( $this->uploads . '/swh-helpdesk-old/a.txt' );
		$this->assertFalse( swh_file_is_inside( $path, $dir ) );
		$this->file( 'in.txt' );
		$this->assertTrue( swh_file_is_inside( (string) realpath( $this->uploads . '/swh-helpdesk/in.txt' ), $dir ) );
		$this->assertFalse( swh_file_is_inside( '', $dir ), 'a failed realpath is refused' );
		$this->assertFalse( swh_file_is_inside( $path, '' ) );
		unlink( $this->uploads . '/swh-helpdesk-old/a.txt' );
		rmdir( $this->uploads . '/swh-helpdesk-old' );
	}

	public function test_a_directory_is_not_a_file(): void {
		mkdir( $this->uploads . '/swh-helpdesk/sub' );
		$dir = (string) realpath( $this->uploads . '/swh-helpdesk' );
		$this->assertFalse( swh_file_is_inside( $dir . DIRECTORY_SEPARATOR . 'sub', $dir ) );
		rmdir( $this->uploads . '/swh-helpdesk/sub' );
	}

	public function test_resolve_refuses_a_symlink_into_a_sibling_folder(): void {
		mkdir( $this->uploads . '/swh-helpdesk-old' );
		file_put_contents( $this->uploads . '/swh-helpdesk-old/secret.txt', 'x' );
		symlink( $this->uploads . '/swh-helpdesk-old/secret.txt', $this->uploads . '/swh-helpdesk/link.txt' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( $this->url( 'link.txt' ) ) ) );
		$this->assertSame( 404, $this->request( 1, 'link.txt' )['status'] );
		unlink( $this->uploads . '/swh-helpdesk/link.txt' );
		unlink( $this->uploads . '/swh-helpdesk-old/secret.txt' );
		rmdir( $this->uploads . '/swh-helpdesk-old' );
	}

	public function test_served_file_sends_no_store_headers(): void {
		$headers = swh_file_response_headers( 'a.txt', 'text/plain', 3 );
		$this->assertSame( 'Cache-Control: no-store, private', $headers[0] );
		$this->assertSame( 'X-Content-Type-Options: nosniff', $headers[1] );
		$this->assertSame( 'Content-Type: text/plain', $headers[2], 'both come before Content-Type' );
		$this->assertContains( 'Content-Length: 3', $headers );
	}

	public function test_download_offers_the_original_name_and_falls_back_to_the_stored_one(): void {
		$stored = 'invoice-0123456789abcdef.pdf';
		$this->meta[1]['_swh_attachment_orignames'] = array( $this->url( $stored ) => "My \"Invoice\";\r\n é.pdf" );
		$name = swh_original_file_name( 1, $stored );
		$this->assertSame( "My \"Invoice\";\r\n é.pdf", $name );
		$headers = swh_file_response_headers( $stored, 'application/pdf', 3, $name );
		$this->assertContains( 'Content-Disposition: inline; filename="My Invoice _.pdf"; filename*=UTF-8\'\'My%20Invoice%20%C3%A9.pdf', $headers );
		$this->assertContains( 'Content-Disposition: inline; filename="' . $stored . '"', swh_file_response_headers( $stored, 'application/pdf', 3, swh_original_file_name( 1, 'other.pdf' ) ) );
	}

	public function test_a_client_never_gets_the_label_of_an_internal_note_with_the_same_base_name(): void {
		$this->comment_meta[5] = array(
			'_swh_reply_orignames' => array( $this->url( 'report.pdf' ) => 'Secret internal name.pdf' ),
			'_is_internal_note'    => '1',
		);
		$this->comment_meta[6] = array( '_swh_reply_orignames' => array( $this->url( 'other.pdf' ) => 'Public other.pdf' ) );

		$this->assertSame( '', swh_original_file_name( 1, 'report.pdf' ), 'A client gets no label from an internal note.' );
		$this->assertSame( '', swh_original_file_name( 1, 'report.pdf', false ) );
		$this->assertSame( 'Secret internal name.pdf', swh_original_file_name( 1, 'report.pdf', true ), 'Staff keep the label.' );
		$this->assertSame( 'Public other.pdf', swh_original_file_name( 1, 'other.pdf' ), 'A public reply still labels its file.' );
	}

	public function test_a_label_belongs_to_the_file_in_the_plugin_folder_not_to_the_same_base_name_elsewhere(): void {
		// The ticket map holds the helpdesk file; a reply map holds the colliding media-library path.
		$this->meta[1]['_swh_attachment_orignames'] = array( 'https://example.com/up/swh-helpdesk/report.pdf' => 'Helpdesk copy.pdf' );
		$this->comment_meta[7]                      = array( '_swh_reply_orignames' => array( 'https://example.com/up/2026/12/report.pdf' => 'Media library copy.pdf' ) );
		$this->assertSame( 'Helpdesk copy.pdf', swh_original_file_name( 1, 'report.pdf' ) );

		// The other way round: the helpdesk file is in the reply map and the colliding path in the ticket map.
		$this->meta[1]['_swh_attachment_orignames'] = array( 'https://example.com/up/2026/12/report.pdf' => 'Media library copy.pdf' );
		$this->comment_meta[7]                      = array( '_swh_reply_orignames' => array( 'https://example.com/up/swh-helpdesk/report.pdf' => 'Reply helpdesk copy.pdf' ) );
		$this->assertSame( 'Reply helpdesk copy.pdf', swh_original_file_name( 1, 'report.pdf' ), 'Found across maps.' );

		$this->comment_meta = array();
		$this->assertSame( '', swh_original_file_name( 1, 'report.pdf', true ), 'A file outside swh-helpdesk/ is never the served file.' );
	}

	public function test_expired_token_is_refused_with_403(): void {
		$this->file( 'own.pdf' );
		$this->ticket(
			1,
			'tok',
			array(
				'_ticket_attachments'   => array( $this->url( 'own.pdf' ) ),
				'_ticket_token_created' => time() - 91 * 86400,
			)
		);
		$r = $this->request( 1, 'own.pdf' );
		$this->assertSame( 403, $r['status'] );
		$this->assertSame( 'This link has expired.', $r['message'] );
	}

	public function test_wrong_token_is_refused_with_403_and_empty_token_too(): void {
		$this->file( 'own.pdf' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( $this->url( 'own.pdf' ) ) ) );
		$this->assertSame( 403, $this->request( 1, 'own.pdf', 'wrong' )['status'] );
		$this->assertSame( 403, $this->request( 1, 'own.pdf', '' )['status'] );
	}

	public function test_ticket_without_a_stored_token_is_never_open_to_an_empty_token(): void {
		$this->file( 'own.pdf' );
		$this->ticket( 1, '', array( '_ticket_attachments' => array( $this->url( 'own.pdf' ) ) ) );
		$this->assertSame( 403, $this->request( 1, 'own.pdf', '' )['status'] );
	}

	public function test_technician_opens_every_file_even_with_a_wrong_token(): void {
		$this->file( 'theirs.pdf' );
		$this->ticket( 1 );
		$this->ticket( 2, 'tok2', array( '_ticket_attachments' => array( $this->url( 'theirs.pdf' ) ) ) );
		$this->staff = true;
		$this->assertSame( 200, $this->request( 1, 'theirs.pdf', 'wrong' )['status'] );
	}

	public function test_missing_file_for_staff_is_404(): void {
		$this->ticket( 1 );
		$this->staff = true;
		$this->assertSame( 404, $this->request( 1, 'nothing.pdf' )['status'] );
	}

	public function test_unknown_ticket_and_non_ticket_post_are_404(): void {
		$this->db->run( 'INSERT INTO wp_posts (ID, post_type, post_status) VALUES (5, ?, ?)', array( 'post', 'publish' ) );
		$this->assertSame( 404, $this->request( 99, 'a.pdf' )['status'] );
		$this->assertSame( 404, $this->request( 5, 'a.pdf' )['status'] );
	}


	// --- A merged source ticket's old link ------------------------------------

	/** Source 1 went into target 22; its moved files are a.pdf (own list), r.pdf (reply 30). */
	private function merged_pair(): void {
		$this->file( 'a.pdf' );
		$this->file( 'r.pdf' );
		$this->ticket(
			1,
			'src',
			array(
				'_swh_merged_into'  => array( 22 ),
				'_swh_merged_files' => array( $this->grant( 'a.pdf' ), $this->grant( 'r.pdf', 30 ) ),
			)
		);
		$this->ticket( 22, 'tgt', array( '_ticket_attachments' => array( $this->url( 'a.pdf' ) ) ) );
		$this->reply( 22, 30, array( $this->url( 'r.pdf' ) ) );
	}

	public function test_merged_source_link_still_opens_the_moved_files(): void {
		$this->merged_pair();
		$this->assertSame( 200, $this->request( 1, 'a.pdf', 'src' )['status'] );
		$this->assertSame( 200, $this->request( 1, 'r.pdf', 'src' )['status'] );
		$this->assertSame( 200, $this->request( 22, 'r.pdf', 'tgt' )['status'] );
		$this->assertSame( 404, $this->request( 1, 'other.pdf', 'src' )['status'] );
	}

	public function test_a_merged_source_link_offers_the_original_name_from_the_target_ticket_map(): void {
		$this->merged_pair();
		$this->meta[22]['_swh_attachment_orignames'] = array( $this->url( 'a.pdf' ) => 'Ünique report.txt' );
		$this->assertSame( 'Ünique report.txt', swh_original_file_name( 1, 'a.pdf' ) );
		$this->assertSame( 'Ünique report.txt', swh_original_file_name( 22, 'a.pdf' ) );
		$this->assertSame( '', swh_original_file_name( 1, 'other.pdf' ), 'Only a file the source has a grant for.' );
	}

	public function test_a_merged_source_link_offers_the_original_name_of_a_moved_reply_file(): void {
		$this->merged_pair();
		$this->comment_meta[30] = array( '_swh_reply_orignames' => array( $this->url( 'r.pdf' ) => 'Moved reply.pdf' ) );
		$this->assertSame( 'Moved reply.pdf', swh_original_file_name( 1, 'r.pdf' ) );
	}

	public function test_a_merged_source_link_never_offers_the_label_of_an_internal_note_of_the_target(): void {
		$this->merged_pair();
		$this->reply( 22, 31, array(), true );
		$this->comment_meta[31] = array(
			'_swh_reply_orignames' => array( $this->url( 'r.pdf' ) => 'Secret note name.pdf' ),
			'_is_internal_note'    => '1',
		);
		$this->assertSame( '', swh_original_file_name( 1, 'r.pdf' ), 'A client gets no label from an internal note of the target.' );
		$this->assertSame( 'Secret note name.pdf', swh_original_file_name( 1, 'r.pdf', true ), 'Staff keep it.' );
	}

	public function test_a_ticket_without_a_grant_does_not_search_the_chain(): void {
		$this->file( 'a.pdf' );
		$this->ticket( 1, 'src', array( '_swh_merged_into' => array( 22 ) ) );
		$this->ticket( 22, 'tgt', array( '_ticket_attachments' => array( $this->url( 'a.pdf' ) ) ) );
		$this->meta[22]['_swh_attachment_orignames'] = array( $this->url( 'a.pdf' ) => 'Target name.pdf' );
		$this->assertSame( '', swh_original_file_name( 1, 'a.pdf' ) );
	}

	public function test_internal_note_on_the_target_with_the_same_file_name_grants_nothing(): void {
		$this->file( 'n.pdf' );
		$this->ticket(
			1,
			'src',
			array(
				'_swh_merged_into'  => array( 22 ),
				'_swh_merged_files' => array( $this->grant( 'n.pdf' ) ),
			)
		);
		$this->ticket( 22, 'tgt' );
		$this->reply( 22, 31, array( $this->url( 'n.pdf' ) ), true );
		$this->assertSame( 404, $this->request( 1, 'n.pdf', 'src' )['status'], 'Ticket-level grant, file only in an internal note.' );
		$this->assertSame( 404, $this->request( 22, 'n.pdf', 'tgt' )['status'] );
	}

	public function test_a_grant_for_a_reply_needs_that_very_reply(): void {
		$this->file( 'r.pdf' );
		$this->ticket(
			1,
			'src',
			array(
				'_swh_merged_into'  => array( 22 ),
				'_swh_merged_files' => array( $this->grant( 'r.pdf', 30 ) ),
			)
		);
		$this->ticket( 22, 'tgt' );
		// Reply 30 is gone; another reply of the target lists the same name.
		$this->reply( 22, 99, array( $this->url( 'r.pdf' ) ) );
		$this->assertSame( 404, $this->request( 1, 'r.pdf', 'src' )['status'] );
		// Reply 30 exists but as an internal note.
		$this->reply( 22, 30, array( $this->url( 'r.pdf' ) ), true );
		$this->assertSame( 404, $this->request( 1, 'r.pdf', 'src' )['status'] );
	}

	public function test_file_deleted_and_the_name_reused_on_another_ticket_gives_404(): void {
		$this->merged_pair();
		// The file is deleted; another ticket uploads a different file under the same name.
		unlink( $this->uploads . '/swh-helpdesk/a.pdf' );
		$this->file( 'a.pdf', 'a stranger\'s file' );
		$this->ticket( 3, 'other', array( '_ticket_attachments' => array( $this->url( 'a.pdf' ) ) ) );
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'src' )['status'] );
		$this->assertSame( 200, $this->request( 3, 'a.pdf', 'other' )['status'] );
	}

	public function test_file_deleted_and_the_name_reused_on_the_target_gives_404_for_the_source_only(): void {
		$this->merged_pair();
		unlink( $this->uploads . '/swh-helpdesk/a.pdf' );
		unlink( $this->uploads . '/swh-helpdesk/r.pdf' );
		$this->file( 'a.pdf', 'new upload on the target' );
		$this->file( 'r.pdf', 'new reply file' );
		$this->reply( 22, 40, array( $this->url( 'r.pdf' ) ) );
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'src' )['status'] );
		$this->assertSame( 404, $this->request( 1, 'r.pdf', 'src' )['status'] );
		$this->assertSame( 200, $this->request( 22, 'a.pdf', 'tgt' )['status'], 'The target\'s own link works.' );
		$this->assertSame( 200, $this->request( 22, 'r.pdf', 'tgt' )['status'] );
	}

	public function test_deleting_the_moved_file_through_the_plugin_then_reusing_the_name(): void {
		$this->merged_pair();
		$GLOBALS['wpdb'] = $this->db;
		WP_Mock::userFunction( 'wp_delete_file', array( 'return' => fn( $path ) => unlink( $path ) ) );
		// The target's list drops the name, as every deletion path does, and the file goes.
		swh_delete_ticket_file( $this->url( 'a.pdf' ), array( 'ticket' => 22 ) );
		$this->db->run( "DELETE FROM wp_postmeta WHERE post_id = 22 AND meta_key = '_ticket_attachments'" );
		$this->assertFileDoesNotExist( $this->uploads . '/swh-helpdesk/a.pdf' );
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'src' )['status'], 'No file, no grant.' );
		$this->file( 'a.pdf', 'uploaded later to the target' );
		$this->db->run( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (22, ?, ?)', array( '_ticket_attachments', serialize( array( $this->url( 'a.pdf' ) ) ) ) );
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'src' )['status'] );
		$this->assertSame( 200, $this->request( 22, 'a.pdf', 'tgt' )['status'] );
	}

	public function test_deleting_the_target_ticket_with_its_files_gives_404(): void {
		$this->merged_pair();
		$this->db->run( 'DELETE FROM wp_posts WHERE ID = 22' );
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'src' )['status'] );
		$this->assertSame( 404, $this->request( 1, 'r.pdf', 'src' )['status'] );
	}

	public function test_chain_all_old_links_work_and_a_deleted_middle_ticket_breaks_them(): void {
		$this->file( 'a.pdf' );
		// A(1) into B(2), then B into C(3). C holds the file.
		$this->ticket(
			1,
			'ta',
			array(
				'_swh_merged_into'  => array( 2 ),
				'_swh_merged_files' => array( $this->grant( 'a.pdf' ) ),
			)
		);
		$this->ticket(
			2,
			'tb',
			array(
				'_swh_merged_into'  => array( 3 ),
				'_swh_merged_files' => array( $this->grant( 'a.pdf' ) ),
			)
		);
		$this->ticket( 3, 'tc', array( '_ticket_attachments' => array( $this->url( 'a.pdf' ) ) ) );
		foreach ( array( array( 1, 'ta' ), array( 2, 'tb' ), array( 3, 'tc' ) ) as list( $id, $token ) ) {
			$this->assertSame( 200, $this->request( $id, 'a.pdf', $token )['status'], "ticket $id opens a.pdf" );
		}
		$this->db->run( 'DELETE FROM wp_posts WHERE ID = 2' );
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'ta' )['status'], 'Middle ticket gone: A is refused.' );
		$this->assertSame( 200, $this->request( 3, 'a.pdf', 'tc' )['status'] );
	}

	public function test_one_missing_target_refuses_the_grant_even_when_another_target_lists_the_file(): void {
		$this->file( 'a.pdf' );
		$this->ticket(
			1,
			'ta',
			array(
				'_swh_merged_into'  => array( 2, 3 ),
				'_swh_merged_files' => array( $this->grant( 'a.pdf' ) ),
			)
		);
		$this->ticket( 3, 'tc', array( '_ticket_attachments' => array( $this->url( 'a.pdf' ) ) ) );
		// Ticket 2 does not exist.
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'ta' )['status'] );
	}

	public function test_a_loop_in_the_chain_ends(): void {
		$this->file( 'a.pdf' );
		$this->ticket(
			1,
			'ta',
			array(
				'_swh_merged_into'  => array( 2 ),
				'_swh_merged_files' => array( $this->grant( 'a.pdf' ) ),
			)
		);
		$this->ticket(
			2,
			'tb',
			array(
				'_swh_merged_into'    => array( 1 ),
				'_ticket_attachments' => array( $this->url( 'a.pdf' ) ),
			)
		);
		$this->assertSame( 200, $this->request( 1, 'a.pdf', 'ta' )['status'] );
		$this->assertSame( 404, $this->request( 1, 'zzz.pdf', 'ta' )['status'] );
	}

	public function test_a_grant_without_a_target_or_with_a_damaged_value_is_refused(): void {
		$this->file( 'a.pdf' );
		$this->ticket( 1, 'ta', array( '_swh_merged_files' => array( $this->grant( 'a.pdf' ) ) ) );
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'ta' )['status'], 'No target recorded.' );
		$this->ticket(
			2,
			'tb',
			array(
				'_swh_merged_into'  => array( 3 ),
				'_swh_merged_files' => 'garbage',
			)
		);
		$this->ticket( 3, 'tc', array( '_ticket_attachments' => array( $this->url( 'a.pdf' ) ) ) );
		$this->assertSame( 404, $this->request( 2, 'a.pdf', 'tb' )['status'] );
		$this->ticket(
			4,
			'td',
			array(
				'_swh_merged_into'  => array( 3 ),
				'_swh_merged_files' => array(
					array( 'name' => 'a.pdf' ),
					'x',
					array(
						'name' => 'a.pdf',
						'sha1' => '',
					),
				),
			)
		);
		$this->assertSame( 404, $this->request( 4, 'a.pdf', 'td' )['status'] );
	}

	/**
	 * A deleted name is not reserved: the random suffix makes a repeat of it improbable (2^-64),
	 * not impossible. The guard is probabilistic, not absolute.
	 */
	public function test_a_random_suffix_keeps_an_old_link_from_opening_a_newer_file(): void {
		$dir   = $this->uploads . '/swh-helpdesk';
		$first = swh_unique_upload_name( $dir, 'a.pdf', '.pdf' );
		$this->file( $first );
		$this->ticket( 1, 'ta', array( '_ticket_attachments' => array( $this->url( $first ) ) ) );
		$this->assertSame( 200, $this->request( 1, $first, 'ta' )['status'] );
		unlink( $dir . '/' . $first );
		$second = swh_unique_upload_name( $dir, 'a.pdf', '.pdf' );
		$this->assertNotSame( $first, $second );
		$this->file( $second );
		$this->ticket( 2, 'tb', array( '_ticket_attachments' => array( $this->url( $second ) ) ) );
		$this->assertSame( 404, $this->request( 1, $first, 'ta' )['status'], 'The old link must not open the new file.' );
		$this->assertSame( 200, $this->request( 2, $second, 'tb' )['status'] );
	}

	public function test_identical_content_uploaded_under_the_same_name_is_the_remaining_case(): void {
		// Documented limit: the grant ties to content. Byte-identical content under the same
		// name on the target gives the source client a file with content it already had.
		$this->merged_pair();
		unlink( $this->uploads . '/swh-helpdesk/a.pdf' );
		$this->file( 'a.pdf', 'a.pdf' );
		$this->assertSame( 200, $this->request( 1, 'a.pdf', 'src' )['status'] );
	}

	// --- Reply visibility: the portal's rule ------------------------------------

	/** @return array<string, array{string, int}> */
	public function reply_states(): array {
		return array(
			'approved'     => array( '1', 200 ),
			'pending'      => array( '0', 200 ),
			'trash'        => array( 'trash', 404 ),
			'spam'         => array( 'spam', 404 ),
			'post-trashed' => array( 'post-trashed', 404 ),
		);
	}

	/** @dataProvider reply_states */
	public function test_reply_file_visibility_follows_the_portal_list( string $state, int $expected ): void {
		$this->file( 'r.pdf' );
		$this->ticket( 1 );
		$this->reply( 1, 10, array( $this->url( 'r.pdf' ) ) );
		$this->trash_reply( 10, $state );
		$this->assertSame( $expected, $this->request( 1, 'r.pdf' )['status'] );
	}

	/** @dataProvider reply_states */
	public function test_merged_reply_grant_follows_the_same_rule( string $state, int $expected ): void {
		$this->merged_pair();
		$this->trash_reply( 30, $state );
		$this->assertSame( $expected, $this->request( 1, 'r.pdf', 'src' )['status'] );
	}

	public function test_staff_still_open_a_trashed_replys_file(): void {
		$this->file( 'r.pdf' );
		$this->ticket( 1 );
		$this->reply( 1, 10, array( $this->url( 'r.pdf' ) ) );
		$this->trash_reply( 10, 'trash' );
		$this->staff = true;
		$this->assertSame( 200, $this->request( 1, 'r.pdf' )['status'] );
	}

	public function test_damaged_stored_values_are_refused(): void {
		$this->file( 'own.pdf' );
		// A cut-off serialized list that still names the file.
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => 'a:2:{i:0;s:60:"https://example.com/up/swh-helpdesk/own.pdf";i:1;s:5:"ab' ) );
		$this->assertSame( 404, $this->request( 1, 'own.pdf' )['status'] );
	}

	public function test_a_database_error_refuses_instead_of_allowing(): void {
		$this->file( 'own.pdf' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( $this->url( 'own.pdf' ) ) ) );
		$this->db->fail_on = 'wp_postmeta';
		$this->assertSame( 404, $this->request( 1, 'own.pdf' )['status'] );
	}

	public function test_a_reply_list_that_is_not_a_list_grants_nothing(): void {
		$this->file( 'own.pdf' );
		$this->ticket( 1 );
		$this->reply( 1, 10, '' );
		$this->assertSame( 404, $this->request( 1, 'own.pdf' )['status'] );
	}

	// ---- Restricted technician (restrict-to-assigned) ---- //

	public function test_restricted_technician_opens_files_of_their_own_ticket_including_notes(): void {
		$this->file( 'mine.pdf' );
		$this->file( 'note.pdf' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( $this->url( 'mine.pdf' ) ) ) );
		$this->reply( 1, 10, array( $this->url( 'note.pdf' ) ), true );
		$this->staff      = true;
		$this->restricted = true;
		$this->assignees  = array( 1 => '7' );
		$this->assertSame( 200, $this->request( 1, 'mine.pdf', '' )['status'] );
		$this->assertSame( 200, $this->request( 1, 'note.pdf', '' )['status'], 'Staff may open internal-note files of a ticket that is theirs.' );
	}

	public function test_restricted_technician_cannot_use_their_own_ticket_link_for_another_tickets_file(): void {
		$this->file( 'secret-b.pdf' );
		$this->ticket( 1, 'tok' );
		$this->ticket( 2, 'tok2', array( '_ticket_attachments' => array( $this->url( 'secret-b.pdf' ) ) ) );
		$this->staff      = true;
		$this->restricted = true;
		$this->assignees  = array(
			1 => '7',
			2 => '',
		);
		$r                = $this->request( 1, 'secret-b.pdf', 'x' );
		$this->assertSame( 404, $r['status'], 'Ticket A in the link, ticket B\'s file: refused.' );
		$this->assertSame( '', $r['path'] );
		$this->assertSame( 403, $this->request( 2, 'secret-b.pdf', 'x' )['status'], 'Ticket B in the link: not theirs.' );
	}

	public function test_a_restricted_technician_still_gets_a_merged_file_whose_target_is_marked_by_retention_but_a_token_does_not(): void {
		$this->merged_pair();
		$this->db->run( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (22, '_swh_retention_retry_after', '0')" );
		$this->db->run( "INSERT INTO wp_commentmeta (comment_id, meta_key, meta_value) VALUES (30, '_swh_retention_retry_after', '0')" );
		$this->assertSame( 404, $this->request( 1, 'a.pdf', 'src' )['status'], 'A token is refused.' );
		$this->assertSame( 404, $this->request( 1, 'r.pdf', 'src' )['status'], 'A token is refused.' );
		$this->staff      = true;
		$this->restricted = true;
		$this->assignees  = array( 1 => '7' );
		$this->assertSame( 200, $this->request( 1, 'a.pdf', '' )['status'] );
		$this->assertSame( 200, $this->request( 1, 'r.pdf', '' )['status'] );
	}

	public function test_a_token_gets_404_for_a_merged_reply_file_whose_chain_ticket_is_marked(): void {
		$this->merged_pair();
		$this->assertSame( 200, $this->request( 1, 'r.pdf', 'src' )['status'], 'Unmarked: the reply file opens.' );
		$this->db->run( "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (22, '_swh_retention_retry_after', '0')" );
		$this->assertSame( 404, $this->request( 1, 'r.pdf', 'src' )['status'], 'The chain ticket is marked: a token is refused.' );
	}

	public function test_unrestricted_staff_still_open_any_file(): void {
		$this->file( 'any.pdf' );
		$this->ticket( 1, 'tok' );
		$this->ticket( 2, 'tok2', array( '_ticket_attachments' => array( $this->url( 'any.pdf' ) ) ) );
		$this->staff = true;
		$this->assertSame( 200, $this->request( 1, 'any.pdf', '' )['status'], 'Setting off: staff open every file, as before.' );
	}
}
