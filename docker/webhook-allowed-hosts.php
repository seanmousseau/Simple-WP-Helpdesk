<?php
/**
 * Plugin Name: SWH test webhook receiver
 * Description: Test stack only. Lets outbound webhooks reach the mock receiver over plain HTTP.
 *
 * Only the receiver's exact host name is exempted. 127.0.0.1 and every private
 * address stay blocked, so the SSRF section tests the real guard.
 */

add_filter(
	'swh_webhook_allowed_hosts',
	static function ( $hosts ) {
		$hosts   = is_array( $hosts ) ? $hosts : array();
		$hosts[] = 'webhook-receiver';
		return $hosts;
	}
);
