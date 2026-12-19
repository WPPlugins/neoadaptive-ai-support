<?php
/**
 * Admin AJAX handlers for the Dashboard: live data, stats, CSV export, chart colours and section visibility.
 *
 * Moved out of ECOMAI_Admin (which creates this object) so each subject has its own file;
 * the handlers and their AJAX actions are unchanged.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin AJAX handlers for the Dashboard: live data, stats, CSV export, chart colours and section visibility.
 */
class ECOMAI_Admin_Dashboard_Actions {

	/**
	 * Registers the AJAX actions handled here.
	 */
	public function __construct() {
		add_action( 'wp_ajax_ecomai_save_chart_colors', array( $this, 'ajax_save_chart_colors' ) );
		add_action( 'wp_ajax_ecomai_export_dashboard_csv', array( $this, 'ajax_export_dashboard_csv' ) );
		add_action( 'wp_ajax_ecomai_dash_live', array( $this, 'ajax_dash_live' ) );
		add_action( 'wp_ajax_ecomai_get_stats', array( $this, 'ajax_get_stats' ) );
	}

	/**
	 * Saves the chart colours of the Design screen.
	 *
	 * Accepts:
	 *   - trend_positive: hex color (#RRGGBB)
	 *   - trend_escalation: hex color (#RRGGBB)
	 *   - heatmap_hourly: array of 5 hex colors (light → dark)
	 *
	 * Validates each value with the strict /^#[0-9A-Fa-f]{6}$/ pattern. Invalid
	 * colors are rejected (the whole request fails) so we never write a half-
	 * valid set into wp_options. The scale must contain exactly 5 elements.
	 */
	public function ajax_save_chart_colors() {
		check_ajax_referer( 'ecomai_design_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$hex_re = '/^#[0-9A-Fa-f]{6}$/';

		$trend_positive   = isset( $_POST['trend_positive'] ) ? sanitize_text_field( wp_unslash( $_POST['trend_positive'] ) ) : '';
		$trend_escalation = isset( $_POST['trend_escalation'] ) ? sanitize_text_field( wp_unslash( $_POST['trend_escalation'] ) ) : '';

		if ( ! preg_match( $hex_re, $trend_positive ) || ! preg_match( $hex_re, $trend_escalation ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid trend color. Each color must be a 6-digit hex value (e.g. #6366f1).', 'neoadaptive-ai-support' ) ) );
		}

		$heatmap_hourly_raw = isset( $_POST['heatmap_hourly'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['heatmap_hourly'] ) ) : array();

		if ( count( $heatmap_hourly_raw ) !== 5 ) {
			wp_send_json_error( array( 'message' => __( 'Each heatmap scale must have exactly 5 colors.', 'neoadaptive-ai-support' ) ) );
		}

		$heatmap_hourly = array();

		foreach ( $heatmap_hourly_raw as $color ) {
			$color = sanitize_text_field( $color );
			if ( ! preg_match( $hex_re, $color ) ) {
				wp_send_json_error( array( 'message' => __( 'Invalid heatmap color. Each color must be a 6-digit hex value.', 'neoadaptive-ai-support' ) ) );
			}
			$heatmap_hourly[] = $color;
		}

		/**
		 * Colours of the cards added through `ecomai_design_chart_cards`. A callback reads its own
		 * fields from the request (the nonce and the capability are checked above), stores them and
		 * adds them to the list; it returns a WP_Error to refuse the whole request.
		 *
		 * @param array $extra Colours stored by callbacks, key => hex colour or list of them.
		 */
		$extra = apply_filters( 'ecomai_save_chart_colors_extra', array() );
		if ( is_wp_error( $extra ) ) {
			wp_send_json_error( array( 'message' => $extra->get_error_message() ) );
		}

		update_option( 'ecomai_chart_trend_positive_color', $trend_positive );
		update_option( 'ecomai_chart_trend_escalation_color', $trend_escalation );
		update_option( 'ecomai_chart_heatmap_hourly_colors', wp_json_encode( $heatmap_hourly ) );

		wp_send_json_success( array(
			'message' => __( 'Chart colors saved successfully!', 'neoadaptive-ai-support' ),
			'colors'  => array_merge(
				(array) $extra,
				array(
					'trend_positive'   => $trend_positive,
					'trend_escalation' => $trend_escalation,
					'heatmap_hourly'   => $heatmap_hourly,
				)
			),
		) );
	}

	/**
	 * Exports dashboard report as CSV via AJAX.
	 */
	public function ajax_export_dashboard_csv() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'neoadaptive-ai-support' ) );
		}

