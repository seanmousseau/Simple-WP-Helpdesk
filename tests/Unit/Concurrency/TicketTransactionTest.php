<?php
declare(strict_types=1);

namespace SWH\Tests\Unit\Concurrency;

use PHPUnit\Framework\TestCase;
use SWH\Concurrency\HookFailedAfterCommit;
use SWH\Concurrency\TicketTransaction;
use SWH\Concurrency\TicketVersion;
use SWH\Tests\Support\QueryFilterSpy;
use SWH\Tests\Support\TicketVersionFixtures;
use WP_Mock;

require_once dirname( __DIR__, 2 ) . '/Support/TicketVersionFixtures.php';
require_once dirname( __DIR__, 2 ) . '/Support/QueryFilterSpy.php';

/**
 * The version claim and the ticket field write commit together in one database transaction (invariant #18).
 * The SQLite stand-in proves the order of the statements and what a rollback undoes; the integration suite
 * proves it on InnoDB.
 */
final class TicketTransactionTest extends TestCase {

	use TicketVersionFixtures;

	/** @var array<string,mixed> What the engine probe answers. */
	private array $engines;

	/** @var array<string,mixed> What the session probe answers. */
	private array $session;

	/** @var list<string> The probe calls, by kind. */
	private array $probed = array();

	/** @var array<string,mixed> The transients. */
	private array $transients = array();

	/** @var list<string> Cache clean-ups, by function name. */
	private array $cleaned = array();

	/** @var list<array{0:string, 1:array<int,mixed>}> Actions the deferred hooks ran. */
	private array $actions = array();

	/** @var list<array{committed:bool, claimed:bool, deferring:bool, at:int}> What was true when each action ran. */
	private array $when = array();

	private bool $installing = false;

	/** @var callable|null Runs inside every replayed action (a listener's own work). */
	private $listener = null;

	/** @var string|null A replayed action with this name throws. */
	private ?string $throw_on = null;

	/** @var list<bool> Whether the COMMIT had run when each cache clean-up happened. */
	private array $cleaned_after_commit = array();

	protected function setUp(): void {
		$this->boot_version_db();
		TicketVersion::forget_claims();
		$this->engines    = array(
			'engines' => array( 'InnoDB', 'InnoDB', 'InnoDB', 'InnoDB' ),
			'version' => '8.0.36',
		);
		$this->session    = array(
			'autocommit'     => 1,
			'in_transaction' => 0,
			'settable'       => true,
		);
		QueryFilterSpy::reset();
		$this->cleaned_after_commit = array();
		$this->db->before_query     = function ( string $sql ): void {
			QueryFilterSpy::apply( $sql ); // Core applies the filter before it clears the last error.
		};
		$this->probed     = array();
		$this->transients = array();
		$this->cleaned    = array();
		$this->actions    = array();
		$this->when       = array();
		$this->installing = false;
		$this->listener   = null;
		$this->throw_on   = null;
		TicketTransaction::use_probe(
			function ( string $kind ): array {
				$this->probed[] = $kind;
				return 'engines' === $kind ? $this->engines : $this->session;
			}
		);
		$userfunctions = array(
			'wp_installing'           => fn() => $this->installing,
			'get_transient'           => fn( $key ) => $this->transients[ $key ] ?? false,
			'set_transient'           => function ( $key, $value ) {
				$this->transients[ $key ] = $value;
				return true;
			},
			'clean_post_cache'        => function () {
				$this->cleaned[]              = 'clean_post_cache';
				$this->cleaned_after_commit[] = in_array( 'COMMIT', $this->db->queries, true );
			},
			'clean_object_term_cache' => function () {
				$this->cleaned[] = 'clean_object_term_cache';
			},
			'do_action_ref_array'     => function ( $tag, $args ) {
				$this->actions[] = array( $tag, $args );
				$this->when[]    = array(
					'committed' => in_array( 'COMMIT', $this->db->queries, true ),
					'claimed'   => TicketVersion::claimed( 42 ),
					'deferring' => TicketTransaction::deferring( 42 ),
					'at'        => count( $this->db->queries ),
				);
				if ( null !== $this->listener ) {
					( $this->listener )( $tag );
				}
				if ( $tag === $this->throw_on ) {
					throw new \LogicException( 'listener failed' );
				}
			},
		);
		foreach ( $userfunctions as $name => $return ) {
			WP_Mock::userFunction( $name, array( 'return' => $return ) );
		}
		if ( ! defined( 'DAY_IN_SECONDS' ) ) {
			define( 'DAY_IN_SECONDS', 86400 );
		}
	}

	protected function tearDown(): void {
		QueryFilterSpy::reset();
		TicketTransaction::use_probe( null );
		$this->shut_down_version_db();
	}

	/** The statements of the last run, with the version reads and the claim named. @return list<string> */
	private function trace(): array {
		return array_map(
			static function ( string $sql ): string {
				if ( str_starts_with( $sql, 'SELECT meta_id, meta_value' ) ) {
					return str_contains( $sql, 'LIMIT 1' ) ? 'verify' : ( str_contains( $sql, 'LIMIT 2' ) ? 'read' : 'reduce-read' );
				}
				if ( str_starts_with( $sql, 'UPDATE wp_postmeta SET meta_value = meta_value + 1' ) ) {
					return 'claim';
				}
				return str_starts_with( $sql, 'UPDATE wp_posts' ) ? 'write' : $sql;
			},
			$this->db->queries
		);
	}

