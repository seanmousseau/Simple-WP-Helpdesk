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
		foreach ( array( 'esc_html', 'esc_html__', 'sanitize_key', 'sanitize_email', 'sanitize_text_field', 'wp_unslash' ) as $fn ) {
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
			'gdpr'  => array(
				array(
					'swh_notice' => 'gdpr_done',
					'swh_count'  => '3',
					'swh_email'  => 'a@example.com',
				),
				'Successfully deleted 3 ticket(s)',
			),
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

	public function test_reset_incomplete_says_the_tickets_are_gone_and_the_settings_may_be(): void {
		$html = $this->notices( array( 'swh_notice' => 'reset_incomplete' ) );

		$this->assertStringContainsString( 'All tickets were deleted', $html );
		$this->assertStringContainsString( 'Run Factory Reset again', $html );
		$this->assertStringNotContainsString( 'settings were not changed', $html );
		$this->assertStringNotContainsString( 'Some files may remain', $html );
		$this->assertStringContainsString( 'role="alert"', $html );
	}

	public function test_reset_incomplete_keeps_the_files_warning(): void {
		$html = $this->notices(
			array(
				'swh_notice'     => 'reset_incomplete',
				'swh_files_left' => '1',
			)
		);

		$this->assertStringContainsString( 'Some files may remain', $html );
		$this->assertStringContainsString( 'Run Factory Reset again', $html );
	}

	public function test_no_notice_without_a_redirect_parameter(): void {
		$this->assertSame( '', $this->notices( array() ) );
	}

	/** @return array<string, array{0: int, 1: int, 2: bool}> */
	public function sla_orders(): array {
		return array(
			'warn earlier' => array( 4, 8, false ),
			'warn later'   => array( 8, 4, true ),
			'equal'        => array( 4, 4, true ),
			'warn off'     => array( 0, 4, false ),
			'breach off'   => array( 4, 0, false ),
		);
	}

	/** @dataProvider sla_orders */
	public function test_sla_order_notice_shows_only_when_warn_is_not_earlier_than_breach( int $warn, int $breach, bool $shown ): void {
		ob_start();
		swh_render_sla_order_notice( $warn, $breach );
		$html = (string) ob_get_clean();

		if ( $shown ) {
			$this->assertStringContainsString( 'swh-sla-order-notice', $html );
			$this->assertStringContainsString( 'role="status"', $html );
		} else {
			$this->assertSame( '', $html );
		}
	}

	public function test_statuses_that_normalize_alike_are_refused_on_save(): void {
		$this->assertSame( array( 'In Progress', 'in_progress' ), swh_find_label_collision( 'Open, In Progress, in_progress, Closed' ) );
		$this->assertSame( array( 'In Progress', 'IN-PROGRESS' ), swh_find_label_collision( 'In Progress,IN-PROGRESS' ) );
		$this->assertNull( swh_find_label_collision( 'Open, In Progress, Resolved, Closed' ) );
		$this->assertNull( swh_find_label_collision( 'Open,, ,Closed' ), 'Empty entries do not collide.' );

		$html = $this->notices(
			array(
				'swh_notice'     => 'label_collision',
				'swh_label_list' => 'statuses',
				'swh_label_a'    => rawurlencode( 'In Progress' ),
				'swh_label_b'    => 'in_progress',
			)
		);
		$this->assertStringContainsString( 'The statuses were not saved', $html );
		$this->assertStringContainsString( '"In Progress" and "in_progress"', $html );
		$this->assertStringContainsString( 'role="alert"', $html );
	}

	public function test_priorities_that_normalize_alike_are_refused_on_save(): void {
		$this->assertSame( array( 'High', 'high' ), swh_find_label_collision( 'Low, High, high' ) );

		$html = $this->notices(
			array(
				'swh_notice'     => 'label_collision',
				'swh_label_list' => 'priorities',
				'swh_label_a'    => 'High',
				'swh_label_b'    => 'high',
			)
		);
		$this->assertStringContainsString( 'The priorities were not saved', $html );
	}
}
