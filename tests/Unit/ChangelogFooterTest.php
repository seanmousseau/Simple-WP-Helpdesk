<?php
declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * CHANGELOG.md ends with one compare link per release (#630). A release heading
 * without a link, or an [Unreleased] link that starts from an old tag, is a
 * release-process miss.
 */
final class ChangelogFooterTest extends TestCase {

	private string $text = '';

	protected function setUp(): void {
		$this->text = (string) file_get_contents( __DIR__ . '/../../CHANGELOG.md' );
	}

	/**
	 * @return list<string> Version of each `## [x.y.z]` heading, newest first.
	 */
	private function headings(): array {
		preg_match_all( '/^## \[([^\]]+)\]/m', $this->text, $m );
		return array_values( array_filter( $m[1], static fn( string $v ): bool => 'Unreleased' !== $v ) );
	}

	public function test_every_release_heading_has_a_compare_link(): void {
		$missing = array();
		foreach ( $this->headings() as $version ) {
			if ( 1 !== preg_match( '/^\[' . preg_quote( $version, '/' ) . '\]: https:\/\/github\.com\/\S+$/m', $this->text ) ) {
				$missing[] = $version;
			}
		}
		$this->assertSame( array(), $missing, 'Release headings without a link in the footer' );
	}

	public function test_unreleased_compares_against_the_newest_release(): void {
		$headings = $this->headings();
		$this->assertNotEmpty( $headings );
		$newest = $headings[0];
		$this->assertSame(
			1,
			preg_match( '/^\[Unreleased\]: \S+\/compare\/v' . preg_quote( $newest, '/' ) . '\.\.\.HEAD$/m', $this->text ),
			"[Unreleased] must compare v{$newest}...HEAD"
		);
	}
}