	/** A field write that touches only the posts table. */
	private function write(): callable {
		return function () {
			$this->db->query( "UPDATE wp_posts SET post_title = 'w' WHERE ID = 42" );
			return 'written';
		};
	}

	private function row_with_version( string $value = '3' ): void {
		$this->add_version_row( 42, $value );
		$this->db->queries = array();
	}

	public function test_a_won_claim_runs_the_write_inside_one_transaction_and_commits(): void {
		$this->row_with_version();

		$outcome = TicketTransaction::run( 42, 3, $this->write() );

		$this->assertSame(
			array(
				'won'    => true,
				'result' => 'written',
			),
			$outcome
		);
		$this->assertSame(
			array( 'read', 'SET autocommit = 0', 'claim', 'write', 'verify', 'COMMIT', 'SET autocommit = 1' ),
			$this->trace()
		);
		$this->assertSame( '4', $this->stored_version() );
		$this->assertFalse( TicketVersion::claimed( 42 ), 'The claim is released when run() ends.' );
		$this->assertSame( array( true ), $this->cleaned_after_commit, 'The caches are cleaned after the COMMIT, once.' );
	}

	public function test_a_lost_claim_rolls_back_and_runs_no_write(): void {
		$this->row_with_version();
		$ran = false;

		$outcome = TicketTransaction::run(
			42,
			2,
			function () use ( &$ran ) {
				$ran = true;
				return 'written';
			}
		);

		$this->assertSame(
			array(
				'won'    => false,
				'result' => null,
			),
			$outcome
		);
		$this->assertFalse( $ran );
		$this->assertSame( array( 'read', 'SET autocommit = 0', 'claim', 'ROLLBACK', 'SET autocommit = 1' ), $this->trace() );
		$this->assertSame( '3', $this->stored_version() );
		$this->assertFalse( TicketVersion::claimed( 42 ) );
	}

	public function test_an_exception_in_the_write_rolls_back_and_releases_the_claim(): void {
		$this->row_with_version();
		$write = function () {
			$this->db->query( "UPDATE wp_postmeta SET meta_value = '99' WHERE meta_key = '_swh_version'" );
			throw new \LogicException( 'boom' );
		};
		$thrown_at = __LINE__ - 2;

		try {
			TicketTransaction::run( 42, 3, $write );
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertInstanceOf( \LogicException::class, $e->getPrevious() );
		}

		$trace = $this->trace();
		$this->assertContains( 'ROLLBACK', $trace );
		$this->assertNotContains( 'COMMIT', $trace );
		$this->assertSame( 'SET autocommit = 1', end( $trace ) );
		$this->assertSame( '3', $this->stored_version(), 'The claim and the write are both undone.' );
		$this->assertFalse( TicketVersion::claimed( 42 ) );
		$this->assertSame( array( 'clean_post_cache', 'clean_object_term_cache' ), $this->cleaned );
		$this->assertContains( array( 'wp_cache_delete', 42, 'post_meta' ), $this->store->calls_to( 'wp_cache_delete' ) );
		$this->assertStringContainsString( 'ticket 42', $this->log() );
		$this->assertStringNotContainsString( 'boom', $this->log(), 'The log carries no message text.' );
		$this->assertStringContainsString( 'Cause: LogicException at TicketTransactionTest.php:' . $thrown_at, $this->log(), 'The cause is logged as class and file:line.' );
	}

	public function test_the_seed_runs_before_the_transaction_starts(): void {
		$seeded_at_begin        = null;
		$this->db->before_query = function ( string $sql ) use ( &$seeded_at_begin ): void {
			if ( 'SET autocommit = 0' === $sql ) {
				$seeded_at_begin = $this->version_rows( 42 );
			}
		};

		$outcome = TicketTransaction::run( 42, 1, $this->write() );

		$this->assertSame( array( '1' ), $seeded_at_begin, 'The seed row is committed before the transaction opens.' );
		$this->assertTrue( $outcome['won'] );
		$this->assertSame( '2', $this->stored_version() );
	}

	public function test_no_transaction_when_a_table_is_not_innodb(): void {
		$this->engines['engines'] = array( 'InnoDB', 'MyISAM', 'InnoDB', 'InnoDB' );
		$this->row_with_version();

		$outcome = TicketTransaction::run( 42, 3, $this->write() );

		$this->assertTrue( $outcome['won'] );
		$this->assertSame( array( 'read', 'claim', 'read', 'write' ), $this->trace(), 'The 4.2.2 path: the claim, its confirming read, then the writes.' );
		$this->assertSame(
			array(
				'innodb'  => false,
				'mariadb' => false,
			),
			$this->transients['swh_tx_innodb']
		);
	}

