<?php
/**
 * AI Assistant — Agent dashboard widgets.
 *
 * Registers two WordPress dashboard widgets (wp-admin/index.php) for the
 * people who answer customers. Together they show what needs an answer
 * without opening the plugin's own admin pages.
 *
 *   1. "Live Inbox" — action-oriented: an urgent strip that surfaces long
 *      waits, and a combined queue of the customers waiting for a person +
 *      the conversations the current user has taken over, each row
 *      deep-linkable straight into the takeover UI on the Conversations page.
 *
 *   2. "Today at a Glance" — informational: a two-column layout showing
 *      the current user's own figures (conversations handled, avg first-
 *      response time, satisfaction average, chat-attributed revenue if WC
 *      is active) on the left, and the three most recent customer ratings
 *      on the right.
 *
 * Both widgets are visible to users who may handle conversations
 * (`ECOMAI_Admin::can_handle_conversations()`).
 *
 * The widgets sit in WordPress's normal dashboard grid, where each user can
 * move or hide them like any other widget.
 *
 * Live Inbox auto-refreshes every 20s (matches the existing agent-polling
 * cadence). Today at a Glance refreshes every 2 min. Both refreshes are
 * pure AJAX fragment swaps — no full page reload.
 *
 * Timezone: all datetimes rendered by this class assume `blocked_at`-style
 * GMT storage in the DB and format via `wp_date()` so the site's configured
 * timezone is honored.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Agent_Dashboard_Widgets
 */
class ECOMAI_Agent_Dashboard_Widgets {

	const WIDGET_ID_INBOX  = 'ecomai_live_inbox';
	const WIDGET_ID_GLANCE = 'ecomai_today_glance';

