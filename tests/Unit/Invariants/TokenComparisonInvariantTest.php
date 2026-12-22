<?php
/**
 * Invariant: every comparison of a secret-equivalent token uses hash_equals().
 *
 * Tokens covered: portal `_ticket_token`, inbound-email bearer (`swh_inbound_secret`),
 * and the case-insensitive From-address match in inbound parsing.
 *
 * Using `==` or `===` on a token leaks timing information that lets an attacker
 * recover the token byte-by-byte. hash_equals() is constant-time. This is a
 * hard rule across the codebase.
 *
 * @see docs/internal/design-document.md — invariant table, token comparison
 * @package Simple_WP_Helpdesk
 */

namespace SWH\Tests\Unit\Invariants;

class TokenComparisonInvariantTest extends SourceScanTestCase {

	/**
	 * The canonical hash_equals() call sites are all present.
	 *
	 * If a call site is removed, this test fails — forcing the author to either
	 * explain why the comparison is gone (token replaced with something else) or
	 * restore it. Prevents a silent "we don't need hash_equals here anymore"
	 * regression.
	 */
	public function test_hash_equals_call_sites_are_present(): void {
		$pattern = '/hash_equals\s*\(/';
		// Allow-list — every legitimate constant-time comparison in the plugin:
		//   class-portal.php:225 — portal page render and document title (swh_portal_requested_ticket_id)
		//   class-portal.php:821 — portal reply
		//   class-portal.php:977 — portal close
		//   class-portal.php:1074 — portal reopen
		//   class-portal.php:1166 — portal v2 CSAT redirect
		//   class-ticket.php:434 — merged-file grant fingerprint (a file hash, not a token)
		//   class-ticket.php:570 — file proxy token check
		//   class-email.php:251  — inbound-email bearer auth
		//   class-email.php:330  — inbound-email From-address match
		//   src/Rest/ApiKeys.php:157 — API key prefix comparison (v4.1.0 #365;
		//   line shifted from 154 to 157 in CR #526 #7 when persist() grew a
		//   verify-write retry + @throws docblock)
		// Lines 512/647/731/812 shifted to 536/671/755/836 in v4.0.4 (#477) when
		// the portal v2 wrapper added an unconditional CSAT render block to close
		// the gap that the v4.0.3 settings UI couldn't surface; no semantic change.
		$allow = array(
			'frontend/class-portal.php:225',
			'frontend/class-portal.php:821',
			'frontend/class-portal.php:977',
			'frontend/class-portal.php:1074',
			'frontend/class-portal.php:1166',
			'includes/class-ticket.php:434',
			'includes/class-ticket.php:570',
			'includes/class-email.php:251',
			'includes/class-email.php:330',
			'src/Rest/ApiKeys.php:157',
		);
		$this->assertSourceMatchesAllowList(
			$allow,
			$pattern,
			'hash_equals() call sites have changed. If you removed a token comparison, confirm the security model still holds '
				. 'and update this allow-list. If you added a new comparison, add it to the allow-list AND ensure it uses hash_equals().'
		);
	}

	/**
	 * No source line compares a $token variable using == or === directly.
	 *
	 * This is a secondary backstop: even if someone introduces a new token
	 * comparison without touching the allow-list above, a direct == will be
	 * flagged. Variable names matched: $token, $db_token, $secret, $bearer.
	 */
	public function test_no_direct_token_equality_comparisons(): void {
		$risky_names = array( 'token', 'db_token', 'bearer', 'secret' );
		$violations  = array();

		foreach ( $this->plugin_php_files() as $file ) {
			$lines = file( $file, FILE_IGNORE_NEW_LINES );
			if ( false === $lines ) {
				continue;
			}
			// Operator alternation: ==, !=, ===, !==. Use a non-capturing group so the
			// pattern is identical wherever it appears.
			$op = '(?:===|!==|==|!=)';

			foreach ( $lines as $lineno => $line ) {
				$trimmed = ltrim( $line );
				if ( '' === $trimmed || str_starts_with( $trimmed, '//' ) || str_starts_with( $trimmed, '*' ) || str_starts_with( $trimmed, '/*' ) ) {
					continue;
				}
				if ( ! preg_match( '/' . $op . '/', $line ) ) {
					continue;
				}
				foreach ( $risky_names as $name ) {
					// Match the risky variable on EITHER side of EITHER operator, compared
					// against (a) another variable, (b) a string literal, or (c) a numeric
					// literal. This catches `$token == 'x'`, `'x' == $token`, `$token == $other`,
					// `$token == 1`, and `1 == $token`. The earlier pattern only caught
					// var-vs-var, so `$token == 'expected'` slipped through.
					$rhs_operand = '(?:\$\w+|[\'"][^\'"]*[\'"]|-?\d+)';
					$lhs_operand = $rhs_operand;
					$has_token_compare = preg_match(
						'/\$' . $name . '\b\s*' . $op . '\s*' . $rhs_operand . '|' . $lhs_operand . '\s*' . $op . '\s*\$' . $name . '\b/',
						$line
					);
					// Empty-string emptiness check is safe (it tests whether the token was
					// set, not whether it matches an expected value). Exclude both directions.
					$is_empty_check = preg_match(
						'/[\'"]\s*[\'"]\s*' . $op . '\s*\$' . $name . '\b|\$' . $name . '\b\s*' . $op . '\s*[\'"]\s*[\'"]/',
						$line
					);
					if ( $has_token_compare && ! $is_empty_check ) {
						$rel          = ltrim( str_replace( $this->plugin_root(), '', $file ), '/' );
						$violations[] = $rel . ':' . ( $lineno + 1 ) . ' — ' . trim( $line );
					}
				}
			}
		}

		$this->assertSame(
			array(),
			$violations,
			"Direct equality comparison on a token variable found — use hash_equals() instead:\n  "
				. implode( "\n  ", $violations )
		);
	}
}
