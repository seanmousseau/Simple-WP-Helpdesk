<?php
/**
 * Reporting dashboard UI: submenu page registration and report page render.
 *
 * @package Simple_WP_Helpdesk
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', 'swh_register_reports_submenu' );
/**
 * Registers the Reports submenu page under the Tickets CPT menu.
 *
 * @since 3.0.0
 * @return void
 */
function swh_register_reports_submenu() {
	add_submenu_page(
		'edit.php?post_type=helpdesk_ticket',
		__( 'Helpdesk Reports', 'simple-wp-helpdesk' ),
		__( 'Reports', 'simple-wp-helpdesk' ),
		'manage_options',
		'swh-reports',
		'swh_render_reports_page'
	);
}

add_action( 'admin_enqueue_scripts', 'swh_enqueue_reporting_assets' );
/**
 * Enqueues Chart.js and inline report JS on the Reports admin page.
 *
 * @since 3.0.0
 * @param string $hook The current admin page hook suffix.
 * @return void
 */
function swh_enqueue_reporting_assets( $hook ) {
	if ( 'helpdesk_ticket_page_swh-reports' !== $hook ) {
		return;
	}
	add_filter(
		'admin_body_class',
		function ( $classes ) {
			$theme = swh_admin_color_is_dark() ? 'dark' : 'light';
			return $classes . ' swh-helpdesk-admin swh-admin-theme-' . $theme;
		}
	);
	wp_enqueue_style( 'swh-shared', SWH_PLUGIN_URL . 'assets/swh-shared.css', array(), SWH_VERSION );
	wp_enqueue_style( 'swh-admin', SWH_PLUGIN_URL . 'assets/swh-admin.css', array( 'swh-shared' ), SWH_VERSION );
	// Shared admin JS: provides window.swhAnnounce() and the .swh-skip-link click handler (#341, #344).
	swh_enqueue_toast_script();
	wp_enqueue_script( 'swh-admin', SWH_PLUGIN_URL . 'assets/swh-admin.js', array( 'swh-toast' ), SWH_VERSION, true );
	wp_enqueue_script(
		'swh-chartjs',
		SWH_PLUGIN_URL . 'assets/vendor/chartjs/chart.umd.min.js',
		array(),
		'4.6.3',
		true
	);
	wp_enqueue_script(
		'swh-reports',
		SWH_PLUGIN_URL . 'assets/swh-reports.js',
		array( 'swh-chartjs' ),
		SWH_VERSION,
		true
	);
	$swh_defs            = swh_get_defaults();
	$swh_closed_status   = swh_get_string_option( 'swh_closed_status', is_string( $swh_defs['swh_closed_status'] ) ? $swh_defs['swh_closed_status'] : 'Closed' );
	$swh_resolved_status = swh_get_string_option( 'swh_resolved_status', is_string( $swh_defs['swh_resolved_status'] ) ? $swh_defs['swh_resolved_status'] : 'Resolved' );
	wp_localize_script(
		'swh-reports',
		'swhReports',
		array(
			'ajaxurl'      => admin_url( 'admin-ajax.php' ),
			'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
			'nonce'        => wp_create_nonce( 'swh_report_data' ),
			'inboxUrl'     => admin_url( 'edit.php?post_type=helpdesk_ticket' ),
			// The Open KPI counts every status except these two (swh_report_kpi_data_query).
			'doneStatuses' => array( $swh_closed_status, $swh_resolved_status ),
			'i18n'         => array(
				'opened'           => __( 'Opened', 'simple-wp-helpdesk' ),
				'open'             => __( 'Open', 'simple-wp-helpdesk' ),
				'delta_better'     => __( ' — better', 'simple-wp-helpdesk' ),
				'delta_worse'      => __( ' — worse', 'simple-wp-helpdesk' ),
				'delta_same'       => __( ' — no change', 'simple-wp-helpdesk' ),
				'closed'           => __( 'Closed', 'simple-wp-helpdesk' ),
				'loadError'        => __( 'Could not load report data.', 'simple-wp-helpdesk' ),
				'requestFailed'    => __( 'Request failed.', 'simple-wp-helpdesk' ),
				'serverError'      => __( 'Server error', 'simple-wp-helpdesk' ),
				/* translators: %s: average CSAT rating out of 5, e.g. 4.3 */
				'csat_value'       => __( '%s / 5', 'simple-wp-helpdesk' ),
				/* translators: %d: number of CSAT ratings (singular form) */
				'csat_count_one'   => _n( '%d rating', '%d ratings', 1, 'simple-wp-helpdesk' ),
				/* translators: %d: number of CSAT ratings (plural form) */
				'csat_count_other' => _n( '%d rating', '%d ratings', 2, 'simple-wp-helpdesk' ),
				'csat_none'        => __( 'No ratings yet', 'simple-wp-helpdesk' ),
			),
		)
	);

	// reports-v2 bundle: range selector + delta chips + drill-down (#359).
	$rv2_asset_file = SWH_PLUGIN_DIR . 'assets/dist/reports-v2.asset.php';
	$rv2_deps       = array();
	$rv2_version    = SWH_VERSION;
	if ( file_exists( $rv2_asset_file ) ) {
		$rv2_asset = include $rv2_asset_file; // phpcs:ignore WordPressVIPMinimum.Files.IncludingFile.UsingVariable
		if ( is_array( $rv2_asset ) ) {
			if ( isset( $rv2_asset['dependencies'] ) && is_array( $rv2_asset['dependencies'] ) ) {
				$rv2_deps = function_exists( 'swh_filter_known_script_deps' )
					? swh_filter_known_script_deps( $rv2_asset['dependencies'] )
					: array();
			}
			if ( isset( $rv2_asset['version'] ) && is_string( $rv2_asset['version'] ) ) {
				$rv2_version = $rv2_asset['version'];
			}
		}
	}
	// swh-reports renders the payloads reports-v2 fetches, so it loads first (#596).
	$rv2_deps[] = 'swh-reports';
	wp_enqueue_script(
		'swh-reports-v2',
		SWH_PLUGIN_URL . 'assets/dist/reports-v2.js',
		$rv2_deps,
		$rv2_version,
		true
	);
	// wp-scripts emits CSS from SCSS as style-<entry>[-rtl].css.
	wp_enqueue_style(
		'swh-reports-v2',
		SWH_PLUGIN_URL . 'assets/dist/style-reports-v2.css',
		array(),
		$rv2_version
	);
}

