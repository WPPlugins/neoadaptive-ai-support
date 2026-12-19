<?php
/**
 * Conversations Admin View.
 *
 * The conversation table with its filters, bulk actions and take-over.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// --- Admin Full View (below) ---
$page      = isset( $_GET['paged'] ) ? max( 1, absint( $_GET['paged'] ) ) : 1; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only page number.
$search    = isset( $_GET['search'] ) ? sanitize_text_field( wp_unslash( $_GET['search'] ) ) : '';
$status    = isset( $_GET['status'] ) ? sanitize_text_field( wp_unslash( $_GET['status'] ) ) : '';
$escalated = isset( $_GET['escalated'] ) ? sanitize_text_field( wp_unslash( $_GET['escalated'] ) ) : '';
$date_from = isset( $_GET['date_from'] ) ? sanitize_text_field( wp_unslash( $_GET['date_from'] ) ) : '';
$date_to   = isset( $_GET['date_to'] ) ? sanitize_text_field( wp_unslash( $_GET['date_to'] ) ) : '';
$rating    = isset( $_GET['rating'] ) ? sanitize_text_field( wp_unslash( $_GET['rating'] ) ) : '';
$archived  = isset( $_GET['archived'] ) ? sanitize_text_field( wp_unslash( $_GET['archived'] ) ) : '';
$tag       = isset( $_GET['tag'] ) ? sanitize_text_field( wp_unslash( $_GET['tag'] ) ) : '';
$sentiment = isset( $_GET['sentiment'] ) ? sanitize_text_field( wp_unslash( $_GET['sentiment'] ) ) : '';
$has_orders = isset( $_GET['has_orders'] ) ? sanitize_text_field( wp_unslash( $_GET['has_orders'] ) ) : '';
$handler    = isset( $_GET['handler'] ) ? sanitize_text_field( wp_unslash( $_GET['handler'] ) ) : '';
// "Sort by" of the filter card: '' (latest activity), 'rating_low' or 'rating_high'.
$sort = ECOMAI_Conversation::clean_sort( isset( $_GET['sort'] ) ? sanitize_text_field( wp_unslash( $_GET['sort'] ) ) : '' );
if ( '' !== $sort && '' === $rating ) {
	$rating = 'rated'; // Sorting by rating lists rated conversations only.
}

// Only an administrator sees every conversation: anyone else allowed on this
// screen sees the conversations they handle themselves.
$agent_user_id = current_user_can( 'manage_options' ) ? 0 : get_current_user_id();

// People offered in the "Handler" filter: everyone who has taken over a conversation.
$filter_agents = array();
if ( current_user_can( 'manage_options' ) ) {
	global $wpdb;
	$_handlers       = array();
	$_sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
	// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table name from $wpdb->prefix; values prepared.
	$_handler_rows = $wpdb->get_results( $wpdb->prepare( "SELECT agent_id, MAX( agent_name ) AS agent_name FROM {$_sessions_table} WHERE agent_id > %d GROUP BY agent_id ORDER BY agent_name ASC LIMIT %d", 0, 200 ), ARRAY_A );
	foreach ( (array) $_handler_rows as $_row ) {
		$_uid  = absint( $_row['agent_id'] );
		$_user = get_userdata( $_uid );
		$_name = $_user ? $_user->display_name : (string) $_row['agent_name'];
		if ( $_uid && '' !== $_name ) {
			$_handlers[ $_uid ] = array(
				'wp_user_id' => $_uid,
				'name'       => $_name,
			);
		}
	}
	$filter_agents = array_values( $_handlers );
}

$query_args = array(
	'page'          => $page,
	'per_page'      => 20,
	'search'        => $search,
	'status'        => $status,
	'escalated'     => $escalated,
	'date_from'     => $date_from,
	'date_to'       => $date_to,
	'rating'        => $rating,
	'agent_user_id' => $agent_user_id,
	'archived'      => $archived,
	'tag'           => $tag,
	'sentiment'     => $sentiment,
	'has_orders'    => $has_orders,
	'handler'       => $handler,
	'orderby'       => '' !== $sort ? 'satisfaction_rating' : 'updated_at',
	'order'         => 'rating_low' === $sort ? 'ASC' : 'DESC',
);

/**
 * Filters the arguments of the conversation list on this screen.
 *
 * @param array $query_args Arguments passed to ECOMAI_Conversation::get_all().
 */
$query_args = (array) apply_filters( 'ecomai_conversations_query_args', $query_args );
// The scope of the list is never left to a filter.
$query_args['agent_user_id'] = $agent_user_id;

$result = ECOMAI()->conversation->get_all( $query_args );

$conversations = $result['items'];
$total         = $result['total'];
$total_pages   = $result['pages'];
$retention     = get_option( 'ecomai_data_retention_days', 90 );

/**
  * Pre-fetches the session IDs that have an attributed WooCommerce order, so the
  * per-row Ordered badge needs no query per row. One query on the
  * `_ecomai_session_id` order meta (`wc_orders_meta` with HPOS, `postmeta` otherwise).
  * Skipped when WooCommerce is not active.
 */
$session_has_order = array();
if ( class_exists( 'WooCommerce' ) && ! empty( $conversations ) ) {
	global $wpdb;
	$session_ids_in_view = array();
	foreach ( $conversations as $_c ) {
		if ( ! empty( $_c['session_id'] ) ) {
			$session_ids_in_view[] = $_c['session_id'];
		}
	}
	if ( ! empty( $session_ids_in_view ) ) {
		$using_hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
			&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		$meta_table = $using_hpos ? ( $wpdb->prefix . 'wc_orders_meta' ) : $wpdb->postmeta;
		$placeholders = implode( ',', array_fill( 0, count( $session_ids_in_view ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- placeholders generated above
		$found = $wpdb->get_col( $wpdb->prepare(
			"SELECT DISTINCT meta_value FROM {$meta_table} WHERE meta_key = '_ecomai_session_id' AND meta_value IN ({$placeholders})",
			$session_ids_in_view
		) );
		if ( ! empty( $found ) ) {
			foreach ( $found as $sid ) {
				$session_has_order[ $sid ] = true;
			}
		}
	}
}

/**
  * Bulk pre-fetch of the per-row data of the table: active agent name, handler
  * chip (most recent engaged session), queue row for time-to-handle, takeover
  * time and the older response_time_seconds. One query per data source on the
  * conversation IDs of the page, bucketed by conversation_id. Skipped when the
  * page has no rows.
 */
$row_active_agent      = array(); // conv_id => agent_name (status='active' agent session)
$row_handler           = array(); // conv_id => array{agent_id, agent_name} or null (most recent engaged)
$row_queue             = array(); // conv_id => array{id, status, created_at, handled_at} (latest queue row)
$row_takeover_at       = array(); // conv_id => 'YYYY-MM-DD HH:MM:SS' (most recent taken_over_at)
$row_legacy_response   = array(); // conv_id => int (legacy response_time_seconds fallback)

if ( ! empty( $conversations ) ) {
	global $wpdb;
	$conv_ids = array();
	foreach ( $conversations as $_c ) {
		if ( ! empty( $_c['id'] ) ) {
			$conv_ids[] = (int) $_c['id'];
		}
	}
	if ( ! empty( $conv_ids ) ) {
		$placeholders = implode( ',', array_fill( 0, count( $conv_ids ), '%d' ) );
		$ags_table    = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$queue_table  = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );

		// 1. Active agent (status='active' session, latest by id) per conversation.
		//    All active rows are read, the latest per conversation is kept.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT conversation_id, agent_name, id
			 FROM {$ags_table}
			 WHERE conversation_id IN ({$placeholders})
			   AND status = 'active'
			 ORDER BY id DESC",
			$conv_ids
		), ARRAY_A );
		foreach ( (array) $_rows as $_r ) {
			$_cid = (int) $_r['conversation_id'];
			if ( ! isset( $row_active_agent[ $_cid ] ) ) {
				$row_active_agent[ $_cid ] = (string) $_r['agent_name'];
			}
		}

		// 2. Handler chip — most-recent engaged session per conversation:
		//    status='active' OR (status IN ('handed_back','closed')
		//    AND first_response_at IS NOT NULL), ordered by COALESCE(taken_over_at,id) DESC.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT conversation_id, agent_id, agent_name, taken_over_at, id
			 FROM {$ags_table}
			 WHERE conversation_id IN ({$placeholders})
			   AND (
			     status = 'active'
			     OR ( status IN ('handed_back','closed') AND first_response_at IS NOT NULL )
			   )
			 ORDER BY COALESCE(taken_over_at, FROM_UNIXTIME(0)) DESC, id DESC",
			$conv_ids
		), ARRAY_A );
		foreach ( (array) $_rows as $_r ) {
			$_cid = (int) $_r['conversation_id'];
			if ( ! isset( $row_handler[ $_cid ] ) ) {
				$row_handler[ $_cid ] = array(
					'agent_id'   => (int) $_r['agent_id'],
					'agent_name' => (string) $_r['agent_name'],
				);
			}
		}

		// 3. Latest queue row per conversation (for time-to-handle badge).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT conversation_id, id, status, created_at, handled_at
			 FROM {$queue_table}
			 WHERE conversation_id IN ({$placeholders})
			 ORDER BY id DESC",
			$conv_ids
		), ARRAY_A );
		foreach ( (array) $_rows as $_r ) {
			$_cid = (int) $_r['conversation_id'];
			if ( ! isset( $row_queue[ $_cid ] ) ) {
				$row_queue[ $_cid ] = array(
					'id'         => (int) $_r['id'],
					'status'     => (string) $_r['status'],
					'created_at' => (string) $_r['created_at'],
					'handled_at' => $_r['handled_at'] ? (string) $_r['handled_at'] : null,
				);
			}
		}

		// 4. Latest takeover timestamp per conversation (for time-to-handle badge,
		//    takeover variant).
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT conversation_id, taken_over_at
			 FROM {$ags_table}
			 WHERE conversation_id IN ({$placeholders})
			   AND taken_over_at IS NOT NULL
			 ORDER BY taken_over_at DESC",
			$conv_ids
		), ARRAY_A );
		foreach ( (array) $_rows as $_r ) {
			$_cid = (int) $_r['conversation_id'];
			if ( ! isset( $row_takeover_at[ $_cid ] ) ) {
				$row_takeover_at[ $_cid ] = (string) $_r['taken_over_at'];
			}
		}

		// 6. response_time_seconds fallback for rows without a queue row.
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT conversation_id, response_time_seconds, id
			 FROM {$ags_table}
			 WHERE conversation_id IN ({$placeholders})
			   AND response_time_seconds IS NOT NULL
			 ORDER BY id DESC",
			$conv_ids
		), ARRAY_A );
		foreach ( (array) $_rows as $_r ) {
			$_cid = (int) $_r['conversation_id'];
			if ( ! isset( $row_legacy_response[ $_cid ] ) ) {
				$row_legacy_response[ $_cid ] = (int) $_r['response_time_seconds'];
			}
		}
	}
}

