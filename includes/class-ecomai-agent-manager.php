<?php
/**
 * Queue of hand-over requests: the conversations in which a customer asked for a person and is
 * waiting for someone to take over.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Agent_Manager
 */
class ECOMAI_Agent_Manager {

	/**
	 * Adds a conversation to the queue.
	 *
	 * @param int    $conversation_id Conversation ID.
	 * @param string $user_email      Customer's e-mail address.
	 * @return bool
	 */
	public function queue_escalation( $conversation_id, $user_email = '' ) {
		global $wpdb;
		$queue_table = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );

		$data = array(
			'conversation_id' => $conversation_id,
			'user_email'      => sanitize_email( $user_email ),
			'status'          => 'pending',
			'created_at'      => current_time( 'mysql' ),
		);
		$formats = array( '%d', '%s', '%s', '%s' );

		$result = $wpdb->insert( $queue_table, $data, $formats );

		if ( false === $result ) {
			ecomai_log( '[ECOMAI Queue] queue_escalation INSERT failed for conv=' . $conversation_id . ': ' . $wpdb->last_error );
		}

		return $result;
	}
}
