<?php
/**
 * Unit tests for swh_filter_known_script_deps().
 *
 * @package Simple_WP_Helpdesk
 */

use WP_Mock\Tools\TestCase;

/**
 * Tests for the script dependency filter.
 */
class ScriptDepsTest extends TestCase {

	public function setUp(): void {
		parent::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
	}

	/** Empty and non-string handles are dropped and the result is a list. */
	public function test_empty_and_non_string_handles_are_dropped(): void {
		WP_Mock::userFunction( 'wp_script_is' )->andReturn( true );

		$this->assertSame(
			array( 'a', 'b' ),
			swh_filter_known_script_deps( array( 'a', '', 7, 'b' ) )
		);
	}

	/** Unregistered handles are dropped and the keys are renumbered. */
	public function test_unregistered_handles_are_dropped(): void {
		WP_Mock::userFunction( 'wp_script_is' )->andReturnUsing(
			static fn( string $handle ): bool => 'b' === $handle
		);

		$this->assertSame( array( 'b' ), swh_filter_known_script_deps( array( 'a', 'b' ) ) );
	}
}
