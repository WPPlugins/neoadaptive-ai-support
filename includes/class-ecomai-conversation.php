<?php
/**
 * Conversation management class.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Conversation
 *
 * Handles storage and retrieval of chat conversations.
 */
class ECOMAI_Conversation {

	/**
	 * A moment in the past on the site's clock, in the format of the conversation table's
	 * times (they are written with current_time( 'mysql' ), the site's time zone). Compare
	 * user_presence_at / updated_at with this, never with MySQL's NOW(), whose time zone is the
	 * database server's and may differ from the site's.
	 *
	 * @param int $seconds How long ago.
	 * @return string Y-m-d H:i:s.
	 */
	public static function site_time_ago( $seconds ) {
		return wp_date( 'Y-m-d H:i:s', time() - (int) $seconds );
	}

	/**
	 * Unix time of a date stored in the site's time zone ("Y-m-d H:i:s").
	 *
	 * @param string $raw Stored date.
	 * @return int 0 when the date cannot be read.
	 */
	public static function site_time_to_unix( $raw ) {
		try {
			return ( new DateTime( (string) $raw, wp_timezone() ) )->getTimestamp();
		} catch ( Exception $e ) {
			return 0;
		}
	}

	/** DB table name (without prefix). */
	const TABLE = 'ecomai_conversations';

	/**
	 * Converts a timestamp (string or integer) to Unix timestamp for consistent comparison.
	 *
	 * @param mixed $timestamp Timestamp (MySQL datetime string or Unix integer).
	 * @return int Unix timestamp.
	 */
	public static function normalize_timestamp( $timestamp ) {
		// If empty or null, return current time
		if ( empty( $timestamp ) ) {
			return time();
		}

		// If it's a MySQL datetime string, convert to Unix timestamp
		if ( is_string( $timestamp ) && preg_match( '/^\d{4}-\d{2}-\d{2}/', $timestamp ) ) {
			$unix_time = strtotime( $timestamp );
			if ( $unix_time === false ) {
				// Fallback to current time if conversion fails
				return time();
			}
			return $unix_time;
		}

		// Already a Unix timestamp (integer)
		return intval( $timestamp );
	}

	/**
	 * Returns the conversation history for a session.
	 *
	 * @param string $session_id Session identifier.
	 * @return array Array of {role, content} messages.
	 */
	public function get_history( $session_id ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		$row = $wpdb->get_row(
			$wpdb->prepare( "SELECT messages FROM {$table} WHERE session_id = %s LIMIT 1", $session_id ),
			ARRAY_A
		);

		if ( ! $row || empty( $row['messages'] ) ) {
			return array();
		}

		$messages = json_decode( $row['messages'], true );

		// Fix escaped apostrophes in message history (v1.5.7 fix).
		if ( is_array( $messages ) ) {
			$messages = array_map( function( $msg ) {
				if ( is_array( $msg ) && isset( $msg['content'] ) ) {
					$clean = preg_replace( '/\\\\+([\'"])/', '$1', $msg['content'] );
					$msg['content'] = null === $clean ? $msg['content'] : $clean;
				}
				return $msg;
			}, $messages );
		}

		return is_array( $messages ) ? $messages : array();
	}

	/**
	 * Saves or updates a conversation in the database.
	 *
	 * @param string $session_id Session identifier.
	 * @param array  $messages   Full message history.
	 * @param bool   $escalated  Whether conversation was escalated.
	 * @param string $user_name  User's name (optional).
	 * @param string $user_phone User's phone number (optional).
	 * @param array  $context    Page context (page_url, page_title, type, product_id).
	 */
	public function save( $session_id, array $messages, $escalated = false, $user_name = '', $user_phone = '', $context = array() ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		// Trim to max turns.
		$max_turns = absint( get_option( 'ecomai_max_turns', 50 ) );
		if ( count( $messages ) > $max_turns * 2 ) {
			$messages = array_slice( $messages, -( $max_turns * 2 ) );
		}

		// Fix escaped apostrophes in messages before storage (v1.5.7 fix).
		// Also add timestamp to each message if not already present
		$messages = array_map( function( $msg ) {
			if ( is_array( $msg ) && isset( $msg['content'] ) ) {
				$clean = preg_replace( '/\\\\+([\'"])/', '$1', $msg['content'] );
				$msg['content'] = null === $clean ? $msg['content'] : $clean;
			}
			// Add timestamp if message doesn't have one
			// Use Unix timestamp (time()) for consistent, comparable timestamps
			if ( is_array( $msg ) && ! isset( $msg['timestamp'] ) ) {
				$msg['timestamp'] = time();
			}
			return $msg;
		}, $messages );

		$user_id   = get_current_user_id();
		$email     = '';
		if ( $user_id ) {
			$user  = get_userdata( $user_id );
			$email = $user ? $user->user_email : '';
		}

		$ip_raw  = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
		$ip_hash = get_option( 'ecomai_gdpr_hash_ip' ) ? hash( 'sha256', $ip_raw ) : $ip_raw;

		$existing_row = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, status FROM {$table} WHERE session_id = %s LIMIT 1", $session_id ),
			ARRAY_A
		);
		$existing = $existing_row ? $existing_row['id'] : null;

		$data = array(
			'messages'      => wp_json_encode( $messages ),
			'message_count' => count( $messages ),
			'updated_at'    => current_time( 'mysql' ),
		);

		// Determine the status to set.
		// For existing conversations, preserve protected statuses — these
		// represent "something other than the AI is in charge" and must never
		// be silently reverted to 'active' by a routine save.
		//
		// 'escalated' too: a routine save (an automatic reply, a heartbeat) must not put a
		// conversation that waits for a person back to 'active'.
		$protected_statuses = array( 'blocked', 'with_agent', 'closed', 'escalated' );
		$current_status     = $existing_row ? $existing_row['status'] : '';

		if ( $escalated ) {
			$data['escalated'] = 1;
			$data['status']    = 'escalated';
		} elseif ( $existing && in_array( $current_status, $protected_statuses, true ) ) {
			// Do NOT overwrite protected statuses — leave them as they are.
		} else {
			$data['status'] = 'active';
		}

		// Store page context in the dedicated page views table (for heatmap).
		$page_url   = ! empty( $context['page_url'] )   ? sanitize_url( $context['page_url'] )          : '';
		$page_title = ! empty( $context['page_title'] )  ? sanitize_text_field( $context['page_title'] ) : '';
		$page_type  = ! empty( $context['type'] )        ? sanitize_text_field( $context['type'] )       : 'page';
		// Normalize: the widget sends 'general' for non-WC pages; the heatmap uses 'page'.
		if ( 'general' === $page_type ) {
			$page_type = 'page';
		}
		$product_id = ! empty( $context['product_id'] )  ? absint( $context['product_id'] )              : 0;

		if ( $existing ) {
			// Keep page_url/page_title on conversation for backward compat.
			if ( $page_url ) {
				$data['page_url']   = $page_url;
				$data['page_title'] = $page_title;
			}
			$wpdb->update( $table, $data, array( 'session_id' => $session_id ), null, array( '%s' ) );
		} else {
			$data = array_merge( $data, array(
				'session_id'   => $session_id,
				'user_id'      => $user_id,
				'user_email'   => $email,
				'user_ip_hash' => $ip_hash,
				'page_url'     => $page_url,
				'page_title'   => $page_title,
				'started_at'   => current_time( 'mysql' ),
			) );
			$wpdb->insert( $table, $data );

			// A new conversation started.
			do_action( 'ecomai_conversation_started', $session_id, $context );
		}

