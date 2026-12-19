<?php
/**
 * Admin AJAX handlers for the conversations inbox: list, table refresh, details, queue, export, delete and bulk actions.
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
 * Admin AJAX handlers for the conversations inbox: list, table refresh, details, queue, export, delete and bulk actions.
 */
class ECOMAI_Admin_Conversation_List {

	/**
	 * Registers the AJAX actions handled here.
	 */
	public function __construct() {
		add_filter( 'ecomai_conversation_summary_html', array( $this, 'ai_cost_html' ), 1, 2 );
		add_action( 'wp_ajax_ecomai_export_conversations', array( $this, 'ajax_export_conversations' ) );
		add_action( 'wp_ajax_ecomai_delete_conversation', array( $this, 'ajax_delete_conversation' ) );
		add_action( 'wp_ajax_ecomai_bulk_conversations', array( $this, 'ajax_bulk_conversations' ) );
		add_action( 'wp_ajax_ecomai_get_conversation', array( $this, 'ajax_get_conversation' ) );
		add_action( 'wp_ajax_ecomai_get_agent_conversation_updates', array( $this, 'ajax_get_agent_conversation_updates' ) );
		add_action( 'wp_ajax_ecomai_get_escalated_conversations', array( $this, 'ajax_get_escalated_conversations' ) );
		add_action( 'wp_ajax_ecomai_get_all_conversations', array( $this, 'ajax_get_all_conversations' ) );
		add_action( 'wp_ajax_ecomai_get_agent_conversations', array( $this, 'ajax_get_agent_conversations' ) );
		add_action( 'wp_ajax_ecomai_refresh_conversations_table', array( $this, 'ajax_refresh_conversations_table' ) );
	}

	/**
	 * The AI cost of a conversation, at the top of its opened row (both renderers use this filter).
	 *
	 * @param string $html    HTML so far.
	 * @param int    $conv_id Conversation ID.
	 * @return string
	 */
	public function ai_cost_html( $html, $conv_id ) {
		if ( ! get_option( 'ecomai_ai_cost_columns' ) ) {
			return $html;
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT ai_cost, ai_requests FROM {$wpdb->prefix}ecomai_conversations WHERE id = %d", (int) $conv_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		if ( ! $row || (int) $row['ai_requests'] < 1 ) {
			return $html;
		}
		$line = sprintf(
			/* translators: 1: amount in US dollars, 2: number of AI requests. */
			_n( 'AI cost: %1$s (%2$s AI request, estimated from list prices)', 'AI cost: %1$s (%2$s AI requests, estimated from list prices)', (int) $row['ai_requests'], 'neoadaptive-ai-support' ),
			ECOMAI_API_Handler::format_usd( (float) $row['ai_cost'] ),
			number_format_i18n( (int) $row['ai_requests'] )
		);
		return '<p class="ecomai-conv-ai-cost ecomai-text-muted" style="margin:0 0 8px;font-size:12px;">' . esc_html( $line ) . '</p>' . $html;
	}

	/**
	 * Request keys read by ECOMAI_Conversation::list_args_from_request().
	 */
	private const LIST_FILTER_KEYS = array( 'search', 'status', 'escalated', 'date_from', 'date_to', 'rating', 'archived', 'tag', 'sentiment', 'has_orders', 'handler', 'sort' );

	/**
	 * The list filters sent with an AJAX request: only the keys that
	 * ECOMAI_Conversation::list_args_from_request() reads, each one sanitized.
	 * The caller has verified the nonce.
	 *
	 * @return array
	 */
	private function posted_list_filters() {
		$filters = array();
		foreach ( self::LIST_FILTER_KEYS as $key ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified by the calling AJAX handler.
			if ( isset( $_POST[ $key ] ) && is_scalar( $_POST[ $key ] ) ) {
				// phpcs:ignore WordPress.Security.NonceVerification.Missing -- the nonce is verified by the calling AJAX handler.
				$filters[ $key ] = sanitize_text_field( wp_unslash( $_POST[ $key ] ) );
			}
		}
		return $filters;
	}

