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
	private bool $staff = false;
	private int $token_days = 90;

	/** @var array<int, array<string, mixed>> */
	private array $meta = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'helpers', 'deprecations', 'class-ticket' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		$this->db        = new TicketTablesWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->uploads   = sys_get_temp_dir() . '/swh-fileaccess-' . getmypid();
		mkdir( $this->uploads . '/swh-helpdesk', 0755, true );
		$this->staff      = false;
		$this->token_days = 90;
		$this->meta       = array();

		$stubs = array(
			'get_post'          => function ( $id ) {
				$rows = $this->db->get_col( "SELECT post_type FROM wp_posts WHERE ID = $id" );
				return array() === $rows ? null : (object) array( 'ID' => $id, 'post_type' => $rows[0] );
			},
			'get_post_meta'     => fn( $id, $key = '', $single = false ) => $this->meta[ $id ][ $key ] ?? '',
			'current_user_can'  => fn( $cap ) => $this->staff && 'edit_posts' === $cap,
			'get_option'        => fn( $key, $fallback = false ) => 'swh_token_expiration_days' === $key ? $this->token_days : $fallback,
			'maybe_unserialize' => fn( $v ) => is_string( $v ) && preg_match( '/^a:.*\}$/s', $v ) ? @unserialize( $v ) : $v,
			'wp_get_upload_dir' => fn() => array( 'basedir' => $this->uploads, 'baseurl' => 'https://example.com/up' ),
			'trailingslashit'   => fn( $s ) => rtrim( $s, '/' ) . '/',
			'__'                => fn( $s ) => $s,
		);
		foreach ( $stubs as $name => $fn ) {
			WP_Mock::userFunction( $name, array( 'return' => $fn ) );
		}
		$ignore = ini_get( 'error_log' );
		ini_set( 'error_log', $this->uploads . '.log' );
		unset( $ignore );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		foreach ( glob( $this->uploads . '/swh-helpdesk/*' ) ?: array() as $f ) {
			unlink( $f );
		}
		@rmdir( $this->uploads . '/swh-helpdesk' );
		@rmdir( $this->uploads );
		@unlink( $this->uploads . '.log' );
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
		$this->db->run( 'INSERT INTO wp_comments (comment_ID, comment_post_ID, comment_type, comment_approved) VALUES (?, ?, ?, ?)', array( $comment, $ticket, $type, '1' ) );
		$this->db->run( 'INSERT INTO wp_commentmeta (comment_id, meta_key, meta_value) VALUES (?, ?, ?)', array( $comment, $key, is_array( $files ) ? serialize( $files ) : $files ) );
		if ( $internal ) {
			$this->db->run( 'INSERT INTO wp_commentmeta (comment_id, meta_key, meta_value) VALUES (?, ?, ?)', array( $comment, '_is_internal_note', '1' ) );
		}
	}

	private function file( string $name ): void {
		file_put_contents( $this->uploads . '/swh-helpdesk/' . $name, 'x' );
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

	public function test_expired_token_is_refused_with_403(): void {
		$this->file( 'own.pdf' );
		$this->ticket( 1, 'tok', array( '_ticket_attachments' => array( $this->url( 'own.pdf' ) ), '_ticket_token_created' => time() - 91 * 86400 ) );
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

	public function test_merged_source_link_still_opens_the_moved_files_and_not_internal_ones(): void {
		$this->file( 'a.pdf' );
		$this->file( 'r.pdf' );
		$this->file( 'n.pdf' );
		// State after merging source 1 into target 22: files live on 22; 1 keeps a list.
		$this->ticket( 1, 'src', array( '_swh_merged_files' => array( $this->url( 'a.pdf' ), $this->url( 'r.pdf' ) ) ) );
		$this->ticket( 22, 'tgt', array( '_ticket_attachments' => array( $this->url( 'a.pdf' ) ) ) );
		$this->reply( 22, 30, array( $this->url( 'r.pdf' ) ) );
		$this->reply( 22, 31, array( $this->url( 'n.pdf' ) ), true );
		$this->assertSame( 200, $this->request( 1, 'a.pdf', 'src' )['status'] );
		$this->assertSame( 200, $this->request( 1, 'r.pdf', 'src' )['status'] );
		$this->assertSame( 404, $this->request( 1, 'n.pdf', 'src' )['status'] );
		// The target's client opens the moved files, but not the internal one.
		$this->assertSame( 200, $this->request( 22, 'r.pdf', 'tgt' )['status'] );
		$this->assertSame( 404, $this->request( 22, 'n.pdf', 'tgt' )['status'] );
	}

	public function test_chained_merge_every_old_link_keeps_working(): void {
		$this->file( 'a.pdf' );
		$this->file( 'b.pdf' );
		// A(1) into B(2), then B into C(3).
		$this->ticket( 1, 'ta', array( '_swh_merged_files' => array( $this->url( 'a.pdf' ) ) ) );
		$this->ticket( 2, 'tb', array( '_swh_merged_files' => array( $this->url( 'a.pdf' ), $this->url( 'b.pdf' ) ) ) );
		$this->ticket( 3, 'tc', array( '_ticket_attachments' => array( $this->url( 'a.pdf' ), $this->url( 'b.pdf' ) ) ) );
		foreach ( array( array( 1, 'ta' ), array( 2, 'tb' ), array( 3, 'tc' ) ) as list( $id, $token ) ) {
			$this->assertSame( 200, $this->request( $id, 'a.pdf', $token )['status'], "ticket $id opens a.pdf" );
		}
		$this->assertSame( 404, $this->request( 1, 'b.pdf', 'ta' )['status'], 'A never had b.pdf.' );
	}

	public function test_deleted_target_leaves_the_source_link_with_a_plain_404(): void {
		// The target (and with it the files) is gone; the source only lists names.
		$this->ticket( 1, 'ta', array( '_swh_merged_files' => array( $this->url( 'gone.pdf' ) ) ) );
		$this->assertSame( 404, $this->request( 1, 'gone.pdf', 'ta' )['status'] );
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
}
