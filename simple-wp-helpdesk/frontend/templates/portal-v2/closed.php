<?php
/**
 * Portal v2 closed notice — replaces the composer on a Closed ticket.
 *
 * A Closed ticket takes no reply. The client reopens it first, which brings the
 * composer back. Variables in scope: $ticket_id (int), $token (string), $already_rated (string, the stored CSAT rating or '').
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
$swh_rating = isset( $already_rated ) && is_string( $already_rated ) ? max( 0, min( 5, (int) $already_rated ) ) : 0;
?>
<form class="swh-portal-v2-closed" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
	<input type="hidden" name="action" value="swh_portal_reopen" />
	<input type="hidden" name="ticket_id" value="<?php echo esc_attr( (string) $ticket_id ); ?>" />
	<input type="hidden" name="token" value="<?php echo esc_attr( (string) $token ); ?>" />
	<?php wp_nonce_field( 'swh_portal_reply', 'swh_portal_reply_nonce' ); ?>
	<p class="swh-portal-v2-closed-text"><?php esc_html_e( 'This ticket is closed.', 'simple-wp-helpdesk' ); ?></p>
	<?php if ( $swh_rating > 0 ) : ?>
		<p class="swh-portal-v2-closed-rating">
			<span class="swh-portal-v2-closed-stars" aria-hidden="true"><?php echo esc_html( str_repeat( '★', $swh_rating ) . str_repeat( '☆', 5 - $swh_rating ) ); ?></span>
			<?php /* translators: %d: the star rating the client gave, 1 to 5 */ ?>
			<span class="swh-portal-v2-closed-rating-text"><?php echo esc_html( sprintf( __( 'Your rating: %d of 5', 'simple-wp-helpdesk' ), $swh_rating ) ); ?></span>
		</p>
	<?php endif; ?>
	<button type="submit" class="swh-portal-v2-closed-reopen"><?php esc_html_e( 'Reopen ticket', 'simple-wp-helpdesk' ); ?></button>
</form>
