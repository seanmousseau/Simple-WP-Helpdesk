<?php
/**
 * Unit tests for the legacy ticket list status cell (v4.2.3 unread and SLA indicators).
 *
 * @package Simple_WP_Helpdesk
 */

use WP_Mock\Tools\TestCase;

/**
 * The status column shows an unread marker and an SLA badge.
 */
final class TicketListColumnsTest extends TestCase {

	/** @var array<string,string> */
	private array $meta = array();

	public function setUp(): void {
		parent::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		if ( ! function_exists( 'absint' ) ) {
			require_once __DIR__ . '/_csat_absint_stub.php';
		}
		require_once SWH_PLUGIN_DIR . 'admin/class-ticket-list.php';

		$this->meta = array();
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => function ( int $id, string $key ) {
			return $this->meta[ $key ] ?? '';
		} ) );
		WP_Mock::userFunction( 'sanitize_title', array( 'return' => function ( string $t ) {
			return strtolower( trim( preg_replace( '/[^A-Za-z0-9]+/', '-', $t ), '-' ) );
		} ) );
		WP_Mock::passthruFunction( 'esc_html__' );
		WP_Mock::userFunction( 'esc_html', array( 'return' => fn( $t ) => htmlspecialchars( (string) $t, ENT_QUOTES ) ) );
		WP_Mock::userFunction( 'esc_attr', array( 'return' => fn( $t ) => htmlspecialchars( (string) $t, ENT_QUOTES ) ) );
	}

	/** Render the status cell for ticket 42. */
	private function cell(): string {
		ob_start();
		swh_ticket_column_content( 'ticket_status', 42 );
		return (string) ob_get_clean();
	}

	public function testStatusCellShowsSlaBadgeAndUnreadMarker(): void {
		$this->meta = array( '_ticket_status' => 'Open', '_ticket_sla_status' => 'breach' );
		$html       = $this->cell();
		$this->assertStringContainsString( '<span class="swh-badge swh-badge-sla-breach">SLA breach</span>', $html );
		$this->assertStringNotContainsString( 'swh-unread-dot', $html );

		$this->meta = array( '_ticket_status' => 'Open', '_ticket_sla_status' => 'warn' );
		$html       = $this->cell();
		$this->assertStringContainsString( '<span class="swh-badge swh-badge-sla-warn">SLA warning</span>', $html );
		$this->assertStringNotContainsString( 'sla-breach', $html );

		$this->meta = array( '_ticket_status' => 'Open' );
		$html       = $this->cell();
		$this->assertStringNotContainsString( 'swh-badge-sla', $html );
		$this->assertStringNotContainsString( 'Unread', $html );
		$this->assertStringContainsString( 'swh-badge swh-badge-open', $html );

		$this->meta = array( '_ticket_status' => 'Open', '_swh_unread' => '1' );
		$html       = $this->cell();
		$this->assertStringContainsString( '<span class="swh-unread-dot" aria-hidden="true"></span><span class="screen-reader-text">Unread</span>', $html );
		$this->assertLessThan( strpos( $html, 'swh-badge-open' ), strpos( $html, 'swh-unread-dot' ), 'dot comes first' );
	}

	public function testStatusCellEscapesOutput(): void {
		$this->meta = array( '_ticket_status' => '<script>alert(1)</script>', '_ticket_sla_status' => 'warn' );
		$html       = $this->cell();
		$this->assertStringNotContainsString( '<script>', $html );
		$this->assertStringContainsString( '&lt;script&gt;', $html );
	}
}
