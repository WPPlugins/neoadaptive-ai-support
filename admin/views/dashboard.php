<?php
/**
 * Admin Dashboard View.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// The Dashboard opens on the last 30 days: a week is too short to judge a small shop's chat traffic.
$ecomai_dash_period = '30d';
$stats        = ECOMAI()->conversation->get_stats( $ecomai_dash_period );
$api_provider = get_option( 'ecomai_provider', 'openai' );

// The provider that really runs (an option left by an earlier setup may name one this site cannot use).
$runtime_provider = in_array( $api_provider, ECOMAI_API_Handler::providers(), true ) ? $api_provider : 'openai';
$has_api_key  = ECOMAI()->api->has_credentials( $runtime_provider );
$trend_vals   = ! empty( $stats['daily_trend'] ) ? array_column( $stats['daily_trend'], 'conversations' ) : array();
$trend_max    = max( 1, empty( $trend_vals ) ? 0 : max( $trend_vals ) );

// The sections of the dashboard: each is a <section> with a title and a subtitle.
$ecomai_dash_sections = array(
	'at-a-glance'        => array(
		'title'    => __( 'At a glance', 'neoadaptive-ai-support' ),
		'subtitle' => __( 'Is everything working right now?', 'neoadaptive-ai-support' ),
	),
	'performance-kpis'   => array(
		'title'    => __( 'This period', 'neoadaptive-ai-support' ),
		'subtitle' => __( "How's the chatbot performing this period?", 'neoadaptive-ai-support' ),
	),
	'money'              => array(
		'title'    => __( 'Sales', 'neoadaptive-ai-support' ),
		'subtitle' => __( 'What revenue is the chatbot driving + quick actions.', 'neoadaptive-ai-support' ),
	),
	'performance-charts' => array(
		'title'    => __( 'Activity', 'neoadaptive-ai-support' ),
		'subtitle' => __( 'Daily volume + when customers chat.', 'neoadaptive-ai-support' ),
	),
	'customer-voice'     => array(
		'title'    => __( 'Customers', 'neoadaptive-ai-support' ),
		'subtitle' => __( 'Are customers happy and what are they asking about?', 'neoadaptive-ai-support' ),
	),
	'team'               => array(
		'title'    => __( 'Team', 'neoadaptive-ai-support' ),
		'subtitle' => __( "How's your team performing right now?", 'neoadaptive-ai-support' ),
	),
	'reference'          => array(
		'title'    => __( 'Knowledge', 'neoadaptive-ai-support' ),
		'subtitle' => __( 'Knowledge base and per-page chat activity.', 'neoadaptive-ai-support' ),
	),
);
/**
 * Report sections of the Dashboard (key => title, subtitle). A filter adds its own.
 *
 * @param array $sections Sections.
 */
$ecomai_dash_sections = (array) apply_filters( 'ecomai_dashboard_section_titles', $ecomai_dash_sections );

// Dashboard layout: the top of the page (sentence, "Needs you", figures) is always on screen; the
// reports follow, one tab each, Activity first and open by default.
$ecomai_dash_tab_of = array(
	'at-a-glance'        => '',
	'performance-kpis'   => '',
	'performance-charts' => 'activity',
	'customer-voice'     => 'customers',
	'money'              => 'sales',
	'team'               => 'team',
	'reference'          => 'knowledge',
);
$ecomai_dash_tabs = array(
	'activity'    => __( 'Activity', 'neoadaptive-ai-support' ),
	'customers'   => __( 'Customers', 'neoadaptive-ai-support' ),
	'sales'       => __( 'Sales', 'neoadaptive-ai-support' ),
	'team'        => __( 'Team', 'neoadaptive-ai-support' ),
	'knowledge'   => __( 'Knowledge', 'neoadaptive-ai-support' ),
);
/**
 * Report tabs of the Dashboard (key => label) and the tab of each report section. A filter
 * adds its tabs and sections.
 *
 * @param array $tabs Tabs.
 */
$ecomai_dash_tabs   = (array) apply_filters( 'ecomai_dashboard_tabs', $ecomai_dash_tabs );
$ecomai_dash_tab_of = (array) apply_filters( 'ecomai_dashboard_tab_of', $ecomai_dash_tab_of );

/**
 * Emit a section's opening tag + header. Caller must close with </section>.
 */
$ecomai_dash_section_open = function( $key ) use ( $ecomai_dash_sections, $ecomai_dash_tab_of ) {
	if ( ! isset( $ecomai_dash_sections[ $key ] ) ) {
		return;
	}
	$meta    = $ecomai_dash_sections[ $key ];
	$classes = 'ecomai-dash-section';
	?>
	<section class="<?php echo esc_attr( $classes ); ?>" data-section-key="<?php echo esc_attr( $key ); ?>" data-dash-tab="<?php echo esc_attr( $ecomai_dash_tab_of[ $key ] ?? '' ); ?>">
		<header class="ecomai-dash-section-header">
			<h2 class="ecomai-dash-section-title"><?php echo esc_html( $meta['title'] ); ?></h2>
			<p class="ecomai-dash-section-subtitle"><?php echo esc_html( $meta['subtitle'] ); ?></p>
		</header>
	<?php
};

// Active Conversations: at most 5 live sessions (status active, with_agent or
// escalated), most recent activity first.
global $wpdb;
$ecomai_dash_active_convs = array();
if ( $wpdb instanceof wpdb ) {
	$conv_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
	$ecomai_dash_active_convs = $wpdb->get_results(
		"SELECT id, session_id, user_name, user_email, status, message_count, satisfaction_rating, updated_at
		 FROM {$conv_table}
		 WHERE status IN ('active', 'with_agent', 'escalated')
		 ORDER BY updated_at DESC
		 LIMIT 5",
		ARRAY_A
	);
	if ( ! is_array( $ecomai_dash_active_convs ) ) {
		$ecomai_dash_active_convs = array();
	}
}
?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-dashboard-style-1', 'admin/assets/views/dashboard-1.css' ); ?>
<?php
$ecomai_dash_live = current_user_can( 'manage_options' ) ? ECOMAI_Admin::dashboard_live_data() : array( 'open' => 0, 'waiting' => 0, 'with_agent' => 0, 'list' => array() );
?>
<div class="ecomai-dn" id="ecomai-dn" data-tab="activity">

<div class="ecomai-view-header ecomai-dashboard-header">
	<div class="ecomai-dashboard-header-copy">
		<h1><?php esc_html_e( 'Dashboard', 'neoadaptive-ai-support' ); ?></h1>
		<p class="ecomai-subtitle ecomai-dn-live"><span class="ecomai-dn-pulse" aria-hidden="true"></span><span id="ecomai-dn-live-text"><?php esc_html_e( 'Live', 'neoadaptive-ai-support' ); ?></span></p>
		<span class="ecomai-print-period-stamp" id="ecomai-print-period-stamp"></span>
	</div>
	<div class="ecomai-header-actions ecomai-dashboard-actions">
		<div class="ecomai-dashboard-period-row">
		<div class="ecomai-period-selector" id="ecomai-period-selector">
			<button class="ecomai-period-btn" data-period="7d"><?php esc_html_e( '7 Days', 'neoadaptive-ai-support' ); ?></button>
			<button class="ecomai-period-btn active" data-period="30d"><?php esc_html_e( '30 Days', 'neoadaptive-ai-support' ); ?></button>
			<button class="ecomai-period-btn" data-period="all"><?php esc_html_e( 'All Time', 'neoadaptive-ai-support' ); ?></button>
		</div>
		</div>
		<div class="ecomai-dashboard-tool-row">

		<span id="ecomai-dash-updated" class="ecomai-dashboard-updated"></span>
		<div class="ecomai-export-btns ecomai-dashboard-export-group">
			<div class="ecomai-dashboard-export-buttons">
				<button id="ecomai-dash-export-csv-btn" class="ecomai-btn ecomai-btn-ghost" title="<?php echo esc_attr__( 'Export CSV', 'neoadaptive-ai-support' ); ?>">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="8" y1="13" x2="16" y2="13"></line><line x1="8" y1="17" x2="16" y2="17"></line></svg>
					CSV
				</button>
				<button id="ecomai-export-pdf-btn" class="ecomai-btn ecomai-btn-ghost" title="<?php echo esc_attr__( 'Print / Save as PDF', 'neoadaptive-ai-support' ); ?>">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 6 2 18 2 18 9"></polyline><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"></path><rect x="6" y="14" width="12" height="8"></rect></svg>
					PDF
				</button>
			</div>
		</div>
		<button id="ecomai-clear-cache-btn" class="ecomai-btn ecomai-btn-ghost" title="<?php esc_attr_e( 'Clear Cache', 'neoadaptive-ai-support' ); ?>">
			<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"></polyline><path d="M3.51 15a9 9 0 1 0 .49-3.51"></path></svg>
			<?php esc_html_e( 'Clear Cache', 'neoadaptive-ai-support' ); ?>
		</button>
		</div>
	</div>
</div>

<?php
$ecomai_gap_count = current_user_can( 'manage_options' ) ? ECOMAI()->knowledge->count_knowledge_gaps() : 0;
?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-dashboard-style-next', 'admin/assets/views/dashboard-next.css' ); ?>

<?php /* Top of the page: one sentence saying how things stand, every open conversation as a dot,
        and the short list of things that need a person. Refreshed by dashboard-next.js. */ ?>
<section class="ecomai-dash-section ecomai-dn-top" data-section-key="at-a-glance" data-dash-tab="">
	<?php
	$ecomai_dn_l10n = array(
		'ai'     => __( 'with the assistant', 'neoadaptive-ai-support' ),
		'wait'   => __( 'waiting for a person', 'neoadaptive-ai-support' ),
		'agent'  => __( 'with a person', 'neoadaptive-ai-support' ),
		/* translators: %d: minutes. */
		'min'    => __( 'last message %d min ago', 'neoadaptive-ai-support' ),
		'now'    => __( 'last message just now', 'neoadaptive-ai-support' ),
		/* translators: %d: hours. */
		'hours'  => __( 'last message %d h ago', 'neoadaptive-ai-support' ),
		/* translators: %d: days. */
		'days'   => __( 'last message %d days ago', 'neoadaptive-ai-support' ),
		/* translators: %d: minutes, short form shown on a conversation chip. */
		'tmin'   => __( '%d min', 'neoadaptive-ai-support' ),
		/* translators: %d: hours, short form shown on a conversation chip. */
		'thour'  => __( '%d h', 'neoadaptive-ai-support' ),
		/* translators: %d: days, short form shown on a conversation chip. */
		'tday'   => __( '%d d', 'neoadaptive-ai-support' ),
		'tnow'   => __( 'now', 'neoadaptive-ai-support' ),
		/* translators: %d: number of further open conversations not shown as chips. */
		'more'   => __( '+%d more', 'neoadaptive-ai-support' ),
		'live'   => __( 'Live, updated just now', 'neoadaptive-ai-support' ),
		/* translators: %d: seconds. */
		'ago'    => __( 'Live, updated %d s ago', 'neoadaptive-ai-support' ),
		/* translators: %d: number of things to do. */
		'things' => __( '%d to handle', 'neoadaptive-ai-support' ),
		'clear'  => __( 'all clear', 'neoadaptive-ai-support' ),
	);
	$ecomai_dn_state = ! $has_api_key ? 'is-off' : ( $ecomai_dash_live['waiting'] > 0 ? 'is-wait' : '' );
	?>
	<div class="ecomai-dn-hero <?php echo esc_attr( $ecomai_dn_state ); ?>" id="ecomai-dn-hero">
		<span class="ecomai-dn-pulse" aria-hidden="true"></span>
		<p class="ecomai-dn-say" id="ecomai-dn-say"><?php echo wp_kses( ECOMAI_Admin::dashboard_hero_sentence( $ecomai_dash_live, $has_api_key ), ECOMAI_Assets::allowed_html() ); ?></p>
		<div class="ecomai-dn-dots" id="ecomai-dn-dots"
			data-live="<?php echo esc_attr( wp_json_encode( $ecomai_dash_live['list'] ) ); ?>"
			data-open="<?php echo esc_attr( (int) $ecomai_dash_live['open'] ); ?>"
			data-url="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-conversations' ) ); ?>"
			data-l10n="<?php echo esc_attr( wp_json_encode( $ecomai_dn_l10n ) ); ?>"
			aria-label="<?php esc_attr_e( 'Open conversations', 'neoadaptive-ai-support' ); ?>"></div>
		<div class="ecomai-dn-meta">
			<?php if ( $has_api_key ) : ?>
				<span>
					<?php
					$ecomai_provider_names = wp_list_pluck( ECOMAI_Admin::get_providers_catalog(), 'label' );
					/* translators: %s: AI provider name. */
					echo esc_html( sprintf( __( 'Connected to %s', 'neoadaptive-ai-support' ), $ecomai_provider_names[ $runtime_provider ] ?? ucfirst( $runtime_provider ) ) );
					?>
				</span>
				<button id="ecomai-test-connection-btn" class="ecomai-dn-ghost" type="button"><?php esc_html_e( 'Test Connection', 'neoadaptive-ai-support' ); ?></button>
				<span id="ecomai-connection-test-result" class="ecomai-badge"></span>
			<?php else : ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-settings-api' ) ); ?>" class="ecomai-dn-ghost"><?php esc_html_e( 'Configure Now', 'neoadaptive-ai-support' ); ?></a>
			<?php endif; ?>
		</div>
	</div>

	<div class="ecomai-dn-needs">
		<div class="ecomai-dn-needs-head"><span><?php esc_html_e( 'Needs you', 'neoadaptive-ai-support' ); ?></span><small id="ecomai-dn-needs-count"></small></div>
		<?php ECOMAI_Admin_Setup::render_card(); // Setup guide: shown until the five steps are done or it is hidden. ?>
		<?php ECOMAI_Admin_Review::render_card(); // Review request: after two weeks and ten conversations, once. ?>
		<!-- Anomaly Banner (populated by JS when anomalies are detected) -->
		<div id="ecomai-anomaly-banner" class="ecomai-anomaly-banner" style="display:none;"></div>
		<!-- Things to do (populated by JS from the stats answer) -->
		<div id="ecomai-actionables-bar" class="ecomai-actionables-bar" style="display:none;"></div>
		<?php if ( $ecomai_gap_count > 0 ) : ?>
			<a class="ecomai-action-tile sev-warn ecomai-dn-need-static" href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-knowledge-base#ecomai-kb-gaps-card' ) ); ?>">
				<div class="ecomai-action-tile-body">
					<div class="ecomai-action-tile-count"><?php echo esc_html( number_format_i18n( $ecomai_gap_count ) ); ?></div>
					<div class="ecomai-action-tile-label"><?php echo esc_html( _n( 'question your assistant could not answer', 'questions your assistant could not answer', $ecomai_gap_count, 'neoadaptive-ai-support' ) ); ?></div>
				</div>
				<span class="ecomai-action-tile-cta"><?php esc_html_e( 'Review and answer', 'neoadaptive-ai-support' ); ?></span>
			</a>
		<?php endif; ?>
		<?php
		$ecomai_unusable = current_user_can( 'manage_options' ) ? ECOMAI()->knowledge->unusable_knowledge() : array( 'unfinished' => 0, 'docs_no_summary' => 0 );
		if ( $ecomai_unusable['unfinished'] > 0 ) :
			?>
			<a class="ecomai-action-tile sev-warn ecomai-dn-need-static" href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-knowledge-base#ecomai-kb-unusable' ) ); ?>">
				<div class="ecomai-action-tile-body">
					<div class="ecomai-action-tile-count"><?php echo esc_html( number_format_i18n( $ecomai_unusable['unfinished'] ) ); ?></div>
					<div class="ecomai-action-tile-label"><?php echo esc_html( _n( 'knowledge entry is an unfinished template your assistant ignores', 'knowledge entries are unfinished templates your assistant ignores', $ecomai_unusable['unfinished'], 'neoadaptive-ai-support' ) ); ?></div>
				</div>
				<span class="ecomai-action-tile-cta"><?php esc_html_e( 'Fill them in', 'neoadaptive-ai-support' ); ?></span>
			</a>
		<?php endif; ?>
		<p class="ecomai-dn-clear" id="ecomai-dn-clear" hidden><?php esc_html_e( 'Nothing needs you right now.', 'neoadaptive-ai-support' ); ?></p>
	</div>
</section>


<?php $ecomai_dash_section_open( 'performance-kpis' ); ?>

