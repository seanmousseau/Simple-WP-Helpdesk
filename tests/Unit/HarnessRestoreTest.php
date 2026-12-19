<?php
declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\WebhookQueueHarness;
use SWH\Webhooks\Deliveries;
use SWH\Webhooks\Events;

require_once dirname( __DIR__ ) . '/Support/WebhookQueueHarness.php';

/**
 * A harness hands back the process as it found it: a test that dirties the
 * database global, the error log or a webhook static must not leak into the next.
 */
final class HarnessRestoreTest extends TestCase {
	use WebhookQueueHarness;

	public function test_a_dirty_run_leaves_wpdb_error_log_and_statics_as_found(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
		$sentinel   = new \stdClass();
		$log_before = (string) ini_get( 'error_log' );
		$previous   = $GLOBALS['wpdb'] ?? null;
		$GLOBALS['wpdb'] = $sentinel;

		try {
			$this->boot_queue();
			$GLOBALS['wpdb'] = new \stdClass();
			ini_set( 'error_log', '/dev/null' );
			( new \ReflectionProperty( Events::class, 'records' ) )->setValue( null, array( 'dirty' => true ) );
			( new \ReflectionProperty( Events::class, 'active' ) )->setValue( null, array( 'dirty' => true ) );
			( new \ReflectionProperty( Deliveries::class, 'claims' ) )->setValue( null, array( 'dirty' => true ) );

			$this->shut_down_queue();

			$this->assertSame( $sentinel, $GLOBALS['wpdb'] );
			$this->assertSame( $log_before, (string) ini_get( 'error_log' ) );
			$this->assertSame( array(), ( new \ReflectionProperty( Events::class, 'records' ) )->getValue() );
			$this->assertSame( array(), ( new \ReflectionProperty( Events::class, 'active' ) )->getValue() );
			$this->assertSame( array(), ( new \ReflectionProperty( Deliveries::class, 'claims' ) )->getValue() );
		} finally {
			ini_set( 'error_log', $log_before );
			if ( null === $previous ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous;
			}
		}
	}

	public function test_shutting_down_a_queue_that_never_booted_leaves_wpdb_and_error_log_alone(): void {
		$sentinel   = new \stdClass();
		$previous   = $GLOBALS['wpdb'] ?? null;
		$log_before = (string) ini_get( 'error_log' );
		$GLOBALS['wpdb'] = $sentinel;
		ini_set( 'error_log', '/dev/null' );

		try {
			$this->shut_down_queue();

			$this->assertSame( $sentinel, $GLOBALS['wpdb'] );
			$this->assertSame( '/dev/null', (string) ini_get( 'error_log' ) );
		} finally {
			ini_set( 'error_log', $log_before );
			if ( null === $previous ) {
				unset( $GLOBALS['wpdb'] );
			} else {
				$GLOBALS['wpdb'] = $previous;
			}
		}
	}
}
