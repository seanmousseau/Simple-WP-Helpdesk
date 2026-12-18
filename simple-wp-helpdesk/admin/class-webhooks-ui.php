<?php
/**
 * Outbound webhooks section of Settings → Integrations (v4.2.0, #371 UI, #376 test ping).
 *
 * Follows the API Keys section: admin-AJAX through {@see \SWH\Admin\WebhooksAjax},
 * inputs tied to an empty anchor form by the `form` attribute so they cannot block the
 * main settings form, and a shown-once modal for the signing secret.
 *
 * Nothing here knows a secret. Rows reach the browser through
 * {@see swh_webhooks_script_data()}, built by {@see \SWH\Admin\WebhooksAjax::present()};
 * the script draws them with textContent.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Event labels by event name, in the order the form lists them.
 *
 * @since 4.2.0
 * @return array<string, string>
 */
function swh_webhooks_event_labels(): array {
	return array(
		'ticket.created'        => __( 'Ticket created', 'simple-wp-helpdesk' ),
		'ticket.replied'        => __( 'Reply added', 'simple-wp-helpdesk' ),
		'ticket.status_changed' => __( 'Status changed', 'simple-wp-helpdesk' ),
		'ticket.assigned'       => __( 'Ticket assigned', 'simple-wp-helpdesk' ),
		'ticket.closed'         => __( 'Ticket closed', 'simple-wp-helpdesk' ),
		'ticket.reopened'       => __( 'Ticket reopened', 'simple-wp-helpdesk' ),
		'sla.breached'          => __( 'SLA breached', 'simple-wp-helpdesk' ),
		'csat.submitted'        => __( 'Satisfaction rating submitted', 'simple-wp-helpdesk' ),
	);
}

/**
 * Data for the script: the webhooks without secrets, the nonce and every string it shows.
 *
 * @since 4.2.0
 * @return array<string, mixed>
 */
