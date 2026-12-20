<?php
/**
 * The API reference page ships Redoc without any third-party request.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;

final class ApiReferencePageTest extends TestCase {

	private const PLUGIN_BUNDLE = 'simple-wp-helpdesk/assets/vendor/redoc/redoc.standalone.js';
	private const DOCS_BUNDLE   = 'docs/assets/redoc.standalone.js';

	private static function root(): string {
		return dirname( __DIR__, 3 ) . '/';
	}

	public function testVendoredRedocBundleHasNoThirdPartyUrls(): void {
		foreach ( array( self::PLUGIN_BUNDLE, self::DOCS_BUNDLE ) as $path ) {
			$source = (string) file_get_contents( self::root() . $path );
			foreach ( array( 'cdn.redoc.ly', 'fonts.googleapis.com', 'fonts.gstatic.com' ) as $host ) {
				$this->assertStringNotContainsString( $host, $source, "$path still requests $host" );
			}
		}
		$this->assertSame(
			hash_file( 'sha256', self::root() . self::PLUGIN_BUNDLE ),
			hash_file( 'sha256', self::root() . self::DOCS_BUNDLE ),
			'The Pages copy of the bundle must match the plugin copy.'
		);
	}

	public function testSha256MatchesDependenciesDoc(): void {
		$doc = (string) file_get_contents( self::root() . 'docs/internal/dependencies.md' );
		$this->assertSame( 1, preg_match( '/`redoc`.*?\*\*SHA256[^`]*`([0-9a-f]{64})`/', $doc, $m ), 'No Redoc SHA256 in dependencies.md' );
		$this->assertSame( $m[1], hash_file( 'sha256', self::root() . self::PLUGIN_BUNDLE ) );
	}

	public function testRedocThemeUsesSystemFontStacks(): void {
		$source = (string) file_get_contents( self::root() . 'simple-wp-helpdesk/src/Admin/ApiReferencePage.php' );
		$sans   = '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif';
		$this->assertStringContainsString( "fontFamily: '" . $sans . "'", $source );
		$this->assertStringContainsString( "headings: { fontFamily: '" . $sans . "' }", $source );
		$this->assertStringContainsString( "code: { fontFamily: 'ui-monospace, SFMono-Regular, Menlo, monospace' }", $source );
	}
}