		$period = isset( $_GET['period'] ) ? sanitize_text_field( wp_unslash( $_GET['period'] ) ) : '7d';
		if ( ! in_array( $period, array( '7d', '30d', 'all' ), true ) ) {
			$period = '7d';
		}

		$labels = array( '7d' => '7 Days', '30d' => '30 Days', 'all' => 'All Time' );
		$stats  = ECOMAI()->conversation->get_stats( $period );
		$site   = get_bloginfo( 'name' );
		$date   = current_time( 'Y-m-d H:i' );

		$filename = 'ecomai-dashboard-report-' . $period . '-' . current_time( 'Y-m-d' ) . '.csv';

		header( 'Content-Type: text/csv; charset=UTF-8' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Pragma: no-cache' );

		$out = fopen( 'php://output', 'w' );

		// BOM for Excel UTF-8 compatibility.
		fwrite( $out, "\xEF\xBB\xBF" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CSV download streamed to php://output, not a file on disk.

		// --- Header ---
		fputcsv( $out, array( 'NeoAdaptive AI Support — Dashboard Report' ) );
		fputcsv( $out, ecomai_csv_safe_row( array( 'Site', $site ) ) );
		fputcsv( $out, array( 'Period', $labels[ $period ] ) );
		fputcsv( $out, array( 'Generated', $date ) );
		fputcsv( $out, array() );

		// --- Summary KPIs ---
		fputcsv( $out, array( '== Summary ==' ) );
		fputcsv( $out, array( 'Metric', 'Value' ) );
		fputcsv( $out, array( 'Total Conversations', $stats['total_sessions'] ?? 0 ) );
		fputcsv( $out, array( 'Total Messages', $stats['messages_today'] ?? 0 ) );
		fputcsv( $out, array( 'Escalations', $stats['escalations_period'] ?? 0 ) );
		fputcsv( $out, array( 'Active Now', $stats['active_now'] ?? 0 ) );
		fputcsv( $out, array( 'Avg Satisfaction', ( $stats['avg_satisfaction'] ?? 0 ) . '/5' ) );
		fputcsv( $out, array( 'Total Ratings', $stats['total_ratings'] ?? 0 ) );
		fputcsv( $out, array( 'Resolution Rate', ( $stats['resolution_rate'] ?? 0 ) . '%' ) );
		fputcsv( $out, array( 'Total Closed', $stats['total_closed'] ?? 0 ) );
		fputcsv( $out, array( 'Avg Messages/Conversation', $stats['avg_messages'] ?? 0 ) );
		fputcsv( $out, array( 'Blocked Users', $stats['blocked_users_count'] ?? 0 ) );
		fputcsv( $out, array() );

		// --- Satisfaction Distribution ---
		$dist = $stats['rating_distribution'] ?? array();
		if ( ! empty( $dist ) ) {
			fputcsv( $out, array( '== Satisfaction Distribution ==' ) );
			fputcsv( $out, array( 'Rating', 'Count' ) );
			for ( $r = 5; $r >= 1; $r-- ) {
				fputcsv( $out, array( $r . ' Stars', $dist[ $r ] ?? 0 ) );
			}
			fputcsv( $out, array() );
		}

		// --- Daily Trend ---
		$trend = $stats['daily_trend'] ?? array();
		if ( ! empty( $trend ) ) {
			fputcsv( $out, array( '== Daily Trend ==' ) );
			fputcsv( $out, array( 'Date', 'Conversations', 'Escalations' ) );
			foreach ( $trend as $day => $data ) {
				fputcsv( $out, array( $day, $data['conversations'] ?? 0, $data['escalations'] ?? 0 ) );
			}
			fputcsv( $out, array() );
		}

		// --- Agent Performance ---
		fputcsv( $out, array( '== Agent Performance ==' ) );
		fputcsv( $out, array( 'Agent Sessions', $stats['agent_sessions_period'] ?? 0 ) );
		$rt = (int) ( $stats['avg_response_time'] ?? 0 );
		$rt_text = $rt > 0 ? ( $rt < 60 ? $rt . 's' : floor( $rt / 60 ) . 'm ' . ( $rt % 60 ) . 's' ) : 'N/A';
		fputcsv( $out, array( 'Avg Response Time', $rt_text ) );
		fputcsv( $out, array() );

		/**
		 * Filters extra sections of the dashboard CSV, written after the conversation figures.
		 * Each section is a list of rows; each row is a list of cells.
		 *
		 * @param array $sections Sections so far.
		 * @param array $stats    Figures of the period.
		 */
		foreach ( (array) apply_filters( 'ecomai_dashboard_csv_sections', array(), $stats ) as $ecomai_csv_section ) {
			foreach ( (array) $ecomai_csv_section as $ecomai_csv_row ) {
				if ( is_array( $ecomai_csv_row ) ) {
					fputcsv( $out, array_map( 'strval', $ecomai_csv_row ) );
				}
			}
			fputcsv( $out, array() );
		}

		// --- Conversation Topics ---
		$tag_dist = $stats['tag_distribution'] ?? array();
			if ( ! empty( $tag_dist ) ) {
				fputcsv( $out, array( '== Conversation Topics ==' ) );
				fputcsv( $out, array( 'Tag', 'Count' ) );
				$tag_label_map = array(
					'billing'      => __( 'Billing', 'neoadaptive-ai-support' ),
					'shipping'     => __( 'Shipping', 'neoadaptive-ai-support' ),
					'product_qa'   => __( 'Product Q&A', 'neoadaptive-ai-support' ),
					'returns'      => __( 'Returns', 'neoadaptive-ai-support' ),
					'technical'    => __( 'Technical', 'neoadaptive-ai-support' ),
					'order_status' => __( 'Order Status', 'neoadaptive-ai-support' ),
					'after_sale'   => __( 'After Sale', 'neoadaptive-ai-support' ),
					'general'      => __( 'General', 'neoadaptive-ai-support' ),
				);
				foreach ( $tag_dist as $tag_key => $tag_count ) {
					fputcsv( $out, array( $tag_label_map[ $tag_key ] ?? ucfirst( str_replace( '_', ' ', $tag_key ) ), $tag_count ) );
			}
			fputcsv( $out, array( 'Tagged Conversations', $stats['tagged_count'] ?? 0 ) );
			fputcsv( $out, array( 'Untagged Conversations', $stats['untagged_count'] ?? 0 ) );
			fputcsv( $out, array() );
		}

		// --- Sentiment Distribution ---
		$sentiment_dist = $stats['sentiment_distribution'] ?? array();
			if ( ! empty( $sentiment_dist ) && array_sum( $sentiment_dist ) > 0 ) {
				fputcsv( $out, array( '== Sentiment Distribution ==' ) );
				fputcsv( $out, array( 'Sentiment', 'Count' ) );
				$sentiment_label_map = array(
					'positive'   => __( 'Positive', 'neoadaptive-ai-support' ),
					'neutral'    => __( 'Neutral', 'neoadaptive-ai-support' ),
					'negative'   => __( 'Negative', 'neoadaptive-ai-support' ),
					'frustrated' => __( 'Frustrated', 'neoadaptive-ai-support' ),
				);
				foreach ( $sentiment_dist as $s_key => $s_count ) {
					fputcsv( $out, array( $sentiment_label_map[ $s_key ] ?? ucfirst( $s_key ), $s_count ) );
				}
			fputcsv( $out, array() );
		}

		// --- Conversation Insights ---
		$ci = $stats['conversation_insights'] ?? array();
		$ci_insights = ! empty( $ci['insights'] ) ? $ci['insights'] : array();
		$ci_matrix   = ! empty( $ci['tag_sentiment_matrix'] ) ? $ci['tag_sentiment_matrix'] : array();

		if ( ! empty( $ci_insights ) ) {
			fputcsv( $out, array( '== Conversation Insights ==' ) );
			fputcsv( $out, array( 'Type', 'Insight' ) );
			foreach ( $ci_insights as $ci_item ) {
				fputcsv( $out, ecomai_csv_safe_row( array( ucfirst( $ci_item['type'] ), $ci_item['text'] ) ) );
			}
			fputcsv( $out, array() );
		}

			if ( ! empty( $ci_matrix ) ) {
				fputcsv( $out, array( '== Topic x Sentiment Matrix ==' ) );
				fputcsv( $out, array( 'Topic', 'Positive', 'Neutral', 'Negative', 'Frustrated', 'Total' ) );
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
				foreach ( $ci_matrix as $ci_tag => $ci_sents ) {
				$ci_tl = isset( $ci_tag_labels[ $ci_tag ] ) ? $ci_tag_labels[ $ci_tag ] : ucwords( str_replace( '_', ' ', $ci_tag ) );
				fputcsv( $out, array( $ci_tl, $ci_sents['positive'] ?? 0, $ci_sents['neutral'] ?? 0, $ci_sents['negative'] ?? 0, $ci_sents['frustrated'] ?? 0, $ci_sents['total'] ?? 0 ) );
			}
			fputcsv( $out, array() );
		}

		// --- Revenue Impact ---
		$rev = $stats['revenue_stats'] ?? array();
		if ( ! empty( $rev ) && ( ( $rev['total_revenue'] ?? 0 ) > 0 || ( $rev['total_orders'] ?? 0 ) > 0 ) ) {
			$currency = function_exists( 'get_woocommerce_currency_symbol' )
				? html_entity_decode( get_woocommerce_currency_symbol(), ENT_QUOTES, 'UTF-8' )
				: '$';

			fputcsv( $out, array( '== Revenue Impact ==' ) );
			fputcsv( $out, array( 'Metric', 'Value' ) );
			fputcsv( $out, array( 'Total Revenue', $currency . number_format( $rev['total_revenue'] ?? 0, 2 ) ) );
			fputcsv( $out, array( 'Total Orders', $rev['total_orders'] ?? 0 ) );
			fputcsv( $out, array( 'Avg Order Value (Chat)', $currency . number_format( $rev['avg_order_value'] ?? 0, 2 ) ) );
			fputcsv( $out, array( 'Avg Order Value (Site)', $currency . number_format( $rev['site_avg_order_value'] ?? 0, 2 ) ) );
			fputcsv( $out, array( 'Conversion Rate', ( $rev['conversion_rate'] ?? 0 ) . '%' ) );
			/**
			 * More rows of the "Revenue Impact" block of the dashboard CSV report.
			 *
			 * @param array  $rows     Rows, each a list of two cells (metric, value).
			 * @param array  $rev      Revenue figures.
			 * @param string $currency Currency symbol.
			 */
			foreach ( (array) apply_filters( 'ecomai_dashboard_csv_revenue_rows', array(), $rev, $currency ) as $ecomai_csv_row ) {
				fputcsv( $out, ecomai_csv_safe_row( array_values( (array) $ecomai_csv_row ) ) );
			}
			fputcsv( $out, array() );

			// Revenue per period breakdown.
			fputcsv( $out, array( '== Revenue by Period ==' ) );
			fputcsv( $out, array( 'Period', 'Revenue', 'Orders' ) );
			fputcsv( $out, array( 'Today', $currency . number_format( $rev['revenue_today'] ?? 0, 2 ), $rev['orders_today'] ?? 0 ) );
			fputcsv( $out, array( '7 Days', $currency . number_format( $rev['revenue_7d'] ?? 0, 2 ), $rev['orders_7d'] ?? 0 ) );
			fputcsv( $out, array( '30 Days', $currency . number_format( $rev['revenue_30d'] ?? 0, 2 ), $rev['orders_30d'] ?? 0 ) );
			fputcsv( $out, array( 'All Time', $currency . number_format( $rev['total_revenue'] ?? 0, 2 ), $rev['total_orders'] ?? 0 ) );
			fputcsv( $out, array() );

			// Top products.
			$tp = $rev['top_products'] ?? array();
			if ( ! empty( $tp ) ) {
				fputcsv( $out, array( '== Top Products (Chat-Attributed) ==' ) );
				fputcsv( $out, array( 'Product', 'Quantity Sold', 'Revenue' ) );
				foreach ( $tp as $p ) {
					fputcsv( $out, ecomai_csv_safe_row( array(
						$p['name'] ?? '',
						$p['quantity'] ?? 0,
						$currency . number_format( $p['revenue'] ?? 0, 2 ),
					) ) );
				}
				fputcsv( $out, array() );
			}
		}

		// --- Escalation Keywords ---
		$kw = $stats['escalation_keywords'] ?? array();
		if ( ! empty( $kw ) ) {
			fputcsv( $out, array( '== Top Escalation Keywords ==' ) );
			fputcsv( $out, array( 'Keyword', 'Occurrences' ) );
			foreach ( $kw as $keyword => $count ) {
				fputcsv( $out, ecomai_csv_safe_row( array( $keyword, $count ) ) );
			}
			fputcsv( $out, array() );
		}

		// --- Knowledge Base ---
		fputcsv( $out, array( '== Knowledge Base Health ==' ) );
		fputcsv( $out, array( 'Snippets', $stats['kb_snippets'] ?? 0 ) );
		fputcsv( $out, array( 'Documents', $stats['kb_documents'] ?? 0 ) );
		// Other knowledge sources registered on the knowledge base.
		if ( ECOMAI()->knowledge ) {
			foreach ( ECOMAI()->knowledge->get_extra_sources() as $kb_key => $kb_source ) {
				fputcsv( $out, ecomai_csv_safe_row( array( $kb_source['label'], $stats[ 'kb_' . $kb_key ] ?? 0 ) ) );
			}
		}
		fputcsv( $out, array( 'Last Updated', $stats['kb_last_updated'] ?? 'N/A' ) );

		// --- Recent Conversations ---
		$recent = $stats['recent_conversations'] ?? array();
		if ( ! empty( $recent ) ) {
			fputcsv( $out, array() );
			fputcsv( $out, array( '== Recent Conversations (Latest 10) ==' ) );
			fputcsv( $out, array( 'Session ID', 'User', 'Messages', 'Status', 'Rating', 'Last Updated' ) );
			foreach ( $recent as $c ) {
				$name   = ! empty( $c['user_name'] ) ? $c['user_name'] : ( ! empty( $c['user_email'] ) ? $c['user_email'] : 'Guest' );
				$rating = ( (int) ( $c['satisfaction_rating'] ?? 0 ) ) > 0 ? $c['satisfaction_rating'] . '/5' : 'N/A';
				fputcsv( $out, ecomai_csv_safe_row( array(
					$c['session_id'] ?? '',
					$name,
					$c['message_count'] ?? 0,
					$c['status'] ?? '',
					$rating,
					$c['updated_at'] ?? '',
				) ) );
			}
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream, not a file on disk.
		exit;
	}

	/**
	 * Dashboard live view, refreshed by the page every few seconds while it is in front.
	 */
	public function ajax_dash_live() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}
		$live             = ECOMAI_Admin::dashboard_live_data();
		$live['sentence'] = ECOMAI_Admin::dashboard_hero_sentence( $live, true );
		wp_send_json_success( $live );
	}

	public function ajax_get_stats() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$period = isset( $_POST['period'] ) ? sanitize_text_field( wp_unslash( $_POST['period'] ) ) : '7d';
		if ( ! in_array( $period, array( '7d', '30d', 'all' ), true ) ) {
			$period = '7d';
		}

		$stats = ECOMAI()->conversation->get_stats( $period );
		wp_send_json_success( $stats );
	}
}
