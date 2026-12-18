<?php
/**
 * Stored names of new uploads (#619, v4.2.2).
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_Mock;

final class UploadNamingTest extends TestCase {

	private string $dir;

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'includes/class-ticket.php';
		$this->dir = sys_get_temp_dir() . '/swh-upname-' . getmypid();
		mkdir( $this->dir . '/swh-helpdesk', 0755, true );
		$dir = $this->dir;
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => $fallback ) );
		WP_Mock::userFunction(
			'wp_get_upload_dir',
			array(
				'return' => fn() => array(
					'basedir' => $dir,
					'baseurl' => 'https://example.com/up',
				),
			)
		);
		WP_Mock::userFunction( 'wp_mkdir_p', array( 'return' => true ) );
		WP_Mock::userFunction( 'trailingslashit', array( 'return' => fn( $s ) => rtrim( (string) $s, '/' ) . '/' ) );
		WP_Mock::userFunction( 'add_filter', array( 'return' => true ) );
		WP_Mock::userFunction( 'remove_filter', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_unique_filename', array( 'return' => fn( $d, $n ) => 'fallback-' . $n ) );
		// Stand-in for wp_handle_upload(): runs the callback the way core does and stores the file.
		WP_Mock::userFunction(
			'wp_handle_upload',
			array(
				'return' => function ( $file, $overrides ) use ( $dir ) {
					$ext  = '.' . pathinfo( (string) $file['name'], PATHINFO_EXTENSION );
					$name = ( $overrides['unique_filename_callback'] )( $dir . '/swh-helpdesk', $file['name'], $ext );
					file_put_contents( $dir . '/swh-helpdesk/' . $name, 'x' );
					return array(
						'url'  => 'https://example.com/up/swh-helpdesk/' . $name,
						'file' => $dir . '/swh-helpdesk/' . $name,
					);
				},
			)
		);
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
		foreach ( array_diff( scandir( $this->dir . '/swh-helpdesk' ) ?: array(), array( '.', '..' ) ) as $f ) {
			unlink( $this->dir . '/swh-helpdesk/' . $f );
		}
		@rmdir( $this->dir . '/swh-helpdesk' );
		@rmdir( $this->dir );
	}

	/** @return array<string, array<int, mixed>> */
	private function files( string ...$names ): array {
		return array(
			'name'     => $names,
			'type'     => array_fill( 0, count( $names ), 'application/pdf' ),
			'tmp_name' => array_fill( 0, count( $names ), '/tmp/phpX' ),
			'error'    => array_fill( 0, count( $names ), 0 ),
			'size'     => array_fill( 0, count( $names ), 100 ),
		);
	}

	public function test_an_uploaded_file_gets_a_random_suffix(): void {
		$names = null;
		$urls  = swh_handle_multiple_uploads( $this->files( 'invoice.pdf' ), $names );
		$this->assertCount( 1, $urls );
		$this->assertMatchesRegularExpression( '/^invoice-[0-9a-f]{16}\.pdf$/', basename( $urls[0] ) );
	}

	public function test_two_uploads_with_the_same_name_get_different_names(): void {
		$names = null;
		$urls  = swh_handle_multiple_uploads( $this->files( 'invoice.pdf', 'invoice.pdf' ), $names );
		$this->assertCount( 2, $urls );
		$this->assertNotSame( $urls[0], $urls[1] );
	}

	public function test_the_original_name_is_kept_for_display(): void {
		$names = null;
		$urls  = swh_handle_multiple_uploads( $this->files( 'My Invoice.pdf' ), $names );
		$this->assertIsArray( $names );
		$this->assertSame( 'My Invoice.pdf', $names[ $urls[0] ] );
	}

	public function test_a_long_name_stays_within_255_bytes(): void {
		$name = swh_unique_upload_name( $this->dir . '/swh-helpdesk', str_repeat( 'a', 250 ) . '.pdf', '.pdf' );
		$this->assertLessThanOrEqual( 255, strlen( $name ) );
		$this->assertMatchesRegularExpression( '/^a+-[0-9a-f]{16}\.pdf$/', $name );
	}

	public function test_a_long_multibyte_stem_is_cut_on_a_character_boundary(): void {
		$name = swh_unique_upload_name( $this->dir . '/swh-helpdesk', str_repeat( 'é', 200 ) . '.pdf', '.pdf' );
		$this->assertLessThanOrEqual( 255, strlen( $name ) );
		$this->assertTrue( mb_check_encoding( $name, 'UTF-8' ) );
	}

	/** @return array<string, array{string}> */
	public function multibyte_chars(): array {
		return array(
			'2-byte' => array( 'é' ),
			'3-byte' => array( '€' ),
			'4-byte' => array( '😀' ),
		);
	}

	/** @dataProvider multibyte_chars */
	public function test_the_fallback_cut_never_splits_a_character( string $char ): void {
		$text = 'a' . $char . 'b' . $char . $char;
		for ( $n = 0; $n <= strlen( $text ) + 1; $n++ ) {
			foreach ( array( 'swh_utf8_cut_bytes', 'swh_utf8_cut' ) as $fn ) {
				$cut = $fn( $text, $n );
				$this->assertTrue( mb_check_encoding( $cut, 'UTF-8' ), "$fn at $n" );
				$this->assertLessThanOrEqual( $n, strlen( $cut ) );
				$this->assertTrue( str_starts_with( $text, $cut ) );
			}
			$this->assertSame( mb_strcut( $text, 0, $n, 'UTF-8' ), swh_utf8_cut_bytes( $text, $n ), "same as mb_strcut at $n" );
		}
	}

	public function test_proxy_attachments_return_proxy_urls_and_a_label_map(): void {
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => 'tok' ) );
		WP_Mock::userFunction( 'site_url', array( 'return' => 'https://example.com/' ) );
		WP_Mock::userFunction( 'add_query_arg', array( 'return' => fn( $args, $url ) => $url . '?' . http_build_query( $args ) ) );
		$a = 'https://example.com/up/swh-helpdesk/a-0123456789abcdef.pdf';
		$b = 'https://example.com/up/swh-helpdesk/b-0123456789abcdef.pdf';
		list( $urls, $labels ) = swh_proxy_attachments( array( $a, $b ), 5, array( $a => 'Invoice.pdf' ) );
		$this->assertCount( 2, $urls );
		$this->assertStringContainsString( 'swh_file=a-0123456789abcdef.pdf', $urls[0] );
		$this->assertSame( array( $urls[0] => 'Invoice.pdf' ), $labels, 'A URL with no map entry has no label.' );
	}

	public function test_an_existing_name_is_never_returned_and_the_fallback_ends_the_loop(): void {
		$dir = $this->dir . '/swh-helpdesk';
		$a   = swh_unique_upload_name( $dir, 'a.pdf', '.pdf' );
		file_put_contents( $dir . '/' . $a, 'x' );
		$b = swh_unique_upload_name( $dir, 'a.pdf', '.pdf' );
		$this->assertNotSame( $a, $b );
	}
}
