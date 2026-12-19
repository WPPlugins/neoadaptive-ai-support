<?php
/**
 * AI Assistant — "Pulse" dashboard widget.
 *
 * Adds a single WordPress dashboard widget (wp-admin/index.php) that gives
 * admins a beautiful at-a-glance view of the chatbot's health without leaving
 * the WordPress home screen.
 *
 * Contents:
 *   - 4 KPI tiles (conversations today, AI resolution rate, avg satisfaction,
 *     pending escalations). A 5th tile appears when WooCommerce is active
 *     (chat-attributed revenue, 7 days).
 *   - Live "Needs Attention" strip (a customer has been waiting for a person
 *     for more than 15 minutes).
 *   - Inline SVG sparkline of the last 7 days of conversation volume.
 *   - Footer with quick links to the plugin's own Overview, Inbox, and
 *     escalation queue.
 *
 * Scoped CSS is injected alongside the widget markup so styles cannot leak
 * into other dashboard widgets. Dark mode overrides are included via
 * prefers-color-scheme so the widget stays readable under any admin theme.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Dashboard_Widget
 */
class ECOMAI_Dashboard_Widget {

	const WIDGET_ID = 'ecomai_pulse_widget';

	/**
	 * Hook into wp_dashboard_setup.
	 */
	public function __construct() {
		add_action( 'wp_dashboard_setup', array( $this, 'register_widget' ) );
	}

