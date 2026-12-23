<?php
/**
 * Parsing of base64 attachments in the inbound-email JSON body (#383, v4.3.0).
 *
 * Postmark field names (From, Subject, TextBody, Attachments[].Name|ContentType|Content) checked on
 * 2026-12-22 against https://postmarkapp.com/developer/webhooks/inbound-webhook
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Email;

use PHPUnit\Framework\TestCase;
use WP_Mock;

final class InboundAttachmentsParseTest extends TestCase {

	private string $dir;

	/** Number of wp_tempnam() calls. */
	private int $tempnams = 0;

	/** @var array<int, string> Call number => 'throw' or 'fail'. */
	private array $tempnam_faults = array();

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-email.php';
		require_once SWH_PLUGIN_DIR . 'includes/insert-helpdesk-reply.php';
		$this->tempnams       = 0;
		$this->tempnam_faults = array();
		$this->dir            = sys_get_temp_dir() . '/' . uniqid( 'swh-inbound-', true );
		mkdir( $this->dir );
		$options = array(
			'swh_max_upload_count' => 5,
			'swh_max_upload_size'  => 1,
			'swh_inbound_secret'   => 's3cret',
		);
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => $options[ $key ] ?? $fallback ) );
		WP_Mock::userFunction( 'sanitize_text_field', array( 'return' => fn( $s ) => trim( (string) $s ) ) );
		WP_Mock::userFunction(
			'wp_tempnam',
			array(
				'return' => function () {
					$fault = $this->tempnam_faults[ ++$this->tempnams ] ?? '';
					if ( 'throw' === $fault ) {
						throw new \RuntimeException( 'boom' );
					}
					return 'fail' === $fault ? '' : (string) tempnam( $this->dir, 'a' );
				},
			)
		);
		WP_Mock::userFunction( 'wp_delete_file', array( 'return' => fn( $path ) => unlink( $path ) ) );
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		foreach ( $this->temp_files() as $f ) {
			unlink( $f );
		}
		rmdir( $this->dir );
	}

	/** @return string[] */
	private function temp_files(): array {
		return glob( $this->dir . '/*' ) ?: array();
	}

	/** @return array{filename: string, content_type: string, content: string} */
	private function item( string $name, string $bytes = 'data' ): array {
		return array(
			'filename'     => $name,
			'content_type' => 'text/plain',
			'content'      => base64_encode( $bytes ),
		);
	}

	public function test_our_format_decodes_each_file_to_a_temp_file(): void {
		$binary = random_bytes( 1000 );
		$pdf    = $this->item( 'b.pdf', 'second' );
		// MIME-style line breaks are part of ordinary base64.
		$pdf['content'] = chunk_split( $pdf['content'], 4, "\r\n" );
		$result         = swh_inbound_parse_attachments( array( 'attachments' => array( $this->item( 'a.bin', $binary ), $pdf ) ) );
		$this->assertSame( array(), $result['refused'] );
		$this->assertCount( 2, $result['files'] );
		$this->assertSame( 'a.bin', $result['files'][0]['name'] );
		$this->assertSame( 'text/plain', $result['files'][0]['type'] );
		$this->assertSame( 0, $result['files'][0]['error'] );
		$this->assertSame( 1000, $result['files'][0]['size'] );
		$this->assertSame( $binary, file_get_contents( $result['files'][0]['tmp_name'] ) );
		$this->assertSame( 6, $result['files'][1]['size'] );
		$this->assertSame( 'second', file_get_contents( $result['files'][1]['tmp_name'] ) );
	}

	public function test_postmark_names_are_read_when_ours_are_absent(): void {
		$result = swh_inbound_parse_attachments(
			array(
				'Attachments' => array(
					array(
						'Name'        => 'p.txt',
						'ContentType' => 'text/plain',
						'Content'     => base64_encode( 'postmark' ),
					),
				),
			)
		);
		$this->assertSame( 'p.txt', $result['files'][0]['name'] );
		$this->assertSame( 'text/plain', $result['files'][0]['type'] );
		$this->assertSame( 'postmark', file_get_contents( $result['files'][0]['tmp_name'] ) );
	}

	public function test_ours_win_when_both_are_present(): void {
		$result = swh_inbound_parse_attachments(
			array(
				'attachments' => array( $this->item( 'ours.txt' ) ),
				'Attachments' => array(
					array(
						'Name'    => 'theirs.txt',
						'Content' => base64_encode( 'x' ),
					),
				),
			)
		);
		$this->assertSame( array( 'ours.txt' ), array_column( $result['files'], 'name' ) );

		$comment = $this->post_to_handler(
			array(
				'subject'    => 'Re: [TKT-1]',
				'Subject'    => 'no tag',
				'sender'     => 'client@example.com',
				'From'       => 'other@example.com',
				'body-plain' => 'ours',
				'TextBody'   => 'theirs',
			)
		);
		$this->assertSame( 'ours', $comment['comment_content'] );
		$this->assertSame( 'client@example.com', $comment['comment_author_email'] );
	}

	public function test_postmark_from_subject_textbody_are_read(): void {
		$comment = $this->post_to_handler(
			array(
				'Subject'  => 'Re: [TKT-1]',
				'From'     => 'client@example.com',
				'TextBody' => 'from postmark',
			)
		);
		$this->assertSame( 'from postmark', $comment['comment_content'] );
		$this->assertSame( 'client@example.com', $comment['comment_author_email'] );
	}

	/**
	 * Runs the handler up to the reply insert and returns what it would have stored.
	 *
	 * @param array<string, string> $params
	 * @return array<string, mixed>
	 */
	private function post_to_handler( array $params ): array {
		$inserted = array();
		WP_Mock::userFunction( 'wp_convert_hr_to_bytes', array( 'return' => 0 ) );
		WP_Mock::userFunction( 'sanitize_email', array( 'return' => fn( $s ) => $s ) );
		WP_Mock::userFunction( 'get_posts', array( 'return' => array( (object) array( 'ID' => 7 ) ) ) );
		$ticket = new \WP_Post(
			array(
				'ID'        => 7,
				'post_type' => 'helpdesk_ticket',
			)
		);
		WP_Mock::userFunction( 'get_post', array( 'return' => $ticket ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => 'client@example.com' ) );
		WP_Mock::userFunction( 'wp_kses_post', array( 'return' => fn( $s ) => $s ) );
		WP_Mock::userFunction( 'wp_slash', array( 'return' => fn( $s ) => $s ) );
		WP_Mock::userFunction( 'remove_filter', array( 'return' => true ) );
		WP_Mock::userFunction( 'rest_ensure_response', array( 'return' => fn( $r ) => $r ) );
		WP_Mock::userFunction(
			'wp_insert_comment',
			array(
				'return' => function ( $data ) use ( &$inserted ) {
					$inserted = $data;
					return false;
				},
			)
		);
		$request = new class( $params ) {
			/** @param array<string, string> $params */
			public function __construct( private array $params ) {}
			public function get_header( string $name ): string {
				return 'Bearer s3cret';
			}
			/** @return array<string, string> */
			public function get_params(): array {
				return $this->params;
			}
		};
		$response = swh_handle_inbound_email( $request );
		$this->assertSame( 'comment_insert_failed', $response['error'] );
		return $inserted;
	}

	/** @return array<string, array{mixed}> */
	public function bad_content(): array {
		return array(
			'not base64'      => array( 'not*base64!' ),
			'whitespace only' => array( " \r\n\t " ),
			'empty'           => array( '' ),
			'padding only'    => array( '====' ),
		);
	}

	/** @dataProvider bad_content */
	public function test_invalid_base64_is_refused_as_decode( string $content ): void {
		$item            = $this->item( 'bad.txt' );
		$item['content'] = $content;
		$result          = swh_inbound_parse_attachments( array( 'attachments' => array( $item ) ) );
		$this->assertSame( array(), $result['files'] );
		$this->assertSame( array( array( 'name' => 'bad.txt', 'reason' => 'decode' ) ), $result['refused'] );
		$this->assertSame( array(), $this->temp_files() );
	}

	public function test_size_is_measured_on_decoded_bytes(): void {
		$over   = $this->item( 'over.bin', str_repeat( 'a', 1048576 + 1 ) );
		$result = swh_inbound_parse_attachments( array( 'attachments' => array( $over ) ) );
		$this->assertSame( array( array( 'name' => 'over.bin', 'reason' => 'size' ) ), $result['refused'] );
		$this->assertSame( 0, $this->tempnams );

		// At the limit: the encoded string, with its line breaks and padding, is far longer.
		$exact            = $this->item( 'exact.bin', str_repeat( 'a', 1048576 ) );
		$exact['content'] = chunk_split( $exact['content'] );
		$result           = swh_inbound_parse_attachments( array( 'attachments' => array( $exact ) ) );
		$this->assertSame( array(), $result['refused'] );
		$this->assertSame( 1048576, $result['files'][0]['size'] );
	}

	public function test_files_over_the_count_limit_are_refused_as_count(): void {
		$items = array();
		for ( $i = 1; $i <= 7; $i++ ) {
			$items[] = $this->item( "f$i.txt" );
		}
		// Never decoded, so bad base64 past the limit is still a count refusal.
		$items[6]['content'] = '***';
		$result              = swh_inbound_parse_attachments( array( 'attachments' => $items ) );
		$this->assertCount( 5, $result['files'] );
		$this->assertSame(
			array(
				array( 'name' => 'f6.txt', 'reason' => 'count' ),
				array( 'name' => 'f7.txt', 'reason' => 'count' ),
			),
			$result['refused']
		);
		$this->assertCount( 5, $this->temp_files() );
	}

	public function test_a_non_array_attachments_value_is_ignored(): void {
		$none = array(
			'files'   => array(),
			'refused' => array(),
		);
		$this->assertSame( $none, swh_inbound_parse_attachments( array() ) );
		$this->assertSame( $none, swh_inbound_parse_attachments( array( 'attachments' => 'jam.jpg' ) ) );
		$this->assertSame( $none, swh_inbound_parse_attachments( array( 'Attachments' => 3 ) ) );
	}

	public function test_items_without_content_or_name_are_refused_as_decode(): void {
		$result = swh_inbound_parse_attachments(
			array(
				'attachments' => array(
					array( 'filename' => 'no-content.txt' ),
					array( 'content' => base64_encode( 'x' ) ),
					'not an item',
					array(
						'filename' => array( 'x' ),
						'content'  => array( 'x' ),
					),
				),
			)
		);
		$this->assertSame( array(), $result['files'] );
		$this->assertSame( array( 'decode', 'decode', 'decode', 'decode' ), array_column( $result['refused'], 'reason' ) );
		$this->assertSame( array( 'no-content.txt', '', '', '' ), array_column( $result['refused'], 'name' ) );
		$this->assertSame( array(), $this->temp_files() );
	}

	public function test_temp_files_are_removed_when_parsing_fails_midway(): void {
		$this->tempnam_faults = array( 2 => 'throw' );
		try {
			swh_inbound_parse_attachments( array( 'attachments' => array( $this->item( 'a.txt' ), $this->item( 'b.txt' ) ) ) );
			$this->fail( 'The failure was swallowed.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 'boom', $e->getMessage() );
		}
		$this->assertSame( array(), $this->temp_files() );
	}

	public function test_a_file_that_cannot_be_written_is_refused_and_the_rest_are_kept(): void {
		$this->tempnam_faults = array( 1 => 'fail' );
		$result               = swh_inbound_parse_attachments( array( 'attachments' => array( $this->item( 'a.txt' ), $this->item( 'b.txt' ) ) ) );
		$this->assertSame( array( array( 'name' => 'a.txt', 'reason' => 'save' ) ), $result['refused'] );
		$this->assertSame( array( 'b.txt' ), array_column( $result['files'], 'name' ) );
		$this->assertCount( 1, $this->temp_files() );
	}
}
