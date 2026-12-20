<?php
/**
 * Portal v2 closed notice — replaces the composer on a Closed ticket.
 *
 * A Closed ticket takes no reply. The client reopens it first, which brings the
 * composer back. Variables in scope: $ticket_id (int), $token (string).
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<form class="swh-portal-v2-closed" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="swh_portal_reopen" />
	<input type="hidden" name="ticket_id" value="<?php echo esc_attr( (string) $ticket_id ); ?>" />
	<input type="hidden" name="token" value="<?php echo esc_attr( (string) $token ); ?>" />
	<?php wp_nonce_field( 'swh_portal_reply', 'swh_portal_reply_nonce' ); ?>
	<p class="swh-portal-v2-closed-text"><?php esc_html_e( 'This ticket is closed.', 'simple-wp-helpdesk' ); ?></p>
	<button type="submit" class="swh-portal-v2-closed-reopen"><?php esc_html_e( 'Reopen ticket', 'simple-wp-helpdesk' ); ?></button>
</form>
