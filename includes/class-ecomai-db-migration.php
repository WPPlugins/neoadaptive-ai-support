<?php
/**
 * Database migration for blocking system
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ECOMAI_DB_Migration {

	/**
	 * Run all migrations
	 */
	public static function run() {
		self::create_blocked_users_table();
		self::update_blocked_users_schema();
		self::update_conversation_schema();
		self::create_canned_responses_table();
		self::create_escalation_queue_table();
		self::create_chat_page_views_table();
		self::add_agent_session_response_time();
		self::add_user_presence_column();
		self::add_conversation_tags_column();
		self::add_conversation_sentiment_column();
		// 2.10.18: moods saved under the old rules (mostly "neutral") are read again once, in the background.
		if ( class_exists( 'ECOMAI_Sentiment' ) ) {
			ECOMAI_Sentiment::plan_rescore();
		}
		self::add_conversations_last_read_at_column();
		self::add_conversations_turn_count_baseline_column();
		self::add_agent_sessions_rating_columns();
		self::cleanup_orphan_agent_sessions();
		self::migrate_deprecated_gemini_model();
		self::cleanup_stale_escalation_queue();
		self::add_conversation_list_indexes();
		self::rename_footer_credit();
		self::add_conversations_ai_cost_columns();
	}

	/**
	 * What each conversation's AI requests cost (estimated from list prices, US dollars) and how many
	 * there were, shown on the Conversations screen.
	 *
	 * @return void
	 */
	private static function add_conversations_ai_cost_columns() {
		if ( get_option( 'ecomai_ai_cost_columns' ) ) {
			return;
		}
		global $wpdb;
		$table_name = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-time schema change of the plugin's own table, named from $wpdb->prefix.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}
		$columns = function () use ( $wpdb, $table_name ) {
			return (array) $wpdb->get_col( $wpdb->prepare( 'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s', DB_NAME, $table_name ) );
		};
		$have = $columns();
		if ( ! in_array( 'ai_cost', $have, true ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN ai_cost DECIMAL(12,6) NOT NULL DEFAULT 0" );
		}
		if ( ! in_array( 'ai_requests', $have, true ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN ai_requests INT UNSIGNED NOT NULL DEFAULT 0" );
		}
		$have = $columns();
		// phpcs:enable
		if ( in_array( 'ai_cost', $have, true ) && in_array( 'ai_requests', $have, true ) ) {
			update_option( 'ecomai_ai_cost_columns', 1, false );
		}
	}


	/**
	 * The plugin's new name: a "Powered by" line that still names the plugin under
	 * an old name (E-commerce AI Assistant, WooCommerce AI Assistant) becomes
	 * "Powered by NeoAdaptive AI Support". A line naming anything else is left alone.
	 * Runs once.
	 *
	 * @return void
	 */
	private static function rename_footer_credit() {
		if ( get_option( 'ecomai_footer_credit_renamed' ) ) {
			return;
		}
		foreach ( array( 'ecomai_powered_by_text' ) as $option ) {
			$text = (string) get_option( $option, '' );
			if ( '' !== $text && ECOMAI_Chat_Widget::names_old_plugin( $text ) ) {
				update_option( $option, 'Powered by NeoAdaptive AI Support' );
			}
		}
		update_option( 'ecomai_footer_credit_renamed', 1 );
	}

	/**
	 * Auto-heal installs pinned to a deprecated Gemini model.
	 *
	 * Google removed Gemini 1.5 Pro / 1.5 Flash / 2.0 Flash from the public
	 * v1beta generateContent endpoint in April 2026; any request still using
	 * those IDs now returns a 404. Sites upgraded from an older plugin
	 * version keep the deprecated ID in wp_options and silently break until
	 * an admin picks a new model. This migration moves any stuck install
	 * forward to `gemini-2.5-flash` once, guarded by a migration flag so
	 * admins who intentionally switch back are not overridden on the next
	 * page load.
	 */
	private static function migrate_deprecated_gemini_model() {
		if ( get_option( 'ecomai_v2_5_gemini_migration' ) ) {
			return;
		}

		if ( 'gemini' === get_option( 'ecomai_provider' ) ) {
			$model      = get_option( 'ecomai_model' );
			$deprecated = array( 'gemini-1.5-pro', 'gemini-1.5-flash', 'gemini-2.0-flash' );
			if ( in_array( $model, $deprecated, true ) ) {
				update_option( 'ecomai_model', 'gemini-2.5-flash' );
				ecomai_log( '[ECOMAI] Migrated deprecated Gemini model ' . $model . ' -> gemini-2.5-flash' );
			}
		}

		update_option( 'ecomai_v2_5_gemini_migration', 1 );
	}

	/**
	 * v2.5.22 — Delete stale ecomai_escalation_queue rows whose conversation is
	 * no longer in 'escalated' status.
	 *
	 * When a customer cancels escalation (or an agent closes the conversation)
	 * the row in ecomai_escalation_queue was sometimes not cleaned up, leaving
	 * phantom "pending" entries that inflated the dashboard
	 * escalation counters forever.  This one-time DELETE removes all such rows
	 * on upgrade.
	 */
	private static function cleanup_stale_escalation_queue() {
		if ( get_option( 'ecomai_v2522_queue_cleanup' ) ) {
			return;
		}
		global $wpdb;
		$queue = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );
		$convs = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Delete pending queue entries whose conversation is gone or no longer escalated.
		$deleted = $wpdb->query(
			"DELETE q FROM $queue q
			 LEFT JOIN $convs c ON CAST(q.conversation_id AS UNSIGNED) = c.id
			 WHERE q.status = 'pending'
			   AND ( c.id IS NULL OR c.status != 'escalated' )"
		);
		if ( $deleted ) {
			ecomai_log( '[ECOMAI] v2.5.22 migration: deleted ' . $deleted . ' stale escalation queue entries' );
		}

		update_option( 'ecomai_v2522_queue_cleanup', 1 );
	}

	/**
	 * One-time cleanup: remove orphan rows in ecomai_agent_sessions and
	 * ecomai_escalation_queue for conversations that no longer exist.
	 *
	 * Prior to the cascade-delete fix in ECOMAI_Conversation::delete(), deleting
	 * a conversation left its agent_sessions rows behind, inflating per-agent
	 * "handled" counts over time. This runs once (guarded by a wp_option flag)
	 * to bring existing installs back in sync.
	 */
	private static function cleanup_orphan_agent_sessions() {
		if ( get_option( 'ecomai_v260_orphan_sessions_cleaned' ) ) {
			return;
		}

		global $wpdb;
		$sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$conv_table     = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$queue_table    = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );

		// Make sure the referenced tables exist before attempting the cleanup.
		$sessions_exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $sessions_table ) ) === $sessions_table;
		$conv_exists     = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $conv_table ) ) === $conv_table;

		if ( ! $sessions_exists || ! $conv_exists ) {
			return;
		}

		// Delete any agent_sessions row whose conversation_id no longer exists
		// in ecomai_conversations. LEFT JOIN + WHERE NULL is the standard pattern
		// for orphan removal across MySQL versions.
		$orphaned_sessions = (int) $wpdb->query(
			"DELETE s FROM {$sessions_table} AS s
			 LEFT JOIN {$conv_table} AS c ON c.id = s.conversation_id
			 WHERE c.id IS NULL"
		);
		ecomai_log( '[ECOMAI] Orphan cleanup: removed ' . $orphaned_sessions . ' agent_sessions rows' );

		// Same idea for the escalation queue: its conversation_id column holds the
		// conversation's numeric ID (ecomai_conversations.id), not the session ID.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $queue_table ) ) === $queue_table ) {
			$orphaned_queue = (int) $wpdb->query(
				"DELETE q FROM {$queue_table} AS q
				 LEFT JOIN {$conv_table} AS c ON c.id = q.conversation_id
				 WHERE c.id IS NULL"
			);
			ecomai_log( '[ECOMAI] Orphan cleanup: removed ' . $orphaned_queue . ' escalation_queue rows' );
		}

		update_option( 'ecomai_v260_orphan_sessions_cleaned', 1, false );
	}

	/**
	 * Create blocked users table
	 */
	private static function create_blocked_users_table() {
		global $wpdb;

		$table_name      = esc_sql( $wpdb->prefix . 'ecomai_blocked_users' );
		$charset_collate = $wpdb->get_charset_collate();

		// Check if table already exists
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) {
			ecomai_log( '[ECOMAI] Blocked users table already exists' );
			return;
		}

		$sql = "CREATE TABLE $table_name (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id BIGINT(20) UNSIGNED NOT NULL,
			email VARCHAR(255),
			ip_address VARCHAR(45),
			reason TEXT,
			blocked_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			blocked_by BIGINT(20) UNSIGNED,
			notes LONGTEXT,
			unblocked_at DATETIME,
			unblocked_by BIGINT(20) UNSIGNED,
			PRIMARY KEY  (id),
			KEY conversation_id (conversation_id),
			KEY email (email),
			KEY ip_address (ip_address),
			KEY blocked_at (blocked_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		ecomai_log( '[ECOMAI] Created blocked users table' );
	}

	/**
	 * Keep blocked-user audit rows aligned with conversation blocked reasons.
	 *
	 * Older installs created `reason` as VARCHAR(255), but the UI now accepts
	 * free-text "Other" explanations and preserves newlines. TEXT prevents
	 * strict SQL failures or truncation when agents write a detailed reason.
	 */
	private static function update_blocked_users_schema() {
		global $wpdb;

		$table_name = esc_sql( $wpdb->prefix . 'ecomai_blocked_users' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}

		$col_type = $wpdb->get_var( $wpdb->prepare(
			"SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
			 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'reason'",
			$table_name
		) );

		if ( $col_type && 'text' !== strtolower( $col_type ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} MODIFY COLUMN reason TEXT NULL DEFAULT NULL" );
			ecomai_log( '[ECOMAI] Widened blocked_users.reason column from ' . $col_type . ' to TEXT' );
		}
	}

	/**
	 * Update conversation schema to add blocking columns
	 */
	private static function update_conversation_schema() {
		global $wpdb;

		$table_name = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}

		// Add blocked_reason column if it doesn't exist
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'blocked_reason'",
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE $table_name ADD COLUMN blocked_reason TEXT AFTER status" );
			ecomai_log( '[ECOMAI] Added blocked_reason column to conversations table' );
		} else {
			// Ensure column is TEXT (long-reason safe). Legacy installs had VARCHAR(255)
			// which truncated or rejected long explanations written by agents in the
			// "Other" free-text field. Widen once, gated by a migration flag.
			if ( ! get_option( 'ecomai_blocked_reason_text_migration' ) ) {
				$col_type = $wpdb->get_var( $wpdb->prepare(
					"SELECT DATA_TYPE FROM INFORMATION_SCHEMA.COLUMNS
					 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'blocked_reason'",
					$table_name
				) );
				if ( $col_type && 'text' !== strtolower( $col_type ) ) {
					$wpdb->query( "ALTER TABLE $table_name MODIFY COLUMN blocked_reason TEXT NULL DEFAULT NULL" );
					ecomai_log( '[ECOMAI] Widened blocked_reason column from ' . $col_type . ' to TEXT' );
				}
				update_option( 'ecomai_blocked_reason_text_migration', 1, false );
			}
		}

		// Add blocked_by column if it doesn't exist
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'blocked_by'",
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE $table_name ADD COLUMN blocked_by BIGINT(20) UNSIGNED AFTER blocked_reason" );
			ecomai_log( '[ECOMAI] Added blocked_by column to conversations table' );
		}

		// Add blocked_at column if it doesn't exist
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'blocked_at'",
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE $table_name ADD COLUMN blocked_at DATETIME AFTER blocked_by" );
			ecomai_log( '[ECOMAI] Added blocked_at column to conversations table' );
		}

		// Add user_typing column if it doesn't exist
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'user_typing'",
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE $table_name ADD COLUMN user_typing TINYINT(1) DEFAULT 0 AFTER status" );
			ecomai_log( '[ECOMAI] Added user_typing column to conversations table' );
		}

		// Add agent_typing column if it doesn't exist
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'agent_typing'",
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE $table_name ADD COLUMN agent_typing TINYINT(1) DEFAULT 0 AFTER user_typing" );
			ecomai_log( '[ECOMAI] Added agent_typing column to conversations table' );
		}

		// Add page_url column if it doesn't exist (for chat inquiry heatmap).
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'page_url'",
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE $table_name ADD COLUMN page_url VARCHAR(500) DEFAULT '' AFTER user_ip_hash" );
			ecomai_log( '[ECOMAI] Added page_url column to conversations table' );
		}

		// Add page_title column if it doesn't exist (for chat inquiry heatmap).
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'page_title'",
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE $table_name ADD COLUMN page_title VARCHAR(255) DEFAULT '' AFTER page_url" );
			ecomai_log( '[ECOMAI] Added page_title column to conversations table' );
		}

		// Add archived column if it doesn't exist (for archive feature).
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = 'archived'",
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE $table_name ADD COLUMN archived TINYINT(1) DEFAULT 0 AFTER page_title" );
			$wpdb->query( "ALTER TABLE $table_name ADD KEY archived (archived)" );
			ecomai_log( '[ECOMAI] Added archived column to conversations table' );
		}
	}

	/**
	 * Create canned responses table
	 */
	private static function create_canned_responses_table() {
		global $wpdb;

		$table_name      = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );
		$charset_collate = $wpdb->get_charset_collate();

		// Check if table already exists
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) {
			ecomai_log( '[ECOMAI] Canned responses table already exists' );
			return;
		}

		$sql = "CREATE TABLE $table_name (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			title VARCHAR(255) NOT NULL,
			content LONGTEXT NOT NULL,
			category VARCHAR(100),
			sort_order INT DEFAULT 0,
			created_by BIGINT(20) UNSIGNED,
			created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			active TINYINT(1) DEFAULT 1,
			usage_count INT DEFAULT 0,
			PRIMARY KEY  (id),
			KEY category (category),
			KEY active (active),
			KEY created_by (created_by)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		ecomai_log( '[ECOMAI] Created canned responses table' );
	}

	/**
	 * Create escalation queue table
	 */
	private static function create_escalation_queue_table() {
		global $wpdb;

		$table_name      = esc_sql( $wpdb->prefix . 'ecomai_escalation_queue' );
		$charset_collate = $wpdb->get_charset_collate();

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) {
			ecomai_log( '[ECOMAI] Escalation queue table already exists' );
			return;
		}

		$sql = "CREATE TABLE $table_name (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id BIGINT(20) UNSIGNED NOT NULL,
			agent_id BIGINT(20) UNSIGNED,
			user_email VARCHAR(255),
			status VARCHAR(50) DEFAULT 'pending',
			created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
			handled_at DATETIME,
			PRIMARY KEY  (id),
			KEY conversation_id (conversation_id),
			KEY agent_id (agent_id),
			KEY status (status),
			KEY created_at (created_at)
		) $charset_collate;";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

		ecomai_log( '[ECOMAI] Created escalation queue table' );
	}

	/**
	 * Create chat page views table for the heatmap feature.
	 *
	 * Records every page a chat message is sent from, allowing aggregation
	 * across conversations rather than storing a single overwritten value.
	 */
	private static function create_chat_page_views_table() {
		global $wpdb;

		$table_name      = esc_sql( $wpdb->prefix . 'ecomai_chat_page_views' );
		$charset_collate = $wpdb->get_charset_collate();

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) === $table_name ) {
			return;
		}

		$sql = "CREATE TABLE {$table_name} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id VARCHAR(64) NOT NULL,
			page_url VARCHAR(500) NOT NULL DEFAULT '',
			page_title VARCHAR(255) NOT NULL DEFAULT '',
			page_type VARCHAR(20) NOT NULL DEFAULT 'page',
			product_id BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			message_count INT NOT NULL DEFAULT 1,
			first_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			last_message_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			UNIQUE KEY session_page (session_id, page_url(191)),
			KEY page_url (page_url(191)),
			KEY page_type (page_type),
			KEY last_message_at (last_message_at)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
		ecomai_log( '[ECOMAI] Created chat_page_views table' );
	}

	/**
	 * Add response time columns to agent_sessions table.
	 */
	private static function add_agent_session_response_time() {
		global $wpdb;

		$table_name = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}

		// Add first_response_at — when agent sent their first message.
		$col = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'first_response_at'",
			DB_NAME,
			$table_name
		) );

		if ( empty( $col ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN first_response_at DATETIME DEFAULT NULL AFTER taken_over_at" );
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN response_time_seconds INT DEFAULT NULL AFTER first_response_at" );
			ecomai_log( '[ECOMAI] Added first_response_at and response_time_seconds columns to agent_sessions table' );
		}
	}

	/**
	 * Add user_presence column to conversations table.
	 * Tracks real-time customer presence: online, idle, away, offline.
	 */
	private static function add_user_presence_column() {
		global $wpdb;

		$table_name = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}

		$col = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'user_presence'",
			DB_NAME,
			$table_name
		) );

		if ( empty( $col ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN user_presence VARCHAR(20) DEFAULT 'offline' AFTER agent_typing" );
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN user_presence_at DATETIME DEFAULT NULL AFTER user_presence" );
			ecomai_log( '[ECOMAI] Added user_presence and user_presence_at columns to conversations table' );
		}
	}

	/**
	 * Add tags column to conversations table for auto-tagging.
	 */
	private static function add_conversation_tags_column() {
		global $wpdb;

		$table_name = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Check if table exists.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}

		// Check if column already exists.
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'tags'",
			DB_NAME,
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN tags VARCHAR(500) DEFAULT '' AFTER status" );
			$wpdb->query( "ALTER TABLE {$table_name} ADD KEY tags (tags)" );
			ecomai_log( '[ECOMAI] Added tags column to conversations table' );
		}
	}

	/**
	 * Add sentiment column to conversations table for sentiment tracking.
	 */
	private static function add_conversation_sentiment_column() {
		global $wpdb;

		$table_name = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Check if table exists.
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}

		// Check if column already exists.
		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'sentiment'",
			DB_NAME,
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN sentiment VARCHAR(20) DEFAULT '' AFTER tags" );
			$wpdb->query( "ALTER TABLE {$table_name} ADD KEY sentiment (sentiment)" );
			ecomai_log( '[ECOMAI] Added sentiment column to conversations table' );
		}
	}

	/**
	 * v2.6.11 — Read receipts watermark.
	 *
	 * Adds `last_read_at DATETIME DEFAULT NULL` to ecomai_conversations. This is a
	 * conversation-level watermark (NOT per-message) — every user message with a
	 * timestamp <= last_read_at is considered "read", every message with a
	 * timestamp > last_read_at is "delivered but not yet read". Matches the
	 * WhatsApp / Messenger UX: ✓ for delivered, ✓✓ for read.
	 *
	 * Updated by:
	 *   - ECOMAI_Conversation::mark_read() — called from the AI reply path
	 *     (right after the assistant message is committed), the agent
	 *     send/hand-back/close paths, and the new ecomai_mark_conversation_read
	 *     AJAX endpoint (admin takeover modal heartbeat — every 15s while
	 *     the modal is open).
	 *
	 * One-time backfill: existing rows get last_read_at = updated_at so historical
	 * conversations don't all show stuck single-tick after upgrade. Any past
	 * activity implies past read; the chat widget will naturally bring the
	 * watermark forward the next time the conversation receives a reply.
	 */
	private static function add_conversations_last_read_at_column() {
		global $wpdb;

		$table_name = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}

		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'last_read_at'",
			DB_NAME,
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN last_read_at DATETIME DEFAULT NULL" );
			ecomai_log( '[ECOMAI] Added last_read_at column to conversations table' );
		}

		// One-time backfill: existing rows get last_read_at = updated_at so
		// historical conversations don't show stuck single-tick (✓ delivered,
		// never read) after upgrade. Guarded by option flag so it runs exactly
		// once per site even though run() is called on every page load.
		if ( ! get_option( 'ecomai_v2611_last_read_backfill' ) ) {
			$wpdb->query( "UPDATE {$table_name} SET last_read_at = updated_at WHERE last_read_at IS NULL" );
			update_option( 'ecomai_v2611_last_read_backfill', 1, false );
			ecomai_log( '[ECOMAI] Backfilled last_read_at = updated_at on existing conversations' );
		}
	}

	/**
	 * Add turn_count_baseline column to conversations table (v2.6.14).
	 *
	 * Stores the message count at the moment of the most recent hand-back
	 * or escalation cancel. ECOMAI_Core::process_message() subtracts this
	 * baseline from count($save_history) before passing to should_escalate(),
	 * so the turn-count escalation gate (ecomai_max_turns) only counts THIS
	 * phase's messages, not the lifetime of the conversation.
	 *
	 * Without this baseline, after 2-3 escalation cycles the lifetime
	 * message count permanently exceeds ecomai_max_turns (default 50), and
	 * every subsequent customer message re-triggers escalation regardless
	 * of content — a self-perpetuating auto-escalation loop.
	 */
	private static function add_conversations_turn_count_baseline_column() {
		global $wpdb;

		$table_name = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table_name ) ) !== $table_name ) {
			return;
		}

		$column_exists = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'turn_count_baseline'",
			DB_NAME,
			$table_name
		) );

		if ( empty( $column_exists ) ) {
			$wpdb->query( "ALTER TABLE {$table_name} ADD COLUMN turn_count_baseline INT NOT NULL DEFAULT 0" );
			ecomai_log( '[ECOMAI] Added turn_count_baseline column to conversations table' );
		}
	}

	/**
	 * v2.6.35 — Per-handover ratings on agent sessions.
	 *
	 * Customers rate every hand-back; pre-v2.6.35 every rating overwrote
	 * the single `ecomai_conversations.satisfaction_rating` column, so on
	 * conversations with multiple handovers (a 5★ then a 1★) only the
	 * LAST rating survived. Figures joined to the conv column credited
	 * everyone who handled the conversation with the SAME rating, so the
	 * first person's 5★ became 1★ in their average.
	 *
	 * Fix: rating + rating_at columns on ecomai_agent_sessions. Each rating
	 * attaches to the agent session that just handed back. The conv-level
	 * column stays in sync with the LATEST rating (backward compat for the
	 * conversation-list rating column, dashboard satisfaction tile, etc.).
	 *
	 * Backfill: for every legacy conversation that has a satisfaction
	 * rating but no per-session rating yet, copy the rating to the most
	 * recent handed_back/closed agent session that has rating IS NULL.
	 * Older sessions on the same conversation stay NULL (we genuinely
	 * don't have data for them — the customer was only prompted once at
	 * the very end pre-v2.6.35).
	 */
	private static function add_agent_sessions_rating_columns() {
		global $wpdb;

		$table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );

		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
			return;
		}

		$rating_col = $wpdb->get_results( $wpdb->prepare(
			"SELECT * FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = %s AND TABLE_NAME = %s AND COLUMN_NAME = 'rating'",
			DB_NAME,
			$table
		) );

		if ( empty( $rating_col ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN rating TINYINT(1) DEFAULT NULL AFTER response_time_seconds" );
			$wpdb->query( "ALTER TABLE {$table} ADD COLUMN rating_at DATETIME DEFAULT NULL AFTER rating" );
			ecomai_log( '[ECOMAI] Added rating + rating_at columns to agent_sessions table' );
		}

		// One-time backfill, guarded by an option flag.
		// v2.6.38 — second-pass permissive backfill. The v1 backfill above
		// required `s.status IN ('handed_back','closed')`, which silently
		// skipped every conversation whose agent took over but never
		// explicitly handed back — instead the conversation eventually
		// reached `closed` via the stale-cron, the X-button, or the
		// 7-day inactivity cron, leaving the latest agent_session row
		// stuck at status='active'. The customer's rating still saved
		// on `c.satisfaction_rating` (the rating widget keys off
		// conversation status, not agent_session status), but the v1
		// backfill couldn't see it because it only matched handed_back/
		// closed sessions.
		//
		// Symptom: rated conversations whose session row stayed at
		// status='active' were missing from the per-session ratings.
		//
		// This v2 pass drops the status filter entirely: pick the most
		// recent agent_session per rated conversation, regardless of
		// session status, and attach the rating IF the rating column
		// is still NULL (so we don't overwrite anything v1 already
		// attached, and we don't double-attach a rating that the
		// per-handover save path stamped post-v2.6.35).
		//
		// Why "most recent session" is the right target for legacy
		// data: pre-v2.6.35 there was only ONE rating column per
		// conversation, so the rating reflects the customer's verdict
		// on the FINAL state of the conversation. The agent who was
		// the LAST to touch the conversation is the one whose
		// segment that verdict applies to. Earlier sessions on the
		// same conversation stay NULL — we don't have ground truth
		// for them and inventing one would skew per-agent metrics.
		// v2.6.39 — v3 takes over from v2 because v2's correlated-subquery
		// UPDATE hit MySQL ERROR 1093 ("can't specify target table for
		// update in FROM clause") on some MariaDB builds. The error
		// string came back empty, but the FAILED status in the log
		// confirmed the UPDATE never ran. v3 splits the work into two
		// queries — a SELECT that gathers the target session IDs into
		// PHP memory, then per-row UPDATEs against just `s.id` — which
		// is structurally immune to ERROR 1093 because no UPDATE ever
		// references the source table in a subquery.
		//
		// Why a new option flag (v3 instead of clearing v2): the user
		// already has `ecomai_backfill_session_ratings_v2 = 1` set from
		// the failed v2 run. Clearing the v2 flag would let v2 retry
		// next page load, but the SQL would fail again. v3 has its
		// own flag so it runs once on its own schedule, independent
		// of v2's status.
		if ( ! get_option( 'ecomai_backfill_session_ratings_v3' ) ) {
			$conversations = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

			// Diagnostic pre-counts.
			$total_rated_convs = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$conversations} WHERE satisfaction_rating BETWEEN 1 AND 5"
			);
			$session_rows_with_rating_pre = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$table} WHERE rating IS NOT NULL"
			);

			// Step 1 — gather the target session ID per rated conversation.
			// For each conversation with a rating, find the MAX(s.id) of any
			// of its agent_session rows where rating is still NULL. That's
			// the row that should receive the historical rating. Subquery
			// scans the same table but is read-only — no UPDATE involved
			// at this point — so MySQL has no reason to refuse it.
			$targets = $wpdb->get_results(
				"SELECT
				     c.id                          AS conv_id,
				     c.satisfaction_rating         AS rating,
				     c.satisfaction_feedback_date  AS feedback_date,
				     c.updated_at                  AS conv_updated_at,
				     (
				         SELECT MAX(s.id)
				         FROM {$table} s
				         WHERE s.conversation_id = c.id
				           AND s.rating IS NULL
				     ) AS target_session_id
				 FROM {$conversations} c
				 WHERE c.satisfaction_rating BETWEEN 1 AND 5",
				ARRAY_A
			);

			$updated      = 0;
			$skipped_none = 0;
			$skipped_err  = 0;

			foreach ( (array) $targets as $t ) {
				$session_id = (int) $t['target_session_id'];
				if ( ! $session_id ) {
					// No agent_session row exists, OR all of them already
					// have a rating attached. Either way, nothing to do.
					$skipped_none++;
					continue;
				}
				$rating_at = ! empty( $t['feedback_date'] )
					? $t['feedback_date']
					: ( ! empty( $t['conv_updated_at'] ) ? $t['conv_updated_at'] : current_time( 'mysql' ) );
				$result = $wpdb->update(
					$table,
					array(
						'rating'    => (int) $t['rating'],
						'rating_at' => $rating_at,
					),
					array( 'id' => $session_id ),
					array( '%d', '%s' ),
					array( '%d' )
				);
				if ( false === $result ) {
					$skipped_err++;
					ecomai_log( sprintf(
						'[ECOMAI Rating] v3 backfill: UPDATE failed on session_id=%d (conv=%d): %s',
						$session_id, (int) $t['conv_id'], $wpdb->last_error
					) );
					continue;
				}
				$updated++;
			}

			$session_rows_with_rating_post = (int) $wpdb->get_var(
				"SELECT COUNT(*) FROM {$table} WHERE rating IS NOT NULL"
			);

			// Breakdown per person, to check the counts after this migration.
			$per_agent = $wpdb->get_results(
				"SELECT agent_email, COUNT(*) AS rated
				 FROM {$table}
				 WHERE rating IS NOT NULL
				 GROUP BY agent_email
				 ORDER BY rated DESC",
				ARRAY_A
			);
			$per_agent_lines = array();
			foreach ( (array) $per_agent as $row ) {
				$per_agent_lines[] = ( $row['agent_email'] ?: '(empty email)' ) . '=' . (int) $row['rated'];
			}

			update_option( 'ecomai_backfill_session_ratings_v3', 1, false );
			ecomai_log( sprintf(
				'[ECOMAI Rating] v3 backfill complete: total_rated_conversations=%d targets_examined=%d updated=%d skipped_no_session_or_already_rated=%d errors=%d. session_rows_rated_pre=%d post=%d. Per-agent rated counts: [%s]',
				$total_rated_convs,
				is_array( $targets ) ? count( $targets ) : 0,
				$updated,
				$skipped_none,
				$skipped_err,
				$session_rows_with_rating_pre,
				$session_rows_with_rating_post,
				implode( ', ', $per_agent_lines )
			) );
		}

		// v2 block was removed in v2.6.41 — its correlated-subquery UPDATE
		// hit MySQL ERROR 1093 on MariaDB. v3 (above) replaces it with a
		// two-query approach that's structurally immune to that error.
		// Existing installs that already have the v2 flag set will simply
		// skip v2 (it never ran successfully there anyway); fresh installs
		// go straight to v3.
	}

	/**
	 * Indexes for the queries the plugin runs most: the conversation list
	 * (newest first, by status), the statistics and the retention clean-up
	 * (by start date), and personal-data export and erasure (by e-mail).
	 *
	 * @return void
	 */
	private static function add_conversation_list_indexes() {
		global $wpdb;

		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return;
		}

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- one-time index creation on the plugin's own table, named from $wpdb->prefix; the statements hold no other variable.
		$existing = (array) $wpdb->get_col( "SHOW INDEX FROM {$table}", 2 );
		if ( ! in_array( 'status_updated', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD KEY status_updated (status, updated_at)" );
		}
		if ( ! in_array( 'started_at', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD KEY started_at (started_at)" );
		}
		if ( ! in_array( 'user_email', $existing, true ) ) {
			$wpdb->query( "ALTER TABLE {$table} ADD KEY user_email (user_email(100))" );
		}
		// phpcs:enable
		$wpdb->suppress_errors( $suppress );
	}
}