function swh_webhooks_script_data(): array {
	$rows = array();
	foreach ( \SWH\Webhooks\Subscriptions::all( true ) as $subscription ) {
		$rows[] = \SWH\Admin\WebhooksAjax::present( $subscription );
	}

	return array(
		'ajaxUrl'     => admin_url( 'admin-ajax.php' ),
		'nonce'       => wp_create_nonce( \SWH\Admin\WebhooksAjax::NONCE_ACTION ),
		'rows'        => $rows,
		'eventLabels' => swh_webhooks_event_labels(),
		'i18n'        => array(
			'colLabel'          => __( 'Label', 'simple-wp-helpdesk' ),
			'colTarget'         => __( 'Target', 'simple-wp-helpdesk' ),
			'colEvents'         => __( 'Events', 'simple-wp-helpdesk' ),
			'colStatus'         => __( 'Status', 'simple-wp-helpdesk' ),
			'colLast'           => __( 'Last sent', 'simple-wp-helpdesk' ),
			'allEvents'         => __( 'All events', 'simple-wp-helpdesk' ),
			'never'             => __( 'Never', 'simple-wp-helpdesk' ),
			'test'              => __( 'Test', 'simple-wp-helpdesk' ),
			'testing'           => __( 'Testing…', 'simple-wp-helpdesk' ),
			'edit'              => __( 'Edit', 'simple-wp-helpdesk' ),
			'pause'             => __( 'Pause', 'simple-wp-helpdesk' ),
			'resume'            => __( 'Resume', 'simple-wp-helpdesk' ),
			'newSecret'         => __( 'New secret', 'simple-wp-helpdesk' ),
			'delete'            => __( 'Delete', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'testAria'          => __( 'Send a test event to %s', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'editAria'          => __( 'Edit %s', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'pauseAria'         => __( 'Pause %s', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'resumeAria'        => __( 'Resume %s', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'newSecretAria'     => __( 'Create a new secret for %s', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'deleteAria'        => __( 'Delete %s', 'simple-wp-helpdesk' ),
			'addHeading'        => __( 'Add webhook', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'editHeading'       => __( 'Edit %s', 'simple-wp-helpdesk' ),
			'save'              => __( 'Save webhook', 'simple-wp-helpdesk' ),
			'saving'            => __( 'Saving…', 'simple-wp-helpdesk' ),
			'savedCreated'      => __( 'Webhook added.', 'simple-wp-helpdesk' ),
			'savedUpdated'      => __( 'Webhook saved.', 'simple-wp-helpdesk' ),
			'paused'            => __( 'Webhook paused.', 'simple-wp-helpdesk' ),
			'resumed'           => __( 'Webhook resumed.', 'simple-wp-helpdesk' ),
			'deleted'           => __( 'Webhook deleted.', 'simple-wp-helpdesk' ),
			'secretRenewed'     => __( 'New secret created. The old one no longer works.', 'simple-wp-helpdesk' ),
			'thresholdSaved'    => __( 'Threshold saved.', 'simple-wp-helpdesk' ),
			/* translators: %s: why the test failed, a sentence. */
			'testFailed'        => __( 'Test failed. %s', 'simple-wp-helpdesk' ),
			/* translators: %s: reason, a sentence. */
			'savedTestFailed'   => __( 'Saved, but the test failed. %s', 'simple-wp-helpdesk' ),
			/* translators: %d: number of failures. */
			'failureCount'      => __( '%d failures in a row', 'simple-wp-helpdesk' ),
			'copy'              => __( 'Copy', 'simple-wp-helpdesk' ),
			'copied'            => __( 'Copied!', 'simple-wp-helpdesk' ),
			'copyFailed'        => __( 'Copy failed. Select the field and copy it by hand.', 'simple-wp-helpdesk' ),
			'copyFailedLive'    => __( 'Copy failed. Select the secret and copy it by hand.', 'simple-wp-helpdesk' ),
			'copyAnnounced'     => __( 'Secret copied to clipboard.', 'simple-wp-helpdesk' ),
			'secretCreated'     => __( 'Webhook created', 'simple-wp-helpdesk' ),
			'secretRegenerated' => __( 'New signing secret', 'simple-wp-helpdesk' ),
			'deleteHeading'     => __( 'Delete webhook?', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'deleteBody'        => __( 'Deleting %s also deletes its delivery log. Events that have not been sent are dropped. This cannot be undone.', 'simple-wp-helpdesk' ),
			'deleteConfirm'     => __( 'Delete webhook', 'simple-wp-helpdesk' ),
			'regenHeading'      => __( 'Create a new secret?', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'regenBody'         => __( 'The current secret of %s stops working at once, including for deliveries waiting to be retried. Update your receiver with the new secret straight away.', 'simple-wp-helpdesk' ),
			'regenConfirm'      => __( 'Create new secret', 'simple-wp-helpdesk' ),
			'networkError'      => __( 'Network error. Please try again.', 'simple-wp-helpdesk' ),
			'genericError'      => __( 'Something went wrong.', 'simple-wp-helpdesk' ),
			'fixFields'         => __( 'Fix the highlighted fields and save again.', 'simple-wp-helpdesk' ),
			'deliveries'        => __( 'Deliveries', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'deliveriesAria'    => __( 'Deliveries of %s', 'simple-wp-helpdesk' ),
			'logHeading'        => __( 'Deliveries', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'logCaption'        => __( 'Deliveries of %s, newest first', 'simple-wp-helpdesk' ),
			/* translators: %d: most deliveries shown. */
			'logNote'           => __( 'Newest first, up to %d deliveries. Times are in the time zone of the site.', 'simple-wp-helpdesk' ),
			'logLoading'        => __( 'Loading deliveries…', 'simple-wp-helpdesk' ),
			'logEmpty'          => __( 'No deliveries yet. Events appear here once they are queued.', 'simple-wp-helpdesk' ),
			'logFailed'         => __( 'Could not load the deliveries.', 'simple-wp-helpdesk' ),
			'logCountOne'       => __( '1 delivery shown.', 'simple-wp-helpdesk' ),
			/* translators: %d: number of deliveries. */
			'logCountMany'      => __( '%d deliveries shown.', 'simple-wp-helpdesk' ),
			'refresh'           => __( 'Refresh', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'refreshAria'       => __( 'Refresh the deliveries of %s', 'simple-wp-helpdesk' ),
			'retry'             => __( 'Try again', 'simple-wp-helpdesk' ),
			/* translators: %s: webhook label. */
			'retryAria'         => __( 'Try again to load the deliveries of %s', 'simple-wp-helpdesk' ),
			'colWhen'           => __( 'Time', 'simple-wp-helpdesk' ),
			'colEvent'          => __( 'Event', 'simple-wp-helpdesk' ),
			'colDeliveryId'     => __( 'Delivery ID', 'simple-wp-helpdesk' ),
			'colDeliveryStatus' => __( 'Status', 'simple-wp-helpdesk' ),
			'colResponse'       => __( 'Response', 'simple-wp-helpdesk' ),
			'colAttempts'       => __( 'Attempts', 'simple-wp-helpdesk' ),
			'colDuration'       => __( 'Duration', 'simple-wp-helpdesk' ),
			'colNext'           => __( 'Next retry', 'simple-wp-helpdesk' ),
			'colResend'         => __( 'Resend', 'simple-wp-helpdesk' ),
			'testPing'          => __( 'Test ping', 'simple-wp-helpdesk' ),
			/* translators: %d: milliseconds. */
			'ms'                => __( '%d ms', 'simple-wp-helpdesk' ),
			'none'              => __( 'None', 'simple-wp-helpdesk' ),
			'resend'            => __( 'Resend', 'simple-wp-helpdesk' ),
			'resendUnknown'     => __( 'No answer. The copy may already be queued. Check the delivery log before you resend.', 'simple-wp-helpdesk' ),
			'nothingToSave'     => __( 'Nothing to save. No field was changed.', 'simple-wp-helpdesk' ),
			'resending'         => __( 'Resending…', 'simple-wp-helpdesk' ),
			/* translators: %s: time of the delivery. */
			'resendAria'        => __( 'Resend the delivery of %s', 'simple-wp-helpdesk' ),
			'blockedPing'       => __( 'Not for test events', 'simple-wp-helpdesk' ),
			'blockedPending'    => __( 'Not finished yet', 'simple-wp-helpdesk' ),
			'blockedPaused'     => __( 'Webhook paused', 'simple-wp-helpdesk' ),
			'pausedNote'        => __( 'This webhook is paused, so nothing can be resent. Resume it first.', 'simple-wp-helpdesk' ),
		),
	);
}

/**
 * Render the Outbound webhooks section: heading, table, form panel and modals.
 *
 * The table body is drawn by the script from {@see swh_webhooks_script_data()};
 * the server renders only the empty state and the frame. The anchor form the
 * inputs refer to is printed by {@see swh_render_webhooks_anchor_form()},
 * outside the main settings form.
 *
 * @since 4.2.0
 * @return void
 */
function swh_render_webhooks_section(): void {
	$labels = swh_webhooks_event_labels();
	?>
	<fieldset class="swh-settings-group swh-webhooks-section" aria-labelledby="swh-webhooks-legend">
		<legend id="swh-webhooks-legend"><?php esc_html_e( 'Outbound webhooks', 'simple-wp-helpdesk' ); ?></legend>
		<p class="description">
			<?php esc_html_e( 'Send a signed HTTPS request to your own service when something happens to a ticket. Each request carries an HMAC-SHA256 signature made with the secret of the webhook. Failed deliveries are retried, and a webhook that keeps failing is paused.', 'simple-wp-helpdesk' ); ?>
			<a href="<?php echo esc_url( 'https://seanmousseau.github.io/Simple-WP-Helpdesk/developer/webhooks.html' ); ?>" target="_blank" rel="noopener noreferrer">
				<?php esc_html_e( 'Guide for the developer who receives webhooks', 'simple-wp-helpdesk' ); ?>
				<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'simple-wp-helpdesk' ); ?></span>
			</a>
		</p>
		<noscript><p class="description"><?php esc_html_e( 'JavaScript is needed to manage webhooks.', 'simple-wp-helpdesk' ); ?></p></noscript>

		<div class="swh-webhooks-toolbar">
			<button type="button" id="swh-webhooks-add" class="button button-primary" aria-expanded="false" aria-controls="swh-webhooks-form-panel">
				<?php esc_html_e( 'Add webhook', 'simple-wp-helpdesk' ); ?>
			</button>
		</div>

		<div id="swh-webhooks-form-panel" class="swh-webhooks-form-panel" role="group" aria-labelledby="swh-webhooks-form-heading" hidden>
			<h4 id="swh-webhooks-form-heading" class="swh-webhooks-subheading"><?php esc_html_e( 'Add webhook', 'simple-wp-helpdesk' ); ?></h4>
			<p id="swh-webhooks-form-error" class="swh-webhooks-form-error" role="alert" hidden></p>

			<div class="swh-webhooks-form-row">
				<label for="swh-webhook-label">
					<?php esc_html_e( 'Label', 'simple-wp-helpdesk' ); ?>
					<span aria-hidden="true" class="swh-webhooks-required">*</span>
					<span class="screen-reader-text"><?php esc_html_e( '(required)', 'simple-wp-helpdesk' ); ?></span>
				</label>
				<input type="text" id="swh-webhook-label" name="swh_webhook_label" form="swh-webhooks-form" class="regular-text" maxlength="60" autocomplete="off" required aria-describedby="swh-webhook-label-help swh-webhook-label-error">
				<p id="swh-webhook-label-help" class="description"><?php esc_html_e( 'A name for you to recognise it by, up to 60 characters.', 'simple-wp-helpdesk' ); ?></p>
				<p id="swh-webhook-label-error" class="swh-webhooks-field-error" hidden></p>
			</div>

			<div class="swh-webhooks-form-row">
				<label for="swh-webhook-url">
					<?php esc_html_e( 'Target URL', 'simple-wp-helpdesk' ); ?>
					<span aria-hidden="true" class="swh-webhooks-required">*</span>
					<span class="screen-reader-text"><?php esc_html_e( '(required)', 'simple-wp-helpdesk' ); ?></span>
				</label>
				<input type="url" id="swh-webhook-url" name="swh_webhook_url" form="swh-webhooks-form" class="large-text" maxlength="2048" autocomplete="off" spellcheck="false" placeholder="https://example.com/webhooks/helpdesk" required aria-describedby="swh-webhook-url-help swh-webhook-url-error">
				<p id="swh-webhook-url-help" class="description"><?php esc_html_e( 'Must start with https:// and point to a public address.', 'simple-wp-helpdesk' ); ?></p>
				<p id="swh-webhook-url-error" class="swh-webhooks-field-error" hidden></p>
			</div>

			<fieldset class="swh-webhooks-form-row swh-webhooks-events" aria-describedby="swh-webhook-events-error">
				<legend><?php esc_html_e( 'Events', 'simple-wp-helpdesk' ); ?></legend>
				<p class="swh-webhooks-events-tools">
					<button type="button" id="swh-webhook-events-all" class="button-link"><?php esc_html_e( 'Select all', 'simple-wp-helpdesk' ); ?></button>
					<span aria-hidden="true">·</span>
					<button type="button" id="swh-webhook-events-none" class="button-link"><?php esc_html_e( 'Clear', 'simple-wp-helpdesk' ); ?></button>
				</p>
				<div class="swh-webhooks-events-grid">
					<?php foreach ( \SWH\Webhooks\Subscriptions::EVENTS as $swh_event ) : ?>
						<label class="swh-webhooks-event">
							<input type="checkbox" name="swh_webhook_events[]" form="swh-webhooks-form" id="swh-webhook-event-<?php echo esc_attr( str_replace( array( '.', '_' ), '-', $swh_event ) ); ?>" value="<?php echo esc_attr( $swh_event ); ?>" checked>
							<span><?php echo esc_html( $labels[ $swh_event ] ?? $swh_event ); ?></span>
							<code><?php echo esc_html( $swh_event ); ?></code>
						</label>
					<?php endforeach; ?>
				</div>
				<p id="swh-webhook-events-error" class="swh-webhooks-field-error" hidden></p>
			</fieldset>

			<div class="swh-webhooks-form-row">
				<label class="swh-webhooks-checkbox">
					<input type="checkbox" id="swh-webhook-enabled" name="swh_webhook_enabled" form="swh-webhooks-form" value="1" checked aria-describedby="swh-webhook-enabled-help">
					<?php esc_html_e( 'Send events to this webhook', 'simple-wp-helpdesk' ); ?>
				</label>
				<p id="swh-webhook-enabled-help" class="description"><?php esc_html_e( 'Untick to keep it saved but paused. Saving always sends one test event, whether or not this is ticked.', 'simple-wp-helpdesk' ); ?></p>
			</div>

			<p class="swh-webhooks-form-actions">
				<button type="button" id="swh-webhook-save" class="button button-primary"><?php esc_html_e( 'Save webhook', 'simple-wp-helpdesk' ); ?></button>
				<button type="button" id="swh-webhook-cancel" class="button"><?php esc_html_e( 'Cancel', 'simple-wp-helpdesk' ); ?></button>
			</p>
		</div>

		<table id="swh-webhooks-table" class="widefat swh-webhooks-table" aria-label="<?php esc_attr_e( 'Outbound webhooks', 'simple-wp-helpdesk' ); ?>">
			<thead>
				<tr>
					<th scope="col"><?php esc_html_e( 'Label', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Target', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Events', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Status', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Last sent', 'simple-wp-helpdesk' ); ?></th>
					<th scope="col"><?php esc_html_e( 'Actions', 'simple-wp-helpdesk' ); ?></th>
				</tr>
			</thead>
			<?php
			/*
			 * One tbody per webhook is added here by the script: a main row and a hidden
			 * detail row, which the delivery log (#375) fills. The empty state sits in
			 * its own tbody, which the script hides once there is a webhook.
			 */
			?>
			<tbody id="swh-webhooks-empty-body">
				<tr id="swh-webhooks-empty">
					<td colspan="6">
						<div class="swh-empty-state">
							<svg class="swh-empty-state-icon" viewBox="0 0 24 24" xmlns="http://www.w3.org/2000/svg" aria-hidden="true"><path d="M10 15l-4-4 1.41-1.41L10 12.17l6.59-6.59L18 7l-8 8zM4 4h16v2H4zm0 14h16v2H4z"/></svg>
							<p class="swh-empty-state-title"><?php esc_html_e( 'No webhooks yet', 'simple-wp-helpdesk' ); ?></p>
							<p class="swh-empty-state-desc"><?php esc_html_e( 'Add one to send signed ticket events to your own service.', 'simple-wp-helpdesk' ); ?></p>
						</div>
					</td>
				</tr>
			</tbody>
		</table>

		<div class="swh-webhooks-threshold">
			<h4 class="swh-webhooks-subheading"><?php esc_html_e( 'Auto-pause', 'simple-wp-helpdesk' ); ?></h4>
			<div class="swh-webhooks-form-row">
				<label for="swh-webhook-threshold"><?php esc_html_e( 'Pause a webhook after this many failed deliveries in a row', 'simple-wp-helpdesk' ); ?></label>
				<input type="number" id="swh-webhook-threshold" name="swh_webhook_threshold" form="swh-webhooks-form" class="small-text" min="<?php echo esc_attr( (string) \SWH\Webhooks\Subscriptions::MIN_THRESHOLD ); ?>" max="<?php echo esc_attr( (string) \SWH\Webhooks\Subscriptions::MAX_THRESHOLD ); ?>" step="1" value="<?php echo esc_attr( (string) \SWH\Webhooks\Subscriptions::pause_threshold() ); ?>" aria-describedby="swh-webhook-threshold-help swh-webhook-threshold-error">
				<button type="button" id="swh-webhook-threshold-save" class="button"><?php esc_html_e( 'Save threshold', 'simple-wp-helpdesk' ); ?></button>
				<p id="swh-webhook-threshold-help" class="description"><?php esc_html_e( 'A delivery counts as failed once its last retry has failed. Test events never count. Resume a paused webhook from its row.', 'simple-wp-helpdesk' ); ?></p>
				<p id="swh-webhook-threshold-error" class="swh-webhooks-field-error" hidden></p>
			</div>
		</div>

		<?php /* Results and errors are announced here, as well as in a toast. */ ?>
		<div id="swh-webhooks-live" class="screen-reader-text" role="status" aria-live="polite" aria-atomic="true"></div>
	</fieldset>

	<?php /* Shown-once secret modal. The secret is put in by the script from the AJAX response and wiped on close. */ ?>
	<div id="swh-webhook-secret-modal" class="swh-apikey-modal swh-webhooks-modal" role="dialog" aria-modal="true" aria-labelledby="swh-webhook-secret-heading" aria-describedby="swh-webhook-secret-warning" hidden>
		<div class="swh-apikey-modal-backdrop" data-swh-webhook-backdrop></div>
		<div class="swh-apikey-modal-dialog" role="document">
			<div class="swh-apikey-modal-warning" id="swh-webhook-secret-warning">
				<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false" class="swh-apikey-modal-warning-icon"><path d="M1 21h22L12 2 1 21zm12-3h-2v-2h2v2zm0-4h-2v-4h2v4z"/></svg>
				<strong><?php esc_html_e( 'This is the only time you will see this secret. Copy it now. It cannot be shown again.', 'simple-wp-helpdesk' ); ?></strong>
			</div>
			<h2 id="swh-webhook-secret-heading"><?php esc_html_e( 'Signing secret', 'simple-wp-helpdesk' ); ?></h2>
			<p class="swh-apikey-modal-help">
				<?php esc_html_e( 'Your receiver uses this secret to check the X-SWH-Signature header of each delivery. Store it in your password manager or secrets vault before you close this window.', 'simple-wp-helpdesk' ); ?>
			</p>
			<div class="swh-apikey-plaintext-wrap">
				<label for="swh-webhook-secret-input" class="screen-reader-text"><?php esc_html_e( 'Signing secret (copy now, you will not see it again)', 'simple-wp-helpdesk' ); ?></label>
				<input type="text" id="swh-webhook-secret-input" form="swh-webhooks-form" class="swh-apikey-plaintext-input" readonly autocomplete="off" spellcheck="false" value="">
				<button type="button" id="swh-webhook-secret-copy" class="button button-primary swh-apikey-copy-btn">
					<span class="swh-apikey-copy-icon" aria-hidden="true">
						<svg viewBox="0 0 24 24" focusable="false"><path d="M16 1H4c-1.1 0-2 .9-2 2v14h2V3h12V1zm3 4H8c-1.1 0-2 .9-2 2v14c0 1.1.9 2 2 2h11c1.1 0 2-.9 2-2V7c0-1.1-.9-2-2-2zm0 16H8V7h11v14z"/></svg>
					</span>
					<span class="swh-webhook-secret-copy-label"><?php esc_html_e( 'Copy', 'simple-wp-helpdesk' ); ?></span>
				</button>
			</div>
			<div class="swh-apikey-modal-live-region" aria-live="polite" aria-atomic="true" id="swh-webhook-secret-live"></div>
			<div class="swh-apikey-modal-confirm" id="swh-webhook-secret-confirm" hidden>
				<p><?php esc_html_e( 'You have not copied the secret yet. Close anyway?', 'simple-wp-helpdesk' ); ?></p>
				<p class="swh-apikey-modal-confirm-actions">
					<button type="button" class="button" id="swh-webhook-secret-stay"><?php esc_html_e( 'Cancel', 'simple-wp-helpdesk' ); ?></button>
					<button type="button" class="button button-link-delete" id="swh-webhook-secret-leave"><?php esc_html_e( 'Close anyway', 'simple-wp-helpdesk' ); ?></button>
				</p>
			</div>
			<div class="swh-apikey-modal-footer">
				<button type="button" class="button" id="swh-webhook-secret-close"><?php esc_html_e( 'Close', 'simple-wp-helpdesk' ); ?></button>
			</div>
		</div>
	</div>

	<?php /* One confirmation dialog for delete and for a new secret. The script sets its text. */ ?>
	<div id="swh-webhook-confirm-modal" class="swh-apikey-modal swh-webhooks-modal swh-apikey-modal--revoke" role="dialog" aria-modal="true" aria-labelledby="swh-webhook-confirm-heading" aria-describedby="swh-webhook-confirm-desc" hidden>
		<div class="swh-apikey-modal-backdrop" data-swh-webhook-backdrop></div>
		<div class="swh-apikey-modal-dialog" role="document">
			<h2 id="swh-webhook-confirm-heading"></h2>
			<p id="swh-webhook-confirm-desc"></p>
			<div class="swh-apikey-modal-footer">
				<button type="button" class="button" id="swh-webhook-confirm-cancel"><?php esc_html_e( 'Cancel', 'simple-wp-helpdesk' ); ?></button>
				<button type="button" class="button button-link-delete" id="swh-webhook-confirm-ok"></button>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Print the empty form the webhook inputs are tied to.
 *
 * Called after the main settings form closes: forms cannot nest, and an input tied to
 * this one cannot block the main form's Save Changes.
 *
 * @since 4.2.0
 * @return void
 */
function swh_render_webhooks_anchor_form(): void {
	?>
	<form id="swh-webhooks-form" onsubmit="return false;" hidden aria-hidden="true"></form>
	<?php
}

/**
 * Load the script and styles on the Helpdesk Settings page only.
 *
 * @since 4.2.0
 * @param string $hook Current admin page hook suffix.
 * @return void
 */
function swh_webhooks_enqueue( $hook ): void {
	if ( 'helpdesk_ticket_page_swh-settings' !== $hook || ! current_user_can( 'manage_options' ) ) {
		return;
	}

	// The modal shell comes from the API Keys stylesheet.
	wp_enqueue_style( 'swh-webhooks', SWH_PLUGIN_URL . 'assets/swh-webhooks.css', array( 'swh-admin', 'swh-api-keys' ), SWH_VERSION );
	wp_enqueue_script( 'swh-webhooks', SWH_PLUGIN_URL . 'assets/swh-webhooks.js', array( 'swh-admin' ), SWH_VERSION, true );
	wp_localize_script( 'swh-webhooks', 'swhWebhooks', swh_webhooks_script_data() );
}
add_action( 'admin_enqueue_scripts', 'swh_webhooks_enqueue' );