/**
 * Renders the Reports admin page with Chart.js canvas placeholders.
 *
 * @since 3.0.0
 * @return void
 */
function swh_render_reports_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		wp_die( esc_html__( 'Permission denied.', 'simple-wp-helpdesk' ) );
	}
	?>
	<div class="wrap">
		<a class="swh-skip-link" href="#swh-main-content"><?php esc_html_e( 'Skip to report content', 'simple-wp-helpdesk' ); ?></a>
		<h1><?php esc_html_e( 'Helpdesk Reports', 'simple-wp-helpdesk' ); ?></h1>
		<div id="swh-main-content" tabindex="-1">
		<div class="swh-reports-range-bar" role="toolbar" aria-label="<?php esc_attr_e( 'Reporting time range', 'simple-wp-helpdesk' ); ?>">
			<div class="swh-range-buttons" role="group">
				<button type="button" class="swh-range-btn" data-range="7d"><?php esc_html_e( '7d', 'simple-wp-helpdesk' ); ?></button>
				<button type="button" class="swh-range-btn is-active" data-range="30d"><?php esc_html_e( '30d', 'simple-wp-helpdesk' ); ?></button>
				<button type="button" class="swh-range-btn" data-range="90d"><?php esc_html_e( '90d', 'simple-wp-helpdesk' ); ?></button>
				<button type="button" class="swh-range-btn" data-range="ytd"><?php esc_html_e( 'YTD', 'simple-wp-helpdesk' ); ?></button>
				<button type="button" class="swh-range-btn" data-range="custom"><?php esc_html_e( 'Custom', 'simple-wp-helpdesk' ); ?></button>
			</div>
			<div class="swh-range-custom" hidden>
				<label><?php esc_html_e( 'From', 'simple-wp-helpdesk' ); ?>
					<input type="date" class="swh-range-from" />
				</label>
				<label><?php esc_html_e( 'To', 'simple-wp-helpdesk' ); ?>
					<input type="date" class="swh-range-to" />
				</label>
				<button type="button" class="button swh-range-apply"><?php esc_html_e( 'Apply', 'simple-wp-helpdesk' ); ?></button>
			</div>
			<div class="swh-range-label">
				<?php esc_html_e( 'Period:', 'simple-wp-helpdesk' ); ?>
				<span class="swh-range-current" data-current>—</span>
				<?php esc_html_e( 'vs prior:', 'simple-wp-helpdesk' ); ?>
				<span class="swh-range-prior" data-prior>—</span>
			</div>
		</div>
		<div class="swh-kpi-grid" id="swh-kpi-grid" aria-label="<?php esc_attr_e( 'Key performance indicators', 'simple-wp-helpdesk' ); ?>" aria-busy="true">
			<?php $swh_inbox_base = admin_url( 'edit.php?post_type=helpdesk_ticket' ); ?>
			<a class="swh-kpi-card" href="<?php echo esc_url( $swh_inbox_base ); ?>" title="<?php esc_attr_e( 'View all tickets', 'simple-wp-helpdesk' ); ?>">
				<svg class="swh-kpi-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 4H4C2.9 4 2 4.9 2 6v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V6c0-1.1-.9-2-2-2zm0 14H4v-6h16v6zM4 8V6h16v2H4z"/></svg>
				<div class="swh-skeleton swh-kpi-skeleton" id="swh-kpi-total-skeleton" aria-hidden="true"></div>
				<div data-metric="total" aria-live="polite" aria-atomic="true"><p class="swh-kpi-value" id="swh-kpi-total" hidden>&mdash;</p></div>
				<p class="swh-kpi-label"><?php esc_html_e( 'Total Tickets', 'simple-wp-helpdesk' ); ?></p>
			</a>
			<a class="swh-kpi-card swh-kpi-card--warning" href="<?php echo esc_url( $swh_inbox_base . '#filter=status:open' ); ?>" title="<?php esc_attr_e( 'View open tickets', 'simple-wp-helpdesk' ); ?>">
				<svg class="swh-kpi-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2C6.48 2 2 6.48 2 12s4.48 10 10 10 10-4.48 10-10S17.52 2 12 2zm-1 15v-4H7l5-8v4h4l-5 8z"/></svg>
				<div class="swh-skeleton swh-kpi-skeleton" id="swh-kpi-open-skeleton" aria-hidden="true"></div>
				<div data-metric="open" aria-live="polite" aria-atomic="true"><p class="swh-kpi-value" id="swh-kpi-open" hidden>&mdash;</p></div>
				<p class="swh-kpi-label"><?php esc_html_e( 'Open Tickets', 'simple-wp-helpdesk' ); ?></p>
			</a>
			<div class="swh-kpi-card swh-kpi-card--success">
				<svg class="swh-kpi-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a10 10 0 1 0 0 20A10 10 0 0 0 12 2zm.75 14.5h-1.5V11h1.5v5.5zm0-7h-1.5V8h1.5v1.5z"/></svg>
				<div class="swh-skeleton swh-kpi-skeleton" id="swh-kpi-resolution-skeleton" aria-hidden="true"></div>
				<div data-metric="resolution" aria-live="polite" aria-atomic="true"><p class="swh-kpi-value" id="swh-kpi-resolution" hidden>&mdash;</p></div>
				<p class="swh-kpi-label"><?php esc_html_e( 'Avg. Resolution', 'simple-wp-helpdesk' ); ?></p>
			</div>
			<div class="swh-kpi-card swh-kpi-card--success">
				<svg class="swh-kpi-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M20 2H4c-1.1 0-2 .9-2 2v18l4-4h14c1.1 0 2-.9 2-2V4c0-1.1-.9-2-2-2z"/></svg>
				<div class="swh-skeleton swh-kpi-skeleton" id="swh-kpi-first-response-skeleton" aria-hidden="true"></div>
				<div data-metric="first-response" aria-live="polite" aria-atomic="true"><p class="swh-kpi-value" id="swh-kpi-first-response" hidden>&mdash;</p></div>
				<p class="swh-kpi-label"><?php esc_html_e( 'Avg. First Response', 'simple-wp-helpdesk' ); ?></p>
			</div>
			<?php /* Shown whenever ratings exist in the range (JS un-hides it); rendered visible when CSAT is on. */ ?>
			<?php $swh_csat_on = (bool) swh_get_option( 'portal', 'csat_enabled', true ); ?>
			<div class="swh-kpi-card" id="swh-kpi-csat-card" data-csat-enabled="<?php echo $swh_csat_on ? '1' : '0'; ?>"<?php echo $swh_csat_on ? '' : ' hidden'; ?>>
				<svg class="swh-kpi-icon" viewBox="0 0 24 24" aria-hidden="true"><path d="M12 17.27 18.18 21l-1.64-7.03L22 9.24l-7.19-.61L12 2 9.19 8.63 2 9.24l5.46 4.73L5.82 21z"/></svg>
				<div class="swh-skeleton swh-kpi-skeleton" id="swh-kpi-csat-skeleton" aria-hidden="true"></div>
				<div data-metric="csat" aria-live="polite" aria-atomic="true">
					<p class="swh-kpi-value" id="swh-kpi-csat" hidden>&mdash;</p>
					<p class="swh-kpi-count" id="swh-kpi-csat-count" hidden></p>
				</div>
				<p class="swh-kpi-label"><?php esc_html_e( 'Satisfaction (CSAT)', 'simple-wp-helpdesk' ); ?></p>
			</div>
		</div>
		<p id="swh-kpi-error" class="swh-chart-empty" role="alert" hidden></p>
		<div class="swh-report-grid">
			<div class="swh-report-card" id="swh-report-card-status" data-report-type="status_breakdown" data-filter-key="status" aria-busy="true">
				<header class="swh-report-card-header">
					<h2><?php esc_html_e( 'Tickets by Status', 'simple-wp-helpdesk' ); ?></h2>
					<span class="swh-report-delta" data-delta-for="status_breakdown">—</span>
				</header>
				<div class="swh-skeleton swh-chart-skeleton" id="swh-chart-status-skeleton" aria-hidden="true"></div>
				<div class="swh-report-chart" id="swh-chart-status-wrap" data-clickable="1">
					<canvas id="swh-chart-status" height="200" hidden></canvas>
				</div>
				<p id="swh-chart-status-empty" class="swh-chart-empty" hidden><?php esc_html_e( 'No ticket data yet.', 'simple-wp-helpdesk' ); ?></p>
			</div>
			<div class="swh-report-card" id="swh-report-card-trend" data-report-type="weekly_trend" aria-busy="true">
				<header class="swh-report-card-header">
					<h2><?php esc_html_e( 'Weekly Trend', 'simple-wp-helpdesk' ); ?></h2>
					<span class="swh-report-delta" data-delta-for="weekly_trend">—</span>
				</header>
				<div class="swh-skeleton swh-chart-skeleton" id="swh-chart-trend-skeleton" aria-hidden="true"></div>
				<canvas id="swh-chart-trend" height="200" hidden></canvas>
				<p id="swh-chart-trend-empty" class="swh-chart-empty" hidden><?php esc_html_e( 'No ticket data yet.', 'simple-wp-helpdesk' ); ?></p>
			</div>
			<div class="swh-report-card" data-report-type="avg_resolution_time">
				<header class="swh-report-card-header">
					<h2><?php esc_html_e( 'Avg. Resolution Time', 'simple-wp-helpdesk' ); ?></h2>
					<span class="swh-report-delta" data-delta-for="avg_resolution_time">—</span>
				</header>
				<p id="swh-avg-resolution" class="swh-stat-value">&mdash;</p>
			</div>
			<div class="swh-report-card" data-report-type="first_response_time">
				<header class="swh-report-card-header">
					<h2><?php esc_html_e( 'First Response Time', 'simple-wp-helpdesk' ); ?></h2>
					<span class="swh-report-delta" data-delta-for="first_response_time">—</span>
				</header>
				<p id="swh-avg-first-response" class="swh-stat-value">&mdash;</p>
			</div>
		</div>
		</div><!-- #swh-main-content -->
	</div>
	<?php
}