	/**
	 * Exports conversations as CSV via AJAX.
	 */
	public function ajax_export_conversations() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Permission denied.', 'neoadaptive-ai-support' ) );
		}

		// The same reading of the filters as the list on the screen.
		$args = ECOMAI_Conversation::list_args_from_request( $this->posted_list_filters() );
		/** This filter is documented in admin/views/conversations.php */
		$args = (array) apply_filters( 'ecomai_conversations_query_args', $args );
		// Only administrators reach this point: the export is never narrowed or widened by a filter.
		$args['agent_user_id'] = 0;

		$csv      = ECOMAI()->conversation->export_csv( $args );
		$filename = 'ecomai-conversations-' . gmdate( 'Y-m-d' ) . '.csv';

		header( 'Content-Type: text/csv' );
		header( 'Content-Disposition: attachment; filename="' . $filename . '"' );
		header( 'Pragma: no-cache' );
		// A CSV file download, not HTML: escaping for HTML would corrupt the data. Cells that could be
		// read as spreadsheet formulas are neutralised by export_csv().
		echo $csv; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- CSV download (text/csv), not HTML.
		exit;
	}

	/**
	 * Deletes a single conversation via AJAX.
	 */
	public function ajax_delete_conversation() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// Deleting is permanent and, as on the screen, reserved for administrators (anyone else allowed here can archive).
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;

		if ( ECOMAI()->conversation->delete( $id ) ) {
			wp_send_json_success( array( 'message' => __( 'Conversation deleted.', 'neoadaptive-ai-support' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Could not delete conversation.', 'neoadaptive-ai-support' ) ) );
		}
	}

	/**
	 * Handles bulk conversation actions via AJAX.
	 */
	public function ajax_bulk_conversations() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$action = isset( $_POST['bulk_action'] ) ? sanitize_text_field( wp_unslash( $_POST['bulk_action'] ) ) : '';
		$ids    = isset( $_POST['ids'] ) ? array_map( 'absint', (array) $_POST['ids'] ) : array();

		if ( empty( $ids ) ) {
			wp_send_json_error( array( 'message' => __( 'No items selected.', 'neoadaptive-ai-support' ) ) );
		}

		// The bulk bar is shown to administrators only: the request is held to the same rule.
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// Bulk actions added through a filter (its callback answers the request itself).
		do_action( 'ecomai_bulk_conversation_action', $action, $ids );

		$count = 0;
		if ( $action === 'delete' ) {
			foreach ( $ids as $id ) {
				if ( ECOMAI()->conversation->delete( $id ) ) {
					$count++;
				}
			}
			wp_send_json_success( array( 'message' => sprintf( /* translators: %d: number */ _n( '%d conversation deleted.', '%d conversations deleted.', $count, 'neoadaptive-ai-support' ), $count ) ) );
		} elseif ( $action === 'archive' ) {
			foreach ( $ids as $id ) {
				if ( ECOMAI()->conversation->archive( $id ) ) {
					$count++;
				}
			}
			wp_send_json_success( array(
				'message'     => sprintf( /* translators: %d: number */ _n( '%d conversation archived.', '%d conversations archived.', $count, 'neoadaptive-ai-support' ), $count ),
				'bulk_action' => 'archive',
			) );
		} elseif ( $action === 'unarchive' ) {
			foreach ( $ids as $id ) {
				if ( ECOMAI()->conversation->unarchive( $id ) ) {
					$count++;
				}
			}
			wp_send_json_success( array(
				'message'     => sprintf( /* translators: %d: number */ _n( '%d conversation unarchived.', '%d conversations unarchived.', $count, 'neoadaptive-ai-support' ), $count ),
				'bulk_action' => 'unarchive',
			) );
		} elseif ( $action === 'reclassify_tags' || $action === 'reclassify_sentiment' || $action === 'reclassify_all' ) {
			// Bulk reclassify: look up session_ids from conversation IDs.
			global $wpdb;
			$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
			$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
			$sessions = $wpdb->get_results(
				$wpdb->prepare( "SELECT id, session_id FROM {$table} WHERE id IN ({$placeholders})", $ids ),
				ARRAY_A
			);

			foreach ( $sessions as $row ) {
				$sid = $row['session_id'];
				if ( $action === 'reclassify_tags' || $action === 'reclassify_all' ) {
					ECOMAI()->conversation->auto_tag( $sid );
				}
				if ( $action === 'reclassify_sentiment' || $action === 'reclassify_all' ) {
					ECOMAI()->conversation->auto_sentiment( $sid );
				}
				$count++;
			}

				if ( $action === 'reclassify_tags' ) {
					$message = sprintf(
						/* translators: %d: number of conversations. */
						_n( '%d conversation had tags reclassified.', '%d conversations had tags reclassified.', $count, 'neoadaptive-ai-support' ),
						$count
					);
				} elseif ( $action === 'reclassify_sentiment' ) {
					$message = sprintf(
						/* translators: %d: number of conversations. */
						_n( '%d conversation had sentiment reclassified.', '%d conversations had sentiment reclassified.', $count, 'neoadaptive-ai-support' ),
						$count
					);
				} else {
					$message = sprintf(
						/* translators: %d: number of conversations. */
						_n( '%d conversation had tags and sentiment reclassified.', '%d conversations had tags and sentiment reclassified.', $count, 'neoadaptive-ai-support' ),
						$count
					);
				}

				wp_send_json_success( array(
					'message' => $message,
				) );
			}

		wp_send_json_error( array( 'message' => __( 'Unknown action.', 'neoadaptive-ai-support' ) ) );
	}

	/**
	 * Returns a single conversation for the expandable row via AJAX.
	 */
	public function ajax_get_conversation() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$row        = ECOMAI()->conversation->get_by_session( $session_id );

		if ( ! $row ) {
			wp_send_json_error( array( 'message' => __( 'Conversation not found.', 'neoadaptive-ai-support' ) ) );
		}

		// Resolve blocked_by user ID to display name.
		if ( ! empty( $row['blocked_by'] ) ) {
			$blocker = get_userdata( (int) $row['blocked_by'] );
			$row['blocked_by_name'] = $blocker ? $blocker->display_name : __( 'Unknown', 'neoadaptive-ai-support' );
		}

		// v2.6.35 — Per-handover rating events merged into the message
		// timeline. Each row in `ecomai_agent_sessions` with a non-null rating
		// becomes a synthesized `{role:'rating', agent_name, rating, timestamp}`
		// entry interleaved by timestamp. The admin thread renderer in
		// admin.js recognizes role='rating' and shows a styled badge inline,
		// so the audit trail of "the first agent got 5★, then the second agent got 1★" reads
		// naturally in the conversation history. Storage stays clean —
		// nothing is written into the messages JSON; the merge happens at
		// fetch time only.
		global $wpdb;
		$ags = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$rating_rows = $wpdb->get_results( $wpdb->prepare(
			"SELECT agent_name, rating, rating_at
			 FROM {$ags}
			 WHERE conversation_id = %d
			   AND rating IS NOT NULL
			   AND rating_at IS NOT NULL
			 ORDER BY rating_at ASC",
			(int) $row['id']
		), ARRAY_A );

		if ( ! empty( $rating_rows ) ) {
			$messages = array();
			if ( ! empty( $row['messages'] ) ) {
				$decoded = is_string( $row['messages'] ) ? json_decode( $row['messages'], true ) : $row['messages'];
				if ( is_array( $decoded ) ) {
					$messages = $decoded;
				}
			}

			// v2.6.36 — Build a "ratings summary" block at the TOP of the
			// thread instead of interleaving rating events by timestamp.
			// User feedback: with longer conversations the rating events
			// landed at the bottom (right after the agent's hand-back
			// system message) and required scrolling all the way down
			// to see who got rated what. Pinning them to the top lets
			// admins assess each handover's quality at a glance.
			//
			// Ratings are sorted oldest → newest among themselves so a
			// the first agent (5★) → the second agent (1★) sequence reads in the order the
			// handovers actually happened.
			$rating_messages = array();
			foreach ( $rating_rows as $rr ) {
				$rating_messages[] = array(
					'role'       => 'rating',
					'agent_name' => $rr['agent_name'],
					'rating'     => (int) $rr['rating'],
					'timestamp'  => $rr['rating_at'],
				);
			}
			// Sort the rating events among themselves (already ORDER BY
			// rating_at ASC at SQL level, but keep this defensive).
			usort( $rating_messages, function ( $a, $b ) {
				return strcmp( (string) $a['timestamp'], (string) $b['timestamp'] );
			} );

			// Prepend rating events to the messages array so they render
			// at the top of the thread.
			$messages = array_merge( $rating_messages, $messages );

			$row['messages']         = wp_json_encode( $messages );
			$row['messages_decoded'] = $messages;
		}

		wp_send_json_success( $row );
	}

	/**
	 * AJAX: Get agent conversation updates (for polling).
	 */
	public function ajax_get_agent_conversation_updates() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$conversation_id = intval( $_POST['conversation_id'] ?? 0 );
		$last_message_timestamp = intval( $_POST['last_message_timestamp'] ?? 0 );

		if ( ! $conversation_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid conversation ID', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$agent_sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		// Verify agent owns this conversation and get the ACTIVE session (not handed_back).
		// Order by ID DESC to get most recent if multiple exist, LIMIT 1 for safety
		$agent_session = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$agent_sessions_table} WHERE conversation_id = %d AND agent_id = %d AND status = 'active' ORDER BY id DESC LIMIT 1",
			$conversation_id,
			get_current_user_id()
		) );

		if ( ! $agent_session ) {
			wp_send_json_error( array( 'message' => __( 'You do not have an active session for this conversation', 'neoadaptive-ai-support' ) ) );
		}

		// Get conversation.
		$conversation = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$conversations_table} WHERE id = %d",
			$conversation_id
		) );

		if ( ! $conversation ) {
			wp_send_json_error( array( 'message' => __( 'Conversation not found', 'neoadaptive-ai-support' ) ) );
		}

		// Parse messages.
		$messages = ! empty( $conversation->messages ) ? json_decode( $conversation->messages, true ) : array();
		if ( ! is_array( $messages ) ) {
			$messages = array();
		}

		// If initial load (last_message_timestamp = 0), return all messages
		// Otherwise only return new messages since last poll
		$response_messages = array();
		if ( $last_message_timestamp === 0 ) {
			// Initial load: return all messages
			$response_messages = $messages;
		} else {
			// Subsequent polls: return only new messages
			foreach ( $messages as $msg ) {
				if ( ! empty( $msg['timestamp'] ) ) {
					// Convert timestamp to Unix timestamp for proper comparison using helper function
					$msg_timestamp = ECOMAI_Conversation::normalize_timestamp( $msg['timestamp'] );

					if ( $msg_timestamp > $last_message_timestamp ) {
						$response_messages[] = $msg;
					}
				}
			}
		}

		// Get the latest message timestamp.
		$latest_timestamp = 0;
		if ( ! empty( $messages ) ) {
			$latest_msg = end( $messages );
			if ( ! empty( $latest_msg['timestamp'] ) ) {
				// Convert timestamp to Unix timestamp for proper comparison using helper function
				$latest_timestamp = ECOMAI_Conversation::normalize_timestamp( $latest_msg['timestamp'] );
			} else {
				$latest_timestamp = time();
			}
		}

		$user_typing_bool = isset( $conversation->user_typing ) ? (bool) $conversation->user_typing : false;
		ecomai_log( '[ECOMAI] ajax_get_agent_conversation_updates: conv_id=' . $conversation_id . ', user_typing_value=' . wp_json_encode( $conversation->user_typing ?? null ) . ', user_typing_bool=' . ( $user_typing_bool ? 'true' : 'false' ) );

		// Calculate user presence with staleness check.
		$user_presence = isset( $conversation->user_presence ) ? $conversation->user_presence : 'offline';
		$presence_at   = isset( $conversation->user_presence_at ) ? $conversation->user_presence_at : null;
		// If last presence update is older than 30 seconds, consider user offline.
		if ( $presence_at ) {
			// Stored in the site's time.
			$age = time() - ECOMAI_Conversation::site_time_to_unix( $presence_at );
			if ( $age > 30 && 'online' === $user_presence ) {
				$user_presence = 'idle';
			}
		}

		wp_send_json_success( array(
			'messages'            => $response_messages,
			'latest_timestamp'    => $latest_timestamp,
			'conversation_status' => $conversation->status,
			'agent_session_status' => $agent_session->status,
			'user_typing'         => $user_typing_bool,
			'user_presence'       => $user_presence,
		) );
	}

	/**
	 * AJAX: Get escalated conversations (for queue).
	 */
	public function ajax_get_escalated_conversations() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		// Everyone allowed to handle conversations hears about a new request:
		// any of them may take it over.

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$agent_sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		// Get all escalated conversations (exclude internal admin sessions).
		$escalated_conversations = $wpdb->get_results( "
			SELECT c.id, c.session_id, c.user_name, c.user_email, c.user_phone, c.message_count,
			       c.started_at, c.updated_at
			FROM {$conversations_table} c
			WHERE c.status = 'escalated'
			  AND c.session_id NOT LIKE 'internal\\_%'
			ORDER BY c.updated_at ASC
			LIMIT 50
		" );

		// Filter out those with active agent sessions
		if ( ! empty( $escalated_conversations ) ) {
			$active_agent_conversations = $wpdb->get_col( "
				SELECT DISTINCT conversation_id
				FROM {$agent_sessions_table}
				WHERE status = 'active'
			" );

			if ( ! empty( $active_agent_conversations ) ) {
				$escalated_conversations = array_values( array_filter( $escalated_conversations, function( $conv ) use ( $active_agent_conversations ) {
					return ! in_array( $conv->id, $active_agent_conversations, true );
				} ) );
			}
		}

		wp_send_json_success( array(
			'conversations' => $escalated_conversations,
			'count'         => count( $escalated_conversations ),
		) );
	}

	/**
	 * AJAX: Get total count of all conversations (for detecting new ones).
	 * Used by polling to show new conversations in the list.
	 */
	public function ajax_get_all_conversations() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		$internal_like = $wpdb->esc_like( 'internal_' ) . '%';
		// A presence ping older than this is stale (same 90 s rule as ecomai_is_conversation_fresh()).
		$stale_before  = ECOMAI_Conversation::site_time_ago( 90 );

		// The fingerprint query below returns a lightweight record of all conversation statuses +
		// presence so the frontend can detect ANY status change (e.g. active → closed) AND presence flips
		// (customer closes tab → 'Active' badge should become 'Idle' within a few seconds)
		// without a full HTML fetch.
		//
		// v2.5.8: include user_presence + a computed fresh/stale/none flag. The raw
		// user_presence_at timestamp is NOT included directly because it ticks every
		// 15s via heartbeat on every online conversation — that would change the
		// fingerprint constantly and defeat the purpose of dedup. The bucketed
		// fresh/stale/none flag only flips when the heartbeat actually crosses the
		// 90s freshness threshold (matching ecomai_is_conversation_fresh()) or when the
		// widget beacons 'offline' on tab close — exactly when the Idle badge needs
		// to appear.
		//
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- only table names are interpolated; every value is a placeholder.
		// A person who is not an administrator counts only the conversations they work on.
		$scope_sql    = '';
		$scope_values = array();
		if ( ! current_user_can( 'manage_options' ) ) {
			$scope        = ECOMAI_Conversation::person_scope( get_current_user_id() );
			$scope_sql    = ' AND ' . $scope['sql'];
			$scope_values = $scope['values'];
		}

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- the scope condition holds placeholders only; its values are merged in the same order.
		$total_count = intval( $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$conversations_table}
			 WHERE {$conversations_table}.session_id NOT LIKE %s{$scope_sql}",
			array_merge( array( $internal_like ), $scope_values )
		) ) );
		$rated_count = intval( $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$conversations_table}
			 WHERE {$conversations_table}.satisfaction_rating > 0
			   AND {$conversations_table}.session_id NOT LIKE %s{$scope_sql}",
			array_merge( array( $internal_like ), $scope_values )
		) ) );
		$status_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT {$conversations_table}.id,
				        {$conversations_table}.status,
				        {$conversations_table}.user_presence,
				        CASE
				          WHEN {$conversations_table}.user_presence_at IS NULL THEN 'none'
				          WHEN {$conversations_table}.user_presence_at < %s THEN 'stale'
				          ELSE 'fresh'
				        END AS presence_state
				 FROM {$conversations_table}
				 WHERE {$conversations_table}.session_id NOT LIKE %s{$scope_sql}
				 ORDER BY {$conversations_table}.id",
				array_merge( array( $stale_before, $internal_like ), $scope_values )
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$status_fingerprint = md5( wp_json_encode( $status_rows ) );

		wp_send_json_success( array(
			'total_count'        => $total_count,
			'rated_count'        => $rated_count,
			'status_fingerprint' => $status_fingerprint,
		) );
	}

	/**
	 * AJAX: Get count of conversations with active agents (with_agent status).
	 * Used for detecting when agents take over or hand back conversations.
	 */
	public function ajax_get_agent_conversations() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// A person who is not an administrator counts only the conversations they work on.
		if ( ! current_user_can( 'manage_options' ) ) {
			$scope = ECOMAI_Conversation::person_scope( get_current_user_id() );
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name from $wpdb->prefix; the scope condition holds placeholders only.
			$agent_count = intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$conversations_table} WHERE {$conversations_table}.status IN ( 'with_agent', 'escalated' ) AND {$scope['sql']}", $scope['values'] ) ) );
		} else {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name from $wpdb->prefix.
			$agent_count = intval( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$conversations_table} WHERE status = %s", 'with_agent' ) ) );
		}

		wp_send_json_success( array(
			'agent_count' => $agent_count,
		) );
	}

	/**
	 * AJAX: Refresh conversations table with filtered results (returns HTML table rows).
	 * Used for dynamic table updates without page reload.
	 */
	public function ajax_refresh_conversations_table() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;

		// Same filters, page and page size as the list drawn by admin/views/conversations.php.
		$query_args             = ECOMAI_Conversation::list_args_from_request( $this->posted_list_filters() );
		$query_args['per_page'] = 20;
		$query_args['page']     = isset( $_POST['paged'] ) ? max( 1, absint( wp_unslash( $_POST['paged'] ) ) ) : 1;

		/** This filter is documented in admin/views/conversations.php */
		$query_args = (array) apply_filters( 'ecomai_conversations_query_args', $query_args );
		// The scope of the list is never left to a filter.
		$query_args['agent_user_id'] = current_user_can( 'manage_options' ) ? 0 : (int) get_current_user_id();

		$result        = ECOMAI()->conversation->get_all( $query_args );
		$conversations = array();
		if ( ! empty( $result['items'] ) ) {
			foreach ( $result['items'] as $item ) {
				// get_all() returns ARRAY_A; cast to object so the existing
				// `$conv->field` access pattern below keeps working unchanged.
				$conversations[] = (object) $item;
			}
		}

		// Pre-fetch the session IDs that have an attributed WooCommerce order, so
		// the per-row Ordered badge is drawn by the polling refresh as it is by
		// the PHP-rendered view (same data source: the order meta `_ecomai_session_id`).
		$session_has_order = array();
		if ( class_exists( 'WooCommerce' ) && ! empty( $conversations ) ) {
			$session_ids_in_view = array();
			foreach ( $conversations as $_c ) {
				if ( ! empty( $_c->session_id ) ) {
					$session_ids_in_view[] = $_c->session_id;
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

		// v2.8.38 (audit H2) — Bulk pre-fetch the active-agent name per
		// conversation so the polling tick doesn't fire one $wpdb query
		// per `with_agent` row inside the foreach below. Same pattern
		// the view uses (see admin/views/conversations.php). Single
		// query against `WHERE conversation_id IN (...)` keyed into a
		// hash for O(1) row lookup.
		$polling_active_agent = array();
		$polling_handler      = array();
		if ( ! empty( $conversations ) ) {
			$conv_ids_for_polling = array();
			foreach ( $conversations as $_c ) {
				if ( ! empty( $_c->id ) ) {
					$conv_ids_for_polling[] = (int) $_c->id;
				}
			}
			if ( ! empty( $conv_ids_for_polling ) ) {
				$_p_placeholders = implode( ',', array_fill( 0, count( $conv_ids_for_polling ), '%d' ) );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$_p_rows = $wpdb->get_results( $wpdb->prepare(
					"SELECT conversation_id, agent_name, id
					 FROM {$wpdb->prefix}ecomai_agent_sessions
					 WHERE conversation_id IN ({$_p_placeholders})
					   AND status = 'active'
					 ORDER BY id DESC",
					$conv_ids_for_polling
				), ARRAY_A );
				foreach ( (array) $_p_rows as $_p_r ) {
					$_p_cid = (int) $_p_r['conversation_id'];
					if ( ! isset( $polling_active_agent[ $_p_cid ] ) ) {
						$polling_active_agent[ $_p_cid ] = (string) $_p_r['agent_name'];
					}
				}
				// "Handled by" column, same queries as admin/views/conversations.php.
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$_p_rows = $wpdb->get_results( $wpdb->prepare(
					"SELECT conversation_id, agent_id, agent_name, taken_over_at, id
					 FROM {$wpdb->prefix}ecomai_agent_sessions
					 WHERE conversation_id IN ({$_p_placeholders})
					   AND (
					     status = 'active'
					     OR ( status IN ('handed_back','closed') AND first_response_at IS NOT NULL )
					   )
					 ORDER BY COALESCE(taken_over_at, FROM_UNIXTIME(0)) DESC, id DESC",
					$conv_ids_for_polling
				), ARRAY_A );
				foreach ( (array) $_p_rows as $_p_r ) {
					$_p_cid = (int) $_p_r['conversation_id'];
					if ( ! isset( $polling_handler[ $_p_cid ] ) ) {
						$polling_handler[ $_p_cid ] = array(
							'agent_id'   => (int) $_p_r['agent_id'],
							'agent_name' => (string) $_p_r['agent_name'],
						);
					}
				}
			}
		}

		// Build HTML for table rows (both main row and detail row)
		$html = '';
		if ( empty( $conversations ) ) {
			$html = '<tr><td colspan="13" class="ecomai-empty-row">' . esc_html__( 'No conversations found.', 'neoadaptive-ai-support' ) . '</td></tr>';
		} else {
			// Pre-build the with_orders preset URL for the Ordered badge link.
			$ordered_filter_url = add_query_arg( array( 'page' => 'ecomai-conversations', 'has_orders' => '1' ), admin_url( 'admin.php' ) );
			foreach ( $conversations as $conv ) {
				$conv_id = intval( $conv->id );
				$session_id = esc_attr( $conv->session_id );
					$user_name = esc_html( $conv->user_name ?: __( 'Guest', 'neoadaptive-ai-support' ) );
				$user_email = esc_html( $conv->user_email ?: '' );
				$user_phone = esc_html( $conv->user_phone ?: '' );
				$status = esc_attr( $conv->status );

				// Add status icons. For `active` rows we use the shared
				// presence helper so an abandoned tab isn't mis-labeled as
				// "🟢 Active" — without this, the 5s polling endpoint would
				// overwrite the correct "💤 Idle" badges rendered by the PHP
				// view.
					$status_label = esc_html( ucfirst( str_replace( '_', ' ', $conv->status ) ) );
				// Default: CSS class tracks the raw status (e.g. ecomai-badge-escalated,
				// ecomai-badge-with_agent). Only `active` rows diverge: fresh → success,
				// stale → idle. See ecomai_is_conversation_fresh() at top of file.
				$status_badge_class = $status; // Already esc_attr'd above.
					if ( $conv->status === 'active' ) {
						if ( ecomai_is_conversation_fresh( $conv, 90 ) ) {
							$status_label       = esc_html__( 'Active', 'neoadaptive-ai-support' );
							$status_badge_class = 'success';
						} else {
							$status_label       = esc_html__( 'Idle', 'neoadaptive-ai-support' );
							$status_badge_class = 'idle';
						}
					} elseif ( $conv->status === 'with_agent' ) {
						// v2.8.38 (audit H2) — read from bulk pre-fetched hash.
						$agent_display_name = isset( $polling_active_agent[ $conv_id ] ) ? $polling_active_agent[ $conv_id ] : '';
						$status_label = $agent_display_name
							? sprintf(
								/* translators: %s: agent display name. */
								esc_html__( 'With %s', 'neoadaptive-ai-support' ),
								esc_html( $agent_display_name )
							)
							: esc_html__( 'With Agent', 'neoadaptive-ai-support' );
					} elseif ( $conv->status === 'escalated' ) {
						$status_label = esc_html__( 'Escalated', 'neoadaptive-ai-support' );
					} elseif ( $conv->status === 'closed' ) {
						$status_label = esc_html__( 'Closed', 'neoadaptive-ai-support' );
					} elseif ( $conv->status === 'blocked' ) {
						$status_label = esc_html__( 'Blocked', 'neoadaptive-ai-support' );
					}
				$message_count = intval( $conv->message_count );
				// started_at is stored via current_time('mysql') in whatever WP timezone
				// is configured (often UTC). Emit a ecomai-local-time span that JS formats
				// in the admin's browser-local tz so times always match the wall clock.
				$started_dt = $conv->started_at ? date_create_from_format( 'Y-m-d H:i:s', $conv->started_at, wp_timezone() ) : false;
				if ( $started_dt ) {
					$started_utc_ms  = $started_dt->getTimestamp() * 1000;
					$started_fallback = $started_dt->format( 'd/m/Y H:i' );
					$started_at = '<span class="ecomai-local-time" data-utc-ms="' . esc_attr( (string) $started_utc_ms ) . '">' . esc_html( $started_fallback ) . '</span>';
				} else {
					$started_at = '—';
				}
				$escalated = $conv->escalated ? '1' : '0';
					$is_escalated = $conv->escalated ? esc_html__( 'Yes', 'neoadaptive-ai-support' ) : '—';

				// Generate rating HTML
				$rating_html = '—';
				if ( ! empty( $conv->satisfaction_rating ) && $conv->satisfaction_rating > 0 ) {
					$rating_html = str_repeat( '★', intval( $conv->satisfaction_rating ) ) . str_repeat( '☆', max( 0, 5 - intval( $conv->satisfaction_rating ) ) );
				}

				$is_admin_user = current_user_can( 'manage_options' );

				// Build Tags column HTML — keep in sync with $tag_badges in
				// admin/views/conversations.php. Per v2.5.7 lesson, the polling
				// endpoint must mirror the PHP-rendered view's badge map so
				// the 5-second auto-refresh doesn't silently strip tags the
					// initial render shows.
					$tag_badges_map = ECOMAI_Conversation::tag_badges();
				$conv_tags = ! empty( $conv->tags ) ? array_filter( array_map( 'trim', explode( ',', $conv->tags ) ) ) : array();
				$tags_html = '';
				// v2.6.76 — Ordered badge first so it's the most visible signal on a
				// converted row. Mirrors the PHP-rendered view at admin/views/conversations.php.
				$row_has_order = ! empty( $conv->session_id ) && isset( $session_has_order[ $conv->session_id ] );
				if ( $row_has_order ) {
					$ordered_label   = __( 'Ordered', 'neoadaptive-ai-support' );
					$ordered_tooltip = __( 'This conversation has at least one attributed order. Click to filter to all conversations with orders.', 'neoadaptive-ai-support' );
					$tags_html      .= '<a href="' . esc_url( $ordered_filter_url ) . '" class="ecomai-tag-badge ecomai-tag-badge--ordered" title="' . esc_attr( $ordered_tooltip ) . '">' . esc_html( $ordered_label ) . '</a>';
				}
				if ( ! empty( $conv_tags ) ) {
					foreach ( $conv_tags as $ct ) {
						$ct_badge_key = ECOMAI_Conversation::tag_badge_key( $ct );
						if ( isset( $tag_badges_map[ $ct_badge_key ] ) ) {
							$tb = $tag_badges_map[ $ct_badge_key ];
							$tag_badge_class = ! empty( $tb['class'] ) ? ' ' . sanitize_html_class( $tb['class'] ) : '';
							$tag_badge_style = empty( $tb['class'] ) ? ' style="background:' . esc_attr( $tb['color'] ) . ';"' : '';
							$tags_html .= '<span class="ecomai-tag-badge' . esc_attr( $tag_badge_class ) . '"' . $tag_badge_style . '>' . esc_html( $tb['label'] ) . '</span>';
						} else {
							$tags_html .= '<span class="ecomai-tag-badge ecomai-tag-badge--custom" title="' . esc_attr__( 'Custom tag', 'neoadaptive-ai-support' ) . '">' . esc_html( $ct ) . '</span>';
						}
					}
				}
				if ( empty( $tags_html ) ) {
					$tags_html = '<span class="ecomai-tag-badge ecomai-tag-none">&mdash;</span>';
				}

				// Build Sentiment column HTML
				$sentiment_labels = ECOMAI_Conversation::get_sentiment_labels();
				$conv_sentiment = ! empty( $conv->sentiment ) ? $conv->sentiment : 'neutral';
				$sentiment_html = '<span class="ecomai-text-muted">—</span>';
				if ( isset( $sentiment_labels[ $conv_sentiment ] ) ) {
					$slb = $sentiment_labels[ $conv_sentiment ];
					$sentiment_html = '<span class="ecomai-sentiment-badge" style="color:' . esc_attr( $slb['color'] ) . ';" title="' . esc_attr( $slb['label'] ) . '">' . esc_html( $slb['label'] ) . '</span>';
				}

				// Tag and sentiment editors of the detail row, the same markup as
				// admin/views/conversations.php, so a table refresh keeps them.
				// The JS handlers are delegated.
				$ecomai_tag_editor_html = '<div class="ecomai-tag-section" id="ecomai-tags-section-' . esc_attr( (string) $conv_id ) . '" data-session="' . esc_attr( $session_id ) . '">';
				$ecomai_tag_editor_html .= '<div class="ecomai-tag-section-title">' . esc_html__( 'Tags', 'neoadaptive-ai-support' ) . '</div>';
				$ecomai_tag_editor_html .= '<div class="ecomai-tag-edit" id="ecomai-tag-edit-' . esc_attr( (string) $conv_id ) . '">';
				foreach ( $conv_tags as $et ) {
					$et_badge_key = ECOMAI_Conversation::tag_badge_key( $et );
					if ( isset( $tag_badges_map[ $et_badge_key ] ) ) {
						$etb = $tag_badges_map[ $et_badge_key ];
						$et_badge_class = ! empty( $etb['class'] ) ? ' ' . sanitize_html_class( $etb['class'] ) : '';
						$et_badge_style = empty( $etb['class'] ) ? ' style="background:' . esc_attr( $etb['color'] ) . ';"' : '';
						$ecomai_tag_editor_html .= '<span class="ecomai-tag-badge ecomai-tag-removable' . esc_attr( $et_badge_class ) . '"' . $et_badge_style . ' data-tag="' . esc_attr( $et ) . '">' . esc_html( $etb['label'] ) . '<span class="ecomai-tag-remove" data-tag="' . esc_attr( $et ) . '" data-conv-id="' . esc_attr( (string) $conv_id ) . '">&times;</span></span>';
					} else {
						$ecomai_tag_editor_html .= '<span class="ecomai-tag-badge ecomai-tag-badge--custom ecomai-tag-removable" data-tag="' . esc_attr( $et ) . '" title="' . esc_attr__( 'Custom tag', 'neoadaptive-ai-support' ) . '">' . esc_html( $et ) . '<span class="ecomai-tag-remove" data-tag="' . esc_attr( $et ) . '" data-conv-id="' . esc_attr( (string) $conv_id ) . '">&times;</span></span>';
					}
				}
				$ecomai_tag_editor_html .= '<select class="ecomai-tag-add-select" data-conv-id="' . esc_attr( (string) $conv_id ) . '">';
				$ecomai_tag_editor_html .= '<option value="">+ ' . esc_html__( 'Add tag', 'neoadaptive-ai-support' ) . '</option>';
				foreach ( $tag_badges_map as $tkey => $tinfo ) {
					if ( ! in_array( $tkey, $conv_tags, true ) ) {
						$ecomai_tag_editor_html .= '<option value="' . esc_attr( $tkey ) . '">' . esc_html( $tinfo['label'] ) . '</option>';
					}
				}
				$ecomai_tag_editor_html .= '</select>';
				$ecomai_tag_editor_html .= '<input type="text" class="ecomai-tag-new-input" data-conv-id="' . esc_attr( (string) $conv_id ) . '" maxlength="40" placeholder="' . esc_attr__( 'Custom tag', 'neoadaptive-ai-support' ) . '" aria-label="' . esc_attr__( 'Custom tag', 'neoadaptive-ai-support' ) . '">';
				$ecomai_tag_editor_html .= wp_kses( apply_filters( 'ecomai_conversation_extra_buttons', '', 'tags', (int) $conv_id, (string) $session_id ), ECOMAI_Assets::allowed_html() );
				$ecomai_tag_editor_html .= '</div></div>';

				$conv_sb = isset( $sentiment_labels[ $conv_sentiment ] ) ? $sentiment_labels[ $conv_sentiment ] : ( $sentiment_labels['neutral'] ?? array( 'label' => __( 'Neutral', 'neoadaptive-ai-support' ), 'color' => '#6b7280', 'icon' => '😐' ) );
				$ecomai_sentiment_editor_html = '<div class="ecomai-sentiment-section" id="ecomai-sentiment-section-' . esc_attr( (string) $conv_id ) . '" data-session="' . esc_attr( $session_id ) . '">';
				$ecomai_sentiment_editor_html .= '<div class="ecomai-tag-section-title">' . esc_html__( 'Sentiment', 'neoadaptive-ai-support' ) . '</div>';
				$ecomai_sentiment_editor_html .= '<div class="ecomai-sentiment-edit">';
				$ecomai_sentiment_editor_html .= '<span class="ecomai-sentiment-current" id="ecomai-sentiment-display-' . esc_attr( (string) $conv_id ) . '" style="color:' . esc_attr( $conv_sb['color'] ) . ';">' . esc_html( $conv_sb['label'] ) . '</span>';
				$ecomai_sentiment_editor_html .= '<select class="ecomai-sentiment-select" data-conv-id="' . esc_attr( (string) $conv_id ) . '" data-session="' . esc_attr( $session_id ) . '">';
				foreach ( $sentiment_labels as $skey => $sinfo ) {
					$ecomai_sentiment_editor_html .= '<option value="' . esc_attr( $skey ) . '"' . selected( $conv_sentiment, $skey, false ) . '>' . esc_html( $sinfo['label'] ) . '</option>';
				}
				$ecomai_sentiment_editor_html .= '</select>';
				$ecomai_sentiment_editor_html .= wp_kses( apply_filters( 'ecomai_conversation_extra_buttons', '', 'sentiment', (int) $conv_id, (string) $session_id ), ECOMAI_Assets::allowed_html() );
				$ecomai_sentiment_editor_html .= '</div></div>';

				// The actions block is built before the sprintf below. It is drawn when the
				// conversation is escalated (Take Over button) or when a filter adds
				// buttons of its own, and mirrors admin/views/conversations.php so the
				// 5-second refresh does not strip buttons from the row.
				$ecomai_extra_actions = (string) apply_filters(
					'ecomai_conversation_action_buttons',
					'',
					array(
						'id'         => $conv_id,
						'session_id' => $session_id,
						'user_email' => isset( $conv->user_email ) ? $conv->user_email : '',
						'user_name'  => isset( $conv->user_name ) ? $conv->user_name : '',
						'status'     => isset( $conv->status ) ? $conv->status : '',
						'escalated'  => isset( $conv->escalated ) ? $conv->escalated : 0,
					)
				);
				$ecomai_actions_html = '';
				if ( $conv->escalated || '' !== $ecomai_extra_actions ) {
					$ecomai_actions_html = '<div class="ecomai-conv-actions">';
					if ( $conv->escalated ) {
						$ecomai_actions_html .= sprintf(
							'<button type="button" class="ecomai-btn ecomai-btn-primary ecomai-takeover-conv"
								data-id="%d"
								data-session="%s"
								data-email="%s"
								data-name="%s"
								data-phone="%s">
								<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"></path><circle cx="9" cy="7" r="4"></circle><path d="M23 21v-2a4 4 0 0 0-3-3.87"></path><path d="M16 3.13a4 4 0 0 1 0 7.75"></path></svg>
								%s
							</button>',
							$conv_id,
							esc_attr( $session_id ),
							esc_attr( $conv->user_email ?: '' ),
							esc_attr( $conv->user_name ?: 'Guest' ),
							esc_attr( $conv->user_phone ?: '' ),
							esc_html__( 'Take Over', 'neoadaptive-ai-support' )
						);
					}
					$ecomai_actions_html .= wp_kses( $ecomai_extra_actions, ECOMAI_Assets::allowed_html() );
					$ecomai_actions_html .= '</div>';
				}

				// Main conversation row
				$html .= '<tr class="ecomai-conv-row" data-id="' . $conv_id . '" data-session="' . esc_attr( $session_id ) . '" tabindex="0" aria-expanded="false" aria-controls="ecomai-detail-' . $conv_id . '">';
				if ( $is_admin_user ) {
					$html .= '<td class="ecomai-col-check"><input type="checkbox" name="ids[]" value="' . $conv_id . '" class="ecomai-row-checkbox"></td>';
				}
				// Same cells and column classes as admin/views/conversations.php:
				// the narrow-screen layout hides and places cells by class.
				$html .= sprintf(
					'<td class="ecomai-col-id">#%1$d</td>
					<td class="ecomai-col-session"><code class="ecomai-session-id">%2$s</code></td>
					<td class="ecomai-col-user">
						<div>
							<strong class="ecomai-conv-user-line" title="%3$s">%3$s</strong>
							<span class="ecomai-conv-user-line" title="%4$s">%4$s</span>
							%5$s
						</div>
					</td>
					<td class="ecomai-col-messages">%6$d</td>
					<td class="ecomai-col-status"><span class="ecomai-badge ecomai-badge-%7$s">%8$s</span></td>
					<td class="ecomai-col-handler">%26$s</td>
					<td class="ecomai-col-tags">%9$s</td>
					<td class="ecomai-col-sentiment">%10$s</td>
					<td class="ecomai-col-escalated"><span class="ecomai-badge ecomai-badge-warning">%11$s</span></td>
					<td class="ecomai-col-rating ecomai-text-center"><span class="ecomai-rating-stars">%12$s</span></td>
					<td class="ecomai-col-started ecomai-text-muted ecomai-text-sm">%13$s</td>
					<td class="ecomai-col-actions">
						<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-expand-conv" data-session="%14$s" title="%15$s">
							<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
						</button>
						%16$s
					</td>
				</tr>
					<!-- Expandable Row -->
					<tr class="ecomai-conv-detail-row ecomai-hidden" id="ecomai-detail-%17$d" data-escalated="%18$s" data-status="%19$s">
						<td colspan="13">
							<div class="ecomai-conv-detail-wrapper">
								%20$s
								<div class="ecomai-conv-thread" id="ecomai-thread-%21$d">
									<div class="ecomai-loading-thread">
										<span>%22$s</span>
									</div>
								</div>
								%23$s
								%24$s
								%25$s
							</div>
						</td>
					</tr>',
					$conv_id,
					substr( $session_id, 0, 10 ) . '…',
					( ! empty( $user_name ) ? $user_name : 'Guest' ),
					$user_email ?: '',
					( ! empty( $user_phone ) ? '<br><small class="ecomai-text-muted">' . $user_phone . '</small>' : '' ) . ( ( empty( $conv->user_name ) && empty( $conv->user_email ) && '' !== ECOMAI_Conversation::first_customer_words( $conv ) ) ? '<br><small class="ecomai-text-muted ecomai-conv-first-words" title="' . esc_attr( ECOMAI_Conversation::first_customer_words( $conv ) ) . '">“' . esc_html( ECOMAI_Conversation::first_customer_words( $conv ) ) . '”</small>' : '' ),
					$message_count,
					$status_badge_class,
					$status_label,
					$tags_html,
					$sentiment_html,
					$is_escalated,
					$rating_html,
					$started_at,
					$session_id,
					esc_attr__( 'View conversation', 'neoadaptive-ai-support' ),
					$is_admin_user ? sprintf(
						'<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-danger ecomai-delete-conv" data-id="%1$d" title="%2$s">
							<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="3 6 5 6 21 6"></polyline><path d="M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6m3 0V4a1 1 0 0 1 1-1h4a1 1 0 0 1 1 1v2"></path></svg>
						</button>',
						$conv_id,
						esc_attr__( 'Delete', 'neoadaptive-ai-support' )
					) : '',
					$conv_id,
					$escalated,
					$status,
					// Details shown above the messages (the AI cost line).
					wp_kses( apply_filters( 'ecomai_conversation_summary_html', '', (int) $conv_id, (string) $session_id ), ECOMAI_Assets::allowed_html() ),
					$conv_id,                     // id="ecomai-thread-%d"
					esc_html__( 'Loading conversation…', 'neoadaptive-ai-support' ),
					// Actions block (see the block that builds it above).
					$ecomai_actions_html,
					$ecomai_tag_editor_html,
					$ecomai_sentiment_editor_html,
					ECOMAI_Admin::conversation_handler_chip(
						isset( $polling_handler[ $conv_id ] ) ? $polling_handler[ $conv_id ] : null,
						! empty( $conv->escalated )
					)
				);
			}
		}

		// v2.8.38 (audit C2) — Surface filter-aware summary tile values
		// in the polling response so the JS auto-refresh can update the
		// "Filtered totals" tile strip without forcing a page reload.
		// Pre-v2.8.38 the tile counts only refreshed on page load; after
		// every 5-second polling tick they stayed stale even when rows
		// matched/unmatched the filter. The summary aggregator inside
		// ECOMAI_Conversation::get_all() does the heavy lifting; we just
		// pass it through.
		$polling_summary = isset( $result['summary'] ) && is_array( $result['summary'] ) ? $result['summary'] : array();

		wp_send_json_success( array(
			'html'    => $html,
			'count'   => count( $conversations ),
			'total'   => isset( $result['total'] ) ? (int) $result['total'] : count( $conversations ),
			'summary' => $polling_summary,
		) );
	}
}
