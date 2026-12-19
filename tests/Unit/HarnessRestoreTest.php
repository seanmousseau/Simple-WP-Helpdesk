<?php
declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\WebhookQueueHarness;
use SWH\Webhooks\Events;
use SWH\Webhooks\Deliveries;

require_once dirname( __DIR__ ) . '/Support/WebhookQueueHarness.php';

/**
 * A harness hands back the process as it found it: a test that dirties the
 * database global, the error log or a webhook static must not leak into the next.
 */
final class HarnessRestoreTest extends TestCase {
	use WebhookQueueHarness;

	public function test_a_dirty_run_leaves_wpdb_error_log_and_statics_as_found(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		$sentinel        = new \stdClass();
		$GLOBALS['wpdb'] = $sentinel;
		$log_before      = (string) ini_get( 'error_log' );
		$records         = new \ReflectionProperty( Events::class, 'records' );
		$records_before  = $records->getValue();

		try {
			$this->boot_queue();
			$GLOBALS['wpdb'] = new \stdClass();
			ini_set( 'error_log', '/dev/null' );
			$records->setValue( null, array( 'dirty' => true ) );

			$this->shut_down_queue();

			$this->assertSame( $sentinel, $GLOBALS['wpdb'] );
			$this->assertSame( $log_before, (string) ini_get( 'error_log' ) );
			$this->assertSame( $records_before, $records->getValue() );
		} finally {
			ini_set( 'error_log', $log_before );
			unset( $GLOBALS['wpdb'] );
		}
	}

	public function test_shutting_down_a_queue_that_never_booted_is_harmless(): void {
		$this->shut_down_queue();
		$this->assertSame( array(), ( new \ReflectionProperty( Deliveries::class, 'claims' ) )->getValue() );
	}
}
