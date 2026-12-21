<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Admin;

use RuntimeException;
use WP_Mock;
use WP_Mock\Tools\TestCase;

/**
 * The "Send Test Email" picker (v4.2.3 #596): the registry covers every default template,
 * the handler whitelists the slug before it reaches an option key, and the sample data fills
 * every placeholder.
 */
final class TestEmailTemplatesStopException extends RuntimeException {
	/** @var array<string,mixed> */
	public array $payload;
	public int $status;
	public bool $is_success;

	/** @param array<string,mixed> $payload */
	public function __construct( bool $is_success, array $payload, int $status ) {
		parent::__construct( $is_success ? 'test_email_success' : 'test_email_error' );
		$this->is_success = $is_success;
		$this->payload    = $payload;
		$this->status     = $status;
	}
}

final class TestEmailTemplatesTest extends TestCase {

	/** @var array<int, array{string, string}> Captured wp_mail() subject and body. */
	private array $mails = array();

	public function setUp(): void {
		parent::setUp();
		foreach ( array( 'helpers', 'deprecations', 'class-email' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		require_once SWH_PLUGIN_DIR . 'admin/class-settings.php';

		$this->mails = array();
		$_POST       = array();

		// Every swh_em_* option reads back as its own key, so the mail shows which keys were used.
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => function ( string $name, $fallback = false ) {
					if ( 'swh_settings_email' === $name ) {
						return array( 'email_format' => 'plain' );
					}
					return str_starts_with( $name, 'swh_em_' ) ? 'KEY:' . $name : $fallback;
				},
			)
		);
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => fn( $tag, $args ) => $args[0] ) );
		WP_Mock::userFunction(
			'wp_mail',
			array(
				'return' => function ( $to, $subject, $body ) {
					$this->mails[] = array( (string) $subject, (string) $body, (string) $to );
					return true;
				},
			)
		);
		foreach ( array( 'sanitize_key', 'wp_unslash' ) as $fn ) {
			WP_Mock::userFunction( $fn, array( 'return' => fn( $v ) => is_string( $v ) ? strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', $v ) ?? '' ) : '' ) );
		}
		WP_Mock::userFunction( '__', array( 'return_arg' => 0 ) );
		WP_Mock::userFunction( 'home_url', array( 'return' => 'https://example.test/' ) );
		WP_Mock::userFunction( 'admin_url', array( 'return' => 'https://example.test/wp-admin/edit.php?post_type=helpdesk_ticket' ) );
		WP_Mock::userFunction( 'is_email', array( 'return' => fn( $v ) => is_string( $v ) && str_contains( $v, '@' ) ) );
		WP_Mock::userFunction( 'check_ajax_referer', array( 'return' => 1 ) );
		WP_Mock::userFunction( 'current_user_can', array( 'return' => true ) );
		WP_Mock::userFunction(
			'wp_get_current_user',
			array( 'return' => new \WP_User( array( 'user_email' => 'admin@example.test' ) ) )
		);
		WP_Mock::userFunction(
			'wp_send_json_success',
			array(
				'return' => function ( $payload = null, $status = 200 ) {
					throw new TestEmailTemplatesStopException( true, (array) $payload, (int) $status );
				},
			)
		);
		WP_Mock::userFunction(
			'wp_send_json_error',
			array(
				'return' => function ( $payload = null, $status = 200 ) {
					throw new TestEmailTemplatesStopException( false, (array) $payload, (int) $status );
				},
			)
		);
	}

	public function tearDown(): void {
		$_POST = array();
		parent::tearDown();
	}

	private function invoke(): TestEmailTemplatesStopException {
		try {
			swh_ajax_send_test_email();
		} catch ( TestEmailTemplatesStopException $e ) {
			return $e;
		}
		$this->fail( 'Handler did not call wp_send_json_*.' );
	}

	public function testRegistryCoversEveryDefaultTemplate(): void {
		$registry = swh_get_email_template_registry();
		$subjects = array();
		foreach ( array_keys( swh_get_defaults() ) as $key ) {
			if ( preg_match( '/^swh_em_.+_sub$/', $key ) ) {
				$subjects[] = $key;
			}
		}
		$this->assertCount( 16, $registry );
		$this->assertEqualsCanonicalizing( $subjects, array_column( $registry, 'subject' ) );
		foreach ( $registry as $slug => $entry ) {
			$this->assertSame( 'swh_em_' . $slug . '_sub', $entry['subject'] );
			$this->assertSame( 'swh_em_' . $slug . '_body', $entry['body'] );
			$this->assertArrayHasKey( $entry['body'], swh_get_defaults() );
			$this->assertNotSame( '', $entry['label'] );
		}
	}

	public function testHandlerRejectsUnknownTemplate(): void {
		$_POST = array(
			'nonce'    => 'x',
			'template' => 'swh_settings_email',
		);
		$stop  = $this->invoke();

		$this->assertFalse( $stop->is_success );
		$this->assertSame( 400, $stop->status );
		$this->assertSame( array(), $this->mails );
	}

	public function testHandlerSendsSelectedTemplate(): void {
		$_POST = array(
			'nonce'    => 'x',
			'template' => 'user_lookup',
			'to'       => 'attacker@example.test',
		);
		$stop  = $this->invoke();

		$this->assertTrue( $stop->is_success );
		$this->assertCount( 1, $this->mails );
		$this->assertSame( 'KEY:swh_em_user_lookup_sub', $this->mails[0][0] );
		$this->assertSame( 'KEY:swh_em_user_lookup_body', $this->mails[0][1] );
		$this->assertSame( 'admin@example.test', $this->mails[0][2] );
	}

	public function testHandlerRejectsNonStringTemplate(): void {
		$_POST = array(
			'nonce'    => 'x',
			'template' => array( 'user_lookup' ),
		);
		$stop  = $this->invoke();

		$this->assertFalse( $stop->is_success );
		$this->assertSame( 400, $stop->status );
		$this->assertSame( array(), $this->mails );
	}

	public function testHandlerDefaultsToAdminNew(): void {
		$_POST = array( 'nonce' => 'x' );
		$this->invoke();

		$this->assertSame( 'KEY:swh_em_admin_new_sub', $this->mails[0][0] );
	}

	public function testSampleDataFillsEveryPlaceholder(): void {
		$defaults = swh_get_defaults();
		foreach ( swh_get_email_template_registry() as $slug => $entry ) {
			$data = swh_get_email_test_data( $slug );
			foreach ( array( 'subject', 'body' ) as $part ) {
				$template = (string) $defaults[ $entry[ $part ] ];
				preg_match_all( '/\{(?:if |endif )?([a-z_]+)\}/', $template, $found );
				foreach ( array_unique( $found[1] ) as $key ) {
					$this->assertArrayHasKey( $key, $data, "$slug $part uses {{$key}} with no sample value" );
					if ( 'email' !== $key ) { // The handler sets the recipient.
						$this->assertNotSame( '', $data[ $key ], "$slug $part: {{$key}} is empty" );
					}
				}
				$this->assertDoesNotMatchRegularExpression( '/\{[a-z_]+\}/', swh_parse_template( $template, $data ) );
			}
		}
		$this->assertSame( "https://example.test/support/?ticket=TKT-0001\nhttps://example.test/support/?ticket=TKT-0002", swh_get_email_test_data( 'user_lookup' )['ticket_links'] );
		$this->assertSame( '2', swh_get_email_test_data( 'admin_sla_breach' )['sla_count'] );
		$this->assertSame( array(), swh_get_email_test_data( 'nope' ) );
	}
}
