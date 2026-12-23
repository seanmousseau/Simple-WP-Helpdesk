<?php
declare(strict_types=1);

namespace SWH\Concurrency;

use function apply_filters;
use function clean_object_term_cache;
use function clean_post_cache;
use function do_action_ref_array;
use function get_transient;
use function set_transient;
use function wp_cache_delete;
use function wp_installing;

/**
 * Commits a ticket's version claim and its field writes together (invariant #18, decision 13).
 *
 * Before 4.2.3 a claim raised the version in its own autocommitted UPDATE and the field writes came
 * after, so a reader in between saw the new version with the old fields. run() takes the claim and
 * runs the writes inside one database transaction: until COMMIT no other connection sees the new
 * version, and a failed write rolls the claim back with it.
 *
 * The sequence (every step is pinned by a unit test):
 *
 * 1. prepare_row(), autocommit and before anything else, so a new seed row is committed and visible to other claimers at once.
 * 2. Decide whether to open a transaction: the filter allows it, the four tables the writes touch are InnoDB, and the session is free.
 * 3. `SET autocommit = 0` (not START TRANSACTION: after a server-side rollback such as deadlock 1213, later statements stay
 *    in a new uncommitted transaction that step 6 discards, instead of autocommitting).
 * 4. claim(). A loser rolls back and runs no write.
 * 5. The write, then one read of the canonical row: another row than the claimed one is a lost claim, a value other than
 *    expected + 1 is a failure (the transaction was rolled back under us).
 * 6. COMMIT and `SET autocommit = 1`, then the deferred hooks. Any failure: ROLLBACK, `SET autocommit = 1`, deferred hooks
 *    dropped, caches cleaned, a \RuntimeException.
 * 7. The claim is released after the hooks ran (listeners still see claimed()).
 * 8. Without a transaction (MyISAM, filter off, a transaction that is not ours) steps 4 to 7 run without the SQL
 *    statements and the verify; the hooks still wait for the write and run after it returns or throws, because the
 *    writes that happened cannot be undone.
 *
 * `exit` or `die` inside the writes skips every `catch` and `finally`: shutdown_rollback() then rolls back. After a fatal
 * error WordPress may end the request before `shutdown`: the server rolls back when the connection closes, without a log line.
 *
 * Locking: the claim is one UPDATE by primary key. A loser blocks on that row and holds nothing else, so two claimers
 * cannot form a cycle; the winner holds the row until COMMIT, which with the hooks deferred is the time of the field
 * writes. Core's own `updated_post_meta`, `save_post` and `set_object_terms` still run inside the transaction.
 *
 * Only an error that ends or breaks the transaction aborts a save while the writes run (1213, 1205, 2006, 2013); other
 * statement errors are left to the code that ran them, as in 4.2.2.
 *
 * A transaction opened by someone else is detected with `SET TRANSACTION READ WRITE`, which MySQL and MariaDB refuse
 * (error 1568) while one is in progress; MariaDB also reports `@@in_transaction`. A missing answer counts as "not free".
 * If a foreign transaction is ever missed, `SET autocommit = 0` leaves it open and our COMMIT, or our ROLLBACK on a
 * failure, ends it together with ours: that caller's writes are committed or discarded with this run's.
 *
 * @package Simple_WP_Helpdesk
 * @since   4.2.3
 */
final class TicketTransaction {

	/** Transient that caches the engine probe for a day, per site. */
	public const TRANSIENT = 'swh_tx_innodb';

	/**
	 * Test seam, see use_probe().
	 *
	 * @var (\Closure(string): (array<string,mixed>|null))|null
	 */
	private static ?\Closure $probe = null;

	/**
	 * The engine probe for this request.
	 *
	 * @var array{innodb:bool, mariadb:bool}|null
	 */
	private static ?array $engines = null;

	/**
	 * The runs in progress, innermost last: the ticket and the hooks waiting for its commit.
	 *
	 * `id` is zeroed while the run's hooks replay; `ticket` stays, so a run that starts then can tell it is inside a replay.
	 * `done` is true once the run's own hooks are replaying: a run that starts then no longer hands its hooks to this one.
	 *
	 * `open` is true while the run's own transaction is open, from `SET autocommit = 0` to COMMIT or ROLLBACK.
	 *
	 * `ends` holds the on_end() callbacks.
	 *
	 * @var list<array{id:int, ticket:int, done:bool, open:bool, queue:list<array{0:non-empty-string, 1:list<mixed>}>, ends:list<callable>}>
	 */
	private static array $stack = array();

