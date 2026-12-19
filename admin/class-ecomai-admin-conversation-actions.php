<?php
/**
 * Admin AJAX handlers for an agent's live conversation: take over, send, hand back, close,
 * block, read receipts and typing, plus the visitor's check for agent messages.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * AJAX handlers for an agent's live conversation (created by ECOMAI_Admin).
 */
class ECOMAI_Admin_Conversation_Actions {

	/**
	 * Constructor — registers focused conversation action hooks.
	 */
	public function __construct() {
		add_action( 'wp_ajax_ecomai_admin_close_conversation', array( $this, 'ajax_close_conversation' ) );
		add_action( 'wp_ajax_ecomai_take_over_conversation', array( $this, 'ajax_take_over_conversation' ) );
		add_action( 'wp_ajax_ecomai_send_agent_message', array( $this, 'ajax_send_agent_message' ) );
		add_action( 'wp_ajax_ecomai_hand_back_to_bot', array( $this, 'ajax_hand_back_to_bot' ) );
		add_action( 'wp_ajax_ecomai_mark_conversation_read', array( $this, 'ajax_mark_conversation_read' ) );
		add_action( 'wp_ajax_ecomai_conv_set_filters_state', array( $this, 'ajax_set_filters_state' ) );
		add_action( 'wp_ajax_ecomai_block_user', array( $this, 'ajax_block_user' ) );
		add_action( 'wp_ajax_ecomai_get_agent_messages', array( $this, 'ajax_get_agent_messages' ) );
		add_action( 'wp_ajax_nopriv_ecomai_get_agent_messages', array( $this, 'ajax_get_agent_messages' ) );
		add_action( 'wp_ajax_ecomai_update_user_typing', array( $this, 'ajax_update_user_typing' ) );
		add_action( 'wp_ajax_nopriv_ecomai_update_user_typing', array( $this, 'ajax_update_user_typing' ) );
		add_action( 'wp_ajax_ecomai_update_agent_typing', array( $this, 'ajax_update_agent_typing' ) );
	}

	/**
	 * Remembers, per user, whether the filter card of the Conversations
	 * screen is open or folded.
	 */
	public function ajax_set_filters_state() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$expanded = isset( $_POST['expanded'] ) ? sanitize_text_field( wp_unslash( $_POST['expanded'] ) ) : '0';
		$expanded = ( '1' === $expanded ) ? '1' : '0';

		update_user_meta( get_current_user_id(), 'ecomai_conv_filters_expanded', $expanded );

