<?php
declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * The user guide names the controls the Tools tab shows (#593). Each label below
 * is a string in admin/class-settings.php and must also appear in the guide;
 * the old names must not come back in living docs.
 */
final class DocLabelsTest extends TestCase {

	private const ROOT = __DIR__ . '/../..';

	/**
	 * @return array<string, array{string}>
	 */
	public static function ui_labels(): array {
		$labels = array(
			'Purge Old Attachments',
			'Purge Old Tickets',
			'Delete all Plugin Data when uninstalled',
			'Uninstallation Behavior',
			'Danger Zone (Manual Cleanup)',
			'GDPR / Client Data Purge',
			'Delete Client Data',
		);
		$out    = array();
		foreach ( $labels as $label ) {
			$out[ $label ] = array( $label );
		}
		return $out;
	}

	/**
	 * @dataProvider ui_labels
	 */
	public function test_each_ui_label_appears_in_the_settings_source_and_the_user_guide( string $label ): void {
		$source = (string) file_get_contents( self::ROOT . '/simple-wp-helpdesk/admin/class-settings.php' );
		$guide  = (string) file_get_contents( self::ROOT . '/docs/configuration.md' );
		$this->assertStringContainsString( $label, $source, "'{$label}' is not a UI string any more" );
		$this->assertStringContainsString( $label, $guide, "docs/configuration.md does not use '{$label}'" );
	}

	public function test_living_docs_do_not_use_the_old_labels(): void {
		$stale    = array( 'Attachment Retention Days', 'Ticket Retention Days', 'GDPR Email Purge', 'Delete all data on uninstall' );
		$docs_dir = realpath( self::ROOT . '/docs' );
		$this->assertNotFalse( $docs_dir );
		$found = array();
		$iter  = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $docs_dir, \FilesystemIterator::SKIP_DOTS ) );
		foreach ( $iter as $file ) {
			$path = $file->getPathname();
			if ( 'md' !== $file->getExtension() || str_contains( $path, '/docs/internal/adr/' ) || str_contains( $path, '/docs/internal/archive/' ) ) {
				continue;
			}
			// The release plan quotes the old labels while mapping them to the new ones.
			if ( str_ends_with( $path, '/docs/internal/plan_v4.2.3.md' ) ) {
				continue;
			}
			$text = (string) file_get_contents( $path );
			foreach ( $stale as $label ) {
				if ( str_contains( $text, $label ) ) {
					$found[] = substr( $path, strlen( $docs_dir ) + 1 ) . ": {$label}";
				}
			}
		}
		$this->assertSame( array(), $found, 'Stale labels in living docs' );
	}
}
