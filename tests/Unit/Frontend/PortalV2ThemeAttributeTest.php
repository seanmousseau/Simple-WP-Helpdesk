<?php
/**
 * The portal v2 ticket view wrapper must carry the Light/Dark theme setting.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\ReplyPathHarness;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/ReplyPathHarness.php';

final class PortalV2ThemeAttributeTest extends TestCase {
	use ReplyPathHarness;

	private const TICKET = 42;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->load_reply_path_files();
		require_once SWH_PLUGIN_DIR . 'frontend/class-portal.php';
		$this->fake_wordpress(
			array(
				self::TICKET => array(
					'_ticket_token'    => 'tok',
					'_ticket_url'      => 'https://example.com/portal/',
					'_ticket_status'   => 'Open',
					'_ticket_priority' => 'Medium',
					'_ticket_email'    => 'client@example.com',
					'_ticket_name'     => 'Cleo',
					'_swh_version'     => 5,
				),
			)
		);
		foreach ( array( 'esc_html', 'esc_attr', 'esc_url' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ) ) );
		}
		foreach ( array( 'wp_enqueue_style', 'wp_enqueue_script', 'wp_nonce_field' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => null ) );
		}
		WP_Mock::userFunction( 'wp_create_nonce', array( 'return' => 'n' ) );
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
		$_GET                   = array( 'swh_ticket' => (string) self::TICKET, 'token' => 'tok' );
		$_POST                  = array();
		$_FILES                 = array();
	}

	protected function tearDown(): void {
		$_GET   = array();
		$_POST  = array();
		$_FILES = array();
		$this->new_request();
		WP_Mock::tearDown();
	}

	private function render_with_theme( ?string $theme ): string {
		$this->new_request();
		if ( null !== $theme ) {
			$this->options['swh_portal_theme'] = $theme;
		}
		ob_start();
		try {
			swh_render_client_portal();
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	public function testPortalV2WrapperCarriesThemeAttribute(): void {
		$this->assertStringContainsString( 'id="swh-portal-app" class="swh-portal-v2 swh-helpdesk-wrapper" data-swh-theme="dark"', $this->render_with_theme( 'dark' ) );
		$this->assertStringContainsString( 'id="swh-portal-app" class="swh-portal-v2 swh-helpdesk-wrapper" data-swh-theme="light"', $this->render_with_theme( 'light' ) );
	}

	public function testPortalV2WrapperHasNoThemeAttributeInAutoMode(): void {
		$html = $this->render_with_theme( 'auto' );
		$this->assertStringContainsString( 'id="swh-portal-app" class="swh-portal-v2 swh-helpdesk-wrapper">', $html );
		$this->assertStringNotContainsString( 'data-swh-theme', $html );
	}
}
