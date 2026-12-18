<?php
/**
 * The version in tests/bootstrap.php is a copy; it must not drift from the plugin.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class VersionConstantsTest extends TestCase {

	private const PLUGIN_FILE = __DIR__ . '/../../simple-wp-helpdesk/simple-wp-helpdesk.php';

	public function test_bootstrap_version_matches_plugin_header(): void {
		$source = (string) file_get_contents( self::PLUGIN_FILE );
		$this->assertSame( 1, preg_match( '/^\s*\*\s*Version:\s*(\S+)/m', $source, $header ) );
		$this->assertSame( $header[1], SWH_VERSION, 'tests/bootstrap.php SWH_VERSION differs from the plugin header Version.' );
	}

	public function test_bootstrap_version_matches_plugin_constant(): void {
		$source = (string) file_get_contents( self::PLUGIN_FILE );
		$this->assertSame( 1, preg_match( "/define\(\s*'SWH_VERSION',\s*'([^']+)'/", $source, $constant ) );
		$this->assertSame( $constant[1], SWH_VERSION, 'tests/bootstrap.php SWH_VERSION differs from the plugin SWH_VERSION constant.' );
	}
}