<!-- Stats Cards Row (6 cards) -->
<div class="ecomai-stats-grid-6">
	<!-- Total Sessions -->
	<div class="ecomai-stat-card ecomai-stat-card--enhanced">
		<div class="ecomai-stat-icon ecomai-icon-indigo">
			<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
		</div>
		<div class="ecomai-stat-content">
			<div class="ecomai-stat-value" id="stat-total-sessions"><?php echo esc_html( number_format_i18n( (int) $stats['total_sessions'] ) ); ?></div>
			<div class="ecomai-stat-label"><?php esc_html_e( 'Total Sessions', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-period" id="stat-sessions-period"><?php esc_html_e( 'Last 30 Days', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-delta" id="delta-sessions" data-metric="sessions"></div>
		</div>
		<div class="ecomai-stat-sparkline" id="spark-sessions" data-metric="sessions" data-color="#6366f1"></div>
	</div>

	<!-- Messages (period) -->
	<div class="ecomai-stat-card ecomai-stat-card--enhanced">
		<div class="ecomai-stat-icon ecomai-icon-blue">
			<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
		</div>
		<div class="ecomai-stat-content">
			<div class="ecomai-stat-value" id="stat-messages-today"><?php echo esc_html( number_format_i18n( (int) $stats['messages_today'] ) ); ?></div>
			<div class="ecomai-stat-label"><?php esc_html_e( 'Messages', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-period" id="stat-messages-period"><?php esc_html_e( 'Last 30 Days', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-delta" id="delta-messages" data-metric="messages"></div>
		</div>
		<div class="ecomai-stat-sparkline" id="spark-messages" data-metric="messages" data-color="#2563eb"></div>
	</div>

	<!-- Satisfaction -->
	<div class="ecomai-stat-card ecomai-stat-card--enhanced">
		<div class="ecomai-stat-icon ecomai-icon-yellow">
			<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="12 2 15.09 8.26 22 9.27 17 14.14 18.18 21.02 12 17.77 5.82 21.02 7 14.14 2 9.27 8.91 8.26 12 2"></polygon></svg>
		</div>
		<div class="ecomai-stat-content">
			<div class="ecomai-stat-value" id="stat-satisfaction"><?php echo $stats['avg_satisfaction'] > 0 ? esc_html( $stats['avg_satisfaction'] . '/5' ) : '&mdash;'; ?></div>
			<div class="ecomai-stat-label"><?php esc_html_e( 'Avg Satisfaction', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-period" id="stat-satisfaction-period"><?php esc_html_e( 'Last 30 Days', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-delta" id="delta-satisfaction" data-metric="satisfaction"></div>
			<div class="ecomai-stat-sub"><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d ratings', 'neoadaptive-ai-support' ), $stats['total_ratings'] ) ); ?></div>
		</div>
		<div class="ecomai-stat-sparkline" id="spark-satisfaction" data-metric="satisfaction" data-color="#f59e0b"></div>
	</div>

	<!-- Resolution Rate -->
	<div class="ecomai-stat-card ecomai-stat-card--enhanced">
		<div class="ecomai-stat-icon ecomai-icon-green">
			<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
		</div>
		<div class="ecomai-stat-content">
			<div class="ecomai-stat-value" id="stat-resolution"><?php echo esc_html( $stats['resolution_rate'] . '%' ); ?></div>
			<div class="ecomai-stat-label"><?php esc_html_e( 'AI Resolution Rate', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-period" id="stat-resolution-period"><?php esc_html_e( 'Last 30 Days', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-delta" id="delta-resolution" data-metric="resolution"></div>
			<div class="ecomai-stat-sub" id="stat-resolution-sub"><?php echo esc_html( sprintf( /* translators: 1: conversations handled without a person, 2: all conversations of the period */ __( '%1$d of %2$d without a person', 'neoadaptive-ai-support' ), (int) ( $stats['period_ai_only'] ?? 0 ), (int) ( $stats['period_total'] ?? 0 ) ) ); ?></div>
		</div>
		<div class="ecomai-stat-sparkline" id="spark-resolution" data-metric="resolution" data-color="#10b981"></div>
	</div>

	<!-- Escalations (period) -->
	<div class="ecomai-stat-card ecomai-stat-card--enhanced">
		<div class="ecomai-stat-icon ecomai-icon-orange">
			<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path><line x1="12" y1="9" x2="12" y2="13"></line><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
		</div>
		<div class="ecomai-stat-content">
			<div class="ecomai-stat-value" id="stat-escalations-today"><?php echo esc_html( number_format_i18n( (int) $stats['escalations_period'] ) ); ?></div>
			<div class="ecomai-stat-label"><?php esc_html_e( 'Escalations', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-period" id="stat-escalations-period"><?php esc_html_e( 'Last 30 Days', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-delta ecomai-delta--inverse" id="delta-escalations" data-metric="escalations"></div>
		</div>
		<div class="ecomai-stat-sparkline" id="spark-escalations" data-metric="escalations" data-color="#ef4444"></div>
	</div>

	<!-- Active Right Now -->
	<div class="ecomai-stat-card ecomai-stat-card--enhanced">
		<div class="ecomai-stat-icon ecomai-icon-cyan">
			<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
		</div>
		<div class="ecomai-stat-content">
			<div class="ecomai-stat-value" id="stat-active-now"><span class="ecomai-live-dot"></span><?php echo esc_html( number_format_i18n( (int) $stats['active_now'] ) ); ?></div>
			<div class="ecomai-stat-label"><?php esc_html_e( 'Active Right Now', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-stat-period"><?php esc_html_e( 'Live now', 'neoadaptive-ai-support' ); ?></div>
		</div>
		<div class="ecomai-stat-sparkline" id="spark-active-now" data-metric="active_now" data-color="#0891b2"></div>
	</div>
</div>

</section>

<nav class="ecomai-dn-tabs" id="ecomai-dn-tabs" role="tablist" aria-label="<?php esc_attr_e( 'Reports', 'neoadaptive-ai-support' ); ?>">
	<?php foreach ( $ecomai_dash_tabs as $_tab_key => $_tab_label ) : ?>
		<button type="button" role="tab" data-tab="<?php echo esc_attr( $_tab_key ); ?>" aria-selected="<?php echo 'activity' === $_tab_key ? 'true' : 'false'; ?>"><?php echo esc_html( $_tab_label ); ?></button>
	<?php endforeach; ?>
	<span class="ecomai-dn-ink" id="ecomai-dn-ink" aria-hidden="true"></span>
</nav>

<?php $ecomai_dash_section_open( 'money' ); ?>

<!-- Revenue Impact Section -->
<?php
	$rev = ! empty( $stats['revenue_stats'] ) ? $stats['revenue_stats'] : array();
	$has_revenue = ! empty( $rev ) && ( ( $rev['total_orders'] ?? 0 ) > 0 || class_exists( 'WooCommerce' ) );
	$currency_symbol = function_exists( 'get_woocommerce_currency_symbol' ) ? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' ) : '€';
	$rev_period_label = isset( $rev['period_label'] ) && $rev['period_label'] ? $rev['period_label'] : __( 'Last 30 Days', 'neoadaptive-ai-support' );

	// Helper to format currency.
	$fmt_currency = function( $amount ) use ( $currency_symbol ) {
		return $currency_symbol . number_format( (float) $amount, 2 );
	};
?>
<?php if ( class_exists( 'WooCommerce' ) ) : ?>
<div class="ecomai-revenue-section" id="ecomai-revenue-section">

	<!-- KPI Cards -->
	<div class="ecomai-revenue-cards">
		<div class="ecomai-rev-card">
			<div class="ecomai-rev-card-label"><?php esc_html_e( 'Chat Revenue', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-rev-card-value revenue" id="rev-total"><?php echo esc_html( $fmt_currency( $rev['total_revenue'] ?? 0 ) ); ?></div>
			<div class="ecomai-rev-card-sub" id="rev-total-sub"><?php echo esc_html( ( $rev['total_orders'] ?? 0 ) . ' ' . __( 'orders', 'neoadaptive-ai-support' ) ); ?></div>
		</div>
		<div class="ecomai-rev-card">
			<div class="ecomai-rev-card-label"><?php esc_html_e( 'Chat Orders', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-rev-card-value" id="rev-orders"><?php echo esc_html( $rev['total_orders'] ?? 0 ); ?></div>
			<div class="ecomai-rev-card-sub"><?php echo esc_html( sprintf( /* translators: %s: text */ __( '%s today', 'neoadaptive-ai-support' ), $rev['orders_today'] ?? 0 ) ); ?></div>
		</div>
		<div class="ecomai-rev-card">
			<div class="ecomai-rev-card-label"><?php esc_html_e( 'Conversion Rate', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-rev-card-value" id="rev-conversion"><?php echo esc_html( ( $rev['conversion_rate'] ?? 0 ) . '%' ); ?></div>
			<div class="ecomai-rev-card-sub"><?php esc_html_e( 'Conversations → Orders', 'neoadaptive-ai-support' ); ?></div>
		</div>
		<div class="ecomai-rev-card">
			<div class="ecomai-rev-card-label"><?php esc_html_e( 'Avg Order Value', 'neoadaptive-ai-support' ); ?></div>
			<div class="ecomai-rev-card-value" id="rev-aov"><?php echo esc_html( $fmt_currency( $rev['avg_order_value'] ?? 0 ) ); ?></div>
			<div class="ecomai-rev-card-sub" id="rev-aov-sub">
				<?php
				$site_aov = (float) ( $rev['site_avg_order_value'] ?? 0 );
				$chat_aov = (float) ( $rev['avg_order_value'] ?? 0 );
				if ( $site_aov > 0 && $chat_aov > 0 ) {
					$aov_diff = round( ( ( $chat_aov - $site_aov ) / $site_aov ) * 100, 1 );
					if ( $aov_diff > 0 ) {
						echo '<span class="ecomai-rev-up">+' . esc_html( $aov_diff ) . '%</span> ';
					} elseif ( $aov_diff < 0 ) {
						echo '<span class="ecomai-rev-down">' . esc_html( $aov_diff ) . '%</span> ';
					}
					echo esc_html( __( 'vs site avg', 'neoadaptive-ai-support' ) . ' ' . $currency_symbol . number_format( $site_aov, 2 ) );
				} else {
					esc_html_e( 'No comparison data yet', 'neoadaptive-ai-support' );
				}
				?>
			</div>
		</div>
	</div>

	<!-- Today's revenue + Top Products -->
	<div class="ecomai-rev-breakdown">
		<div class="ecomai-card">
			<div class="ecomai-card-header">
				<?php
				/**
				 * Title of the card that holds the "Revenue Today" tile and the tiles added on
				 * ecomai_dashboard_revenue_tiles.
				 *
				 * @param string $title Title.
				 */
				?>
				<h2><?php echo esc_html( (string) apply_filters( 'ecomai_dashboard_revenue_card_title', __( 'Revenue Today', 'neoadaptive-ai-support' ) ) ); ?></h2>
			</div>
			<div class="ecomai-card-body">
				<div class="ecomai-rev-split-grid" id="rev-split-grid">
					<?php
					/**
					 * More tiles of this card, before "Revenue Today". The
					 * script event `ecomai:dashboard-revenue` (on document; detail: data, period, formatCurrency)
					 * tells when the figures were refreshed.
					 *
					 * @param array    $rev          Revenue figures of the period.
					 * @param callable $fmt_currency Formats an amount with the shop's currency.
					 */
					do_action( 'ecomai_dashboard_revenue_tiles', $rev, $fmt_currency );
					?>
					<div class="ecomai-rev-split-item">
						<div class="ecomai-rev-split-val" style="color:var(--ecomai-gray-700);" id="rev-today"><?php echo esc_html( $fmt_currency( $rev['revenue_today'] ?? 0 ) ); ?></div>
						<div class="ecomai-rev-split-label"><?php esc_html_e( 'Revenue Today', 'neoadaptive-ai-support' ); ?></div>
						<div class="ecomai-rev-split-sub" id="rev-today-sub"><?php echo esc_html( ( $rev['orders_today'] ?? 0 ) . ' ' . __( 'orders', 'neoadaptive-ai-support' ) ); ?></div>
					</div>
				</div>
			</div>
		</div>

		<div class="ecomai-card">
			<div class="ecomai-card-header">
				<h2><?php esc_html_e( 'Top Products from Chat', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="topprod-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
			</div>
			<div class="ecomai-card-body" id="rev-top-products-body">
				<?php if ( ! empty( $rev['top_products'] ) ) : ?>
					<ul class="ecomai-rev-top-products" id="rev-top-products-list">
						<?php foreach ( $rev['top_products'] as $tp ) : ?>
						<li>
							<span class="ecomai-rev-prod-name"><?php echo esc_html( $tp['name'] ); ?></span>
							<div class="ecomai-rev-prod-stats">
								<div>
									<div class="ecomai-rev-prod-stat-val"><?php echo esc_html( $tp['quantity'] ); ?></div>
									<div class="ecomai-rev-prod-stat-label"><?php esc_html_e( 'Sold', 'neoadaptive-ai-support' ); ?></div>
								</div>
								<div>
									<div class="ecomai-rev-prod-stat-val"><?php echo esc_html( $currency_symbol . number_format( $tp['revenue'], 2 ) ); ?></div>
									<div class="ecomai-rev-prod-stat-label"><?php esc_html_e( 'Revenue', 'neoadaptive-ai-support' ); ?></div>
								</div>
							</div>
						</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p style="color:var(--ecomai-gray-400);text-align:center;padding:24px 0;" id="rev-top-products-empty"><?php esc_html_e( 'No chat-attributed orders yet. Revenue data will appear as orders are placed through the chatbot.', 'neoadaptive-ai-support' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
	</div>
</div>
<?php endif; ?>

<!-- Quick Actions -->
<div class="ecomai-quick-actions-row">
	<div class="ecomai-quick-card">
		<div class="ecomai-quick-card-icon">
			<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
		</div>
		<h3><?php esc_html_e( 'Test Chatbot', 'neoadaptive-ai-support' ); ?></h3>
		<p><?php esc_html_e( 'Preview the chatbot in a modal window.', 'neoadaptive-ai-support' ); ?></p>
		<button class="ecomai-btn ecomai-btn-primary" id="ecomai-preview-btn"><?php esc_html_e( 'Open Preview', 'neoadaptive-ai-support' ); ?></button>
	</div>
	<div class="ecomai-quick-card">
		<div class="ecomai-quick-card-icon">
			<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline><line x1="16" y1="13" x2="8" y2="13"></line><line x1="16" y1="17" x2="8" y2="17"></line><polyline points="10 9 9 9 8 9"></polyline></svg>
		</div>
		<h3><?php esc_html_e( 'View Conversations', 'neoadaptive-ai-support' ); ?></h3>
		<p><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d active conversations today.', 'neoadaptive-ai-support' ), $stats['active_today'] ) ); ?></p>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-conversations' ) ); ?>" class="ecomai-btn ecomai-btn-secondary"><?php esc_html_e( 'View Logs', 'neoadaptive-ai-support' ); ?></a>
	</div>
	<div class="ecomai-quick-card">
		<div class="ecomai-quick-card-icon">
			<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"></polyline><path d="M3.51 15a9 9 0 1 0 .49-3.51"></path></svg>
		</div>
		<h3><?php esc_html_e( 'Clear Cache', 'neoadaptive-ai-support' ); ?></h3>
		<p><?php esc_html_e( 'Force refresh product & knowledge cache.', 'neoadaptive-ai-support' ); ?></p>
		<button class="ecomai-btn ecomai-btn-secondary" id="ecomai-clear-cache-btn2"><?php esc_html_e( 'Clear Now', 'neoadaptive-ai-support' ); ?></button>
	</div>
</div>

</section>

<?php $ecomai_dash_section_open( 'performance-charts' ); ?>

<!-- Two-column middle section -->
<?php
	// Trend chart in its own full-width row: server-side initial render, then
	// rebuildTrendChart() on a period change. Labels sit in their own row below
	// the bars (.ecomai-bar-chart-wrap).
	$week_total_conv = 0;
	$week_total_esc  = 0;
	if ( ! empty( $stats['daily_trend'] ) ) {
		foreach ( $stats['daily_trend'] as $d ) {
			$week_total_conv += (int) $d['conversations'];
			$week_total_esc  += (int) $d['escalations'];
		}
	}
	$week_esc_rate = $week_total_conv > 0 ? round( ( $week_total_esc / $week_total_conv ) * 100, 1 ) : 0;
	// Compute max for bar scaling (consider both conversations & escalations)
	$esc_vals  = ! empty( $stats['daily_trend'] ) ? array_column( $stats['daily_trend'], 'escalations' ) : array();
	$bar_max   = max( 1, max( empty( $trend_vals ) ? array( 0 ) : $trend_vals ), max( empty( $esc_vals ) ? array( 0 ) : $esc_vals ) );
	$trend_count = count( $stats['daily_trend'] ?? array() );
	$trend_compact = $trend_count > 30;
	$trend_show_every = $trend_count > 30 ? 2 : 1;
?>

<div class="ecomai-dash-grid ecomai-dash-grid--full">
	<div class="ecomai-card">
		<div class="ecomai-card-header">
			<h2 id="trend-card-title"><?php esc_html_e( '30-Day Trend', 'neoadaptive-ai-support' ); ?></h2>
		</div>
		<div class="ecomai-card-body ecomai-chart-container">
			<!-- Summary row -->
			<div class="ecomai-trend-summary">
				<div class="ecomai-trend-total">
					<div class="ecomai-trend-total-value conv" id="trend-total-conv"><?php echo esc_html( number_format_i18n( (int) $week_total_conv ) ); ?></div>
					<div class="ecomai-trend-total-label"><?php esc_html_e( 'Conversations', 'neoadaptive-ai-support' ); ?></div>
				</div>
				<div class="ecomai-trend-divider"></div>
				<div class="ecomai-trend-total">
					<div class="ecomai-trend-total-value esc" id="trend-total-esc"><?php echo esc_html( number_format_i18n( (int) $week_total_esc ) ); ?></div>
					<div class="ecomai-trend-total-label"><?php esc_html_e( 'Escalations', 'neoadaptive-ai-support' ); ?></div>
				</div>
				<div class="ecomai-trend-divider"></div>
				<div class="ecomai-trend-total">
					<div class="ecomai-trend-total-value rate" id="trend-esc-rate"><?php echo esc_html( $week_esc_rate ); ?>%</div>
					<div class="ecomai-trend-total-label"><?php esc_html_e( 'Esc. Rate', 'neoadaptive-ai-support' ); ?></div>
				</div>
			</div>

			<!-- Bar chart + label-row siblings -->
			<div class="ecomai-bar-chart-wrap">
				<div class="ecomai-bar-chart">
					<?php $_today = current_time( 'Y-m-d' ); foreach ( $stats['daily_trend'] as $day => $data ) :
						$conv_pct = $bar_max > 0 ? round( ( $data['conversations'] / $bar_max ) * 100 ) : 0;
						$esc_pct  = $bar_max > 0 ? round( ( $data['escalations'] / $bar_max ) * 100 ) : 0;
					?>
					<div class="ecomai-bar-group">
						<div class="ecomai-bar-col">
							<?php if ( $data['escalations'] > 0 ) : ?>
								<span class="ecomai-bar-value esc"><?php echo (int) $data['escalations']; ?></span>
								<div class="ecomai-bar ecomai-bar-esc" style="height: <?php echo esc_attr( max( 4, $esc_pct ) ); ?>%;" title="<?php echo esc_attr( $data['escalations'] . ' escalations on ' . $day ); ?>"></div>
							<?php endif; ?>
							<span class="ecomai-bar-value conv"><?php echo (int) $data['conversations'] > 0 ? (int) $data['conversations'] : ''; ?></span>
							<div class="ecomai-bar ecomai-bar-conv" style="height: <?php echo esc_attr( max( 4, $conv_pct ) ); ?>%;" title="<?php echo esc_attr( $data['conversations'] . ' conversations on ' . $day ); ?>"></div>
						</div>
					</div>
					<?php endforeach; ?>
				</div>
				<div class="ecomai-bar-label-row">
					<?php
					$_i = 0;
					foreach ( $stats['daily_trend'] as $day => $data ) :
						$is_today = ( $day === $_today );
						$dt = strtotime( $day );
						if ( $trend_count <= 7 ) {
							$inner_label = gmdate( 'D', $dt );
						} elseif ( $_i % $trend_show_every === 0 || $is_today ) {
							if ( $trend_compact ) {
								$dpart = (int) gmdate( 'j', $dt );
								$inner_label = (string) $dpart;
								if ( 1 === $dpart ) {
									$inner_label .= '<sub class="ecomai-bar-label-month">' . esc_html( gmdate( 'M', $dt ) ) . '</sub>';
								}
							} else {
								$inner_label = esc_html( substr( $day, 8 ) . '/' . substr( $day, 5, 2 ) );
							}
						} else {
							$inner_label = '';
						}
						?>
						<span class="ecomai-bar-label"<?php echo $is_today ? ' style="font-weight:700;color:var(--ecomai-primary);"' : ''; ?>><?php echo wp_kses( $inner_label, array( 'sub' => array( 'class' => true ) ) ); ?></span>
					<?php $_i++; endforeach; ?>
				</div>
			</div>
			<div class="ecomai-chart-legend">
				<span><span class="ecomai-chart-legend-dot" style="background:var(--ecomai-chart-trend-positive, #6366f1);opacity:.75;"></span><?php esc_html_e( 'Conversations', 'neoadaptive-ai-support' ); ?></span>
				<span><span class="ecomai-chart-legend-dot" style="background:var(--ecomai-chart-trend-escalation, #f43f5e);opacity:.75;"></span><?php esc_html_e( 'Escalations', 'neoadaptive-ai-support' ); ?></span>
			</div>
		</div>
	</div>
</div>

<div class="ecomai-dash-grid ecomai-dash-grid--full">
	<div class="ecomai-card">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Chat Activity Heatmap', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="heatmap-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
			<span style="font-size:11px;color:var(--ecomai-gray-400);"><?php esc_html_e( 'When customers chat most', 'neoadaptive-ai-support' ); ?></span>
		</div>
		<div class="ecomai-card-body" id="dash-heatmap-body">
			<?php
			$hourly_data       = ! empty( $stats['hourly_heatmap'] ) ? $stats['hourly_heatmap'] : array();
			$heatmap_col_lbls  = ! empty( $stats['heatmap_col_labels'] ) ? $stats['heatmap_col_labels'] : array();
			if ( ! empty( $hourly_data ) ) :
				$hm_grid = array();
				$hm_max  = 1;
				foreach ( $hourly_data as $item ) {
					$key = $item['hour'] . '-' . $item['day'];
					$cnt = (int) $item['count'];
					$hm_grid[ $key ] = $cnt;
					$hm_max = max( $hm_max, $cnt );
				}
				$hm_start = 6;
				$hm_end   = 23;

				// Find peak hour and busiest column.
				$peak_hour = 0;
				$peak_col  = 0;
				$peak_val  = 0;
				foreach ( $hourly_data as $item ) {
					if ( (int) $item['count'] > $peak_val ) {
						$peak_val  = (int) $item['count'];
						$peak_hour = (int) $item['hour'];
						$peak_col  = (int) $item['day'];
					}
				}
				$total_chats = 0;
				foreach ( $hourly_data as $item ) {
					$total_chats += (int) $item['count'];
				}
				$peak_label = isset( $heatmap_col_lbls[ $peak_col ]['full'] ) ? $heatmap_col_lbls[ $peak_col ]['full'] : '—';
				$col_count  = count( $heatmap_col_lbls );
				$show_every = $col_count > 60 ? 7 : ( $col_count > 30 ? 3 : 1 );
				$today_iso  = current_time( 'Y-m-d' );
			?>
				<!-- Summary -->
				<div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;padding:10px 14px;background:var(--ecomai-gray-50);border-radius:8px;">
					<div style="text-align:center;flex:1;">
						<div style="font-size:18px;font-weight:700;color:var(--ecomai-primary);line-height:1;" id="hm-total-chats"><?php echo esc_html( number_format_i18n( (int) $total_chats ) ); ?></div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Total Chats', 'neoadaptive-ai-support' ); ?></div>
					</div>
					<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>
					<div style="text-align:center;flex:1;">
						<div style="font-size:18px;font-weight:700;color:var(--ecomai-warning,#f59e0b);line-height:1;" id="hm-peak-time"><?php echo esc_html( sprintf( '%02d:00', $peak_hour ) ); ?></div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Peak Hour', 'neoadaptive-ai-support' ); ?></div>
					</div>
					<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>
					<div style="text-align:center;flex:1;">
						<div style="font-size:18px;font-weight:700;color:var(--ecomai-success);line-height:1;" id="hm-peak-day"><?php echo esc_html( $peak_label ); ?></div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Busiest Day', 'neoadaptive-ai-support' ); ?></div>
					</div>
				</div>

				<!-- Heatmap grid (wrap pattern: two flex rows with matching gutter spacer) -->
				<div id="dash-heatmap-grid">
					<div class="ecomai-dash-heatmap-wrap">
						<!-- Row 1: hour labels + heatmap cells -->
						<div class="ecomai-dash-heatmap-row">
							<div class="ecomai-dash-heatmap-labels">
								<?php for ( $h = $hm_start; $h <= $hm_end; $h++ ) : ?>
									<span><?php echo esc_html( str_pad( $h, 2, '0', STR_PAD_LEFT ) ); ?></span>
								<?php endfor; ?>
							</div>
							<div class="ecomai-dash-heatmap">
								<?php foreach ( $heatmap_col_lbls as $d => $lbl ) :
									$is_today_col = ( isset( $lbl['date'] ) && $lbl['date'] === $today_iso );
									$col_cls = 'ecomai-dash-heatmap-col' . ( $is_today_col ? ' ecomai-dash-heatmap-col--today' : '' );
								?>
									<div class="<?php echo esc_attr( $col_cls ); ?>">
										<?php for ( $hr = $hm_start; $hr <= $hm_end; $hr++ ) :
											$cnt = $hm_grid[ $hr . '-' . $d ] ?? 0;
											$lvl = 0;
											if ( $cnt > 0 ) {
												$pct = $cnt / $hm_max;
												if ( $pct <= 0.2 )      $lvl = 1;
												elseif ( $pct <= 0.4 )  $lvl = 2;
												elseif ( $pct <= 0.6 )  $lvl = 3;
												elseif ( $pct <= 0.8 )  $lvl = 4;
												else                    $lvl = 5;
											}
										?>
											<div class="ecomai-dash-heatmap-cell h<?php echo esc_attr( $lvl ); ?>" title="<?php echo esc_attr( ( $lbl['full'] ?? '' ) . ' ' . str_pad( $hr, 2, '0', STR_PAD_LEFT ) . ':00 — ' . $cnt . ' chats' ); ?>"></div>
										<?php endfor; ?>
									</div>
								<?php endforeach; ?>
							</div>
						</div>
						<!-- Row 2: matching gutter spacer + day labels (mirrors row 1 layout) -->
						<div class="ecomai-dash-heatmap-row">
							<div class="ecomai-dash-heatmap-labels-spacer" aria-hidden="true"></div>
							<div class="ecomai-dash-heatmap-day-labels">
								<?php foreach ( $heatmap_col_lbls as $idx => $lbl ) :
									$short  = $lbl['short'] ?? '';
									$month  = $lbl['month'] ?? '';
									$is_today_col = ( ( $lbl['date'] ?? '' ) === $today_iso );
									$always = ( 0 === $idx ) || ( $idx === ( $col_count - 1 ) ) || $is_today_col || ( '1' === (string) $short );
									$visible = $always || ( $idx % $show_every === 0 );
									$inner = $visible ? esc_html( $short ) : '';
									if ( $visible && '1' === (string) $short && $month ) {
										$inner = esc_html( $short ) . '<sub>' . esc_html( $month ) . '</sub>';
									}
								?>
									<span<?php echo $is_today_col ? ' style="font-weight:700;color:var(--ecomai-primary);"' : ''; ?>><?php echo wp_kses( $inner, array( 'sub' => array() ) ); ?></span>
								<?php endforeach; ?>
							</div>
						</div>
					</div>
				</div>

				<!-- Legend -->
				<div class="ecomai-dash-heatmap-legend">
					<span><?php esc_html_e( 'Less', 'neoadaptive-ai-support' ); ?></span>
					<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-gray-100);"></div>
					<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-1, #c7d2fe);"></div>
					<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-2, #a5b4fc);"></div>
					<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-3, #818cf8);"></div>
					<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-4, #6366f1);"></div>
					<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-5, #4f46e5);"></div>
					<span><?php esc_html_e( 'More', 'neoadaptive-ai-support' ); ?></span>
				</div>
			<?php else : ?>
				<p id="dash-heatmap-empty" style="color:var(--ecomai-gray-400);text-align:center;padding:24px 0;">
					<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:block;margin:0 auto 8px;opacity:0.4;"><circle cx="12" cy="12" r="10"></circle><polyline points="12 6 12 12 16 14"></polyline></svg>
					<?php esc_html_e( 'No chat activity data yet. The heatmap will populate as customers interact with the chatbot.', 'neoadaptive-ai-support' ); ?>
				</p>
			<?php endif; ?>
		</div>
	</div>
</div>

</section>

<?php $ecomai_dash_section_open( 'customer-voice' ); ?>

<div class="ecomai-dash-grid">

	<!-- Satisfaction Rating Overview (visual order: 2) -->
	<div class="ecomai-card" style="order:2;">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Satisfaction Ratings', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="sat-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
		</div>
		<div class="ecomai-card-body" id="sat-card-body">
			<?php $has_ratings = $stats['total_ratings'] > 0; ?>
			<div id="sat-data" style="<?php echo $has_ratings ? '' : 'display:none;'; ?>">
				<div style="display:flex;align-items:center;gap:16px;margin-bottom:8px;">
					<div class="ecomai-sat-big" id="sat-avg"><?php echo esc_html( $stats['avg_satisfaction'] ); ?></div>
					<div>
						<div class="ecomai-sat-stars" id="sat-stars">
							<?php for ( $i = 1; $i <= 5; $i++ ) : ?>
								<span class="ecomai-star <?php echo $i <= round( $stats['avg_satisfaction'] ) ? '' : 'empty'; ?>">&#9733;</span>
							<?php endfor; ?>
						</div>
						<div class="ecomai-sat-count" id="sat-count"><?php echo esc_html( sprintf( /* translators: %d: number */ __( 'Based on %d ratings', 'neoadaptive-ai-support' ), $stats['total_ratings'] ) ); ?></div>
					</div>
				</div>
				<div class="ecomai-rating-bars" id="sat-bars">
					<?php for ( $i = 5; $i >= 1; $i-- ) :
						$count = $stats['rating_distribution'][ $i ] ?? 0;
						$pct   = $stats['total_ratings'] > 0 ? round( ( $count / $stats['total_ratings'] ) * 100 ) : 0;
					?>
					<div class="ecomai-rating-bar-row" data-rating="<?php echo esc_attr( $i ); ?>">
						<span class="ecomai-rating-bar-label"><?php echo esc_html( $i ); ?></span>
						<span class="ecomai-star" style="color:#fbbf24;font-size:12px;">&#9733;</span>
						<div class="ecomai-rating-bar-track">
							<div class="ecomai-rating-bar-fill" style="width: <?php echo esc_attr( $pct ); ?>%;"></div>
						</div>
						<span class="ecomai-rating-bar-count"><?php echo esc_html( $count ); ?></span>
					</div>
					<?php endfor; ?>
				</div>
			</div>
			<p id="sat-empty" style="color:var(--ecomai-gray-400);text-align:center;padding:24px 0;<?php echo $has_ratings ? 'display:none;' : ''; ?>"><?php esc_html_e( 'No ratings yet. Ratings appear after conversations are closed.', 'neoadaptive-ai-support' ); ?></p>
		</div>
	</div>


	<!-- Top Escalation Keywords (visual order: 6) -->
	<div class="ecomai-card" style="order:6;">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Top Escalation Triggers', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="esctrig-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
		</div>
		<div class="ecomai-card-body">
			<?php if ( ! empty( $stats['escalation_keywords'] ) && array_sum( $stats['escalation_keywords'] ) > 0 ) : ?>
				<ul class="ecomai-kw-list">
					<?php foreach ( $stats['escalation_keywords'] as $kw => $count ) :
						if ( 0 === $count ) continue;
					?>
					<li>
						<span class="ecomai-kw-text"><?php echo esc_html( $kw ); ?></span>
						<span class="ecomai-kw-count"><?php echo esc_html( $count ); ?></span>
					</li>
					<?php endforeach; ?>
				</ul>
			<?php else : ?>
				<p style="color:var(--ecomai-gray-400);text-align:center;padding:24px 0;"><?php esc_html_e( 'No escalation keyword data yet.', 'neoadaptive-ai-support' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

	<!-- Conversation Topics -->
	<?php
		$tag_dist    = ! empty( $stats['tag_distribution'] ) ? $stats['tag_distribution'] : array();
		$tagged_cnt  = (int) ( $stats['tagged_count'] ?? 0 );
		$untagged_cnt = (int) ( $stats['untagged_count'] ?? 0 );
		$tag_total   = $tagged_cnt + $untagged_cnt;
		$tag_colors  = array(
			'billing'      => '#6366f1',
			'shipping'     => '#2563eb',
			'product_qa'   => '#059669',
			'returns'      => '#dc2626',
			'technical'    => '#a16207',
			'order_status' => '#7c3aed',
			'after_sale'   => '#0891b2',
			'general'      => '#6b7280',
		);
		$tag_icons = array(
			'billing'      => '💳',
			'shipping'     => '📦',
			'product_qa'   => '❓',
			'returns'      => '↩️',
			'technical'    => '🔧',
			'order_status' => '📋',
			'after_sale'   => '🛠️',
			'general'      => '💬',
		);
		$tag_labels = array(
			'billing'      => __( 'Billing', 'neoadaptive-ai-support' ),
			'shipping'     => __( 'Shipping', 'neoadaptive-ai-support' ),
			'product_qa'   => __( 'Product Q&A', 'neoadaptive-ai-support' ),
			'returns'      => __( 'Returns', 'neoadaptive-ai-support' ),
			'technical'    => __( 'Technical', 'neoadaptive-ai-support' ),
			'order_status' => __( 'Order Status', 'neoadaptive-ai-support' ),
			'after_sale'   => __( 'After Sale', 'neoadaptive-ai-support' ),
			'general'      => __( 'General', 'neoadaptive-ai-support' ),
		);
	?>
	<div class="ecomai-card" style="order:3;"><!-- Conversation Topics (visual order: 3) -->
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Conversation Topics', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="topics-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-conversations' ) ); ?>" class="ecomai-link"><?php esc_html_e( 'View all', 'neoadaptive-ai-support' ); ?> &rarr;</a>
		</div>
		<div class="ecomai-card-body" id="tag-dist-body">
			<?php if ( ! empty( $tag_dist ) ) : ?>
				<!-- Coverage stat -->
				<div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;padding:10px 14px;background:var(--ecomai-gray-50);border-radius:8px;">
					<div style="text-align:center;flex:1;">
						<div style="font-size:20px;font-weight:700;color:var(--ecomai-primary);line-height:1;" id="tag-tagged-count"><?php echo esc_html( $tagged_cnt ); ?></div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Tagged', 'neoadaptive-ai-support' ); ?></div>
					</div>
					<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>
					<div style="text-align:center;flex:1;">
						<div style="font-size:20px;font-weight:700;color:var(--ecomai-gray-400);line-height:1;" id="tag-untagged-count"><?php echo esc_html( $untagged_cnt ); ?></div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Untagged', 'neoadaptive-ai-support' ); ?></div>
					</div>
					<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>
					<div style="text-align:center;flex:1;">
						<div style="font-size:20px;font-weight:700;color:var(--ecomai-success);line-height:1;" id="tag-coverage-pct"><?php echo $tag_total > 0 ? esc_html( round( ( $tagged_cnt / $tag_total ) * 100 ) ) : 0; ?>%</div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Coverage', 'neoadaptive-ai-support' ); ?></div>
					</div>
				</div>

				<!-- Tag bars -->
				<div class="ecomai-tag-bars" id="tag-dist-bars">
					<?php
					$tag_max = max( 1, ! empty( $tag_dist ) ? max( $tag_dist ) : 1 );
					foreach ( $tag_dist as $tag_key => $tag_count ) :
						$pct    = round( ( $tag_count / $tag_max ) * 100 );
						$color  = $tag_colors[ $tag_key ] ?? '#6b7280';
						$icon   = $tag_icons[ $tag_key ] ?? '🏷️';
						$label  = $tag_labels[ $tag_key ] ?? ucfirst( str_replace( '_', ' ', $tag_key ) );
					?>
					<div class="ecomai-tag-bar-row">
						<span class="ecomai-tag-bar-icon"><?php echo esc_html( $icon ); ?></span>
						<span class="ecomai-tag-bar-label"><?php echo esc_html( $label ); ?></span>
						<div class="ecomai-tag-bar-track">
							<div class="ecomai-tag-bar-fill" style="width:<?php echo esc_attr( $pct ); ?>%;background:<?php echo esc_attr( $color ); ?>;"></div>
						</div>
						<span class="ecomai-tag-bar-count"><?php echo esc_html( $tag_count ); ?></span>
					</div>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<p id="tag-dist-empty" style="color:var(--ecomai-gray-400);text-align:center;padding:24px 0;"><?php esc_html_e( 'No tagged conversations yet. Tags are auto-assigned as customers chat.', 'neoadaptive-ai-support' ); ?></p>
			<?php endif; ?>
		</div>
	</div>

<?php // The Chat Activity Heatmap has its own full-width row above this grid. ?>

	<!-- Sentiment Distribution -->
	<?php
		$sentiment_dist = ! empty( $stats['sentiment_distribution'] ) ? $stats['sentiment_distribution'] : array( 'positive' => 0, 'neutral' => 0, 'negative' => 0, 'frustrated' => 0 );
		$sentiment_total = array_sum( $sentiment_dist );
		$sentiment_meta = ECOMAI_Conversation::get_sentiment_labels();
	?>
	<div class="ecomai-card" style="order:5;"><!-- Sentiment Distribution (visual order: 5) -->
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Sentiment Distribution', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="sentiment-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-conversations' ) ); ?>" class="ecomai-link"><?php esc_html_e( 'View all', 'neoadaptive-ai-support' ); ?> &rarr;</a>
		</div>
		<div class="ecomai-card-body" id="sentiment-dist-body">
			<?php if ( $sentiment_total > 0 ) : ?>
				<!-- Summary stat -->
				<div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;padding:10px 14px;background:var(--ecomai-gray-50);border-radius:8px;">
					<div style="text-align:center;flex:1;">
						<div style="font-size:20px;font-weight:700;color:var(--ecomai-primary);line-height:1;" id="sentiment-total-count"><?php echo esc_html( $sentiment_total ); ?></div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Analyzed', 'neoadaptive-ai-support' ); ?></div>
					</div>
					<?php
					// Find dominant sentiment.
					$dominant_key = 'neutral';
					$dominant_val = 0;
					foreach ( $sentiment_dist as $sk => $sv ) {
						if ( $sv > $dominant_val ) {
							$dominant_val = $sv;
							$dominant_key = $sk;
						}
					}
					$dominant_pct = $sentiment_total > 0 ? round( ( $dominant_val / $sentiment_total ) * 100 ) : 0;
					$dominant_info = $sentiment_meta[ $dominant_key ];
					?>
					<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>
					<div style="text-align:center;flex:1;">
						<div style="font-size:20px;font-weight:700;color:<?php echo esc_attr( $dominant_info['color'] ); ?>;line-height:1;" id="sentiment-dominant-icon"><?php echo esc_html( $dominant_info['icon'] ); ?></div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;" id="sentiment-dominant-label"><?php echo esc_html( $dominant_info['label'] ); ?></div>
					</div>
					<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>
					<div style="text-align:center;flex:1;">
						<div style="font-size:20px;font-weight:700;color:var(--ecomai-success);line-height:1;" id="sentiment-positive-pct"><?php echo esc_html( $sentiment_total > 0 ? round( ( $sentiment_dist['positive'] / $sentiment_total ) * 100 ) : 0 ); ?>%</div>
						<div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;"><?php esc_html_e( 'Positive', 'neoadaptive-ai-support' ); ?></div>
					</div>
				</div>
				<!-- Sentiment bars -->
				<div class="ecomai-sentiment-bars" id="sentiment-dist-bars">
					<?php foreach ( $sentiment_meta as $skey => $smeta ) :
						$scount = isset( $sentiment_dist[ $skey ] ) ? (int) $sentiment_dist[ $skey ] : 0;
						$spct = $sentiment_total > 0 ? round( ( $scount / $sentiment_total ) * 100 ) : 0;
					?>
					<div class="ecomai-tag-bar-row">
						<span class="ecomai-tag-bar-icon"><?php echo esc_html( $smeta['icon'] ); ?></span>
						<span class="ecomai-tag-bar-label"><?php echo esc_html( $smeta['label'] ); ?></span>
						<div class="ecomai-tag-bar-track">
							<div class="ecomai-tag-bar-fill" style="width:<?php echo esc_attr( $spct ); ?>%;background:<?php echo esc_attr( $smeta['color'] ); ?>;"></div>
						</div>
						<span class="ecomai-tag-bar-count"><?php echo esc_html( $scount ); ?> (<?php echo esc_html( $spct ); ?>%)</span>
					</div>
					<?php endforeach; ?>
				</div>
			<?php else : ?>
				<p id="sentiment-dist-empty" style="color:var(--ecomai-gray-400);text-align:center;padding:24px 0;">
					<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:block;margin:0 auto 8px;opacity:0.4;"><circle cx="12" cy="12" r="10"></circle><path d="M8 15h8"></path><circle cx="9" cy="9" r="1"></circle><circle cx="15" cy="9" r="1"></circle></svg>
					<?php esc_html_e( 'No sentiment data yet. Sentiment is auto-classified as customers chat.', 'neoadaptive-ai-support' ); ?>
				</p>
			<?php endif; ?>
		</div>
	</div>

<!-- Conversation Insights (visual order: 4 inside grid) -->
<?php
	$ci = ! empty( $stats['conversation_insights'] ) ? $stats['conversation_insights'] : array();
	$ci_insights = ! empty( $ci['insights'] ) ? $ci['insights'] : array();
	$ci_matrix   = ! empty( $ci['tag_sentiment_matrix'] ) ? $ci['tag_sentiment_matrix'] : array();

	$ci_tag_labels = array(
		'billing'      => __( 'Billing', 'neoadaptive-ai-support' ),
		'shipping'     => __( 'Shipping', 'neoadaptive-ai-support' ),
		'product_qa'   => __( 'Product Q&A', 'neoadaptive-ai-support' ),
		'returns'      => __( 'Returns', 'neoadaptive-ai-support' ),
		'technical'    => __( 'Technical', 'neoadaptive-ai-support' ),
		'order_status' => __( 'Order Status', 'neoadaptive-ai-support' ),
		'after_sale'   => __( 'After Sale', 'neoadaptive-ai-support' ),
		'general'      => __( 'General', 'neoadaptive-ai-support' ),
	);
	$ci_sent_meta = ECOMAI_Conversation::get_sentiment_labels();
?>
<div class="ecomai-card" style="order:4;">
	<div class="ecomai-card-header">
		<h2><?php esc_html_e( 'Conversation Insights', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="insights-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
		<span style="font-size:11px;color:var(--ecomai-gray-400);"><?php esc_html_e( 'AI-generated trends from your data', 'neoadaptive-ai-support' ); ?></span>
	</div>
	<div class="ecomai-card-body" id="insights-card-body">
		<?php if ( ! empty( $ci_insights ) ) : ?>
			<div class="ecomai-insights-list" id="insights-list">
				<?php foreach ( $ci_insights as $insight ) :
					$type_class = 'ecomai-insight-' . esc_attr( $insight['type'] );
					$filter_url = ! empty( $insight['filter_url'] ) ? $insight['filter_url'] : '';
					$has_link   = '' !== $filter_url;
					$item_cls   = 'ecomai-insight-item ' . $type_class . ( $has_link ? ' ecomai-insight-item--linked' : '' );
				?>
				<div class="<?php echo esc_attr( $item_cls ); ?>"<?php echo $has_link ? ' data-filter-url="' . esc_attr( $filter_url ) . '" tabindex="0" role="link"' : ''; ?>>
					<span class="ecomai-insight-icon"><?php echo esc_html( $insight['icon'] ); ?></span>
					<span class="ecomai-insight-text"><?php echo esc_html( $insight['text'] ); ?></span>
					<button type="button" class="ecomai-insight-close" aria-label="<?php esc_attr_e( 'Dismiss this insight', 'neoadaptive-ai-support' ); ?>" title="<?php esc_attr_e( 'Dismiss (will reappear on refresh)', 'neoadaptive-ai-support' ); ?>">×</button>
				</div>
				<?php endforeach; ?>
			</div>
		<?php else : ?>
			<div class="ecomai-insights-empty" id="insights-empty">
				<svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:block;margin:0 auto 8px;opacity:0.4;"><path d="M12 2a7 7 0 0 1 7 7c0 2.38-1.19 4.47-3 5.74V17a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1v-2.26C6.19 13.47 5 11.38 5 9a7 7 0 0 1 7-7z"></path><line x1="9" y1="21" x2="15" y2="21"></line><line x1="10" y1="24" x2="14" y2="24"></line></svg>
				<p><?php esc_html_e( 'Not enough data for insights yet. Insights will appear as conversations accumulate tags and sentiment data.', 'neoadaptive-ai-support' ); ?></p>
			</div>
		<?php endif; ?>

		<?php if ( ! empty( $ci_matrix ) ) : ?>
			<!-- Tag × Sentiment correlation matrix -->
			<div style="margin-top:20px;">
				<h4 style="font-size:13px;font-weight:600;color:var(--ecomai-gray-700);margin:0 0 12px;"><?php esc_html_e( 'Topic × Sentiment Matrix', 'neoadaptive-ai-support' ); ?></h4>
				<div class="ecomai-matrix-wrap" id="insights-matrix">
					<table class="ecomai-matrix-table" data-ecomai-fit="off">
						<thead>
							<tr>
								<th><?php esc_html_e( 'Topic', 'neoadaptive-ai-support' ); ?></th>
								<?php foreach ( $ci_sent_meta as $sk => $sm ) : ?>
									<th style="text-align:center;"><?php echo esc_html( $sm['label'] ); ?></th>
								<?php endforeach; ?>
								<th style="text-align:center;"><?php esc_html_e( 'Total', 'neoadaptive-ai-support' ); ?></th>
								<th style="text-align:center;"><?php esc_html_e( 'Health', 'neoadaptive-ai-support' ); ?></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $ci_matrix as $tag_key => $sent_data ) :
								$tag_label = isset( $ci_tag_labels[ $tag_key ] ) ? $ci_tag_labels[ $tag_key ] : ucwords( str_replace( '_', ' ', $tag_key ) );
								$total = $sent_data['total'];
								$neg_pct = $total > 0 ? round( ( ( $sent_data['negative'] + $sent_data['frustrated'] ) / $total ) * 100 ) : 0;
								$pos_pct = $total > 0 ? round( ( $sent_data['positive'] / $total ) * 100 ) : 0;
								// Health score: green if mostly positive, red if mostly neg/frustrated.
								if ( $neg_pct >= 50 ) {
									$health_color = 'var(--ecomai-danger)';
									$health_icon  = '🔴';
								} elseif ( $neg_pct >= 25 ) {
									$health_color = 'var(--ecomai-warning)';
									$health_icon  = '🟡';
								} else {
									$health_color = 'var(--ecomai-success)';
									$health_icon  = '🟢';
								}
							?>
							<tr>
								<td><strong><?php echo esc_html( $tag_label ); ?></strong></td>
								<?php foreach ( $ci_sent_meta as $sk => $sm ) :
									$cnt = isset( $sent_data[ $sk ] ) ? (int) $sent_data[ $sk ] : 0;
									$cell_pct = $total > 0 ? round( ( $cnt / $total ) * 100 ) : 0;
								?>
									<td style="text-align:center;">
										<?php if ( $cnt > 0 ) : ?>
											<span class="ecomai-matrix-cell" style="background:<?php echo esc_attr( $sm['color'] ); ?>20;color:<?php echo esc_attr( $sm['color'] ); ?>;"><?php echo esc_html( $cnt ); ?></span>
										<?php else : ?>
											<span style="color:var(--ecomai-gray-300);">—</span>
										<?php endif; ?>
									</td>
								<?php endforeach; ?>
								<td style="text-align:center;font-weight:600;"><?php echo esc_html( $total ); ?></td>
								<td style="text-align:center;"><?php echo esc_html( $health_icon ); ?></td>
							</tr>
							<?php endforeach; ?>
						</tbody>
					</table>
				</div>
			</div>
		<?php endif; ?>
	</div>
</div>

</div><!-- /ecomai-dash-grid -->

</section>

<?php
/**
 * Report sections added through a filter (each section's tab comes from ecomai_dashboard_tab_of).
 *
 * @param array    $stats       Figures of the period (see ecomai_dashboard_extended_stats).
 * @param callable $open        Prints a section's opening tag and header: $open( $key ).
 * @param callable $has_content Whether a section is drawn: $has_content( $key ). Always true here.
 */
do_action( 'ecomai_dashboard_sections', $stats, $ecomai_dash_section_open, '__return_true' );
?>

<?php $ecomai_dash_section_open( 'team' ); ?>

<div class="ecomai-dash-team-grid">

	<div class="ecomai-card">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Agent Performance', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="agent-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
			<?php
			/**
			 * Links at the right of the Team card's header.
			 */
			do_action( 'ecomai_dashboard_team_links' );
			?>
		</div>
		<div class="ecomai-card-body">
			<div class="ecomai-agent-perf-grid">
				<?php
				/**
				 * Figures added at the start of the Team card.
				 *
				 * @param array $stats Figures of the period.
				 */
				do_action( 'ecomai_dashboard_team_figures', $stats );
				?>
				<div class="ecomai-agent-perf-item">
					<div class="ecomai-agent-perf-val" id="stat-agent-sessions"><?php echo esc_html( $stats['agent_sessions_period'] ); ?></div>
					<div class="ecomai-agent-perf-label" id="stat-takeovers-label"><?php esc_html_e( 'Takeovers (30 Days)', 'neoadaptive-ai-support' ); ?></div>
				</div>
				<div class="ecomai-agent-perf-item">
					<div class="ecomai-agent-perf-val" id="stat-avg-messages"><?php echo esc_html( number_format( $stats['avg_messages'], 1 ) ); ?></div>
					<div class="ecomai-agent-perf-label"><?php esc_html_e( 'Avg Msgs / Session', 'neoadaptive-ai-support' ); ?></div>
				</div>
				<div class="ecomai-agent-perf-item">
					<?php
					$rt = (int) ( $stats['avg_response_time'] ?? 0 );
					if ( $rt > 0 ) {
						if ( $rt < 60 ) {
							$rt_display = $rt . 's';
						} elseif ( $rt < 3600 ) {
							$rt_display = floor( $rt / 60 ) . 'm ' . ( $rt % 60 ) . 's';
						} else {
							$rt_display = floor( $rt / 3600 ) . 'h ' . floor( ( $rt % 3600 ) / 60 ) . 'm';
						}
						$rt_color = $rt < 120 ? 'var(--ecomai-success)' : ( $rt < 300 ? 'var(--ecomai-warning)' : 'var(--ecomai-danger)' );
					} else {
						$rt_display = '—';
						$rt_color   = 'var(--ecomai-gray-400)';
					}
					?>
					<div class="ecomai-agent-perf-val" id="stat-avg-response-time" style="color:<?php echo esc_attr( $rt_color ); ?>;"><?php echo esc_html( $rt_display ); ?></div>
					<div class="ecomai-agent-perf-label"><?php esc_html_e( 'Avg Response Time', 'neoadaptive-ai-support' ); ?></div>
				</div>
			</div>

			<?php
			/**
			 * Content added under the Team card's figures.
			 *
			 * @param array $stats Figures of the period.
			 */
			do_action( 'ecomai_dashboard_team_after', $stats );
			?>
		</div>
	</div>

	<div class="ecomai-card">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Active Conversations', 'neoadaptive-ai-support' ); ?></h2>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-conversations' ) ); ?>" class="ecomai-link"><?php esc_html_e( 'View All', 'neoadaptive-ai-support' ); ?> &rarr;</a>
		</div>
		<div class="ecomai-card-body" style="padding:0;">
			<?php if ( empty( $ecomai_dash_active_convs ) ) : ?>
				<div class="ecomai-active-convs-empty">
					<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path></svg>
					<?php esc_html_e( 'No conversations are currently active.', 'neoadaptive-ai-support' ); ?>
				</div>
			<?php else : ?>
				<table class="ecomai-active-convs-table">
					<thead>
						<tr>
							<th><?php esc_html_e( 'Customer', 'neoadaptive-ai-support' ); ?></th>
							<th><?php esc_html_e( 'Status', 'neoadaptive-ai-support' ); ?></th>
							<th style="text-align:center;"><?php esc_html_e( 'Msgs', 'neoadaptive-ai-support' ); ?></th>
							<th><?php esc_html_e( 'Last Activity', 'neoadaptive-ai-support' ); ?></th>
						</tr>
					</thead>
					<tbody>
						<?php
						$convs_admin_url = admin_url( 'admin.php?page=ecomai-conversations' );
						foreach ( $ecomai_dash_active_convs as $_ac ) :
							$_name        = $_ac['user_name']  ? $_ac['user_name']  : ( $_ac['user_email'] ? $_ac['user_email'] : __( 'Anonymous', 'neoadaptive-ai-support' ) );
							$_status      = $_ac['status'];
							$_msg_count   = (int) $_ac['message_count'];
							$_session     = $_ac['session_id'];
							$_updated_raw = $_ac['updated_at'];
							$_relative    = $_updated_raw ? human_time_diff( ECOMAI_Conversation::site_time_to_unix( $_updated_raw ), time() ) : '—';
							$_drill_url   = add_query_arg( array( 'search' => $_session ), $convs_admin_url );

							switch ( $_status ) {
								case 'with_agent':
									$_badge_class = 'ecomai-badge-warning';
									$_badge_label = __( 'With Agent', 'neoadaptive-ai-support' );
									break;
								case 'escalated':
									$_badge_class = 'ecomai-badge-danger';
									$_badge_label = __( 'Escalated', 'neoadaptive-ai-support' );
									break;
								default:
									$_badge_class = 'ecomai-badge-success';
									$_badge_label = __( 'With AI', 'neoadaptive-ai-support' );
									break;
							}
						?>
							<tr style="cursor:pointer;" data-ecomai-href="<?php echo esc_url( $_drill_url ); ?>">
								<td><strong><?php echo esc_html( $_name ); ?></strong></td>
								<td><span class="ecomai-badge <?php echo esc_attr( $_badge_class ); ?>"><?php echo esc_html( $_badge_label ); ?></span></td>
								<td style="text-align:center;font-weight:600;"><?php echo esc_html( $_msg_count ); ?></td>
								<td><span class="ecomai-active-convs-relative"><?php echo esc_html( sprintf( /* translators: %s: text */ __( '%s ago', 'neoadaptive-ai-support' ), $_relative ) ); ?></span></td>
							</tr>
						<?php endforeach; ?>
					</tbody>
				</table>
			<?php endif; ?>
		</div>
	</div>

</div>

</section>

<?php $ecomai_dash_section_open( 'reference' ); ?>

<!-- Knowledge Base + Moderation Row (3:1 ratio) -->
<div class="ecomai-kb-mod-row">

	<!-- Knowledge Base Health -->
	<div class="ecomai-card">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Knowledge Base', 'neoadaptive-ai-support' ); ?></h2>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-knowledge-base' ) ); ?>" class="ecomai-link"><?php esc_html_e( 'Manage', 'neoadaptive-ai-support' ); ?> &rarr;</a>
		</div>
		<div class="ecomai-card-body">
			<div class="ecomai-kb-grid">
				<div class="ecomai-kb-item">
					<div class="ecomai-kb-icon ecomai-icon-purple">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>
					</div>
					<div>
						<div class="ecomai-kb-val" id="stat-kb-snippets"><?php echo esc_html( $stats['kb_snippets'] ); ?></div>
						<div class="ecomai-kb-label"><?php esc_html_e( 'Snippets', 'neoadaptive-ai-support' ); ?></div>
					</div>
				</div>
				<div class="ecomai-kb-item">
					<div class="ecomai-kb-icon ecomai-icon-teal">
						<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V9z"></path><polyline points="13 2 13 9 20 9"></polyline></svg>
					</div>
					<div>
						<div class="ecomai-kb-val" id="stat-kb-documents"><?php echo esc_html( $stats['kb_documents'] ); ?></div>
						<div class="ecomai-kb-label"><?php esc_html_e( 'Documents', 'neoadaptive-ai-support' ); ?></div>
					</div>
				</div>
				<?php
				/**
				 * More tiles of the Knowledge Base card.
				 *
				 * @param array $stats Figures of the dashboard.
				 */
				do_action( 'ecomai_dashboard_knowledge_tiles', $stats );
				?>
			</div>
			<?php if ( ! empty( $stats['kb_last_updated'] ) ) : ?>
				<p style="font-size:11px;color:var(--ecomai-gray-400);margin-top:10px;margin-bottom:0;">
					<?php echo esc_html( sprintf( /* translators: %s: text */ __( 'Last updated: %s', 'neoadaptive-ai-support' ), get_date_from_gmt( $stats['kb_last_updated'], 'd/m/Y H:i' ) ) ); ?>
				</p>
			<?php endif; ?>
		</div>
	</div>

	<!-- Blocked Users -->
	<div class="ecomai-card">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Moderation', 'neoadaptive-ai-support' ); ?></h2>
		</div>
		<div class="ecomai-card-body" style="display:flex;align-items:center;justify-content:center;min-height:100px;">
			<div style="text-align:center;">
				<div class="ecomai-stat-icon ecomai-icon-rose" style="margin:0 auto 10px;">
					<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="4.93" y1="4.93" x2="19.07" y2="19.07"></line></svg>
				</div>
				<div style="font-size:26px;font-weight:700;color:var(--ecomai-gray-900);line-height:1;" id="stat-blocked-users"><?php echo esc_html( $stats['blocked_users_count'] ); ?></div>
				<div style="font-size:12px;color:var(--ecomai-gray-500);margin-top:4px;"><?php esc_html_e( 'Blocked Users', 'neoadaptive-ai-support' ); ?></div>
			</div>
		</div>
	</div>

</div><!-- /ecomai-kb-mod-row -->

<?php
	$heatmap  = ! empty( $stats['page_heatmap'] ) ? $stats['page_heatmap'] : array();
	$heat_max = 1;
	foreach ( $heatmap as $h ) {
		$heat_max = max( $heat_max, (int) $h['inquiry_count'] );
	}
?>
<div class="ecomai-card ecomai-mt-24">
	<div class="ecomai-card-header">
		<h2><?php esc_html_e( 'Chat Inquiry Pages', 'neoadaptive-ai-support' ); ?> <span class="ecomai-period-suffix" id="inquiry-period-suffix">(<?php echo esc_html( $rev_period_label ); ?>)</span></h2>
		<span style="font-size:11px;color:var(--ecomai-gray-400);"><?php esc_html_e( 'Top pages & products by chat activity', 'neoadaptive-ai-support' ); ?></span>
	</div>
	<div class="ecomai-card-body" id="heatmap-body" style="padding: 12px 20px 16px;">
		<?php if ( ! empty( $heatmap ) ) : ?>
			<ul class="ecomai-heatmap-list" id="heatmap-list">
				<?php foreach ( $heatmap as $idx => $row ) :
					$rank   = $idx + 1;
					$count  = (int) $row['inquiry_count'];
					$msgs   = (int) $row['total_messages'];
					$pct    = round( ( $count / $heat_max ) * 100 );
					$url    = $row['page_url'];
					$title  = ! empty( $row['page_title'] ) ? $row['page_title'] : $url;
					$path   = wp_parse_url( $url, PHP_URL_PATH ) ?: '/';

					// Determine page type from URL patterns.
					$icon = '📄';
					$type = 'page';
					if ( strpos( $path, '/product/' ) !== false || strpos( $path, '/produit/' ) !== false ) {
						$icon = '🛒';
						$type = 'product';
					} elseif ( strpos( $path, '/product-category/' ) !== false || strpos( $path, '/categorie-produit/' ) !== false ) {
						$icon = '📁';
						$type = 'category';
					} elseif ( strpos( $path, '/cart' ) !== false || strpos( $path, '/panier' ) !== false ) {
						$icon = '🛍️';
						$type = 'cart';
					} elseif ( strpos( $path, '/my-account' ) !== false || strpos( $path, '/mon-compte' ) !== false ) {
						$icon = '👤';
						$type = 'account';
					}

					// Heat color level (1-5 based on percentage).
					$heat_level = 1;
					if ( $pct >= 80 )      $heat_level = 5;
					elseif ( $pct >= 60 )  $heat_level = 4;
					elseif ( $pct >= 40 )  $heat_level = 3;
					elseif ( $pct >= 20 )  $heat_level = 2;
				?>
				<li class="ecomai-heatmap-row">
					<span class="ecomai-heatmap-rank"><?php echo esc_html( $rank ); ?></span>
					<span class="ecomai-heatmap-icon <?php echo esc_attr( $type ); ?>"><?php echo esc_html( $icon ); ?></span>
					<div class="ecomai-heatmap-info">
						<div class="ecomai-heatmap-title"><a href="<?php echo esc_url( $url ); ?>" target="_blank" title="<?php echo esc_attr( $title ); ?>"><?php echo esc_html( $title ); ?></a></div>
						<div class="ecomai-heatmap-url"><?php echo esc_html( $path ); ?></div>
					</div>
					<div class="ecomai-heatmap-bar-wrap">
						<div class="ecomai-heatmap-bar-track">
							<div class="ecomai-heatmap-bar-fill ecomai-heat-<?php echo esc_attr( $heat_level ); ?>" style="width: <?php echo esc_attr( $pct ); ?>%;"></div>
						</div>
					</div>
					<div class="ecomai-heatmap-stats">
						<div>
							<div class="ecomai-heatmap-stat-val"><?php echo esc_html( $count ); ?></div>
							<div class="ecomai-heatmap-stat-label"><?php esc_html_e( 'Chats', 'neoadaptive-ai-support' ); ?></div>
						</div>
						<div>
							<div class="ecomai-heatmap-stat-val"><?php echo esc_html( $msgs ); ?></div>
							<div class="ecomai-heatmap-stat-label"><?php esc_html_e( 'Msgs', 'neoadaptive-ai-support' ); ?></div>
						</div>
					</div>
				</li>
				<?php endforeach; ?>
			</ul>
		<?php else : ?>
			<div class="ecomai-heatmap-empty" id="heatmap-empty">
				<svg width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path><circle cx="12" cy="10" r="3"></circle></svg>
				<p><?php esc_html_e( 'No page data yet. Heatmap data will appear as users interact with the chatbot.', 'neoadaptive-ai-support' ); ?></p>
			</div>
		<?php endif; ?>
	</div>
</div>


<?php
/**
 * More cards at the end of the dashboard's last section.
 *
 * @param array $stats Figures of the dashboard.
 */
do_action( 'ecomai_dashboard_after_cards', $stats );
?>

</section>

</div><!-- /.ecomai-dn -->
<?php ECOMAI_Assets::print_script_file( 'ecomai-dashboard-next', 'admin/assets/views/dashboard-next.js' ); ?>

<!-- Preview Modal -->
<div id="ecomai-preview-modal" class="ecomai-modal-overlay ecomai-hidden" role="dialog" aria-modal="true">
	<div class="ecomai-modal ecomai-modal-preview">
		<div class="ecomai-modal-header">
			<h3><?php esc_html_e( 'Chatbot Preview', 'neoadaptive-ai-support' ); ?></h3>
			<button class="ecomai-modal-close" data-modal="ecomai-preview-modal">
				<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
			</button>
		</div>
		<div class="ecomai-modal-body">
			<iframe id="ecomai-preview-iframe" src="<?php echo esc_url( home_url( '/?ecomai_preview=1' ) ); ?>" style="width:100%;height:600px;border:0;border-radius:8px;"></iframe>
		</div>
	</div>
</div>

<!-- Dashboard auto-refresh (every 60 seconds) -->
<?php ECOMAI_Assets::capture(); ?>
document.addEventListener( 'DOMContentLoaded', function() {
	'use strict';

	var REFRESH_INTERVAL = 60000; // 60 seconds
	var cfg = window.ECOMAI_Admin || {};
	var refreshTimer = null;
	var currentPeriod = '<?php echo esc_js( $ecomai_dash_period ); ?>'; // Global period state; the page opens on this one

	if ( ! cfg.ajax_url || ! cfg.nonce ) {
		console.warn( '[ECOMAI Dashboard] ECOMAI_Admin not available, auto-refresh disabled.' );
		return;
	}

	// --- Utility helpers ---
	function fmt( n ) { return Number( n ).toLocaleString(); }
	function setText( id, value ) { var el = document.getElementById( id ); if ( el ) el.textContent = value; }
	function setHTML( id, html )  { var el = document.getElementById( id ); if ( el ) el.innerHTML = html; }

	// Date labels under a chart: when they are wider than the room each column has, show every Nth one
	// (always today, in bold) so they never overlap — at any period and any screen width.
	function thinLabels( row ) {
		if ( ! row ) return;
		var labels = Array.prototype.slice.call( row.children );
		if ( labels.length < 2 ) return;
		labels.forEach( function( l ) { l.style.visibility = ''; } );
		var slot = row.getBoundingClientRect().width / labels.length;
		if ( ! slot ) return;
		var widest = 0;
		labels.forEach( function( l ) { if ( l.textContent.trim() ) widest = Math.max( widest, l.scrollWidth ); } );
		var step = Math.max( 1, Math.ceil( ( widest + 6 ) / slot ) );
		if ( step === 1 ) return;
		var last = -step;
		var lastEl = null;
		labels.forEach( function( l, i ) {
			if ( ! l.textContent.trim() ) return;
			var today = l.style.fontWeight === '700';
			if ( i - last >= step ) { last = i; lastEl = l; return; }
			if ( today ) {
				// Today always shows: the label just before it gives way.
				if ( lastEl ) { lastEl.style.visibility = 'hidden'; }
				last = i; lastEl = l;
				return;
			}
			l.style.visibility = 'hidden';
		} );
	}
	function thinAllLabels() {
		thinLabels( document.querySelector( '.ecomai-bar-label-row' ) );
		document.querySelectorAll( '.ecomai-dash-heatmap-day-labels' ).forEach( thinLabels );
	}
	var thinTimer = null;
	window.addEventListener( 'resize', function() { clearTimeout( thinTimer ); thinTimer = setTimeout( thinAllLabels, 150 ); } );
	// A chart on a tab that was hidden has no width yet: measure again once its tab is shown.
	document.addEventListener( 'click', function( e ) { if ( e.target && e.target.closest && e.target.closest( '[role="tab"]' ) ) { setTimeout( thinAllLabels, 60 ); } } );
	if ( document.readyState === 'loading' ) { document.addEventListener( 'DOMContentLoaded', thinAllLabels ); } else { setTimeout( thinAllLabels, 0 ); }
	function escHtml( str ) { var d = document.createElement( 'div' ); d.appendChild( document.createTextNode( String( str == null ? '' : str ) ) ); return d.innerHTML.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' ); }

	// Clickable table rows carry their address in an attribute; no script is
	// written into the row itself.
	document.addEventListener( 'click', function ( e ) {
		var row = e.target && e.target.closest ? e.target.closest( 'tr[data-ecomai-href]' ) : null;
		if ( ! row || e.target.closest( 'a, button, input, select, label' ) ) { return; }
		var href = row.getAttribute( 'data-ecomai-href' );
		if ( href && /^https?:\/\//i.test( href ) ) { window.location.href = href; }
	} );

	// --- Sparkline renderer (SVG polyline from a values array) ---
	function renderSparkline( el, values, color ) {
		if ( ! el || ! values || ! values.length ) return;
		var w = 80, h = 32, pad = 2;
		var max = Math.max.apply( null, values );
		var min = Math.min.apply( null, values );
		if ( max === min ) { max = min + 1; }
		var step = ( values.length > 1 ) ? ( w - pad * 2 ) / ( values.length - 1 ) : 0;
		var pts = values.map( function( v, i ) {
			var x = pad + i * step;
			var y = h - pad - ( ( v - min ) / ( max - min ) ) * ( h - pad * 2 );
			return x.toFixed(1) + ',' + y.toFixed(1);
		}).join( ' ' );
		// Last point highlight.
		var last = pts.split( ' ' ).pop().split( ',' );
		var fillPts = pad + ',' + ( h - pad ) + ' ' + pts + ' ' + ( pad + ( values.length - 1 ) * step ).toFixed(1) + ',' + ( h - pad );
		el.innerHTML =
			'<svg viewBox="0 0 ' + w + ' ' + h + '" preserveAspectRatio="none" aria-hidden="true">'
			+ '<defs><linearGradient id="spark-grad-' + el.id + '" x1="0" y1="0" x2="0" y2="1">'
			+ '<stop offset="0%" stop-color="' + color + '" stop-opacity="0.35"/>'
			+ '<stop offset="100%" stop-color="' + color + '" stop-opacity="0"/>'
			+ '</linearGradient></defs>'
			+ '<polygon points="' + fillPts + '" fill="url(#spark-grad-' + el.id + ')"/>'
			+ '<polyline points="' + pts + '" fill="none" stroke="' + color + '" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round"/>'
			+ '<circle cx="' + last[0] + '" cy="' + last[1] + '" r="2" fill="' + color + '"/>'
			+ '</svg>';
	}

	// --- Delta indicator renderer ---
	// `compareLabel` is the dynamic comparison text (e.g. "vs previous 7 days") derived
	// from the current period selector. Falls back to "vs previous period" when missing.
	function renderDelta( el, deltaObj, compareLabel ) {
		if ( ! el || ! deltaObj ) return;
		var label = compareLabel || el.dataset.compareLabel || 'vs previous period';
		var pct   = parseFloat( deltaObj.delta_pct );
		if ( isNaN( pct ) ) { el.innerHTML = ''; el.className = 'ecomai-stat-delta' + ( el.dataset.inverse === '1' ? ' ecomai-delta--inverse' : '' ); return; }
		var inverse  = el.classList.contains( 'ecomai-delta--inverse' );
		var isUp     = pct > 0;
		var isDown   = pct < 0;
		var isNeutral = pct === 0 && ( deltaObj.today || 0 ) === ( deltaObj.yesterday || 0 );
		// Reset classes.
		el.className = 'ecomai-stat-delta' + ( inverse ? ' ecomai-delta--inverse' : '' );
		if ( isNeutral ) {
			el.classList.add( 'ecomai-delta-neutral' );
			el.innerHTML = '<span class="ecomai-stat-delta-arrow">\u2192</span> ' + label;
			return;
		}
		if ( isUp )   el.classList.add( 'ecomai-delta-up' );
		if ( isDown ) el.classList.add( 'ecomai-delta-down' );
		var arrow = isUp ? '\u2191' : '\u2193';
		var abs   = Math.abs( pct );
		// Nothing in the previous period: a percentage means nothing, say so.
		if ( 0 === ( parseFloat( deltaObj.yesterday ) || 0 ) ) {
			el.className = 'ecomai-stat-delta ecomai-delta-neutral';
			el.textContent = '<?php echo esc_js( __( 'Nothing to compare with yet', 'neoadaptive-ai-support' ) ); ?>';
			return;
		}
		var txt   = ( abs >= 1000 ? Math.round( abs / 100 + 1 ) + '\u00d7' : Math.round( abs ) + '%' ) + ' ' + label;
		el.innerHTML = '<span class="ecomai-stat-delta-arrow">' + arrow + '</span> ' + txt;
	}

	// --- Anomaly banner renderer ---
	function renderAnomalies( items ) {
		var banner = document.getElementById( 'ecomai-anomaly-banner' );
		if ( ! banner ) return;
		// Check dismissed set stored in sessionStorage.
		var dismissed = {};
		try {
			var raw = sessionStorage.getItem( 'ecomai_dashboard_dismissed' );
			if ( raw ) dismissed = JSON.parse( raw ) || {};
		} catch (e) {}

		var visible = ( items || [] ).filter( function( a ) {
			var key = ( a.title || '' ) + '|' + ( a.text || '' );
			return ! dismissed[ key ];
		});
		if ( ! visible.length ) { banner.style.display = 'none'; banner.innerHTML = ''; return; }

		var html = '';
		visible.forEach( function( a, idx ) {
			var key = ( a.title || '' ) + '|' + ( a.text || '' );
			html += '<div class="ecomai-anomaly-item ecomai-anomaly-' + escHtml( a.type || 'info' ) + '" data-key="' + escHtml( key ) + '">'
				+ '<span class="ecomai-anomaly-icon">' + escHtml( a.icon || '\u26A0' ) + '</span>'
				+ '<div class="ecomai-anomaly-body">'
				+   '<div class="ecomai-anomaly-title">' + escHtml( a.title || '' ) + '</div>'
				+   '<div class="ecomai-anomaly-text">' + escHtml( a.text || '' ) + '</div>'
				+ '</div>';
			if ( a.href && a.cta ) {
				html += '<a class="ecomai-anomaly-cta" href="' + escHtml( a.href ) + '">' + escHtml( a.cta ) + '</a>';
			}
			html += '<button class="ecomai-anomaly-dismiss" type="button" aria-label="Dismiss" title="Dismiss">&times;</button>';
			html += '</div>';
		});
		banner.innerHTML = html;
		banner.style.display = '';

		// Dismiss handlers.
		banner.querySelectorAll( '.ecomai-anomaly-dismiss' ).forEach( function( btn ) {
			btn.addEventListener( 'click', function() {
				var item = btn.closest( '.ecomai-anomaly-item' );
				if ( ! item ) return;
				var key = item.dataset.key || '';
				try {
					var raw = sessionStorage.getItem( 'ecomai_dashboard_dismissed' );
					var cur = raw ? JSON.parse( raw ) : {};
					cur[ key ] = Date.now();
					sessionStorage.setItem( 'ecomai_dashboard_dismissed', JSON.stringify( cur ) );
				} catch (e) {}
				item.style.opacity = '0';
				item.style.maxHeight = '0';
				setTimeout( function() { item.remove(); if ( ! banner.querySelector( '.ecomai-anomaly-item' ) ) banner.style.display = 'none'; }, 200 );
			});
		});
	}

	// --- Actionables bar renderer ---
	function renderActionables( items ) {
		var bar = document.getElementById( 'ecomai-actionables-bar' );
		if ( ! bar ) return;
		if ( ! items || ! items.length ) { bar.style.display = 'none'; bar.innerHTML = ''; return; }
		var html = '';
		items.forEach( function( a ) {
			html += '<a class="ecomai-action-tile sev-' + escHtml( a.severity || 'info' ) + '" href="' + escHtml( a.href || '#' ) + '">'
				+ '<div class="ecomai-action-tile-body">'
				+   '<div class="ecomai-action-tile-count">' + fmt( a.count || 0 ) + '</div>'
				+   '<div class="ecomai-action-tile-label">' + escHtml( a.label || '' ) + '</div>'
				+ '</div>'
				+ '<span class="ecomai-action-tile-cta">' + escHtml( a.cta || '' ) + '</span>'
				+ '</a>';
		});
		bar.innerHTML = html;
		bar.style.display = '';
	}

	// --- KPI cards updater (deltas + sparklines) ---
	function updateKpiCards( deltas, sparklines ) {
		deltas = deltas || {};
		sparklines = sparklines || {};
		// Pull the period-aware comparison label from the _meta block emitted by the server.
		var compareLabel = ( deltas._meta && deltas._meta.compare_label ) ? deltas._meta.compare_label : 'vs previous period';
		[ 'sessions', 'messages', 'satisfaction', 'resolution', 'escalations', 'active_now' ].forEach( function( key ) {
			// Mark inverse flag for rendering (escalations: up = bad).
			var deltaEl = document.querySelector( '.ecomai-stat-delta[data-metric="' + key + '"]' );
			if ( deltaEl && deltas[ key ] ) {
				if ( key === 'escalations' ) deltaEl.dataset.inverse = '1';
				deltaEl.dataset.compareLabel = compareLabel;
				renderDelta( deltaEl, deltas[ key ], compareLabel );
			}
			var sparkEl = document.querySelector( '.ecomai-stat-sparkline[data-metric="' + key + '"]' );
			if ( sparkEl && sparklines[ key ] ) {
				var color = sparkEl.dataset.color || '#6366f1';
				renderSparkline( sparkEl, sparklines[ key ], color );
			}
		});
	}

	var serverNow = <?php echo (int) current_time( 'timestamp' ); ?>;
	function timeAgo( dateStr ) {
		if ( ! dateStr ) return '';
		var parts = dateStr.match( /(\d+)/g );
		if ( ! parts || parts.length < 6 ) return dateStr;
		var then = Date.UTC( parts[0], parts[1] - 1, parts[2], parts[3], parts[4], parts[5] ) / 1000;
		var diff = Math.max( 0, serverNow - then );
		if ( diff < 60 )    return diff + ' secs ago';
		if ( diff < 3600 )  return Math.floor( diff / 60 ) + ' mins ago';
		if ( diff < 86400 ) return Math.floor( diff / 3600 ) + ' hours ago';
		return Math.floor( diff / 86400 ) + ' days ago';
	}

	function updateTimestamp() {
		var el = document.getElementById( 'ecomai-dash-updated' );
		if ( el ) {
			var now  = new Date();
			var time = now.toLocaleTimeString( [], { hour: '2-digit', minute: '2-digit', second: '2-digit' } );
			el.textContent = 'Updated ' + time;
			el.style.opacity = '1';
			setTimeout( function() { el.style.opacity = '0.6'; }, 2000 );
		}
	}

	// --- Period label helper ---
	// Named apart from periodLabel( period ) further down: two functions with one name meant the later
	// one won, and these labels always read "Last 7 Days".
	function prefixedPeriodLabel( prefix ) {
		var labels = { '7d': '7 Days', '30d': '30 Days', 'all': 'All Time' };
		return prefix + ' (' + labels[ currentPeriod ] + ')';
	}

	// Returns just the period phrase for use under KPI card titles
	function periodPhrase() {
		var labels = { '7d': 'Last 7 Days', '30d': 'Last 30 Days', 'all': 'All Time' };
		return labels[ currentPeriod ] || 'Last 7 Days';
	}

	function updatePeriodLabels() {
		// Dynamic period subtitle under every KPI card title
		var phrase = periodPhrase();
		var periodIds = [
			'stat-sessions-period',
			'stat-messages-period',
			'stat-satisfaction-period',
			'stat-resolution-period',
			'stat-escalations-period'
		];
		periodIds.forEach( function( id ) { setText( id, phrase ); } );

		setText( 'stat-takeovers-label',   prefixedPeriodLabel( 'Takeovers' ) );

		var trendTitles = { '7d': '7-Day Trend', '30d': '30-Day Trend', 'all': 'All-Time Trend' };
		setText( 'trend-card-title', trendTitles[ currentPeriod ] );

		// Sync the period suffix on every section header that shows period-scoped
		// data, e.g. "Agent Performance (Last 7 Days)". Ids: `<id>-period-suffix`.
		var suffixPhrase = '(' + periodPhrase() + ')';
		var suffixIds = [
			'sat-period-suffix',
			'agent-period-suffix',
			'esctrig-period-suffix',
			'topics-period-suffix',
			'sentiment-period-suffix',
			'insights-period-suffix',
			'heatmap-period-suffix',
			'inquiry-period-suffix'
		];
		suffixIds.forEach( function( id ) { setText( id, suffixPhrase ); } );
	}

	// --- Trend chart full rebuild (handles variable day counts) ---
	// Emits two parallel HTML strings (bars + labels) for two sibling containers,
	// in the same order, so the labels stay aligned with the bars above.
	function rebuildTrendChart( trend ) {
		if ( ! trend ) return;
		var barsContainer  = document.querySelector( '.ecomai-bar-chart' );
		var labelContainer = document.querySelector( '.ecomai-bar-label-row' );
		if ( ! barsContainer ) return;

		var trendKeys = Object.keys( trend );
		var totalConv = 0, totalEsc = 0;
		var barMax = 1;
		trendKeys.forEach( function( k ) {
			var c = trend[k].conversations || 0;
			var e = trend[k].escalations || 0;
			totalConv += c;
			totalEsc  += e;
			barMax = Math.max( barMax, c, e );
		});
		var escRate = totalConv > 0 ? ( ( totalEsc / totalConv ) * 100 ).toFixed(1) : '0';
		setText( 'trend-total-conv', fmt( totalConv ) );
		setText( 'trend-total-esc',  fmt( totalEsc ) );
		setText( 'trend-esc-rate',   escRate + '%' );

		// Get today string from server for highlighting
		var todayParts = new Date( serverNow * 1000 );
		var todayStr = todayParts.getUTCFullYear() + '-' +
			String( todayParts.getUTCMonth() + 1 ).padStart(2,'0') + '-' +
			String( todayParts.getUTCDate() ).padStart(2,'0');

		// Label format + thinning:
		//   ≤7 cols (7d): weekday names every label
		//   8-30 cols (30d): "DD/MM" every label
		//   >30 cols (All-Time, 60+ bars): compact "DD" every 2nd label,
		//     with month-subscript on day-1 boundaries
		var compactMode = trendKeys.length > 30;
		var showEvery   = trendKeys.length > 30 ? 2 : 1;
		var monthAbbr   = ['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'];

		var barsHtml   = '';
		var labelsHtml = '';
		trendKeys.forEach( function( day, i ) {
			var data = trend[ day ];
			var convPct = barMax > 0 ? Math.round( ( ( data.conversations || 0 ) / barMax ) * 100 ) : 0;
			var escPct  = barMax > 0 ? Math.round( ( ( data.escalations || 0 ) / barMax ) * 100 ) : 0;
			var isToday = ( day === todayStr );

			// Build label.
			var labelInner = '';
			if ( trendKeys.length <= 7 ) {
				var dt = new Date( day + 'T00:00:00' );
				labelInner = escHtml( ['Sun','Mon','Tue','Wed','Thu','Fri','Sat'][ dt.getDay() ] );
			} else if ( i % showEvery === 0 || isToday ) {
				if ( compactMode ) {
					var dpart = parseInt( day.substring( 8 ), 10 );
					var mIdx  = parseInt( day.substring( 5, 7 ), 10 ) - 1;
					labelInner = String( dpart );
					if ( dpart === 1 && monthAbbr[ mIdx ] ) {
						labelInner += '<sub class="ecomai-bar-label-month">' + escHtml( monthAbbr[ mIdx ] ) + '</sub>';
					}
				} else {
					labelInner = escHtml( day.substring( 8 ) + '/' + day.substring( 5, 7 ) );
				}
			}

			// Bars column (no label inside).
			barsHtml += '<div class="ecomai-bar-group">';
			barsHtml += '<div class="ecomai-bar-col">';
			if ( data.escalations > 0 ) {
				barsHtml += '<span class="ecomai-bar-value esc">' + data.escalations + '</span>';
				barsHtml += '<div class="ecomai-bar ecomai-bar-esc" style="height:' + Math.max(4, escPct) + '%;"></div>';
			}
			barsHtml += '<span class="ecomai-bar-value conv">' + ( data.conversations > 0 ? data.conversations : '' ) + '</span>';
			barsHtml += '<div class="ecomai-bar ecomai-bar-conv" style="height:' + Math.max(4, convPct) + '%;"></div>';
			barsHtml += '</div>';
			barsHtml += '</div>';

			// Label sibling — flex:1 mirrors the bar-group above.
			var labelStyle = isToday ? ' style="font-weight:700;color:var(--ecomai-primary);"' : '';
			labelsHtml += '<span class="ecomai-bar-label"' + labelStyle + '>' + labelInner + '</span>';
		});

		barsContainer.innerHTML = barsHtml;
		if ( labelContainer ) { labelContainer.innerHTML = labelsHtml; thinLabels( labelContainer ); }
	}

	// --- Revenue helpers ---
	var revData   = <?php echo wp_json_encode( ! empty( $stats['revenue_stats'] ) ? $stats['revenue_stats'] : new stdClass() ); ?>;
	var currSymbol = <?php echo wp_json_encode( $currency_symbol ); ?>;

	function fmtCurr( amount ) {
		return currSymbol + Number( amount || 0 ).toLocaleString( undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 } );
	}

	function getRevForPeriod( data, period ) {
		if ( ! data ) return { revenue: 0, orders: 0 };
		// Prefer the period-scoped totals returned by get_revenue_stats() when they match the requested period.
		if ( data.period && data.period === period ) {
			return { revenue: data.total_revenue || 0, orders: data.total_orders || 0 };
		}
		// Fallback to legacy buckets (shouldn't normally be used since we now pass period to PHP).
		if ( period === '7d' )  return { revenue: data.revenue_7d || 0, orders: data.orders_7d || 0 };
		if ( period === '30d' ) return { revenue: data.revenue_30d || 0, orders: data.orders_30d || 0 };
		return { revenue: data.total_revenue || 0, orders: data.total_orders || 0 };
	}

	function periodLabel( period ) {
		if ( period === '30d' ) return 'Last 30 Days';
		if ( period === 'all' ) return 'All Time';
		return 'Last 7 Days';
	}

	function updatePeriodSuffixes( data, period ) {
		var label = ( data && data.period_label ) ? data.period_label : periodLabel( period );
		var ids = [ 'topprod-period-suffix' ];
		ids.forEach( function( id ) {
			var el = document.getElementById( id );
			if ( el ) { el.textContent = '(' + label + ')'; }
		} );
	}

	function renderRevPeriod( data, period ) {
		var p = getRevForPeriod( data, period );
		setText( 'rev-total', fmtCurr( p.revenue ) );
		setText( 'rev-total-sub', p.orders + ' orders' );
		setText( 'rev-orders', p.orders );
		setText( 'rev-conversion', ( data.conversion_rate || 0 ) + '%' );
		setText( 'rev-aov', fmtCurr( data.avg_order_value || 0 ) );

		var aovSub = document.getElementById( 'rev-aov-sub' );
		if ( aovSub ) {
			var siteAov = parseFloat( data.site_avg_order_value ) || 0;
			var chatAov = parseFloat( data.avg_order_value ) || 0;
			if ( siteAov > 0 && chatAov > 0 ) {
				var diff = ( ( chatAov - siteAov ) / siteAov * 100 ).toFixed(1);
				var cls = diff > 0 ? 'ecomai-rev-up' : ( diff < 0 ? 'ecomai-rev-down' : '' );
				var sign = diff > 0 ? '+' : '';
				aovSub.innerHTML = ( cls ? '<span class="' + cls + '">' + sign + diff + '%</span> ' : '' )
					+ 'vs site avg ' + fmtCurr( siteAov );
			} else {
				aovSub.textContent = 'No comparison data yet';
			}
		}

		setText( 'rev-today', fmtCurr( data.revenue_today || 0 ) );
		setText( 'rev-today-sub', ( data.orders_today || 0 ) + ' orders' );

		// Update period suffix labels in headings.
		updatePeriodSuffixes( data, period );

		// Tiles added through ecomai_dashboard_revenue_tiles refresh themselves on this event.
		document.dispatchEvent( new CustomEvent( 'ecomai:dashboard-revenue', { detail: { data: data, period: period, formatCurrency: fmtCurr } } ) );

		// Top products (period-scoped).
		var tpBody  = document.getElementById( 'rev-top-products-body' );
		var tpList  = document.getElementById( 'rev-top-products-list' );
		var tpEmpty = document.getElementById( 'rev-top-products-empty' );
		if ( tpBody && data.top_products && data.top_products.length ) {
			var html = '';
			data.top_products.forEach( function( tp ) {
				html += '<li>'
					+ '<span class="ecomai-rev-prod-name">' + escHtml( tp.name ) + '</span>'
					+ '<div class="ecomai-rev-prod-stats">'
					+ '<div><div class="ecomai-rev-prod-stat-val">' + tp.quantity + '</div><div class="ecomai-rev-prod-stat-label">Sold</div></div>'
					+ '<div><div class="ecomai-rev-prod-stat-val">' + fmtCurr( tp.revenue ) + '</div><div class="ecomai-rev-prod-stat-label">Revenue</div></div>'
					+ '</div></li>';
			});
			if ( tpList ) {
				tpList.innerHTML = html;
			} else {
				tpBody.innerHTML = '<ul class="ecomai-rev-top-products" id="rev-top-products-list">' + html + '</ul>';
			}
			if ( tpEmpty ) tpEmpty.style.display = 'none';
		} else if ( tpBody ) {
			// No products for this period — show empty state.
			if ( tpList ) { tpList.innerHTML = ''; }
			if ( tpEmpty ) {
				tpEmpty.style.display = 'block';
			} else {
				tpBody.innerHTML = '<p style="color:var(--ecomai-gray-400);text-align:center;padding:24px 0;" id="rev-top-products-empty">No chat-attributed orders in this period yet.</p>';
			}
		}
	}

	// --- Main refresh function ---
	function refreshDashboard() {
		var body = new FormData();
		body.append( 'action', 'ecomai_get_stats' );
		body.append( 'nonce', cfg.nonce );
		body.append( 'period', currentPeriod );

		fetch( cfg.ajax_url, { method: 'POST', body: body } )
			.then( function( r ) { return r.json(); } )
			.then( function( res ) {
				if ( ! res.success || ! res.data ) return;
				var s = res.data;

				// --- Top stat cards ---
				setText( 'stat-total-sessions',   fmt( s.total_sessions || 0 ) );
				setText( 'stat-messages-today',    fmt( s.messages_today || 0 ) );
				setText( 'stat-escalations-today', fmt( s.escalations_period || 0 ) );
				setHTML( 'stat-active-now', '<span class="ecomai-live-dot"></span>' + fmt( s.active_now || 0 ) );

				var sat = parseFloat( s.avg_satisfaction ) || 0;
				setText( 'stat-satisfaction', sat > 0 ? sat.toFixed(1) + '/5' : '\u2014' );
				setText( 'stat-resolution', ( s.resolution_rate || 0 ) + '%' );
				setText( 'stat-resolution-sub', '<?php /* translators: 1: conversations handled without a person, 2: all conversations of the period */ echo esc_js( __( '%1$d of %2$d without a person', 'neoadaptive-ai-support' ) ); ?>'.replace( '%1$d', fmt( s.period_ai_only || 0 ) ).replace( '%2$d', fmt( s.period_total || 0 ) ) );

				// --- KPI deltas + sparklines ---
				updateKpiCards( s.kpi_deltas, s.kpi_sparklines );

				// --- Anomaly banner ---
				renderAnomalies( s.anomalies );

				// --- Actionables bar ---
				renderActionables( s.actionables );

				// --- Update period labels ---
				updatePeriodLabels();

				// --- Trend chart (fully rebuild) ---
				rebuildTrendChart( s.daily_trend );

				// --- Agent performance ---
				setText( 'stat-agent-sessions', s.agent_sessions_period || 0 );
				setText( 'stat-avg-messages',   parseFloat( s.avg_messages || 0 ).toFixed(1) );

				// --- Avg Response Time ---
				var rtEl = document.getElementById( 'stat-avg-response-time' );
				if ( rtEl ) {
					var rt = parseInt( s.avg_response_time ) || 0;
					var rtText = '\u2014';
					var rtColor = 'var(--ecomai-gray-400)';
					if ( rt > 0 ) {
						if ( rt < 60 )        rtText = rt + 's';
						else if ( rt < 3600 ) rtText = Math.floor( rt / 60 ) + 'm ' + ( rt % 60 ) + 's';
						else                  rtText = Math.floor( rt / 3600 ) + 'h ' + Math.floor( ( rt % 3600 ) / 60 ) + 'm';
						rtColor = rt < 120 ? 'var(--ecomai-success)' : ( rt < 300 ? 'var(--ecomai-warning)' : 'var(--ecomai-danger)' );
					}
					rtEl.textContent = rtText;
					rtEl.style.color = rtColor;
				}

				// Other scripts refresh their own parts from the same figures.
				document.dispatchEvent( new CustomEvent( 'ecomai:dashboard-stats', { detail: s } ) );

				// --- Knowledge Base stats ---
				setText( 'stat-kb-snippets', s.kb_snippets || 0 );
				setText( 'stat-kb-documents', s.kb_documents || 0 );
				// Extra tiles name their figure in data-ecomai-kb-stat.
				document.querySelectorAll( '[data-ecomai-kb-stat]' ).forEach( function( el ) {
					el.textContent = s[ el.getAttribute( 'data-ecomai-kb-stat' ) ] || 0;
				} );

				// --- Blocked users ---
				setText( 'stat-blocked-users', s.blocked_users_count || 0 );

				// --- Satisfaction Ratings ---
				var totalRatings = parseInt( s.total_ratings ) || 0;
				var satDataEl  = document.getElementById( 'sat-data' );
				var satEmptyEl = document.getElementById( 'sat-empty' );
				if ( totalRatings > 0 ) {
					if ( satDataEl )  satDataEl.style.display = '';
					if ( satEmptyEl ) satEmptyEl.style.display = 'none';

					var avg = parseFloat( s.avg_satisfaction ) || 0;
					setText( 'sat-avg', avg.toFixed(1) );
					setText( 'sat-count', 'Based on ' + totalRatings + ' ratings' );

					var starsEl = document.getElementById( 'sat-stars' );
					if ( starsEl ) {
						var rounded = Math.round( avg );
						var starsHtml = '';
						for ( var i = 1; i <= 5; i++ ) {
							starsHtml += '<span class="ecomai-star' + ( i > rounded ? ' empty' : '' ) + '">&#9733;</span>';
						}
						starsEl.innerHTML = starsHtml;
					}

					var dist = s.rating_distribution || {};
					for ( var r = 1; r <= 5; r++ ) {
						var row = document.querySelector( '.ecomai-rating-bar-row[data-rating="' + r + '"]' );
						if ( ! row ) continue;
						var cnt = parseInt( dist[ r ] ) || 0;
						var pct = totalRatings > 0 ? Math.round( ( cnt / totalRatings ) * 100 ) : 0;
						var fill  = row.querySelector( '.ecomai-rating-bar-fill' );
						var count = row.querySelector( '.ecomai-rating-bar-count' );
						if ( fill )  fill.style.width = pct + '%';
						if ( count ) count.textContent = cnt;
					}
				} else {
					if ( satDataEl )  satDataEl.style.display = 'none';
					if ( satEmptyEl ) satEmptyEl.style.display = '';
				}

				if ( s.server_time ) serverNow = parseInt( s.server_time );

				// --- Chat Inquiry Heatmap ---
				if ( s.page_heatmap && s.page_heatmap.length > 0 ) {
					var heatBody  = document.getElementById( 'heatmap-body' );
					var heatList  = document.getElementById( 'heatmap-list' );
					var heatEmpty = document.getElementById( 'heatmap-empty' );
					var hMax = 1;
					s.page_heatmap.forEach( function( h ) { hMax = Math.max( hMax, parseInt( h.inquiry_count ) || 1 ); });

					var html = '';
					s.page_heatmap.forEach( function( row, idx ) {
						var count = parseInt( row.inquiry_count ) || 0;
						var msgs  = parseInt( row.total_messages ) || 0;
						var pct   = Math.round( ( count / hMax ) * 100 );
						var title = row.page_title || row.page_url || '/';
						var url   = row.page_url || '';
						var path  = '/';
						try { path = new URL( url ).pathname || '/'; } catch(e) { path = url; }

						var icon = '📄', type = 'page';
						if ( /\/(product|produit)\//.test( path ) )          { icon = '🛒'; type = 'product'; }
						else if ( /\/(product-category|categorie-produit)\//.test( path ) ) { icon = '📁'; type = 'category'; }
						else if ( /\/(cart|panier)/.test( path ) )           { icon = '🛍️'; type = 'cart'; }
						else if ( /\/(my-account|mon-compte)/.test( path ) ) { icon = '👤'; type = 'account'; }

						var heatLvl = pct >= 80 ? 5 : pct >= 60 ? 4 : pct >= 40 ? 3 : pct >= 20 ? 2 : 1;

						html += '<li class="ecomai-heatmap-row">' +
							'<span class="ecomai-heatmap-rank">' + ( idx + 1 ) + '</span>' +
							'<span class="ecomai-heatmap-icon ' + type + '">' + icon + '</span>' +
							'<div class="ecomai-heatmap-info">' +
								'<div class="ecomai-heatmap-title"><a href="' + ( /^https?:\/\//i.test( url ) ? escHtml( url ).replace( /"/g, '&quot;' ) : '#' ) + '" target="_blank" rel="noopener noreferrer">' + escHtml( title ) + '</a></div>' +
								'<div class="ecomai-heatmap-url">' + escHtml( path ) + '</div>' +
							'</div>' +
							'<div class="ecomai-heatmap-bar-wrap"><div class="ecomai-heatmap-bar-track">' +
								'<div class="ecomai-heatmap-bar-fill ecomai-heat-' + heatLvl + '" style="width:' + pct + '%;"></div>' +
							'</div></div>' +
							'<div class="ecomai-heatmap-stats">' +
								'<div><div class="ecomai-heatmap-stat-val">' + count + '</div><div class="ecomai-heatmap-stat-label">Chats</div></div>' +
								'<div><div class="ecomai-heatmap-stat-val">' + msgs + '</div><div class="ecomai-heatmap-stat-label">Msgs</div></div>' +
							'</div></li>';
					});

					if ( heatList ) {
						heatList.innerHTML = html;
					} else if ( heatBody ) {
						heatBody.innerHTML = '<ul class="ecomai-heatmap-list" id="heatmap-list">' + html + '</ul>';
					}
					if ( heatEmpty ) heatEmpty.style.display = 'none';
				}

				// --- Conversation Topics ---
				var tagBody  = document.getElementById( 'tag-dist-body' );
				var tagBars  = document.getElementById( 'tag-dist-bars' );
				var tagEmpty = document.getElementById( 'tag-dist-empty' );
				var tagDist  = s.tag_distribution || {};
				var tagKeys  = Object.keys( tagDist );

				if ( tagKeys.length > 0 && tagBody ) {
					var tagColors = { billing:'#6366f1', shipping:'#2563eb', product_qa:'#059669', returns:'#dc2626', technical:'#a16207', order_status:'#7c3aed', after_sale:'#0891b2', general:'#6b7280' };
					var tagIcons  = { billing:'💳', shipping:'📦', product_qa:'❓', returns:'↩️', technical:'🔧', order_status:'📋', after_sale:'🛠️', general:'💬' };
					var tagLabels = { billing:'Billing', shipping:'Shipping', product_qa:'Product Q&A', returns:'Returns', technical:'Technical', order_status:'Order Status', after_sale:'After Sale', general:'General' };

					var tTagged   = parseInt( s.tagged_count ) || 0;
					var tUntagged = parseInt( s.untagged_count ) || 0;
					var tTotal    = tTagged + tUntagged;
					setText( 'tag-tagged-count', fmt( tTagged ) );
					setText( 'tag-untagged-count', fmt( tUntagged ) );
					setText( 'tag-coverage-pct', ( tTotal > 0 ? Math.round( ( tTagged / tTotal ) * 100 ) : 0 ) + '%' );

					var tagMax = 1;
					tagKeys.forEach( function( k ) { tagMax = Math.max( tagMax, tagDist[k] ); });

					var barsHtml = '';
					tagKeys.forEach( function( k ) {
						var pct   = Math.round( ( tagDist[k] / tagMax ) * 100 );
						var color = tagColors[k] || '#6b7280';
						var icon  = tagIcons[k] || '🏷️';
						var label = tagLabels[k] || k.replace(/_/g,' ');
						barsHtml += '<div class="ecomai-tag-bar-row">'
							+ '<span class="ecomai-tag-bar-icon">' + icon + '</span>'
							+ '<span class="ecomai-tag-bar-label">' + escHtml( label ) + '</span>'
							+ '<div class="ecomai-tag-bar-track"><div class="ecomai-tag-bar-fill" style="width:' + pct + '%;background:' + color + ';"></div></div>'
							+ '<span class="ecomai-tag-bar-count">' + tagDist[k] + '</span>'
							+ '</div>';
					});

					if ( tagBars ) {
						tagBars.innerHTML = barsHtml;
					} else {
						// First time: replace empty message with summary + bars
						tagBody.innerHTML =
							'<div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;padding:10px 14px;background:var(--ecomai-gray-50);border-radius:8px;">'
							+ '<div style="text-align:center;flex:1;"><div style="font-size:20px;font-weight:700;color:var(--ecomai-primary);line-height:1;" id="tag-tagged-count">' + fmt( tTagged ) + '</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;">Tagged</div></div>'
							+ '<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>'
							+ '<div style="text-align:center;flex:1;"><div style="font-size:20px;font-weight:700;color:var(--ecomai-gray-400);line-height:1;" id="tag-untagged-count">' + fmt( tUntagged ) + '</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;">Untagged</div></div>'
							+ '<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>'
							+ '<div style="text-align:center;flex:1;"><div style="font-size:20px;font-weight:700;color:var(--ecomai-success);line-height:1;" id="tag-coverage-pct">' + ( tTotal > 0 ? Math.round( ( tTagged / tTotal ) * 100 ) : 0 ) + '%</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;">Coverage</div></div>'
							+ '</div>'
							+ '<div class="ecomai-tag-bars" id="tag-dist-bars">' + barsHtml + '</div>';
					}
					if ( tagEmpty ) tagEmpty.style.display = 'none';
				}

				// --- Sentiment Distribution ---
				var sentBody  = document.getElementById( 'sentiment-dist-body' );
				var sentBars  = document.getElementById( 'sentiment-dist-bars' );
				var sentEmpty = document.getElementById( 'sentiment-dist-empty' );
				var sentDist  = s.sentiment_distribution || {};
				var sentTotal = 0;
				var sentMeta  = {
					positive:   { label: 'Positive',   color: '#10b981', icon: '😊' },
					neutral:    { label: 'Neutral',    color: '#6b7280', icon: '😐' },
					negative:   { label: 'Negative',   color: '#f59e0b', icon: '😟' },
					frustrated: { label: 'Frustrated', color: '#ef4444', icon: '😡' }
				};
				[ 'positive', 'neutral', 'negative', 'frustrated' ].forEach( function( k ) {
					sentTotal += parseInt( sentDist[k] ) || 0;
				});

				if ( sentTotal > 0 && sentBody ) {
					setText( 'sentiment-total-count', fmt( sentTotal ) );
					var positivePct = Math.round( ( ( parseInt( sentDist.positive ) || 0 ) / sentTotal ) * 100 );
					setText( 'sentiment-positive-pct', positivePct + '%' );

					// Find dominant
					var domKey = 'neutral', domVal = 0;
					[ 'positive', 'neutral', 'negative', 'frustrated' ].forEach( function( k ) {
						var v = parseInt( sentDist[k] ) || 0;
						if ( v > domVal ) { domVal = v; domKey = k; }
					});
					setText( 'sentiment-dominant-icon', sentMeta[domKey].icon );
					setText( 'sentiment-dominant-label', sentMeta[domKey].label );
					var domIconEl = document.getElementById( 'sentiment-dominant-icon' );
					if ( domIconEl ) domIconEl.style.color = sentMeta[domKey].color;

					var sentHtml = '';
					[ 'positive', 'neutral', 'negative', 'frustrated' ].forEach( function( k ) {
						var cnt = parseInt( sentDist[k] ) || 0;
						var pct = Math.round( ( cnt / sentTotal ) * 100 );
						var m   = sentMeta[k];
						sentHtml += '<div class="ecomai-tag-bar-row">'
							+ '<span class="ecomai-tag-bar-icon">' + m.icon + '</span>'
							+ '<span class="ecomai-tag-bar-label">' + escHtml( m.label ) + '</span>'
							+ '<div class="ecomai-tag-bar-track"><div class="ecomai-tag-bar-fill" style="width:' + pct + '%;background:' + m.color + ';"></div></div>'
							+ '<span class="ecomai-tag-bar-count">' + cnt + ' (' + pct + '%)</span>'
							+ '</div>';
					});

					if ( sentBars ) {
						sentBars.innerHTML = sentHtml;
					} else {
						sentBody.innerHTML =
							'<div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;padding:10px 14px;background:var(--ecomai-gray-50);border-radius:8px;">'
							+ '<div style="text-align:center;flex:1;"><div style="font-size:20px;font-weight:700;color:var(--ecomai-primary);line-height:1;" id="sentiment-total-count">' + fmt( sentTotal ) + '</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;">Analyzed</div></div>'
							+ '<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>'
							+ '<div style="text-align:center;flex:1;"><div style="font-size:20px;font-weight:700;color:' + sentMeta[domKey].color + ';line-height:1;" id="sentiment-dominant-icon">' + sentMeta[domKey].icon + '</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;" id="sentiment-dominant-label">' + sentMeta[domKey].label + '</div></div>'
							+ '<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>'
							+ '<div style="text-align:center;flex:1;"><div style="font-size:20px;font-weight:700;color:var(--ecomai-success);line-height:1;" id="sentiment-positive-pct">' + positivePct + '%</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;">Positive</div></div>'
							+ '</div>'
							+ '<div class="ecomai-sentiment-bars" id="sentiment-dist-bars">' + sentHtml + '</div>';
					}
					if ( sentEmpty ) sentEmpty.style.display = 'none';
				}

				// --- Conversation Insights ---
				if ( s.conversation_insights ) {
					var ci       = s.conversation_insights;
					var ciBody   = document.getElementById( 'insights-card-body' );
					var ciList   = document.getElementById( 'insights-list' );
					var ciEmpty  = document.getElementById( 'insights-empty' );
					var ciMatrix = document.getElementById( 'insights-matrix' );

					// Render insight alerts (clickable bubbles with a × dismiss button)
					if ( ci.insights && ci.insights.length > 0 && ciBody ) {
						var insHtml = '';
						ci.insights.forEach( function( ins ) {
							var hasLink  = ins.filter_url && ins.filter_url.length > 0;
							var itemCls  = 'ecomai-insight-item ecomai-insight-' + escHtml( ins.type ) + ( hasLink ? ' ecomai-insight-item--linked' : '' );
							var linkAttr = hasLink ? ' data-filter-url="' + escHtml( ins.filter_url ) + '" tabindex="0" role="link"' : '';
							insHtml += '<div class="' + itemCls + '"' + linkAttr + '>'
								+ '<span class="ecomai-insight-icon">' + escHtml( ins.icon ) + '</span>'
								+ '<span class="ecomai-insight-text">' + escHtml( ins.text ) + '</span>'
								+ '<button type="button" class="ecomai-insight-close" aria-label="Dismiss this insight" title="Dismiss (will reappear on refresh)">×</button>'
								+ '</div>';
						});
						if ( ciList ) {
							ciList.innerHTML = insHtml;
							ciList.style.display = '';
						} else {
							// First time: insert list before matrix or at top
							var listEl = document.createElement( 'div' );
							listEl.className = 'ecomai-insights-list';
							listEl.id = 'insights-list';
							listEl.innerHTML = insHtml;
							ciBody.insertBefore( listEl, ciBody.firstChild );
						}
						if ( ciEmpty ) ciEmpty.style.display = 'none';
					} else if ( ciBody ) {
						if ( ciList ) ciList.style.display = 'none';
						if ( ciEmpty ) {
							ciEmpty.style.display = '';
						} else if ( ! ciMatrix ) {
							// No insights and no matrix — show empty state
							ciBody.innerHTML = '<div class="ecomai-insights-empty" id="insights-empty">'
								+ '<svg width="36" height="36" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="display:block;margin:0 auto 8px;opacity:0.4;"><path d="M12 2a7 7 0 0 1 7 7c0 2.38-1.19 4.47-3 5.74V17a1 1 0 0 1-1 1H9a1 1 0 0 1-1-1v-2.26C6.19 13.47 5 11.38 5 9a7 7 0 0 1 7-7z"></path><line x1="9" y1="21" x2="15" y2="21"></line><line x1="10" y1="24" x2="14" y2="24"></line></svg>'
								+ '<p>Not enough data for insights yet.</p></div>';
						}
					}

					// Render tag×sentiment matrix
					if ( ci.tag_sentiment_matrix && Object.keys( ci.tag_sentiment_matrix ).length > 0 ) {
						var tagLabelsMap  = { billing:'Billing', shipping:'Shipping', product_qa:'Product Q&A', returns:'Returns', technical:'Technical', order_status:'Order Status', after_sale:'After Sale', general:'General' };
						var sentKeysOrder = [ 'positive', 'neutral', 'negative', 'frustrated' ];
						var smLocal = {
							positive:   { label: 'Positive',   color: '#10b981', icon: '\uD83D\uDE0A' },
							neutral:    { label: 'Neutral',    color: '#6b7280', icon: '\uD83D\uDE10' },
							negative:   { label: 'Negative',   color: '#f59e0b', icon: '\uD83D\uDE1F' },
							frustrated: { label: 'Frustrated', color: '#ef4444', icon: '\uD83D\uDE21' }
						};

						var matHtml = '<table class="ecomai-matrix-table" data-ecomai-fit="off"><thead><tr><th>Topic</th>';
						sentKeysOrder.forEach( function( sk ) {
							matHtml += '<th style="text-align:center;">' + escHtml( smLocal[sk].label ) + '</th>';
						});
						matHtml += '<th style="text-align:center;">Total</th><th style="text-align:center;">Health</th></tr></thead><tbody>';

						Object.keys( ci.tag_sentiment_matrix ).forEach( function( tagKey ) {
							var sd = ci.tag_sentiment_matrix[ tagKey ];
							var total = sd.total || 0;
							var negPct = total > 0 ? Math.round( ( ( ( sd.negative || 0 ) + ( sd.frustrated || 0 ) ) / total ) * 100 ) : 0;
							var healthIcon = negPct >= 50 ? '\uD83D\uDD34' : ( negPct >= 25 ? '\uD83D\uDFE1' : '\uD83D\uDFE2' );
							var tagLabel = tagLabelsMap[ tagKey ] || tagKey.replace( /_/g, ' ' );

							matHtml += '<tr><td><strong>' + escHtml( tagLabel ) + '</strong></td>';
							sentKeysOrder.forEach( function( sk ) {
								var cnt = sd[ sk ] || 0;
								if ( cnt > 0 ) {
									matHtml += '<td style="text-align:center;"><span class="ecomai-matrix-cell" style="background:' + smLocal[sk].color + '20;color:' + smLocal[sk].color + ';">' + cnt + '</span></td>';
								} else {
									matHtml += '<td style="text-align:center;"><span style="color:var(--ecomai-gray-300);">\u2014</span></td>';
								}
							});
							matHtml += '<td style="text-align:center;font-weight:600;">' + total + '</td>';
							matHtml += '<td style="text-align:center;">' + healthIcon + '</td></tr>';
						});
						matHtml += '</tbody></table>';

						if ( ciMatrix ) {
							ciMatrix.innerHTML = matHtml;
						} else {
							var matWrap = document.createElement( 'div' );
							matWrap.style.marginTop = '20px';
							matWrap.innerHTML = '<h4 style="font-size:13px;font-weight:600;color:var(--ecomai-gray-700);margin:0 0 12px;">Topic \u00D7 Sentiment Matrix</h4>'
								+ '<div class="ecomai-matrix-wrap" id="insights-matrix">' + matHtml + '</div>';
							ciBody.appendChild( matWrap );
						}
					}
				}

				// --- Hourly Chat Heatmap ---
				if ( s.hourly_heatmap ) {
					renderDashHeatmap( s.hourly_heatmap, s.heatmap_col_labels );
				}

				// --- Revenue Impact (synced with global period) ---
				if ( s.revenue_stats ) {
					revData = s.revenue_stats;
					renderRevPeriod( revData, currentPeriod );
				}

				// --- Timestamp ---
				updateTimestamp();
			})
			.catch( function( err ) {
				console.warn( '[ECOMAI Dashboard] Refresh failed:', err );
			});
	}

	// --- Hourly Heatmap Renderer ---
	// Uses period-aware date columns from heatmap_col_labels (array of
	// {short, month, full, date} objects) and the wrap+spacer DOM structure so
	// day labels align with the columns above.
	function renderDashHeatmap( data, colLabels ) {
		var body  = document.getElementById( 'dash-heatmap-body' );
		var grid  = document.getElementById( 'dash-heatmap-grid' );
		var empty = document.getElementById( 'dash-heatmap-empty' );
		if ( ! body ) return;

		if ( ! data || ! data.length ) {
			if ( grid )  grid.style.display = 'none';
			if ( empty ) empty.style.display = '';
			return;
		}

		// Tolerate missing labels (legacy backend).
		var labels = ( colLabels && colLabels.length ) ? colLabels : [];
		if ( ! labels.length ) {
			// Synthesize 7 weekday placeholders so the renderer doesn't blank.
			['Mon','Tue','Wed','Thu','Fri','Sat','Sun'].forEach( function( d ) {
				labels.push({ short: d, month: '', full: d, date: '' });
			});
		}
		var numCols = labels.length;

		// Build lookup + find max/peak.
		var lookup = {};
		var maxCount = 1;
		var totalChats = 0;
		var peakHour = 0, peakCol = 0, peakVal = 0;
		data.forEach( function( item ) {
			var cnt = parseInt( item.count ) || 0;
			lookup[ item.hour + '-' + item.day ] = cnt;
			if ( cnt > maxCount ) maxCount = cnt;
			if ( cnt > peakVal ) { peakVal = cnt; peakHour = parseInt( item.hour ); peakCol = parseInt( item.day ); }
			totalChats += cnt;
		});

		var startHour = 6, endHour = 23;

		// Today ISO for highlight.
		var now = new Date( serverNow * 1000 );
		var todayIso = now.getUTCFullYear() + '-' +
			String( now.getUTCMonth() + 1 ).padStart(2,'0') + '-' +
			String( now.getUTCDate() ).padStart(2,'0');

		// Update summary stats.
		var peakLabel = ( labels[ peakCol ] && labels[ peakCol ].full ) ? labels[ peakCol ].full : '\u2014';
		setText( 'hm-total-chats', fmt( totalChats ) );
		setText( 'hm-peak-time', ( peakHour < 10 ? '0' : '' ) + peakHour + ':00' );
		setText( 'hm-peak-day', peakLabel );

		// Label thinning.
		var showEvery = numCols > 60 ? 7 : ( numCols > 30 ? 3 : 1 );

		// Build wrap pattern HTML.
		var html = '<div class="ecomai-dash-heatmap-wrap">';
		// Row 1: hour labels + heatmap cells.
		html += '<div class="ecomai-dash-heatmap-row">';
		html += '<div class="ecomai-dash-heatmap-labels">';
		for ( var h = startHour; h <= endHour; h++ ) {
			html += '<span>' + ( h < 10 ? '0' : '' ) + h + '</span>';
		}
		html += '</div>';
		html += '<div class="ecomai-dash-heatmap">';
		for ( var d = 0; d < numCols; d++ ) {
			var lbl = labels[ d ];
			var labelFull = ( lbl && lbl.full ) ? lbl.full : '';
			var isTodayCol = ( lbl && lbl.date && lbl.date === todayIso );
			var colCls = 'ecomai-dash-heatmap-col' + ( isTodayCol ? ' ecomai-dash-heatmap-col--today' : '' );
			html += '<div class="' + colCls + '">';
			for ( var hr = startHour; hr <= endHour; hr++ ) {
				var cnt = lookup[ hr + '-' + d ] || 0;
				var level = 0;
				if ( cnt > 0 ) {
					var pct = cnt / maxCount;
					if ( pct <= 0.2 ) level = 1;
					else if ( pct <= 0.4 ) level = 2;
					else if ( pct <= 0.6 ) level = 3;
					else if ( pct <= 0.8 ) level = 4;
					else level = 5;
				}
				html += '<div class="ecomai-dash-heatmap-cell h' + level + '" title="' + escHtml( labelFull ) + ' ' + ( hr < 10 ? '0' : '' ) + hr + ':00 \u2014 ' + cnt + ' chats"></div>';
			}
			html += '</div>';
		}
		html += '</div>'; // close .ecomai-dash-heatmap
		html += '</div>'; // close row 1

		// Row 2: spacer + day labels.
		html += '<div class="ecomai-dash-heatmap-row">';
		html += '<div class="ecomai-dash-heatmap-labels-spacer" aria-hidden="true"></div>';
		html += '<div class="ecomai-dash-heatmap-day-labels">';
		labels.forEach( function( l, idx ) {
			var short  = ( l && l.short ) ? l.short : '';
			var month  = ( l && l.month ) ? l.month : '';
			var isTodayCol = ( l && l.date && l.date === todayIso );
			var alwaysShow = ( idx === 0 ) || ( idx === numCols - 1 ) || isTodayCol || ( String( short ) === '1' );
			var visible = alwaysShow || ( idx % showEvery === 0 );
			var inner   = visible ? escHtml( short ) : '';
			if ( visible && String( short ) === '1' && month ) {
				inner = escHtml( short ) + '<sub>' + escHtml( month ) + '</sub>';
			}
			var styleAttr = isTodayCol ? ' style="font-weight:700;color:var(--ecomai-primary);"' : '';
			html += '<span' + styleAttr + '>' + inner + '</span>';
		});
		html += '</div>'; // close .ecomai-dash-heatmap-day-labels
		html += '</div>'; // close row 2
		html += '</div>'; // close .ecomai-dash-heatmap-wrap

		if ( grid ) {
			grid.innerHTML = html;
			grid.style.display = '';
		} else {
			// First time: build the full card body with summary + grid + legend.
			var summaryHtml = '<div style="display:flex;align-items:center;gap:12px;margin-bottom:14px;padding:10px 14px;background:var(--ecomai-gray-50);border-radius:8px;">'
				+ '<div style="text-align:center;flex:1;"><div style="font-size:18px;font-weight:700;color:var(--ecomai-primary);line-height:1;" id="hm-total-chats">' + fmt( totalChats ) + '</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;">Total Chats</div></div>'
				+ '<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>'
				+ '<div style="text-align:center;flex:1;"><div style="font-size:18px;font-weight:700;color:var(--ecomai-warning,#f59e0b);line-height:1;" id="hm-peak-time">' + ( peakHour < 10 ? '0' : '' ) + peakHour + ':00</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;">Peak Hour</div></div>'
				+ '<div style="width:1px;height:30px;background:var(--ecomai-gray-200);"></div>'
				+ '<div style="text-align:center;flex:1;"><div style="font-size:18px;font-weight:700;color:var(--ecomai-success);line-height:1;" id="hm-peak-day">' + escHtml( peakLabel ) + '</div><div style="font-size:10px;color:var(--ecomai-gray-400);text-transform:uppercase;letter-spacing:0.5px;">Busiest Day</div></div>'
				+ '</div>';

			var legendHtml = '<div class="ecomai-dash-heatmap-legend">'
				+ '<span>Less</span>'
				+ '<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-gray-100);"></div>'
				+ '<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-1, #c7d2fe);"></div>'
				+ '<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-2, #a5b4fc);"></div>'
				+ '<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-3, #818cf8);"></div>'
				+ '<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-4, #6366f1);"></div>'
				+ '<div class="ecomai-dash-heatmap-legend-cell" style="background:var(--ecomai-chart-heatmap-5, #4f46e5);"></div>'
				+ '<span>More</span></div>';

			body.innerHTML = summaryHtml + '<div id="dash-heatmap-grid">' + html + '</div>' + legendHtml;
		}
		if ( empty ) empty.style.display = 'none';
		thinAllLabels();
	}

	// --- Global Period Selector ---
	document.querySelectorAll( '.ecomai-period-btn' ).forEach( function( btn ) {
		btn.addEventListener( 'click', function() {
			document.querySelectorAll( '.ecomai-period-btn' ).forEach( function( b ) { b.classList.remove( 'active' ); } );
			btn.classList.add( 'active' );
			currentPeriod = btn.dataset.period;

			// Immediate refresh with new period
			refreshDashboard();
		});
	});

	// --- Conversation Insights: dismiss + click-to-filter ---
	// Delegated handler on document so it survives JS rebuilds of the
	// insights list (which destroys/recreates inner nodes on every period
	// change). Two click paths:
	//   1) × close button → hide the bubble in-page only. Refreshing the
	//      page brings it back — dismissal is intentionally session-only
	//      so an admin coming back later sees the full picture again.
	//   2) bubble itself (when it carries data-filter-url) → navigate to
	//      the conversations page with the appropriate filter applied.
	document.addEventListener( 'click', function( e ) {
		// Close button takes priority — stop propagation so the parent
		// bubble's click-to-navigate doesn't also fire.
		var closeBtn = e.target.closest && e.target.closest( '.ecomai-insight-close' );
		if ( closeBtn ) {
			e.preventDefault();
			e.stopPropagation();
			var item = closeBtn.closest( '.ecomai-insight-item' );
			if ( item ) { item.style.display = 'none'; }
			return;
		}
		// Bubble click — navigate if filter_url is present.
		var bubble = e.target.closest && e.target.closest( '.ecomai-insight-item--linked' );
		if ( bubble && bubble.dataset.filterUrl ) {
			window.location.href = bubble.dataset.filterUrl;
		}
	});

	// Keyboard accessibility — Enter / Space on focused linked bubble.
	document.addEventListener( 'keydown', function( e ) {
		if ( e.key !== 'Enter' && e.key !== ' ' ) return;
		var bubble = e.target.closest && e.target.closest( '.ecomai-insight-item--linked' );
		if ( bubble && bubble.dataset.filterUrl ) {
			e.preventDefault();
			window.location.href = bubble.dataset.filterUrl;
		}
	});

	// --- Export: CSV ---
	var csvBtn = document.getElementById( 'ecomai-dash-export-csv-btn' );
	if ( csvBtn ) {
		csvBtn.addEventListener( 'click', function() {
			var url = cfg.ajax_url + '?action=ecomai_export_dashboard_csv&nonce=' + encodeURIComponent( cfg.nonce ) + '&period=' + encodeURIComponent( currentPeriod );
			window.location.href = url;
		});
	}

	// --- Export: PDF (Print) ---
	var pdfBtn = document.getElementById( 'ecomai-export-pdf-btn' );
	if ( pdfBtn ) {
		pdfBtn.addEventListener( 'click', function() {
			// Set the print period stamp
			var labels = { '7d': '7 Days', '30d': '30 Days', 'all': 'All Time' };
			var stamp = document.getElementById( 'ecomai-print-period-stamp' );
			if ( stamp ) {
				stamp.textContent = 'Period: ' + labels[ currentPeriod ] + ' — Generated: ' + new Date().toLocaleString();
			}
			window.print();
		});
	}

	// Set initial labels and timestamp
	updatePeriodLabels();
	updateTimestamp();

	// Kick off an immediate refresh to populate KPI deltas, sparklines, anomalies, and actionables.
	refreshDashboard();

	// Start auto-refresh every 60 seconds
	refreshTimer = setInterval( refreshDashboard, REFRESH_INTERVAL );

	// Pause when tab is hidden to save resources, refresh immediately when visible
	document.addEventListener( 'visibilitychange', function() {
		if ( document.visibilityState === 'hidden' ) {
			if ( refreshTimer ) {
				clearInterval( refreshTimer );
				refreshTimer = null;
			}
		} else {
			refreshDashboard();
			refreshTimer = setInterval( refreshDashboard, REFRESH_INTERVAL );
		}
	});
});
<?php ECOMAI_Assets::print_captured_script( 'ecomai-dashboard-script' ); ?>
