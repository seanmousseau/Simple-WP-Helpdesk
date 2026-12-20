<?php
/**
 * The Site Health test that lists tickets with a damaged attachment list.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit\Admin;

use PHPUnit\Framework\TestCase;
use SWH\Tests\Support\TicketTablesWpdb;
use WP_Mock;

require_once dirname( __DIR__ ) . '/../Support/TicketTablesWpdb.php';

final class SiteHealthTest extends TestCase {

	private const TORN = 'a:1:{i:0;s:9:"https://example.com/up/swh-helpdesk/private-name.txt";}';

	private TicketTablesWpdb $db;

	/** @var array<string, mixed> */
	private array $options = array();

	/** @var string[] Option writes, in order. */
	private array $writes = array();

	/** When true, core has no edit link for a ticket. */
	private bool $no_link = false;

	protected function setUp(): void {
		WP_Mock::setUp();
		foreach ( array( 'helpers', 'class-ticket' ) as $file ) {
			require_once SWH_PLUGIN_DIR . "includes/$file.php";
		}
		require_once SWH_PLUGIN_DIR . 'admin/class-site-health.php';
		$this->db        = new TicketTablesWpdb();
		$GLOBALS['wpdb'] = $this->db;
		$this->options   = array();
		$this->writes    = array();
		$stubs           = array(
			'get_option'         => fn( $key, $fallback = false ) => $this->options[ $key ] ?? $fallback,
			'update_option'      => function ( $key, $value ) {
				$this->options[ $key ] = $value;
				$this->writes[]        = $key;
				return true;
			},
			'maybe_unserialize'  => fn( $v ) => is_string( $v ) && preg_match( '/^a:.*\}$/s', $v ) ? @unserialize( $v ) : $v,
			'get_post'           => function ( $id ) {
				$type = $this->db->get_col( "SELECT post_type FROM wp_posts WHERE ID = $id" );
				return array() === $type ? null : new \WP_Post(
					array(
						'ID'        => $id,
						'post_type' => (string) $type[0],
					)
				);
			},
			'get_edit_post_link' => fn( $id, $context = 'display' ) => $this->no_link ? null : 'https://example.com/wp-admin/post.php?post=' . $id . '&amp;action=edit',
			'esc_url'            => fn( $v ) => (string) $v,
			'esc_html'           => fn( $v ) => htmlspecialchars( (string) $v ),
			'esc_html__'         => fn( $v ) => htmlspecialchars( (string) $v ),
		);
		foreach ( $stubs as $name => $callback ) {
			WP_Mock::userFunction( $name, array( 'return' => $callback ) );
		}
	}

	protected function tearDown(): void {
		unset( $GLOBALS['wpdb'] );
		WP_Mock::tearDown();
	}

	private function ticket( int $id, ?string $list = null ): void {
		$this->db->run( 'INSERT INTO wp_posts VALUES (?, ?, ?, ?, ?)', array( $id, 'helpdesk_ticket', 'publish', '', '' ) );
		if ( null !== $list ) {
			$this->db->run( 'INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES (?, ?, ?)', array( $id, '_ticket_attachments', $list ) );
		}
	}

	public function test_it_is_registered_as_a_direct_test(): void {
		$tests = swh_register_site_health_tests( array( 'direct' => array() ) );
		$this->assertSame( 'Helpdesk attachment lists', $tests['direct']['swh_damaged_attachment_lists']['label'] );
		$this->assertSame( 'swh_site_health_damaged_lists', $tests['direct']['swh_damaged_attachment_lists']['test'] );
	}

	public function test_good_when_empty(): void {
		$result = swh_site_health_damaged_lists();
		$this->assertSame( 'good', $result['status'] );
		$this->assertSame( array(), $this->writes, 'Reading writes nothing.' );
	}

	public function test_reports_recommended_with_ticket_links(): void {
		$this->ticket( 7, self::TORN );
		$this->options['swh_damaged_attachment_lists'] = array(
			array(
				'ticket_id' => 7,
				'at'        => time(),
				'deleted'   => false,
			),
		);
		$result                                        = swh_site_health_damaged_lists();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertSame( 'Helpdesk attachment lists', $result['label'] );
		$this->assertStringContainsString( '<a href="https://example.com/wp-admin/post.php?post=7&amp;action=edit">', $result['description'] );
		$this->assertStringContainsString( 'Check the uploads/swh-helpdesk folder for files that belong to these tickets.', $result['description'] );
		$this->assertStringNotContainsString( 'private-name', $result['description'] );
		$this->assertSame( array(), $this->writes );
	}

	public function test_drops_entries_that_are_readable_again(): void {
		$this->ticket( 7, 'a:1:{i:0;s:44:"https://example.com/up/swh-helpdesk/a-ok.txt";}' );
		$this->ticket( 8, self::TORN );
		$this->options['swh_damaged_attachment_lists'] = array(
			array(
				'ticket_id' => 7,
				'at'        => time(),
				'deleted'   => false,
			),
			array(
				'ticket_id' => 8,
				'at'        => time(),
				'deleted'   => false,
			),
			array(
				'ticket_id' => 9,
				'at'        => time(),
				'deleted'   => false,
			), // The ticket is gone without a record of deletion.
		);
		$result                                        = swh_site_health_damaged_lists();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'post=8', $result['description'] );
		$this->assertStringNotContainsString( 'post=7&', $result['description'] );
		$this->assertSame( array( 8 ), array_column( $this->options['swh_damaged_attachment_lists'], 'ticket_id' ), 'Only its own option is pruned.' );
	}

	public function test_a_list_that_retention_removed_stays_for_90_days_then_drops(): void {
		$this->ticket( 7 );
		$this->ticket( 8 );
		$this->options['swh_damaged_attachment_lists'] = array(
			array( 'ticket_id' => 7, 'at' => time() - 89 * DAY_IN_SECONDS, 'deleted' => false ),
			array( 'ticket_id' => 8, 'at' => time() - 91 * DAY_IN_SECONDS, 'deleted' => false ),
		);
		$result = swh_site_health_damaged_lists();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( 'post=7', $result['description'] );
		$this->assertStringNotContainsString( 'post=8', $result['description'] );
		$this->assertSame( array( 7 ), array_column( $this->options['swh_damaged_attachment_lists'], 'ticket_id' ) );
	}

	public function test_a_damaged_list_that_is_still_there_never_expires(): void {
		$this->ticket( 7, self::TORN );
		$this->options['swh_damaged_attachment_lists'] = array( array( 'ticket_id' => 7, 'at' => time() - 400 * DAY_IN_SECONDS, 'deleted' => false ) );
		$this->assertSame( 'recommended', swh_site_health_damaged_lists()['status'] );
	}

	public function test_a_live_ticket_without_an_edit_link_is_not_called_deleted(): void {
		$this->ticket( 7, self::TORN );
		$this->options['swh_damaged_attachment_lists'] = array( array( 'ticket_id' => 7, 'at' => time(), 'deleted' => false ) );
		$this->no_link = true;
		$description = swh_site_health_damaged_lists()['description'];
		$this->assertStringContainsString( 'Ticket #7', $description );
		$this->assertStringNotContainsString( '(deleted)', $description );
	}

	public function test_a_deleted_ticket_is_listed_without_a_link_and_expires_after_90_days(): void {
		$this->options['swh_damaged_attachment_lists'] = array(
			array(
				'ticket_id' => 11,
				'at'        => time() - 3600,
				'deleted'   => true,
			),
			array(
				'ticket_id' => 12,
				'at'        => time() - 91 * DAY_IN_SECONDS,
				'deleted'   => true,
			),
		);
		$result                                        = swh_site_health_damaged_lists();
		$this->assertSame( 'recommended', $result['status'] );
		$this->assertStringContainsString( '#11', $result['description'] );
		$this->assertStringNotContainsString( '#12', $result['description'] );
		$this->assertStringNotContainsString( '<a ', $result['description'] );
		$this->assertSame( array( 11 ), array_column( $this->options['swh_damaged_attachment_lists'], 'ticket_id' ) );
	}

	public function test_a_damaged_option_value_reads_as_empty(): void {
		$this->options['swh_damaged_attachment_lists'] = 'junk';
		$this->assertSame( 'good', swh_site_health_damaged_lists()['status'] );
	}

	public function test_a_database_error_keeps_the_entry(): void {
		$this->ticket( 7, self::TORN );
		$this->options['swh_damaged_attachment_lists'] = array(
			array(
				'ticket_id' => 7,
				'at'        => time(),
				'deleted'   => false,
			),
		);
		$this->db->fail_on                             = 'meta_key IN';
		$this->assertSame( 'recommended', swh_site_health_damaged_lists()['status'] );
		$this->assertSame( array(), $this->writes );
	}
}