		// Record per-page chat activity in the heatmap table.
		if ( $page_url ) {
			$this->record_page_view( $session_id, $page_url, $page_title, $page_type, $product_id );
		}
	}

	/**
	 * Record a page view in the heatmap table.
	 *
	 * Uses INSERT … ON DUPLICATE KEY UPDATE so the same session + page_url
	 * combination increments `message_count` instead of creating duplicates.
	 *
	 * @param string $session_id Session identifier.
	 * @param string $page_url   Full URL of the page.
	 * @param string $page_title Page title.
	 * @param string $page_type  Type: product, category, cart, account, page.
	 * @param int    $product_id WooCommerce product ID (0 if not a product page).
	 */
	private function record_page_view( $session_id, $page_url, $page_title, $page_type, $product_id ) {
		global $wpdb;

		$table = esc_sql( $wpdb->prefix . 'ecomai_chat_page_views' );

		// Bail early if the table does not exist yet (migration may not have run).
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$now = current_time( 'mysql' );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name is safe.
		$wpdb->query( $wpdb->prepare(
			"INSERT INTO {$table}
				( session_id, page_url, page_title, page_type, product_id, message_count, first_message_at, last_message_at )
			VALUES
				( %s, %s, %s, %s, %d, 1, %s, %s )
			ON DUPLICATE KEY UPDATE
				message_count   = message_count + 1,
				page_title      = VALUES( page_title ),
				page_type       = VALUES( page_type ),
				product_id      = VALUES( product_id ),
				last_message_at = VALUES( last_message_at )",
			$session_id,
			$page_url,
			$page_title,
			$page_type,
			$product_id,
			$now,
			$now
		) );
	}

	/**
	 * Ensures a conversation row exists for the given session_id.
	 *
	 * For code that attaches data to a conversation (a tag, for example) before the visitor
	 * has sent a message, or on the very first message, before the regular save() call has run.
	 *
	 * Safe to call repeatedly — it's a no-op if a row already exists, and it will
	 * NOT overwrite any existing messages because it only delegates to save() when
	 * no row is found.
	 *
	 * @param string $session_id Session identifier.
	 * @param array  $context    Optional page context (page_url, page_title, type, product_id).
	 * @return int Row ID (existing or newly inserted).
	 */
	public function ensure_row( $session_id, $context = array() ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		if ( '' === $session_id ) {
			return 0;
		}

		$table    = $wpdb->prefix . self::TABLE;
		$existing = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE session_id = %s LIMIT 1", $session_id )
		);
		if ( $existing ) {
			return (int) $existing;
		}

		// No row yet — delegate to save() with an empty message list. save() handles
		// the insert + the ecomai_conversation_started action + page-view recording.
		$this->save( $session_id, array(), false, '', '', $context );
		return (int) $wpdb->insert_id;
	}

	/**
	 * Adds what this page load's AI requests cost to the conversation (estimated, US dollars).
	 *
	 * @param string $session_id Chat session.
	 * @return void
	 */
	public function add_ai_cost( $session_id ) {
		$used = ECOMAI_API_Handler::take_request_cost();
		if ( $used['calls'] < 1 || ! get_option( 'ecomai_ai_cost_columns' ) ) {
			return;
		}
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->prefix}ecomai_conversations SET ai_cost = ai_cost + %f, ai_requests = ai_requests + %d WHERE session_id = %s", (float) $used['cost'], (int) $used['calls'], (string) $session_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Updates conversation contact info.
	 *
	 * @param string $session_id Session identifier.
	 * @param string $user_name User's name.
	 * @param string $user_email User's email.
	 * @param string $user_phone User's phone.
	 * @return bool
	 */
	public function update_contact_info( $session_id, $user_name, $user_email, $user_phone ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table = $wpdb->prefix . self::TABLE;

		try {
			// Check if conversation exists
			$exists = $wpdb->get_var(
				$wpdb->prepare( "SELECT id FROM {$table} WHERE session_id = %s LIMIT 1", $session_id )
			);

			if ( ! $exists ) {
				ecomai_log( '[ECOMAI] Conversation not found for session: ' . $session_id );
				return false;
			}

			$result = $wpdb->update(
				$table,
				array(
					'user_name'  => sanitize_text_field( $user_name ),
					'user_email' => sanitize_email( $user_email ),
					'user_phone' => sanitize_text_field( $user_phone ),
					'updated_at' => current_time( 'mysql' ),
				),
				array( 'session_id' => $session_id ),
				array( '%s', '%s', '%s', '%s' ),
				array( '%s' )
			);

			if ( $result === false ) {
				ecomai_log( '[ECOMAI] Update failed: ' . $wpdb->last_error );
				return false;
			}

			return true;
		} catch ( Exception $e ) {
			ecomai_log( '[ECOMAI] Exception in update_contact_info: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Extra conditions of every conversation list and count, added through a filter.
	 *
	 * A condition names a whole-number column of the conversations table and the value its rows
	 * must have: array( 'column' => 'escalated', 'value' => 1 ). The SQL is
	 * written here, from the column name (letters, digits and "_" only) and the number.
	 *
	 * @param array $args Arguments of the list being built.
	 * @return string[]
	 */
	public static function extra_conditions( $args = array() ) {
		/**
		 * Filters the extra conditions of the conversation list.
		 *
		 * @param array[] $conditions Each: column (string), value (int), include_null (bool, optional).
		 * @param array   $args       Arguments of the list being built.
		 */
		$conditions = apply_filters( 'ecomai_conversation_list_conditions', array(), (array) $args );
		$clean      = array();
		foreach ( (array) $conditions as $condition ) {
			if ( ! is_array( $condition ) || empty( $condition['column'] ) || ! is_string( $condition['column'] ) || ! isset( $condition['value'] ) || ! preg_match( '/^[a-z][a-z0-9_]{0,63}$/', $condition['column'] ) ) {
				continue;
			}
			$column = '`' . $condition['column'] . '`';
			$sql    = $column . ' = ' . (int) $condition['value'];
			if ( ! empty( $condition['include_null'] ) ) {
				$sql .= ' OR ' . $column . ' IS NULL';
			}
			$clean[] = '( ' . $sql . ' )';
		}
		return $clean;
	}

	/**
	 * Whether a person who is not an administrator works on this conversation (see person_scope()).
	 *
	 * @param int    $user_id    WordPress user ID.
	 * @param string $session_id Session of the conversation.
	 * @return bool
	 */
	public static function person_works_on( $user_id, $session_id ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$scope = self::person_scope( absint( $user_id ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- Own table; the scope condition holds only %d / %s placeholders matched to its values (checked in person_scope()).
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$table} WHERE session_id = %s AND {$scope['sql']} LIMIT 1", array_merge( array( (string) $session_id ), $scope['values'] ) ) );
		return ! empty( $found );
	}

	/**
	 * Which conversations a person who is not an administrator works on: the ones they have
	 * taken over, and the ones waiting for somebody to take over.
	 *
	 * @param int $user_id WordPress user ID.
	 * @return array array( 'sql' => condition with placeholders, 'values' => their values ).
	 */
	public static function person_scope( $user_id ) {
		global $wpdb;
		$conversations = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$sessions      = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$default       = array(
			'sql'    => "( EXISTS ( SELECT 1 FROM {$sessions} own WHERE own.conversation_id = {$conversations}.id AND own.agent_id = %d AND own.status = 'active' ) OR ( {$conversations}.status = 'escalated' AND NOT EXISTS ( SELECT 1 FROM {$sessions} taken WHERE taken.conversation_id = {$conversations}.id AND taken.status = 'active' ) ) )",
			'values' => array( absint( $user_id ) ),
		);
		/**
		 * Filters that condition.
		 *
		 * @param array $scope   array( 'sql' => condition with %d / %s placeholders, 'values' => their values ).
		 * @param int   $user_id WordPress user ID.
		 */
		$scope = apply_filters( 'ecomai_conversation_person_scope', $default, absint( $user_id ) );
		if (
			! is_array( $scope ) || empty( $scope['sql'] ) || ! is_string( $scope['sql'] )
			|| ! isset( $scope['values'] ) || ! is_array( $scope['values'] )
			|| false !== strpos( $scope['sql'], ';' )
			|| preg_match_all( '/%[ds]/', $scope['sql'] ) !== count( $scope['values'] )
			|| preg_match( '/%(?![ds])/', $scope['sql'] )
		) {
			return $default;
		}
		return array(
			'sql'    => $scope['sql'],
			'values' => array_values( $scope['values'] ),
		);
	}

	/**
	 * Returns paginated list of conversations for admin view.
	 *
	 * @param array $args Query arguments.
	 * @return array { items: array, total: int, pages: int }
	 */
	public function get_all( $args = array() ) {
		global $wpdb;

		$defaults = array(
			'per_page'      => 20,
			'page'          => 1,
			'status'        => '',
			'escalated'     => '',
			'search'        => '',
			'date_from'     => '',
			'date_to'       => '',
			'rating'        => '',
			'orderby'       => 'updated_at',
			'order'         => 'DESC',
			'agent_user_id' => 0,  // When set, only the conversations this person works on (see person_scope()).
			'archived'      => '',  // '' = non-archived only (default), '1' = archived only, 'all' = both.
			'sentiment'     => '',  // Filter by sentiment: positive, neutral, negative, frustrated.
			'handler'       => '',  // Admin filter: '' = any, 'ai' = AI-only (no agent sessions),
			                         // 'unhandled' = escalated with no active agent, or numeric WP user ID.
		);

		$args   = wp_parse_args( $args, $defaults );
		$table  = $wpdb->prefix . self::TABLE;
		$where  = array( '1=1' );
		$values = array();

		// Session ids starting with internal_ are reserved for test chats run by staff from the
		// admin area: they are never listed or counted.
		$where[]  = 'session_id NOT LIKE %s';
		$values[] = $wpdb->esc_like( 'internal_' ) . '%';

		// Archive filter: by default hide archived conversations.
		if ( '1' === $args['archived'] ) {
			$where[] = 'archived = 1';
		} elseif ( 'all' !== $args['archived'] ) {
			$where[] = '( archived = 0 OR archived IS NULL )';
		}

		foreach ( self::extra_conditions( $args ) as $condition ) {
			$where[] = $condition;
		}

		if ( isset( $args['tag'] ) && 'untagged' === $args['tag'] ) {
			$where[] = "( tags = '' OR tags IS NULL )";
		} elseif ( ! empty( $args['tag'] ) ) {
			$tag_filter = sanitize_text_field( $args['tag'] );
			// A tag and its older names (see tag_badges()).
			$badges   = self::tag_badges();
			$names    = array_merge( array( $tag_filter ), isset( $badges[ $tag_filter ]['aliases'] ) ? (array) $badges[ $tag_filter ]['aliases'] : array() );
			$where[]  = '( ' . implode( ' OR ', array_fill( 0, count( $names ), 'tags LIKE %s' ) ) . ' )';
			foreach ( $names as $name ) {
				$values[] = '%' . $wpdb->esc_like( (string) $name ) . '%';
			}
		}

		if ( ! empty( $args['sentiment'] ) ) {
			$where[]  = 'sentiment = %s';
			$values[] = sanitize_text_field( $args['sentiment'] );
		}

		// Has orders filter — restrict to sessions that have (or do not have) any
		// WooCommerce orders attributed via `_ecomai_session_id` meta.
		if ( isset( $args['has_orders'] ) && '' !== $args['has_orders'] ) {
			$using_hpos = class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' )
				&& \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();

			if ( $using_hpos ) {
				$meta_table = esc_sql( $wpdb->prefix . 'wc_orders_meta' );
				$subq = "SELECT DISTINCT meta_value FROM {$meta_table} WHERE meta_key = '_ecomai_session_id'";
			} else {
				$subq = "SELECT DISTINCT meta_value FROM {$wpdb->postmeta} WHERE meta_key = '_ecomai_session_id'";
			}

			if ( '1' === (string) $args['has_orders'] ) {
				$where[] = "session_id IN ({$subq})";
			} else {
				$where[] = "session_id NOT IN ({$subq})";
			}
		}

		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$values[] = sanitize_text_field( $args['status'] );
		}

		if ( $args['escalated'] !== '' ) {
			$where[]  = 'escalated = %d';
			$values[] = absint( $args['escalated'] );
		}

		if ( ! empty( $args['rating'] ) ) {
			if ( $args['rating'] === 'low' ) {
				$where[] = 'satisfaction_rating BETWEEN 1 AND 2';
			} elseif ( 'rated' === $args['rating'] ) {
				$where[] = 'satisfaction_rating BETWEEN 1 AND 5';
			} else {
				$rating = absint( $args['rating'] );
				if ( $rating >= 1 && $rating <= 5 ) {
					$where[]  = 'satisfaction_rating = %d';
					$values[] = $rating;
				}
			}
		}

		// Handler filter (admin drill-down): AI-only, unhandled (escalated w/o active agent),
		// or a specific WP user ID matching ecomai_agent_sessions.agent_id. Skipped when
		// agent_user_id is in use (the list is then already limited to one person).
		$handler = isset( $args['handler'] ) ? (string) $args['handler'] : '';
		if ( '' !== $handler && empty( $args['agent_user_id'] ) ) {
			$ags = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
			if ( 'ai' === $handler ) {
				// Conversations with no agent session at all.
				$where[] = "NOT EXISTS ( SELECT 1 FROM {$ags} s WHERE s.conversation_id = {$table}.id )";
			} elseif ( 'unhandled' === $handler ) {
				// "Unhandled" means the conversation is RIGHT NOW
				// sitting in the escalated queue waiting for an agent. The
				// previous implementation used `escalated = 1 AND no active
				// session` which was correct pre-v2.6.26 but broke once
				// `escalated` became a sticky flag (it now stays 1 forever
				// after any escalation, even cancelled or already handled
				// & handed back). The right signal is `status = 'escalated'`
				// — that flips on at submit-form and only flips off when an
				// agent takes over (→ with_agent), the customer cancels
				// (→ active), or the conversation closes (→ closed). So
				// status='escalated' is exactly the "still waiting" subset.
				$where[] = "status = 'escalated'";
			} elseif ( ctype_digit( $handler ) ) {
				$handler_wp_id = absint( $handler );
				if ( $handler_wp_id > 0 ) {
					$where[]  = "EXISTS ( SELECT 1 FROM {$ags} s WHERE s.conversation_id = {$table}.id AND s.agent_id = %d )";
					$values[] = $handler_wp_id;
				}
			}
		}

		if ( ! empty( $args['search'] ) ) {
			$like     = '%' . $wpdb->esc_like( sanitize_text_field( $args['search'] ) ) . '%';
			$where[]  = '(user_email LIKE %s OR session_id LIKE %s OR user_name LIKE %s OR messages LIKE %s)';
			$values[] = $like;
			$values[] = $like;
			$values[] = $like;
			$values[] = $like;
		}

		if ( ! empty( $args['date_from'] ) ) {
			$where[]  = 'started_at >= %s';
			$values[] = sanitize_text_field( $args['date_from'] ) . ' 00:00:00';
		}

		if ( ! empty( $args['date_to'] ) ) {
			$where[]  = 'started_at <= %s';
			$values[] = sanitize_text_field( $args['date_to'] ) . ' 23:59:59';
		}

		// A person who is not an administrator sees only the conversations they work on.
		if ( ! empty( $args['agent_user_id'] ) ) {
			$scope   = self::person_scope( absint( $args['agent_user_id'] ) );
			$where[] = $scope['sql'];
			$values  = array_merge( $values, $scope['values'] );
		}

		// Conditions hold placeholders only; their values are in $values, in the same order. $values is
		// never empty (the first condition always carries one), so prepare() always has arguments.
		$where_sql = implode( ' AND ', $where );

		// ORDER BY: the column comes from this allowlist and the direction is the literal ASC or DESC,
		// never the raw request value.
		$allowed_orderby = array( 'updated_at', 'satisfaction_rating' );
		$orderby         = in_array( $args['orderby'], $allowed_orderby, true ) ? $args['orderby'] : 'updated_at';
		$order   = strtoupper( $args['order'] ) === 'ASC' ? 'ASC' : 'DESC';

		$per_page = max( 1, absint( $args['per_page'] ) );
		$offset   = ( max( 1, absint( $args['page'] ) ) - 1 ) * $per_page;

		$row_values = array_merge( $values, array( $per_page, $offset ) );

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- only table names, the placeholder-only conditions built above and the allowlisted ORDER BY are interpolated; every value goes through prepare().
		$total = (int) $wpdb->get_var(
			$wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}", $values )
		);
		$items = $wpdb->get_results(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d", $row_values ),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber

		foreach ( $items as &$item ) {
			$item['messages_decoded'] = json_decode( $item['messages'], true ) ?: array();
			unset( $item['messages'] );
		}

		// v2.8.38 (C2 fix) — Aggregated summary scoped to the SAME WHERE
		// clause as the rows query, so the conversations admin's stat tile
		// row reflects the FULL filtered total, not just the current page
		// slice. Pre-v2.8.38 the view computed tile sums by walking
		// $items in PHP which only iterates max(per_page) rows — admins
		// filtering to "all escalated, last 30 days" with 200 matches
		// would see "Escalated: 12" because that's how many of the 20
		// rows on the visible page are escalated. Misleading at scale.
		//
		// One extra aggregate query, same WHERE binding values. Returns
		// counts and avg_rating; the active-fresh count uses a
		// presence-aware predicate that matches ecomai_is_conversation_fresh()
		// in admin/class-ecomai-admin.php so PHP and SQL agree on what
		// "active right now" means.
		//
		// Fields:
		//   escalated            — escalated = 1
		//   escalated_cancelled  — escalated = 1 AND tags LIKE '%escalation_cancelled%'
		//   with_agent           — status = 'with_agent'
		//   active_fresh         — status = 'active' AND has presence ping ≤ 90s
		//   today_started        — started_at >= today midnight UTC
		//   rated_count          — satisfaction_rating BETWEEN 1 AND 5
		//   rating_total         — SUM of those ratings (avg computed in PHP for clean rounding)
		//   low_rated            — satisfaction_rating BETWEEN 1 AND 2
		//   unrated_escalated    — escalated = 1 AND (rating IS NULL OR rating = 0)
		$summary = array(
			'escalated'           => 0,
			'escalated_cancelled' => 0,
			'with_agent'          => 0,
			'active_fresh'        => 0,
			'today_started'       => 0,
			'rated_count'         => 0,
			'rating_total'        => 0,
			'low_rated'           => 0,
			'unrated_escalated'   => 0,
			'avg_rating'          => 0,
		);

		// 90-second strict-presence threshold for the active_fresh count
		// (matches ecomai_is_conversation_fresh() in admin/class-ecomai-admin.php).
		// CAVEAT: `user_presence_at` is stored via `current_time( 'mysql' )`
		// (site-local time, NOT GMT — see ECOMAI_Core lines ~1370/1642/1720/5560).
		// We compute the cutoff in site-local too so the SQL comparison agrees
		// with the data shape. ecomai_is_conversation_fresh() in PHP uses
		// `strtotime( $row->user_presence_at )` against `time() - 90`, which
		// works on the same misalignment but is symmetric — same pattern here.
		$fresh_cutoff = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 90 );
		// "Today midnight" for the started_at comparison. Same site-local
		// storage convention; mirrors the pre-v2.8.38 PHP foreach loop's
		// `strtotime( 'today 00:00:00', current_time( 'timestamp' ) )` bound.
		$today_midnight_str = gmdate( 'Y-m-d H:i:s', strtotime( 'today 00:00:00', current_time( 'timestamp' ) ) );

		// The 3 placeholders of the column list come ahead of the WHERE values.
		$summary_values = array_merge(
			array(
				'%' . $wpdb->esc_like( 'escalation_cancelled' ) . '%',
				$fresh_cutoff,
				$today_midnight_str,
			),
			$values
		);

		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- only table names and the placeholder-only conditions built above are interpolated; every value goes through prepare().
		$summary_row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT
					SUM( CASE WHEN escalated = 1 THEN 1 ELSE 0 END ) AS escalated,
					SUM( CASE WHEN escalated = 1 AND tags LIKE %s THEN 1 ELSE 0 END ) AS escalated_cancelled,
					SUM( CASE WHEN status = 'with_agent' THEN 1 ELSE 0 END ) AS with_agent,
					SUM( CASE WHEN status = 'active' AND user_presence = 'online' AND user_presence_at IS NOT NULL AND user_presence_at >= %s THEN 1 ELSE 0 END ) AS active_fresh,
					SUM( CASE WHEN started_at >= %s THEN 1 ELSE 0 END ) AS today_started,
					SUM( CASE WHEN satisfaction_rating BETWEEN 1 AND 5 THEN 1 ELSE 0 END ) AS rated_count,
					COALESCE( SUM( CASE WHEN satisfaction_rating BETWEEN 1 AND 5 THEN satisfaction_rating ELSE 0 END ), 0 ) AS rating_total,
					SUM( CASE WHEN satisfaction_rating BETWEEN 1 AND 2 THEN 1 ELSE 0 END ) AS low_rated,
					SUM( CASE WHEN escalated = 1 AND ( satisfaction_rating IS NULL OR satisfaction_rating = 0 ) THEN 1 ELSE 0 END ) AS unrated_escalated
				FROM {$table}
				WHERE {$where_sql}",
				$summary_values
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
		if ( is_array( $summary_row ) ) {
			foreach ( $summary as $sk => $sv ) {
				if ( isset( $summary_row[ $sk ] ) ) {
					$summary[ $sk ] = (int) $summary_row[ $sk ];
				}
			}
			$summary['avg_rating'] = $summary['rated_count'] > 0
				? round( $summary['rating_total'] / $summary['rated_count'], 1 )
				: 0;
		}

		return array(
			'items'   => $items,
			'total'   => $total,
			'pages'   => max( 1, ceil( $total / $per_page ) ),
			'summary' => $summary,
		);
	}

	/**
	 * Returns a single conversation by session ID.
	 *
	 * @param string $session_id Session identifier.
	 * @return array|null
	 */
	public function get_by_session( $session_id ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;
		$row   = $wpdb->get_row(
			$wpdb->prepare( "SELECT * FROM {$table} WHERE session_id = %s LIMIT 1", $session_id ),
			ARRAY_A
		);
		if ( $row ) {
			$row['messages_decoded'] = json_decode( $row['messages'], true ) ?: array();
		}
		return $row;
	}

	/**
	 * Closes a conversation by session ID (sets status to "closed").
	 *
	 * @param string $session_id Session identifier.
	 * @return bool
	 */
	public function close_conversation( $session_id, $force = false ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		$existing = $wpdb->get_row(
			$wpdb->prepare( "SELECT id, status FROM {$table} WHERE session_id = %s LIMIT 1", $session_id )
		);

		if ( ! $existing ) {
			return false;
		}

		// Don't close agent-handled or escalated conversations from the frontend
		// unless force is true (admin action). Agents need the conversation open.
		if ( ! $force && in_array( $existing->status, array( 'with_agent', 'escalated' ), true ) ) {
			// Just mark idle instead so the stale detector handles it later.
			$this->mark_idle( $session_id );
			return true;
		}

		return (bool) $wpdb->update(
			$table,
			array(
				'status'     => 'closed',
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'session_id' => $session_id ),
			array( '%s', '%s' ),
			array( '%s' )
		);
	}

	/**
	 * Marks a conversation as "idle" — user has left the page or closed the tab.
	 *
	 * The conversation is NOT fully closed; it transitions to "idle" status so
	 * the dashboard shows accurate "Active Now" counts. If the user returns
	 * (same session ID), the next message will reactivate it to "active".
	 *
	 * Only transitions conversations that are currently "active". Conversations
	 * that are escalated, with_agent, or already closed/blocked are untouched.
	 *
	 * @param string $session_id Session identifier.
	 * @return bool
	 */
	public function mark_idle( $session_id ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		// Only mark idle if currently "active" — don't touch escalated/with_agent/closed.
		$result = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET status = 'idle', updated_at = %s WHERE session_id = %s AND status = 'active'",
			current_time( 'mysql' ),
			$session_id
		) );

		return $result !== false;
	}

	/**
	 * Reactivates an idle conversation (user returned).
	 *
	 * @param string $session_id Session identifier.
	 * @return bool
	 */
	public function reactivate_if_idle( $session_id ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		$result = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET status = 'active', updated_at = %s WHERE session_id = %s AND status = 'idle'",
			current_time( 'mysql' ),
			$session_id
		) );

		return $result !== false;
	}

	/**
	 * Marks the closing note a member of the team leaves when closing a conversation. While it is
	 * the last message, the customer has not written since the close.
	 */
	const TEAM_CLOSED_SOURCE = 'team_closed';

	/**
	 * Whether a member of the team closed this conversation and the customer has not written since.
	 *
	 * @param array $conversation Row (get_by_session()).
	 * @return bool
	 */
	public static function closed_by_team( $conversation ) {
		if ( ! is_array( $conversation ) || 'closed' !== ( $conversation['status'] ?? '' ) ) {
			return false;
		}
		$messages = isset( $conversation['messages_decoded'] ) && is_array( $conversation['messages_decoded'] )
			? $conversation['messages_decoded']
			: json_decode( (string) ( $conversation['messages'] ?? '' ), true );
		if ( ! is_array( $messages ) || ! $messages ) {
			return false;
		}
		$last = end( $messages );
		return is_array( $last ) && self::TEAM_CLOSED_SOURCE === ( $last['source'] ?? '' );
	}

	/**
	 * Opens a closed conversation again: the customer wrote to it, or came back to a conversation
	 * closed only because they had gone away. The assistant answers again; an earlier request for a
	 * person ended with the close, so the conversation no longer shows as waiting for one (asking
	 * again goes through the normal hand-over). A conversation the team had closed is tagged
	 * "reopened" so the team sees it came back.
	 *
	 * @param string $session_id Session identifier.
	 * @return bool|null Null when the conversation was not closed; otherwise whether the team had closed it.
	 */
	public function reopen_closed( $session_id ) {
		global $wpdb;

		$session_id   = sanitize_text_field( $session_id );
		$conversation = $this->get_by_session( $session_id );
		if ( ! $conversation || 'closed' !== $conversation['status'] ) {
			return null;
		}
		$by_team  = self::closed_by_team( $conversation );
		$messages = json_decode( (string) ( $conversation['messages'] ?? '' ), true );
		$now      = current_time( 'mysql' );

		$wpdb->update(
			$wpdb->prefix . self::TABLE,
			array(
				'status'              => 'active',
				'user_presence'       => 'online',
				'user_presence_at'    => $now,
				'updated_at'          => $now,
				'escalated'           => 0,
				// The next request for a person counts this phase's turns only.
				'turn_count_baseline' => is_array( $messages ) ? count( $messages ) : (int) ( $conversation['message_count'] ?? 0 ),
			),
			array( 'session_id' => $session_id, 'status' => 'closed' ),
			array( '%s', '%s', '%s', '%s', '%d', '%d' ),
			array( '%s', '%s' )
		);
		if ( $by_team ) {
			$this->add_tag( $session_id, 'reopened' );
		}
		ecomai_log( '[ECOMAI] Reopened closed conversation' . ( $by_team ? ' (closed by the team)' : '' ) . ': ' . $session_id );

		return $by_team;
	}

	/**
	 * Closes inactive conversations (auto-cleanup scheduled task).
	 *
	 * Finds all conversations with status "active" or "idle" that haven't been
	 * updated in more than the configured inactivity period and marks them as "closed".
	 *
	 * @return int Number of conversations closed.
	 */
	public function close_inactive_conversations() {
		global $wpdb;

		$days  = absint( get_option( 'ecomai_inactivity_days', 7 ) );
		$table = $wpdb->prefix . self::TABLE;

		// Times in this table are on the site's clock (current_time( 'mysql' )): compare with
		// site_time_ago(), never with MySQL's NOW(), which follows the database server's time zone.

		// 1. Close all "active" conversations older than the configured inactivity threshold.
		$closed_active = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'closed', updated_at = %s WHERE status = 'active' AND updated_at < %s",
				current_time( 'mysql' ),
				self::site_time_ago( $days * DAY_IN_SECONDS )
			)
		);

		// 2. Close all "idle" conversations older than 15 minutes.
		//    These are conversations where the user navigated away / closed their tab.
		$closed_idle = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table} SET status = 'closed', updated_at = %s WHERE status = 'idle' AND updated_at < %s",
				current_time( 'mysql' ),
				self::site_time_ago( 15 * MINUTE_IN_SECONDS )
			)
		);

		// 3. Hand-overs nobody picked up: after 14 days without any activity (filter
		//    `ecomai_escalation_expiry_days`, 0 = never) the conversation is closed and its queue
		//    entry expires, so the "waiting for an agent" figures show only requests that can still
		//    be answered. The conversation keeps its escalated flag and stays in Conversations.
		$expiry_days    = (int) apply_filters( 'ecomai_escalation_expiry_days', 14 );
		$closed_expired = 0;
		if ( $expiry_days > 0 ) {
			$expiry_cutoff = self::site_time_ago( $expiry_days * DAY_IN_SECONDS );
			$queue_table   = $wpdb->prefix . 'ecomai_escalation_queue';
			$expired_ids   = $wpdb->get_col(
				$wpdb->prepare( "SELECT id FROM {$table} WHERE status = 'escalated' AND updated_at < %s LIMIT 500", $expiry_cutoff )
			);
			if ( $expired_ids ) {
				$expired_ids     = array_map( 'absint', $expired_ids );
				$id_placeholders = implode( ', ', array_fill( 0, count( $expired_ids ), '%d' ) );
				// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- table name and one %d placeholder per id.
				$closed_expired = (int) $wpdb->query(
					$wpdb->prepare(
						"UPDATE {$table} SET status = 'closed', updated_at = %s WHERE id IN ( {$id_placeholders} )",
						array_merge( array( current_time( 'mysql' ) ), $expired_ids )
					)
				);
				$wpdb->query(
					$wpdb->prepare(
						"UPDATE {$queue_table} SET status = 'expired' WHERE status = 'pending' AND conversation_id IN ( {$id_placeholders} )",
						$expired_ids
					)
				);
				// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber
			}
			// Queue rows whose conversation is gone or no longer escalated.
			$wpdb->query(
				$wpdb->prepare( "UPDATE {$queue_table} SET status = 'expired' WHERE status = 'pending' AND created_at < %s", $expiry_cutoff )
			);
		}

		$total_closed = $closed_active + $closed_idle + $closed_expired;

		if ( $total_closed > 0 && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI] Auto-closed ' . $closed_active . ' inactive conversations (older than ' . $days . ' days) + ' . $closed_idle . ' idle conversations (older than 15 min)' );
		}

		return $total_closed;
	}

	/**
	 * Closes stale conversations based on presence heartbeat.
	 *
	 * When the chat widget is open, it sends a presence heartbeat every 15 seconds.
	 * If an "active" conversation has no heartbeat for 5+ minutes, the user has
	 * closed the browser / navigated away without the pagehide event firing.
	 * This method catches those orphaned sessions and closes them.
	 *
	 * Runs every 5 minutes via WP-Cron (ecomai_close_stale_conversations hook).
	 *
	 * v2.5.10 expansion: also closes "idle" conversations whose presence
	 * heartbeat is stale. Without this, a visitor who closes their tab leaves
	 * the row in `idle` forever (until the 15-min sweep in
	 * close_inactive_conversations), which is misleading in the admin dashboard.
	 * The heartbeat fires every 15 s, so a 2-minute gap reliably means the
	 * browser is gone — any same-site navigation completes in a few seconds
	 * and reactivates the row, so the 2-min grace period can never fire during
	 * a legitimate menu click.
	 *
	 * @return int Number of conversations closed.
	 */
	public function close_stale_conversations() {
		global $wpdb;

		$table = $wpdb->prefix . self::TABLE;
		$now   = current_time( 'mysql' );

		// Close "active" conversations where:
		// - user_presence_at exists (widget was tracking presence)
		// - user_presence is NOT 'online' (or heartbeat stopped)
		// - last presence heartbeat was more than 5 minutes ago
		// - NOT in agent-handled statuses (escalated / with_agent stay open for agents)
		$closed_stale = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET status = 'closed', updated_at = %s
				 WHERE status = 'active'
				   AND user_presence_at IS NOT NULL
				   AND user_presence_at < %s
				   AND user_presence IN ('offline', 'away', 'idle')",
				$now,
				self::site_time_ago( 5 * MINUTE_IN_SECONDS )
			)
		);

		// Also close "active" conversations where presence tracking was active
		// but the heartbeat is stale (even if presence says 'online', the heartbeat
		// timestamp proves the browser is gone).
		$closed_heartbeat = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET status = 'closed', updated_at = %s
				 WHERE status = 'active'
				   AND user_presence_at IS NOT NULL
				   AND user_presence = 'online'
				   AND user_presence_at < %s",
				$now,
				self::site_time_ago( 5 * MINUTE_IN_SECONDS )
			)
		);

		// Close "idle" conversations whose presence heartbeat has gone stale —
		// the tab is closed, the customer isn't coming back. A 2-minute grace
		// period is safe because a same-site navigation reactivates the row
		// within seconds; anything older than that means the browser is gone.
		$closed_idle_stale = (int) $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$table}
				 SET status = 'closed', updated_at = %s
				 WHERE status = 'idle'
				   AND (
				       user_presence_at IS NULL
				       OR user_presence_at < %s
				   )",
				$now,
				self::site_time_ago( 2 * MINUTE_IN_SECONDS )
			)
		);

		$total = $closed_stale + $closed_heartbeat + $closed_idle_stale;

		if ( $total > 0 && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI] Closed ' . $total . ' stale conversations (no heartbeat): ' . $closed_stale . ' offline/away + ' . $closed_heartbeat . ' stale-online + ' . $closed_idle_stale . ' stale-idle' );
		}

		return $total;
	}

	/**
	 * Deletes a conversation by ID.
	 *
	 * Also cascades to related rows in ecomai_agent_sessions and ecomai_escalation_queue
	 * so stats (e.g. per-agent "handled" counts) don't end up referencing orphan
	 * sessions for conversations that no longer exist.
	 *
	 * @param int $id Row ID.
	 * @return bool
	 */
	public function delete( $id ) {
		global $wpdb;
		$id    = absint( $id );
		$table = $wpdb->prefix . self::TABLE;

		if ( ! $id ) {
			return false;
		}

		// Cascade-delete agent sessions tied to this conversation.
		$sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$wpdb->delete( $sessions_table, array( 'conversation_id' => $id ), array( '%d' ) );

		// Cascade-delete the hand-over queue entries (they hold the conversation's numeric id).
		$queue_table = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );
		$wpdb->delete( $queue_table, array( 'conversation_id' => (string) $id ), array( '%s' ) );

		$result = (bool) $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		return $result;
	}

	/**
	 * Saves a satisfaction rating for a conversation.
	 *
	 * @param string $session_id Session identifier.
	 * @param int    $rating     Rating value (1-5).
	 * @return bool
	 */
	public function save_satisfaction_rating( $session_id, $rating ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$rating     = absint( $rating );

		// Validate rating is 1-5
		if ( $rating < 1 || $rating > 5 ) {
			return false;
		}

		$table = $wpdb->prefix . self::TABLE;

		$existing = $wpdb->get_var(
			$wpdb->prepare( "SELECT id FROM {$table} WHERE session_id = %s LIMIT 1", $session_id )
		);

		if ( ! $existing ) {
			ecomai_log( '[ECOMAI] Conversation not found for session: ' . $session_id );
			return false;
		}

		$now    = current_time( 'mysql' );
		$result = $wpdb->update(
			$table,
			array(
				'satisfaction_rating'        => $rating,
				'satisfaction_feedback_date' => $now,
				'updated_at'                 => $now,
			),
			array( 'session_id' => $session_id ),
			array( '%d', '%s', '%s' ),
			array( '%s' )
		);

		// Per-handover rating attribution. The conversation-level
		// `satisfaction_rating` column above is now "the most recent rating"
		// (a sliding latest); the per-session rating below is the durable
		// per-handover record so each agent's metrics reflect THEIR own
		// segments, not the cross-contamination of the latest rating
		// applying to every agent who ever touched the conversation.
		//
		// Selection rule: pick the most recent agent_session whose status
		// is `handed_back` or `closed` AND whose rating is still NULL —
		// that's the session that just ended and triggered the customer's
		// rating widget. The "rating IS NULL" guard prevents the new
		// rating from overwriting an earlier session's already-attached
		// rating (e.g., the first agent's 5★ stays on the first agent when the second agent's 1★
		// arrives later — they attach to different rows).
		if ( false !== $result ) {
			$conv_id = (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT id FROM {$table} WHERE session_id = %s LIMIT 1",
				$session_id
			) );
			if ( $conv_id ) {
				$ags = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
				$target_session_id = (int) $wpdb->get_var( $wpdb->prepare(
					"SELECT id FROM {$ags}
					 WHERE conversation_id = %d
					   AND status IN ('handed_back','closed')
					   AND rating IS NULL
					 ORDER BY COALESCE(handed_back_at, closed_at, taken_over_at) DESC
					 LIMIT 1",
					$conv_id
				) );
				if ( $target_session_id ) {
					$wpdb->update(
						$ags,
						array(
							'rating'    => $rating,
							'rating_at' => $now,
						),
						array( 'id' => $target_session_id ),
						array( '%d', '%s' ),
						array( '%d' )
					);
					ecomai_log( sprintf(
						'[ECOMAI Rating] Session-level rating attached: conv=%d session_row=%d rating=%d',
						$conv_id, $target_session_id, $rating
					) );
				} else {
					ecomai_log( sprintf(
						'[ECOMAI Rating] No eligible handed-back/closed session row to attach rating=%d for conv=%d (rating still saved at conversation level).',
						$rating, $conv_id
					) );
				}
			}
		}

		// Rating-driven sentiment sync: the star score is the customer's own
		// verdict on the conversation — it's more reliable than any keyword or
		// LLM inference from the transcript. 1★ → frustrated, 2★ → negative,
		// 4-5★ → positive. 3★ leaves the existing sentiment alone (the AI/
		// keyword classifier's guess is more informative than a middling rating).
		if ( false !== $result ) {
			$rating_sentiment_map = array(
				1 => 'frustrated',
				2 => 'negative',
				4 => 'positive',
				5 => 'positive',
			);
			if ( isset( $rating_sentiment_map[ $rating ] ) ) {
				$this->set_sentiment( $session_id, $rating_sentiment_map[ $rating ] );
			}
		}

		return $result !== false;
	}

	/**
	 * Gets satisfaction rating for a conversation.
	 *
	 * @param string $session_id Session identifier.
	 * @return array|null { rating: int, feedback_date: string }
	 */
	public function get_satisfaction_rating( $session_id ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT satisfaction_rating, satisfaction_feedback_date FROM {$table} WHERE session_id = %s LIMIT 1",
				$session_id
			),
			ARRAY_A
		);

		return $row;
	}

	/**
	 * GDPR data export callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array
	 */
	public function export_user_data( $email, $page = 1 ) {
		global $wpdb;

		$email  = sanitize_email( $email );
		$table  = $wpdb->prefix . self::TABLE;
		$offset = ( $page - 1 ) * 20;

		// A signed-in customer's conversation may carry no address at all, only their account number.
		$account    = get_user_by( 'email', $email );
		$account_id = $account ? (int) $account->ID : 0;

		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT * FROM {$table} WHERE user_email = %s OR ( %d > 0 AND user_id = %d ) LIMIT 20 OFFSET %d",
				$email,
				$account_id,
				$account_id,
				$offset
			),
			ARRAY_A
		);

		$export_items = array();

		foreach ( $rows as $row ) {
			$messages = json_decode( $row['messages'], true ) ?: array();
			$data     = array(
				array( 'name' => __( 'Session ID', 'neoadaptive-ai-support' ), 'value' => $row['session_id'] ),
				array( 'name' => __( 'Started At', 'neoadaptive-ai-support' ), 'value' => $row['started_at'] ),
				array( 'name' => __( 'Status', 'neoadaptive-ai-support' ), 'value' => $row['status'] ),
				array( 'name' => __( 'Messages', 'neoadaptive-ai-support' ), 'value' => $row['message_count'] ),
			);

			foreach ( $messages as $idx => $msg ) {
				$data[] = array(
					'name'  => sprintf( /* translators: 1: number, 2: text */ __( 'Message %1$d (%2$s)', 'neoadaptive-ai-support' ), $idx + 1, $msg['role'] ),
					'value' => $msg['content'],
				);
			}

			$export_items[] = array(
				'group_id'    => 'ecomai_conversations',
				'group_label' => __( 'AI Chatbot Conversations', 'neoadaptive-ai-support' ),
				'item_id'     => 'ecomai-conversation-' . $row['id'],
				'data'        => $data,
			);
		}

		return array(
			'data' => $export_items,
			'done' => count( $rows ) < 20,
		);
	}

	/**
	 * GDPR data erasure callback.
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page number.
	 * @return array
	 */
	/**
	 * Tables, other than conversations, that keep a customer's e-mail address, with the column holding it.
	 * A table that does not exist on the site is skipped.
	 *
	 * @return array table suffix => column.
	 */
	public static function personal_data_tables() {
		/**
		 * Tables that keep a customer's e-mail address (table suffix => column). A hook adds
		 * its own so the personal-data export and erase cover them.
		 *
		 * @param array $tables Tables.
		 */
		return (array) apply_filters(
			'ecomai_personal_data_tables',
			array(
				'ecomai_escalation_queue' => 'user_email',
				'ecomai_blocked_users'    => 'email',
			)
		);
	}

	/**
	 * Deletes the rows of personal_data_tables() that belong to an address (and, where the table has one,
	 * to the matching account number).
	 *
	 * @param string $email      Address.
	 * @param int    $account_id WordPress user id for that address, 0 when none.
	 * @return int Rows removed.
	 */
	public static function erase_other_records( $email, $account_id = 0 ) {
		global $wpdb;
		$removed = 0;
		/**
		 * Tables that also keep a customer's WordPress account id (table suffix => column), cleared
		 * for that account too.
		 *
		 * @param array $tables Tables.
		 */
		$account_tables = (array) apply_filters( 'ecomai_personal_data_account_tables', array() );
		foreach ( self::personal_data_tables() as $suffix => $column ) {
			// Table and column are names registered in code (personal_data_tables()), never request
			// data; a name cannot be a placeholder, so both are reduced to identifier characters.
			$table  = $wpdb->prefix . preg_replace( '/[^A-Za-z0-9_]/', '', (string) $suffix );
			$column = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $column );
			if ( '' === $column || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				continue;
			}
			$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$column} = %s", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names from personal_data_tables(), identifier characters only.
			if ( $account_id > 0 && isset( $account_tables[ $suffix ] ) ) {
				$user_column = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $account_tables[ $suffix ] );
				if ( '' !== $user_column ) {
					$removed += (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE {$user_column} = %d", $account_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names registered in code, identifier characters only.
				}
			}
		}
		return $removed;
	}

	/**
	 * Personal data export: records kept for an address in the tables listed by personal_data_tables().
	 *
	 * @param string $email Address.
	 * @param int    $page  Page (everything fits in the first).
	 * @return array
	 */
	public function export_other_records( $email, $page = 1 ) {
		global $wpdb;
		$email = sanitize_email( $email );
		$items = array();
		foreach ( self::personal_data_tables() as $suffix => $column ) {
			// Names registered in code (personal_data_tables()), reduced to identifier characters.
			$table  = $wpdb->prefix . preg_replace( '/[^A-Za-z0-9_]/', '', (string) $suffix );
			$column = preg_replace( '/[^A-Za-z0-9_]/', '', (string) $column );
			if ( '' === $column || $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) !== $table ) {
				continue;
			}
			$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$table} WHERE {$column} = %s LIMIT 200", $email ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table and column names from personal_data_tables(), identifier characters only.
			foreach ( (array) $rows as $row ) {
				$data = array();
				foreach ( $row as $field => $value ) {
					if ( null === $value || '' === $value || 'id' === $field ) {
						continue;
					}
					$data[] = array( 'name' => $field, 'value' => is_scalar( $value ) ? (string) $value : wp_json_encode( $value ) );
				}
				$items[] = array(
					'group_id'    => 'ecomai_records',
					'group_label' => __( 'AI Assistant: contact and follow-up records', 'neoadaptive-ai-support' ),
					'item_id'     => $suffix . '-' . ( $row['id'] ?? md5( wp_json_encode( $row ) ) ),
					'data'        => $data,
				);
			}
		}
		return array( 'data' => $items, 'done' => true );
	}

	public function erase_user_data( $email, $page = 1 ) {
		global $wpdb;

		$email = sanitize_email( $email );
		$table = $wpdb->prefix . self::TABLE;

		// Collect IDs first so we can cascade-delete dependent rows.
		// By address, and by account number for a signed-in customer whose conversation carries no address.
		$account    = get_user_by( 'email', $email );
		$account_id = $account ? (int) $account->ID : 0;
		$ids        = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE user_email = %s OR ( %d > 0 AND user_id = %d )", $email, $account_id, $account_id ) );
		$this->cascade_delete_conversation_children( $ids );

		$deleted = 0;
		$ids     = array_values( array_filter( array_map( 'absint', (array) $ids ) ) );
		if ( ! empty( $ids ) ) {
			$id_placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
			$deleted         = (int) $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE id IN ( {$id_placeholders} )", $ids ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and one %d placeholder per id.
		}

		// The other places that keep this address (personal_data_tables()).
		$deleted += self::erase_other_records( $email, $account_id );

		return array(
			'items_removed'  => $deleted ? true : false,
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Cascade-delete rows in dependent tables for a batch of conversation IDs.
	 * Called from erase_user_data() and cleanup_old_conversations() to prevent
	 * orphan session/queue rows from accumulating and skewing agent stats.
	 *
	 * @param int[] $ids Conversation IDs being deleted.
	 */
	private function cascade_delete_conversation_children( $ids ) {
		if ( empty( $ids ) ) {
			return;
		}
		global $wpdb;
		$ids         = array_map( 'absint', $ids );
		$ids         = array_filter( $ids );
		if ( empty( $ids ) ) {
			return;
		}
		$placeholders = implode( ',', array_fill( 0, count( $ids ), '%d' ) );
		$conv_table   = $wpdb->prefix . self::TABLE;

		$sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and generated %d placeholders only.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$sessions_table} WHERE conversation_id IN ($placeholders)", $ids ) );

		// The hand-over queue holds the conversation's numeric id in a text column.
		$queue_table       = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );
		$text_placeholders = implode( ',', array_fill( 0, count( $ids ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table name and generated %s placeholders only.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$queue_table} WHERE conversation_id IN ($text_placeholders)", array_map( 'strval', $ids ) ) );
	}

	/**
	 * Removes conversations older than the configured retention period.
	 */
	public function cleanup_old_conversations() {
		global $wpdb;

		$days  = absint( get_option( 'ecomai_data_retention_days', 90 ) );
		$table = $wpdb->prefix . self::TABLE;

		// Collect IDs first so the rows that depend on them are deleted too. started_at is stored
		// in the site's time, so the limit is worked out in the site's time as well.
		$before  = gmdate( 'Y-m-d H:i:s', (int) current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
		$old_ids = $wpdb->get_col( $wpdb->prepare( "SELECT id FROM {$table} WHERE started_at < %s", $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
		$this->cascade_delete_conversation_children( $old_ids );

		$wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE started_at < %s", $before ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name only.
	}

	/**
	 * Returns conversation statistics.
	 *
	 * @return array { total_sessions, messages_today, escalations_total, active_today }
	 */
	/**
	 * Returns dashboard stats, optionally filtered by period.
	 *
	 * @param string $period '7d', '30d', or 'all'. Default '7d'.
	 * @return array
	 */
	public function get_stats( $period = '7d' ) {
		global $wpdb;

		$table = $wpdb->prefix . self::TABLE;
		$today = current_time( 'Y-m-d' );

		// Compute cutoff dates based on period. '1d' is
		// a CLOSED window (yesterday only), so we also compute the
		// end_cutoff (= today) and route every date_clause through
		// date_window_args() which honors both bounds. '7d'/'30d'/'all'
		// keep their original open-ended behavior because end_cutoff
		// is null for them.
		$cutoff     = $this->period_cutoff( $period, $today );
		$end_cutoff = $this->period_end_cutoff( $period, $today );

		// Values of the date window and of the "not an internal session" pattern, for the placeholders below.
		$internal_like = $wpdb->esc_like( 'internal_' ) . '%';
		$date_args     = $this->date_window_args( $cutoff, $end_cutoff );

		// --- Core metrics (filtered by period) ---
		$total_sessions    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE 1=1 AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", array_merge( array( $internal_like ), $date_args ) ) );
		$messages_period   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(message_count), 0) FROM {$table} WHERE 1=1 AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", array_merge( array( $internal_like ), $date_args ) ) );
		$escalations_total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE escalated = 1 AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", array_merge( array( $internal_like ), $date_args ) ) );
		$active_period     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE 1=1 AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", array_merge( array( $internal_like ), $date_args ) ) );
		$avg_msg           = $wpdb->get_var( $wpdb->prepare( "SELECT AVG(message_count) FROM {$table} WHERE message_count > 0 AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", array_merge( array( $internal_like ), $date_args ) ) );
		$avg_messages      = $avg_msg ? round( (float) $avg_msg, 1 ) : 0;

		// --- Extended metrics ---
		$extended = $this->get_extended_stats( $table, $today, $period, $cutoff, $end_cutoff );

		// --- Recent conversations (always latest, not period-filtered) ---
		$recent_rows = $wpdb->get_results(
			"SELECT id, session_id, user_name, user_email, user_phone, message_count, status, escalated, satisfaction_rating, started_at, updated_at
			 FROM $table
			 WHERE session_id NOT LIKE 'internal\\_%' AND ( archived = 0 OR archived IS NULL )
			 ORDER BY updated_at DESC
			 LIMIT 10",
			ARRAY_A
		);

		return array_merge(
			array(
				'period'               => $period,
				'total_sessions'       => $total_sessions,
				'messages_today'       => $messages_period,
				'escalations_total'    => $escalations_total,
				'active_today'         => $active_period,
				'avg_messages'         => $avg_messages,
				'recent_conversations' => is_array( $recent_rows ) ? $recent_rows : array(),
				'server_time'          => current_time( 'timestamp' ),
			),
			$extended
		);
	}

	/**
	 * Computes the cutoff date string for a given period.
	 *
	 * '1d' is a CLOSED window (yesterday's full day,
	 * not a rolling "today + previous day" range), so callers that
	 * use the cutoff also need to call period_end_cutoff() to get
	 * the upper bound (today's date) and pass both into
	 * date_window_args().
	 *
	 * @param string $period '1d', '7d', '30d', or 'all'.
	 * @param string $today  Today in Y-m-d format.
	 * @return string|null Y-m-d cutoff date, or null for 'all'.
	 */
	private function period_cutoff( $period, $today ) {
		if ( '1d' === $period ) {
			// Yesterday's date — start of the closed window.
			return gmdate( 'Y-m-d', strtotime( $today . ' -1 day' ) );
		}
		if ( '7d' === $period ) {
			return gmdate( 'Y-m-d', strtotime( $today . ' -6 days' ) );
		}
		if ( '30d' === $period ) {
			return gmdate( 'Y-m-d', strtotime( $today . ' -29 days' ) );
		}
		return null; // 'all'
	}

	/**
	 * Computes the END cutoff date for periods with closed windows.
	 *
	 * '1d' (yesterday only) needs an upper bound at today's
	 * 00:00:00 to exclude today's rows. '7d'/'30d'/'all' are rolling
	 * windows ending "now" (open-ended) so they return null — the
	 * date_clause builder skips the upper bound when this is null,
	 * preserving the pre-v2.8.91 behavior for those periods.
	 *
	 * @param string $period '1d', '7d', '30d', or 'all'.
	 * @param string $today  Today in Y-m-d format.
	 * @return string|null Y-m-d end-cutoff date for closed windows, null otherwise.
	 */
	private function period_end_cutoff( $period, $today ) {
		if ( '1d' === $period ) {
			// Today's date — the upper bound (exclusive) for "yesterday only".
			return $today;
		}
		// Open-ended rolling windows have no upper bound.
		return null;
	}

	/**
	 * The four values of a date window written in a statement as
	 * "AND ( %d = 0 OR column >= %s ) AND ( %d = 0 OR column < %s )": whether there is a start, the
	 * start, whether there is an end, the end. The statement stays the same whatever the period, so
	 * it can be written in full where it runs, and prepare() always receives its values. Same rule as
	 * date_window_args(): no start date means no date filter at all.
	 *
	 * @param string|null $cutoff     Y-m-d start date or null for no filter.
	 * @param string|null $end_cutoff Y-m-d end date (exclusive) or null for open-ended.
	 * @return array { int has start, string start, int has end, string end }
	 */
	public function date_window_args( $cutoff, $end_cutoff = null ) {
		$has_start = empty( $cutoff ) ? 0 : 1;
		$has_end   = ( $has_start && ! empty( $end_cutoff ) ) ? 1 : 0;
		return array(
			$has_start,
			$has_start ? $cutoff . ' 00:00:00' : '',
			$has_end,
			$has_end ? $end_cutoff . ' 00:00:00' : '',
		);
	}

	/**
	 * Extended dashboard stats, separated for error isolation.
	 *
	 * @param string      $table      Table name with prefix.
	 * @param string      $today      Today in Y-m-d format.
	 * @param string      $period     '1d', '7d', '30d', or 'all'.
	 * @param string|null $cutoff     Y-m-d start cutoff date or null for all time.
	 * @param string|null $end_cutoff Y-m-d end cutoff date (exclusive) for closed
	 *                                windows like '1d' (yesterday only). Null for
	 *                                rolling windows ('7d'/'30d'/'all'). v2.8.91.
	 * @return array
	 */
	private function get_extended_stats( $table, $today, $period = '7d', $cutoff = null, $end_cutoff = null ) {
		global $wpdb;

		$defaults = array(
			'avg_satisfaction'     => 0,
			'total_ratings'        => 0,
			'rating_distribution'  => array( 1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0 ),
			'active_now'           => 0,
			'escalations_period'   => 0,
			'daily_trend'          => array(),
			'resolution_rate'      => 0,
			'total_closed'         => 0,
			'period_total'         => 0,
			'period_ai_only'       => 0,
			'blocked_users_count'  => 0,
			'agent_sessions_period' => 0,
			'avg_response_time'    => 0,
			'kb_snippets'          => 0,
			'kb_documents'         => 0,
			'kb_last_updated'      => '',
			'escalation_keywords'  => array(),
			'tag_distribution'     => array(),
			'tagged_count'         => 0,
			'untagged_count'       => 0,
			'hourly_heatmap'       => array(),
			'heatmap_col_labels'   => array(),
			'sentiment_distribution' => array( 'positive' => 0, 'neutral' => 0, 'negative' => 0, 'frustrated' => 0 ),
			'conversation_insights' => array( 'tag_sentiment_matrix' => array(), 'insights' => array(), 'sentiment_trend' => array(), 'tag_trend' => array() ),
			'page_heatmap'         => array(),
			'revenue_stats'        => array(),
			'kpi_deltas'           => array(),
			'kpi_sparklines'       => array(),
			'anomalies'            => array(),
			'actionables'          => array(),
		);

		$result = $defaults;

		// Archived conversations are excluded from all dashboard stats (written out in each query).

		// Period-based date window. routed through
		// date_window_args() so the closed-window '1d' (yesterday
		// only) gets its upper bound applied automatically. Open-
		// ended windows ('7d'/'30d'/'all') produce identical SQL to
		// the pre-v2.8.91 inline pattern (no upper bound applied
		// when $end_cutoff is null).
		$date_args     = $this->date_window_args( $cutoff, $end_cutoff );
		$internal_like = $wpdb->esc_like( 'internal_' ) . '%';

		// Satisfaction (period-filtered).
		$avg_sat = $wpdb->get_var( $wpdb->prepare( "SELECT AVG(satisfaction_rating) FROM {$table} WHERE satisfaction_rating > 0 AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );
		$result['avg_satisfaction'] = $avg_sat ? round( (float) $avg_sat, 1 ) : 0;
		$result['total_ratings']    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE satisfaction_rating > 0 AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );

		$dist_rows = $wpdb->get_results( $wpdb->prepare( "SELECT satisfaction_rating AS rating, COUNT(*) AS cnt FROM {$table} WHERE satisfaction_rating > 0 AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s ) GROUP BY satisfaction_rating ORDER BY satisfaction_rating", $date_args ), ARRAY_A );
		if ( is_array( $dist_rows ) ) {
			foreach ( $dist_rows as $row ) {
				$r = (int) $row['rating'];
				if ( $r >= 1 && $r <= 5 ) {
					$result['rating_distribution'][ $r ] = (int) $row['cnt'];
				}
			}
		}

		// Active right now — always real-time (not period-filtered).
		// A conversation is open while a person handles or awaits it, or while its visitor was seen in
		// the last five minutes (site clock). One with no presence signal is open only if it moved in
		// that time, otherwise old conversations would count as open forever.
		$recent               = self::site_time_ago( 5 * MINUTE_IN_SECONDS );
		$result['active_now'] = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM $table
				 WHERE status IN ('active', 'with_agent', 'escalated')
				   AND session_id NOT LIKE %s
				   AND ( archived = 0 OR archived IS NULL )
				   AND (
				       status IN ('with_agent', 'escalated')
				       OR user_presence_at >= %s
				       OR updated_at >= %s
				   )",
				$wpdb->esc_like( 'internal_' ) . '%',
				$recent,
				$recent
			)
		);

		// Escalations in period.
		$result['escalations_period'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE escalated = 1 AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );

		// Daily trend — number of days depends on period.
		//   v2.6.57: previously 'all' was hardcoded to 30 (same as 30d), so
		//   the All-Time button was a no-op for the trend chart. Now All-Time
		//   spans from the oldest event to today, capped at 90 days (matches
		//   the heatmap behavior). With <90 days of data, shows actual span.
		if ( '30d' === $period ) {
			$trend_days = 30;
		} elseif ( '7d' === $period ) {
			$trend_days = 7;
		} else {
			$oldest_event = $wpdb->get_var( "SELECT MIN(DATE(started_at)) FROM $table WHERE 1=1 AND ( archived = 0 OR archived IS NULL )" );
			if ( ! $oldest_event ) {
				$trend_days = 30;
			} else {
				$today_str  = current_time( 'Y-m-d' );
				$span       = max( 1, (int) ( ( strtotime( $today_str ) - strtotime( $oldest_event ) ) / 86400 ) + 1 );
				$trend_days = min( 90, $span );
			}
		}
		$trend = array();
		for ( $i = $trend_days - 1; $i >= 0; $i-- ) {
			$d = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . " -{$i} days" ) );
			$trend[ $d ] = array( 'conversations' => 0, 'escalations' => 0 );
		}
		$trend_cutoff = gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' -' . ( $trend_days - 1 ) . ' days' ) );
		$trend_rows = $wpdb->get_results( $wpdb->prepare( "SELECT DATE(started_at) AS day, COUNT(*) AS cnt, COALESCE(SUM(escalated),0) AS esc_cnt FROM $table WHERE DATE(started_at) >= %s AND ( archived = 0 OR archived IS NULL ) GROUP BY DATE(started_at) ORDER BY day", $trend_cutoff ), ARRAY_A );
		if ( is_array( $trend_rows ) ) {
			foreach ( $trend_rows as $row ) {
				if ( isset( $trend[ $row['day'] ] ) ) {
					$trend[ $row['day'] ]['conversations'] = (int) $row['cnt'];
					$trend[ $row['day'] ]['escalations']   = (int) $row['esc_cnt'];
				}
			}
		}
		$result['daily_trend'] = $trend;

		// AI resolution (period-filtered): conversations that never needed a person, out of all
		// conversations started in the period. Closing depends on visitors and timers, so counting
		// only closed ones gave "100%" from a handful of rows.
		$result['total_closed']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE status = 'closed' AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );
		$result['period_total']   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", array_merge( array( $internal_like ), $date_args ) ) );
		$result['period_ai_only'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE escalated = 0 AND session_id NOT LIKE %s AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", array_merge( array( $internal_like ), $date_args ) ) );
		$result['resolution_rate'] = $result['period_total'] > 0 ? round( ( $result['period_ai_only'] / $result['period_total'] ) * 100, 1 ) : 0;

		// Blocked users — always current state.
		$blocked_table = esc_sql( $wpdb->prefix . 'ecomai_blocked_users' );
		$result['blocked_users_count'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $blocked_table WHERE unblocked_at IS NULL" );

		// Agent performance.
		$sess_table    = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		// Agent sessions in period (same date window, on taken_over_at).
		$result['agent_sessions_period'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sess_table} WHERE 1=1 AND ( %d = 0 OR taken_over_at >= %s ) AND ( %d = 0 OR taken_over_at < %s )", $date_args ) );

		// Average agent response time (period-filtered).
		$avg_rt = $wpdb->get_var( $wpdb->prepare( "SELECT AVG(response_time_seconds) FROM {$sess_table} WHERE response_time_seconds IS NOT NULL AND ( %d = 0 OR taken_over_at >= %s ) AND ( %d = 0 OR taken_over_at < %s )", $date_args ) );
		$result['avg_response_time'] = $avg_rt ? round( (float) $avg_rt ) : 0;


		// Knowledge base health — always current state.
		$snippets_opt = get_option( 'ecomai_knowledge_snippets', '' );
		if ( ! empty( $snippets_opt ) ) {
			$snippets_arr = is_array( $snippets_opt ) ? $snippets_opt : json_decode( $snippets_opt, true );
			if ( is_array( $snippets_arr ) ) {
				$result['kb_snippets'] = count( $snippets_arr );
				foreach ( $snippets_arr as $s ) {
					if ( ! empty( $s['updated_at'] ) && $s['updated_at'] > $result['kb_last_updated'] ) {
						$result['kb_last_updated'] = $s['updated_at'];
					}
				}
			}
		}
		$docs_opt = get_option( 'ecomai_knowledge_documents', '' );
		if ( ! empty( $docs_opt ) ) {
			$docs_arr = is_array( $docs_opt ) ? $docs_opt : json_decode( $docs_opt, true );
			if ( is_array( $docs_arr ) ) {
				$result['kb_documents'] = count( $docs_arr );
			}
		}
		// Further registered knowledge sources (kb_<source>).
		if ( ECOMAI()->knowledge ) {
			foreach ( ECOMAI()->knowledge->get_extra_sources() as $key => $source ) {
				$result[ 'kb_' . $key ] = count( $source['items'] );
				foreach ( $source['items'] as $item ) {
					if ( ! empty( $item['updated_at'] ) && $item['updated_at'] > $result['kb_last_updated'] ) {
						$result['kb_last_updated'] = $item['updated_at'];
					}
				}
			}
		}

		// Top escalation keywords (period-filtered).
		if ( class_exists( 'ECOMAI_Escalation' ) && ECOMAI()->escalation ) {
			$esc = ECOMAI()->escalation;
			if ( method_exists( $esc, 'get_trigger_keywords' ) ) {
				$keywords = $esc->get_trigger_keywords();
				if ( is_array( $keywords ) && ! empty( $keywords ) ) {
					$esc_convos = $wpdb->get_results( $wpdb->prepare( "SELECT messages FROM {$table} WHERE escalated = 1 AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s ) ORDER BY updated_at DESC LIMIT 100", $date_args ), ARRAY_A );
					$kw_counts  = array();
					foreach ( $keywords as $kw ) {
						$kw_counts[ $kw ] = 0;
					}
					if ( is_array( $esc_convos ) ) {
						foreach ( $esc_convos as $conv ) {
							$msgs = json_decode( $conv['messages'], true );
							if ( ! is_array( $msgs ) ) {
								continue;
							}
							$text = '';
							foreach ( $msgs as $m ) {
								if ( isset( $m['role'] ) && 'user' === $m['role'] && isset( $m['content'] ) ) {
									$text .= ' ' . strtolower( $m['content'] );
								}
							}
							foreach ( $keywords as $kw ) {
								if ( false !== strpos( $text, strtolower( $kw ) ) ) {
									$kw_counts[ $kw ]++;
								}
							}
						}
					}
					arsort( $kw_counts );
					$result['escalation_keywords'] = array_slice( $kw_counts, 0, 8, true );
				}
			}
		}

		// Conversation tag distribution (period-filtered).
		$result['tag_distribution'] = array();
		$tag_rows = $wpdb->get_col( $wpdb->prepare( "SELECT tags FROM {$table} WHERE tags != '' AND tags IS NOT NULL AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );
		if ( is_array( $tag_rows ) ) {
			$tag_counts = array();
			foreach ( $tag_rows as $tags_str ) {
				$tags = array_filter( array_map( 'trim', explode( ',', $tags_str ) ) );
				foreach ( $tags as $tag ) {
					if ( ! isset( $tag_counts[ $tag ] ) ) {
						$tag_counts[ $tag ] = 0;
					}
					$tag_counts[ $tag ]++;
				}
			}
			arsort( $tag_counts );
			$result['tag_distribution'] = $tag_counts;
		}
		$result['tagged_count'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE tags != '' AND tags IS NOT NULL AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );
		$result['untagged_count'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE (tags = '' OR tags IS NULL) AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );

		// Sentiment distribution (period-filtered).
		$sentiment_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT sentiment, COUNT(*) AS cnt FROM {$table}
				 WHERE sentiment != '' AND sentiment IS NOT NULL AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )
				 GROUP BY sentiment",
				$date_args
			),
			ARRAY_A
		);
		if ( is_array( $sentiment_rows ) ) {
			foreach ( $sentiment_rows as $srow ) {
				$skey = $srow['sentiment'];
				if ( isset( $result['sentiment_distribution'][ $skey ] ) ) {
					$result['sentiment_distribution'][ $skey ] = (int) $srow['cnt'];
				}
			}
		}

		// --- Conversation Insights (tag×sentiment cross-analysis + trends) ---
		$result['conversation_insights'] = array(
			'tag_sentiment_matrix' => array(),
			'insights'             => array(),
			'sentiment_trend'      => array(),
			'tag_trend'            => array(),
		);

		// Build tag × sentiment correlation matrix.
		$ts_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT tags, sentiment FROM {$table}
				 WHERE tags != '' AND tags IS NOT NULL
				   AND sentiment != '' AND sentiment IS NOT NULL
				   AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )",
				$date_args
			),
			ARRAY_A
		);
		$ts_matrix = array();
		if ( is_array( $ts_rows ) ) {
			foreach ( $ts_rows as $tsr ) {
				$tags = array_filter( array_map( 'trim', explode( ',', $tsr['tags'] ) ) );
				$sent = $tsr['sentiment'];
				foreach ( $tags as $tag ) {
					if ( ! isset( $ts_matrix[ $tag ] ) ) {
						$ts_matrix[ $tag ] = array( 'positive' => 0, 'neutral' => 0, 'negative' => 0, 'frustrated' => 0, 'total' => 0 );
					}
					if ( isset( $ts_matrix[ $tag ][ $sent ] ) ) {
						$ts_matrix[ $tag ][ $sent ]++;
					}
					$ts_matrix[ $tag ]['total']++;
				}
			}
		}
		$result['conversation_insights']['tag_sentiment_matrix'] = $ts_matrix;

		// Compare current period vs previous period for trend detection.
		// '1d' compares yesterday with the day before.
		if ( $cutoff ) {
			if ( '1d' === $period ) {
				$period_days = 1;
			} elseif ( '30d' === $period ) {
				$period_days = 30;
			} else {
				$period_days = 7;
			}
			$prev_start  = gmdate( 'Y-m-d', strtotime( $cutoff . " -{$period_days} days" ) );
			$prev_end    = $cutoff;

			// Previous period sentiment.
			$prev_sent = $wpdb->get_results( $wpdb->prepare(
				"SELECT sentiment, COUNT(*) AS cnt FROM {$table}
				 WHERE sentiment != '' AND sentiment IS NOT NULL AND ( archived = 0 OR archived IS NULL )
				   AND started_at >= %s AND started_at < %s
				 GROUP BY sentiment",
				$prev_start . ' 00:00:00', $prev_end . ' 00:00:00'
			), ARRAY_A );
			$prev_sent_map = array( 'positive' => 0, 'neutral' => 0, 'negative' => 0, 'frustrated' => 0 );
			if ( is_array( $prev_sent ) ) {
				foreach ( $prev_sent as $ps ) {
					if ( isset( $prev_sent_map[ $ps['sentiment'] ] ) ) {
						$prev_sent_map[ $ps['sentiment'] ] = (int) $ps['cnt'];
					}
				}
			}
			$result['conversation_insights']['sentiment_trend'] = $prev_sent_map;

			// Previous period tags.
			$prev_tags = $wpdb->get_col( $wpdb->prepare(
				"SELECT tags FROM {$table}
				 WHERE tags != '' AND tags IS NOT NULL AND ( archived = 0 OR archived IS NULL )
				   AND started_at >= %s AND started_at < %s",
				$prev_start . ' 00:00:00', $prev_end . ' 00:00:00'
			) );
			$prev_tag_counts = array();
			if ( is_array( $prev_tags ) ) {
				foreach ( $prev_tags as $pts ) {
					$ptags = array_filter( array_map( 'trim', explode( ',', $pts ) ) );
					foreach ( $ptags as $pt ) {
						if ( ! isset( $prev_tag_counts[ $pt ] ) ) {
							$prev_tag_counts[ $pt ] = 0;
						}
						$prev_tag_counts[ $pt ]++;
					}
				}
			}
			$result['conversation_insights']['tag_trend'] = $prev_tag_counts;
		}

		// Generate actionable insight strings.
		$insights = array();
		$curr_sent = $result['sentiment_distribution'];
		$curr_tags = $result['tag_distribution'];
		$curr_total = array_sum( $curr_sent );
		$prev_sent_map = $result['conversation_insights']['sentiment_trend'];
		$prev_total    = ! empty( $prev_sent_map ) ? array_sum( $prev_sent_map ) : 0;

		// v2.6.58: each insight gets an optional `filter_url` field so the
		// frontend can render the bubble as a clickable link that drops
		// the user into the conversations page pre-filtered by whatever
		// the insight is about. Built via `add_query_arg` against the
		// conversations admin URL — supports built-in tags AND custom
		// strings (the v2.5.6 custom-tag filter handles arbitrary values).
		$conv_url = admin_url( 'admin.php?page=ecomai-conversations' );

		// Insight: Frustrated trend.
		if ( $curr_total > 0 && $prev_total > 0 ) {
			$curr_frust_pct = round( ( $curr_sent['frustrated'] / $curr_total ) * 100, 1 );
			$prev_frust_pct = round( ( $prev_sent_map['frustrated'] / $prev_total ) * 100, 1 );
			$frust_delta    = $curr_frust_pct - $prev_frust_pct;
			if ( abs( $frust_delta ) >= 3 ) {
				$insights[] = array(
					'type'       => $frust_delta > 0 ? 'warning' : 'success',
					'icon'       => $frust_delta > 0 ? '⚠️' : '✅',
					'text'       => $frust_delta > 0
						? sprintf( /* translators: 1: number, 2: number, 3: number */ __( 'Frustrated conversations up %1$.1f%% vs previous period (%2$.1f%% → %3$.1f%%)', 'neoadaptive-ai-support' ), abs( $frust_delta ), $prev_frust_pct, $curr_frust_pct )
						: sprintf( /* translators: 1: number, 2: number, 3: number */ __( 'Frustrated conversations down %1$.1f%% vs previous period (%2$.1f%% → %3$.1f%%)', 'neoadaptive-ai-support' ), abs( $frust_delta ), $prev_frust_pct, $curr_frust_pct ),
					'delta'      => round( $frust_delta, 1 ),
					'filter_url' => add_query_arg( array( 'sentiment' => 'frustrated' ), $conv_url ),
				);
			}
		}

		// Insight: Positive trend.
		if ( $curr_total > 0 && $prev_total > 0 ) {
			$curr_pos_pct = round( ( $curr_sent['positive'] / $curr_total ) * 100, 1 );
			$prev_pos_pct = round( ( $prev_sent_map['positive'] / $prev_total ) * 100, 1 );
			$pos_delta    = $curr_pos_pct - $prev_pos_pct;
			if ( abs( $pos_delta ) >= 5 ) {
				$insights[] = array(
					'type'       => $pos_delta > 0 ? 'success' : 'warning',
					'icon'       => $pos_delta > 0 ? '📈' : '📉',
					'text'       => $pos_delta > 0
						? sprintf( /* translators: %f: number */ __( 'Positive sentiment up %.1f%% — customers are happier!', 'neoadaptive-ai-support' ), abs( $pos_delta ) )
						: sprintf( /* translators: %f: number */ __( 'Positive sentiment down %.1f%% vs previous period', 'neoadaptive-ai-support' ), abs( $pos_delta ) ),
					'delta'      => round( $pos_delta, 1 ),
					'filter_url' => add_query_arg( array( 'sentiment' => 'positive' ), $conv_url ),
				);
			}
		}

		// Insight: Rising tags (topics gaining traction).
		$prev_tag_trend = $result['conversation_insights']['tag_trend'];
		if ( ! empty( $curr_tags ) && ! empty( $prev_tag_trend ) ) {
			foreach ( $curr_tags as $tag => $count ) {
				$prev_count = isset( $prev_tag_trend[ $tag ] ) ? $prev_tag_trend[ $tag ] : 0;
				if ( $prev_count > 0 ) {
					$change_pct = round( ( ( $count - $prev_count ) / $prev_count ) * 100 );
					if ( $change_pct >= 30 && $count >= 3 ) {
						$tag_label = ucwords( str_replace( '_', ' ', $tag ) );
						$insights[] = array(
							'type'       => 'info',
							'icon'       => '🔥',
							'text'       => sprintf( /* translators: 1: text, 2: number, 3: number, 4: number */ __( '"%1$s" conversations up %2$d%% vs previous period (%3$d → %4$d)', 'neoadaptive-ai-support' ), $tag_label, $change_pct, $prev_count, $count ),
							'delta'      => $change_pct,
							'filter_url' => add_query_arg( array( 'tag' => $tag ), $conv_url ),
						);
					}
				} elseif ( $count >= 3 ) {
					$tag_label = ucwords( str_replace( '_', ' ', $tag ) );
					$insights[] = array(
						'type'       => 'info',
						'icon'       => '🆕',
						'text'       => sprintf( /* translators: 1: text, 2: number */ __( '"%1$s" is a new trending topic with %2$d conversations', 'neoadaptive-ai-support' ), $tag_label, $count ),
						'delta'      => 100,
						'filter_url' => add_query_arg( array( 'tag' => $tag ), $conv_url ),
					);
				}
			}
		}

		// Insight: Tags with worst sentiment (problem areas).
		if ( ! empty( $ts_matrix ) ) {
			foreach ( $ts_matrix as $tag => $sentiments ) {
				if ( $sentiments['total'] < 3 ) continue;
				$neg_pct = round( ( ( $sentiments['negative'] + $sentiments['frustrated'] ) / $sentiments['total'] ) * 100 );
				if ( $neg_pct >= 40 ) {
					$tag_label = ucwords( str_replace( '_', ' ', $tag ) );
					$insights[] = array(
						'type'       => 'danger',
						'icon'       => '🚨',
						'text'       => sprintf( /* translators: 1: number, 2: text */ __( '%1$d%% of "%2$s" conversations have negative/frustrated sentiment — needs attention', 'neoadaptive-ai-support' ), $neg_pct, $tag_label ),
						'delta'      => $neg_pct,
						'filter_url' => add_query_arg( array( 'tag' => $tag ), $conv_url ),
					);
				}
			}
		}

		// Insight: High escalation rate.
		$esc_period   = $result['escalations_period'];
		$total_period = 0;
		if ( ! empty( $result['daily_trend'] ) ) {
			foreach ( $result['daily_trend'] as $day => $data ) {
				$total_period += $data['conversations'];
			}
		}
		if ( $total_period >= 5 && $esc_period > 0 ) {
			$esc_rate = round( ( $esc_period / $total_period ) * 100, 1 );
			if ( $esc_rate >= 20 ) {
				$insights[] = array(
					'type'       => 'warning',
					'icon'       => '🔴',
					'text'       => sprintf( /* translators: %f: number */ __( 'Escalation rate is %.1f%% — consider updating knowledge base or adjusting bot responses', 'neoadaptive-ai-support' ), $esc_rate ),
					'delta'      => $esc_rate,
					'filter_url' => add_query_arg( array( 'escalated' => '1' ), $conv_url ),
				);
			}
		}

		// Insight: Great resolution. No filter_url — this is a celebratory
		// status, no specific subset of conversations to drill into.
		if ( $result['resolution_rate'] >= 85 && $result['total_closed'] >= 5 ) {
			$insights[] = array(
				'type'  => 'success',
				'icon'  => '🎯',
				'text'  => sprintf( /* translators: %f: number */ __( 'AI resolution rate is %.1f%% — excellent performance!', 'neoadaptive-ai-support' ), $result['resolution_rate'] ),
				'delta' => 0,
			);
		}

		// Sort: dangers/warnings first, then info, then success.
		$type_order = array( 'danger' => 0, 'warning' => 1, 'info' => 2, 'success' => 3 );
		usort( $insights, function( $a, $b ) use ( $type_order ) {
			return ( $type_order[ $a['type'] ] ?? 9 ) - ( $type_order[ $b['type'] ] ?? 9 );
		});

		$result['conversation_insights']['insights'] = array_slice( $insights, 0, 8 );

		// Hourly chat heatmap — hour × date columns (period-aware).
		//   v2.6.56: previously aggregated by WEEKDAY (always 7 cols
		//   Mon-Sun regardless of period). Now mirrors the analytics-tab
		//   pattern: 7d=7 day-cols, 30d=30 day-cols, all=oldest event →
		//   today (capped at 90 days). Frontend renders identical
		//   markup across the dashboard and analytics tabs.
		$today = current_time( 'Y-m-d' );
		if ( '7d' === $period ) {
			$num_days = 7;
		} elseif ( '30d' === $period ) {
			$num_days = 30;
		} else {
			// All-time: span from oldest event to today, capped at 90.
			$oldest = $wpdb->get_var(
				"SELECT MIN(DATE(started_at)) FROM {$table} WHERE 1=1 AND ( archived = 0 OR archived IS NULL ) AND session_id NOT LIKE 'internal\\_%'"
			);
			if ( ! $oldest ) {
				$num_days = 30;
			} else {
				$span = max( 1, (int) ( ( strtotime( $today ) - strtotime( $oldest ) ) / 86400 ) + 1 );
				$num_days = min( 90, $span );
			}
		}

		$heatmap_start = gmdate( 'Y-m-d', strtotime( "{$today} -" . ( $num_days - 1 ) . " days" ) );

		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- the LIKE pattern is a fixed literal.
		$heatmap_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT HOUR(started_at) AS hour,
				        DATE(started_at) AS day_date,
				        COUNT(*) AS count
				 FROM {$table}
				 WHERE DATE(started_at) >= %s AND ( archived = 0 OR archived IS NULL )
				   AND session_id NOT LIKE 'internal\\_%%'
				 GROUP BY HOUR(started_at), DATE(started_at)
				 ORDER BY day_date ASC, hour ASC",
				$heatmap_start
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery

		$heatmap_dates = array();
		for ( $i = $num_days - 1; $i >= 0; $i-- ) {
			$heatmap_dates[] = gmdate( 'Y-m-d', strtotime( "{$today} -{$i} days" ) );
		}

		$result['hourly_heatmap'] = array();
		if ( is_array( $heatmap_rows ) ) {
			foreach ( $heatmap_rows as $row ) {
				$col_index = array_search( $row['day_date'], $heatmap_dates, true );
				if ( false !== $col_index ) {
					$result['hourly_heatmap'][] = array(
						'hour'  => (int) $row['hour'],
						'day'   => $col_index,
						'count' => (int) $row['count'],
					);
				}
			}
		}

		$result['heatmap_col_labels'] = array();
		foreach ( $heatmap_dates as $d ) {
			$ts = strtotime( $d );
			$result['heatmap_col_labels'][] = array(
				'short' => gmdate( 'j', $ts ),
				'month' => gmdate( 'M', $ts ),
				'full'  => gmdate( 'j M Y', $ts ),
				'date'  => $d,
			);
		}

		// Revenue impact stats (WooCommerce attribution) — period-scoped.
		$result['revenue_stats'] = array();
		if ( ECOMAI()->woocommerce && method_exists( ECOMAI()->woocommerce, 'get_revenue_stats' ) ) {
			try {
				$result['revenue_stats'] = ECOMAI()->woocommerce->get_revenue_stats( $period );
			} catch ( \Exception $e ) {
				ecomai_log( '[ECOMAI] Revenue stats error: ' . $e->getMessage() );
			}
		}

		// Chat inquiry heatmap (period-filtered, same date window on first_message_at).
		$heatmap_table = esc_sql( $wpdb->prefix . 'ecomai_chat_page_views' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $heatmap_table ) ) === $heatmap_table ) {
			$heatmap_rows = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT page_url, page_title, page_type, product_id,
					        COUNT( DISTINCT session_id ) AS inquiry_count,
					        SUM( message_count ) AS total_messages
					 FROM {$heatmap_table}
					 WHERE page_url != '' AND ( %d = 0 OR first_message_at >= %s ) AND ( %d = 0 OR first_message_at < %s )
					 GROUP BY page_url, page_title, page_type, product_id
					 ORDER BY inquiry_count DESC, total_messages DESC
					 LIMIT 10",
					$date_args
				),
				ARRAY_A
			);
			if ( is_array( $heatmap_rows ) ) {
				$result['page_heatmap'] = $heatmap_rows;
			}
		}

		// --- KPI Deltas (current period vs previous equivalent period) + Sparklines ---
		$today_str = current_time( 'Y-m-d' );

		// Determine current and previous period windows.
		// 7d     → current = last 7 days (incl. today), previous = prior 7 days
		// 30d    → current = last 30 days, previous = prior 30 days
		// all    → current = last 30 days, previous = prior 30 days (fallback for "All Time")
		$period_days       = ( '30d' === $period ) ? 30 : ( 'all' === $period ? 30 : 7 );
		$period_label_key  = ( '30d' === $period ) ? '30d' : ( 'all' === $period ? 'all' : '7d' );
		$curr_start        = gmdate( 'Y-m-d', strtotime( $today_str . ' -' . ( $period_days - 1 ) . ' days' ) );
		$curr_end_excl     = gmdate( 'Y-m-d', strtotime( $today_str . ' +1 day' ) );
		$prev_start        = gmdate( 'Y-m-d', strtotime( $curr_start . ' -' . $period_days . ' days' ) );
		$prev_end_excl     = $curr_start;

		// Sessions: current vs previous period.
		$sessions_curr = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE started_at >= %s AND started_at < %s AND ( archived = 0 OR archived IS NULL ) AND session_id NOT LIKE 'internal\\_%%'", $curr_start . ' 00:00:00', $curr_end_excl . ' 00:00:00' ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- the LIKE pattern is a fixed literal.
		$sessions_prev = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE started_at >= %s AND started_at < %s AND ( archived = 0 OR archived IS NULL ) AND session_id NOT LIKE 'internal\\_%%'", $prev_start . ' 00:00:00', $prev_end_excl . ' 00:00:00' ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- the LIKE pattern is a fixed literal.

		// Messages: current vs previous period.
		$messages_curr = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(message_count),0) FROM $table WHERE started_at >= %s AND started_at < %s AND ( archived = 0 OR archived IS NULL ) AND session_id NOT LIKE 'internal\\_%%'", $curr_start . ' 00:00:00', $curr_end_excl . ' 00:00:00' ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- the LIKE pattern is a fixed literal.
		$messages_prev = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(message_count),0) FROM $table WHERE started_at >= %s AND started_at < %s AND ( archived = 0 OR archived IS NULL ) AND session_id NOT LIKE 'internal\\_%%'", $prev_start . ' 00:00:00', $prev_end_excl . ' 00:00:00' ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- the LIKE pattern is a fixed literal.

		// Escalations: current vs previous period.
		$esc_curr = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE started_at >= %s AND started_at < %s AND escalated = 1 AND ( archived = 0 OR archived IS NULL )", $curr_start . ' 00:00:00', $curr_end_excl . ' 00:00:00' ) );
		$esc_prev = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE started_at >= %s AND started_at < %s AND escalated = 1 AND ( archived = 0 OR archived IS NULL )", $prev_start . ' 00:00:00', $prev_end_excl . ' 00:00:00' ) );

		// Satisfaction: avg rating for current vs previous period.
		$sat_curr = (float) $wpdb->get_var( $wpdb->prepare( "SELECT AVG(satisfaction_rating) FROM $table WHERE satisfaction_rating > 0 AND satisfaction_feedback_date >= %s AND satisfaction_feedback_date < %s AND ( archived = 0 OR archived IS NULL )", $curr_start . ' 00:00:00', $curr_end_excl . ' 00:00:00' ) );
		$sat_prev = (float) $wpdb->get_var( $wpdb->prepare( "SELECT AVG(satisfaction_rating) FROM $table WHERE satisfaction_rating > 0 AND satisfaction_feedback_date >= %s AND satisfaction_feedback_date < %s AND ( archived = 0 OR archived IS NULL )", $prev_start . ' 00:00:00', $prev_end_excl . ' 00:00:00' ) );

		// Resolution rate: current vs previous period.
		$closed_curr       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE status = 'closed' AND updated_at >= %s AND updated_at < %s AND ( archived = 0 OR archived IS NULL )", $curr_start . ' 00:00:00', $curr_end_excl . ' 00:00:00' ) );
		$closed_noesc_curr = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE status = 'closed' AND escalated = 0 AND updated_at >= %s AND updated_at < %s AND ( archived = 0 OR archived IS NULL )", $curr_start . ' 00:00:00', $curr_end_excl . ' 00:00:00' ) );
		$closed_prev       = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE status = 'closed' AND updated_at >= %s AND updated_at < %s AND ( archived = 0 OR archived IS NULL )", $prev_start . ' 00:00:00', $prev_end_excl . ' 00:00:00' ) );
		$closed_noesc_prev = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE status = 'closed' AND escalated = 0 AND updated_at >= %s AND updated_at < %s AND ( archived = 0 OR archived IS NULL )", $prev_start . ' 00:00:00', $prev_end_excl . ' 00:00:00' ) );
		$res_curr = $closed_curr > 0 ? round( ( $closed_noesc_curr / $closed_curr ) * 100, 1 ) : 0;
		$res_prev = $closed_prev > 0 ? round( ( $closed_noesc_prev / $closed_prev ) * 100, 1 ) : 0;

		// Helper: compute delta percentage.
		$delta_pct = function( $now, $prev ) {
			$now  = (float) $now;
			$prev = (float) $prev;
			if ( $prev <= 0 ) {
				return $now > 0 ? 100 : 0;
			}
			return round( ( ( $now - $prev ) / $prev ) * 100, 1 );
		};

		// Keep the `today`/`yesterday` keys for backward compatibility with the JS renderer —
		// but they now represent current period vs previous equivalent period.
		$result['kpi_deltas'] = array(
			'sessions'     => array( 'today' => $sessions_curr, 'yesterday' => $sessions_prev, 'delta_pct' => $delta_pct( $sessions_curr, $sessions_prev ) ),
			'messages'     => array( 'today' => $messages_curr, 'yesterday' => $messages_prev, 'delta_pct' => $delta_pct( $messages_curr, $messages_prev ) ),
			'escalations'  => array( 'today' => $esc_curr,      'yesterday' => $esc_prev,      'delta_pct' => $delta_pct( $esc_curr, $esc_prev ) ),
			'satisfaction' => array( 'today' => round( $sat_curr, 1 ), 'yesterday' => round( $sat_prev, 1 ), 'delta_pct' => $delta_pct( $sat_curr, $sat_prev ) ),
			'resolution'   => array( 'today' => $res_curr,      'yesterday' => $res_prev,      'delta_pct' => $delta_pct( $res_curr, $res_prev ) ),
			// Metadata so the renderer can display the correct comparison label.
			'_meta'        => array(
				'period'        => $period_label_key,
				'period_days'   => $period_days,
				'compare_label' => ( 'all' === $period )
					? __( 'vs previous 30 days', 'neoadaptive-ai-support' )
					: sprintf( /* translators: %d: number */ __( 'vs previous %d days', 'neoadaptive-ai-support' ), $period_days ),
			),
		);

		// Legacy today-only counts — kept for the anomaly detection block below (escalation spike,
		// traffic spike, low satisfaction today). Those anomalies still compare today against the
		// 7-day rolling average regardless of the selected period.
		$sessions_today = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE DATE(started_at) = %s AND ( archived = 0 OR archived IS NULL ) AND session_id NOT LIKE 'internal\\_%%'", $today_str ) ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- the LIKE pattern is a fixed literal.
		$esc_today_cnt  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE DATE(started_at) = %s AND escalated = 1 AND ( archived = 0 OR archived IS NULL )", $today_str ) );
		$sat_today      = (float) $wpdb->get_var( $wpdb->prepare( "SELECT AVG(satisfaction_rating) FROM $table WHERE satisfaction_rating > 0 AND DATE(satisfaction_feedback_date) = %s AND ( archived = 0 OR archived IS NULL )", $today_str ) );

		// Sparklines — last 7 days for each metric.
		$spark_days = 7;
		$spark_cutoff = gmdate( 'Y-m-d', strtotime( $today_str . ' -' . ( $spark_days - 1 ) . ' days' ) );
		$spark_sessions = array_fill( 0, $spark_days, 0 );
		$spark_messages = array_fill( 0, $spark_days, 0 );
		$spark_escs     = array_fill( 0, $spark_days, 0 );
		$date_to_idx    = array();
		for ( $i = 0; $i < $spark_days; $i++ ) {
			$date_to_idx[ gmdate( 'Y-m-d', strtotime( $today_str . ' -' . ( $spark_days - 1 - $i ) . ' days' ) ) ] = $i;
		}
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery -- the LIKE pattern is a fixed literal.
		$spark_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(started_at) AS day, COUNT(*) AS conv_cnt, COALESCE(SUM(message_count),0) AS msg_cnt, COALESCE(SUM(escalated),0) AS esc_cnt
				 FROM $table
				 WHERE DATE(started_at) >= %s AND ( archived = 0 OR archived IS NULL ) AND session_id NOT LIKE 'internal\\_%%'
				 GROUP BY DATE(started_at)",
				$spark_cutoff
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQLPlaceholders.LikeWildcardsInQuery
		if ( is_array( $spark_rows ) ) {
			foreach ( $spark_rows as $row ) {
				if ( isset( $date_to_idx[ $row['day'] ] ) ) {
					$idx = $date_to_idx[ $row['day'] ];
					$spark_sessions[ $idx ] = (int) $row['conv_cnt'];
					$spark_messages[ $idx ] = (int) $row['msg_cnt'];
					$spark_escs[ $idx ]     = (int) $row['esc_cnt'];
				}
			}
		}

		// Sparkline for satisfaction — daily avg rating.
		$spark_sat = array_fill( 0, $spark_days, 0 );
		$sat_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(satisfaction_feedback_date) AS day, AVG(satisfaction_rating) AS avg_r
				 FROM $table
				 WHERE satisfaction_rating > 0 AND DATE(satisfaction_feedback_date) >= %s AND ( archived = 0 OR archived IS NULL )
				 GROUP BY DATE(satisfaction_feedback_date)",
				$spark_cutoff
			),
			ARRAY_A
		);
		if ( is_array( $sat_rows ) ) {
			foreach ( $sat_rows as $row ) {
				if ( isset( $date_to_idx[ $row['day'] ] ) ) {
					$spark_sat[ $date_to_idx[ $row['day'] ] ] = round( (float) $row['avg_r'], 1 );
				}
			}
		}

		// Sparkline for resolution rate — daily.
		$spark_res = array_fill( 0, $spark_days, 0 );
		$res_rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT DATE(updated_at) AS day,
				        SUM( CASE WHEN status='closed' THEN 1 ELSE 0 END ) AS tot,
				        SUM( CASE WHEN status='closed' AND escalated=0 THEN 1 ELSE 0 END ) AS noesc
				 FROM $table
				 WHERE DATE(updated_at) >= %s AND ( archived = 0 OR archived IS NULL )
				 GROUP BY DATE(updated_at)",
				$spark_cutoff
			),
			ARRAY_A
		);
		if ( is_array( $res_rows ) ) {
			foreach ( $res_rows as $row ) {
				if ( isset( $date_to_idx[ $row['day'] ] ) ) {
					$tot = (int) $row['tot'];
					$ne  = (int) $row['noesc'];
					$spark_res[ $date_to_idx[ $row['day'] ] ] = $tot > 0 ? round( ( $ne / $tot ) * 100 ) : 0;
				}
			}
		}

		// Sparkline for active_now — can't be truly historic, so use sessions trend as proxy.
		$result['kpi_sparklines'] = array(
			'sessions'     => $spark_sessions,
			'messages'     => $spark_messages,
			'escalations'  => $spark_escs,
			'satisfaction' => $spark_sat,
			'resolution'   => $spark_res,
			'active_now'   => $spark_sessions, // same as sessions — no historic "active now" data
		);

		// --- Anomaly Detection ---
		$anomalies = array();
		// Compute 7-day avg (excluding today) for comparison.
		$avg_excl_today = function( $arr ) {
			$sum = 0; $n = 0;
			for ( $i = 0; $i < count( $arr ) - 1; $i++ ) {
				$sum += (float) $arr[ $i ];
				$n++;
			}
			return $n > 0 ? $sum / $n : 0;
		};

		// Escalation spike: today > 2x 7-day average AND > 3 absolute.
		$esc_avg = $avg_excl_today( $spark_escs );
		if ( $esc_today_cnt >= 3 && $esc_avg > 0 && $esc_today_cnt > $esc_avg * 2 ) {
			$anomalies[] = array(
				'type'     => 'danger',
				'icon'     => '🚨',
				'title'    => __( 'Escalation spike', 'neoadaptive-ai-support' ),
				'text'     => sprintf( /* translators: 1: number, 2: number, 3: text */ __( '%1$d escalations today — %2$d%% above the 7-day average of %3$s.', 'neoadaptive-ai-support' ), $esc_today_cnt, round( ( ( $esc_today_cnt - $esc_avg ) / max( 1, $esc_avg ) ) * 100 ), number_format( $esc_avg, 1 ) ),
				'href'     => admin_url( 'admin.php?page=ecomai-conversations&escalated=1' ),
				'cta'      => __( 'Review escalations', 'neoadaptive-ai-support' ),
			);
		}

		// Traffic spike: today sessions > 1.5x average AND > 5 absolute.
		$sess_avg = $avg_excl_today( $spark_sessions );
		if ( $sessions_today >= 5 && $sess_avg > 0 && $sessions_today > $sess_avg * 1.5 ) {
			$anomalies[] = array(
				'type'  => 'info',
				'icon'  => '📈',
				'title' => __( 'Traffic spike', 'neoadaptive-ai-support' ),
				'text'  => sprintf( /* translators: 1: number, 2: number, 3: text */ __( '%1$d conversations today — %2$d%% above the 7-day average of %3$s.', 'neoadaptive-ai-support' ), $sessions_today, round( ( ( $sessions_today - $sess_avg ) / max( 1, $sess_avg ) ) * 100 ), number_format( $sess_avg, 1 ) ),
				'href'  => admin_url( 'admin.php?page=ecomai-conversations' ),
				'cta'   => __( 'View conversations', 'neoadaptive-ai-support' ),
			);
		}

		// Sentiment degradation: frustrated count in period > negative + positive combined and ≥ 3.
		$sent = $result['sentiment_distribution'];
		if ( ( $sent['frustrated'] ?? 0 ) >= 3 && ( $sent['frustrated'] ?? 0 ) > ( ( $sent['positive'] ?? 0 ) + ( $sent['neutral'] ?? 0 ) ) / 2 ) {
			$anomalies[] = array(
				'type'  => 'warning',
				'icon'  => '⚠️',
				'title' => __( 'Customer frustration detected', 'neoadaptive-ai-support' ),
				'text'  => sprintf( /* translators: %d: number */ __( '%d frustrated conversations in the selected period. Review sentiment breakdown and top topics.', 'neoadaptive-ai-support' ), (int) $sent['frustrated'] ),
				'href'  => admin_url( 'admin.php?page=ecomai-conversations' ),
				'cta'   => __( 'Review conversations', 'neoadaptive-ai-support' ),
			);
		}

		// Low satisfaction: avg today < 3 with at least 3 ratings.
		$today_ratings = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $table WHERE satisfaction_rating > 0 AND DATE(satisfaction_feedback_date) = %s AND ( archived = 0 OR archived IS NULL )", $today_str ) );
		if ( $sat_today > 0 && $sat_today < 3 && $today_ratings >= 3 ) {
			$anomalies[] = array(
				'type'  => 'danger',
				'icon'  => '⭐',
				'title' => __( 'Satisfaction drop', 'neoadaptive-ai-support' ),
				'text'  => sprintf( /* translators: 1: text, 2: number */ __( 'Average rating today is %1$s/5 across %2$d ratings. Investigate recent low-rated conversations.', 'neoadaptive-ai-support' ), number_format( $sat_today, 1 ), $today_ratings ),
				'href'  => admin_url( 'admin.php?page=ecomai-conversations' ),
				'cta'   => __( 'View ratings', 'neoadaptive-ai-support' ),
			);
		}

		$result['anomalies'] = $anomalies;

		// --- Actionable counts (things the admin should act on) ---
		$actionables = array();

		// Waiting for an agent = in the escalated state now (the same rule as the Dashboard's live
		// sentence). The escalated flag alone stays set after a hand-back to the assistant.
		$open_escalations = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table WHERE status = 'escalated' AND ( archived = 0 OR archived IS NULL )" );
		if ( $open_escalations > 0 ) {
			$actionables[] = array(
				'key'      => 'open_escalations',
				'icon'     => '🚨',
				'count'    => $open_escalations,
				'label'    => _n( 'escalation waiting for an agent', 'escalations waiting for an agent', $open_escalations, 'neoadaptive-ai-support' ),
				'href'     => admin_url( 'admin.php?page=ecomai-conversations&escalated=1' ),
				'cta'      => __( 'Take over next', 'neoadaptive-ai-support' ),
				'severity' => 'danger',
			);
		}

		// Low ratings (1-2 stars) in period with no response.
		$low_ratings = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE satisfaction_rating > 0 AND satisfaction_rating <= 2 AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );
		if ( $low_ratings > 0 ) {
			$actionables[] = array(
				'key'      => 'low_ratings',
				'icon'     => '⭐',
				'count'    => $low_ratings,
				'label'    => _n( 'low rating to review', 'low ratings to review', $low_ratings, 'neoadaptive-ai-support' ),
				'href'     => admin_url( 'admin.php?page=ecomai-conversations&rating=low' ),
				'cta'      => __( 'Review ratings', 'neoadaptive-ai-support' ),
				'severity' => 'warning',
			);
		}

		// Frustrated conversations.
		$frustrated_active = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE sentiment = 'frustrated' AND status NOT IN ('closed', 'blocked') AND ( archived = 0 OR archived IS NULL ) AND ( %d = 0 OR started_at >= %s ) AND ( %d = 0 OR started_at < %s )", $date_args ) );
		if ( $frustrated_active > 0 ) {
			$actionables[] = array(
				'key'      => 'frustrated',
				'icon'     => '😡',
				'count'    => $frustrated_active,
				'label'    => _n( 'frustrated customer in chat', 'frustrated customers in chat', $frustrated_active, 'neoadaptive-ai-support' ),
				'href'     => admin_url( 'admin.php?page=ecomai-conversations&sentiment=frustrated' ),
				'cta'      => __( 'Open chats', 'neoadaptive-ai-support' ),
				'severity' => 'warning',
			);
		}

		// Active right now (currently chatting).
		if ( $result['active_now'] > 0 ) {
			$actionables[] = array(
				'key'      => 'active_now',
				'icon'     => '💬',
				'count'    => $result['active_now'],
				'label'    => _n( 'active conversation right now', 'active conversations right now', $result['active_now'], 'neoadaptive-ai-support' ),
				'href'     => admin_url( 'admin.php?page=ecomai-conversations&status=active' ),
				'cta'      => __( 'View live', 'neoadaptive-ai-support' ),
				'severity' => 'info',
			);
		}

		// Pending escalation queue (awaiting agent availability).
		$queue_table = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_table ) ) === $queue_table ) {
			$pending_queue = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $queue_table WHERE status = 'pending'" );
			if ( $pending_queue > 0 ) {
				$actionables[] = array(
					'key'      => 'pending_queue',
					'icon'     => '⏳',
					'count'    => $pending_queue,
					'label'    => _n( 'escalation queued (no agent available)', 'escalations queued (no agent available)', $pending_queue, 'neoadaptive-ai-support' ),
					'href'     => (string) apply_filters( 'ecomai_escalation_queue_url', admin_url( 'admin.php?page=ecomai-conversations&status=escalated' ) ),
					'cta'      => __( 'Open chats', 'neoadaptive-ai-support' ),
					'severity' => 'danger',
				);
			}
		}

		/**
		 * Things the Dashboard asks the admin to handle ("Needs you"). More can be added.
		 *
		 * @param array $actionables Items: key, icon, count, label, href, cta, severity.
		 */
		$actionables = (array) apply_filters( 'ecomai_dashboard_actionables', $actionables );

		$result['actionables'] = $actionables;

		/**
		 * Further Dashboard figures.
		 *
		 * @param array $result Figures.
		 * @param array $ctx    period, cutoff (Y-m-d or null), end_cutoff, table, not_archived (SQL).
		 */
		$result = (array) apply_filters(
			'ecomai_dashboard_extended_stats',
			$result,
			array(
				'period'       => $period,
				'cutoff'       => $cutoff,
				'end_cutoff'   => $end_cutoff,
				'table'        => $table,
				'not_archived' => 'AND ( archived = 0 OR archived IS NULL )',
			)
		);

		return $result;
	}

	/**
	 * The list arguments of the Conversations screen, read from a request
	 * (the page address, or the same fields posted by the screen's script).
	 * One reading for the screen's refresh and its CSV export, so both show
	 * the list the filters describe.
	 *
	 * @param array $src Unslashed request fields.
	 * @return array Arguments for get_all(), without page, per_page and agent_user_id.
	 */
	public static function list_args_from_request( array $src ) {
		$args = array();
		foreach ( array( 'search', 'status', 'escalated', 'date_from', 'date_to', 'rating', 'archived', 'tag', 'sentiment', 'has_orders', 'handler' ) as $key ) {
			$args[ $key ] = isset( $src[ $key ] ) && is_scalar( $src[ $key ] ) ? sanitize_text_field( (string) $src[ $key ] ) : '';
		}
		$sort = self::clean_sort( isset( $src['sort'] ) && is_scalar( $src['sort'] ) ? (string) $src['sort'] : '' );
		if ( '' !== $sort ) {
			// Sorting by rating lists rated conversations only.
			if ( '' === $args['rating'] ) {
				$args['rating'] = 'rated';
			}
			$args['orderby'] = 'satisfaction_rating';
			$args['order']   = 'rating_low' === $sort ? 'ASC' : 'DESC';
		}
		return $args;
	}

	/**
	 * The "Sort by" choice of the Conversations screen: '' (latest activity),
	 * 'rating_low' or 'rating_high'.
	 *
	 * @param string $sort Requested value.
	 * @return string
	 */
	public static function clean_sort( $sort ) {
		$sort = sanitize_key( $sort );
		return in_array( $sort, array( 'rating_low', 'rating_high' ), true ) ? $sort : '';
	}

	/**
	 * Exports conversations as CSV content.
	 *
	 * @param array $args Filter arguments (same as get_all).
	 * @return string CSV content.
	 */
	public function export_csv( $args = array() ) {
		$args['per_page'] = 1000;
		$args['page']     = 1;
		$result           = $this->get_all( $args );

		ob_start();
		$out = fopen( 'php://output', 'w' );

		fputcsv( $out, array( 'ID', 'Session ID', 'User Name', 'User Email', 'User Phone', 'Messages', 'Status', 'Escalated', 'Satisfaction Rating', 'Started At', 'Updated At' ) );

		foreach ( $result['items'] as $item ) {
			$rating = ( $item['satisfaction_rating'] ?? 0 ) > 0 ? $item['satisfaction_rating'] . '/5' : 'N/A';
			fputcsv( $out, ecomai_csv_safe_row( array(
				$item['id'],
				$item['session_id'],
				$item['user_name'] ?? '',
				$item['user_email'],
				$item['user_phone'] ?? '',
				$item['message_count'],
				$item['status'],
				$item['escalated'] ? 'Yes' : 'No',
				$rating,
				$item['started_at'],
				$item['updated_at'],
			) ) );
		}

		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- php://output stream, not a file on disk.
		return ob_get_clean();
	}

	/**
	 * Archive a conversation.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @return bool True on success.
	 */
	public function archive( $conversation_id ) {
		global $wpdb;

		$result = $wpdb->update(
			$wpdb->prefix . self::TABLE,
			array( 'archived' => 1 ),
			array( 'id' => absint( $conversation_id ) ),
			array( '%d' ),
			array( '%d' )
		);

		return (bool) $result;
	}

	/**
	 * Unarchive a conversation.
	 *
	 * @param int $conversation_id Conversation ID.
	 * @return bool True on success.
	 */
	public function unarchive( $conversation_id ) {
		global $wpdb;

		$result = $wpdb->update(
			$wpdb->prefix . self::TABLE,
			array( 'archived' => 0 ),
			array( 'id' => absint( $conversation_id ) ),
			array( '%d' ),
			array( '%d' )
		);

		return (bool) $result;
	}

	/**
	 * Block a user from using the chat
	 *
	 * @param int    $conversation_id Conversation ID
	 * @param string $reason          Reason for blocking (e.g., 'abuse', 'spam', 'fraud')
	 * @param int    $blocked_by      User ID of admin who blocked
	 * @return bool True if blocked successfully
	 */
	public function block_user( $conversation_id, $reason = '', $blocked_by = 0 ) {
		global $wpdb;

		$conversations_table = $wpdb->prefix . self::TABLE;
		$conversation        = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$conversations_table} WHERE id = %d",
			$conversation_id
		) );

		if ( ! $conversation ) {
			ecomai_log( '[ECOMAI] Cannot block user: conversation not found' );
			return false;
		}

		// Update conversation status to blocked.
		// - sanitize_textarea_field preserves newlines so long multi-line explanations survive.
		// - blocked_at stored as GMT (UTC) for reliable timezone conversion on display;
		//   rendering layer converts to site timezone via wp_date().
		$result = $wpdb->update(
			$wpdb->prefix . self::TABLE,
			array(
				'status'         => 'blocked',
				'blocked_reason' => sanitize_textarea_field( $reason ),
				'blocked_by'     => absint( $blocked_by ),
				'blocked_at'     => current_time( 'mysql', true ),
			),
			array( 'id' => $conversation_id ),
			array( '%s', '%s', '%d', '%s' ),
			array( '%d' )
		);

		if ( ! $result ) {
			ecomai_log( '[ECOMAI] Failed to block user for conversation ' . $conversation_id );
			return false;
		}

		// Add system message to conversation to notify user they're blocked
		$messages = $this->get_history( $conversation->session_id );
		$system_message = array(
			'role'    => 'assistant',
			// In the customer's language, not in the language of the agent who blocked them.
			'content' => '🚫 ' . ECOMAI_Core::in_conversation_language(
				$conversation,
				function () {
					return __( 'Your conversation has been closed and you have been blocked from accessing this chat.', 'neoadaptive-ai-support' );
				}
			),
		);
		$messages[] = $system_message;

		// Update conversation with the new message
		$wpdb->update(
			$wpdb->prefix . self::TABLE,
			array( 'messages' => wp_json_encode( $messages ) ),
			array( 'id' => $conversation_id ),
			array( '%s' ),
			array( '%d' )
		);

		// Add to blocked users table (GMT timestamp + full-newline reason).
		$blocked_user_inserted = $wpdb->insert(
			$wpdb->prefix . 'ecomai_blocked_users',
			array(
				'conversation_id' => $conversation_id,
				'email'           => $conversation->user_email,
				'reason'          => sanitize_textarea_field( $reason ),
				'blocked_by'      => absint( $blocked_by ),
				'blocked_at'      => current_time( 'mysql', true ),
			),
			array( '%d', '%s', '%s', '%d', '%s' )
		);
		if ( false === $blocked_user_inserted ) {
			ecomai_log( '[ECOMAI] Failed to add blocked user audit row for conversation ' . $conversation_id . ': ' . $wpdb->last_error );
		}

		ecomai_log( '[ECOMAI] User blocked for conversation ' . $conversation_id . ' - Reason: ' . $reason );
		return true;
	}

	/**
	 * Auto-tag a conversation based on message content keyword matching.
	 *
	 * Scans all messages in the conversation against predefined bilingual
	 * (English + French) keyword rules. A tag is assigned when at least
	 * 2 keyword matches are found to reduce false positives.
	 *
	 * @param string $session_id Session identifier.
	 * @return array Array of matched tag names.
	 */
	/**
	 * Canonical list of tag slugs that auto_tag() manages. Any tag NOT in this
	 * list is a tag set by hand (or through set_tags()) and is kept across auto_tag runs.
	 *
	 * Keep this list in sync with the $tag_rules keys below.
	 */
	private $auto_tag_slugs = array(
		'billing', 'shipping', 'product_qa', 'returns',
		'technical', 'order_status', 'after_sale', 'general',
	);

	public function auto_tag( $session_id ) {
		$messages = $this->get_history( $session_id );

		if ( empty( $messages ) ) {
			return array();
		}

		// Concatenate all message content into a single lowercase text block.
		$text = '';
		foreach ( $messages as $msg ) {
			if ( is_array( $msg ) && isset( $msg['content'] ) ) {
				$text .= ' ' . strtolower( $msg['content'] );
			}
		}

		$tag_rules = array(
			'billing' => array(
				'en' => array( 'invoice', 'payment', 'refund', 'charge', 'credit card', 'receipt', 'billing', 'price', 'cost', 'expensive', 'cheap', 'pay', 'money' ),
				'fr' => array( 'facture', 'paiement', 'remboursement', 'facturation', 'prix', 'coût', 'cher', 'payer', 'argent', 'carte bancaire', 'reçu' ),
			),
			'shipping' => array(
				'en' => array( 'shipping', 'delivery', 'tracking', 'shipped', 'dispatch', 'carrier', 'postal', 'package', 'parcel', 'arrived', 'transit', 'estimated delivery', 'express' ),
				'fr' => array( 'livraison', 'expédition', 'suivi', 'colis', 'transporteur', 'postal', 'envoi', 'délai', 'chronopost', 'colissimo', 'la poste' ),
			),
			'product_qa' => array(
				'en' => array( 'product', 'feature', 'specification', 'compatible', 'size', 'color', 'weight', 'material', 'compare', 'difference', 'recommend', 'best', 'which one', 'how does it work', 'what is' ),
				'fr' => array( 'produit', 'caractéristique', 'compatible', 'taille', 'couleur', 'poids', 'matériau', 'comparer', 'différence', 'recommand', 'lequel', 'comment ça marche', 'qu\'est-ce que' ),
			),
			'returns' => array(
				'en' => array( 'return', 'exchange', 'warranty', 'broken', 'defective', 'damaged', 'wrong item', 'send back', 'return policy', 'guarantee' ),
				'fr' => array( 'retour', 'échange', 'garantie', 'cassé', 'défectueux', 'endommagé', 'mauvais article', 'renvoyer', 'politique de retour' ),
			),
			'technical' => array(
				'en' => array( 'error', 'bug', 'not working', 'broken', 'crash', 'issue', 'problem', 'help', 'troubleshoot', 'fix', 'install', 'setup', 'configure', 'update', 'login', 'password', 'account' ),
				'fr' => array( 'erreur', 'bug', 'ne fonctionne pas', 'panne', 'problème', 'aide', 'dépannage', 'réparer', 'installer', 'configurer', 'mise à jour', 'connexion', 'mot de passe', 'compte' ),
			),
			'order_status' => array(
				'en' => array( 'order', 'order number', 'order status', 'where is my order', 'order #', 'my order', 'placed an order', 'order confirmation' ),
				'fr' => array( 'commande', 'numéro de commande', 'statut de commande', 'où est ma commande', 'ma commande', 'confirmation de commande' ),
			),
			'after_sale' => array(
				'en' => array( 'after sale', 'after-sale', 'aftersale', 'after sales', 'post-purchase', 'post purchase', 'warranty claim', 'repair', 'maintenance', 'service request', 'support ticket', 'follow up', 'follow-up', 'customer service' ),
				'fr' => array( 'sav', 'service après-vente', 'service après vente', 'après-vente', 'après vente', 'réclamation', 'réparation', 'entretien', 'demande de service', 'suivi après achat', 'prise en charge', 'intervention' ),
			),
		);

		$matched_tags = array();

		foreach ( $tag_rules as $tag => $languages ) {
			$match_count = 0;
			$all_keywords = array_merge( $languages['en'], $languages['fr'] );

			foreach ( $all_keywords as $keyword ) {
				if ( false !== strpos( $text, strtolower( $keyword ) ) ) {
					$match_count++;
				}
			}

			// Require at least 2 keyword matches to assign a tag (reduces false positives).
			if ( $match_count >= 2 ) {
				$matched_tags[] = $tag;
			}
		}

		// If no specific tags matched, assign 'general'.
		if ( empty( $matched_tags ) ) {
			$matched_tags[] = 'general';
		}

		// Preserve any "manual" tags (tags the auto-tagger doesn't own)
		// BEFORE we overwrite the column, so they survive every auto_tag run.
		$existing = $this->get_tags( $session_id );
		$manual   = array_values( array_diff( $existing, $this->auto_tag_slugs ) );
		$final    = array_values( array_unique( array_merge( $matched_tags, $manual ) ) );

		$this->set_tags( $session_id, $final );

		return $final;
	}

	/**
	 * Append a single tag to a conversation without touching other tags.
	 *
	 * Entry point for tags set by hand or by code. Reads/writes the same comma-separated
	 * column format used by set_tags()/get_tags() so the tag shows up in the
	 * admin conversations table, analytics, and CSV exports.
	 *
	 * @param string $session_id Session identifier.
	 * @param string $tag        Tag slug to append (sanitized).
	 * @return bool True if the tag is now on the conversation, false on DB error.
	 */
	public function add_tag( $session_id, $tag ) {
		$tag = sanitize_text_field( (string) $tag );
		if ( $tag === '' ) {
			return false;
		}

		$current = $this->get_tags( $session_id );
		if ( in_array( $tag, $current, true ) ) {
			// Already present — nothing to do, report success.
			return true;
		}

		$current[] = $tag;
		return $this->set_tags( $session_id, $current );
	}

	/**
	 * Set tags on a conversation.
	 *
	 * @param string $session_id Session identifier.
	 * @param array  $tags_array Array of tag strings.
	 * @return bool True on success, false on failure.
	 */
	public function set_tags( $session_id, $tags_array ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		// Sanitize each tag.
		$clean_tags = array_map( 'sanitize_text_field', $tags_array );
		$clean_tags = array_filter( $clean_tags );
		$clean_tags = array_unique( $clean_tags );
		$tags_str   = implode( ',', $clean_tags );

		$result = $wpdb->update(
			$table,
			array(
				'tags'       => $tags_str,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'session_id' => $session_id ),
			array( '%s', '%s' ),
			array( '%s' )
		);

		return $result !== false;
	}

	/**
	 * Get tags for a conversation.
	 *
	 * @param string $session_id Session identifier.
	 * @return array Array of tag strings.
	 */
	public function get_tags( $session_id ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		$tags_str = $wpdb->get_var(
			$wpdb->prepare( "SELECT tags FROM {$table} WHERE session_id = %s LIMIT 1", $session_id )
		);

		if ( empty( $tags_str ) ) {
			return array();
		}

		// Self-heal: earlier versions could write tags as a JSON array
		// (e.g. '["shipping"]') instead of the canonical CSV format. If we
		// detect that shape, decode it, re-save as CSV, and return the parsed
		// array. This keeps old conversations from staying broken forever.
		$first = substr( ltrim( $tags_str ), 0, 1 );
		if ( $first === '[' || $first === '{' ) {
			$decoded = json_decode( $tags_str, true );
			if ( is_array( $decoded ) ) {
				$clean = array_values( array_filter( array_map( 'trim', array_map( 'strval', $decoded ) ) ) );
				// Rewrite in the canonical format so future reads skip this branch.
				$this->set_tags( $session_id, $clean );
				return $clean;
			}
		}

		return array_values( array_filter( array_map( 'trim', explode( ',', $tags_str ) ) ) );
	}

	/**
	 * Returns the list of all possible auto-tag names.
	 *
	 * @return array
	 */
	public static function get_available_tags() {
		return array( 'billing', 'shipping', 'product_qa', 'returns', 'technical', 'order_status', 'after_sale', 'general' );
	}

	/**
	 * Reads the conversation's mood again from the customer's messages and stores it.
	 *
	 * Called after every customer message (answered by the assistant, by a hook, or kept for a
	 * person on the team), so the mood follows the conversation. A 1, 2, 4 or 5-star rating is the
	 * customer's own verdict and wins over the words, until the customer writes again with a mood
	 * (praise or anger after the rating). See ECOMAI_Sentiment::read().
	 *
	 * @param string $session_id Session identifier.
	 * @return string One of: positive, neutral, negative, frustrated.
	 */
	public function auto_sentiment( $session_id ) {
		$row = $this->get_by_session( $session_id );
		if ( ! $row ) {
			return 'neutral';
		}
		$messages = $this->get_history( $session_id );
		$result   = ECOMAI_Sentiment::read( ECOMAI_Sentiment::customer_texts( $messages ) );
		$by_stars = ECOMAI_Sentiment::from_rating( (int) ( $row['satisfaction_rating'] ?? 0 ) );
		if ( '' !== $by_stars ) {
			// The stars decide, unless the customer wrote something that shows a mood after rating.
			$rated_at = empty( $row['satisfaction_feedback_date'] ) ? 0 : (int) get_gmt_from_date( $row['satisfaction_feedback_date'], 'U' );
			$later    = array_filter( $messages, function ( $m ) use ( $rated_at ) {
				return is_array( $m ) && (int) ( $m['timestamp'] ?? 0 ) > $rated_at;
			} );
			if ( ! $rated_at || 'neutral' === ECOMAI_Sentiment::read( ECOMAI_Sentiment::customer_texts( $later ) ) ) {
				$result = $by_stars;
			}
		}
		// Not a new activity: the conversation's "last updated" time stays as it is.
		if ( (string) ( $row['sentiment'] ?? '' ) !== $result ) {
			$this->set_sentiment( $session_id, $result, false );
		}
		return $result;
	}

	/**
	 * Set the sentiment classification on a conversation.
	 *
	 * @param string $session_id Session identifier.
	 * @param string $sentiment  One of: positive, neutral, negative, frustrated.
	 * @param bool   $touch      Also move the conversation's "last updated" time (a person's choice).
	 * @return int|false Number of rows updated, or false on error.
	 */
	public function set_sentiment( $session_id, $sentiment, $touch = true ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		$table      = $wpdb->prefix . self::TABLE;

		if ( ! in_array( $sentiment, ECOMAI_Sentiment::MOODS, true ) ) {
			$sentiment = 'neutral';
		}

		if ( ! $touch ) {
			// "updated_at = updated_at" keeps the column's ON UPDATE CURRENT_TIMESTAMP from moving it.
			return $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET sentiment = %s, updated_at = updated_at WHERE session_id = %s", $sentiment, $session_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		return $wpdb->update(
			$table,
			array(
				'sentiment'  => $sentiment,
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'session_id' => $session_id ),
			array( '%s', '%s' ),
			array( '%s' )
		);
	}

	/**
	 * The start of the customer's first message, to tell apart conversations of visitors who left no
	 * name ("Guest"). Empty when there is none.
	 *
	 * @param array|object $conv Conversation row (with messages_decoded or messages).
	 * @param int          $max  Characters.
	 * @return string Plain text.
	 */
	public static function first_customer_words( $conv, $max = 60 ) {
		$conv     = (array) $conv;
		$messages = isset( $conv['messages_decoded'] ) ? $conv['messages_decoded'] : json_decode( (string) ( $conv['messages'] ?? '[]' ), true );
		foreach ( (array) $messages as $m ) {
			$m = (array) $m;
			if ( 'user' === ( $m['role'] ?? '' ) ) {
				$text = trim( preg_replace( '/\s+/u', ' ', wp_strip_all_tags( (string) ( $m['content'] ?? '' ) ) ) );
				if ( '' === $text ) {
					continue;
				}
				return mb_strlen( $text ) > $max ? rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…' : $text;
			}
		}
		return '';
	}

	/**
	 * Badges of the conversation tags (label, colour, icon), by tag. A hook adds the tags it
	 * stamps; 'aliases' lists older names of a tag, shown and filtered as that tag.
	 *
	 * @return array[]
	 */
	public static function tag_badges() {
		$badges = array(
			'billing'              => array( 'label' => __( 'Billing', 'neoadaptive-ai-support' ), 'color' => '#6366f1', 'icon' => "\xF0\x9F\x92\xB3" ),
			'shipping'             => array( 'label' => __( 'Shipping', 'neoadaptive-ai-support' ), 'color' => '#2563eb', 'icon' => "\xF0\x9F\x93\xA6" ),
			'product_qa'           => array( 'label' => __( 'Product Q&A', 'neoadaptive-ai-support' ), 'color' => '#059669', 'icon' => "\xE2\x9D\x93" ),
			'returns'              => array( 'label' => __( 'Returns', 'neoadaptive-ai-support' ), 'color' => '#dc2626', 'icon' => "\xE2\x86\xA9\xEF\xB8\x8F" ),
			'technical'            => array( 'label' => __( 'Technical', 'neoadaptive-ai-support' ), 'color' => '#a16207', 'icon' => "\xF0\x9F\x94\xA7" ),
			'order_status'         => array( 'label' => __( 'Order Status', 'neoadaptive-ai-support' ), 'color' => '#7c3aed', 'icon' => "\xF0\x9F\x93\x8B" ),
			'after_sale'           => array( 'label' => __( 'After Sale', 'neoadaptive-ai-support' ), 'color' => '#0891b2', 'icon' => "\xF0\x9F\x9B\xA0\xEF\xB8\x8F" ),
			'general'              => array( 'label' => __( 'General', 'neoadaptive-ai-support' ), 'color' => '#6b7280', 'icon' => "\xF0\x9F\x92\xAC" ),
			// Stamped when a customer cancels a hand-over request; shown short.
			'escalation_cancelled' => array( 'label' => __( 'ESC Cancelled', 'neoadaptive-ai-support' ), 'color' => '#f59e0b', 'icon' => "\xF0\x9F\x9A\xAA" ),
		);
		/**
		 * Badges of further conversation tags.
		 *
		 * @param array[] $badges Tag => label, color, icon, optional class, aliases.
		 */
		return (array) apply_filters( 'ecomai_conversation_tag_badges', $badges );
	}

	/**
	 * The badge key of a stored tag: the tag itself, or the tag it is an older name of.
	 *
	 * @param string $tag Stored tag.
	 * @return string
	 */
	public static function tag_badge_key( $tag ) {
		$tag = (string) $tag;
		foreach ( self::tag_badges() as $key => $badge ) {
			if ( ! empty( $badge['aliases'] ) && in_array( $tag, (array) $badge['aliases'], true ) ) {
				return (string) $key;
			}
		}
		return $tag;
	}

	/**
	 * Returns the list of sentiment labels with display metadata.
	 *
	 * @return array Associative array keyed by sentiment slug.
	 */
	public static function get_sentiment_labels() {
		return array(
			'positive'   => array( 'label' => __( 'Positive', 'neoadaptive-ai-support' ), 'color' => '#10b981', 'icon' => '😊' ),
			'neutral'    => array( 'label' => __( 'Neutral', 'neoadaptive-ai-support' ), 'color' => '#6b7280', 'icon' => '😐' ),
			'negative'   => array( 'label' => __( 'Negative', 'neoadaptive-ai-support' ), 'color' => '#f59e0b', 'icon' => '😟' ),
			'frustrated' => array( 'label' => __( 'Frustrated', 'neoadaptive-ai-support' ), 'color' => '#ef4444', 'icon' => '😡' ),
		);
	}

	/**
	 * Mark a conversation as read up to the current moment.
	 *
	 * Sets `last_read_at = NOW()` (GMT) on the conversation row. The chat
	 * widget renders a ✓✓ "read" tick on every user message whose timestamp
	 * is <= last_read_at, and a ✓ "delivered" tick on every user message
	 * whose timestamp is > last_read_at.
	 *
	 * Called from:
	 *   - ECOMAI_Core::process_message() right after the AI assistant message
	 *     has been committed to the conversation (the AI replying IS the
	 *     read signal — by the time it answers, it has consumed the user's
	 *     message)
	 *   - ECOMAI_Admin_Conversation_Actions::ajax_send_agent_message() right after the agent's
	 *     reply lands (same logic — the agent typing IS the read signal)
	 *   - ECOMAI_Admin_Conversation_Actions::ajax_take_over_conversation() / hand-back / close
	 *     paths (any agent action implies the agent has read the thread)
	 *   - The new ecomai_mark_conversation_read AJAX endpoint, fired every 15s
	 *     by the admin takeover modal as a heartbeat (so a long
	 *     customer-typing pause still surfaces ✓✓ to the customer once the
	 *     agent has the modal open)
	 *
	 * Stored in GMT to match the project-wide §37 timezone convention so
	 * comparisons against message timestamps (which are unix epoch seconds,
	 * GMT-equivalent) work without DST drift.
	 *
	 * @param string $session_id The session ID.
	 * @return int|false Rows updated, or false on error.
	 */
	public function mark_read( $session_id ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		if ( '' === $session_id ) {
			return false;
		}

		$table = $wpdb->prefix . self::TABLE;

		return $wpdb->update(
			$table,
			array( 'last_read_at' => current_time( 'mysql', true ) ),
			array( 'session_id' => $session_id ),
			array( '%s' ),
			array( '%s' )
		);
	}

	/**
	 * Get the last_read_at watermark for a conversation, as a
	 * unix timestamp (GMT seconds) so the client can compare it against
	 * per-message `timestamp` fields without timezone gymnastics.
	 *
	 * Returns 0 when the column is NULL or the row is missing — the chat
	 * widget treats 0 as "nothing has been read yet" and renders single
	 * ✓ on every user message.
	 *
	 * @param string $session_id The session ID.
	 * @return int Unix timestamp of last_read_at (GMT), or 0 if none.
	 */
	public function get_last_read_at( $session_id ) {
		global $wpdb;

		$session_id = sanitize_text_field( $session_id );
		if ( '' === $session_id ) {
			return 0;
		}

		$table = $wpdb->prefix . self::TABLE;

		$raw = $wpdb->get_var( $wpdb->prepare(
			"SELECT last_read_at FROM {$table} WHERE session_id = %s",
			$session_id
		) );

		if ( empty( $raw ) ) {
			return 0;
		}

		// Stored in GMT per §37 convention — parse explicitly as UTC so
		// the server's local PHP timezone (which may be wrong on some
		// hosts) doesn't shift the value.
		$ts = strtotime( $raw . ' UTC' );
		return $ts ? (int) $ts : 0;
	}

}
