<?php
/**
 * Tests for bin/install-wp-tests.sh (the integration-suite installer).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;

class InstallWpTestsScriptTest extends TestCase {

	private function script_path(): string {
		return dirname( __DIR__, 2 ) . '/bin/install-wp-tests.sh';
	}

	public function test_the_core_pin_is_a_sha256_and_matches_the_locked_framework(): void {
		$script = (string) file_get_contents( $this->script_path() );

		$this->assertSame( 1, preg_match( '/^WP_CORE_SHA256="?([0-9a-f]{64})"?$/m', $script ), 'WP_CORE_SHA256 must be a 64-hex SHA-256.' );
		$this->assertSame( 1, preg_match( '/^WP_CORE_VERSION="?([0-9.]+)"?$/m', $script, $m ), 'WP_CORE_VERSION must be set.' );

		$lock = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/composer.lock' ), true );
		$this->assertIsArray( $lock );
		$locked = null;
		foreach ( array_merge( $lock['packages'] ?? array(), $lock['packages-dev'] ?? array() ) as $pkg ) {
			if ( 'wp-phpunit/wp-phpunit' === $pkg['name'] ) {
				$locked = $pkg['version'];
			}
		}
		$this->assertSame( $locked, $m[1], 'Bump WP_CORE_VERSION and WP_CORE_SHA256 with wp-phpunit/wp-phpunit.' );
	}

	public function test_the_script_refuses_a_database_name_that_is_not_a_test_name(): void {
		$cmd = sprintf(
			'DB_NAME=wordpress bash %s wordpress root x 127.0.0.1:1 2>&1',
			escapeshellarg( $this->script_path() )
		);
		exec( $cmd, $out, $code );
		$this->assertNotSame( 0, $code );
		$this->assertStringContainsString( '_test', implode( "\n", $out ) );
	}

	public function test_the_script_refuses_a_name_with_unsafe_characters(): void {
		$cmd = sprintf(
			'bash %s %s root x 127.0.0.1:1 2>&1',
			escapeshellarg( $this->script_path() ),
			escapeshellarg( 'a`b_test' )
		);
		exec( $cmd, $out, $code );
		$this->assertNotSame( 0, $code );
		$this->assertStringContainsString( 'letters, digits', implode( "\n", $out ) );
	}

	public function test_the_script_rejects_a_non_numeric_port(): void {
		foreach ( array( '127.0.0.1:abc', '[::1]:x1' ) as $host ) {
			$out = array();
			exec(
				sprintf( 'bash %s swh_x_test root x %s 2>&1', escapeshellarg( $this->script_path() ), escapeshellarg( $host ) ),
				$out,
				$code
			);
			$this->assertNotSame( 0, $code, $host );
			$this->assertStringContainsString( 'must be numeric', implode( "\n", $out ), $host );
		}
	}
}
