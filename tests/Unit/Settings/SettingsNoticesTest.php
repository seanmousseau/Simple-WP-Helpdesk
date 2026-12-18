<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Settings;

use WP_Mock;
use WP_Mock\Tools\TestCase;

/**
 * The notice after a deletion tool says only what is true (#18, review of #585): when the
 * "files may remain" warning is shown, no text may say that all files were deleted.
 */
final class SettingsNoticesTest extends TestCase {

	public function setUp(): void {
		parent::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'admin/class-settings.php';
		foreach ( array( 'esc_html', 'esc_html__', 'sanitize_key', 'sanitize_email', 'wp_unslash' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => (string) $v ) );
		}
		WP_Mock::userFunction( 'absint', array( 'return' => fn( $v ) => abs( (int) $v ) ) );
	}

	public function tearDown(): void {
		$_GET = array();
		parent::tearDown();
	}

	/** @param array<string, string> $get */
	private function notices( array $get ): string {
		$_GET = $get;
		ob_start();
		swh_render_settings_notices();
		return (string) ob_get_clean();
	}

	/** @return array<string, array{0: array<string, string>, 1: string}> */
	public function deletions(): array {
		return array(
			'reset' => array( array( 'swh_notice' => 'reset' ), 'Factory Reset Complete' ),
			'purge' => array( array( 'swh_notice' => 'purged' ), 'All tickets' ),
			'gdpr'  => array( array( 'swh_notice' => 'gdpr_done', 'swh_count' => '3', 'swh_email' => 'a@example.com' ), 'Successfully deleted 3 ticket(s)' ),
		);
	}

	/**
	 * @dataProvider deletions
	 * @param array<string, string> $get
	 */
	public function test_warning_and_success_text_never_claim_all_files_are_gone( array $get, string $lead ): void {
		$html = $this->notices( $get + array( 'swh_files_left' => '1' ) );

		$this->assertStringContainsString( 'Some files may remain', $html, 'The instructions for checking the files stay.' );
		$this->assertStringContainsString( $lead, $html );
		$this->assertStringNotContainsString( 'files purged', $html );
		$this->assertStringNotContainsString( '& files', $html );
		$this->assertStringNotContainsString( 'all associated files', $html );
	}

	/**
	 * @dataProvider deletions
	 * @param array<string, string> $get
	 */
	public function test_without_the_warning_the_full_message_stays( array $get, string $lead ): void {
		$html = $this->notices( $get );

		$this->assertStringNotContainsString( 'Some files may remain', $html );
		$this->assertStringContainsString( $lead, $html );
		$this->assertMatchesRegularExpression( '/files/', $html );
	}

	public function test_no_notice_without_a_redirect_parameter(): void {
		$this->assertSame( '', $this->notices( array() ) );
	}
}