// Summary figures of the filtered list, from the SQL aggregate of
// ECOMAI_Conversation::get_all() ($result['summary']): totals of the whole
// filtered list, not of the page.
$summary                  = isset( $result['summary'] ) && is_array( $result['summary'] ) ? $result['summary'] : array();
$sum_escalated            = (int) ( $summary['escalated']           ?? 0 );
$sum_escalated_cancelled  = (int) ( $summary['escalated_cancelled'] ?? 0 );
$sum_with_agent           = (int) ( $summary['with_agent']          ?? 0 );
$sum_active               = (int) ( $summary['active_fresh']        ?? 0 );
$sum_today                = (int) ( $summary['today_started']       ?? 0 );
$sum_rated                = (int) ( $summary['rated_count']         ?? 0 );
$sum_low_rated            = (int) ( $summary['low_rated']           ?? 0 );
$sum_avg_rating           = isset( $summary['avg_rating'] ) ? (float) $summary['avg_rating'] : 0;

// Count flag — whether any filter is applied (for "scoped" vs "all" labeling).
$filters_active = ( $search || $status || $escalated || $date_from || $date_to || $rating || $archived || $tag || $sentiment || '' !== $has_orders || '' !== $handler || '' !== $sort );

	// Pre-built URLs for the quick filter chips.
	$base_page_url = admin_url( 'admin.php?page=ecomai-conversations' );
	$today_midnight = strtotime( current_time( 'Y-m-d' ) . ' 00:00:00 UTC' );
	$preset_urls = array(
	'urgent'    => $base_page_url . '&escalated=1&rating=',
	'low_rated' => $base_page_url . '&rating=1',
	'today'     => $base_page_url . '&date_from=' . gmdate( 'Y-m-d', $today_midnight ),
	'week'      => $base_page_url . '&date_from=' . gmdate( 'Y-m-d', $today_midnight - ( 6 * DAY_IN_SECONDS ) ),
	'with_agent'=> $base_page_url . '&status=with_agent',
	'active'    => $base_page_url . '&status=active',
	'negative'  => $base_page_url . '&sentiment=negative',
	'closed'    => $base_page_url . '&status=closed',
	'with_orders' => $base_page_url . '&has_orders=1',
);

	// Tag badge definitions (see ECOMAI_Conversation::tag_badges()).
	$tag_badges = ECOMAI_Conversation::tag_badges();

// Sentiment badge definitions.
$sentiment_badges = ECOMAI_Conversation::get_sentiment_labels();

/*
 * Custom-tag filter support.
 *
 * A conversation can carry tags outside the built-in list
 * (e.g. "vip", "price-inquiry") — those strings land in the same
 * comma-delimited `tags` column that the built-in taxonomy uses. Because
 * the server-side filter already runs `tags LIKE %s`, any string the user
 * types will just work — we only need to expose it in the UI.
 *
 * `$tag_is_custom` is true when the URL carries a tag value that is NOT
 * one of the built-in keys and NOT the "untagged" pseudo-filter. In that
 * case we auto-select the "Custom…" dropdown option and prefill the text
 * input so the filter chip round-trips correctly across reloads.
 */
$tag_builtin_keys = array_merge( array_keys( $tag_badges ), array( 'untagged' ) );
$tag_is_custom    = ( $tag !== '' && ! in_array( $tag, $tag_builtin_keys, true ) );
?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-conversations-style', 'admin/assets/views/conversations.css' ); ?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-conversations-style-next', 'admin/assets/views/conversations-next.css' ); ?>
<div class="ecomai-cn" id="ecomai-cn">
<div class="ecomai-view-header">
	<div>
		<h1><?php esc_html_e( 'Conversations', 'neoadaptive-ai-support' ); ?></h1>
		<p class="ecomai-subtitle"><?php echo esc_html( sprintf( /* translators: %d: number */ _n( '%d conversation total', '%d conversations total', $total, 'neoadaptive-ai-support' ), $total ) ); ?></p>
	</div>
	<div class="ecomai-header-actions">
		<button
			type="button"
			class="ecomai-admin-chime-mute"
			aria-pressed="false"
			data-title-unmuted="<?php esc_attr_e( 'Sound on — click to mute escalation + new-message chimes', 'neoadaptive-ai-support' ); ?>"
			data-title-muted="<?php esc_attr_e( 'Sound muted — click to unmute', 'neoadaptive-ai-support' ); ?>"
			title="<?php esc_attr_e( 'Sound on — click to mute escalation + new-message chimes', 'neoadaptive-ai-support' ); ?>"
		>🔔</button>
		<div class="ecomai-export-btns" style="display:flex;gap:4px;flex-direction:column;align-items:flex-end;">
			<button type="button" id="ecomai-export-csv-btn" class="ecomai-btn ecomai-btn-ghost" title="<?php echo esc_attr__( 'Export CSV', 'neoadaptive-ai-support' ); ?>">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="7 10 12 15 17 10"></polyline><line x1="12" y1="15" x2="12" y2="3"></line></svg>
				<?php esc_html_e( 'Export CSV', 'neoadaptive-ai-support' ); ?>
			</button>
		</div>
	</div>
</div>

<!-- Retention notice -->
<div class="ecomai-notice ecomai-notice-info">
	<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><line x1="12" y1="8" x2="12" y2="12"></line><line x1="12" y1="16" x2="12.01" y2="16"></line></svg>
	<?php echo esc_html( sprintf( /* translators: %d: number */ __( 'Conversations are automatically deleted after %d days per your privacy settings.', 'neoadaptive-ai-support' ), $retention ) ); ?>
</div>

<?php
// Filter bar, top to bottom: the collapsible filters card, the strip of
// active-filter chips (each with a link that removes that one filter), the quick
// filter chips (each replaces the current filters), and the summary tiles, whose
// figures are totals of the filtered list.
//
// Build a list of active-filter chips for the "Active filters" strip.
// Each entry: { label, value, remove_url } — a `remove_url` keeps the
// existing filter set intact except for the one we're removing, so
// admin can clear filters one-by-one without losing context.
$active_filter_chips = array();
if ( $filters_active ) {
	// Build a base of non-empty filter params; we'll subtract one at a time.
	$base_params = array(
		'page' => 'ecomai-conversations',
	);
	$_pairs_ar = array(
		'search'       => $search,
		'status'       => $status,
		'escalated'    => $escalated,
		'rating'       => $rating,
		'date_from'    => $date_from,
		'date_to'      => $date_to,
		'archived'     => $archived,
		'tag'          => $tag,
		'sentiment'    => $sentiment,
		'has_orders'   => $has_orders,
		'handler'      => $handler,
		'sort'         => $sort,
	);
	foreach ( $_pairs_ar as $_pk => $_pv ) {
		if ( '' !== (string) $_pv ) {
			$base_params[ $_pk ] = $_pv;
		}
	}
	// Per-chip "remove this filter" URL — base_params minus the one key.
	$_make_remove_url = function ( $key ) use ( $base_params ) {
		$copy = $base_params;
		unset( $copy[ $key ] );
		return admin_url( 'admin.php?' . http_build_query( $copy ) );
	};
	// Status chip.
	if ( '' !== $status ) {
		$_status_labels = array(
			'active' => __( 'Active', 'neoadaptive-ai-support' ),
			'idle' => __( 'Idle', 'neoadaptive-ai-support' ),
			'escalated' => __( 'Escalated', 'neoadaptive-ai-support' ),
			'with_agent' => __( 'With Agent', 'neoadaptive-ai-support' ),
			'closed' => __( 'Closed', 'neoadaptive-ai-support' ),
			'blocked' => __( 'Blocked', 'neoadaptive-ai-support' ),
		);
		$active_filter_chips[] = array(
			'label'      => __( 'Status', 'neoadaptive-ai-support' ),
			'value'      => isset( $_status_labels[ $status ] ) ? $_status_labels[ $status ] : $status,
			'remove_url' => $_make_remove_url( 'status' ),
		);
	}
	if ( '' !== $escalated ) {
		$active_filter_chips[] = array(
			'label'      => __( 'Escalated', 'neoadaptive-ai-support' ),
			'value'      => '1' === $escalated ? __( 'Yes', 'neoadaptive-ai-support' ) : __( 'No', 'neoadaptive-ai-support' ),
			'remove_url' => $_make_remove_url( 'escalated' ),
		);
	}
	if ( '' !== $rating ) {
		$active_filter_chips[] = array(
			'label'      => __( 'Rating', 'neoadaptive-ai-support' ),
			'value'      => 'low' === $rating ? __( '1-2★', 'neoadaptive-ai-support' ) : ( 'rated' === $rating ? __( 'Any rating', 'neoadaptive-ai-support' ) : ( $rating . '★' ) ),
			'remove_url' => $_make_remove_url( 'rating' ),
		);
	}
	if ( '' !== $sort ) {
		$active_filter_chips[] = array(
			'label'      => __( 'Sort by', 'neoadaptive-ai-support' ),
			'value'      => 'rating_low' === $sort ? __( 'Lowest rating first', 'neoadaptive-ai-support' ) : __( 'Highest rating first', 'neoadaptive-ai-support' ),
			'remove_url' => $_make_remove_url( 'sort' ),
		);
	}
	if ( '' !== $sentiment ) {
		$active_filter_chips[] = array(
			'label'      => __( 'Sentiment', 'neoadaptive-ai-support' ),
			'value'      => isset( $sentiment_badges[ $sentiment ]['label'] ) ? $sentiment_badges[ $sentiment ]['label'] : $sentiment,
			'remove_url' => $_make_remove_url( 'sentiment' ),
		);
	}
	if ( '' !== $has_orders ) {
		$active_filter_chips[] = array(
			'label'      => __( 'Orders', 'neoadaptive-ai-support' ),
			'value'      => '1' === $has_orders ? __( 'With', 'neoadaptive-ai-support' ) : __( 'Without', 'neoadaptive-ai-support' ),
			'remove_url' => $_make_remove_url( 'has_orders' ),
		);
	}
	if ( '' !== $tag ) {
		$_tag_label = isset( $tag_badges[ $tag ]['label'] ) ? $tag_badges[ $tag ]['label'] : $tag;
		$active_filter_chips[] = array(
			'label'      => __( 'Tag', 'neoadaptive-ai-support' ),
			'value'      => $_tag_label,
			'remove_url' => $_make_remove_url( 'tag' ),
		);
	}
	if ( '' !== $handler ) {
		$_h_value = $handler;
		if ( ctype_digit( (string) $handler ) ) {
			foreach ( $filter_agents as $_fa ) {
				if ( (int) $_fa['wp_user_id'] === (int) $handler ) {
					$_h_value = $_fa['name'];
					break;
				}
			}
		} elseif ( 'ai' === $handler ) {
			$_h_value = __( 'AI only', 'neoadaptive-ai-support' );
		} elseif ( 'unhandled' === $handler ) {
			$_h_value = __( 'Unhandled', 'neoadaptive-ai-support' );
		}
		$active_filter_chips[] = array(
			'label'      => __( 'Handler', 'neoadaptive-ai-support' ),
			'value'      => $_h_value,
			'remove_url' => $_make_remove_url( 'handler' ),
		);
	}
	if ( '' !== $date_from || '' !== $date_to ) {
		$_date_value = ( $date_from ?: '…' ) . ' → ' . ( $date_to ?: '…' );
		// Removing the date dimension drops both endpoints.
		$copy = $base_params;
		unset( $copy['date_from'], $copy['date_to'] );
		$active_filter_chips[] = array(
			'label'      => __( 'Date', 'neoadaptive-ai-support' ),
			'value'      => $_date_value,
			'remove_url' => admin_url( 'admin.php?' . http_build_query( $copy ) ),
		);
	}
	if ( '' !== $archived ) {
		$_arch_value = '1' === $archived ? __( 'Archived', 'neoadaptive-ai-support' ) : ( 'all' === $archived ? __( 'All', 'neoadaptive-ai-support' ) : $archived );
		$active_filter_chips[] = array(
			'label'      => __( 'View', 'neoadaptive-ai-support' ),
			'value'      => $_arch_value,
			'remove_url' => $_make_remove_url( 'archived' ),
		);
	}
	if ( '' !== $search ) {
		$_s_value = mb_strlen( $search ) > 30 ? mb_substr( $search, 0, 30 ) . '…' : $search;
		$active_filter_chips[] = array(
			'label'      => __( 'Search', 'neoadaptive-ai-support' ),
			'value'      => '"' . $_s_value . '"',
			'remove_url' => $_make_remove_url( 'search' ),
		);
	}
}
$_filters_active_count = count( $active_filter_chips );

