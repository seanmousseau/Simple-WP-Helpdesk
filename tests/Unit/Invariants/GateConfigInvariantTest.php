<?php
/**
 * Invariant: the gate's tools are pinned and the Semgrep rule set cannot be overridden.
 *
 * A floating tool version or an environment-supplied rule set lets the local gate
 * and CI disagree, so a clean local run proves nothing about CI.
 *
 * @see docs/internal/dependencies.md
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Unit\Invariants;

use PHPUnit\Framework\TestCase;

class GateConfigInvariantTest extends TestCase {

	private function repo_file( string $relative ): string {
		return (string) file_get_contents( dirname( __DIR__, 3 ) . '/' . $relative );
	}

	public function test_semgrep_variables_cannot_be_overridden(): void {
		$makefile = $this->repo_file( 'Makefile' );
		$this->assertStringContainsString( 'override SEMGREP_CONFIG', $makefile );
		$this->assertStringContainsString( 'override SEMGREP_TARGET', $makefile );
		$this->assertDoesNotMatchRegularExpression( '/^\s*(?:override\s+)?SEMGREP_(?:CONFIG|TARGET)\s*\?=/m', $makefile );
	}

	public function test_redocly_is_pinned(): void {
		$workflow = $this->repo_file( '.github/workflows/php-tests.yml' );
		$this->assertStringNotContainsString( '@redocly/cli@latest', $workflow );
		$this->assertMatchesRegularExpression( '/@redocly\/cli@\d+\.\d+\.\d+/', $workflow );
	}

	public function test_semgrep_installs_require_hashes(): void {
		$this->assertStringContainsString( '--require-hashes', $this->repo_file( 'docker/phptest/Dockerfile' ) );
		$this->assertStringContainsString( '--require-hashes', $this->repo_file( '.github/workflows/semgrep.yml' ) );
	}
}