	public function test_no_transaction_when_the_probe_fails_and_the_failure_is_not_cached(): void {
		$this->engines['engines'] = null;
		$this->row_with_version();

		$first = TicketTransaction::run( 42, 3, $this->write() );

		$this->assertTrue( $first['won'] );
		$this->assertNotContains( 'SET autocommit = 0', $this->trace() );
		$this->assertArrayNotHasKey( 'swh_tx_innodb', $this->transients, 'A failed probe is not cached.' );

		// A short answer and a NULL engine are failures too.
		foreach ( array( array( 'InnoDB', 'InnoDB', 'InnoDB' ), array( 'InnoDB', null, 'InnoDB', 'InnoDB' ) ) as $answer ) {
			$this->engines['engines'] = $answer;
			TicketTransaction::run( 42, (int) $this->stored_version(), $this->write() );
			$this->assertArrayNotHasKey( 'swh_tx_innodb', $this->transients );
		}

		// The next request asks again.
		$this->engines['engines'] = array( 'InnoDB', 'InnoDB', 'InnoDB', 'InnoDB' );
		$this->db->queries        = array();
		TicketTransaction::run( 42, (int) $this->stored_version(), $this->write() );
		$this->assertContains( 'SET autocommit = 0', $this->trace() );
	}

	public function test_the_engine_probe_is_cached_in_the_transient(): void {
		$this->row_with_version();

		TicketTransaction::run( 42, 3, $this->write() );
		TicketTransaction::run( 42, 4, $this->write() );
		$this->assertSame( 1, count( array_keys( $this->probed, 'engines', true ) ), 'Asked once per request.' );
		$this->assertSame(
			array(
				'innodb'  => true,
				'mariadb' => false,
			),
			$this->transients['swh_tx_innodb']
		);

		// A new request (the static cache is gone) reads the transient and does not ask the database.
		TicketTransaction::use_probe(
			function ( string $kind ): array {
				$this->probed[] = $kind;
				return 'engines' === $kind ? array(
					'engines' => null,
					'version' => null,
				) : $this->session;
			}
		);
		$this->probed      = array();
		$this->db->queries = array();
		TicketTransaction::run( 42, 5, $this->write() );
		$this->assertNotContains( 'engines', $this->probed );
		$this->assertContains( 'SET autocommit = 0', $this->trace() );
	}

	public function test_the_probe_reports_mariadb(): void {
		$this->engines['version'] = '10.11.6-MariaDB-log';
		$this->row_with_version();
		TicketTransaction::run( 42, 3, $this->write() );
		$this->assertSame(
			array(
				'innodb'  => true,
				'mariadb' => true,
			),
			$this->transients['swh_tx_innodb']
		);
	}

	public function test_no_transaction_when_autocommit_is_off(): void {
		$this->session['autocommit'] = 0;
		$this->row_with_version();

		$outcome = TicketTransaction::run( 42, 3, $this->write() );

		$this->assertTrue( $outcome['won'] );
		$this->assertNotContains( 'SET autocommit = 0', $this->trace() );
		$this->assertNotContains( 'COMMIT', $this->trace() );
	}

	public function test_the_session_is_checked_on_every_run_and_never_cached(): void {
		$this->row_with_version();
		TicketTransaction::run( 42, 3, $this->write() );
		TicketTransaction::run( 42, 4, $this->write() );
		$this->assertSame( 2, count( array_keys( $this->probed, 'session', true ) ) );
	}

	public function test_no_transaction_inside_a_mariadb_transaction(): void {
		$this->engines['version']        = '10.6.0-MariaDB';
		$this->session['in_transaction'] = 1;
		$this->row_with_version();

		$outcome = TicketTransaction::run( 42, 3, $this->write() );

		$this->assertTrue( $outcome['won'] );
		$this->assertNotContains( 'SET autocommit = 0', $this->trace() );
		$this->assertNotContains( 'COMMIT', $this->trace() );
	}

	public function test_no_transaction_while_wordpress_is_installing(): void {
		$this->installing = true;
		$this->row_with_version();
		TicketTransaction::run( 42, 3, $this->write() );
		$this->assertNotContains( 'SET autocommit = 0', $this->trace() );
		$this->assertSame( array(), $this->probed, 'Nothing is probed when the answer is already no.' );
	}

	public function test_the_filter_false_restores_the_4_2_2_path(): void {
		WP_Mock::onFilter( 'swh_ticket_write_transactions' )->with( true, 42 )->reply( false );
		$this->row_with_version();

		$outcome = TicketTransaction::run( 42, 3, $this->write() );

		$this->assertTrue( $outcome['won'] );
		$this->assertSame( array( 'read', 'claim', 'read', 'write' ), $this->trace(), 'The claim first, then autocommitted writes, no transaction statement.' );
		$this->assertSame( '4', $this->stored_version() );
	}

	public function test_a_nested_run_opens_no_second_transaction(): void {
		$this->row_with_version();
		$inner = null;

		$outcome = TicketTransaction::run(
			42,
			3,
			function () use ( &$inner ) {
				$inner = TicketTransaction::run( 42, 4, $this->write() );
				return 'outer';
			}
		);

		$trace = $this->trace();
		$this->assertSame( 1, count( array_keys( $trace, 'SET autocommit = 0', true ) ) );
		$this->assertSame( 1, count( array_keys( $trace, 'COMMIT', true ) ) );
		$this->assertSame(
			array(
				'won'    => true,
				'result' => 'written',
			),
			$inner
		);
		$this->assertSame( 'outer', $outcome['result'] );
		$this->assertSame( '4', $this->stored_version(), 'The nested run claimed nothing.' );
	}

