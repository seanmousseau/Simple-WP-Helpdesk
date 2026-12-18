<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Settings;

use RuntimeException;
use WP_Mock;
use WP_Mock\Tools\TestCase;

/**
 * The settings save handler refuses a statuses or priorities list whose labels normalize alike (#599):
 * the earlier list stays, the other settings of the same save are stored, and the redirect names the pair.
 */
final class SettingsSaveCollisionTest extends TestCase {

	/** @var array<string, mixed> */
	private array $options = array();

	private string $redirect = '';

	public function setUp(): void {
		parent::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		require_once SWH_PLUGIN_DIR . 'admin/class-settings.php';

		$this->options  = array();
		$this->redirect = '';
		$_POST          = array();

		foreach ( array( 'sanitize_text_field', 'wp_unslash', 'sanitize_key', 'wp_kses_post', 'esc_url_raw', 'esc_html', 'esc_html__', '__' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => (string) $v ) );
		}
		WP_Mock::userFunction( 'absint', array( 'return' => fn( $v ) => abs( (int) $v ) ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction( 'wp_verify_nonce', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => fn( $p ) => 'https://example.test/wp-admin/' . $p ) );
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => fn( $name, $default = false ) => array_key_exists( $name, $this->options ) ? $this->options[ $name ] : $default,
			)
		);
		WP_Mock::userFunction(
			'update_option',
			array(
				'return' => function ( $name, $value ) {
					$this->options[ $name ] = $value;
					return true;
				},
			)
		);
		WP_Mock::userFunction(
			'add_query_arg',
			array(
				'return' => fn( $args, $url ) => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args ),
			)
		);
		WP_Mock::userFunction(
			'wp_safe_redirect',
			array(
				'return' => function ( $url ) {
					$this->redirect = (string) $url;
					throw new RuntimeException( 'redirected' );
				},
			)
		);
	}

	public function tearDown(): void {
		$_POST = array();
		$_GET  = array();
		parent::tearDown();
	}

	/** @param array<string, string> $post */
	private function save( array $post ): void {
		$_POST = array_merge(
			array(
				'swh_save_settings'  => '1',
				'swh_settings_nonce' => 'n',
			),
			$post
		);
		try {
			swh_handle_settings_save();
			$this->fail( 'The handler should redirect.' );
		} catch ( RuntimeException $e ) {
			$this->assertSame( 'redirected', $e->getMessage() );
		}
	}

	private function stored( string $key ): mixed {
		$bag = $this->options['swh_settings_general'] ?? array();
		return is_array( $bag ) ? ( $bag[ $key ] ?? null ) : null;
	}

	public function test_colliding_statuses_keep_the_earlier_list_store_the_rest_and_name_the_pair(): void {
		$this->options['swh_settings_general'] = array( 'ticket_statuses' => 'Open, Closed' );

		$this->save(
			array(
				'swh_ticket_statuses' => 'Open, In Progress, in_progress, Closed',
				'swh_autoclose_days'  => '9',
			)
		);

		$this->assertSame( 'Open, Closed', $this->stored( 'ticket_statuses' ), 'The earlier list stays.' );
		$this->assertArrayNotHasKey( 'swh_ticket_statuses', $this->options, 'The flat key is not written either.' );
		$this->assertSame( 9, $this->options['swh_autoclose_days'] ?? null, 'Another setting of the same save is stored.' );

		$this->assertStringContainsString( 'swh_notice=label_collision', $this->redirect );
		$this->assertStringContainsString( 'swh_label_list=statuses', $this->redirect );

		parse_str( (string) parse_url( $this->redirect, PHP_URL_QUERY ), $q );
		$_GET = $q;
		ob_start();
		swh_render_settings_notices();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( '"In Progress" and "in_progress"', $html );
	}

	public function test_colliding_statuses_and_priorities_are_both_reported(): void {
		$this->save(
			array(
				'swh_ticket_statuses'   => 'Open, Open Again, open_again',
				'swh_ticket_priorities' => 'Low, High, high',
			)
		);

		$this->assertStringContainsString( 'swh_label_list=both', $this->redirect );
		parse_str( (string) parse_url( $this->redirect, PHP_URL_QUERY ), $q );
		$_GET = $q;
		ob_start();
		swh_render_settings_notices();
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'statuses and the priorities were not saved', $html );
	}

	public function test_colliding_priorities_are_refused_and_a_valid_statuses_list_is_stored(): void {
		$this->save(
			array(
				'swh_ticket_priorities' => 'Low, High, high',
				'swh_ticket_statuses'   => 'Open, Done',
			)
		);

		$this->assertNull( $this->stored( 'ticket_priorities' ) );
		$this->assertSame( 'Open, Done', $this->stored( 'ticket_statuses' ), 'A list without a collision is stored.' );
		$this->assertStringContainsString( 'swh_label_list=priorities', $this->redirect );
	}
}
