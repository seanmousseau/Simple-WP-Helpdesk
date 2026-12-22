<?php
/**
 * The one store path shared by uploads and sideloads (#383, v4.3.0).
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_Mock;

final class StoreFilesTest extends TestCase {

	/** @var array<int, array{handler: string, file: array<string, mixed>, overrides: array<string, mixed>}> */
	private array $calls = array();

	private string $dir;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		$this->calls = array();
		$this->dir   = sys_get_temp_dir() . '/swh-store-' . getmypid();
		mkdir( $this->dir . '/swh-helpdesk', 0755, true );
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => array( 'swh_max_upload_count' => 3, 'swh_max_upload_size' => 1 )[ $key ] ?? $fallback ) );
		WP_Mock::userFunction( 'wp_get_upload_dir', array( 'return' => array( 'basedir' => $this->dir, 'baseurl' => 'https://example.com/up' ) ) );
		WP_Mock::userFunction( 'wp_mkdir_p', array( 'return' => true ) );
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $s ) => rtrim( (string) $s, '/' ) . '/' ) );
		WP_Mock::userFunction( 'add_filter', array( 'return' => true ) );
		WP_Mock::userFunction( 'remove_filter', array( 'return' => true ) );
		foreach ( array( 'wp_handle_upload', 'wp_handle_sideload' ) as $handler ) {
			WP_Mock::userFunction(
				$handler,
				array(
					'return' => function ( $file, $overrides ) use ( $handler ) {
						$this->calls[] = array(
							'handler'   => $handler,
							'file'      => $file,
							'overrides' => $overrides,
						);
						return str_ends_with( $file['name'], '.php' )
							? array( 'error' => 'Sorry, you are not allowed to upload this file type.' )
							: array( 'url' => 'https://example.com/up/swh-helpdesk/' . $file['name'] );
					},
				)
			);
		}
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		foreach ( array_diff( scandir( $this->dir . '/swh-helpdesk' ) ?: array(), array( '.', '..' ) ) as $f ) {
			unlink( $this->dir . '/swh-helpdesk/' . $f );
		}
		rmdir( $this->dir . '/swh-helpdesk' );
		rmdir( $this->dir );
	}

	/** @return array{name: string, type: string, tmp_name: string, error: int, size: int} */
	private function file( string $name, int $size = 100 ): array {
		return array(
			'name'     => $name,
			'type'     => 'application/pdf',
			'tmp_name' => '/tmp/phpX',
			'error'    => 0,
			'size'     => $size,
		);
	}

	/** @return array<string, array{string, string}> */
	public function modes(): array {
		return array(
			'upload'   => array( 'upload', 'wp_handle_upload' ),
			'sideload' => array( 'sideload', 'wp_handle_sideload' ),
		);
	}

	public function test_sideload_mode_uses_wp_handle_sideload_with_the_same_overrides(): void {
		$names    = null;
		$rejected = null;
		$urls     = swh_store_files( array( $this->file( 'a.pdf' ) ), 'sideload', $names, $rejected );
		$this->assertSame( array( 'https://example.com/up/swh-helpdesk/a.pdf' ), $urls );
		$this->assertSame( array( $urls[0] => 'a.pdf' ), $names );
		$this->assertCount( 1, $this->calls );
		$this->assertSame( 'wp_handle_sideload', $this->calls[0]['handler'] );
		$this->assertSame(
			array(
				'test_form'                => false,
				'mimes'                    => swh_allowed_upload_mimes(),
				'unique_filename_callback' => 'swh_unique_upload_name',
			),
			$this->calls[0]['overrides']
		);
	}

	/** @dataProvider modes */
	public function test_size_count_and_type_refusals_match_upload_mode( string $mode, string $handler ): void {
		$names    = null;
		$rejected = null;
		$files    = array(
			$this->file( 'big.pdf', 1048577 ),
			$this->file( 'bad.php' ),
			$this->file( 'ok.pdf' ),
			$this->file( 'extra.pdf' ),
		);
		$urls     = swh_store_files( $files, $mode, $names, $rejected );
		$this->assertSame( array( 'https://example.com/up/swh-helpdesk/ok.pdf' ), $urls );
		$this->assertSame(
			array(
				'size'  => 1,
				'count' => 1,
				'other' => 1,
			),
			$rejected
		);
		$this->assertSame( array( $handler, $handler ), array_column( $this->calls, 'handler' ) );
	}

	public function test_allowed_upload_mimes_match_the_4_2_3_list(): void {
		$this->assertSame(
			array(
				'jpg|jpeg|jpe' => 'image/jpeg',
				'gif'          => 'image/gif',
				'png'          => 'image/png',
				'pdf'          => 'application/pdf',
				'doc'          => 'application/msword',
				'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'txt'          => 'text/plain',
			),
			swh_allowed_upload_mimes()
		);
	}
}
