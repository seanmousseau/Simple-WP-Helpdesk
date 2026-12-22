<?php
/**
 * Which configured statuses count as closed and as open (#678).
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use WP_Mock;

final class OpenStatusesTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/deprecations.php';
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/**
	 * @param array<string,mixed> $options Stored options; a missing one reads as its default.
	 */
	private function options( array $options ): void {
		WP_Mock::userFunction(
			'get_option',
			array(
				'return' => static fn( $name, $default = false ) => $options[ $name ] ?? $default,
			)
		);
		WP_Mock::userFunction( 'apply_filters_deprecated', array( 'return' => static fn( $hook, $args ) => $args[0] ) );
	}

	public function test_the_default_list_leaves_out_resolved_and_closed(): void {
		$this->options( array() );

		$this->assertSame( array( 'Closed' ), swh_closed_statuses() );
		$this->assertSame( array( 'Resolved', 'Closed' ), swh_done_statuses() );
		$this->assertSame( array( 'Open', 'In Progress' ), swh_open_statuses() );
	}

	public function test_renamed_statuses(): void {
		$this->options(
			array(
				'swh_ticket_statuses' => 'New, Working, Done, Archived',
				'swh_resolved_status' => 'Done',
				'swh_closed_status'   => 'Archived',
			)
		);

		$this->assertSame( array( 'New', 'Working' ), swh_open_statuses() );
	}

	public function test_the_grouped_closed_status_wins_over_the_flat_one(): void {
		$this->options(
			array(
				'swh_ticket_statuses' => 'New, Archived, Closed',
				'swh_closed_status'   => 'Closed',
				'swh_settings_general' => array( 'closed_status' => 'Archived' ),
			)
		);

		$this->assertSame( array( 'Archived' ), swh_closed_statuses() );
		$this->assertSame( array( 'New', 'Closed' ), swh_open_statuses() );
	}

	public function test_the_grouped_resolved_status_wins_over_the_flat_one(): void {
		$this->options(
			array(
				'swh_ticket_statuses'  => 'New, Fixed, Done, Closed',
				'swh_resolved_status'  => 'Fixed',
				'swh_settings_general' => array( 'resolved_status' => 'Done' ),
			)
		);

		$this->assertSame( array( 'New', 'Fixed' ), swh_open_statuses() );
	}

	public function test_a_list_of_closed_statuses(): void {
		$this->options(
			array(
				'swh_ticket_statuses'  => 'New, Done, Spam',
				'swh_settings_general' => array( 'closed_status' => array( 'Done', 'Spam', '' ) ),
			)
		);

		$this->assertSame( array( 'Done', 'Spam' ), swh_closed_statuses() );
		$this->assertSame( array( 'New' ), swh_open_statuses() );
	}

	public function test_case_and_separators_do_not_keep_a_done_status_open(): void {
		$this->options(
			array(
				'swh_ticket_statuses' => 'New, On Hold, All Done, ARCHIVED',
				'swh_resolved_status' => 'all_done',
				'swh_closed_status'   => 'Archived',
			)
		);

		$this->assertSame( array( 'New', 'On Hold' ), swh_open_statuses() );
	}

	public function test_empty_and_repeated_labels_are_dropped(): void {
		$this->options( array( 'swh_ticket_statuses' => 'Open,, Open, Closed,' ) );

		$this->assertSame( array( 'Open' ), swh_open_statuses() );
	}
}