	/**
	 * Hook into wp_dashboard_setup + AJAX + assets.
	 */
	public function __construct() {
		add_action( 'wp_dashboard_setup', array( $this, 'register_widgets' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_assets' ) );
		// Fragment refreshes.
		add_action( 'wp_ajax_ecomai_agent_dash_refresh', array( $this, 'ajax_refresh' ) );

		// Tag the admin <body> so the widget knows whether WP is using a dark
		// admin color scheme (midnight / ectoplasm / etc) vs a light one.
		// Without this, the widget defaulted to OS prefers-color-scheme which
		// produced dark cards on a light WP admin.
		add_filter( 'admin_body_class', array( $this, 'tag_admin_body_class' ) );
	}

	/**
	 * Append `ecomai-admin-dark` to the admin body class when WP's chosen admin
	 * color scheme is one of the dark variants. The dashboard widget CSS keys
	 * its dark-mode overrides off this class.
	 */
	public function tag_admin_body_class( $classes ) {
		$scheme = get_user_option( 'admin_color' );
		$dark   = array( 'midnight', 'ectoplasm', 'ocean', 'coffee' );
		if ( in_array( $scheme, $dark, true ) ) {
			$classes .= ' ecomai-admin-dark';
		}
		return $classes;
	}

	/**
	 * Register both widgets. Gated by can_handle_conversations so regular
	 * editors / subscribers / customers never see them.
	 */
	public function register_widgets() {
		if ( ! $this->can_see() ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID_INBOX,
			__( 'AI Assistant — Live Inbox', 'neoadaptive-ai-support' ),
			array( $this, 'render_inbox' )
		);

		wp_add_dashboard_widget(
			self::WIDGET_ID_GLANCE,
			__( 'AI Assistant — Today at a Glance', 'neoadaptive-ai-support' ),
			array( $this, 'render_glance' )
		);
	}

	/**
	 * Enqueue the tiny JS snippet that reparents our two widgets into a
	 * dedicated full-width row at the top of the dashboard, plus the CSS
	 * that styles that row. Scoped to the dashboard screen + allowed users.
	 *
	 * @param string $hook Current admin page hook.
	 */
	public function enqueue_assets( $hook ) {
		if ( 'index.php' !== $hook || ! $this->can_see() ) {
			return;
		}
		// Style and script files of the two widgets, on the dashboard screen only.
		wp_enqueue_style( 'ecomai-agent-dashboard-widgets', ECOMAI_PLUGIN_URL . 'admin/assets/agent-dashboard-widgets.css', array( 'dashboard' ), ECOMAI_VERSION );
		wp_enqueue_script( 'ecomai-agent-dashboard-widgets', ECOMAI_PLUGIN_URL . 'admin/assets/agent-dashboard-widgets.js', array(), ECOMAI_VERSION, true );
		wp_localize_script( 'ecomai-agent-dashboard-widgets', 'ecomaiAgentDash', array( 'nonce' => wp_create_nonce( 'ecomai_agent_dash' ) ) );
	}


	/* =========================================================
	 * Render callbacks.
	 * ========================================================= */

	/**
	 * Render the Live Inbox widget shell. Actual content is injected
	 * via AJAX on page ready, but we pre-render a first pass server-
	 * side so there's no blank flash before JS boots.
	 */
	public function render_inbox() {
		echo '<div class="ecomai-ad ecomai-ad-inbox" id="ecomai-agent-inbox-body">';
		echo wp_kses( $this->render_inbox_body(), ECOMAI_Assets::allowed_html() );
		echo '</div>';
	}

	/**
	 * Render the Today at a Glance widget shell. Same pattern as inbox.
	 */
	public function render_glance() {
		echo '<div class="ecomai-ad ecomai-ad-glance-wrap" id="ecomai-agent-glance-body">';
		echo wp_kses( $this->render_glance_body(), ECOMAI_Assets::allowed_html() );
		echo '</div>';
	}

	/* =========================================================
	 * AJAX endpoints.
	 * ========================================================= */

	/**
	 * Return the HTML fragment for a given widget part. Keeps the JS
	 * swap logic trivial — just read response text and stuff it into
	 * the container div. Called every 20s (inbox) and 120s (glance).
	 */
	public function ajax_refresh() {
		check_ajax_referer( 'ecomai_agent_dash', 'nonce' );

		if ( ! $this->can_see() ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}

		$part = isset( $_POST['part'] ) ? sanitize_key( wp_unslash( $_POST['part'] ) ) : '';

		if ( 'inbox' === $part ) {
			echo wp_kses( $this->render_inbox_body(), ECOMAI_Assets::allowed_html() );
		} elseif ( 'glance' === $part ) {
			echo wp_kses( $this->render_glance_body(), ECOMAI_Assets::allowed_html() );
		} else {
			wp_die( '', '', array( 'response' => 400 ) );
		}
		wp_die();
	}

	/* =========================================================
	 * Body renderers (used both on first render + on AJAX refresh).
	 * ========================================================= */

	/**
	 * Build the full Live Inbox body: urgent strip, queue, footer.
	 */
	private function render_inbox_body() {
		$wp_user_id = get_current_user_id();
		$conv_url   = admin_url( 'admin.php?page=ecomai-conversations' );

		$pending     = $this->get_pending_escalations( 8 );
		$mine        = $this->get_my_active_conversations( $wp_user_id, 8 );
		$oldest_wait = $this->oldest_pending_wait_seconds( $pending );

		$queue_rows = array();
		foreach ( $pending as $row ) {
			$queue_rows[] = $this->build_queue_row_pending( $row );
		}
		foreach ( $mine as $row ) {
			$queue_rows[] = $this->build_queue_row_active( $row );
		}

		ob_start();

		/** Filters the HTML of a notice shown at the top of the plugin's WordPress dashboard widgets. */
		echo wp_kses( (string) apply_filters( 'ecomai_widget_notice_html', '' ), ECOMAI_Assets::allowed_html() );

		/**
		 * Filters the HTML shown at the top of the Live Inbox widget.
		 *
		 * @param string $html HTML.
		 */
		echo wp_kses( (string) apply_filters( 'ecomai_live_inbox_header', '' ), ECOMAI_Assets::allowed_html() );

		// --- Urgent strip: only shown when something genuinely needs attention. ---
		/**
		 * Filters the urgent strip of the Live Inbox widget.
		 *
		 * @param array|null $alert   level (suffix of the strip's CSS class), icon, text; null for none.
		 * @param array      $pending Conversations waiting for a person.
		 * @param array      $mine    Conversations the current user is handling.
		 */
		$alert = apply_filters( 'ecomai_live_inbox_alert', $this->compute_urgent_alert( $pending, $oldest_wait ), $pending, $mine );
		$alert = ( is_array( $alert ) && isset( $alert['level'], $alert['icon'], $alert['text'] ) ) ? $alert : null;
		if ( $alert ) {
			?>
			<div class="ecomai-ad-alert ecomai-ad-alert--<?php echo esc_attr( $alert['level'] ); ?>">
				<span class="ecomai-ad-alert-icon" aria-hidden="true"><?php echo esc_html( $alert['icon'] ); ?></span>
				<span><?php echo esc_html( $alert['text'] ); ?></span>
			</div>
			<?php
		}

		// --- Queue. ---
		if ( $queue_rows ) {
			echo '<div class="ecomai-ad-queue">';
			foreach ( $queue_rows as $html ) {
				echo wp_kses( $html, ECOMAI_Assets::allowed_html() );
			}
			echo '</div>';
		} else {
			?>
			<div class="ecomai-ad-empty">
				<span class="ecomai-ad-empty-icon" aria-hidden="true">🎉</span>
				<?php esc_html_e( 'Inbox zero — no conversations need you right now.', 'neoadaptive-ai-support' ); ?>
			</div>
			<?php
		}

		// --- Footer. ---
		$handling_count = count( $mine );
		$queue_count    = count( $pending );
		?>
		<div class="ecomai-ad-footer">
			<span>
				<?php
				printf(
					/* translators: 1: number of active conversations I'm handling, 2: number of pending escalations */
					esc_html( _n( 'Handling %1$d · %2$d pending', 'Handling %1$d · %2$d pending', $handling_count + $queue_count, 'neoadaptive-ai-support' ) ),
					(int) $handling_count,
					(int) $queue_count
				);
				?>
			</span>
			<a href="<?php echo esc_url( $conv_url ); ?>"><?php esc_html_e( 'Open full Inbox →', 'neoadaptive-ai-support' ); ?></a>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Build a queue row for an unassigned escalation ("someone needs help").
	 *
	 * @param array $conv Associative row from ecomai_conversations.
	 * @return string HTML.
	 */
	private function build_queue_row_pending( $conv ) {
		$conv_url = admin_url( 'admin.php?page=ecomai-conversations' );
		$who      = $this->format_customer_label( $conv );
		$snippet  = $this->last_user_message_snippet( $conv );
		// updated_at is site-local (current_time('mysql')); convert to GMT to compare.
		$gmt      = get_gmt_from_date( (string) $conv['updated_at'] );
		$wait_ts  = $gmt ? strtotime( $gmt . ' UTC' ) : 0;
		$wait_sec = $wait_ts ? max( 0, time() - $wait_ts ) : 0;
		$wait_cls = $wait_sec >= ( 15 * MINUTE_IN_SECONDS ) ? 'ecomai-ad-queue-wait--urgent'
			: ( $wait_sec >= ( 5 * MINUTE_IN_SECONDS ) ? 'ecomai-ad-queue-wait--warn' : '' );
		$takeover_url = add_query_arg(
			array( 'takeover' => (int) $conv['id'], '_ecomai_to' => wp_create_nonce( 'ecomai_takeover_' . (int) $conv['id'] ) ),
			$conv_url
		);

		ob_start();
		?>
		<div class="ecomai-ad-queue-row">
			<span class="ecomai-ad-queue-dot ecomai-ad-queue-dot--pending" aria-hidden="true"></span>
			<div class="ecomai-ad-queue-main">
				<div class="ecomai-ad-queue-who"><?php echo esc_html( $who ); ?></div>
				<div class="ecomai-ad-queue-snippet"><?php echo esc_html( $snippet ); ?></div>
			</div>
			<span class="ecomai-ad-queue-wait <?php echo esc_attr( $wait_cls ); ?>">
				<?php
				/* translators: %s: human-readable wait time, e.g. 3m, 1h 5m */
				printf( esc_html__( 'wait %s', 'neoadaptive-ai-support' ), esc_html( $this->human_duration( $wait_sec ) ) );
				?>
			</span>
			<a class="ecomai-ad-queue-btn" href="<?php echo esc_url( $takeover_url ); ?>">
				<?php esc_html_e( 'Take over', 'neoadaptive-ai-support' ); ?>
			</a>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Build a queue row for a conversation the current user is actively handling.
	 *
	 * @param array $conv Associative row from ecomai_conversations joined with agent_sessions.
	 * @return string HTML.
	 */
	private function build_queue_row_active( $conv ) {
		$conv_url = admin_url( 'admin.php?page=ecomai-conversations' );
		$who      = $this->format_customer_label( $conv );
		$snippet  = $this->last_user_message_snippet( $conv );

		// "Waiting" here means: the last message was from the customer and
		// they haven't had an agent reply yet. We compute it from the messages
		// blob so we can color the row red/amber once the wait gets long.
		$waiting_sec = $this->customer_waiting_seconds( $conv );
		$dot_class   = $waiting_sec > 0 ? 'ecomai-ad-queue-dot--waiting' : 'ecomai-ad-queue-dot--active';
		$wait_cls    = '';
		$wait_label  = '';
		if ( $waiting_sec > 0 ) {
			$wait_cls   = $waiting_sec >= ( 10 * MINUTE_IN_SECONDS ) ? 'ecomai-ad-queue-wait--urgent'
				: ( $waiting_sec >= ( 3 * MINUTE_IN_SECONDS ) ? 'ecomai-ad-queue-wait--warn' : '' );
			$wait_label = sprintf(
				/* translators: %s: human-readable wait, e.g. 2m */
				__( 'waiting %s', 'neoadaptive-ai-support' ),
				$this->human_duration( $waiting_sec )
			);
		} else {
			$wait_label = __( 'in progress', 'neoadaptive-ai-support' );
		}

		$continue_url = add_query_arg(
			array( 'takeover' => (int) $conv['id'], '_ecomai_to' => wp_create_nonce( 'ecomai_takeover_' . (int) $conv['id'] ) ),
			$conv_url
		);

		ob_start();
		?>
		<div class="ecomai-ad-queue-row">
			<span class="ecomai-ad-queue-dot <?php echo esc_attr( $dot_class ); ?>" aria-hidden="true"></span>
			<div class="ecomai-ad-queue-main">
				<div class="ecomai-ad-queue-who"><?php echo esc_html( $who ); ?></div>
				<div class="ecomai-ad-queue-snippet"><?php echo esc_html( $snippet ); ?></div>
			</div>
			<span class="ecomai-ad-queue-wait <?php echo esc_attr( $wait_cls ); ?>"><?php echo esc_html( $wait_label ); ?></span>
			<a class="ecomai-ad-queue-btn" href="<?php echo esc_url( $continue_url ); ?>">
				<?php esc_html_e( 'Continue', 'neoadaptive-ai-support' ); ?>
			</a>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Build the full Today at a Glance body.
	 */
	private function render_glance_body() {
		// ecomai_agent_sessions.agent_id stores the WordPress user ID, so all
		// "my stats" queries use get_current_user_id().
		$wp_user_id = get_current_user_id();

		$my      = $this->get_my_today_stats( $wp_user_id );
		$ratings = $this->get_recent_ratings();

		ob_start();

		/** Filters the HTML of a notice shown at the top of the plugin's WordPress dashboard widgets. */
		echo wp_kses( (string) apply_filters( 'ecomai_widget_notice_html', '' ), ECOMAI_Assets::allowed_html() );
		?>
		<div class="ecomai-ad-glance">
			<div class="ecomai-ad-col ecomai-ad-col--me">
				<h4><?php esc_html_e( 'My stats today', 'neoadaptive-ai-support' ); ?></h4>

				<div class="ecomai-ad-kpis">
					<?php echo wp_kses_post( $this->render_kpi_tile(
						__( 'Conversations', 'neoadaptive-ai-support' ),
						(string) $my['conversations'],
						$my['conversations_delta']
					) );
					?>
					<?php echo wp_kses_post( $this->render_kpi_tile(
						__( 'Avg response', 'neoadaptive-ai-support' ),
						$my['avg_response_label'],
						null,
						$my['avg_response_sub']
					) );
					?>
					<?php echo wp_kses_post( $this->render_kpi_tile(
						__( 'Satisfaction', 'neoadaptive-ai-support' ),
						$my['csat_label'],
						null,
						$my['csat_sub']
					) );
					?>
					<?php if ( ECOMAI()->woocommerce ) : ?>
						<?php echo wp_kses_post( $this->render_kpi_tile(
							__( 'Chat revenue', 'neoadaptive-ai-support' ),
							$my['revenue_label'],
							null,
							$my['revenue_sub']
						) );
						?>
					<?php else : ?>
						<?php echo wp_kses_post( $this->render_kpi_tile(
							__( 'Messages', 'neoadaptive-ai-support' ),
							(string) $my['messages'],
							null
						) );
						?>
					<?php endif; ?>
				</div>

				<?php if ( $my['spark_values'] ) : ?>
					<div class="ecomai-ad-spark">
						<div class="ecomai-ad-spark-label"><?php esc_html_e( 'Your last 7 days', 'neoadaptive-ai-support' ); ?></div>
						<?php echo wp_kses( $this->build_sparkline_svg( $my['spark_values'] ), ECOMAI_Assets::allowed_html() ); ?>
					</div>
				<?php endif; ?>
			</div>

			<div class="ecomai-ad-col ecomai-ad-col--team">
				<?php
				/**
				 * Filters the HTML shown at the top of the right column of the Today at a Glance widget.
				 *
				 * @param string $html HTML.
				 */
				echo wp_kses( (string) apply_filters( 'ecomai_today_glance_side', '' ), ECOMAI_Assets::allowed_html() );
				?>
				<h4><?php esc_html_e( 'Satisfaction Ratings', 'neoadaptive-ai-support' ); ?></h4>

				<?php if ( ! empty( $ratings ) ) : ?>
					<ul class="ecomai-ad-ratings">
						<?php foreach ( $ratings as $r ) : ?>
							<li>
								<span class="ecomai-ad-rating-stars" aria-label="<?php echo esc_attr( sprintf( /* translators: %d: number */ _n( '%d star', '%d stars', (int) $r['rating'], 'neoadaptive-ai-support' ), (int) $r['rating'] ) ); ?>">
									<?php
									for ( $i = 1; $i <= 5; $i++ ) {
										echo $i <= (int) $r['rating'] ? '★' : wp_kses( '<span class="ecomai-ad-rating-stars--empty">★</span>', ECOMAI_Assets::allowed_html() );
									}
									?>
								</span>
								<div class="ecomai-ad-rating-meta">
									<?php
									$who = $r['user_name'] ? $r['user_name'] : ( $r['user_email'] ? $r['user_email'] : __( 'Anonymous', 'neoadaptive-ai-support' ) );
									echo esc_html( $who );
									if ( ! empty( $r['when'] ) ) {
										echo ' · ' . esc_html( $r['when'] );
									}
									?>
								</div>
							</li>
						<?php endforeach; ?>
					</ul>
				<?php else : ?>
					<p class="ecomai-ad-note"><?php esc_html_e( 'No ratings yet. Ratings appear after conversations are closed.', 'neoadaptive-ai-support' ); ?></p>
				<?php endif; ?>
			</div>
		</div>
		<?php

		return (string) ob_get_clean();
	}

	/**
	 * Small KPI tile helper.
	 */
	private function render_kpi_tile( $label, $value, $delta = null, $sub = '' ) {
		$delta_html = '';
		if ( null !== $delta ) {
			$cls   = 'ecomai-ad-kpi-delta--flat';
			$sign  = '±';
			$arrow = '→';
			if ( $delta > 0 ) {
				$cls   = 'ecomai-ad-kpi-delta--up';
				$sign  = '+';
				$arrow = '↑';
			} elseif ( $delta < 0 ) {
				$cls   = 'ecomai-ad-kpi-delta--down';
				$sign  = '';
				$arrow = '↓';
			}
			$delta_html = sprintf(
				'<span class="ecomai-ad-kpi-delta %s">%s%d %s</span>',
				esc_attr( $cls ),
				esc_html( $sign ),
				(int) $delta,
				esc_html( $arrow )
			);
		}
		ob_start();
		?>
		<div class="ecomai-ad-kpi">
			<div class="ecomai-ad-kpi-label"><?php echo esc_html( $label ); ?></div>
			<div class="ecomai-ad-kpi-value"><?php echo esc_html( $value ); ?><?php echo wp_kses( $delta_html, ECOMAI_Assets::allowed_html() ); ?></div>
			<?php if ( $sub ) : ?>
				<div class="ecomai-ad-kpi-sub"><?php echo esc_html( $sub ); ?></div>
			<?php endif; ?>
		</div>
		<?php
		return (string) ob_get_clean();
	}

	/* =========================================================
	 * Data collection.
	 * ========================================================= */

	/**
	 * Get pending/unassigned escalations (status = 'escalated'). Uses the
	 * conversations table as the source of truth rather than the
	 * ecomai_escalation_queue table (a conversation can be escalated without
	 * a row in the queue table).
	 *
	 * @param int $limit Max rows.
	 * @return array<int,array>
	 */
	private function get_pending_escalations( $limit = 8 ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$limit = max( 1, min( 20, (int) $limit ) );

		// Session ids starting with internal_ are reserved for test chats run by staff from the
		// admin area: they are never listed or counted.
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- the LIKE pattern is a fixed literal.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT id, session_id, user_name, user_email, messages, updated_at
				 FROM {$table}
				 WHERE status = 'escalated'
				   AND session_id NOT LIKE 'internal\\_%%'
				 ORDER BY updated_at ASC
				 LIMIT %d",
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
		return $rows ? $rows : array();
	}

	/**
	 * Conversations currently being handled by this agent (active
	 * ecomai_agent_sessions row).
	 *
	 * @param int $wp_user_id WP user ID (== ecomai_agent_sessions.agent_id).
	 * @param int $limit      Max rows.
	 * @return array<int,array>
	 */
	private function get_my_active_conversations( $wp_user_id, $limit = 8 ) {
		if ( ! $wp_user_id ) {
			return array();
		}
		$agent_id = $wp_user_id; // Inline alias keeps the SQL readable below.
		global $wpdb;
		$table    = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$sessions = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$limit    = max( 1, min( 20, (int) $limit ) );

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT c.id, c.session_id, c.user_name, c.user_email, c.messages, c.updated_at, c.status
				 FROM {$table} c
				 INNER JOIN {$sessions} s ON s.conversation_id = c.id
				 WHERE s.agent_id = %d
				   AND s.status = 'active'
				 ORDER BY c.updated_at DESC
				 LIMIT %d",
				$agent_id,
				$limit
			),
			ARRAY_A
		);
		return $rows ? $rows : array();
	}

	/**
	 * Personal stats for "Today at a Glance → My stats today".
	 *
	 * @param int $wp_user_id Current WP user ID (== ecomai_agent_sessions.agent_id).
	 * @return array
	 */
	private function get_my_today_stats( $wp_user_id ) {
		global $wpdb;

		$defaults = array(
			'conversations'        => 0,
			'conversations_delta'  => 0,
			'messages'             => 0,
			'avg_response_label'   => '—',
			'avg_response_sub'     => '',
			'csat_label'           => '—',
			'csat_sub'             => '',
			'revenue_label'        => $this->money( 0 ),
			'revenue_sub'          => '',
			'spark_values'         => array(),
		);

		if ( ! $wp_user_id ) {
			return $defaults;
		}

		$sessions = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$convs    = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		$today     = wp_date( 'Y-m-d' );
		$yesterday = wp_date( 'Y-m-d', strtotime( '-1 day' ) );

		// Conversations handled today vs yesterday (delta badge). Note:
		// taken_over_at is stored in site-local time (WP current_time) per
		// the existing admin takeover flow, so DATE() with a site-TZ "today"
		// is correct here.
		$today_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT conversation_id) FROM {$sessions}
			 WHERE agent_id = %d AND DATE(taken_over_at) = %s",
			$wp_user_id, $today
		) );
		$yesterday_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(DISTINCT conversation_id) FROM {$sessions}
			 WHERE agent_id = %d AND DATE(taken_over_at) = %s",
			$wp_user_id, $yesterday
		) );

		// Average first-response time today, computed by scanning each of
		// today's takeover message blobs and measuring the gap between the
		// session's taken_over_at and the first 'human'-role message after
		// that point. Bounded to today's sessions only, so the scan cost is
		// always small.
		$avg_rt = $this->compute_my_avg_response_today( $wp_user_id, $today );

		// Average satisfaction rating on conversations I've handled today.
		// v2.6.36 — switched from `c.satisfaction_rating` (conv-level,
		// holds only the LATEST rating) to `s.rating` (per-session,
		// stamped by save_satisfaction_rating() per handover since
		// v2.6.35). On conversations with multiple handovers each
		// person's tile reflects only the ratings they earned on their
		// own segments, even after a later rating overwrites the conv
		// column.
		$csat_row = $wpdb->get_row( $wpdb->prepare(
			"SELECT AVG(s.rating) AS avg_rating, COUNT(*) AS rated
			 FROM {$sessions} s
			 WHERE s.agent_id = %d
			   AND s.rating BETWEEN 1 AND 5
			   AND DATE(s.rating_at) = %s",
			$wp_user_id, $today
		), ARRAY_A );

		$csat_avg   = $csat_row && $csat_row['avg_rating'] ? (float) $csat_row['avg_rating'] : 0;
		$csat_rated = $csat_row ? (int) $csat_row['rated'] : 0;

		// Messages on conversations I've handled today (soft fallback metric
		// shown only when WooCommerce isn't active and we don't have a
		// revenue tile to show in its place).
		$msg_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COALESCE(SUM(c.message_count),0) FROM {$convs} c
			 INNER JOIN {$sessions} s ON s.conversation_id = c.id
			 WHERE s.agent_id = %d AND DATE(s.taken_over_at) = %s",
			$wp_user_id, $today
		) );

		// Revenue today attributed to sessions I've been on.
		$revenue_today = 0;
		$orders_today  = 0;
		if ( ECOMAI()->woocommerce && class_exists( 'WooCommerce' ) ) {
			list( $revenue_today, $orders_today ) = $this->revenue_attributed_to_agent_today( $wp_user_id );
		}

		// Sparkline: my conversation count per day, last 7 days.
		$spark = $this->my_spark_values( $wp_user_id );

		return array(
			'conversations'       => $today_count,
			'conversations_delta' => $today_count - $yesterday_count,
			'messages'            => $msg_count,
			'avg_response_label'  => $avg_rt ? $this->human_duration( $avg_rt ) : '—',
			'avg_response_sub'    => $avg_rt ? __( 'first reply', 'neoadaptive-ai-support' ) : __( 'no replies yet', 'neoadaptive-ai-support' ),
			'csat_label'          => $csat_avg ? number_format_i18n( $csat_avg, 1 ) . ' / 5' : '—',
			'csat_sub'            => $csat_rated ? sprintf(
				/* translators: %d: number of ratings */
				_n( '%d rating today', '%d ratings today', $csat_rated, 'neoadaptive-ai-support' ),
				$csat_rated
			) : __( 'No ratings yet today', 'neoadaptive-ai-support' ),
			'revenue_label'       => $this->money( $revenue_today ),
			'revenue_sub'         => $orders_today ? sprintf(
				/* translators: %d: number of orders */
				_n( '%d order', '%d orders', $orders_today, 'neoadaptive-ai-support' ),
				$orders_today
			) : __( 'No orders yet', 'neoadaptive-ai-support' ),
			'spark_values'        => $spark,
		);
	}

	/**
	 * Build a 7-day array of my per-day conversation counts.
	 *
	 * @param int $agent_id WP user ID == ecomai_agent_sessions.agent_id.
	 * @return array<int,int>
	 */
	private function my_spark_values( $agent_id ) {
		global $wpdb;
		$sessions = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		$start = wp_date( 'Y-m-d', strtotime( '-6 days' ) );
		$rows  = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(taken_over_at) AS d, COUNT(DISTINCT conversation_id) AS c
			 FROM {$sessions}
			 WHERE agent_id = %d AND taken_over_at >= %s
			 GROUP BY DATE(taken_over_at)",
			$agent_id, $start . ' 00:00:00'
		), ARRAY_A );

		$by_day = array();
		foreach ( $rows as $r ) {
			$by_day[ $r['d'] ] = (int) $r['c'];
		}

		$out = array();
		for ( $i = 6; $i >= 0; $i-- ) {
			$d     = wp_date( 'Y-m-d', strtotime( '-' . $i . ' days' ) );
			$out[] = isset( $by_day[ $d ] ) ? (int) $by_day[ $d ] : 0;
		}
		return $out;
	}

	/**
	 * Revenue today attributed to orders placed by customers the given
	 * agent handled. HPOS-aware.
	 *
	 * @param int $agent_id WP user ID == ecomai_agent_sessions.agent_id.
	 * @return array{0:float,1:int}  [revenue, order_count]
	 */
	private function revenue_attributed_to_agent_today( $agent_id ) {
		global $wpdb;
		$sessions = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		$session_ids = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT session_id FROM {$sessions}
			 WHERE agent_id = %d AND DATE(taken_over_at) = %s",
			$agent_id,
			wp_date( 'Y-m-d' )
		) );

		if ( ! $session_ids ) {
			return array( 0.0, 0 );
		}

		if ( ! function_exists( 'wc_get_orders' ) ) {
			return array( 0.0, 0 );
		}

		// Lookup via _ecomai_session_id meta. HPOS-aware.
		$using_hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

		$placeholders = implode( ',', array_fill( 0, count( $session_ids ), '%s' ) );
		$today_start  = wp_date( 'Y-m-d 00:00:00' );

		// One %s placeholder per session id; the date comes first in the values.
		$params = array_merge( array( get_gmt_from_date( $today_start ) ), $session_ids );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table names and one %s placeholder per session id.
		if ( $using_hpos ) {
			$rows = $wpdb->get_results( $wpdb->prepare( "
				SELECT o.total_amount AS total, o.id AS order_id
				FROM {$wpdb->prefix}wc_orders o
				INNER JOIN {$wpdb->prefix}wc_orders_meta m
					ON m.order_id = o.id AND m.meta_key = '_ecomai_session_id'
				WHERE o.status IN ('wc-completed','wc-processing','wc-on-hold')
				  AND o.date_created_gmt >= %s
				  AND m.meta_value IN ({$placeholders})
			", $params ), ARRAY_A );
		} else {
			$rows = $wpdb->get_results( $wpdb->prepare( "
				SELECT pm_total.meta_value AS total, p.ID AS order_id
				FROM {$wpdb->posts} p
				INNER JOIN {$wpdb->postmeta} m_session
					ON m_session.post_id = p.ID AND m_session.meta_key = '_ecomai_session_id'
				INNER JOIN {$wpdb->postmeta} pm_total
					ON pm_total.post_id = p.ID AND pm_total.meta_key = '_order_total'
				WHERE p.post_type = 'shop_order'
				  AND p.post_status IN ('wc-completed','wc-processing','wc-on-hold')
				  AND p.post_date_gmt >= %s
				  AND m_session.meta_value IN ({$placeholders})
			", $params ), ARRAY_A );
		}
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		$total = 0.0;
		$count = 0;
		$seen  = array();
		foreach ( $rows as $r ) {
			$oid = (int) $r['order_id'];
			if ( isset( $seen[ $oid ] ) ) {
				continue;
			}
			$seen[ $oid ] = true;
			$total += (float) $r['total'];
			$count++;
		}
		return array( $total, $count );
	}

	/**
	 * The three most recent customer ratings.
	 *
	 * @return array[] rating, user_name, user_email, when.
	 */
	private function get_recent_ratings() {
		global $wpdb;
		$convs = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Three most recent customer ratings (across the whole team).
		$recent = $wpdb->get_results(
			$wpdb->prepare(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
				"SELECT satisfaction_rating, user_name, user_email, satisfaction_feedback_date
				 FROM {$convs}
				 WHERE satisfaction_rating BETWEEN 1 AND 5
				   AND session_id NOT LIKE %s
				 ORDER BY satisfaction_feedback_date DESC
				 LIMIT %d",
				$wpdb->esc_like( 'internal_' ) . '%',
				3
			),
			ARRAY_A
		);

		$ratings = array();
		foreach ( (array) $recent as $row ) {
			$ratings[] = array(
				'rating'     => (int) $row['satisfaction_rating'],
				'user_name'  => (string) $row['user_name'],
				'user_email' => (string) $row['user_email'],
				'when'       => $this->human_when( $row['satisfaction_feedback_date'] ),
			);
		}

		return $ratings;
	}

	/* =========================================================
	 * Small utilities.
	 * ========================================================= */

	/**
	 * May the current user see these widgets?
	 */
	private function can_see() {
		// Same gate as the Conversations screen.
		return class_exists( 'ECOMAI_Admin' ) && ECOMAI_Admin::can_handle_conversations();
	}

	/**
	 * Decide whether to show an urgent strip and what it should say. Picks
	 * the most severe matching condition.
	 *
	 * @return array|null {level: danger|warn|info, icon: string, text: string}
	 */
	private function compute_urgent_alert( $pending, $oldest_wait ) {
		// Danger: anything pending > 10 min (even urgent at 15+).
		if ( ! empty( $pending ) && $oldest_wait >= ( 10 * MINUTE_IN_SECONDS ) ) {
			$count = count( $pending );
			return array(
				'level' => 'danger',
				'icon'  => '🚨',
				'text'  => sprintf(
					/* translators: 1: number of pending customers, 2: oldest wait time */
					_n(
						'%1$d customer has been waiting %2$s — please take over.',
						'%1$d customers waiting, oldest %2$s — please take over.',
						$count,
						'neoadaptive-ai-support'
					),
					$count,
					$this->human_duration( $oldest_wait )
				),
			);
		}

		// Info: pending but nobody urgent yet.
		if ( ! empty( $pending ) ) {
			$count = count( $pending );
			return array(
				'level' => 'info',
				'icon'  => 'ℹ',
				'text'  => sprintf(
					/* translators: %d: number of pending customers */
					_n(
						'%d customer is waiting for an agent.',
						'%d customers waiting for an agent.',
						$count,
						'neoadaptive-ai-support'
					),
					$count
				),
			);
		}

		return null;
	}

	/**
	 * Wait time of the oldest pending escalation, in seconds.
	 *
	 * ecomai_conversations.updated_at is stored via current_time('mysql') (site
	 * local), so we parse with get_gmt_from_date() to compare against time().
	 *
	 * @param array $pending Array of conversation rows.
	 * @return int
	 */
	private function oldest_pending_wait_seconds( $pending ) {
		$oldest = 0;
		foreach ( $pending as $row ) {
			$gmt = get_gmt_from_date( $row['updated_at'] );
			$ts  = $gmt ? strtotime( $gmt . ' UTC' ) : 0;
			if ( ! $ts ) {
				continue;
			}
			$sec = max( 0, time() - $ts );
			if ( $sec > $oldest ) {
				$oldest = $sec;
			}
		}
		return (int) $oldest;
	}

	/**
	 * Compute how long the customer has been waiting for an agent reply
	 * in a takeover conversation. Returns 0 if the last message was from
	 * the agent (nothing to worry about).
	 *
	 * @param array $conv
	 * @return int seconds.
	 */
	private function customer_waiting_seconds( $conv ) {
		$messages = $this->decode_messages( $conv );
		if ( empty( $messages ) ) {
			return 0;
		}
		$last = end( $messages );
		$role = isset( $last['role'] ) ? $last['role'] : '';
		if ( 'user' !== $role ) {
			return 0;
		}
		$ts = isset( $last['timestamp'] ) ? (int) $last['timestamp'] : 0;
		if ( ! $ts ) {
			// updated_at is stored site-local via current_time('mysql').
			$gmt = get_gmt_from_date( (string) $conv['updated_at'] );
			$ts  = $gmt ? strtotime( $gmt . ' UTC' ) : 0;
		}
		return max( 0, time() - $ts );
	}

	/**
	 * Pull the last user-role message body and truncate it to a row-safe
	 * snippet. Falls back to a generic placeholder if nothing usable.
	 */
	private function last_user_message_snippet( $conv ) {
		$messages = $this->decode_messages( $conv );
		if ( empty( $messages ) ) {
			return __( '(no messages)', 'neoadaptive-ai-support' );
		}
		$body = '';
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			if ( ! empty( $messages[ $i ]['role'] ) && 'user' === $messages[ $i ]['role'] ) {
				$body = isset( $messages[ $i ]['content'] ) ? (string) $messages[ $i ]['content'] : '';
				break;
			}
		}
		if ( '' === $body ) {
			$last = end( $messages );
			$body = isset( $last['content'] ) ? (string) $last['content'] : '';
		}
		$body = wp_strip_all_tags( $body );
		$body = preg_replace( '/\s+/', ' ', $body );
		return mb_substr( $body, 0, 70 );
	}

	/**
	 * Pretty customer identifier: name > email > session ID.
	 */
	private function format_customer_label( $conv ) {
		if ( ! empty( $conv['user_name'] ) ) {
			return $conv['user_name'];
		}
		if ( ! empty( $conv['user_email'] ) ) {
			return $conv['user_email'];
		}
		$sid = isset( $conv['session_id'] ) ? $conv['session_id'] : '';
		return $sid ? ( __( 'Guest', 'neoadaptive-ai-support' ) . ' · ' . substr( $sid, 0, 8 ) ) : __( 'Guest', 'neoadaptive-ai-support' );
	}

	/**
	 * Safely decode the messages blob from a conversation row.
	 */
	private function decode_messages( $conv ) {
		if ( empty( $conv['messages'] ) ) {
			return array();
		}
		$m = json_decode( $conv['messages'], true );
		return is_array( $m ) ? $m : array();
	}

	/**
	 * Compute the agent's average first-response time for today. Scans
	 * each takeover session the agent started today and measures the
	 * gap between taken_over_at and the first 'human'-role message that
	 * comes after that point. Returns seconds, or 0 if no data.
	 *
	 * Bounded: only today's sessions, so the message-blob scan is small.
	 *
	 * @param int    $wp_user_id WP user ID == ecomai_agent_sessions.agent_id.
	 * @param string $today       Site-TZ date, "Y-m-d".
	 * @return int Seconds (0 if no eligible sessions).
	 */
	private function compute_my_avg_response_today( $wp_user_id, $today ) {
		global $wpdb;
		$sessions = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$convs    = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		$rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT s.taken_over_at, c.messages
			 FROM {$sessions} s
			 INNER JOIN {$convs} c ON c.id = s.conversation_id
			 WHERE s.agent_id = %d AND DATE(s.taken_over_at) = %s",
			$wp_user_id, $today
		), ARRAY_A );

		if ( ! $rows ) {
			return 0;
		}

		$total = 0;
		$n     = 0;
		foreach ( $rows as $row ) {
			$takeover_ts = ECOMAI_Conversation::site_time_to_unix( $row['taken_over_at'] );
			if ( ! $takeover_ts ) {
				continue;
			}
			$msgs = $this->decode_messages( $row );
			foreach ( $msgs as $m ) {
				if ( empty( $m['role'] ) || 'human' !== $m['role'] ) {
					continue;
				}
				$msg_ts = ! empty( $m['timestamp'] ) ? (int) $m['timestamp'] : 0;
				if ( $msg_ts && $msg_ts >= $takeover_ts ) {
					$delta = $msg_ts - $takeover_ts;
					if ( $delta >= 0 && $delta < DAY_IN_SECONDS ) {
						$total += $delta;
						$n++;
					}
					break; // First human reply is all we need.
				}
			}
		}
		return $n ? (int) round( $total / $n ) : 0;
	}

	/**
	 * Human-readable short duration like "3m", "1h 5m", "45s".
	 */
	private function human_duration( $seconds ) {
		$seconds = (int) $seconds;
		if ( $seconds < 60 ) {
			return $seconds . 's';
		}
		if ( $seconds < HOUR_IN_SECONDS ) {
			return floor( $seconds / 60 ) . 'm';
		}
		$h = floor( $seconds / HOUR_IN_SECONDS );
		$m = floor( ( $seconds % HOUR_IN_SECONDS ) / 60 );
		return $m ? $h . 'h ' . $m . 'm' : $h . 'h';
	}

	/**
	 * "Just now", "5m ago", "2h ago", or a short date if older than a day.
	 * Input is a DB datetime string in the site's local timezone (the
	 * plugin's existing tables use current_time('mysql') to write, which
	 * is site-local). We convert to GMT first, then compare against time().
	 */
	private function human_when( $mysql_datetime ) {
		if ( ! $mysql_datetime ) {
			return '';
		}
		$gmt = get_gmt_from_date( $mysql_datetime );
		$ts  = $gmt ? strtotime( $gmt . ' UTC' ) : 0;
		if ( ! $ts ) {
			return '';
		}
		$diff = time() - $ts;
		if ( $diff < 60 ) {
			return __( 'just now', 'neoadaptive-ai-support' );
		}
		if ( $diff < DAY_IN_SECONDS ) {
			return $this->human_duration( $diff ) . ' ' . __( 'ago', 'neoadaptive-ai-support' );
		}
		return wp_date( 'j M, H:i', $ts );
	}

	/**
	 * Format currency using WooCommerce's helper when available, falling
	 * back to number_format_i18n().
	 */
	private function money( $amount ) {
		if ( function_exists( 'wc_price' ) ) {
			return wp_strip_all_tags( wc_price( (float) $amount ) );
		}
		return number_format_i18n( (float) $amount, 2 );
	}

	/**
	 * Build a tiny inline SVG sparkline for a 7-day series.
	 *
	 * @param array $values Numeric values. Will render an empty frame if all zero.
	 * @return string SVG markup.
	 */
	private function build_sparkline_svg( $values ) {
		$values = array_values( array_map( 'intval', (array) $values ) );
		if ( count( $values ) < 2 ) {
			$values = array_merge( $values, array_fill( 0, 7 - count( $values ), 0 ) );
		}
		$w = 200; $h = 40; $pad = 4;
		$max = max( max( $values ), 1 );
		$step = ( $w - 2 * $pad ) / ( count( $values ) - 1 );

		$pts = array();
		foreach ( $values as $i => $v ) {
			$x    = $pad + $i * $step;
			$y    = $h - $pad - ( $v / $max ) * ( $h - 2 * $pad );
			$pts[] = round( $x, 1 ) . ',' . round( $y, 1 );
		}
		$line = implode( ' ', $pts );
		$area = 'M' . $pad . ',' . ( $h - $pad ) . ' L' . str_replace( ' ', ' L', $line ) . ' L' . ( $w - $pad ) . ',' . ( $h - $pad ) . ' Z';

		$last_xy = explode( ',', end( $pts ) );
		$last_x  = $last_xy[0];
		$last_y  = $last_xy[1];

		return sprintf(
			'<svg viewBox="0 0 %1$d %2$d" preserveAspectRatio="none" aria-hidden="true">
				<defs>
					<linearGradient id="ecomai-ad-spark-grad" x1="0" y1="0" x2="0" y2="1">
						<stop offset="0%%" stop-color="%3$s" stop-opacity=".28"/>
						<stop offset="100%%" stop-color="%3$s" stop-opacity="0"/>
					</linearGradient>
				</defs>
				<path d="%4$s" fill="url(#ecomai-ad-spark-grad)"/>
				<polyline points="%5$s" fill="none" stroke="%3$s" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/>
				<circle cx="%6$s" cy="%7$s" r="2.4" fill="%3$s"/>
			</svg>',
			$w,
			$h,
			'#6366f1',
			esc_attr( $area ),
			esc_attr( $line ),
			esc_attr( $last_x ),
			esc_attr( $last_y )
		);
	}
}
