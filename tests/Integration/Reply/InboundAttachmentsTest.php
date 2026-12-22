<?php
/**
 * Inbound-email files go through a real sideload into swh-helpdesk/ (#383, v4.3.0).
 *
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Integration\Reply;

if ( ! class_exists( 'WP_UnitTestCase' ) ) {
	// Bootstrap not loaded (running outside the integration runner).
	return;
}

/**
 * @group integration
 * @group reply
 */
class InboundAttachmentsTest extends \WP_UnitTestCase {

	/** @var list<string> Files to remove again. */
	private array $stored = array();

	/** @var string */
	private string $previous_error_log = '';

	public function set_up(): void {
		parent::set_up();
		// Refused files are logged; keep that out of the test output.
		$this->previous_error_log = (string) ini_get( 'error_log' );
		ini_set( 'error_log', '/dev/null' );
	}

	public function tear_down(): void {
		ini_set( 'error_log', $this->previous_error_log );
		array_map( 'wp_delete_file', $this->stored );
		parent::tear_down();
	}

	/**
	 * Parses and stores the named contents, as the webhook will.
	 *
	 * @param list<array{0: string, 1: string, 2?: string}> $files Name, bytes, sent content type.
	 * @return array{urls: array<int, string>, names: array<string, string>, refused: array<int, array{name: string, reason: string}>, temps: list<string>}
	 */
	private function receive( array $files ): array {
		$items = array();
		foreach ( $files as $file ) {
			$items[] = array(
				'filename'     => $file[0],
				'content_type' => $file[2] ?? 'text/plain',
				'content'      => base64_encode( $file[1] ),
			);
		}
		$parsed = swh_inbound_parse_attachments( array( 'attachments' => $items ) );
		$result = swh_inbound_store_attachments( $parsed );
		foreach ( $result['urls'] as $url ) {
			$this->stored[] = $this->path( $url );
		}
		return $result + array( 'temps' => array_column( $parsed['files'], 'tmp_name' ) );
	}

	private function path( string $url ): string {
		return wp_get_upload_dir()['basedir'] . '/swh-helpdesk/' . basename( $url );
	}

	public function test_an_inbound_file_is_stored_with_its_original_name(): void {
		$result = $this->receive( array( array( 'CLAUDE-TEST-notes.txt', 'plain notes' ) ) );

		$this->assertSame( array(), $result['refused'] );
		$this->assertCount( 1, $result['urls'] );
		$url = $result['urls'][0];
		$this->assertStringStartsWith( wp_get_upload_dir()['baseurl'] . '/swh-helpdesk/', $url );
		$this->assertMatchesRegularExpression( '/^CLAUDE-TEST-notes-[0-9a-f]{16}\.txt$/', basename( $url ) );
		$this->assertStringEqualsFile( $this->path( $url ), 'plain notes' );
		$this->assertSame( array( $url => 'CLAUDE-TEST-notes.txt' ), $result['names'] );
		$this->assertFileDoesNotExist( $result['temps'][0] );
	}

	public function test_the_sent_content_type_is_not_trusted(): void {
		$result = $this->receive( array( array( 'CLAUDE-TEST-x.jpg', "<?php echo 'x';\n", 'image/jpeg' ) ) );

		$this->assertSame( array(), $result['urls'] );
		$this->assertSame( array( array( 'name' => 'CLAUDE-TEST-x.jpg', 'reason' => 'type' ) ), $result['refused'] );
		$this->assertFileDoesNotExist( $result['temps'][0] );
	}

	public function test_hostile_file_names_are_stored_safely(): void {
		$long   = str_repeat( 'n', 296 ) . '.txt';
		$result = $this->receive(
			array(
				array( '../../wp-config.php.txt', 'one' ),
				array( "CLAUDE-TEST-a\0.php.txt", 'two' ),
				array( $long, 'three' ),
			)
		);

		$this->assertSame( array(), $result['refused'] );
		$this->assertSame( array( '../../wp-config.php.txt', 'CLAUDE-TEST-a.php.txt', $long ), array_values( $result['names'] ) );
		foreach ( $result['urls'] as $url ) {
			$this->assertSame( wp_get_upload_dir()['baseurl'] . '/swh-helpdesk/' . basename( $url ), $url );
			$this->assertMatchesRegularExpression( '/^[A-Za-z0-9._-]+-[0-9a-f]{16}\.txt$/', basename( $url ) );
			$this->assertLessThanOrEqual( 255, strlen( basename( $url ) ) );
			$this->assertFileExists( $this->path( $url ) );
		}
		$this->assertFileDoesNotExist( wp_get_upload_dir()['basedir'] . '/../wp-config.php.txt' );
	}
}
