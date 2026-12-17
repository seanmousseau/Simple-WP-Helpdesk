<?php
/**
 * The new ticket form is open to everyone, so it keeps its CAPTCHA.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Frontend;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\ReplyPathHarness;
use SWH\Tests\Support\RequestEnded;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/ReplyPathHarness.php';

final class SubmissionFormCaptchaTest extends TestCase {
	use ReplyPathHarness;

	protected function setUp(): void {
		WP_Mock::setUp();
		$this->load_reply_path_files();
		WP_Mock::userFunction( 'add_shortcode', array( 'return' => null ) );
		require_once SWH_PLUGIN_DIR . 'frontend/class-shortcode.php';
		$this->fake_wordpress( array() );
		foreach ( array( 'esc_html', 'esc_attr', 'esc_url', 'esc_textarea', 'esc_js' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => htmlspecialchars( (string) $v, ENT_QUOTES ) ) );
		}
		foreach ( array( 'wp_enqueue_script', 'wp_add_inline_script', 'wp_nonce_field', 'selected' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => null ) );
		}
		WP_Mock::userFunction( 'is_user_logged_in', array( 'return' => false ) );
		WP_Mock::userFunction(
			'wp_insert_post',
			array(
				// The request is far enough to know that the ticket was accepted.
				'return' => function ( $args ) {
					throw new RequestEnded( 'ticket_created', $args['post_title'], 200 );
				},
			)
		);
		$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	}

	protected function tearDown(): void {
		$_POST = array();
		$this->new_request();
		WP_Mock::tearDown();
	}

	/** Submit the form; returns the page, or "ticket_created". */
	private function submit( string $method, string $captcha_answer ): string {
		$this->options['swh_settings_tools'] = array( 'spam_method' => $method );
		$_POST                               = array(
			'swh_submit_ticket' => '1',
			'swh_ticket_nonce'  => 'n',
			'ticket_name'       => 'Cleo',
			'ticket_email'      => 'client@example.com',
			'ticket_title'      => 'Help',
			'ticket_desc'       => 'It is broken',
		);
		if ( '' !== $captcha_answer ) {
			$_POST[ 'turnstile' === $method ? 'cf-turnstile-response' : 'g-recaptcha-response' ] = $captcha_answer;
		}
		ob_start();
		try {
			swh_render_submission_form();
		} catch ( RequestEnded $e ) {
			return $e->how;
		} finally {
			$html = (string) ob_get_clean();
		}
		return $html;
	}

	/**
	 * @testWith ["recaptcha"]
	 *           ["turnstile"]
	 */
	public function test_new_ticket_without_a_captcha_answer_is_rejected( string $method ): void {
		$this->assertStringContainsString( 'Anti-spam verification failed', $this->submit( $method, '' ) );
		$this->assertCount( 1, $this->events_of( 'http' ) );
	}

	/**
	 * Shows that the missing answer is what stops the ticket above.
	 *
	 * @testWith ["recaptcha"]
	 *           ["turnstile"]
	 */
	public function test_new_ticket_with_a_valid_captcha_answer_is_created( string $method ): void {
		$this->assertSame( 'ticket_created', $this->submit( $method, 'good' ) );
	}
}