	/**
	 * Register the dashboard widget (admins only).
	 */
	public function register_widget() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		wp_add_dashboard_widget(
			self::WIDGET_ID,
			__( 'AI Assistant — Pulse', 'neoadaptive-ai-support' ),
			array( $this, 'render_widget' )
		);
	}

	/**
	 * Render the widget contents.
	 */
	public function render_widget() {
		// About a dozen counting queries: kept for a minute, so reloading the
		// WordPress dashboard does not repeat them each time.
		$stats = get_transient( 'ecomai_dashboard_widget_stats' );
		if ( ! is_array( $stats ) ) {
			$stats = $this->collect_stats();
			set_transient( 'ecomai_dashboard_widget_stats', $stats, MINUTE_IN_SECONDS );
		}

		$overview_url      = admin_url( 'admin.php?page=ecomai-dashboard' );
		$conversations_url = admin_url( 'admin.php?page=ecomai-conversations' );
		/**
		 * Filters the admin URL where the hand-over requests waiting for someone are handled.
		 *
		 * @param string $url Admin URL.
		 */
		$agents_url        = (string) apply_filters( 'ecomai_escalation_queue_url', admin_url( 'admin.php?page=ecomai-conversations&status=escalated' ) );

		$has_wc = ! empty( $stats['has_wc'] );

		// Build the conversations delta badge.
		$delta         = (int) $stats['today_count'] - (int) $stats['yesterday_count'];
		$delta_sign    = $delta > 0 ? '+' : ( $delta < 0 ? '' : '±' );
		$delta_cls     = $delta > 0 ? 'ecomai-pulse-delta--up' : ( $delta < 0 ? 'ecomai-pulse-delta--down' : 'ecomai-pulse-delta--flat' );
		$delta_arrow   = $delta > 0 ? '↑' : ( $delta < 0 ? '↓' : '→' );
		$delta_label   = sprintf(
			/* translators: %s: +N / -N vs yesterday */
			__( '%s vs yesterday', 'neoadaptive-ai-support' ),
			$delta_sign . $delta . ' ' . $delta_arrow
		);

		// Needs-attention strip: pick the most severe message to show.
		$alert_type = '';
		$alert_text = '';
		$alert_link = $agents_url;
		$alert_link_label = __( 'View queue', 'neoadaptive-ai-support' );
		if ( $stats['pending_over_15min'] > 0 ) {
			$alert_type = 'danger';
			$alert_text = sprintf(
				/* translators: %d: count of escalations waiting > 15 min */
				_n(
					'%d escalation has been waiting over 15 minutes. Check the queue.',
					'%d escalations have been waiting over 15 minutes. Check the queue.',
					$stats['pending_over_15min'],
					'neoadaptive-ai-support'
				),
				$stats['pending_over_15min']
			);
		}
		/**
		 * Filters the "needs attention" strip of the widget.
		 *
		 * @param array $alert type (suffix of the strip's CSS class; '' for none), text, icon.
		 * @param array $stats Figures of the widget.
		 */
		$alert      = (array) apply_filters( 'ecomai_pulse_widget_alert', array( 'type' => $alert_type, 'text' => $alert_text, 'icon' => '🚨' ), $stats );
		$alert_type = sanitize_html_class( (string) ( $alert['type'] ?? '' ) );
		$alert_text = '' !== $alert_type ? (string) ( $alert['text'] ?? '' ) : '';
		$alert_icon = (string) ( $alert['icon'] ?? '' );

		// Sparkline path and max for scaling.
		$trend_counts = array();
		foreach ( $stats['daily_trend'] as $day => $data ) {
			$trend_counts[] = (int) $data['conversations'];
		}
		$sparkline = $this->build_sparkline_svg( $trend_counts );

		// Satisfaction rating star.
		$rating_stars = '';
		if ( $stats['avg_satisfaction'] > 0 ) {
			$rating_stars = number_format( $stats['avg_satisfaction'], 1 );
		} else {
			$rating_stars = '—';
		}

		?>
		<?php ECOMAI_Assets::print_style_file( 'ecomai-dashboard-widget-style', 'admin/assets/views/dashboard-widget.css' ); ?>

		<div class="ecomai-pulse">
			<?php
			/** Filters the HTML of a notice shown at the top of the plugin's WordPress dashboard widgets. */
			echo wp_kses( (string) apply_filters( 'ecomai_widget_notice_html', '' ), ECOMAI_Assets::allowed_html() );
			?>
			<?php if ( $alert_text ) : ?>
				<div class="ecomai-pulse-alert ecomai-pulse-alert--<?php echo esc_attr( $alert_type ); ?>">
					<span class="ecomai-pulse-alert-icon" aria-hidden="true"><?php echo esc_html( $alert_icon ); ?></span>
					<span><?php echo esc_html( $alert_text ); ?></span>
					<a href="<?php echo esc_url( $alert_link ); ?>" class="ecomai-pulse-alert-link"><?php echo esc_html( $alert_link_label ); ?></a>
				</div>
			<?php endif; ?>

			<div class="ecomai-pulse-grid">
				<!-- Conversations today -->
				<div class="ecomai-pulse-tile ecomai-pulse-tile--accent">
					<div class="ecomai-pulse-tile-label">
						<span class="ecomai-pulse-tile-icon" aria-hidden="true">💬</span>
						<?php esc_html_e( 'Conversations today', 'neoadaptive-ai-support' ); ?>
					</div>
					<div class="ecomai-pulse-tile-value"><?php echo (int) $stats['today_count']; ?></div>
					<div class="ecomai-pulse-delta <?php echo esc_attr( $delta_cls ); ?>"><?php echo esc_html( $delta_label ); ?></div>
				</div>

				<!-- AI resolution rate -->
				<div class="ecomai-pulse-tile <?php echo $stats['resolution_rate'] >= 80 ? 'ecomai-pulse-tile--success' : ''; ?>">
					<div class="ecomai-pulse-tile-label">
						<span class="ecomai-pulse-tile-icon" aria-hidden="true">🤖</span>
						<?php esc_html_e( 'AI resolution (7d)', 'neoadaptive-ai-support' ); ?>
					</div>
					<div class="ecomai-pulse-tile-value"><?php echo esc_html( $stats['resolution_rate'] ); ?>%</div>
					<div class="ecomai-pulse-tile-sub">
						<?php
						printf(
							/* translators: %d: count of closed conversations */
							esc_html( _n( '%d conversation closed', '%d conversations closed', $stats['total_closed'], 'neoadaptive-ai-support' ) ),
							(int) $stats['total_closed']
						);
						?>
					</div>
				</div>

				<!-- Satisfaction -->
				<div class="ecomai-pulse-tile">
					<div class="ecomai-pulse-tile-label">
						<span class="ecomai-pulse-tile-icon" aria-hidden="true">⭐</span>
						<?php esc_html_e( 'Avg. satisfaction', 'neoadaptive-ai-support' ); ?>
					</div>
					<div class="ecomai-pulse-tile-value"><?php echo esc_html( $rating_stars ); ?><?php if ( $stats['avg_satisfaction'] > 0 ) : ?><span style="font-size:13px; color: var(--ecomai-pulse-muted); font-weight:500;">/5</span><?php endif; ?></div>
					<div class="ecomai-pulse-tile-sub">
						<?php
						printf(
							/* translators: %d: rating count */
							esc_html( _n( '%d rating', '%d ratings', $stats['total_ratings'], 'neoadaptive-ai-support' ) ),
							(int) $stats['total_ratings']
						);
						?>
					</div>
				</div>

				<!-- Pending escalations -->
				<div class="ecomai-pulse-tile <?php echo $stats['pending_escalations'] > 0 ? 'ecomai-pulse-tile--danger' : ''; ?>">
					<div class="ecomai-pulse-tile-label">
						<span class="ecomai-pulse-tile-icon" aria-hidden="true">🚨</span>
						<?php esc_html_e( 'Pending escalations', 'neoadaptive-ai-support' ); ?>
					</div>
					<div class="ecomai-pulse-tile-value"><?php echo (int) $stats['pending_escalations']; ?></div>
					<?php
					/**
					 * Filters the line shown under the "Pending escalations" figure.
					 *
					 * @param string $note  Text ('' for none).
					 * @param array  $stats Figures of the widget.
					 */
					$pending_note = (string) apply_filters( 'ecomai_pulse_widget_pending_note', '', $stats );
					?>
					<?php if ( '' !== $pending_note ) : ?>
					<div class="ecomai-pulse-tile-sub"><?php echo esc_html( $pending_note ); ?></div>
					<?php endif; ?>
				</div>

				<!-- Active conversations right now -->
				<?php
				$active_breakdown_parts = array();
				if ( $stats['active_with_bot'] > 0 ) {
					$active_breakdown_parts[] = sprintf(
						/* translators: %d: conversations currently with the AI bot */
						_n( '%d with bot', '%d with bot', $stats['active_with_bot'], 'neoadaptive-ai-support' ),
						(int) $stats['active_with_bot']
					);
				}
				if ( $stats['active_with_agent'] > 0 ) {
					$active_breakdown_parts[] = sprintf(
						/* translators: %d: conversations currently with a human agent */
						_n( '%d with agent', '%d with agent', $stats['active_with_agent'], 'neoadaptive-ai-support' ),
						(int) $stats['active_with_agent']
					);
				}
				if ( $stats['active_escalated'] > 0 ) {
					$active_breakdown_parts[] = sprintf(
						/* translators: %d: escalated conversations waiting for an agent */
						_n( '%d waiting', '%d waiting', $stats['active_escalated'], 'neoadaptive-ai-support' ),
						(int) $stats['active_escalated']
					);
				}
				$active_breakdown = ! empty( $active_breakdown_parts )
					? implode( ' · ', $active_breakdown_parts )
					: __( 'No live chats', 'neoadaptive-ai-support' );
				?>
				<div class="ecomai-pulse-tile <?php echo $stats['active_now'] > 0 ? 'ecomai-pulse-tile--success' : ''; ?>">
					<div class="ecomai-pulse-tile-label">
						<span class="ecomai-pulse-tile-icon" aria-hidden="true">🟢</span>
						<?php esc_html_e( 'Active conversations', 'neoadaptive-ai-support' ); ?>
					</div>
					<div class="ecomai-pulse-tile-value"><?php echo (int) $stats['active_now']; ?></div>
					<div class="ecomai-pulse-tile-sub"><?php echo esc_html( $active_breakdown ); ?></div>
				</div>

				<?php if ( $has_wc ) : ?>
					<!-- Revenue 7d -->
					<div class="ecomai-pulse-tile">
						<div class="ecomai-pulse-tile-label">
							<span class="ecomai-pulse-tile-icon" aria-hidden="true">💰</span>
							<?php esc_html_e( 'Chat revenue (7d)', 'neoadaptive-ai-support' ); ?>
						</div>
						<div class="ecomai-pulse-tile-value"><?php echo wp_kses_post( $this->format_currency( $stats['revenue_7d'] ) ); ?></div>
						<div class="ecomai-pulse-tile-sub">
							<?php
							/* translators: %d: order count */
							printf(
								esc_html( /* translators: %d: number */ _n( '%d order attributed', '%d orders attributed', $stats['orders_7d'], 'neoadaptive-ai-support' ) ),
								(int) $stats['orders_7d']
							);
							?>
						</div>
					</div>
				<?php endif; ?>
			</div>

			<div class="ecomai-pulse-chart">
				<div class="ecomai-pulse-chart-header">
					<div class="ecomai-pulse-chart-title"><?php esc_html_e( 'Last 7 days of conversations', 'neoadaptive-ai-support' ); ?></div>
					<div class="ecomai-pulse-chart-sub">
						<?php
						$total_7d = array_sum( $trend_counts );
						printf(
							/* translators: %d: total conversations in 7 days */
							esc_html( _n( '%d total', '%d total', $total_7d, 'neoadaptive-ai-support' ) ),
							(int) $total_7d
						);
						?>
					</div>
				</div>
				<?php echo wp_kses( $sparkline, ECOMAI_Assets::allowed_html() ); ?>
			</div>

			<div class="ecomai-pulse-footer">
				<a href="<?php echo esc_url( $conversations_url ); ?>" class="ecomai-pulse-btn ecomai-pulse-btn--primary">
					<?php esc_html_e( 'Jump to Inbox', 'neoadaptive-ai-support' ); ?> →
				</a>
				<a href="<?php echo esc_url( $overview_url ); ?>" class="ecomai-pulse-btn ecomai-pulse-btn--ghost">
					<?php esc_html_e( 'Full Dashboard', 'neoadaptive-ai-support' ); ?>
				</a>
				<span class="ecomai-pulse-meta">
					<?php
					/* translators: Time the widget data was collected. %s: formatted time, e.g., "14:35". */
					printf(
						/* translators: %s: text */ esc_html__( 'Updated %s', 'neoadaptive-ai-support' ),
						esc_html( date_i18n( get_option( 'time_format', 'H:i' ) ) )
					);
					?>
				</span>
			</div>
		</div>
		<?php
	}

	/**
	 * Collect all stats the widget needs in as few DB queries as possible.
	 * Called on every WP dashboard page load, so it needs to stay lean.
	 *
	 * @return array
	 */
	private function collect_stats() {
		global $wpdb;

		$table      = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Session ids starting with internal_ (reserved for test chats run by staff from the admin area) and archived conversations are left out of every figure.
		$internal_like = $wpdb->esc_like( 'internal_' ) . '%';
		$today        = current_time( 'Y-m-d' );
		$yesterday    = gmdate( 'Y-m-d', strtotime( $today . ' -1 day' ) );
		$trend_cutoff = gmdate( 'Y-m-d', strtotime( $today . ' -6 days' ) );

		// Conversations today vs yesterday.
		$today_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $table WHERE DATE(started_at) = %s AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )",
			$today,
			$internal_like
		) );
		$yesterday_count = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $table WHERE DATE(started_at) = %s AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )",
			$yesterday,
			$internal_like
		) );

		// 7-day daily trend for sparkline.
		$trend_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT DATE(started_at) AS day, COUNT(*) AS cnt
			 FROM $table
			 WHERE DATE(started_at) >= %s AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )
			 GROUP BY DATE(started_at)
			 ORDER BY day",
			$trend_cutoff,
			$internal_like
		), ARRAY_A );
		$trend = array();
		for ( $i = 6; $i >= 0; $i-- ) {
			$d = gmdate( 'Y-m-d', strtotime( $today . " -{$i} days" ) );
			$trend[ $d ] = array( 'conversations' => 0 );
		}
		if ( is_array( $trend_rows ) ) {
			foreach ( $trend_rows as $row ) {
				if ( isset( $trend[ $row['day'] ] ) ) {
					$trend[ $row['day'] ]['conversations'] = (int) $row['cnt'];
				}
			}
		}

		// Resolution rate (7d): closed_without_escalation / closed.
		$total_closed_7d = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $table WHERE status = 'closed' AND DATE(started_at) >= %s AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )",
			$trend_cutoff,
			$internal_like
		) );
		$closed_no_esc_7d = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $table WHERE status = 'closed' AND escalated = 0 AND DATE(started_at) >= %s AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )",
			$trend_cutoff,
			$internal_like
		) );
		$resolution_rate = $total_closed_7d > 0 ? round( ( $closed_no_esc_7d / $total_closed_7d ) * 100, 1 ) : 0;

		// Satisfaction (30d).
		$sat_cutoff = gmdate( 'Y-m-d', strtotime( $today . ' -29 days' ) );
		$avg_sat = $wpdb->get_var( $wpdb->prepare(
			"SELECT AVG(satisfaction_rating) FROM $table WHERE satisfaction_rating > 0 AND DATE(started_at) >= %s AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )",
			$sat_cutoff,
			$internal_like
		) );
		$avg_satisfaction = $avg_sat ? round( (float) $avg_sat, 1 ) : 0;
		$total_ratings = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $table WHERE satisfaction_rating > 0 AND DATE(started_at) >= %s AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )",
			$sat_cutoff,
			$internal_like
		) );

		// Status breakdown for the "Active now" tile. We want conversations that
		// are still in progress right now — not just started today. This mirrors
		// the logic used on the main plugin dashboard.
		$status_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT status, COUNT(*) AS cnt FROM $table
			 WHERE status IN ('active', 'with_agent', 'escalated')
			   AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )
			   AND (
				   status IN ('with_agent', 'escalated')
				   OR user_presence_at >= %s
				   OR updated_at >= %s
			   )
			 GROUP BY status",
			$wpdb->esc_like( 'internal_' ) . '%',
			ECOMAI_Conversation::site_time_ago( 5 * MINUTE_IN_SECONDS ),
			ECOMAI_Conversation::site_time_ago( 5 * MINUTE_IN_SECONDS )
		), ARRAY_A );
		$active_with_bot   = 0;
		$active_with_agent = 0;
		$active_escalated  = 0;
		if ( is_array( $status_rows ) ) {
			foreach ( $status_rows as $row ) {
				if ( 'active' === $row['status'] ) {
					$active_with_bot = (int) $row['cnt'];
				} elseif ( 'with_agent' === $row['status'] ) {
					$active_with_agent = (int) $row['cnt'];
				} elseif ( 'escalated' === $row['status'] ) {
					$active_escalated = (int) $row['cnt'];
				}
			}
		}
		$active_now = $active_with_bot + $active_with_agent + $active_escalated;

		// Pending escalations — source of truth is the conversations table.
		// A conversation with status='escalated' is waiting for an agent to
		// take over. This covers BOTH the new queue-based escalation flow AND
		// the older flow that marks the conversation escalated without
		// inserting into ecomai_escalation_queue.
		$pending_escalations = (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM $table
			 WHERE status = 'escalated'
			   AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )",
			$internal_like
		) );
		$pending_over_15min = 0;
		if ( $pending_escalations > 0 ) {
			// Times are stored on the site clock: compare with the site clock, not MySQL's NOW().
			$pending_over_15min = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM $table
				 WHERE status = 'escalated'
				   AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL )
				   AND updated_at < %s",
				$internal_like,
				ECOMAI_Conversation::site_time_ago( 15 * MINUTE_IN_SECONDS )
			) );
		}

		// Revenue (7d) — only if WooCommerce is active.
		$revenue_7d = 0;
		$orders_7d  = 0;
		$has_wc     = false;
		if ( ECOMAI()->woocommerce && method_exists( ECOMAI()->woocommerce, 'get_revenue_stats' ) ) {
			$has_wc = true;
			$rev = ECOMAI()->woocommerce->get_revenue_stats( '7d' );
			$revenue_7d = isset( $rev['total_revenue'] ) ? (float) $rev['total_revenue'] : 0;
			$orders_7d  = isset( $rev['total_orders'] ) ? (int) $rev['total_orders'] : 0;
		}

		$stats = array(
			'today_count'          => $today_count,
			'yesterday_count'      => $yesterday_count,
			'daily_trend'          => $trend,
			'resolution_rate'      => $resolution_rate,
			'total_closed'         => $total_closed_7d,
			'avg_satisfaction'     => $avg_satisfaction,
			'total_ratings'        => $total_ratings,
			'active_now'           => $active_now,
			'active_with_bot'      => $active_with_bot,
			'active_with_agent'    => $active_with_agent,
			'active_escalated'     => $active_escalated,
			'pending_escalations'  => $pending_escalations,
			'pending_over_15min'   => $pending_over_15min,
			'revenue_7d'           => $revenue_7d,
			'orders_7d'            => $orders_7d,
			'has_wc'               => $has_wc,
		);

		/**
		 * Filters the figures of the widget (kept for a minute).
		 *
		 * @param array $stats Figures.
		 */
		return (array) apply_filters( 'ecomai_pulse_widget_stats', $stats );
	}

	/**
	 * Build an inline SVG sparkline from a series of integers.
	 *
	 * @param array $values Series values, chronological order.
	 * @return string SVG markup.
	 */
	private function build_sparkline_svg( $values ) {
		if ( empty( $values ) || count( $values ) < 2 ) {
			return '<svg viewBox="0 0 100 40" preserveAspectRatio="none" role="img" aria-label="' . esc_attr__( 'No data', 'neoadaptive-ai-support' ) . '"><line x1="0" y1="38" x2="100" y2="38" stroke="#d1d5db" stroke-width="1"/></svg>';
		}

		$max   = max( max( $values ), 1 );
		$count = count( $values );
		$w     = 100;
		$h     = 40;
		$pad   = 2;

		$points = array();
		$fill_points = array( "0,{$h}" );
		foreach ( $values as $i => $v ) {
			$x = $count > 1 ? ( $i / ( $count - 1 ) ) * $w : $w / 2;
			$y = $h - $pad - ( ( $v / $max ) * ( $h - $pad * 2 ) );
			$points[] = round( $x, 2 ) . ',' . round( $y, 2 );
			$fill_points[] = round( $x, 2 ) . ',' . round( $y, 2 );
		}
		$fill_points[] = "{$w},{$h}";

		// Highlight last point.
		$last_x = $count > 1 ? $w : $w / 2;
		$last_y = $h - $pad - ( ( end( $values ) / $max ) * ( $h - $pad * 2 ) );

		$line_pts = esc_attr( implode( ' ', $points ) );
		$fill_pts = esc_attr( implode( ' ', $fill_points ) );
		$last_x   = esc_attr( round( $last_x, 2 ) );
		$last_y   = esc_attr( round( $last_y, 2 ) );

		$svg  = '<svg viewBox="0 0 ' . $w . ' ' . $h . '" preserveAspectRatio="none" role="img" aria-label="' . esc_attr__( 'Conversation volume (last 7 days)', 'neoadaptive-ai-support' ) . '">';
		$svg .= '<defs><linearGradient id="ecomai-pulse-spark-fill" x1="0" y1="0" x2="0" y2="1">';
		$svg .= '<stop offset="0%" stop-color="#6366f1" stop-opacity="0.25"/>';
		$svg .= '<stop offset="100%" stop-color="#6366f1" stop-opacity="0"/>';
		$svg .= '</linearGradient></defs>';
		$svg .= '<polygon points="' . $fill_pts . '" fill="url(#ecomai-pulse-spark-fill)"/>';
		$svg .= '<polyline points="' . $line_pts . '" fill="none" stroke="#6366f1" stroke-width="1.5" stroke-linejoin="round" stroke-linecap="round" vector-effect="non-scaling-stroke"/>';
		$svg .= '<circle cx="' . $last_x . '" cy="' . $last_y . '" r="2.5" fill="#6366f1"/>';
		$svg .= '</svg>';

		return $svg;
	}

	/**
	 * Format a currency amount using the site's WooCommerce currency.
	 *
	 * @param float $amount Amount.
	 * @return string HTML.
	 */
	private function format_currency( $amount ) {
		if ( function_exists( 'wc_price' ) ) {
			return wc_price( $amount );
		}
		return esc_html( number_format_i18n( (float) $amount, 2 ) );
	}
}