	public function test_a_verify_mismatch_rolls_back_and_throws(): void {
		$this->row_with_version();
		$write = function () {
			// The server rolled the claim back under us (deadlock): the row shows the old version again.
			$this->db->query( "UPDATE wp_postmeta SET meta_value = '3' WHERE meta_key = '_swh_version'" );
		};

		$this->expectException( \RuntimeException::class );
		try {
			TicketTransaction::run( 42, 3, $write );
		} finally {
			$this->assertContains( 'verify', $this->trace() );
			$this->assertContains( 'ROLLBACK', $this->trace() );
			$this->assertNotContains( 'COMMIT', $this->trace() );
			$this->assertSame( '3', $this->stored_version() );
			$this->assertFalse( TicketVersion::claimed( 42 ) );
		}
	}

	public function test_a_verify_on_another_row_is_a_lost_claim(): void {
		$this->add_version_row( 42, '3', 50 );
		$this->db->queries      = array();
		$this->db->before_query = function ( string $sql ): void {
			if ( 'SET autocommit = 0' === $sql ) {
				$this->db->before_query = null;
				$this->add_version_row( 42, '3', 40 ); // A lower row that committed late, as another process's seed would.
			}
		};
		$wrote                  = false;

		$outcome = TicketTransaction::run(
			42,
			3,
			function () use ( &$wrote ) {
				$wrote = true;
				return 'written';
			}
		);

		$this->assertSame(
			array(
				'won'    => false,
				'result' => null,
			),
			$outcome,
			'A claim that landed on a duplicate row loses.'
		);
		$this->assertTrue( $wrote );
		$trace = $this->trace();
		$this->assertNotContains( 'COMMIT', $trace );
		$this->assertLessThan( array_search( 'ROLLBACK', $trace, true ), array_search( 'verify', $trace, true ) );
		$this->assertSame( array( '3' ), $this->version_rows( 42 ), 'The claim is undone and the duplicate is reduced to the lowest row.' );
		$this->assertSame( array( 'clean_post_cache', 'clean_object_term_cache' ), $this->cleaned );
		$this->assertFalse( TicketVersion::claimed( 42 ) );
	}

	public function test_the_duplicates_are_reduced_after_the_rollback_not_inside_the_transaction(): void {
		$this->add_version_row( 42, '3', 50 );
		$this->db->queries      = array();
		$this->db->before_query = function ( string $sql ): void {
			if ( 'SET autocommit = 0' === $sql ) {
				$this->db->before_query = null;
				$this->add_version_row( 42, '3', 40 );
			}
		};

		TicketTransaction::run( 42, 3, $this->write() );

		$trace    = $this->trace();
		$rollback = array_search( 'ROLLBACK', $trace, true );
		$this->assertIsInt( $rollback );
		$reads = array_keys( $trace, 'reduce-read', true );
		$this->assertNotSame( array(), $reads, 'The rows were reduced.' );
		$this->assertGreaterThan( $rollback, min( $reads ), 'The reduction runs after the ROLLBACK, so it is not rolled back with the claim.' );
	}

	public function test_hooks_deferred_in_the_write_run_after_the_commit_and_while_the_claim_is_held(): void {
		$this->row_with_version();
		$during = array();
		$write  = function () use ( &$during ) {
			$during[] = TicketTransaction::deferring( 42 );
			TicketTransaction::defer( 'swh_ticket_status_changed', array( 42, 'open', 'closed' ) );
			$during[] = $this->actions;
		};
		TicketTransaction::run( 42, 3, $write );

		$this->assertTrue( $during[0] );
		$this->assertSame( array(), $during[1], 'Nothing ran inside the transaction.' );
		$this->assertSame( array( array( 'swh_ticket_status_changed', array( 42, 'open', 'closed' ) ) ), $this->actions );
		$this->assertSame(
			array(
				array(
					'committed' => true,
					'claimed'   => true,
					'deferring' => false,
				),
			),
			array_map(
				static fn( array $w ): array => array(
					'committed' => $w['committed'],
					'claimed'   => $w['claimed'],
					'deferring' => $w['deferring'],
				),
				$this->when
			),
			'Listeners run after the COMMIT, still seeing the claim.'
		);
		$this->assertFalse( TicketTransaction::deferring( 42 ), 'Nothing is deferred once run() ended.' );
	}

	public function test_hooks_deferred_in_a_rolled_back_write_never_run(): void {
		$this->row_with_version();
		$write = function () {
			TicketTransaction::defer( 'swh_ticket_status_changed', array( 42 ) );
			throw new \LogicException( 'boom' );
		};

		try {
			TicketTransaction::run( 42, 3, $write );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( array(), $this->actions );
			return;
		}
		$this->fail( 'A RuntimeException was expected.' );
	}

	public function test_without_a_transaction_hooks_run_after_the_write_also_when_it_throws(): void {
		$this->engines['engines'] = array( 'MyISAM', 'MyISAM', 'MyISAM', 'MyISAM' );
		$this->row_with_version();
		$write = function () {
			TicketTransaction::defer( 'swh_ticket_status_changed', array( 42 ) );
			throw new \LogicException( 'boom' );
		};

		$this->expectException( \LogicException::class );
		try {
			TicketTransaction::run( 42, 3, $write );
		} finally {
			$this->assertSame( array( array( 'swh_ticket_status_changed', array( 42 ) ) ), $this->actions, 'The writes that happened cannot be undone, so their hooks run.' );
			$this->assertFalse( TicketVersion::claimed( 42 ) );
		}
	}

