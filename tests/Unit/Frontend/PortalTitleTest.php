<?php
/**
 * The portal page's document title names the ticket, for the holder of its token only (#662).
 *
 * The result is cached per request by ticket and token, so each test uses its own ticket ID.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;
use WP_Mock;

final class PortalTitleTest extends TestCase {

	private const PARTS = array(
		'title' => 'Support',
		'site'  => 'Example',
	);

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'frontend/class-portal.php';
		foreach ( array( 'wp_unslash', 'sanitize_text_field' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => $v ) );
		}
		WP_Mock::userFunction( 'absint', array( 'return' => fn( $v ) => abs( (int) $v ) ) );
		WP_Mock::userFunction( 'esc_html', array( 'return' => fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES, 'UTF-8', false ) ) );
		WP_Mock::userFunction( 'get_option', array( 'return' => fn( $key, $fallback = false ) => $fallback ) );
	}

	protected function tearDown(): void {
		$_GET = array();
		WP_Mock::tearDown();
	}

	/** A ticket with token "tok", requested with $token. */
	private function request( int $id, ?string $token, int $created = 0, string $subject = 'Printer jam' ): array {
		$meta = array(
			'_ticket_token'         => 'tok',
			'_ticket_uid'           => 'TKT-0042',
			'_ticket_token_created' => $created ? $created : time(),
		);
		WP_Mock::userFunction( 'get_post', array( 'return' => new \WP_Post( array( 'ID' => $id, 'post_type' => 'helpdesk_ticket', 'post_title' => $subject ) ) ) );
		WP_Mock::userFunction( 'get_post_meta', array( 'return' => fn( $post_id, $key = '' ) => $meta[ $key ] ?? '' ) );
		$_GET = array( 'swh_ticket' => (string) $id );
		if ( null !== $token ) {
			$_GET['token'] = $token;
		}
		return swh_portal_document_title( self::PARTS );
	}

	public function test_a_valid_token_titles_the_page_with_uid_and_subject(): void {
		$this->assertSame(
			array(
				'title' => '[TKT-0042] Printer jam',
				'site'  => 'Example',
			),
			$this->request( 11, 'tok' )
		);
	}

	public function test_no_token_leaves_the_title_unchanged(): void {
		$this->assertSame( self::PARTS, $this->request( 12, null ) );
	}

	public function test_a_wrong_token_leaves_the_title_unchanged_and_leaks_nothing(): void {
		$parts = $this->request( 13, 'wrong' );

		$this->assertSame( self::PARTS, $parts );
		$this->assertStringNotContainsString( 'Printer', implode( ' ', $parts ) );
		$this->assertStringNotContainsString( 'TKT-', implode( ' ', $parts ) );
	}

	public function test_an_expired_token_leaves_the_title_unchanged(): void {
		$this->assertSame( self::PARTS, $this->request( 14, 'tok', time() - 91 * DAY_IN_SECONDS ) );
	}

	public function test_the_subject_is_escaped_text(): void {
		$parts = $this->request( 15, 'tok', 0, '</title><script>x</script>' );

		$this->assertSame( '[TKT-0042] &lt;/title&gt;&lt;script&gt;x&lt;/script&gt;', $parts['title'] );
	}
}