		wp_send_json_success( array( 'expanded' => $expanded ) );
	}

	/**
	 * AJAX: Close conversation.
	 */
	public function ajax_close_conversation() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$conversation_id = intval( $_POST['conversation_id'] ?? 0 );
		if ( ! $conversation_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid conversation ID', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table  = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$agent_sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		// Verify agent owns this conversation and get the active session.
		$agent_session = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$agent_sessions_table} WHERE conversation_id = %d AND agent_id = %d AND status = 'active' ORDER BY id DESC LIMIT 1",
			$conversation_id,
			get_current_user_id()
		) );

		if ( ! $agent_session ) {
			wp_send_json_error( array( 'message' => __( 'You do not have an active session for this conversation', 'neoadaptive-ai-support' ) ) );
		}

		$wpdb->update(
			$agent_sessions_table,
			array(
				'closed_at' => current_time( 'mysql' ),
				'status'    => 'closed',
			),
			array( 'id' => $agent_session->id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		$conversation = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$conversations_table} WHERE id = %d",
			$conversation_id
		) );

		if ( ! $conversation ) {
			wp_send_json_error( array( 'message' => __( 'Conversation not found', 'neoadaptive-ai-support' ) ) );
		}

		$messages = ! empty( $conversation->messages ) ? json_decode( $conversation->messages, true ) : array();
		if ( ! is_array( $messages ) ) {
			$messages = array();
		}

		// The customer can simply write again: the conversation reopens and the assistant answers
		// (ECOMAI_Conversation::reopen_closed()). The mark tells a close by the team from one by the
		// inactivity checks, for as long as the customer has not written since.
		// Written in the customer's language (the conversation's), never in the agent's admin language.
		$can_ask_person = ECOMAI()->escalation && ! ECOMAI()->escalation->is_master_disabled();
		$messages[]     = array(
			'role'      => 'assistant',
			'content'   => ECOMAI_Core::in_conversation_language(
				$conversation,
				function () use ( $can_ask_person ) {
					return $can_ask_person
						? __( 'This conversation has been closed by our team. If you need anything else, just write here: our assistant will answer, and you can ask to speak to a person again.', 'neoadaptive-ai-support' )
						: __( 'This conversation has been closed by our team. If you need anything else, just write here and our assistant will answer.', 'neoadaptive-ai-support' );
				}
			),
			'timestamp' => time(),
			'source'    => ECOMAI_Conversation::TEAM_CLOSED_SOURCE,
		);

		$result = $wpdb->update(
			$conversations_table,
			array(
				'messages'        => wp_json_encode( $messages ),
				'status'          => 'closed',
				'updated_at'      => current_time( 'mysql' ),
			),
			array( 'id' => $conversation_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);

		if ( ! $result ) {
			ecomai_log( '[ECOMAI] Failed to close conversation ' . $conversation_id );
		} else {
			ecomai_log( '[ECOMAI] Successfully closed conversation ' . $conversation_id );
			/**
			 * Fires after the team closed a conversation.
			 *
			 * @param int $conversation_id Conversation ID.
			 */
			do_action( 'ecomai_conversation_closed_by_team', $conversation_id );
		}

		if ( ECOMAI()->conversation && method_exists( ECOMAI()->conversation, 'mark_read' ) ) {
			ECOMAI()->conversation->mark_read( $conversation->session_id );
		}

		$queue_table = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_table ) ) ) {
			$wpdb->update(
				$queue_table,
				array( 'status' => 'handled', 'handled_at' => current_time( 'mysql' ) ),
				array( 'conversation_id' => $conversation_id, 'status' => 'pending' ),
				array( '%s', '%s' ),
				array( '%d', '%s' )
			);
		}

		wp_send_json_success( array(
			'message' => __( 'Conversation closed', 'neoadaptive-ai-support' ),
		) );
	}

	/**
	 * AJAX: Take over an escalated conversation.
	 */
	public function ajax_take_over_conversation() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$conversation_id = intval( $_POST['conversation_id'] ?? 0 );
		if ( ! $conversation_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid conversation ID', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$agent_sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		// Get the conversation.
		$conversation = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$conversations_table} WHERE id = %d",
			$conversation_id
		) );

		if ( ! $conversation ) {
			wp_send_json_error( array( 'message' => __( 'Conversation not found', 'neoadaptive-ai-support' ) ) );
		}

		// A blocked visitor stays blocked: taking the conversation over would lift the block.
		if ( 'blocked' === $conversation->status ) {
			wp_send_json_error( array( 'message' => __( 'Conversation unavailable.', 'neoadaptive-ai-support' ) ) );
		}

		// Check if already has an active agent session.
		$existing_session = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$agent_sessions_table} WHERE conversation_id = %d AND status = 'active'",
			$conversation_id
		) );

		if ( $existing_session ) {
			// If it's the same agent resuming a paused session, allow it
			if ( intval( $existing_session->agent_id ) === intval( get_current_user_id() ) ) {
				wp_send_json_success( array(
					'message'          => __( 'Agent session resumed', 'neoadaptive-ai-support' ),
					'agent_session_id' => $existing_session->id,
					'resumed'          => true,
				) );
				return;
			}
			// Admins can override any active session.
			if ( current_user_can( 'manage_options' ) ) {
				// Close the existing session so admin can take over.
				$wpdb->update(
					$agent_sessions_table,
					array( 'status' => 'closed', 'closed_at' => current_time( 'mysql' ) ),
					array( 'id' => $existing_session->id ),
					array( '%s', '%s' ),
					array( '%d' )
				);
				ecomai_log( '[ECOMAI] Admin override: closed existing agent session ' . $existing_session->id );
			} else {
				// Only an administrator may take over from somebody else.
				wp_send_json_error( array( 'message' => __( 'Conversation already being handled by another agent', 'neoadaptive-ai-support' ) ) );
			}
		}

		/**
		 * Fires just before the current user takes a conversation over.
		 *
		 * @param int $conversation_id Conversation ID.
		 * @param int $user_id         WordPress user ID.
		 */
		do_action( 'ecomai_conversation_takeover_starts', $conversation_id, get_current_user_id() );

		$current_user = wp_get_current_user();
		$agent_name   = $current_user->display_name;
		$agent_email  = $current_user->user_email;

		/**
		 * Filters the name and e-mail under which the current user takes over.
		 *
		 * @param array $identity array( 'name' => string, 'email' => string ).
		 * @param int   $user_id  WordPress user ID.
		 */
		$identity    = (array) apply_filters( 'ecomai_takeover_agent_identity', array( 'name' => $agent_name, 'email' => $agent_email ), get_current_user_id() );
		$agent_name  = isset( $identity['name'] ) ? sanitize_text_field( (string) $identity['name'] ) : $agent_name;
		$agent_email = isset( $identity['email'] ) ? sanitize_email( (string) $identity['email'] ) : $agent_email;

		// Create the active agent session (this is the actual takeover).
		$result = $wpdb->insert(
			$agent_sessions_table,
			array(
				'conversation_id' => $conversation_id,
				'session_id'      => $conversation->session_id,
				'agent_id'        => get_current_user_id(),
				'agent_name'      => $agent_name,
				'agent_email'     => $agent_email,
				'taken_over_at'   => current_time( 'mysql' ),
				'status'          => 'active',
			),
			array( '%d', '%s', '%d', '%s', '%s', '%s', '%s' )
		);

		if ( ! $result ) {
			ecomai_log( '[ECOMAI] ERROR: Failed to create agent session for conversation ' . $conversation_id . '. Last error: ' . $wpdb->last_error );
			wp_send_json_error( array( 'message' => __( 'Failed to create agent session', 'neoadaptive-ai-support' ) ) );
		}

		ecomai_log( '[ECOMAI] Created agent session ID ' . $wpdb->insert_id . ' for conversation ' . $conversation_id );

		// Add a system message with the agent's name so the customer sees it.
		$conv_messages = ! empty( $conversation->messages ) ? json_decode( $conversation->messages, true ) : array();
		if ( ! is_array( $conv_messages ) ) {
			$conv_messages = array();
		}
		$conv_messages[] = array(
			'role'      => 'assistant',
			// In the customer's language, not in the agent's admin language.
			'content'   => ECOMAI_Core::in_conversation_language(
				$conversation,
				function () use ( $agent_name ) {
					return sprintf(
						/* translators: %s: agent name */
						__( 'You have been connected with %s from our support team. They will assist you shortly.', 'neoadaptive-ai-support' ),
						esc_html( $agent_name )
					);
				}
			),
			'timestamp' => time(),
		);

		// Update conversation status and messages.
		$result = $wpdb->update(
			$conversations_table,
			array(
				'status'     => 'with_agent',
				'messages'   => wp_json_encode( $conv_messages ),
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $conversation_id ),
			array( '%s', '%s', '%s' ),
			array( '%d' )
		);
		ecomai_log( '[ECOMAI] Updated conversation ' . $conversation_id . ' status to with_agent. Result: ' . ( $result !== false ? 'SUCCESS' : 'FAILED' ) );

		// v2.6.11 — Read-receipt watermark. Taking over a conversation
		// implies the agent has read everything up to this point (the
		// system message we just appended is the agent's first action and
		// counts as "read" for everything before it).
		if ( ECOMAI()->conversation && method_exists( ECOMAI()->conversation, 'mark_read' ) ) {
			ECOMAI()->conversation->mark_read( $conversation->session_id );
		}

		// Mark any pending escalation queue entries as handled.
		$queue_table = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_table ) ) ) {
			$wpdb->update(
				$queue_table,
				array( 'status' => 'handled', 'handled_at' => current_time( 'mysql' ) ),
				array( 'conversation_id' => $conversation_id, 'status' => 'pending' ),
				array( '%s', '%s' ),
				array( '%d', '%s' )
			);
		}

		wp_send_json_success( array(
			'message'          => __( 'Agent session created', 'neoadaptive-ai-support' ),
			'agent_session_id' => $wpdb->insert_id,
			'agent_name'       => $agent_name,
		) );
	}

	/**
	 * AJAX: Send a message as human agent.
	 */
	public function ajax_send_agent_message() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$conversation_id = intval( $_POST['conversation_id'] ?? 0 );
		// Sanitize message while preserving newlines: strip tags but keep newlines
		$message = isset( $_POST['message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) : ''; // keeps newlines
		$message = trim( $message );

		if ( ! $conversation_id || ! $message ) {
			wp_send_json_error( array( 'message' => __( 'Invalid parameters', 'neoadaptive-ai-support' ) ) );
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

		// Add the new message from the agent, stamped with agent_name + sent_by so
		// the conversation history can show the agent's name. The $agent_session
		// row already carries agent_name. Rows without agent_name are shown as
		// "Agent" by the renderer.
		$messages[] = array(
			'role'       => 'human',
			'content'    => $message,
			'timestamp'  => time(),
			'agent_name' => $agent_session->agent_name,
			'sent_by'    => (int) get_current_user_id(),
		);

		// Update conversation.
		$updated = $wpdb->update(
			$conversations_table,
			array(
				'messages'   => wp_json_encode( $messages ),
				'message_count' => $conversation->message_count + 1,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $conversation_id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( ! $updated && $updated !== 0 ) {
			wp_send_json_error( array( 'message' => __( 'Failed to save message', 'neoadaptive-ai-support' ) ) );
		}

		// v2.6.11 — Read-receipt watermark. The agent typing a reply IS the
		// read signal: by the time they have a response ready to send, they
		// have necessarily read the customer's preceding messages.
		if ( ECOMAI()->conversation && method_exists( ECOMAI()->conversation, 'mark_read' ) ) {
			ECOMAI()->conversation->mark_read( $conversation->session_id );
		}

		// Record first response time for this agent session.
		if ( empty( $agent_session->first_response_at ) ) {
			$now = current_time( 'mysql' );
			$taken_over = $agent_session->taken_over_at;
			$response_seconds = max( 0, strtotime( $now ) - strtotime( $taken_over ) );

			$wpdb->update(
				$agent_sessions_table,
				array(
					'first_response_at'    => $now,
					'response_time_seconds' => $response_seconds,
				),
				array( 'id' => $agent_session->id ),
				array( '%s', '%d' ),
				array( '%d' )
			);
		}

		wp_send_json_success( array(
			'message' => __( 'Message sent', 'neoadaptive-ai-support' ),
		) );
	}

	/**
	 * AJAX: Hand back conversation to bot.
	 */
	public function ajax_hand_back_to_bot() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$conversation_id = intval( $_POST['conversation_id'] ?? 0 );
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

		// Update agent session to mark it as handed back.
		$result = $wpdb->update(
			$agent_sessions_table,
			array(
				'handed_back_at' => current_time( 'mysql' ),
				'status'         => 'handed_back',
			),
			array( 'id' => $agent_session->id ),
			array( '%s', '%s' ),
			array( '%d' )
		);

		if ( ! $result ) {
			ecomai_log( '[ECOMAI] Failed to update agent session status to handed_back' );
		} else {
			ecomai_log( '[ECOMAI] Successfully marked agent session ' . $agent_session->id . ' as handed_back for conversation ' . $conversation_id );
		}

		// Get conversation to add notification message
		$conversation = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$conversations_table} WHERE id = %d",
			$conversation_id
		) );
		if ( ! $conversation ) {
			wp_send_json_error( array( 'message' => __( 'Conversation not found.', 'neoadaptive-ai-support' ) ) );
		}

		// Parse messages and add agent hand-back notification
		$messages = ! empty( $conversation->messages ) ? json_decode( $conversation->messages, true ) : array();
		if ( ! is_array( $messages ) ) {
			$messages = array();
		}

		// Add notification message that customer will see
		$messages[] = array(
			'role'      => 'assistant',
			// In the customer's language, not in the agent's admin language.
			'content'   => ECOMAI_Core::in_conversation_language(
				$conversation,
				function () {
					return __( "This conversation has been closed by the agent. Thank you for your inquiry!\nOur AI assistant is ready to help with new questions.\n\n✅ Don't forget to rate your experience. It will help us to give you a better service. 😊", 'neoadaptive-ai-support' );
				}
			),
			'timestamp' => time(),
		);

		// Update conversation with notification message and change status back to active
		// Note: Keep escalated = 1 as a permanent record that this conversation was escalated
		// v2.6.14 — Stamp turn_count_baseline = current message count so
		// process_message()'s phase-based turn count starts at 0 for this fresh
		// AI phase. Without this, count($save_history) is the LIFETIME count
		// and after 2-3 hand-back cycles permanently exceeds ecomai_max_turns,
		// causing should_escalate() to fire on every message regardless of
		// content (Bug D in v2.6.13).
		$result = $wpdb->update(
			$conversations_table,
			array(
				'messages'             => wp_json_encode( $messages ),
				'status'               => 'active',
				'turn_count_baseline'  => count( $messages ),
				'updated_at'           => current_time( 'mysql' ),
			),
			array( 'id' => $conversation_id ),
			array( '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( ! $result ) {
			ecomai_log( '[ECOMAI] Failed to update conversation status to active' );
		} else {
			ecomai_log( '[ECOMAI] Successfully handed back conversation ' . $conversation_id . ' to bot with status=active, escalated flag preserved' );
			/**
			 * Fires after a conversation was handed back to the assistant.
			 *
			 * @param int $conversation_id Conversation ID.
			 */
			do_action( 'ecomai_conversation_handed_back', $conversation_id );
		}

		// v2.6.11 — Read-receipt watermark. Hand-back implies the agent has
		// read everything up to this point — they're done with this thread
		// and signing off. Bumping the watermark here ensures the customer's
		// final messages render as ✓✓ rather than getting stuck on ✓.
		if ( ECOMAI()->conversation && method_exists( ECOMAI()->conversation, 'mark_read' ) ) {
			ECOMAI()->conversation->mark_read( $conversation->session_id );
		}

		// Mark any pending escalation queue entries as handled.
		$queue_table = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_table ) ) ) {
			$wpdb->update(
				$queue_table,
				array( 'status' => 'handled', 'handled_at' => current_time( 'mysql' ) ),
				array( 'conversation_id' => $conversation_id, 'status' => 'pending' ),
				array( '%s', '%s' ),
				array( '%d', '%s' )
			);
		}

		wp_send_json_success( array(
			'message' => __( 'Handed back to bot', 'neoadaptive-ai-support' ),
		) );
	}

	/**
	 * AJAX: Mark conversation as read (v2.6.11 read-receipt heartbeat).
	 *
	 * Fired every 15 seconds by the admin takeover modal while it's open.
	 * Bumps `last_read_at` on the conversation row so the customer's polling
	 * response reflects that the agent has eyes on the thread, and any new
	 * messages the customer sends while the modal is open flip from ✓ to ✓✓
	 * within the next polling cycle.
	 *
	 * Capability-gated to ecomai_handle_conversations: a user who can take over
	 * a conversation can also mark it read. Nonce-checked against
	 * the standard ecomai_admin_nonce since this is admin-side.
	 */
	public function ajax_mark_conversation_read() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$conversation_id = intval( $_POST['conversation_id'] ?? 0 );
		if ( ! $conversation_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid conversation ID', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$session_id = $wpdb->get_var( $wpdb->prepare(
			"SELECT session_id FROM {$conversations_table} WHERE id = %d",
			$conversation_id
		) );

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Conversation not found', 'neoadaptive-ai-support' ) ) );
		}

		if ( ECOMAI()->conversation && method_exists( ECOMAI()->conversation, 'mark_read' ) ) {
			ECOMAI()->conversation->mark_read( $session_id );
		}

		wp_send_json_success( array( 'last_read_at' => time() ) );
	}

	/**
	 * AJAX: Block a user from using the chat
	 */
	public function ajax_block_user() {
		// Start output buffering to catch any stray errors/output
		ob_start();

		try {
			check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

			if ( ! ECOMAI_Admin::can_handle_conversations() ) {
				ob_end_clean();
				wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
			}

			$conversation_id = intval( $_POST['conversation_id'] ?? 0 );
			// Use sanitize_textarea_field so newlines survive — agents often paste multi-line
			// explanations into the "Other" reason field and we want the full text stored
			// and re-rendered verbatim (with line breaks) in the blocked-user banner.
			$reason          = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( $_POST['reason'] ) ) : '';

			if ( ! $conversation_id ) {
				ob_end_clean();
				wp_send_json_error( array( 'message' => __( 'Invalid conversation ID', 'neoadaptive-ai-support' ) ) );
			}

			ecomai_log( '[ECOMAI] ajax_block_user - conversation_id: ' . $conversation_id . ', reason: ' . $reason );

			// Verify conversation exists
			global $wpdb;
			$conv_row = $wpdb->get_row( $wpdb->prepare(
				"SELECT id FROM {$wpdb->prefix}ecomai_conversations WHERE id = %d",
				$conversation_id
			) );

			if ( ! $conv_row ) {
				ecomai_log( '[ECOMAI] ERROR: Conversation ' . $conversation_id . ' not found' );
				ob_end_clean();
				wp_send_json_error( array( 'message' => __( 'Conversation not found', 'neoadaptive-ai-support' ) ) );
			}

			ecomai_log( '[ECOMAI] Conversation verified, calling block_user method' );

			// Get conversation object
			$conversation = ECOMAI()->conversation;

			if ( ! $conversation ) {
				ecomai_log( '[ECOMAI] ERROR: conversation object is null' );
				ob_end_clean();
				wp_send_json_error( array( 'message' => __( 'Conversation object not initialized', 'neoadaptive-ai-support' ) ) );
			}

			if ( ! method_exists( $conversation, 'block_user' ) ) {
				ecomai_log( '[ECOMAI] ERROR: block_user method does not exist on conversation object' );
				ob_end_clean();
				wp_send_json_error( array( 'message' => __( 'Block user method not available', 'neoadaptive-ai-support' ) ) );
			}

			ecomai_log( '[ECOMAI] About to call block_user with conversation_id: ' . $conversation_id );

			$blocked = $conversation->block_user( $conversation_id, $reason, get_current_user_id() );

			ecomai_log( '[ECOMAI] block_user returned: ' . ( $blocked ? 'true' : 'false' ) );

			if ( ! $blocked ) {
				ecomai_log( '[ECOMAI] Failed to block user - method returned false' );
				ob_end_clean();
				wp_send_json_error( array( 'message' => __( 'Failed to block user', 'neoadaptive-ai-support' ) ) );
			}

			// Close the agent session as well
			$agent_sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

			$result = $wpdb->update(
				$agent_sessions_table,
				array(
					'closed_at' => current_time( 'mysql' ),
					'status'    => 'closed',
				),
				array( 'conversation_id' => $conversation_id ),
				array( '%s', '%s' ),
				array( '%d' )
			);

			ecomai_log( '[ECOMAI] Closed agent sessions for conversation ' . $conversation_id . ' - result: ' . $result );

			ob_end_clean();
			wp_send_json_success( array(
				'message' => sprintf( /* translators: %s: text */ __( 'User blocked successfully (Reason: %s)', 'neoadaptive-ai-support' ), $reason ? $reason : 'No reason provided' ),
			) );
		} catch ( Exception $e ) {
			ecomai_log( '[ECOMAI] Exception in ajax_block_user: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString() );
			ob_end_clean();
			wp_send_json_error( array( 'message' => 'Error: ' . $e->getMessage() ) );
		} catch ( Throwable $e ) {
			ecomai_log( '[ECOMAI] Throwable caught in ajax_block_user: ' . $e->getMessage() . ' | Trace: ' . $e->getTraceAsString() );
			ob_end_clean();
			wp_send_json_error( array( 'message' => 'Fatal Error: ' . $e->getMessage() ) );
		}
	}

	/**
	 * AJAX: Get agent messages for customer chat widget (for polling).
	 * Allows public (non-admin) users to poll for agent messages.
	 * Returns both agent messages (role='human') and system notifications (role='assistant').
	 */
	public function ajax_get_agent_messages() {
		check_ajax_referer( 'ecomai_nonce', 'nonce' );

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$last_timestamp = intval( $_POST['last_timestamp'] ?? 0 );
		// How many messages of the second `last_timestamp` the chat already shows (2.10.19). Sent
		// back from the `cursor` of the previous answer. Absent (older cached scripts, or the chat
		// has just set its own time): messages of that second are skipped, as before.
		$seen_at_last = isset( $_POST['seen_at_last'] ) ? max( 0, intval( $_POST['seen_at_last'] ) ) : -1;

		if ( ! $session_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid session ID', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Get conversation by session ID.
		$conversation = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$conversations_table} WHERE session_id = %s",
			$session_id
		) );

		if ( ! $conversation ) {
			/**
			 * Filters the answer of the widget's message check when the visitor has no conversation yet.
			 *
			 * @param array|null $answer     Null: "Conversation not found". An array is sent as the answer.
			 * @param string     $session_id Session id.
			 */
			$early_answer = apply_filters( 'ecomai_agent_messages_without_conversation', null, $session_id );
			if ( is_array( $early_answer ) ) {
				wp_send_json_success(
					array_merge(
						array(
							'messages'            => array(),
							'conversation_status' => 'active',
							'agent_name'          => '',
							'agent_avatar_url'    => '',
							'user_typing'         => false,
							'agent_typing'        => false,
							'last_read_at'        => 0,
						),
						$early_answer
					)
				);
			}
			wp_send_json_error( array( 'message' => __( 'Conversation not found', 'neoadaptive-ai-support' ) ) );
		}

		// Parse messages.
		$messages = ! empty( $conversation->messages ) ? json_decode( $conversation->messages, true ) : array();
		if ( ! is_array( $messages ) ) {
			$messages = array();
		}

		// Filter for agent messages (role='human') and system notifications (role='assistant'), newer than last_timestamp.
		// Timestamps are in whole seconds, so several messages can share one (a take-over and the
		// agent's first reply, or a reply and the closing note): with `seen_at_last` the ones of the
		// last second the chat has not shown yet are returned too. `cursor` tells the chat where it
		// stands after this answer: the newest second and how many messages carry it.
		$agent_messages = array();
		$at_last        = 0;
		$cursor_ts      = 0;
		$cursor_seen    = 0;
		foreach ( $messages as $msg ) {
			if ( isset( $msg['role'] ) && ( $msg['role'] === 'human' || $msg['role'] === 'assistant' ) && ! empty( $msg['timestamp'] ) ) {
				// Convert timestamp to Unix timestamp for proper comparison using helper function
				$msg_timestamp = ECOMAI_Conversation::normalize_timestamp( $msg['timestamp'] );

				if ( $msg_timestamp > $cursor_ts ) {
					$cursor_ts   = $msg_timestamp;
					$cursor_seen = 1;
				} elseif ( $msg_timestamp === $cursor_ts ) {
					$cursor_seen++;
				}

				$is_new = $msg_timestamp > $last_timestamp;
				if ( ! $is_new && $msg_timestamp === $last_timestamp && $seen_at_last >= 0 ) {
					$at_last++;
					$is_new = $at_last > $seen_at_last;
				}
				if ( $is_new ) {
					$agent_messages[] = array(
						'content'   => $msg['content'] ?? '',
						'timestamp' => $msg_timestamp,
						'role'      => $msg['role'],
					);
				}
			}
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI] get_agent_messages - Session: ' . substr( $session_id, 0, 10 ) . '..., last_timestamp: ' . $last_timestamp . ', found ' . count( $agent_messages ) . ' new message(s)' );
		}

		// Include agent name + avatar if conversation is with an agent.
		// v2.6.4 — also returns the agent's avatar URL (Gravatar via
		// the agent's email). The chat widget uses this to swap the bot
		// avatar/name in the header for the agent's identity during
		// active handover, and reverts on hand-back/close.
		$agent_name       = '';
		$agent_avatar_url = '';
		if ( 'with_agent' === $conversation->status ) {
			$agent_session = $wpdb->get_row( $wpdb->prepare(
				"SELECT agent_name, agent_email FROM {$wpdb->prefix}ecomai_agent_sessions WHERE conversation_id = %d AND status = 'active' ORDER BY id DESC LIMIT 1",
				$conversation->id
			) );
			if ( $agent_session ) {
				$agent_name = $agent_session->agent_name ? $agent_session->agent_name : '';
				if ( ! empty( $agent_session->agent_email ) ) {
					// `get_avatar_url()` handles Gravatar lookup and falls
					// back to the configured WordPress default avatar
					// (mystery-person, identicon, etc.) for emails that
					// don't have a Gravatar profile. Size 96 is a safe
					// 2x for the 48px-ish header avatar slot — Gravatar
					// scales the image; we never request the full size
					// because it'd be wasteful.
					$avatar = get_avatar_url( $agent_session->agent_email, array( 'size' => 96 ) );
					if ( $avatar ) {
						$agent_avatar_url = esc_url_raw( $avatar );
					}
				}
			}
		}

		// v2.6.11 — Read-receipt watermark. The widget compares each user
		// bubble's timestamp against this value and renders ✓✓ when the
		// bubble is older-or-equal, ✓ when newer. Returned as a Unix
		// timestamp (UTC) for cheap client-side comparison; 0 means no read
		// has happened yet (which the legacy backfill should make
		// near-impossible — every existing row got last_read_at = updated_at).
		$last_read_ts = 0;
		if ( ! empty( $conversation->last_read_at ) ) {
			$last_read_ts = (int) strtotime( $conversation->last_read_at . ' UTC' );
		}

		$answer = array(
			'messages'             => $agent_messages,
			'conversation_status'  => $conversation->status,
			'agent_name'           => $agent_name ? $agent_name : '',
			'agent_avatar_url'     => $agent_avatar_url,
			'user_typing'          => (bool) $conversation->user_typing,
			'agent_typing'         => (bool) $conversation->agent_typing,
			'last_read_at'         => $last_read_ts,
			// Where the chat stands after this answer: send `ts` back as last_timestamp and `seen`
			// as seen_at_last, so a message written in the same second is not skipped.
			'cursor'               => array( 'ts' => $cursor_ts, 'seen' => $cursor_seen ),
		);

		/**
		 * Filters the answer of the widget's message check.
		 *
		 * @param array  $answer       The answer.
		 * @param object $conversation The conversation row.
		 */
		wp_send_json_success( (array) apply_filters( 'ecomai_agent_messages_answer', $answer, $conversation ) );
	}

	/**
	 * Handles user typing status updates.
	 * Called when user is typing in the chat widget.
	 */
	public function ajax_update_user_typing() {
		check_ajax_referer( 'ecomai_nonce', 'nonce' );

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$is_typing  = sanitize_text_field( wp_unslash( $_POST['is_typing'] ?? '0' ) );

		if ( ! $session_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid session ID', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Find the conversation by session_id
		$conversation = $wpdb->get_row( $wpdb->prepare(
			"SELECT id FROM {$conversations_table} WHERE session_id = %s",
			$session_id
		) );

		if ( ! $conversation ) {
			ecomai_log( '[ECOMAI] Conversation not found for session: ' . substr( $session_id, 0, 10 ) . '...' );
			wp_send_json_error( array( 'message' => __( 'Conversation not found', 'neoadaptive-ai-support' ) ) );
		}

		// Update conversation's user_typing status.
		$typing_value = ( $is_typing === '1' ? 1 : 0 );
		$updated = $wpdb->update(
			$conversations_table,
			array( 'user_typing' => $typing_value ),
			array( 'id' => $conversation->id ),
			array( '%d' ),
			array( '%d' )
		);

		if ( $updated === false ) {
			ecomai_log( '[ECOMAI] Failed to update user typing status for conversation ' . $conversation->id . ': ' . $wpdb->last_error );
			wp_send_json_error( array( 'message' => __( 'Failed to update typing status', 'neoadaptive-ai-support' ) ) );
		}

		ecomai_log( '[ECOMAI] User typing status updated: conv_id=' . $conversation->id . ', is_typing=' . $typing_value );

			wp_send_json_success( array(
				'message' => __( 'Typing status updated', 'neoadaptive-ai-support' ),
				'user_typing' => (bool) $typing_value,
				'conversation_id' => $conversation->id
			) );
	}

	/**
	 * Handles agent typing status updates.
	 * Called when agent is typing in the takeover modal.
	 */
	public function ajax_update_agent_typing() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$conversation_id = intval( $_POST['conversation_id'] ?? 0 );
		$is_typing       = sanitize_text_field( wp_unslash( $_POST['is_typing'] ?? '0' ) );

		if ( ! $conversation_id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid conversation ID', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Update conversation's agent_typing status.
		$typing_value = ( $is_typing === '1' ? 1 : 0 );
		$updated = $wpdb->update(
			$conversations_table,
			array( 'agent_typing' => $typing_value ),
			array( 'id' => $conversation_id ),
			array( '%d' ),
			array( '%d' )
		);

		if ( $updated === false ) {
			ecomai_log( '[ECOMAI] Failed to update agent typing status for conversation ' . $conversation_id . ': ' . $wpdb->last_error );
			wp_send_json_error( array( 'message' => __( 'Failed to update typing status', 'neoadaptive-ai-support' ) ) );
		}

		ecomai_log( '[ECOMAI] Agent typing status updated: conv_id=' . $conversation_id . ', is_typing=' . $typing_value );

			wp_send_json_success( array(
				'message' => __( 'Agent typing status updated', 'neoadaptive-ai-support' ),
				'agent_typing' => (bool) $typing_value,
				'conversation_id' => $conversation_id
			) );
	}
}
