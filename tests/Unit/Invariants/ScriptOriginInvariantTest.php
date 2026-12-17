<?php
/**
 * Invariant: scripts and styles come from the plugin, not from another server.
 *
 * A file on someone else's server runs in the browser of every admin or client
 * and can change without a plugin release. CAPTCHA widgets are the exception,
 * because their providers do not allow self-hosting.
 *
 * @see docs/internal/dependencies.md
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Unit\Invariants;

class ScriptOriginInvariantTest extends SourceScanTestCase {

	/** Finds an absolute URL to a script or style anywhere in the code, also when the call spans lines. */
	private const REMOTE_ASSET = '#[\'"](?:https?:)?//[^\'"\s]+\.(?:js|css|mjs)(?:[?\#][^\'"]*)?[\'"]#i';

	private const CAPTCHA = '#//(?:www\.google\.com/recaptcha|challenges\.cloudflare\.com/turnstile)/#';

	public function test_only_captcha_scripts_load_from_another_server(): void {
		$remote = array();
		foreach ( $this->grep_plugin_source( self::REMOTE_ASSET ) as $location ) {
			list( $file, $line ) = explode( ':', $location );
			$code                = (string) file( $this->plugin_root() . '/' . $file )[ (int) $line - 1 ];
			if ( 1 !== preg_match( self::CAPTCHA, $code ) ) {
				$remote[] = $location;
			}
		}
		$this->assertSame( array(), $remote, 'Ship the file with the plugin instead (assets/vendor/).' );
	}

	/** Without this, a broken pattern would make the test above pass on anything. */
	public function test_the_scan_still_finds_the_captcha_scripts(): void {
		$this->assertCount( 3, $this->grep_plugin_source( self::REMOTE_ASSET ) );
	}
}