	/**
	 * Whether shutdown_rollback() is hooked for this request.
	 *
	 * @var bool
	 */
	private static bool $shutdown_registered = false;

	/**
	 * The `query` filter guarded() has attached while the writes run.
	 *
	 * @var \Closure|null
	 */
	private static ?\Closure $watch = null;

	/**
	 * Replaces the database probes. Null restores them, and either way the request's cached engine answer is dropped.
	 *
	 * The closure is called with 'engines' and returns `array( 'engines' => list of ENGINE values (null for NULL) or null on a
	 * failed query, 'version' => the VERSION() string or null )`; and with 'session' and returns
	 * `array( 'autocommit' => int|null, 'in_transaction' => int|null )`, where null autocommit is a failed query.
	 *
	 * @internal For tests only.
	 * @param (\Closure(string): (array<string,mixed>|null))|null $probe The probe.
	 */
	public static function use_probe( ?\Closure $probe ): void {
		self::$probe   = $probe;
		self::$engines = null;
		self::$stack   = array();
	}

	/** True while a write for the ticket runs inside run(): hooks that must wait for the commit go to defer(). */
	public static function deferring( int $ticket_id ): bool {
		foreach ( self::$stack as $run ) {
			if ( $run['id'] === $ticket_id ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Holds an action until the innermost run() has committed (or, without a transaction, until its write is done).
	 * It then runs as `do_action_ref_array( $tag, $args )`. Dropped when the transaction rolls back. Outside run() it
	 * runs at once.
	 *
	 * @param non-empty-string $tag  Action name.
	 * @param array<int,mixed> $args Arguments.
	 */
	public static function defer( string $tag, array $args ): void {
		if ( array() === self::$stack ) {
			do_action_ref_array( $tag, array_values( $args ) );
			return;
		}
		self::$stack[ count( self::$stack ) - 1 ]['queue'][] = array( $tag, array_values( $args ) );
	}

	/**
	 * Runs a callback when the run for the ticket is over: in run()'s `finally`, after COMMIT or ROLLBACK, on every
	 * exit path (shutdown_rollback() included). A run inside another run's transaction waits for that outer run.
	 * Outside a run for the ticket it runs at once.
	 *
	 * @param int      $ticket_id Ticket post ID.
	 * @param callable $callback  Called without arguments.
	 */
	public static function on_end( int $ticket_id, callable $callback ): void {
		for ( $depth = count( self::$stack ) - 1; $depth >= 0; $depth-- ) {
			if ( self::$stack[ $depth ]['ticket'] !== $ticket_id ) {
				continue;
			}
			while ( $depth > 0 && ! self::$stack[ $depth - 1 ]['done'] ) {
				--$depth;
			}
			self::$stack[ $depth ]['ends'][] = $callback;
			return;
		}
		$callback();
	}

	/**
	 * Runs on_end() callbacks. One that throws is logged and does not stop the rest or replace the run's own outcome.
	 *
	 * @param int                 $ticket_id Ticket post ID, for the log.
	 * @param array<int,callable> $ends      The callbacks.
	 */
	private static function finish( int $ticket_id, array $ends ): void {
		foreach ( $ends as $end ) {
			try {
				$end();
			} catch ( \Throwable $e ) {
				self::log( $ticket_id, $e, 'a callback failed at the end of a ticket write' );
			}
		}
	}

	/**
	 * Claims the version and runs the write, committed together when the database allows it.
	 *
	 * @param int      $ticket_id Ticket post ID.
	 * @param int      $expected  The version the caller read.
	 * @param callable $write     The field writes; its return value comes back as `result`.
	 * @return array{won: bool, result: mixed} `won` false means the claim lost (409) and `$write` did not run, or its work was rolled back.
	 * @throws \RuntimeException On any database failure or a failed verify (already logged by ticket ID); nothing was committed.
	 * @throws HookFailedAfterCommit When the change is stored but a deferred hook's listener threw. It is a \RuntimeException: catch it first.
	 */
	public static function run( int $ticket_id, int $expected, callable $write ): array {
		foreach ( self::$stack as $run ) {
			if ( $run['id'] === $ticket_id ) {
				return array(
					'won'    => true,
					'result' => $write(),
				); // Nested: the outer run owns the claim and the commit.
			}
		}
		$meta_id       = TicketVersion::prepare_row( $ticket_id );
		$tx            = self::use_transaction( $ticket_id );
		$depth         = count( self::$stack );
		$owned         = ! self::replaying( $ticket_id ); // During this ticket's own replay the claim belongs to that run; any other claim still held is a leak, and this run clears it.
		self::$stack[] = array(
			'id'     => $ticket_id,
			'ticket' => $ticket_id,
			'done'   => false,
			'open'   => false,
			'queue'  => array(),
			'ends'   => array(),
		);
		try {
			return $tx
				? self::run_in_transaction( $ticket_id, $expected, $meta_id, $write, $depth )
				: self::run_plain( $ticket_id, $expected, $meta_id, $write, $depth );
		} finally {
			if ( $owned ) {
				TicketVersion::release( $ticket_id );
			}
			$ends = self::$stack[ $depth ]['ends'] ?? array();
			array_splice( self::$stack, $depth );
			self::finish( $ticket_id, $ends );
		}
	}

	/** True while the hooks of a run for this ticket are replaying (a listener starting a run now must not release that run's claim). */
	private static function replaying( int $ticket_id ): bool {
		foreach ( self::$stack as $run ) {
			if ( $run['ticket'] === $ticket_id && $run['done'] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * The transactional path: steps 3 to 6.
	 *
	 * @param int      $ticket_id Ticket post ID.
	 * @param int      $expected  The version the caller read.
	 * @param int      $meta_id   The canonical row from prepare_row().
	 * @param callable $write     The field writes.
	 * @param int      $depth     This run's place in the stack.
	 * @return array{won: bool, result: mixed}
	 * @throws \RuntimeException On any database failure; everything was rolled back.
	 * @throws HookFailedAfterCommit When the change is committed but a deferred hook's listener threw.
	 */
	private static function run_in_transaction( int $ticket_id, int $expected, int $meta_id, callable $write, int $depth ): array {
		$lost   = false;
		$wrote  = false;
		$result = null;
		if ( ! self::$shutdown_registered ) {
			self::$shutdown_registered = true;
			add_action( 'shutdown', array( self::class, 'shutdown_rollback' ), PHP_INT_MIN ); // First, so other shutdown listeners find autocommit on.
		}
		try {
			self::$stack[ $depth ]['open'] = true;
			self::statement( 'SET autocommit = 0' );
			if ( TicketVersion::claim( $ticket_id, $expected, $meta_id, false ) ) {
				$wrote  = true;
				$result = self::guarded( $write );
				$lost   = ! self::claim_still_ours( $ticket_id, $meta_id, $expected );
			} else {
				$lost = true;
			}
			if ( $lost ) {
				self::statement( 'ROLLBACK' );
				self::autocommit_on( $ticket_id );
			} else {
				self::statement( 'COMMIT' );
				self::autocommit_on( $ticket_id );
				self::clean_caches( $ticket_id ); // A reader may have cached the old rows while the transaction was open.
			}
			self::$stack[ $depth ]['open'] = false;
		} catch ( \Throwable $e ) {
			self::abandon( $ticket_id, $depth, $e );
			throw new \RuntimeException( 'Ticket write transaction failed.', 0, $e ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- The cause is chained for callers and logged by abandon() as class and file:line, never printed.
		}
		if ( $lost ) {
			self::after_loss( $ticket_id, $wrote );
			return array(
				'won'    => false,
				'result' => null,
			);
		}
		$outcome = array(
			'won'    => true,
			'result' => $result,
		);
		$failure = self::replay( $depth );
		if ( null !== $failure ) {
			throw new HookFailedAfterCommit( $ticket_id, $outcome, $failure ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carried for callers, never printed.
		}
		return $outcome;
	}

	/**
	 * The path without a transaction: the 4.2.2 claim, then the writes, with the hooks held until they are done.
	 *
	 * @param int      $ticket_id Ticket post ID.
	 * @param int      $expected  The version the caller read.
	 * @param int      $meta_id   The canonical row from prepare_row().
	 * @param callable $write     The field writes.
	 * @param int      $depth     This run's place in the stack.
	 * @return array{won: bool, result: mixed}
	 * @throws HookFailedAfterCommit When the writes are stored but a deferred hook's listener threw.
	 * @throws \Throwable A database failure in the claim, or whatever the write threw.
	 */
	private static function run_plain( int $ticket_id, int $expected, int $meta_id, callable $write, int $depth ): array {
		if ( ! TicketVersion::claim( $ticket_id, $expected, $meta_id ) ) {
			return array(
				'won'    => false,
				'result' => null,
			);
		}
		try {
			$result = $write();
		} catch ( \Throwable $e ) {
			// What was written stays written, so its hooks run. The write's error stands: a listener failure here is only logged.
			self::replay( $depth );
			throw $e;
		}
		$outcome = array(
			'won'    => true,
			'result' => $result,
		);
		$failure = self::replay( $depth );
		if ( null !== $failure ) {
			throw new HookFailedAfterCommit( $ticket_id, $outcome, $failure ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Carried for callers, never printed.
		}
		return $outcome;
	}

	/**
	 * Runs the field writes and fails when a statement in them ended the transaction (see statement_failed()).
	 *
	 * A server-side rollback (deadlock 1213) or a lock wait timeout (1205) does not throw: $wpdb records it and the
	 * next statement carries on, outside the claim. The version value alone cannot tell: a rival that claimed the same
	 * version can leave `expected + 1` in the row. So the `query` filter (it runs before core clears the error) records
	 * such an error left by the previous statement, and the last statement is checked after the writes.
	 *
	 * @param callable $write The field writes.
	 * @return mixed What $write returns.
	 * @throws \RuntimeException When a statement in the writes failed.
	 */
	private static function guarded( callable $write ) {
		$errored     = false;
		self::$watch = static function ( $query ) use ( &$errored ) {
			if ( self::statement_failed() ) {
				$errored = true;
			}
			return $query;
		};
		add_filter( 'query', self::$watch, PHP_INT_MAX );
		try {
			$result = $write();
		} finally {
			self::unwatch();
		}
		if ( $errored || self::statement_failed() ) {
			self::fail();
		}
		return $result;
	}

	/** Removes guarded()'s `query` filter, if attached. */
	private static function unwatch(): void {
		if ( null !== self::$watch ) {
			remove_filter( 'query', self::$watch, PHP_INT_MAX );
			self::$watch = null;
		}
	}

	/**
	 * True when the last statement ended or broke the transaction: deadlock 1213, lock wait timeout 1205, server gone 2006
	 * or connection lost 2013. Any other statement error is left to the code that ran it, as in 4.2.2 (a listener's failing
	 * SELECT, a core write that WordPress already turns into a WP_Error); the version check is the backstop for the rest.
	 * The error number comes from the connection (`$wpdb->dbh->errno`, which keeps the last statement's value until the next
	 * one runs). Without such a link there is no number, so nothing aborts: only the version check applies.
	 */
	private static function statement_failed(): bool {
		global $wpdb;
		$link = $wpdb->dbh ?? null;
		if ( ! is_object( $link ) || ! isset( $link->errno ) ) {
			return false;
		}
		return in_array( (int) $link->errno, array( 1213, 1205, 2006, 2013 ), true );
	}

	/**
	 * The read after the writes: the claimed row is still the lowest and still holds the version this claim made.
	 *
	 * @return bool False when another row is now the lowest (a late duplicate: the claim lost).
	 * @throws \RuntimeException When the read failed or the version is not expected + 1: the transaction did not survive.
	 */
	private static function claim_still_ours( int $ticket_id, int $meta_id, int $expected ): bool {
		global $wpdb;
		self::clear_error();
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT meta_id, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC LIMIT 1", $ticket_id, TicketVersion::META_KEY ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared inline.
		if ( self::failed() || ! is_object( $row ) ) {
			self::fail();
		}
		if ( (int) ( $row->meta_id ?? 0 ) !== $meta_id ) {
			return false;
		}
		if ( (string) ( $expected + 1 ) !== (string) ( $row->meta_value ?? '' ) ) {
			self::fail();
		}
		return true;
	}

	/** A claim that lost: its hooks never run (the finished run is dropped). After writes, undo what they left in caches and reconcile the duplicate rows, outside the rolled-back transaction. */
	private static function after_loss( int $ticket_id, bool $wrote ): void {
		if ( ! $wrote ) {
			return;
		}
		self::clean_caches( $ticket_id );
		try {
			TicketVersion::reconcile( $ticket_id );
		} catch ( \RuntimeException $e ) {
			return; // Logged where it was thrown; the next prepare_row() reduces the rows again.
		}
	}

	/** Rolls back after a failure and logs the cause. */
	private static function abandon( int $ticket_id, int $depth, \Throwable $cause ): void {
		if ( isset( self::$stack[ $depth ] ) ) {
			self::$stack[ $depth ]['queue'] = array();
			self::$stack[ $depth ]['open']  = false;
		}
		self::rollback( $ticket_id );
		self::clean_caches( $ticket_id );
		self::log( $ticket_id, $cause );
	}

	/**
	 * Rolls back a transaction that `exit` or `die` left open inside run(): no `catch` or `finally` ran, so
	 * autocommit is still off and every later write of the request would be discarded. Deferred hooks are dropped.
	 * With no transaction open (no run, MyISAM, or an exit in a hook replayed after COMMIT) there is nothing to roll
	 * back. Either way the on_end() callbacks still waiting run last.
	 *
	 * @internal Public only for add_action().
	 */
	public static function shutdown_rollback(): void {
		$runs = self::$stack;
		foreach ( self::$stack as $depth => $run ) {
			if ( ! $run['open'] ) {
				continue;
			}
			$abandoned   = array_slice( self::$stack, $depth ); // The open run and the runs nested in its transaction.
			self::$stack = array();
			self::unwatch(); // The `finally` in guarded() never ran.
			self::rollback( $run['ticket'] );
			foreach ( $abandoned as $lost ) {
				TicketVersion::release( $lost['ticket'] );
				self::clean_caches( $lost['ticket'] );
				// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the only trace of an abandoned write. ID only.
				error_log( sprintf( 'SWH: ticket write abandoned at shutdown (ticket %d); rolled back.', $lost['ticket'] ) );
			}
			break;
		}
		self::$stack = array();
		foreach ( $runs as $run ) {
			self::finish( $run['ticket'], $run['ends'] );
		}
	}

	/** ROLLBACK and back to autocommit: best effort, because the connection may be gone. A rollback that fails closes the connection and opens a new one. */
	private static function rollback( int $ticket_id ): void {
		global $wpdb;
		$wpdb->last_error = '';
		if ( false === $wpdb->query( 'ROLLBACK' ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			// Without a rollback, `SET autocommit = 1` would COMMIT the half-written transaction: drop the connection instead.
			$wpdb->close();
			if ( true !== $wpdb->db_connect( false ) ) {
				self::log( $ticket_id ); // A dead $wpdb must not stay silent.
			}
		} else {
			$wpdb->query( 'SET autocommit = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	private static function clean_caches( int $ticket_id ): void {
		wp_cache_delete( $ticket_id, 'post_meta' );
		clean_post_cache( $ticket_id );
		clean_object_term_cache( $ticket_id, 'helpdesk_ticket' );
	}

	/**
	 * Runs the hooks the finished run held. The queue is taken first, so a listener that calls defer() does not add to it.
	 *
	 * A run for another ticket inside this one (the session is in the outer transaction, so it took the plain path) hands
	 * its hooks to the outer run instead: they run after the outer COMMIT and are dropped if the outer rolls back.
	 * The data is already stored, so a listener that throws does not stop the hooks queued after its own (the callbacks
	 * left on that same action are skipped, as in core). The first error is logged once and returned to the caller.
	 *
	 * @return \Throwable|null The first listener error.
	 */
	private static function replay( int $depth ): ?\Throwable {
		$queue = self::$stack[ $depth ]['queue'] ?? array();
		if ( isset( self::$stack[ $depth ] ) ) {
			self::$stack[ $depth ]['queue'] = array();
			if ( $depth > 0 && ! self::$stack[ $depth - 1 ]['done'] ) {
				foreach ( $queue as $hook ) {
					self::$stack[ $depth - 1 ]['queue'][] = $hook;
				}
				return null;
			}
			self::$stack[ $depth ]['id']   = 0; // deferring() is false while the listeners run: they act after the commit.
			self::$stack[ $depth ]['done'] = true;
		}
		$failure = null;
		foreach ( $queue as $hook ) {
			try {
				do_action_ref_array( $hook[0], $hook[1] );
			} catch ( \Throwable $e ) {
				$failure = $failure ?? $e;
			}
		}
		if ( null !== $failure ) {
			self::log( self::$stack[ $depth ]['ticket'] ?? 0, $failure, 'a listener failed after the ticket was saved' );
		}
		return $failure;
	}

	/**
	 * One transaction statement; a failure is a failure of the whole run.
	 *
	 * @param string $sql A fixed statement.
	 * @throws \RuntimeException When the statement failed.
	 */
	private static function statement( string $sql ): void {
		global $wpdb;
		self::clear_error();
		$done = $wpdb->query( $sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- A fixed statement.
		if ( false === $done || self::failed() ) {
			throw new \RuntimeException( 'Ticket write transaction failed.' );
		}
	}

	/** Back to autocommit after a COMMIT or ROLLBACK that worked. The work is done either way, so a failure here is logged, not thrown. */
	private static function autocommit_on( int $ticket_id ): void {
		global $wpdb;
		self::clear_error();
		if ( false === $wpdb->query( 'SET autocommit = 1' ) || self::failed() ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			self::log( $ticket_id );
		}
	}

	/**
	 * Throws: the transaction cannot be trusted (the caller logs the ticket ID when it rolls back).
	 *
	 * @return never
	 * @throws \RuntimeException Always.
	 */
	private static function fail(): void {
		throw new \RuntimeException( 'Ticket write transaction failed.' );
	}

	/** Logs the ticket ID and, when known, where the failure came from: class and file:line only, never the message (it may hold customer data). */
	private static function log( int $ticket_id, ?\Throwable $cause = null, string $what = 'ticket transaction failed' ): void {
		$where = null === $cause ? '' : ' Cause: ' . get_class( $cause ) . ' at ' . basename( $cause->getFile() ) . ':' . $cause->getLine() . '.';
		// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Intentional; the only trace of a failed ticket transaction. ID, class and file:line only.
		error_log( 'Simple WP Helpdesk: ' . $what . ' (ticket ' . $ticket_id . ').' . $where );
	}

	private static function clear_error(): void {
		global $wpdb;
		if ( isset( $wpdb ) ) {
			$wpdb->last_error = '';
		}
	}

	private static function failed(): bool {
		global $wpdb;
		return isset( $wpdb ) && '' !== (string) $wpdb->last_error;
	}

	/** Step 2: the filter allows it, the tables are InnoDB, and nobody else holds the session's transaction. */
	private static function use_transaction( int $ticket_id ): bool {
		/**
		 * Filters whether a ticket write commits together with its version claim in one database transaction.
		 *
		 * False restores the 4.2.2 order: the claim, then autocommitted writes (a write error is still reported as a failure, and the writes made before it are kept).
		 *
		 * @since 4.2.3
		 * @param bool $use       Default true.
		 * @param int  $ticket_id Ticket post ID.
		 */
		if ( true !== (bool) apply_filters( 'swh_ticket_write_transactions', true, $ticket_id ) ) {
			return false;
		}
		if ( wp_installing() || defined( 'WP_IMPORTING' ) ) {
			return false;
		}
		$engines = self::engines();
		if ( null === $engines || ! $engines['innodb'] ) {
			return false;
		}
		return self::session_is_free( $engines['mariadb'] );
	}

	/**
	 * Whether the four tables are InnoDB, and whether the server is MariaDB; cached for the request and for a day.
	 * A failed or short probe gives null and caches nothing, so the next request asks again.
	 *
	 * @return array{innodb:bool, mariadb:bool}|null
	 */
	private static function engines(): ?array {
		if ( null !== self::$engines ) {
			return self::$engines;
		}
		$cached = get_transient( self::TRANSIENT );
		if ( is_array( $cached ) && isset( $cached['innodb'], $cached['mariadb'] ) ) {
			self::$engines = array(
				'innodb'  => (bool) $cached['innodb'],
				'mariadb' => (bool) $cached['mariadb'],
			);
			return self::$engines;
		}
		$probed = self::probe_engines();
		if ( null === $probed ) {
			return null;
		}
		set_transient( self::TRANSIENT, $probed, DAY_IN_SECONDS );
		self::$engines = $probed;
		return $probed;
	}

	/**
	 * Asks the database which engines the four tables use and which server this is.
	 *
	 * @return array{innodb:bool, mariadb:bool}|null Null when a query failed, fewer than four tables answered, or an engine is NULL.
	 */
	private static function probe_engines(): ?array {
		global $wpdb;
		$tables = array( $wpdb->postmeta, $wpdb->posts, $wpdb->term_relationships, $wpdb->term_taxonomy );
		if ( null !== self::$probe ) {
			$answer  = ( self::$probe )( 'engines' );
			$list    = is_array( $answer ) && is_array( $answer['engines'] ?? null ) ? array_values( $answer['engines'] ) : null;
			$version = is_array( $answer ) && is_string( $answer['version'] ?? null ) ? $answer['version'] : null;
		} else {
			self::clear_error();
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ( %s, %s, %s, %s )', $tables[0], $tables[1], $tables[2], $tables[3] ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$list = null;
			if ( ! self::failed() && is_array( $rows ) ) {
				$list = array();
				foreach ( $rows as $row ) {
					$row    = is_array( $row ) ? array_change_key_case( $row, CASE_UPPER ) : array();
					$list[] = isset( $row['ENGINE'] ) && is_string( $row['ENGINE'] ) ? $row['ENGINE'] : null;
				}
			}
			self::clear_error();
			$raw     = $wpdb->get_var( 'SELECT VERSION()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$version = self::failed() || ! is_string( $raw ) ? null : $raw;
		}
		if ( null === $list || null === $version || count( $list ) !== count( $tables ) ) {
			return null;
		}
		foreach ( $list as $engine ) {
			if ( null === $engine ) {
				return null;
			}
		}
		$innodb = true;
		foreach ( $list as $engine ) {
			$innodb = $innodb && is_string( $engine ) && 0 === strcasecmp( $engine, 'InnoDB' );
		}
		return array(
			'innodb'  => $innodb,
			'mariadb' => false !== stripos( $version, 'MariaDB' ),
		);
	}

	/**
	 * Whether this connection has no transaction in progress: `SET TRANSACTION READ WRITE` (no SESSION or GLOBAL) is refused
	 * with error 1568 inside an active transaction on MySQL and MariaDB, and outside one it only restates the default.
	 */
	private static function transaction_is_settable(): bool {
		global $wpdb;
		$quiet = $wpdb->suppress_errors( true );
		$done  = $wpdb->query( 'SET TRANSACTION READ WRITE' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->suppress_errors( $quiet );
		$ok = false !== $done && ! self::failed();
		self::clear_error();
		return $ok;
	}

	/**
	 * A database value as a whole number.
	 *
	 * @param mixed $value Raw value.
	 * @return int|null Null when it is not numeric.
	 */
	private static function whole( $value ): ?int {
		return is_numeric( $value ) ? (int) $value : null;
	}

	/**
	 * Whether the session can open its own transaction: autocommit is on and none is open (MariaDB only: MySQL has no @@in_transaction).
	 * Checked on every run and never cached.
	 *
	 * @param bool $mariadb True when the server is MariaDB.
	 */
	private static function session_is_free( bool $mariadb ): bool {
		global $wpdb;
		if ( null !== self::$probe ) {
			$answer   = ( self::$probe )( 'session' );
			$auto     = is_array( $answer ) ? self::whole( $answer['autocommit'] ?? null ) : null;
			$in_tx    = is_array( $answer ) ? self::whole( $answer['in_transaction'] ?? null ) : null;
			$settable = ! is_array( $answer ) || false !== ( $answer['settable'] ?? true );
		} else {
			self::clear_error();
			if ( $mariadb ) {
				$row   = $wpdb->get_row( 'SELECT @@autocommit, @@in_transaction', ARRAY_N ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$auto  = ! self::failed() && is_array( $row ) ? self::whole( $row[0] ?? null ) : null;
				$in_tx = ! self::failed() && is_array( $row ) ? self::whole( $row[1] ?? null ) : null;
			} else {
				$raw   = $wpdb->get_var( 'SELECT @@autocommit' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				$auto  = ! self::failed() ? self::whole( $raw ) : null;
				$in_tx = 0;
			}
			$settable = 1 === $auto && self::transaction_is_settable();
		}
		// Fails closed: an answer that is missing counts as "not free".
		return 1 === $auto && ( ! $mariadb || 0 === $in_tx ) && $settable;
	}
}