// Per-admin expand/collapse state of the filters card — admins who routinely use
// the filters may want it pre-expanded on every page load, while admins
// who rely on chips want it collapsed by default. Persisted in user
// meta so the choice survives across sessions. Default: collapsed.
$_filters_expanded_meta = get_user_meta( get_current_user_id(), 'ecomai_conv_filters_expanded', true );
$_filters_expanded = ( '1' === (string) $_filters_expanded_meta );
?>

<?php
// Filters card: search, status, tag, sentiment, rating, orders,
// handler and date range.
include ECOMAI_PLUGIN_DIR . 'admin/views/conversations-filters.php';
?>

<?php // Active-filter chip strip — only when the filters card is collapsed AND filters are active.
if ( $_filters_active_count > 0 ) : ?>
	<div class="ecomai-conv-active-strip" id="ecomai-conv-active-strip"<?php echo $_filters_expanded ? ' hidden' : ''; ?>>
		<span class="ecomai-conv-active-strip-label"><?php esc_html_e( 'Active:', 'neoadaptive-ai-support' ); ?></span>
		<?php foreach ( $active_filter_chips as $_chip ) : ?>
			<span class="ecomai-conv-active-chip">
				<span class="ecomai-conv-active-chip-key"><?php echo esc_html( $_chip['label'] ); ?>:</span>
				<span class="ecomai-conv-active-chip-val"><?php echo esc_html( $_chip['value'] ); ?></span>
				<a class="ecomai-conv-active-chip-x" href="<?php echo esc_url( $_chip['remove_url'] ); ?>" title="<?php esc_attr_e( 'Remove this filter', 'neoadaptive-ai-support' ); ?>" aria-label="<?php esc_attr_e( 'Remove this filter', 'neoadaptive-ai-support' ); ?>">✕</a>
			</span>
		<?php endforeach; ?>
		<a href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-conversations' ) ); ?>" class="ecomai-conv-active-strip-clear"><?php esc_html_e( 'Clear all', 'neoadaptive-ai-support' ); ?></a>
	</div>
<?php endif; ?>

<!-- Quick filter chips — unchanged from prior versions. Click a chip → replaces all current filters. -->
<div class="ecomai-conv-presets" role="group" aria-label="<?php esc_attr_e( 'Quick filters', 'neoadaptive-ai-support' ); ?>">
	<span class="ecomai-presets-label"><?php esc_html_e( 'Quick filters:', 'neoadaptive-ai-support' ); ?></span>
	<a href="<?php echo esc_url( $preset_urls['urgent'] ); ?>" class="ecomai-preset-chip ecomai-preset-urgent"><?php esc_html_e( 'Urgent (escalated)', 'neoadaptive-ai-support' ); ?></a>
	<?php if ( class_exists( 'WooCommerce' ) ) : ?>
		<a href="<?php echo esc_url( $preset_urls['with_orders'] ); ?>" class="ecomai-preset-chip ecomai-preset-success"><?php esc_html_e( 'With orders', 'neoadaptive-ai-support' ); ?></a>
	<?php endif; ?>
	<a href="<?php echo esc_url( $preset_urls['low_rated'] ); ?>" class="ecomai-preset-chip ecomai-preset-warn"><?php esc_html_e( '1★ only', 'neoadaptive-ai-support' ); ?></a>
	<a href="<?php echo esc_url( $preset_urls['today'] ); ?>" class="ecomai-preset-chip"><?php esc_html_e( 'Today', 'neoadaptive-ai-support' ); ?></a>
	<a href="<?php echo esc_url( $preset_urls['week'] ); ?>" class="ecomai-preset-chip"><?php esc_html_e( 'Last 7 days', 'neoadaptive-ai-support' ); ?></a>
	<a href="<?php echo esc_url( $preset_urls['with_agent'] ); ?>" class="ecomai-preset-chip"><?php esc_html_e( 'With agent', 'neoadaptive-ai-support' ); ?></a>
	<a href="<?php echo esc_url( $preset_urls['active'] ); ?>" class="ecomai-preset-chip"><?php esc_html_e( 'Active', 'neoadaptive-ai-support' ); ?></a>
	<a href="<?php echo esc_url( $preset_urls['negative'] ); ?>" class="ecomai-preset-chip ecomai-preset-warn"><?php esc_html_e( 'Negative', 'neoadaptive-ai-support' ); ?></a>
	<a href="<?php echo esc_url( $preset_urls['closed'] ); ?>" class="ecomai-preset-chip"><?php esc_html_e( 'Closed', 'neoadaptive-ai-support' ); ?></a>
	<?php // Custom-tag chip — a shortcut: opens the filters card + focuses the Custom tag input. ?>
	<button type="button" class="ecomai-preset-chip ecomai-conv-custom-tag-shortcut" id="ecomai-conv-custom-tag-shortcut"><?php esc_html_e( 'Custom tag…', 'neoadaptive-ai-support' ); ?></button>
</div>

<!-- Summary tile strip: totals of the filtered list (SQL aggregate of
     ECOMAI_Conversation::get_all()), not of the page. -->
<div class="ecomai-conv-summary">
	<div class="ecomai-conv-summary-label">
		<?php if ( $filters_active ) : ?>
			<?php esc_html_e( 'Filtered totals', 'neoadaptive-ai-support' ); ?>
		<?php else : ?>
			<?php esc_html_e( 'Overview', 'neoadaptive-ai-support' ); ?>
		<?php endif; ?>
	</div>
	<div class="ecomai-conv-summary-tiles">
		<div class="ecomai-conv-tile" data-tile-key="matches">
			<div class="ecomai-conv-tile-value"><?php echo esc_html( number_format_i18n( $total ) ); ?></div>
			<div class="ecomai-conv-tile-label"><?php esc_html_e( 'Matches', 'neoadaptive-ai-support' ); ?></div>
		</div>
		<div class="ecomai-conv-tile <?php echo $sum_escalated > 0 ? 'ecomai-conv-tile--alert' : ''; ?>" data-tile-key="escalated">
			<div class="ecomai-conv-tile-value"><?php echo esc_html( $sum_escalated ); ?></div>
			<div class="ecomai-conv-tile-label"><?php esc_html_e( 'Escalated', 'neoadaptive-ai-support' ); ?></div>
		</div>
		<div class="ecomai-conv-tile <?php echo $sum_escalated_cancelled > 0 ? 'ecomai-conv-tile--warn' : ''; ?>" data-tile-key="escalated_cancelled" title="<?php esc_attr_e( 'Conversations the customer escalated but cancelled before any agent picked them up.', 'neoadaptive-ai-support' ); ?>">
			<div class="ecomai-conv-tile-value"><?php echo esc_html( $sum_escalated_cancelled ); ?></div>
			<div class="ecomai-conv-tile-label"><?php esc_html_e( 'ESC & Cancelled', 'neoadaptive-ai-support' ); ?></div>
		</div>
		<div class="ecomai-conv-tile <?php echo $sum_with_agent > 0 ? 'ecomai-conv-tile--active' : ''; ?>" data-tile-key="with_agent">
			<div class="ecomai-conv-tile-value"><?php echo esc_html( $sum_with_agent ); ?></div>
			<div class="ecomai-conv-tile-label"><?php esc_html_e( 'With agent', 'neoadaptive-ai-support' ); ?></div>
		</div>
		<div class="ecomai-conv-tile" data-tile-key="active">
			<div class="ecomai-conv-tile-value"><?php echo esc_html( $sum_active ); ?></div>
			<div class="ecomai-conv-tile-label"><?php esc_html_e( 'Active', 'neoadaptive-ai-support' ); ?></div>
		</div>
		<div class="ecomai-conv-tile" data-tile-key="today">
			<div class="ecomai-conv-tile-value"><?php echo esc_html( $sum_today ); ?></div>
			<div class="ecomai-conv-tile-label"><?php esc_html_e( 'Today', 'neoadaptive-ai-support' ); ?></div>
		</div>
		<div class="ecomai-conv-tile <?php echo ( $sum_rated > 0 && $sum_avg_rating < 3 ) ? 'ecomai-conv-tile--warn' : ''; ?>" data-tile-key="avg_rating">
			<div class="ecomai-conv-tile-value">
				<?php if ( $sum_rated > 0 ) : ?>
					<?php echo esc_html( $sum_avg_rating ); ?>★
				<?php else : ?>
					—
				<?php endif; ?>
			</div>
			<div class="ecomai-conv-tile-label"><?php echo esc_html( sprintf( /* translators: %d: number */ __( 'Avg rating (%d)', 'neoadaptive-ai-support' ), $sum_rated ) ); ?></div>
		</div>
		<div class="ecomai-conv-tile <?php echo $sum_low_rated > 0 ? 'ecomai-conv-tile--warn' : ''; ?>" data-tile-key="low_rated">
			<div class="ecomai-conv-tile-value"><?php echo esc_html( $sum_low_rated ); ?></div>
			<div class="ecomai-conv-tile-label"><?php esc_html_e( 'Low rated (1–2★)', 'neoadaptive-ai-support' ); ?></div>
		</div>
	</div>
