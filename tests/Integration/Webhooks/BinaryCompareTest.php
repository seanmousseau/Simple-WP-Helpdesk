<?php
/**
 * The byte-exact compare in the webhook compare-and-set UPDATE, on a real database.
 *
 * `BINARY option_value` raises warning 1287 on MySQL 8.0.27+; `CAST( ... AS BINARY )` does not
 * and compares the same way. Run on MySQL 8.0, MariaDB 10.6 and MariaDB 11.4.
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Webhooks;

use SWH\Tests\Integration\Support\DbTestCase;
use SWH\Webhooks\Subscriptions;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group webhooks
 */
class BinaryCompareTest extends DbTestCase {

	private const OPTION = 'swh_claude_test_binary_compare';

	public function tear_down(): void {
		delete_option( self::OPTION );
		parent::tear_down();
	}

	/**
	 * The statement shape Subscriptions::compare_and_set() sends.
	 *
	 * @return array{rows: int|bool, warnings: array<int, mixed>}
	 */
	private function compare_and_set( string $new, string $old ): array {
		global $wpdb;
		$rows = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND CAST( option_value AS BINARY ) = CAST( %s AS BINARY )", $new, self::OPTION, $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return array(
			'rows'     => $rows,
			'warnings' => (array) $wpdb->get_results( 'SHOW WARNINGS', ARRAY_A ), // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		);
	}

	private function stored(): string {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", self::OPTION ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public function test_the_compare_is_byte_exact_and_raises_no_warning(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')", self::OPTION, 'Closed' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		$wrong_case = $this->compare_and_set( 'changed', 'closed' );
		$this->assertSame( 0, $wrong_case['rows'], 'A value that differs only in case does not match.' );
		$this->assertSame( 'Closed', $this->stored() );
		$this->assertSame( array(), $wrong_case['warnings'], 'No warning 1287.' );

		$exact = $this->compare_and_set( 'changed', 'Closed' );
		$this->assertSame( 1, $exact['rows'], 'The exact stored bytes match.' );
		$this->assertSame( 'changed', $this->stored() );
		$this->assertSame( array(), $exact['warnings'], 'No warning 1287.' );
	}

	public function test_a_subscription_save_through_the_plugin_raises_no_warning(): void {
		global $wpdb;
		$created = Subscriptions::create( 'CLAUDE-TEST-binary', 'https://hooks.example.com/swh', array( 'ticket.created' ), true );
		$id      = $created['subscription']['id'];

		$this->assertTrue( Subscriptions::update( $id, array( 'label' => 'CLAUDE-TEST-BINARY' ) ), 'A case-only change is a real change and is saved.' );
		$warnings = (array) $wpdb->get_results( 'SHOW WARNINGS', ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$this->assertSame( array(), $warnings );
		$this->assertSame( 'CLAUDE-TEST-BINARY', ( Subscriptions::find( $id, true ) ?? array() )['label'] ?? null );
	}
}
