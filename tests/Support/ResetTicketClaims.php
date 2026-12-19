<?php
/**
 * Clears the request-scoped ticket version claims before every test, so no
 * test can inherit a claim from an earlier one.
 *
 * @package Simple_WP_Helpdesk
 */

declare(strict_types=1);

namespace SWH\Tests\Support;

use PHPUnit\Runner\BeforeTestHook;

final class ResetTicketClaims implements BeforeTestHook {

	public function executeBeforeTest( string $test ): void {
		if ( class_exists( '\\SWH\\Concurrency\\TicketVersion' ) ) {
			\SWH\Concurrency\TicketVersion::forget_claims();
		}
	}
}