	/** Loads the helpers a hook-raising write calls. */
	private function load_helpers(): void {
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
	}

	public function test_deferred_hooks_run_after_commit_in_order(): void {
		$this->load_helpers();
		$this->row_with_version();
		TicketTransaction::run(
			42,
			3,
			function () {
				swh_do_ticket_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
				$this->db->query( "UPDATE wp_posts SET post_title = 'later' WHERE ID = 42" );
				swh_do_ticket_action( 'swh_ticket_closed', 42, 'Open' );
				swh_do_ticket_action( 'swh_ticket_assigned', 42, 0, 7 );
			}
		);

		$this->assertSame(
			array(
				array( 'swh_ticket_status_changed', array( 42, 'Open', 'Closed' ) ),
				array( 'swh_ticket_closed', array( 42, 'Open' ) ),
				array( 'swh_ticket_assigned', array( 42, 0, 7 ) ),
			),
			$this->actions,
			'Replayed in the order they were raised.'
		);
		$commit = array_search( 'COMMIT', $this->db->queries, true );
		$this->assertIsInt( $commit );
		$write = array_search( "UPDATE wp_posts SET post_title = 'later' WHERE ID = 42", $this->db->queries, true );
		$this->assertIsInt( $write );
		foreach ( $this->when as $when ) {
			$this->assertGreaterThan( $commit, $when['at'] - 1, 'Every hook ran after the COMMIT statement.' );
			$this->assertGreaterThan( $write, $when['at'] - 1, 'And after the later write.' );
		}
	}

	public function test_a_rolled_back_write_fires_no_hook(): void {
		$this->load_helpers();
		$this->row_with_version();
		try {
			TicketTransaction::run(
				42,
				3,
				function () {
					swh_do_ticket_action( 'swh_ticket_closed', 42, 'Open' );
					throw new \LogicException( 'boom' );
				}
			);
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( array(), $this->actions );
		}
	}

	public function test_a_lost_claim_fires_no_hook(): void {
		$this->load_helpers();
		$this->row_with_version();
		$outcome = TicketTransaction::run(
			42,
			1, // Stale: the row holds 3.
			function () {
				swh_do_ticket_action( 'swh_ticket_closed', 42, 'Open' );
			}
		);
		$this->assertFalse( $outcome['won'] );
		$this->assertSame( array(), $this->actions );
	}

