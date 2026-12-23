<?php
/**
 * Puts a controller unit test on the plain claim path of TicketTransaction::run().
 *
 * The transaction itself is covered by TicketTransactionTest (stand-in database) and the integration suite (InnoDB);
 * these tests only need the claim and the write to run, with the held hooks replayed afterwards.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

use WP_Mock;

trait PlainTicketWrites {

	/** A third-party listener on the deferred ticket actions (it may throw). Ignored where ReplyPathHarness fakes the action. */
	private ?\Closure $on_plain_action = null;

	/** Call from setUp(), after WP_Mock::setUp(). */
	private function use_plain_ticket_writes(): void {
		require_once SWH_PLUGIN_DIR . 'src/Concurrency/TicketTransaction.php';
		WP_Mock::userFunction( 'wp_installing', array( 'return' => true ) );
		WP_Mock::userFunction(
			'do_action_ref_array',
			array(
				'return' => function ( string $tag, array $args ): void {
					do_action( $tag, ...$args );
					if ( null !== $this->on_plain_action ) {
						( $this->on_plain_action )( $tag, $args );
					}
				},
			)
		);
	}

	/**
	 * Runs $fn as another request would: with no write of this process in flight and no claim held.
	 * A test that fires a rival write from inside a query (`before_query`) needs it, or the rival counts as nested in the first one.
	 *
	 * @param callable $fn The rival's work.
	 */
	private function as_another_request( callable $fn ): void {
		$stack   = new \ReflectionProperty( \SWH\Concurrency\TicketTransaction::class, 'stack' );
		$claimed = new \ReflectionProperty( \SWH\Concurrency\TicketVersion::class, 'claimed' );
		$kept    = array( $stack->getValue(), $claimed->getValue() );
		$stack->setValue( null, array() );
		$claimed->setValue( null, array() );
		try {
			$fn();
		} finally {
			$stack->setValue( null, $kept[0] );
			$claimed->setValue( null, $kept[1] );
		}
	}
}
