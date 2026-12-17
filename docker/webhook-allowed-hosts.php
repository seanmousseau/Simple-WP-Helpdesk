<?php
/**
 * Plugin Name: SWH test webhook receiver
 * Description: Test stack only. Lets outbound webhooks reach the mock receiver over plain HTTP.
 *
 * Only the receiver's exact host name is exempted. 127.0.0.1 and every private
 * address stay blocked, so the SSRF section tests the real guard.
 *
 * It also turns WP-Cron off for page loads. The webhook sections send through
 * WP-CLI helpers and count requests exactly, so a background run must not send
 * in between. `wp cron event run` and `Dispatcher::run()` are not affected.
 */

if ( ! defined( 'DISABLE_WP_CRON' ) ) {
	define( 'DISABLE_WP_CRON', true );
}

add_filter(
	'swh_webhook_allowed_hosts',
	static function ( $hosts ) {
		$hosts   = is_array( $hosts ) ? $hosts : array();
		$hosts[] = 'webhook-receiver';
		return $hosts;
	}
);