	public function test_hooks_are_not_deferred_without_a_claim(): void {
		$this->load_helpers();
		WP_Mock::expectAction( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
		swh_do_ticket_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
		$this->assertSame( array(), $this->actions, 'Nothing was queued.' );
		$this->assertTrue( true ); // The expectation above is verified at tear-down.
	}

	public function test_hooks_of_another_ticket_are_not_deferred(): void {
		$this->load_helpers();
		$this->row_with_version();
		WP_Mock::expectAction( 'swh_ticket_closed', 99, 'Open' );
		TicketTransaction::run(
			42,
			3,
			function () {
				swh_do_ticket_action( 'swh_ticket_closed', 99, 'Open' );
			}
		);
		$this->assertSame( array(), $this->actions );
	}

	public function test_a_myisam_write_that_throws_still_fires_the_hooks_of_what_it_stored(): void {
		$this->load_helpers();
		$this->engines['engines'] = array( 'MyISAM', 'MyISAM', 'MyISAM', 'MyISAM' );
		$this->row_with_version();
		try {
			TicketTransaction::run(
				42,
				3,
				function () {
					swh_do_ticket_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
					throw new \LogicException( 'boom' );
				}
			);
			$this->fail( 'The write threw.' );
		} catch ( \LogicException $e ) {
			$this->assertSame( array( array( 'swh_ticket_status_changed', array( 42, 'Open', 'Closed' ) ) ), $this->actions );
		}
	}

	/** Two hooks queued by one write; the first listener throws. */
	private function run_with_two_hooks(): HookFailedAfterCommit {
		$this->load_helpers();
		$this->row_with_version();
		$this->throw_on = 'swh_ticket_status_changed';
		try {
			TicketTransaction::run(
				42,
				3,
				function () {
					swh_do_ticket_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
					swh_do_ticket_action( 'swh_ticket_closed', 42, 'Open' );
					return 'written';
				}
			);
		} catch ( HookFailedAfterCommit $e ) {
			return $e;
		}
		$this->fail( 'The listener failure must be reported.' );
	}

	public function test_replay_runs_every_hook_when_one_throws(): void {
		$e = $this->run_with_two_hooks();

		$this->assertSame( array( 'swh_ticket_status_changed', 'swh_ticket_closed' ), array_column( $this->actions, 0 ), 'The later hook still runs.' );
		$this->assertSame(
			array(
				'won'    => true,
				'result' => 'written',
			),
			$e->outcome()
		);
		$this->assertSame( 42, $e->ticket_id() );
		$this->assertInstanceOf( \LogicException::class, $e->getPrevious() );
		$this->assertSame( 'listener failed', $e->getPrevious()->getMessage() );
		$this->assertContains( 'COMMIT', $this->db->queries, 'The data is committed.' );
		$this->assertNotContains( 'ROLLBACK', $this->db->queries );
		$this->assertSame( '4', $this->stored_version() );
		$this->assertFalse( TicketVersion::claimed( 42 ), 'The claim is released even though a listener threw.' );
	}

	public function test_a_hook_failure_is_logged_once_with_the_ticket_id(): void {
		$this->listener = static function (): void {
			throw new \LogicException( 'customer secret' );
		};
		$this->run_with_two_hooks();

		$this->assertSame( 1, substr_count( $this->log(), 'ticket 42' ), 'One line, however many listeners failed.' );
		$this->assertStringContainsString( 'Cause: LogicException at TicketTransactionTest.php:', $this->log() );
		$this->assertStringNotContainsString( 'customer secret', $this->log() );
	}

	public function test_a_direct_run_caller_still_sees_the_exception(): void {
		$this->assertInstanceOf( \RuntimeException::class, $this->run_with_two_hooks() );
	}

	public function test_a_listener_failure_after_a_failed_plain_write_does_not_hide_the_write_error(): void {
		$this->load_helpers();
		$this->engines['engines'] = array( 'MyISAM', 'MyISAM', 'MyISAM', 'MyISAM' );
		$this->row_with_version();
		$this->throw_on = 'swh_ticket_status_changed';

		try {
			TicketTransaction::run(
				42,
				3,
				function () {
					swh_do_ticket_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
					throw new \DomainException( 'write failed' );
				}
			);
			$this->fail( 'The write threw.' );
		} catch ( \DomainException $e ) {
			$this->assertSame( 'write failed', $e->getMessage(), 'A failed write is never reported as saved.' );
		}
		$this->assertStringContainsString( 'ticket 42', $this->log(), 'The listener failure is still logged.' );
	}

	public function test_a_listener_that_runs_the_same_ticket_again_keeps_the_claim_for_the_listeners_after_it(): void {
		$this->load_helpers();
		$this->row_with_version();
		$seen           = array();
		$this->listener = function ( string $tag ) use ( &$seen ) {
			if ( 'swh_ticket_status_changed' === $tag ) {
				TicketTransaction::run( 42, (int) $this->stored_version(), $this->write() ); // A listener's own versioned write.
			}
			$seen[ $tag ] = TicketVersion::claimed( 42 );
		};
		TicketTransaction::run(
			42,
			3,
			function () {
				swh_do_ticket_action( 'swh_ticket_status_changed', 42, 'Open', 'Closed' );
				swh_do_ticket_action( 'swh_ticket_closed', 42, 'Open' );
			}
		);

		$this->assertSame(
			array(
				'swh_ticket_status_changed' => true,
				'swh_ticket_closed'         => true,
			),
			$seen,
			'The inner run did not release the outer run claim.'
		);
		$this->assertFalse( TicketVersion::claimed( 42 ), 'The outer run releases it when the replay is over.' );
	}

	public function test_a_claim_that_leaked_is_cleared_by_the_next_run(): void {
		$this->row_with_version();
		TicketVersion::claim( 42, 3 ); // A direct claim whose release never came.
		$this->assertTrue( TicketVersion::claimed( 42 ) );

		TicketTransaction::run( 42, 4, $this->write() );

		$this->assertFalse( TicketVersion::claimed( 42 ), 'A run outside any replay owns the claim, so it clears the leak.' );
	}

	public function test_a_run_for_another_ticket_inside_an_open_run_hands_its_hooks_to_the_outer_commit(): void {
		$this->load_helpers();
		$this->row_with_version();
		$this->add_version_row( 43, '5' );
		TicketTransaction::run(
			42,
			3,
			function () {
				$this->session['autocommit'] = 0; // The outer transaction is open: the inner run takes the plain path.
				TicketTransaction::run(
					43,
					5,
					function () {
						swh_do_ticket_action( 'swh_ticket_closed', 43, 'Open' );
					}
				);
				$this->assertSame( array(), $this->actions, 'The inner hooks did not run before the outer COMMIT.' );
			}
		);

		$this->assertSame( array( array( 'swh_ticket_closed', array( 43, 'Open' ) ) ), $this->actions );
		$this->assertTrue( $this->when[0]['committed'], 'They ran after the outer COMMIT.' );
	}

	public function test_a_run_for_another_ticket_inside_a_rolled_back_run_fires_no_hook(): void {
		$this->load_helpers();
		$this->row_with_version();
		$this->add_version_row( 43, '5' );
		try {
			TicketTransaction::run(
				42,
				3,
				function () {
					$this->session['autocommit'] = 0;
					TicketTransaction::run(
						43,
						5,
						function () {
							swh_do_ticket_action( 'swh_ticket_closed', 43, 'Open' );
						}
					);
					throw new \LogicException( 'boom' );
				}
			);
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( array(), $this->actions, 'The inner hooks are dropped with the outer rollback.' );
		}
	}

	public function test_defer_outside_a_run_acts_at_once(): void {
		TicketTransaction::defer( 'swh_ticket_status_changed', array( 1 ) );
		$this->assertSame( array( array( 'swh_ticket_status_changed', array( 1 ) ) ), $this->actions );
	}

	public function test_a_database_error_in_the_claim_rolls_back_and_throws(): void {
		$this->row_with_version();
		$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_postmeta' );

		try {
			TicketTransaction::run( 42, 3, $this->write() );
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->db->fails = null;
			$this->assertSame( array( 'read', 'SET autocommit = 0', 'claim', 'ROLLBACK', 'SET autocommit = 1' ), $this->trace() );
		}
	}

	public function test_a_claim_in_a_transaction_reads_the_row_once_and_the_verify_confirms_it(): void {
		$this->row_with_version();
		TicketTransaction::run( 42, 3, $this->write() );
		$this->assertCount( 2, $this->db->queries_like( 'SELECT' ), 'prepare_row() and the verify read: the claim has no read of its own inside the transaction.' );
		$this->assertCount( 1, array_keys( $this->trace(), 'claim', true ) );
	}

	public function test_a_failed_statement_inside_the_write_rolls_back_even_when_later_statements_work(): void {
		$this->row_with_version();
		$write = function () {
			$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_posts' );
			$this->db->query( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 42" ); // A deadlock victim: the server rolled back.
			$this->db->dbh   = (object) array( 'errno' => 1213 );
			$this->db->fails = null;
			$this->db->query( "UPDATE wp_posts SET post_title = 'b' WHERE ID = 42" ); // Carries on outside the claim.
		};

		try {
			TicketTransaction::run( 42, 3, $write );
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$trace = $this->trace();
			$this->assertContains( 'ROLLBACK', $trace );
			$this->assertNotContains( 'COMMIT', $trace );
			$this->assertSame( '3', $this->stored_version() );
			$this->assertSame( 1, QueryFilterSpy::$removed, 'The query filter is removed again.' );
		}
	}

	public function test_a_failed_last_statement_of_the_write_rolls_back(): void {
		$this->row_with_version();
		$write = function () {
			$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_posts' );
			$this->db->query( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 42" );
			$this->db->dbh   = (object) array( 'errno' => 1205 );
			$this->db->fails = null;
		};

		try {
			TicketTransaction::run( 42, 3, $write );
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertNotContains( 'COMMIT', $this->trace() );
			$this->assertContains( 'ROLLBACK', $this->trace() );
			$this->assertSame( '3', $this->stored_version() );
		}
	}

	public function test_a_harmless_failing_statement_inside_the_write_still_commits_and_wins(): void {
		$this->row_with_version();
		$write = function () {
			$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_posts' );
			$this->db->query( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 42" ); // A listener's failing statement, or a WP_Error write.
			$this->db->dbh   = (object) array( 'errno' => 1146 );
			$this->db->fails = null;
			$this->db->query( "UPDATE wp_posts SET post_title = 'b' WHERE ID = 42" );
			return 'carried on';
		};

		$outcome = TicketTransaction::run( 42, 3, $write );

		$this->assertSame( array( 'won' => true, 'result' => 'carried on' ), $outcome );
		$this->assertContains( 'COMMIT', $this->trace() );
		$this->assertSame( '4', $this->stored_version() );
	}

	public function test_a_harmless_error_as_the_last_statement_still_commits(): void {
		$this->row_with_version();
		$write = function () {
			$this->db->fails = fn( string $sql ): bool => str_starts_with( $sql, 'UPDATE wp_posts' );
			$this->db->query( "UPDATE wp_posts SET post_title = 'a' WHERE ID = 42" );
			$this->db->dbh   = (object) array( 'errno' => 1062 );
			$this->db->fails = null;
		};

		$this->assertTrue( TicketTransaction::run( 42, 3, $write )['won'] );
		$this->assertContains( 'COMMIT', $this->trace() );
	}

	/** @return array<string,array{0:int}> */
	public static function transaction_ending_errors(): array {
		return array(
			'deadlock'         => array( 1213 ),
			'lock wait'        => array( 1205 ),
			'server gone'      => array( 2006 ),
			'connection lost'  => array( 2013 ),
		);
	}

	/** @dataProvider transaction_ending_errors */
	public function test_an_error_that_ends_the_transaction_aborts_the_save( int $errno ): void {
		$this->row_with_version();
		$write = function () use ( $errno ) {
			$this->db->dbh = (object) array( 'errno' => $errno );
		};

		try {
			TicketTransaction::run( 42, 3, $write );
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertContains( 'ROLLBACK', $this->trace() );
			$this->assertNotContains( 'COMMIT', $this->trace() );
			$this->assertSame( '3', $this->stored_version() );
		}
	}

	public function test_without_an_error_number_nothing_aborts(): void {
		$this->row_with_version();
		$this->db->dbh = null;
		$this->assertTrue( TicketTransaction::run( 42, 3, $this->write() )['won'] );
	}

	public function test_a_reconnect_that_fails_is_logged(): void {
		$this->row_with_version();
		$this->db->fails    = fn( string $sql ): bool => 'ROLLBACK' === $sql;
		$this->db->connects = false;

		try {
			TicketTransaction::run( 42, 3, function () {
				throw new \LogicException( 'boom' );
			} );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 2, substr_count( $this->log(), 'ticket 42' ), 'The failed transaction and the dead connection are both logged.' );
		}
	}

	public function test_the_query_filter_is_removed_when_the_write_throws(): void {
		$this->row_with_version();
		try {
			TicketTransaction::run( 42, 3, function () {
				throw new \LogicException( 'boom' );
			} );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( 1, QueryFilterSpy::$removed );
		}
	}

	public function test_a_rollback_that_fails_closes_the_connection_instead_of_committing(): void {
		$this->row_with_version();
		$write = function () {
			throw new \LogicException( 'boom' );
		};
		$this->db->fails = fn( string $sql ): bool => 'ROLLBACK' === $sql;

		try {
			TicketTransaction::run( 42, 3, $write );
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertNotContains( 'SET autocommit = 1', $this->trace(), 'It would commit the half-written transaction.' );
			$this->assertSame( 1, $this->db->reconnects );
			$this->assertStringContainsString( 'ticket 42', $this->log() );
		}
	}

	public function test_a_missing_in_transaction_answer_on_mariadb_means_not_free(): void {
		$this->engines['version']        = '10.6.0-MariaDB';
		$this->session['in_transaction'] = null;
		$this->row_with_version();

		TicketTransaction::run( 42, 3, $this->write() );

		$this->assertNotContains( 'SET autocommit = 0', $this->trace() );
	}

	public function test_a_refused_set_transaction_means_a_foreign_transaction_is_open(): void {
		$this->session['settable'] = false;
		$this->row_with_version();

		$outcome = TicketTransaction::run( 42, 3, $this->write() );

		$this->assertTrue( $outcome['won'] );
		$this->assertNotContains( 'SET autocommit = 0', $this->trace() );
		$this->assertNotContains( 'COMMIT', $this->trace() );
	}

	public function test_on_end_runs_after_commit_and_after_rollback(): void {
		$this->row_with_version();
		$seen = array();
		$end  = function ( string $label ) use ( &$seen ): \Closure {
			return function () use ( &$seen, $label ): void {
				$seen[] = array( $label, in_array( 'COMMIT', $this->db->queries, true ), in_array( 'ROLLBACK', $this->db->queries, true ) );
			};
		};

		TicketTransaction::run( 42, 3, function () use ( &$seen, $end ) {
			TicketTransaction::on_end( 42, $end( 'commit' ) );
			$this->assertSame( array(), $seen, 'Held while the transaction is open.' );
		} );
		$this->assertSame( array( array( 'commit', true, false ) ), $seen );

		$seen              = array();
		$this->db->queries = array();
		try {
			TicketTransaction::run( 42, 4, function () use ( $end ) {
				TicketTransaction::on_end( 42, $end( 'rollback' ) );
				throw new \LogicException( 'boom' );
			} );
			$this->fail( 'A RuntimeException was expected.' );
		} catch ( \RuntimeException $e ) {
			$this->assertSame( array( array( 'rollback', false, true ) ), $seen );
		}
	}

	public function test_on_end_runs_when_a_listener_fails_after_the_commit(): void {
		$this->row_with_version();
		$this->throw_on = 'swh_test';
		$ended          = 0;
		try {
			TicketTransaction::run( 42, 3, function () use ( &$ended ) {
				TicketTransaction::on_end( 42, function () use ( &$ended ) {
					++$ended;
				} );
				TicketTransaction::defer( 'swh_test', array() );
			} );
			$this->fail( 'HookFailedAfterCommit was expected.' );
		} catch ( HookFailedAfterCommit $e ) {
			$this->assertSame( 1, $ended );
		}
	}

	public function test_on_end_of_a_ticket_inside_another_run_waits_for_the_outer_commit(): void {
		$this->row_with_version();
		$this->add_version_row( 43, '3' );
		$committed = null;
		TicketTransaction::run( 42, 3, function () use ( &$committed ) {
			$this->session['autocommit'] = 0; // As on a real server: the outer transaction holds the session.
			TicketTransaction::run( 43, 3, function () use ( &$committed ) {
				TicketTransaction::on_end( 43, function () use ( &$committed ) {
					$committed = in_array( 'COMMIT', $this->db->queries, true );
				} );
			} );
			$this->assertNull( $committed );
		} );
		$this->assertTrue( $committed );
	}

	public function test_on_end_runs_at_shutdown_after_the_rollback(): void {
		$this->row_with_version();
		$rolled_back = null;
		$write       = function () use ( &$rolled_back ) {
			TicketTransaction::on_end( 42, function () use ( &$rolled_back ) {
				$rolled_back = in_array( 'ROLLBACK', $this->db->queries, true );
			} );
			TicketTransaction::shutdown_rollback(); // What an `exit` here would run.
		};
		try {
			TicketTransaction::run( 42, 3, $write );
		} catch ( \RuntimeException $e ) {
			unset( $e ); // Unlike after a real `exit`, the run goes on and finds its transaction gone.
		}
		$this->assertTrue( $rolled_back );
	}

	public function test_on_end_outside_a_run_runs_at_once(): void {
		$ran = false;
		TicketTransaction::on_end( 42, function () use ( &$ran ) {
			$ran = true;
		} );
		$this->assertTrue( $ran );
	}
}