</div>

<!-- Bulk Actions -->
<form id="ecomai-bulk-form">
	<?php if ( current_user_can( 'manage_options' ) ) : ?>
	<div class="ecomai-table-toolbar">
		<div class="ecomai-bulk-actions">
			<select id="ecomai-bulk-action-select" class="ecomai-select ecomai-select-sm">
				<option value=""><?php esc_html_e( 'Bulk Action', 'neoadaptive-ai-support' ); ?></option>
				<?php if ( '1' === $archived ) : ?>
					<option value="unarchive"><?php esc_html_e( 'Unarchive Selected', 'neoadaptive-ai-support' ); ?></option>
				<?php else : ?>
					<option value="archive"><?php esc_html_e( 'Archive Selected', 'neoadaptive-ai-support' ); ?></option>
				<?php endif; ?>
				<option value="delete"><?php esc_html_e( 'Delete Selected', 'neoadaptive-ai-support' ); ?></option>
					<option value="reclassify_tags"><?php esc_html_e( 'Reclassify Tags', 'neoadaptive-ai-support' ); ?></option>
					<option value="reclassify_sentiment"><?php esc_html_e( 'Reclassify Sentiment', 'neoadaptive-ai-support' ); ?></option>
					<option value="reclassify_all"><?php esc_html_e( 'Reclassify Tags + Sentiment', 'neoadaptive-ai-support' ); ?></option>
					<?php do_action( 'ecomai_conversations_bulk_options' ); ?>
			</select>
			<button type="button" id="ecomai-bulk-apply-btn" class="ecomai-btn ecomai-btn-secondary ecomai-btn-sm"><?php esc_html_e( 'Apply', 'neoadaptive-ai-support' ); ?></button>
		</div>
		<span class="ecomai-text-muted ecomai-text-sm" id="ecomai-selected-count"></span>
	</div>
	<?php endif; ?>

	<div class="ecomai-card">
		<div class="ecomai-card-body ecomai-p-0 ecomai-conv-table-wrap">
			<table class="ecomai-table ecomai-table-conversations">
				<thead>
					<tr>
						<?php if ( current_user_can( 'manage_options' ) ) : ?>
						<th class="ecomai-col-check"><input type="checkbox" id="ecomai-select-all" aria-label="<?php esc_attr_e( 'Select all', 'neoadaptive-ai-support' ); ?>"></th>
						<?php endif; ?>
						<th class="ecomai-col-id"><?php esc_html_e( 'ID', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-session"><?php esc_html_e( 'Session', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-user"><?php esc_html_e( 'User', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-messages"><?php esc_html_e( 'Messages', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-status"><?php esc_html_e( 'Status', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-handler"><?php esc_html_e( 'Handled by', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-tags"><?php esc_html_e( 'Tags', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-sentiment"><?php esc_html_e( 'Sentiment', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-escalated"><?php esc_html_e( 'Escalated', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-rating"><?php esc_html_e( 'Rating', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-started"><?php esc_html_e( 'Started', 'neoadaptive-ai-support' ); ?></th>
						<th class="ecomai-col-actions"><?php esc_html_e( 'Actions', 'neoadaptive-ai-support' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $conversations ) ) : ?>
						<tr><td colspan="13" class="ecomai-empty-row"><?php esc_html_e( 'No conversations found.', 'neoadaptive-ai-support' ); ?></td></tr>
					<?php else : ?>
						<?php foreach ( $conversations as $conv ) : ?>
							<tr class="ecomai-conv-row" data-id="<?php echo esc_attr( $conv['id'] ); ?>" data-session="<?php echo esc_attr( $conv['session_id'] ); ?>" tabindex="0" aria-expanded="false" aria-controls="ecomai-detail-<?php echo esc_attr( $conv['id'] ); ?>">
								<?php if ( current_user_can( 'manage_options' ) ) : ?>
								<td class="ecomai-col-check"><input type="checkbox" name="ids[]" value="<?php echo esc_attr( $conv['id'] ); ?>" class="ecomai-row-checkbox"></td>
							<?php endif; ?>
								<td class="ecomai-col-id">#<?php echo absint( $conv['id'] ); ?></td>
								<td class="ecomai-col-session"><code class="ecomai-session-id"><?php echo esc_html( substr( $conv['session_id'], 0, 10 ) . '…' ); ?></code></td>
								<td class="ecomai-col-user">
									<?php if ( ! empty( $conv['user_name'] ) || $conv['user_email'] ) : ?>
										<div>
											<?php if ( ! empty( $conv['user_name'] ) ) : ?>
												<strong class="ecomai-conv-user-line" title="<?php echo esc_attr( $conv['user_name'] ); ?>"><?php echo esc_html( $conv['user_name'] ); ?></strong>
											<?php endif; ?>
											<?php if ( $conv['user_email'] ) : ?>
												<span class="ecomai-conv-user-line" title="<?php echo esc_attr( $conv['user_email'] ); ?>"><?php echo esc_html( $conv['user_email'] ); ?></span>
											<?php endif; ?>
											<?php if ( ! empty( $conv['user_phone'] ) ) : ?>
												<br><small class="ecomai-text-muted"><?php echo esc_html( $conv['user_phone'] ); ?></small>
											<?php endif; ?>
										</div>
									<?php else : ?>
										<span class="ecomai-text-muted"><?php esc_html_e( 'Guest', 'neoadaptive-ai-support' ); ?></span>
										<?php $ecomai_first_words = ECOMAI_Conversation::first_customer_words( $conv ); ?>
										<?php if ( '' !== $ecomai_first_words ) : ?>
											<br><small class="ecomai-text-muted ecomai-conv-first-words" title="<?php echo esc_attr( $ecomai_first_words ); ?>">“<?php echo esc_html( $ecomai_first_words ); ?>”</small>
										<?php endif; ?>
									<?php endif; ?>
								</td>
								<td class="ecomai-col-messages"><?php echo absint( $conv['message_count'] ); ?></td>
								<td class="ecomai-col-status">
					<?php
							$row_status = $conv['status'];
							$status_display = esc_html( ucfirst( str_replace( '_', ' ', $row_status ) ) );

						if ( $row_status === 'active' ) {
							// If the customer hasn't pinged presence or sent a message in the
							// last 5 minutes, the tab is almost certainly closed. Show "Idle"
							// instead of a green "Active" badge that suggests a live customer.
							if ( ecomai_is_conversation_fresh( $conv ) ) {
									$status_display = esc_html__( 'Active', 'neoadaptive-ai-support' );
								} else {
									$status_display = esc_html__( 'Idle', 'neoadaptive-ai-support' );
									$row_status = 'idle'; // Use the idle badge style.
								}
							} elseif ( $row_status === 'idle' ) {
								$status_display = esc_html__( 'Idle', 'neoadaptive-ai-support' );
							} elseif ( $row_status === 'with_agent' ) {
							// Read from the bulk pre-fetched hash (latest session with status 'active').
								$agent_display_name = isset( $row_active_agent[ (int) $conv['id'] ] ) ? $row_active_agent[ (int) $conv['id'] ] : '';
								if ( $agent_display_name ) {
									$status_display = sprintf(
										/* translators: %s: agent display name. */
										esc_html__( 'With %s', 'neoadaptive-ai-support' ),
										esc_html( $agent_display_name )
									);
								} else {
									$status_display = esc_html__( 'With Agent', 'neoadaptive-ai-support' );
								}
							} elseif ( $row_status === 'escalated' ) {
								$status_display = esc_html__( 'Escalated', 'neoadaptive-ai-support' );
							} elseif ( $row_status === 'closed' ) {
								$status_display = esc_html__( 'Closed', 'neoadaptive-ai-support' );
							} elseif ( $row_status === 'blocked' ) {
								$status_display = esc_html__( 'Blocked', 'neoadaptive-ai-support' );
							}
						?>
						<span class="ecomai-badge ecomai-badge-<?php echo esc_attr( $row_status ); ?>"><?php echo wp_kses_post( $status_display ); ?></span>
						<?php if ( ! empty( $conv['archived'] ) ) : ?>
							<span class="ecomai-badge ecomai-badge-archived"><?php esc_html_e( 'Archived', 'neoadaptive-ai-support' ); ?></span>
						<?php endif; ?>
				</td>
								<td class="ecomai-col-handler">
									<?php
									// "Handled by" column — most recent agent session that ACTUALLY
									// engaged with the conversation. An escalated conversation with
									// no engaged session is "Unhandled"; a pure-AI conversation is "AI".
									//
									// Only sessions where the agent actually engaged count:
									//   1. status='active' — the agent is handling it now;
									//   2. status IN ('handed_back','closed') AND first_response_at IS NOT NULL —
									//      the agent replied at least once before handing back or closing.
									// Read from the bulk pre-fetched hash.
									echo wp_kses_post(
										ECOMAI_Admin::conversation_handler_chip(
											isset( $row_handler[ (int) $conv['id'] ] ) ? $row_handler[ (int) $conv['id'] ] : null,
											! empty( $conv['escalated'] )
										)
									);
									?>
								</td>
								<td class="ecomai-col-tags">
									<?php
									$conv_tags = ! empty( $conv['tags'] ) ? array_filter( array_map( 'trim', explode( ',', $conv['tags'] ) ) ) : array();
									$has_order = ! empty( $conv['session_id'] ) && isset( $session_has_order[ $conv['session_id'] ] );
									if ( ! empty( $conv_tags ) || $has_order ) :
										// The Ordered badge comes first. A click filters the list to the
										// conversations with orders.
										if ( $has_order ) : ?>
											<a href="<?php echo esc_url( $preset_urls['with_orders'] ); ?>" class="ecomai-tag-badge ecomai-tag-badge--ordered" title="<?php esc_attr_e( 'This conversation has at least one attributed order. Click to filter to all conversations with orders.', 'neoadaptive-ai-support' ); ?>"><?php echo esc_html( __( 'Ordered', 'neoadaptive-ai-support' ) ); ?></a>
										<?php endif;
										foreach ( $conv_tags as $ct ) :
											$ct_badge_key = ECOMAI_Conversation::tag_badge_key( $ct );
											if ( isset( $tag_badges[ $ct_badge_key ] ) ) :
												$tb = $tag_badges[ $ct_badge_key ];
												$tag_badge_class = ! empty( $tb['class'] ) ? ' ' . sanitize_html_class( $tb['class'] ) : '';
												$tag_badge_style = empty( $tb['class'] ) ? 'background:' . esc_attr( $tb['color'] ) . ';' : '';
												?>
												<span class="ecomai-tag-badge<?php echo esc_attr( $tag_badge_class ); ?>"<?php echo $tag_badge_style ? ' style="' . esc_attr( $tag_badge_style ) . '"' : ''; ?>><?php echo esc_html( $tb['label'] ); ?></span>
												<?php
											else :
												// Custom tag (not in the built-in list). Render with a
												// neutral-slate badge so it shows up — previously these were silently dropped,
												// which made custom tags look like they "weren't working" even though
												// they were correctly stored in the database.
												?>
												<span class="ecomai-tag-badge ecomai-tag-badge--custom" title="<?php esc_attr_e( 'Custom tag', 'neoadaptive-ai-support' ); ?>"><?php echo esc_html( $ct ); ?></span>
												<?php
											endif;
										endforeach;
									else : ?>
										<span class="ecomai-tag-badge ecomai-tag-none">&mdash;</span>
									<?php endif; ?>
								</td>
								<td class="ecomai-col-sentiment">
									<?php
									$conv_sentiment = ! empty( $conv['sentiment'] ) ? $conv['sentiment'] : 'neutral';
									if ( isset( $sentiment_badges[ $conv_sentiment ] ) ) :
										$sb = $sentiment_badges[ $conv_sentiment ];
									?>
										<span class="ecomai-sentiment-badge" style="color:<?php echo esc_attr( $sb['color'] ); ?>;" title="<?php echo esc_attr( $sb['label'] ); ?>"><?php echo esc_html( $sb['label'] ); ?></span>
									<?php else : ?>
										<span class="ecomai-text-muted">—</span>
									<?php endif; ?>
								</td>
								<td class="ecomai-col-escalated">
									<?php if ( $conv['escalated'] ) : ?>
										<span class="ecomai-badge ecomai-badge-warning"><?php esc_html_e( 'Yes', 'neoadaptive-ai-support' ); ?></span>
										<?php
										// Time-to-handle badge: time from the escalation entering the queue to its
										// resolution:
										//   • takeover: queue.created_at → agent_sessions.taken_over_at  (⚡ green)
										//   • cancel:   queue.created_at → queue.handled_at              (⏱ amber)
										// Queue row and takeover time come from the bulk pre-fetched hashes.
										$_q = isset( $row_queue[ (int) $conv['id'] ] ) ? $row_queue[ (int) $conv['id'] ] : null;

										$badge_kind     = '';   // 'takeover' or 'cancel'
										$badge_seconds  = null;
										$badge_icon     = '';
										$badge_title    = '';

										if ( $_q ) {
											if ( $_q['status'] === 'cancelled' && $_q['handled_at'] ) {
												$badge_kind    = 'cancel';
												$badge_seconds = max( 0, strtotime( $_q['handled_at'] ) - strtotime( $_q['created_at'] ) );
												$badge_icon    = '';  // ⏱
												$badge_title   = __( 'Time the customer waited before cancelling', 'neoadaptive-ai-support' );
											} else {
												$takeover_at = isset( $row_takeover_at[ (int) $conv['id'] ] ) ? $row_takeover_at[ (int) $conv['id'] ] : '';
												if ( $takeover_at ) {
													$badge_kind    = 'takeover';
													$badge_seconds = max( 0, strtotime( $takeover_at ) - strtotime( $_q['created_at'] ) );
													$badge_icon    = ''; // ⚡
													$badge_title   = __( 'Time it took for an agent to take over', 'neoadaptive-ai-support' );
												}
											}
										}

										// Fallback for rows without a queue row, also bulk pre-fetched.
										if ( $badge_seconds === null && isset( $row_legacy_response[ (int) $conv['id'] ] ) ) {
											$badge_kind    = 'takeover';
											$badge_seconds = (int) $row_legacy_response[ (int) $conv['id'] ];
											$badge_icon    = ''; // ⚡
											$badge_title   = __( 'Agent response time', 'neoadaptive-ai-support' );
										}

										if ( $badge_seconds !== null ) :
											$bs = (int) $badge_seconds;
											if ( $bs < 60 ) {
												$badge_label = $bs . 's';
											} elseif ( $bs < 3600 ) {
												$badge_label = floor( $bs / 60 ) . 'm ' . ( $bs % 60 ) . 's';
											} else {
												$badge_label = floor( $bs / 3600 ) . 'h ' . floor( ( $bs % 3600 ) / 60 ) . 'm';
											}
											// Same buckets for takeover and cancel: <2 min green, 2–5 min amber,
											// >5 min red. The icon tells the outcome (⚡ takeover, ⏱ cancel).
											$badge_class = $bs < 120 ? 'ecomai-rt-fast' : ( $bs < 300 ? 'ecomai-rt-medium' : 'ecomai-rt-slow' );
										?>
											<span class="ecomai-badge ecomai-response-time <?php echo esc_attr( $badge_class ); ?>" title="<?php echo esc_attr( $badge_title ); ?>"><?php echo esc_html( $badge_icon ); ?> <?php echo esc_html( $badge_label ); ?></span>
										<?php endif; ?>
									<?php else : ?>
										<span class="ecomai-text-muted">—</span>
									<?php endif; ?>
								</td>
								<td class="ecomai-col-rating ecomai-text-center">
									<?php if ( ! empty( $conv['satisfaction_rating'] ) && $conv['satisfaction_rating'] > 0 ) : ?>
										<span class="ecomai-rating-stars" title="<?php echo absint( $conv['satisfaction_rating'] ); ?>/5 stars"><?php echo esc_html( str_repeat( '★', $conv['satisfaction_rating'] ) . str_repeat( '☆', max( 0, 5 - $conv['satisfaction_rating'] ) ) ); ?></span>
									<?php else : ?>
										<span class="ecomai-text-muted ecomai-text-sm">—</span>
									<?php endif; ?>
								</td>
								<td class="ecomai-col-started ecomai-text-muted ecomai-text-sm"><?php
									// started_at is stored by current_time('mysql') in whatever WP timezone
									// is configured (often UTC on managed hosting). To always show the
									// admin's wall-clock time we compute a UTC epoch here and let JS
									// format it in the browser's local timezone below.
									$started_dt = ! empty( $conv['started_at'] ) ? date_create_from_format( 'Y-m-d H:i:s', $conv['started_at'], wp_timezone() ) : false;
									if ( $started_dt ) {
										$utc_ms  = $started_dt->getTimestamp() * 1000;
										$fallback = $started_dt->setTimezone( wp_timezone() )->format( 'd/m/Y H:i' );
										echo '<span class="ecomai-local-time" data-utc-ms="' . esc_attr( (string) $utc_ms ) . '">' . esc_html( $fallback ) . '</span>';
									} else {
										echo esc_html( $conv['started_at'] ?? '' );
									}
								?></td>
								<td class="ecomai-col-actions">
									<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-expand-conv" data-session="<?php echo esc_attr( $conv['session_id'] ); ?>" title="<?php esc_attr_e( 'View conversation', 'neoadaptive-ai-support' ); ?>">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
									</button>
									<?php if ( current_user_can( 'manage_options' ) ) : ?>
									<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-danger ecomai-delete-conv" data-id="<?php echo esc_attr( $conv['id'] ); ?>" title="<?php esc_attr_e( 'Delete', 'neoadaptive-ai-support' ); ?>">
										<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
									</button>
									<?php endif; ?>
								</td>
							</tr>
							<!-- Expandable Row -->
							<tr class="ecomai-conv-detail-row ecomai-hidden" id="ecomai-detail-<?php echo esc_attr( $conv['id'] ); ?>" data-escalated="<?php echo esc_attr( $conv['escalated'] ? '1' : '0' ); ?>" data-status="<?php echo esc_attr( $conv['status'] ); ?>">
								<td colspan="13">
									<div class="ecomai-conv-detail-wrapper">
										<?php
										// --- Order Banner: deterministic, SQL-based ---------------
										// Shows each WooCommerce order attributed to this chat session.
										$session_orders = array();
										if ( isset( ECOMAI()->woocommerce ) && ECOMAI()->woocommerce ) {
											$session_orders = ECOMAI()->woocommerce->get_orders_for_session( $conv['session_id'] );
										}
										if ( ! empty( $session_orders ) ) :
											$order_status_icon = function( $status ) {
												switch ( $status ) {
													case 'completed':    return '✅';
													case 'processing':   return '🟢';
													case 'on-hold':      return '⏸️';
													case 'pending':      return '⏳';
													case 'cancelled':    return '❌';
													case 'refunded':     return '↩️';
													case 'failed':       return '⚠️';
													default:             return '🧾';
												}
											};
											?>
											<div class="ecomai-order-banner" data-count="<?php echo esc_attr( count( $session_orders ) ); ?>">
												<div class="ecomai-order-banner-title">
													<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M9 11l3 3l8-8"></path><path d="M20 12v7a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h9"></path></svg>
													<?php
													echo esc_html( sprintf(
														/* translators: %d = number of orders */
														_n( '%d WooCommerce order attributed to this conversation', '%d WooCommerce orders attributed to this conversation', count( $session_orders ), 'neoadaptive-ai-support' ),
														count( $session_orders )
													) );
													?>
												</div>
												<ul class="ecomai-order-banner-list">
													<?php foreach ( $session_orders as $so ) : ?>
														<li class="ecomai-order-banner-item ecomai-order-status--<?php echo esc_attr( $so['status'] ); ?>">
															<span class="ecomai-order-banner-icon" aria-hidden="true"><?php echo esc_html( $order_status_icon( $so['status'] ) ); ?></span>
															<a href="<?php echo esc_url( $so['edit_url'] ); ?>" class="ecomai-order-banner-link" target="_blank" rel="noopener noreferrer">
																<?php
																printf(
																	/* translators: 1: order number, 2: status label, 3: total, 4: date */
																	esc_html__( 'Order #%1$s — %2$s — %3$s — %4$s', 'neoadaptive-ai-support' ),
																	esc_html( $so['number'] ),
																	esc_html( $so['status_label'] ),
																	esc_html( $so['total_formatted'] ),
																	esc_html( $so['date_created'] )
																);
																?>
															</a>
															<?php
															/**
															 * Fires after the link of an order attributed to a conversation.
															 *
															 * @param array $so   The order row.
															 * @param array $conv The conversation row.
															 */
															do_action( 'ecomai_conversation_order_tags', $so, $conv );
															?>
														</li>
													<?php endforeach; ?>
												</ul>
											</div>
										<?php endif; ?>
										<?php
										// Blocked banner — shown when the conversation has been blocked.
										// Surfaces who blocked the user, why, and when so admins don't
										// have to dig through the audit table to understand history.
										if ( 'blocked' === $conv['status'] ) :
											$blocker_name = '';
											if ( ! empty( $conv['blocked_by'] ) ) {
												$blocker_user = get_userdata( (int) $conv['blocked_by'] );
												$blocker_name = $blocker_user ? $blocker_user->display_name : __( 'Unknown user', 'neoadaptive-ai-support' );
											}
											$blocked_reason_txt = ! empty( $conv['blocked_reason'] ) ? $conv['blocked_reason'] : __( 'No reason provided', 'neoadaptive-ai-support' );

											// Timestamp handling:
											// - New records are stored as GMT via current_time( 'mysql', true ).
											// - Legacy records may have been stored in site-local time; we still
											//   parse them as UTC here, which is consistent with how WordPress
											//   treats stored datetimes when converting to display via wp_date().
											// - Output is forced to European day-first format ("21 April 2026
											//   at 20:46") instead of the admin's date_format option, which
											//   many installs leave on the American F j, Y default.
											$blocked_at_raw = ! empty( $conv['blocked_at'] ) ? $conv['blocked_at'] : '';
											$blocked_at_fmt = '';
											if ( $blocked_at_raw ) {
												try {
													$blocked_dt     = new DateTime( $blocked_at_raw, new DateTimeZone( 'UTC' ) );
													/* translators: blocked-on banner date format. j=day, F=month name, Y=year, H:i=24h time. Uses the site timezone. */
													$blocked_format = _x( 'j F Y \a\t H:i', 'blocked banner date format', 'neoadaptive-ai-support' );
													$blocked_at_fmt = wp_date( $blocked_format, $blocked_dt->getTimestamp() );
												} catch ( Exception $e ) {
													$blocked_at_fmt = $blocked_at_raw;
												}
											}
											?>
											<div class="ecomai-blocked-banner" role="note">
												<div class="ecomai-blocked-banner-header">
													<span class="ecomai-blocked-banner-icon" aria-hidden="true">🚫</span>
													<span class="ecomai-blocked-banner-title"><?php esc_html_e( 'User blocked', 'neoadaptive-ai-support' ); ?></span>
												</div>
												<div class="ecomai-blocked-banner-body">
													<?php if ( $blocker_name ) : ?>
														<div class="ecomai-blocked-banner-row">
															<span class="ecomai-blocked-banner-label"><?php esc_html_e( 'Blocked by', 'neoadaptive-ai-support' ); ?>:</span>
															<span class="ecomai-blocked-banner-value"><?php echo esc_html( $blocker_name ); ?></span>
														</div>
													<?php endif; ?>
													<div class="ecomai-blocked-banner-row ecomai-blocked-banner-row--reason">
														<span class="ecomai-blocked-banner-label"><?php esc_html_e( 'Reason', 'neoadaptive-ai-support' ); ?>:</span>
														<span class="ecomai-blocked-banner-value ecomai-blocked-banner-value--multiline"><?php echo nl2br( esc_html( $blocked_reason_txt ) ); ?></span>
													</div>
													<?php if ( $blocked_at_fmt ) : ?>
														<div class="ecomai-blocked-banner-row">
															<span class="ecomai-blocked-banner-label"><?php esc_html_e( 'Blocked on', 'neoadaptive-ai-support' ); ?>:</span>
															<span class="ecomai-blocked-banner-value"><?php echo esc_html( $blocked_at_fmt ); ?></span>
														</div>
													<?php endif; ?>
												</div>
											</div>
										<?php endif; ?>
										<?php echo wp_kses( apply_filters( 'ecomai_conversation_summary_html', '', (int) $conv['id'], (string) $conv['session_id'] ), ECOMAI_Assets::allowed_html() ); ?>
										<div class="ecomai-conv-thread" id="ecomai-thread-<?php echo esc_attr( $conv['id'] ); ?>">
											<div class="ecomai-loading-thread">
												<span><?php esc_html_e( 'Loading conversation…', 'neoadaptive-ai-support' ); ?></span>
											</div>
										</div>
										<?php
										/**
										 * Buttons a filter adds next to Take Over in the conversation details (HTML).
										 *
										 * @param string $html Buttons.
										 * @param array  $conv Conversation row.
										 */
										$ecomai_extra_actions = (string) apply_filters( 'ecomai_conversation_action_buttons', '', $conv );
										?>
										<?php if ( $conv['escalated'] || '' !== $ecomai_extra_actions ) : ?>
											<div class="ecomai-conv-actions">
												<?php if ( $conv['escalated'] ) : ?>
													<button type="button" class="ecomai-btn ecomai-btn-primary ecomai-takeover-conv"
														data-id="<?php echo esc_attr( $conv['id'] ); ?>"
														data-session="<?php echo esc_attr( $conv['session_id'] ); ?>"
														data-email="<?php echo esc_attr( $conv['user_email'] ); ?>"
														data-name="<?php echo esc_attr( $conv['user_name'] ?: 'Guest' ); ?>"
														data-phone="<?php echo esc_attr( $conv['user_phone'] ?? '' ); ?>">
														<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
														<?php esc_html_e( 'Take Over', 'neoadaptive-ai-support' ); ?>
													</button>
												<?php endif; ?>
												<?php echo wp_kses( $ecomai_extra_actions, ECOMAI_Assets::allowed_html() ); ?>
											</div>
										<?php endif; ?>
										<!-- Tag Editing Section -->
										<div class="ecomai-tag-section" id="ecomai-tags-section-<?php echo esc_attr( $conv['id'] ); ?>" data-session="<?php echo esc_attr( $conv['session_id'] ); ?>">
											<div class="ecomai-tag-section-title"><?php esc_html_e( 'Tags', 'neoadaptive-ai-support' ); ?></div>
											<div class="ecomai-tag-edit" id="ecomai-tag-edit-<?php echo esc_attr( $conv['id'] ); ?>">
												<?php
												$edit_tags = ! empty( $conv['tags'] ) ? array_filter( array_map( 'trim', explode( ',', $conv['tags'] ) ) ) : array();
												foreach ( $edit_tags as $et ) :
													$et_badge_key = ECOMAI_Conversation::tag_badge_key( $et );
													if ( isset( $tag_badges[ $et_badge_key ] ) ) :
														$etb = $tag_badges[ $et_badge_key ];
														$et_badge_class = ! empty( $etb['class'] ) ? ' ' . sanitize_html_class( $etb['class'] ) : '';
														$et_badge_style = empty( $etb['class'] ) ? 'background:' . esc_attr( $etb['color'] ) . ';' : '';
														?>
														<span class="ecomai-tag-badge ecomai-tag-removable<?php echo esc_attr( $et_badge_class ); ?>"<?php echo $et_badge_style ? ' style="' . esc_attr( $et_badge_style ) . '"' : ''; ?> data-tag="<?php echo esc_attr( $et ); ?>"><?php echo esc_html( $etb['label'] ); ?><span class="ecomai-tag-remove" data-tag="<?php echo esc_attr( $et ); ?>" data-conv-id="<?php echo esc_attr( $conv['id'] ); ?>">&times;</span></span>
														<?php
													else :
														// Custom tag — render as a removable neutral-slate badge so
														// custom tags can be removed from the UI too.
														?>
														<span class="ecomai-tag-badge ecomai-tag-badge--custom ecomai-tag-removable" data-tag="<?php echo esc_attr( $et ); ?>" title="<?php esc_attr_e( 'Custom tag', 'neoadaptive-ai-support' ); ?>"><?php echo esc_html( $et ); ?><span class="ecomai-tag-remove" data-tag="<?php echo esc_attr( $et ); ?>" data-conv-id="<?php echo esc_attr( $conv['id'] ); ?>">&times;</span></span>
														<?php
													endif;
												endforeach;
												?>
												<select class="ecomai-tag-add-select" data-conv-id="<?php echo esc_attr( $conv['id'] ); ?>">
													<option value="">+ <?php esc_html_e( 'Add tag', 'neoadaptive-ai-support' ); ?></option>
													<?php foreach ( $tag_badges as $tkey => $tinfo ) : ?>
														<?php if ( ! in_array( $tkey, $edit_tags, true ) ) : ?>
															<option value="<?php echo esc_attr( $tkey ); ?>"><?php echo esc_html( $tinfo['label'] ); ?></option>
														<?php endif; ?>
													<?php endforeach; ?>
												</select>
												<input type="text" class="ecomai-tag-new-input" data-conv-id="<?php echo esc_attr( $conv['id'] ); ?>" maxlength="40" placeholder="<?php esc_attr_e( 'Custom tag', 'neoadaptive-ai-support' ); ?>" aria-label="<?php esc_attr_e( 'Custom tag', 'neoadaptive-ai-support' ); ?>">
												<?php echo wp_kses( apply_filters( 'ecomai_conversation_extra_buttons', '', 'tags', (int) $conv['id'], (string) $conv['session_id'] ), ECOMAI_Assets::allowed_html() ); ?>
											</div>
										</div>
										<!-- Sentiment Editing Section -->
										<div class="ecomai-sentiment-section" id="ecomai-sentiment-section-<?php echo esc_attr( $conv['id'] ); ?>" data-session="<?php echo esc_attr( $conv['session_id'] ); ?>">
											<div class="ecomai-tag-section-title"><?php esc_html_e( 'Sentiment', 'neoadaptive-ai-support' ); ?></div>
											<div class="ecomai-sentiment-edit">
												<?php
												$conv_sentiment = ! empty( $conv['sentiment'] ) ? $conv['sentiment'] : 'neutral';
												$conv_sb = isset( $sentiment_badges[ $conv_sentiment ] ) ? $sentiment_badges[ $conv_sentiment ] : $sentiment_badges['neutral'];
												?>
												<span class="ecomai-sentiment-current" id="ecomai-sentiment-display-<?php echo esc_attr( $conv['id'] ); ?>" style="color:<?php echo esc_attr( $conv_sb['color'] ); ?>;">
													<?php echo esc_html( $conv_sb['label'] ); ?>
												</span>
												<select class="ecomai-sentiment-select" data-conv-id="<?php echo esc_attr( $conv['id'] ); ?>" data-session="<?php echo esc_attr( $conv['session_id'] ); ?>">
													<?php foreach ( $sentiment_badges as $skey => $sinfo ) : ?>
														<option value="<?php echo esc_attr( $skey ); ?>" <?php selected( $conv_sentiment, $skey ); ?>><?php echo esc_html( $sinfo['label'] ); ?></option>
													<?php endforeach; ?>
												</select>
												<?php echo wp_kses( apply_filters( 'ecomai_conversation_extra_buttons', '', 'sentiment', (int) $conv['id'], (string) $conv['session_id'] ), ECOMAI_Assets::allowed_html() ); ?>
											</div>
										</div>
									</div>
								</td>
							</tr>
						<?php endforeach; ?>
					<?php endif; ?>
				</tbody>
			</table>
		</div>
	</div>
</form>

<!-- Pagination -->
<?php if ( $total_pages > 1 ) : ?>
	<div class="ecomai-pagination ecomai-mt-16">
		<?php
		// Every filter of the screen is carried from page to page. Empty values
		// are left out; '0' is a real value ("not escalated", "without orders").
		$page_params = array( 'page' => 'ecomai-conversations' );
		$page_filters = array(
			'search'     => $search,
			'status'     => $status,
			'escalated'  => $escalated,
			'archived'   => $archived,
			'date_from'  => $date_from,
			'date_to'    => $date_to,
			'rating'     => $rating,
			'tag'        => $tag,
			'sentiment'  => $sentiment,
			'has_orders' => $has_orders,
			'handler'    => $handler,
			'sort'       => $sort,
		);
		foreach ( $page_filters as $page_filter_key => $page_filter_value ) {
			if ( '' !== (string) $page_filter_value ) {
				$page_params[ $page_filter_key ] = $page_filter_value;
			}
		}
		$base_url = admin_url( 'admin.php?' . http_build_query( $page_params ) );

		// Compact pagination: First / Prev / a sliding window of about 7 page
		// numbers around the current page / Next / Last, with an ellipsis (…) over
		// any gap.
		$page_btn = function ( $url, $label, $is_active = false, $extra_class = '', $aria_label = '' ) {
			$cls = 'ecomai-page-btn';
			if ( $is_active )      { $cls .= ' ecomai-page-active'; }
			if ( '' !== $extra_class ) { $cls .= ' ' . $extra_class; }
			printf(
				'<a href="%1$s" class="%2$s"%3$s>%4$s</a>',
				esc_url( $url ),
				esc_attr( $cls ),
				'' !== $aria_label ? ' aria-label="' . esc_attr( $aria_label ) . '"' : '',
				wp_kses_post( $label )
			);
		};
		$page_dots = function () {
			echo '<span class="ecomai-page-btn ecomai-page-ellipsis" aria-hidden="true">…</span>';
		};

		// Window bounds — show ±3 around current page (7 numbered buttons).
		$window_size = 3;
		$win_start   = max( 1, $page - $window_size );
		$win_end     = min( $total_pages, $page + $window_size );

		// First + Prev (disabled when on page 1, but still rendered as muted
		// buttons so the layout doesn't shift between pages).
		if ( $page > 1 ) {
			$page_btn( $base_url . '&paged=1',           '« ' . esc_html__( 'First', 'neoadaptive-ai-support' ),    false, 'ecomai-page-nav', __( 'First page', 'neoadaptive-ai-support' ) );
			$page_btn( $base_url . '&paged=' . ( $page - 1 ), '‹ ' . esc_html__( 'Prev', 'neoadaptive-ai-support' ), false, 'ecomai-page-nav', __( 'Previous page', 'neoadaptive-ai-support' ) );
		} else {
			echo '<span class="ecomai-page-btn ecomai-page-nav ecomai-page-disabled" aria-hidden="true">« ' . esc_html__( 'First', 'neoadaptive-ai-support' ) . '</span>';
			echo '<span class="ecomai-page-btn ecomai-page-nav ecomai-page-disabled" aria-hidden="true">‹ ' . esc_html__( 'Prev', 'neoadaptive-ai-support' ) . '</span>';
		}

		// Leading ellipsis if window doesn't reach page 1.
		if ( $win_start > 1 ) {
			$page_btn( $base_url . '&paged=1', '1' );
			if ( $win_start > 2 ) { $page_dots(); }
		}

		// Sliding window of page numbers around current.
		for ( $i = $win_start; $i <= $win_end; $i++ ) {
			$page_btn( $base_url . '&paged=' . $i, (string) $i, $i === $page );
		}

		// Trailing ellipsis if window doesn't reach last page.
		if ( $win_end < $total_pages ) {
			if ( $win_end < $total_pages - 1 ) { $page_dots(); }
			$page_btn( $base_url . '&paged=' . $total_pages, (string) $total_pages );
		}

		// Next + Last (disabled when on last page).
		if ( $page < $total_pages ) {
			$page_btn( $base_url . '&paged=' . ( $page + 1 ),  esc_html__( 'Next', 'neoadaptive-ai-support' ) . ' ›',   false, 'ecomai-page-nav', __( 'Next page', 'neoadaptive-ai-support' ) );
			$page_btn( $base_url . '&paged=' . $total_pages,    esc_html__( 'Last', 'neoadaptive-ai-support' ) . ' »',   false, 'ecomai-page-nav', __( 'Last page', 'neoadaptive-ai-support' ) );
		} else {
			echo '<span class="ecomai-page-btn ecomai-page-nav ecomai-page-disabled" aria-hidden="true">' . esc_html__( 'Next', 'neoadaptive-ai-support' ) . ' ›</span>';
			echo '<span class="ecomai-page-btn ecomai-page-nav ecomai-page-disabled" aria-hidden="true">' . esc_html__( 'Last', 'neoadaptive-ai-support' ) . ' »</span>';
		}

		// Page count label — always visible so the admin knows the total.
		echo '<span class="ecomai-page-count">' . sprintf(
			/* translators: 1: current page, 2: total pages */
			esc_html__( 'Page %1$d of %2$d', 'neoadaptive-ai-support' ),
			(int) $page,
			(int) $total_pages
		) . '</span>';
		?>
	</div>
<?php endif; ?>
</div><!-- .ecomai-cn -->
<?php ECOMAI_Assets::print_script_file( 'ecomai-conversations-next', 'admin/assets/views/conversations-next.js' ); ?>

<?php ECOMAI_Assets::capture(); ?>
(function() {
	'use strict';

	var ajaxUrl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
	var tagNonce = '<?php echo esc_js( wp_create_nonce( 'ecomai_admin_nonce' ) ); ?>';

	var tagBadges = <?php echo wp_json_encode( $tag_badges ); ?>;

	// Older names of a tag are shown as that tag (aliases, see ECOMAI_Conversation::tag_badges()).
	var tagAliases = {};
	Object.keys( tagBadges ).forEach( function( key ) {
		( tagBadges[ key ].aliases || [] ).forEach( function( alias ) { tagAliases[ alias ] = key; } );
	} );
	function normaliseTagKey( tag ) {
		return tagAliases[ tag ] || tag;
	}

	function renderTagBadgeHtml( tag, removable, convId ) {
		var key = normaliseTagKey( tag );
		var tb = tagBadges[ key ];
		if ( ! tb ) {
			return removable
				? '<span class="ecomai-tag-badge ecomai-tag-badge--custom ecomai-tag-removable" data-tag="' + escHtml( tag ) + '">' + escHtml( tag ) + '<span class="ecomai-tag-remove" data-tag="' + escHtml( tag ) + '" data-conv-id="' + convId + '">&times;</span></span>'
				: '<span class="ecomai-tag-badge ecomai-tag-badge--custom">' + escHtml( tag ) + '</span>';
		}
		var extraClass = tb.class ? ' ' + tb.class : '';
		var style = tb.class ? '' : ' style="background:' + tb.color + ';"';
		var remove = removable ? '<span class="ecomai-tag-remove" data-tag="' + escHtml( tag ) + '" data-conv-id="' + convId + '">&times;</span>' : '';
		var data = removable ? ' data-tag="' + escHtml( tag ) + '"' : '';
		var removableClass = removable ? ' ecomai-tag-removable' : '';
		return '<span class="ecomai-tag-badge' + removableClass + extraClass + '"' + style + data + '>' + tb.icon + ' ' + tb.label + remove + '</span>';
	}

	// Local helper — the escHtml defined in the first IIFE is not in scope here.
	function escHtml( s ) {
		var d = document.createElement( 'div' );
		d.textContent = s == null ? '' : String( s );
		return d.innerHTML.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
	}

	/**
	 * Save tags for a conversation via AJAX.
	 */
	function saveTags( sessionId, tagsArray, convId ) {
		var fd = new FormData();
		fd.append( 'action', 'ecomai_set_conversation_tags' );
		fd.append( 'nonce', tagNonce );
		fd.append( 'session_id', sessionId );
		fd.append( 'tags', JSON.stringify( tagsArray ) );

		return fetch( ajaxUrl, { method: 'POST', body: fd } )
			.then( function( r ) { return r.json(); } )
			.then( function( res ) {
				if ( res.success ) {
					refreshTagDisplay( convId, tagsArray );
				}
				return res;
			});
	}

	/**
	 * Refresh the tag badges in the table row.
	 */
	function refreshTagDisplay( convId, tags ) {
		var row = document.querySelector( 'tr.ecomai-conv-row[data-id="' + convId + '"]' );
		if ( ! row ) return;
		var tagCell = row.querySelector( 'td.ecomai-col-tags' );
		if ( ! tagCell ) return;

		if ( tags.length === 0 ) {
			tagCell.innerHTML = '<span class="ecomai-tag-badge ecomai-tag-none">&mdash;</span>';
		} else {
			var html = '';
			tags.forEach( function( t ) {
				if ( t ) html += renderTagBadgeHtml( t, false, convId );
			});
			tagCell.innerHTML = html || '<span class="ecomai-tag-badge ecomai-tag-none">&mdash;</span>';
		}
	}

	/**
	 * Refresh the tag editing area in the detail row.
	 */
	function refreshTagEdit( convId, tags, sessionId ) {
		var editContainer = document.getElementById( 'ecomai-tag-edit-' + convId );
		if ( ! editContainer ) return;

		var html = '';
		tags.forEach( function( t ) {
			if ( t ) html += renderTagBadgeHtml( t, true, convId );
		});

		// Add dropdown with remaining tags.
		html += '<select class="ecomai-tag-add-select" data-conv-id="' + convId + '"><option value="">+ <?php echo esc_js( __( 'Add tag', 'neoadaptive-ai-support' ) ); ?></option>';
		Object.keys( tagBadges ).forEach( function( key ) {
			if ( tags.map( normaliseTagKey ).indexOf( key ) === -1 ) {
				html += '<option value="' + key + '">' + tagBadges[ key ].icon + ' ' + tagBadges[ key ].label + '</option>';
			}
		});
		html += '</select>';
		// A tag of your own: type it and press Enter.
		html += '<input type="text" class="ecomai-tag-new-input" data-conv-id="' + convId + '" maxlength="40" placeholder="<?php echo esc_js( __( 'Custom tag', 'neoadaptive-ai-support' ) ); ?>" aria-label="<?php echo esc_js( __( 'Custom tag', 'neoadaptive-ai-support' ) ); ?>">';

		// Another script can add controls to the tag editor (event detail.html).
		var tagEditorEvent = new CustomEvent( 'ecomai:conv-tag-editor', { detail: { convId: convId, sessionId: sessionId, html: '' } } );
		document.dispatchEvent( tagEditorEvent );
		html += String( tagEditorEvent.detail.html || '' );

		editContainer.innerHTML = html;
	}

	/**
	 * Get current tags from the edit container.
	 */
	function getCurrentTags( convId ) {
		var editContainer = document.getElementById( 'ecomai-tag-edit-' + convId );
		if ( ! editContainer ) return [];
		var badges = editContainer.querySelectorAll( '.ecomai-tag-removable' );
		var tags = [];
		badges.forEach( function( b ) {
			var tag = b.getAttribute( 'data-tag' );
			if ( tag ) tags.push( tag );
		});
		return tags;
	}

	// Event delegation for tag interactions.
	document.addEventListener( 'click', function( e ) {
		// Remove tag (X button).
		var removeBtn = e.target.closest( '.ecomai-tag-remove' );
		if ( removeBtn ) {
			e.preventDefault();
			e.stopPropagation();
			var tagToRemove = removeBtn.getAttribute( 'data-tag' );
			var convId = removeBtn.getAttribute( 'data-conv-id' );
			var section = document.getElementById( 'ecomai-tags-section-' + convId );
			var sessionId = section ? section.getAttribute( 'data-session' ) : '';
			var currentTags = getCurrentTags( convId );
			var newTags = currentTags.filter( function( t ) { return t !== tagToRemove; } );
			saveTags( sessionId, newTags, convId ).then( function() {
				refreshTagEdit( convId, newTags, sessionId );
			});
			return;
		}

	});

	// Add tag via dropdown.
	document.addEventListener( 'change', function( e ) {
		if ( ! e.target.classList.contains( 'ecomai-tag-add-select' ) ) return;
		var select = e.target;
		var tagToAdd = select.value;
		if ( ! tagToAdd ) return;

		var convId = select.getAttribute( 'data-conv-id' );
		var section = document.getElementById( 'ecomai-tags-section-' + convId );
		var sessionId = section ? section.getAttribute( 'data-session' ) : '';
		var currentTags = getCurrentTags( convId );

		if ( currentTags.indexOf( tagToAdd ) === -1 ) {
			currentTags.push( tagToAdd );
		}

		saveTags( sessionId, currentTags, convId ).then( function() {
			refreshTagEdit( convId, currentTags, sessionId );
		});
	});

	// Add a tag of your own: type it and press Enter.
	document.addEventListener( 'keydown', function( e ) {
		if ( 'Enter' !== e.key || ! e.target.classList || ! e.target.classList.contains( 'ecomai-tag-new-input' ) ) return;
		e.preventDefault();
		var input = e.target;
		var tagToAdd = input.value.replace( /[,<>"']/g, '' ).trim().slice( 0, 40 );
		if ( ! tagToAdd ) return;

		var convId = input.getAttribute( 'data-conv-id' );
		var section = document.getElementById( 'ecomai-tags-section-' + convId );
		var sessionId = section ? section.getAttribute( 'data-session' ) : '';
		var currentTags = getCurrentTags( convId );

		if ( currentTags.indexOf( tagToAdd ) === -1 ) {
			currentTags.push( tagToAdd );
		}

		saveTags( sessionId, currentTags, convId ).then( function() {
			refreshTagEdit( convId, currentTags, sessionId );
		});
	});

	/* === Sentiment Section === */

	var sentimentMeta = <?php echo wp_json_encode( $sentiment_badges ); ?>;

	/**
	 * Update the sentiment display in both the table row and detail section.
	 */
	function refreshSentimentDisplay( convId, sentiment ) {
		var meta = sentimentMeta[ sentiment ] || sentimentMeta['neutral'];

		// Update the table cell.
		var row = document.querySelector( 'tr.ecomai-conv-row[data-id="' + convId + '"]' );
		if ( row ) {
			var sentCell = row.querySelector( 'td.ecomai-col-sentiment' );
			if ( sentCell ) {
				sentCell.innerHTML = '<span class="ecomai-sentiment-badge" style="color:' + meta.color + ';" title="' + meta.label + '">' + meta.icon + ' ' + meta.label + '</span>';
			}
		}

		// Update detail section display.
		var display = document.getElementById( 'ecomai-sentiment-display-' + convId );
		if ( display ) {
			display.style.color = meta.color;
			display.textContent = meta.icon + ' ' + meta.label;
		}

		// Update the dropdown.
		var section = document.getElementById( 'ecomai-sentiment-section-' + convId );
		if ( section ) {
			var select = section.querySelector( '.ecomai-sentiment-select' );
			if ( select ) select.value = sentiment;
		}
	}

	// The functions that redraw a conversation's tags and sentiment.
	window.ecomaiConvUi = {
		refreshTagEdit: refreshTagEdit,
		refreshTagDisplay: refreshTagDisplay,
		refreshSentimentDisplay: refreshSentimentDisplay
	};

	// Manual sentiment change via dropdown.
	document.addEventListener( 'change', function( e ) {
		if ( ! e.target.classList.contains( 'ecomai-sentiment-select' ) ) return;
		var select = e.target;
		var newSentiment = select.value;
		if ( ! newSentiment ) return;

		var convId = select.getAttribute( 'data-conv-id' );
		var sessionId = select.getAttribute( 'data-session' );

		var fd = new FormData();
		fd.append( 'action', 'ecomai_set_conversation_sentiment' );
		fd.append( 'nonce', tagNonce );
		fd.append( 'session_id', sessionId );
		fd.append( 'sentiment', newSentiment );

		fetch( ajaxUrl, { method: 'POST', body: fd } )
			.then( function( r ) { return r.json(); } )
			.then( function( res ) {
				if ( res.success ) {
					refreshSentimentDisplay( convId, newSentiment );
				}
			});
	});

	/**
	 * Deep-link handler: ?takeover=ID expands the matching row, waits for
	 * the detail panel to load, then auto-clicks its "Take Over" button.
	  * Used by the agent dashboard widgets.
	 */
	(function(){
		try {
			var params = new URLSearchParams( window.location.search );
			var takeoverId = parseInt( params.get( 'takeover' ) || '0', 10 );
			if ( ! takeoverId ) return;
			// Taking a conversation over changes it for the customer and for the other agents,
			// so opening an address is not enough: the link must carry the proof that this agent
			// clicked it in their own dashboard. Any other link only opens the conversation.
			var takeoverProven = <?php
				$ecomai_to_id = isset( $_GET['takeover'] ) ? absint( $_GET['takeover'] ) : 0;
				echo ( $ecomai_to_id && isset( $_GET['_ecomai_to'] ) && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_ecomai_to'] ) ), 'ecomai_takeover_' . $ecomai_to_id ) ) ? 'true' : 'false';
			?>;

			function tryOpen() {
				var row = document.querySelector( 'tr.ecomai-conv-row[data-id="' + takeoverId + '"]' );
				if ( ! row ) return false;

				// Scroll the row into view so the agent sees what they're opening.
				row.scrollIntoView( { behavior: 'smooth', block: 'center' } );

				// Expand the detail row (via the same button handler the rest of the page uses).
				var expandBtn = row.querySelector( '.ecomai-expand-conv' );
				if ( expandBtn ) {
					expandBtn.click();
				}

				// The takeover button lives in the detail panel that appears
				// after the AJAX conversation fetch completes. Poll briefly
				// for it and click once it's there.
				var attempts = 0;
				var maxAttempts = 30; // ~6s at 200ms
				var poll = setInterval( function(){
					attempts++;
					var takeoverBtn = document.querySelector(
						'.ecomai-takeover-conv[data-id="' + takeoverId + '"]'
					);
					if ( takeoverBtn ) {
						clearInterval( poll );
						if ( takeoverProven ) {
							takeoverBtn.click();
						} else {
							takeoverBtn.focus(); // The agent decides.
						}
						// Clean the URL so a refresh doesn't retrigger the flow.
						try {
							var cleanUrl = window.location.pathname +
								window.location.search.replace( /([?&])_ecomai_to=[^&]*&?/, '$1' ).replace( /([?&])takeover=\d+&?/, '$1' )
									.replace( /[?&]$/, '' );
							window.history.replaceState( {}, '', cleanUrl );
						} catch(e) {}
					} else if ( attempts >= maxAttempts ) {
						clearInterval( poll );
					}
				}, 200 );
				return true;
			}

			if ( document.readyState === 'loading' ) {
				document.addEventListener( 'DOMContentLoaded', tryOpen );
			} else {
				tryOpen();
			}
		} catch(e) {
			// Swallow; deep-link is a convenience, not a requirement.
		}
	})();

	// --------------------------------------------------------------
	// Custom-tag filter.
	// The "Custom…" option in the tag dropdown toggles a text input
	// whose value is copied back into the select on submit, so the
	// URL ends up as ?tag=vip-lead rather than ?tag=__custom__.
	// The server-side tag filter already uses a LIKE match against
	// the comma-delimited `tags` column, so custom tags
	// filter correctly without any backend change.
	// --------------------------------------------------------------
	(function(){
		function init() {
			var select = document.getElementById( 'ecomai-tag-select' );
			var input  = document.getElementById( 'ecomai-tag-custom-input' );
			if ( ! select || ! input ) { return; }
			var form = select.closest( 'form' );

			function sync() {
				if ( select.value === '__custom__' ) {
					input.classList.remove( 'ecomai-hidden' );
					// Defer focus so it doesn't fight the select's own focus-after-change.
					setTimeout( function(){ input.focus(); }, 0 );
				} else {
					input.classList.add( 'ecomai-hidden' );
					input.value = '';
				}
			}

			// React to user changes.
			select.addEventListener( 'change', sync );

			// Pressing Enter in the text input should submit the form.
			input.addEventListener( 'keydown', function( e ) {
				if ( e.key === 'Enter' ) {
					e.preventDefault();
					if ( form ) { form.requestSubmit ? form.requestSubmit() : form.submit(); }
				}
			});

			// On submit: if "Custom…" is active, copy the typed value into
			// the select's value so ?tag=<value> lands in the URL. If the
			// text is empty, clear the tag filter entirely instead of
			// submitting the literal string "__custom__".
			if ( form ) {
				form.addEventListener( 'submit', function() {
					if ( select.value !== '__custom__' ) { return; }
					var v = ( input.value || '' ).trim();
					if ( v === '' ) {
						select.value = '';
						return;
					}
					// Reuse the existing <option value="__custom__"> slot — just
					// rewrite its value so the select submits the typed string
					// under the name="tag" field. Also disable the separate
					// tag_custom input so it doesn't pollute the query string.
					var customOpt = select.querySelector( 'option[value="__custom__"]' );
					if ( customOpt ) { customOpt.value = v; }
					select.value = v;
					input.disabled = true;
				});
			}

			// Initial state sync (handles page-load where ?tag=vip-lead
			// already routed PHP to render the input visible).
			sync();
		}

		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', init );
		} else {
			init();
		}
	})();
})();
<?php ECOMAI_Assets::print_captured_script( 'ecomai-conversations-script-2' ); ?>

<?php
// Scripts and markup a filter adds to this screen.
do_action( 'ecomai_conversations_after' );
