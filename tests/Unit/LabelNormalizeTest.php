<?php
/**
 * The one label normalizer and the keys the inbox API returns (final review N1).
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Unit;

use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use SWH\Rest\TicketController;
use WP_Mock;

final class LabelNormalizeTest extends TestCase {

	protected function setUp(): void {
		WP_Mock::setUp();
		require_once SWH_PLUGIN_DIR . 'includes/helpers.php';
	}

	protected function tearDown(): void {
		WP_Mock::tearDown();
	}

	/** @return array<string, array{string, string}> */
	public static function cases(): array {
		return array(
			'plain english'      => array( 'In Progress', 'in_progress' ),
			'already a key'      => array( 'in_progress', 'in_progress' ),
			'hyphen'             => array( 'In-Progress', 'in_progress' ),
			'several separators' => array( 'In - Progress', 'in_progress' ),
			'underscore run'     => array( 'in__progress', 'in_progress' ),
			'cyrillic'           => array( 'В Работе', 'в_работе' ),
			'german'             => array( 'Überfällig', 'überfällig' ),
			'french'             => array( 'Élevée', 'élevée' ),
			'greek capitals ending in sigma' => array( 'ΚΛΕΙΣΤΟΣ', 'κλειστοσ' ),
			'both sigma forms in one label' => array( 'ΣΤΟΣ  ß-ΚΛΕΙΣΤΟΣ', 'στοσ_ß_κλειστοσ' ),
			'empty'              => array( '', '' ),
			'invalid utf-8'      => array( "clos\xE9d", '' ),
		);
	}

	/** @dataProvider cases */
	public function test_normalizer( string $label, string $expected ): void {
		$this->assertSame( $expected, swh_normalize_label( $label ) );
	}

	public function test_final_sigma_forms_normalise_alike(): void {
		$this->assertSame( swh_normalize_label( 'ΚΛΕΙΣΤΟΣ' ), swh_normalize_label( 'κλειστος' ) );
		$this->assertSame( swh_normalize_label( 'κλειστος' ), swh_normalize_label( 'κλειστοσ' ) );
	}

	/** @dataProvider cases */
	public function test_the_api_key_is_the_normalised_label( string $label, string $expected ): void {
		$m = new ReflectionMethod( TicketController::class, 'label_to_key' );
		$this->assertSame( $expected, $m->invoke( null, $label ) );
	}

	public function test_keys_for_the_default_english_labels_are_unchanged(): void {
		$m = new ReflectionMethod( TicketController::class, 'label_to_key' );
		$keys = array();
		foreach ( array( 'Open', 'In Progress', 'Resolved', 'Closed', 'Low', 'Medium', 'High' ) as $label ) {
			$keys[] = $m->invoke( null, $label );
		}
		$this->assertSame( array( 'open', 'in_progress', 'resolved', 'closed', 'low', 'medium', 'high' ), $keys );
	}

	public function test_resolver_prefers_an_exact_label_and_refuses_ambiguity(): void {
		$labels = array( 'Open', 'On Hold', 'On-Hold' );
		$this->assertSame( 'On-Hold', swh_resolve_label( 'On-Hold', $labels ) );
		$this->assertSame( '', swh_resolve_label( 'on_hold', $labels ) );
		$this->assertSame( 'Open', swh_resolve_label( 'OPEN', $labels ) );
		$this->assertSame( '', swh_resolve_label( '', $labels ) );
		$this->assertSame( '', swh_resolve_label( "op\xE9n", $labels ) );
	}
}
