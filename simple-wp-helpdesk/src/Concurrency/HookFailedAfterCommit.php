<?php
/**
 * A lifecycle listener that threw after the ticket change was stored.
 *
 * @package Simple_WP_Helpdesk
 * @since   4.3.0
 */

declare(strict_types=1);

namespace SWH\Concurrency;

/**
 * Thrown by TicketTransaction::run() when the change is stored but a deferred hook's listener threw.
 *
 * It is a \RuntimeException, so a caller that wants to report the change as saved must catch it before that class.
 * getPrevious() is the first listener error.
 */
final class HookFailedAfterCommit extends \RuntimeException {

	/**
	 * Ticket post ID.
	 *
	 * @var int
	 */
	private int $ticket_id;

	/**
	 * What run() would have returned.
	 *
	 * @var array{won: bool, result: mixed}
	 */
	private array $outcome;

	/**
	 * Carries the committed outcome with the listener's error.
	 *
	 * @param int                             $ticket_id Ticket post ID.
	 * @param array{won: bool, result: mixed} $outcome   What run() would have returned.
	 * @param \Throwable                      $previous  The first listener error.
	 */
	public function __construct( int $ticket_id, array $outcome, \Throwable $previous ) {
		parent::__construct( 'A ticket listener failed after the change was saved.', 0, $previous );
		$this->ticket_id = $ticket_id;
		$this->outcome   = $outcome;
	}

	/** Ticket post ID. */
	public function ticket_id(): int {
		return $this->ticket_id;
	}

	/**
	 * What run() would have returned.
	 *
	 * @return array{won: bool, result: mixed}
	 */
	public function outcome(): array {
		return $this->outcome;
	}
}
