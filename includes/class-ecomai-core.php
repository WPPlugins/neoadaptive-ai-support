<?php
/**
 * Core plugin class.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Core
 *
 * Bootstraps the plugin, registers hooks, and initialises subsystems.
 */
class ECOMAI_Core {

	/** @var ECOMAI_Core|null Singleton instance. */
	private static $instance = null;

	/** @var ECOMAI_API_Handler */
	public $api;

	/** @var ECOMAI_WooCommerce */
	public $woocommerce;

	/** @var ECOMAI_Knowledge_Base */
	public $knowledge;

	/** @var ECOMAI_Conversation */
	public $conversation;

	/** @var ECOMAI_Order_Agent */
	public $order_agent;

	/** @var ECOMAI_Escalation */
	public $escalation;

	/** @var ECOMAI_Admin */
	public $admin;

	/** @var ECOMAI_Chat_Widget */
	public $widget;

	/** @var ECOMAI_Agent_Manager */
	public $agent_manager;

	/** @var ECOMAI_Email_Transcript */
	public $email_transcript;

	/**
	 * Further parts registered at run time, read as ECOMAI()->name (null when absent).
	 *
	 * @var array<string, object>
	 */
	private $parts = array();

	/**
	 * Stores a part registered at run time.
	 *
	 * @param string $name  Name.
	 * @param mixed  $value Part.
	 */
	public function __set( $name, $value ) {
		$this->parts[ $name ] = $value;
	}

	/**
	 * A part registered at run time, or null.
	 *
	 * @param string $name Name.
	 * @return mixed
	 */
	public function __get( $name ) {
		return isset( $this->parts[ $name ] ) ? $this->parts[ $name ] : null;
	}

	/**
	 * Whether this part was registered at run time.
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public function __isset( $name ) {
		return isset( $this->parts[ $name ] );
	}

	/**
	 * Removes a part registered at run time.
	 *
	 * @param string $name Name.
	 */
	public function __unset( $name ) {
		unset( $this->parts[ $name ] );
	}

	/**
	 * Returns the singleton instance.
	 *
	 * @return ECOMAI_Core
	 */
	public static function instance() {
		if ( is_null( self::$instance ) ) {
			self::$instance = new self();
			self::$instance->init();
		}
		return self::$instance;
	}

	/**
	 * Private constructor.
	 */
	private function __construct() {}

	/**
	 * Initialises subsystems.
	 */
	private function init() {
		// An update installed by WordPress does not run the activation hook:
		// bring tables, default options and indexes up to date here, once per
		// version (one autoloaded option read on other requests).
		if ( get_option( 'ecomai_upgrade_rev' ) !== ECOMAI_VERSION . '.' . self::UPGRADE_REV ) {
			self::upgrade();
		}

		// Fires before the plugin's parts are created.
		do_action( 'ecomai_before_init', $this );

		// The AI handler: ECOMAI_API_Handler or a class that extends it.
		$api_class = apply_filters( 'ecomai_api_handler_class', 'ECOMAI_API_Handler' );
		if ( ! is_string( $api_class ) || ! class_exists( $api_class ) || ! is_a( $api_class, 'ECOMAI_API_Handler', true ) ) {
			$api_class = 'ECOMAI_API_Handler';
		}
		$this->api          = new $api_class();
		$this->knowledge    = new ECOMAI_Knowledge_Base();
		// One-time: the switch of a site page means "read by the AI" (older installs).
		$this->knowledge->migrate_pages_cap_v2_8_67();
		// One-time: synced pages start switched off until the admin picks them; WooCommerce's
		// cart, checkout and account pages are taken out of the list.
		$this->knowledge->migrate_site_pages_explicit_choice_v2_8_129();
		// After the pruning migration, run one discovery pass so
		// eligible pages that were never in the old option appear immediately.
		$this->knowledge->migrate_site_pages_resync_v2_8_130();
		$this->conversation = new ECOMAI_Conversation();
		// Hand-over to a person: ECOMAI_Escalation or a class that extends it.
		$escalation_class = (string) apply_filters( 'ecomai_escalation_class', 'ECOMAI_Escalation' );
		$this->escalation = ( class_exists( $escalation_class ) && is_a( $escalation_class, 'ECOMAI_Escalation', true ) ) ? new $escalation_class() : new ECOMAI_Escalation();
		// The queue of hand-over requests: ECOMAI_Agent_Manager or a class that extends it.
		$agent_manager_class = (string) apply_filters( 'ecomai_agent_manager_class', 'ECOMAI_Agent_Manager' );
		$this->agent_manager = ( class_exists( $agent_manager_class ) && is_a( $agent_manager_class, 'ECOMAI_Agent_Manager', true ) ) ? new $agent_manager_class() : new ECOMAI_Agent_Manager();
		$this->order_agent  = new ECOMAI_Order_Agent();
		ECOMAI_Consent::init(); // WP Consent API: declared, browser storage listed.

		if ( class_exists( 'WooCommerce' ) ) {
			$this->woocommerce = new ECOMAI_WooCommerce();
			ECOMAI_Product_Reviews::init(); // a review that changes refreshes the product lines.
		}

		if ( is_admin() ) {
			$this->admin = new ECOMAI_Admin();
			new ECOMAI_Admin_Setup(); // setup guide of the Dashboard.
			new ECOMAI_Admin_Review(); // review request card of the Dashboard.
			new ECOMAI_Dashboard_Widget();
			new ECOMAI_Agent_Dashboard_Widgets();
		}

		new ECOMAI_Blocks(); // block "AI Assistant" of the block editor.

		$this->email_transcript = new ECOMAI_Email_Transcript();
		$this->widget        = new ECOMAI_Chat_Widget();


		// Fires once the plugin's own parts exist.
		do_action( 'ecomai_init', $this );

		// Migration: Add contact info columns for escalations.
		if ( ! get_option( 'ecomai_migration_contact_fields' ) ) {
			try {
				self::migrate_add_contact_fields();
				update_option( 'ecomai_migration_contact_fields', 1 );
			} catch ( Exception $e ) {
				ecomai_log( '[ECOMAI] Migration error: ' . $e->getMessage() );
			}
		}

		// Add satisfaction rating columns for customer feedback.
		if ( ! get_option( 'ecomai_migration_satisfaction_rating' ) ) {
			try {
				self::migrate_add_satisfaction_columns();
				update_option( 'ecomai_migration_satisfaction_rating', 1 );
			} catch ( Exception $e ) {
				ecomai_log( '[ECOMAI] Satisfaction rating migration error: ' . $e->getMessage() );
			}
		}

		add_action( 'init', array( $this, 'load_textdomain' ) );
		// Deferred init at priority 11, after `load_textdomain` (priority 10, registered above), so
		// the translated texts used by install_defaults() are loaded first.
		add_action( 'init', array( $this, 'deferred_init' ), 11 );
		add_filter( 'ecomai_conversation_tag_badges', array( $this, 'reopened_tag_badge' ) );
		add_action( 'wp_ajax_ecomai_fresh_nonce', array( $this, 'handle_fresh_nonce' ) );
		add_action( 'wp_ajax_nopriv_ecomai_fresh_nonce', array( $this, 'handle_fresh_nonce' ) );
		add_action( 'wp_ajax_ecomai_new_session', array( $this, 'handle_new_session' ) );
		add_action( 'wp_ajax_nopriv_ecomai_new_session', array( $this, 'handle_new_session' ) );
		add_action( 'wp_ajax_ecomai_send_message', array( $this, 'handle_ajax_message' ) );
		add_action( 'wp_ajax_nopriv_ecomai_send_message', array( $this, 'handle_ajax_message' ) );
		add_action( 'wp_ajax_ecomai_lookup_order', array( $this, 'handle_order_lookup' ) );
		add_action( 'wp_ajax_nopriv_ecomai_lookup_order', array( $this, 'handle_order_lookup' ) );
		add_action( 'wp_ajax_ecomai_mark_idle', array( $this, 'handle_mark_idle' ) );
		add_action( 'wp_ajax_nopriv_ecomai_mark_idle', array( $this, 'handle_mark_idle' ) );
		add_action( 'wp_ajax_ecomai_reactivate_conversation', array( $this, 'handle_reactivate_conversation' ) );
		add_action( 'wp_ajax_nopriv_ecomai_reactivate_conversation', array( $this, 'handle_reactivate_conversation' ) );
		add_action( 'wp_ajax_ecomai_submit_contact_form', array( $this, 'handle_submit_contact_form' ) );
		add_action( 'wp_ajax_nopriv_ecomai_submit_contact_form', array( $this, 'handle_submit_contact_form' ) );
		add_action( 'wp_ajax_ecomai_submit_satisfaction_rating', array( $this, 'handle_submit_satisfaction_rating' ) );
		add_action( 'wp_ajax_nopriv_ecomai_submit_satisfaction_rating', array( $this, 'handle_submit_satisfaction_rating' ) );
		add_action( 'wp_ajax_ecomai_mark_escalated', array( $this, 'handle_mark_escalated' ) );
		add_action( 'wp_ajax_nopriv_ecomai_mark_escalated', array( $this, 'handle_mark_escalated' ) );
		add_action( 'wp_ajax_ecomai_cancel_escalation', array( $this, 'handle_cancel_escalation' ) );
		add_action( 'wp_ajax_nopriv_ecomai_cancel_escalation', array( $this, 'handle_cancel_escalation' ) );

		// User presence tracking.
		add_action( 'wp_ajax_ecomai_update_presence', array( $this, 'handle_update_presence' ) );
		add_action( 'wp_ajax_nopriv_ecomai_update_presence', array( $this, 'handle_update_presence' ) );

		// Conversation tags and mood, set by hand (admin-only).
		add_action( 'wp_ajax_ecomai_set_conversation_tags', array( $this, 'handle_set_tags' ) );
		add_action( 'wp_ajax_ecomai_set_conversation_sentiment', array( $this, 'handle_set_conversation_sentiment' ) );
		add_action( 'wp_ajax_ecomai_get_session_orders', array( $this, 'handle_get_session_orders' ) );
		add_action( 'wp_ajax_ecomai_send_test_escalation', array( $this, 'handle_send_test_escalation' ) );

		// Revenue attribution: tag WooCommerce orders placed after chat interactions.
		add_action( 'woocommerce_checkout_order_processed', array( $this, 'attribute_order_to_chat' ), 10, 1 );
		// Block checkout (Store API) never fires woocommerce_checkout_order_processed: same attribution there.
		add_action( 'woocommerce_store_api_checkout_order_processed', array( $this, 'attribute_order_to_chat' ), 10, 1 );

		// Register custom cron interval (every 5 minutes) for stale session detection.
		add_filter( 'cron_schedules', array( $this, 'add_cron_intervals' ) );

		// Scheduled maintenance.
		add_action( 'ecomai_cleanup_conversations', array( $this->conversation, 'cleanup_old_conversations' ) );
		if ( ! wp_next_scheduled( 'ecomai_cleanup_conversations' ) ) {
			ecomai_schedule_event( time(), 'daily', 'ecomai_cleanup_conversations' );
		}

		// Once a day: ask each provider in use for its models again, and work out whether a
		// chosen model was retired, has an end date, or is no longer listed.
		add_action( 'ecomai_model_health_check', array( $this, 'check_model_health' ) );
		if ( ! wp_next_scheduled( 'ecomai_model_health_check' ) ) {
			ecomai_schedule_event( time() + 10 * MINUTE_IN_SECONDS, 'daily', 'ecomai_model_health_check' );
		}

		// Auto-close inactive + idle conversations (every 5 minutes for faster cleanup).
		add_action( 'ecomai_close_inactive_conversations', array( $this->conversation, 'close_inactive_conversations' ) );
		$next = wp_next_scheduled( 'ecomai_close_inactive_conversations' );
		if ( $next ) {
			// Migrate from hourly to every-5-minutes schedule.
			$schedule = wp_get_schedule( 'ecomai_close_inactive_conversations' );
			if ( $schedule !== 'ecomai_every_five_minutes' ) {
				wp_clear_scheduled_hook( 'ecomai_close_inactive_conversations' );
				ecomai_schedule_event( time(), 'ecomai_every_five_minutes', 'ecomai_close_inactive_conversations' );
			}
		} else {
			ecomai_schedule_event( time(), 'ecomai_every_five_minutes', 'ecomai_close_inactive_conversations' );
		}

		// Close stale conversations every 5 minutes (heartbeat-based detection).
		// Catches "active" conversations where the browser was closed without
		// pagehide/beforeunload firing (common on mobile, crash, force quit).
		add_action( 'ecomai_close_stale_conversations', array( $this->conversation, 'close_stale_conversations' ) );
		// 2.10.18: one-time re-scoring of the moods saved under the old rules (planned by ECOMAI_DB_Migration::run()).
		add_action( ECOMAI_Sentiment::RESCORE_EVENT, array( 'ECOMAI_Sentiment', 'rescore_batch' ) );
		if ( ! wp_next_scheduled( 'ecomai_close_stale_conversations' ) ) {
			ecomai_schedule_event( time(), 'ecomai_every_five_minutes', 'ecomai_close_stale_conversations' );
		}

		// Site Content Sync.
		//
		// Live hooks: keep the synced rows in lockstep with the actual WP
		// posts. save_post fires whenever an admin edits a page (Block
		// Editor save, Quick Edit, REST update, WP-CLI `wp post update`,
		// etc.); before_delete_post fires before any delete path (trash
		// → empty trash, force-delete via WP-CLI). Both hooks run on
		// EVERY post save, so the on_save_post() handler does the
		// type-filter + autosave-skip cheaply at the top.
		add_action( 'save_post', array( $this->knowledge, 'on_save_post' ), 20, 2 );
		add_action( 'before_delete_post', array( $this->knowledge, 'on_before_delete_post' ) );

		// Privacy hooks.
		add_filter( 'wp_privacy_personal_data_exporters', array( $this, 'register_privacy_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( $this, 'register_privacy_eraser' ) );
		add_action( 'admin_init', array( $this, 'add_privacy_policy_text' ) );

	}

	/**
	 * Registers custom WP-Cron intervals.
	 *
	 * @param array $schedules Existing cron schedules.
	 * @return array Modified schedules.
	 */
	public function add_cron_intervals( $schedules ) {
		// The schedules are first requested on plugins_loaded (when the
		// events are scheduled), before translations may be loaded. The
		// labels are only shown in admin tools, so they are translated
		// once `init` has run and left in English before that.
		$translate = (bool) did_action( 'init' );
		$schedules['ecomai_every_five_minutes'] = array(
			'interval' => 300,
			'display'  => $translate ? __( 'Every 5 minutes', 'neoadaptive-ai-support' ) : 'Every 5 minutes',
		);
		return $schedules;
	}

	/**
	 * Loads plugin textdomain.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'neoadaptive-ai-support', false, dirname( ECOMAI_PLUGIN_BASENAME ) . '/languages' );
	}

	/**
	 * Work done on `init` (priority 11, after the translations are loaded): the administrators'
	 * capability.
	 */
	public function deferred_init() {
		self::ensure_admin_capability();
	}

	/**
	 * Bumped whenever upgrade() has new work to do within the same plugin
	 * version.
	 */
	const UPGRADE_REV = 1;

	/**
	 * Default customer texts, saved in English as written here. While a shop leaves them
	 * unchanged they are shown translated (see default_text_map()), so never translate these
	 * values themselves and never change them without keeping the old wording in the map.
	 */
	const DEFAULT_WELCOME_MESSAGE = "Hi there! I'm Aria, your AI assistant. How can I help you today?";
	const DEFAULT_BOT_ROLE        = 'Support Assistant';
	const DEFAULT_STARTERS        = array( 'What products do you offer?', 'Track my order', 'Return & refund policy', 'Contact support' );

	/**
	 * Default escalation keywords (English). While the shop keeps this list, the same words in
	 * the site's language are added to it (see ECOMAI_Escalation::get_trigger_keywords()).
	 */
	const DEFAULT_ESCALATION_KEYWORDS = array( 'human', 'agent', 'talk to someone', 'speak to', 'call me', 'urgent', 'emergency', 'problem with', 'issue with' );

	/**
	 * Options that hold knowledge-base content or other large values. They
	 * are read only when the assistant answers or on the plugin's own
	 * screens, so WordPress must not load them on every request of the site.
	 *
	 * @var string[]
	 */
	const LARGE_OPTIONS = array(
		'ecomai_knowledge_pages',
		'ecomai_knowledge_snippets',
		'ecomai_knowledge_documents',
		'ecomai_base_knowledge',
	);

	/**
	 * LARGE_OPTIONS plus the options added through the filter.
	 *
	 * @return string[]
	 */
	public static function large_options() {
		/**
		 * Options kept out of the options WordPress loads on every request.
		 *
		 * @param string[] $options Option names.
		 */
		return array_values( array_unique( array_map( 'strval', (array) apply_filters( 'ecomai_large_options', self::LARGE_OPTIONS ) ) ) );
	}

	/**
	 * Administrators handle conversations: make sure the role has the
	 * plugin's capability (idempotent).
	 *
	 * @return void
	 */
	public static function ensure_admin_capability() {
		$admin_role = get_role( 'administrator' );
		if ( $admin_role && ! $admin_role->has_cap( 'ecomai_handle_conversations' ) ) {
			$admin_role->add_cap( 'ecomai_handle_conversations' );
		}
	}

	/**
	 * Brings an existing site up to date after a plugin update: tables,
	 * columns and indexes, options added since the installed version, the
	 * agent role, and the autoload setting of the large options.
	 *
	 * Everything it calls is safe to run again.
	 *
	 * @return void
	 */
	public static function upgrade() {
		self::create_tables();
		self::set_default_options();
		self::ensure_admin_capability();
		require_once plugin_dir_path( __FILE__ ) . 'class-ecomai-db-migration.php';
		ECOMAI_DB_Migration::run();

		// Keep knowledge-base content out of the options loaded on every request.
		if ( function_exists( 'wp_set_option_autoload_values' ) ) {
			$autoload = array_fill_keys( self::large_options(), false );
			// Read on every request: must be autoloaded.
			$autoload[ ECOMAI_Legacy_Migration::FLAG ] = true;
			wp_set_option_autoload_values( $autoload );
		}

		update_option( 'ecomai_upgrade_rev', ECOMAI_VERSION . '.' . self::UPGRADE_REV, true );
	}

	/**
	 * Large options are created without autoload (WordPress 6.6+ asks this
	 * filter when an option is first saved).
	 *
	 * @param bool|null $autoload Autoload value chosen so far.
	 * @param string    $option   Option name.
	 * @return bool|null
	 */
	public static function filter_default_autoload( $autoload, $option ) {
		return in_array( $option, self::large_options(), true ) ? false : $autoload;
	}

	public static function activate() {
		// A site coming from the plugin's former name: move its data before the
		// new tables and default options are created.
		ECOMAI_Legacy_Migration::maybe_run();
		self::create_tables();
		self::set_default_options();
		self::ensure_admin_capability();
		// Run database migrations
		require_once plugin_dir_path( __FILE__ ) . 'class-ecomai-db-migration.php';
		ECOMAI_DB_Migration::run();
		update_option( 'ecomai_upgrade_rev', ECOMAI_VERSION . '.' . self::UPGRADE_REV, true );
		flush_rewrite_rules();
	}

	/**
	 * Plugin deactivation callback.
	 */
	/**
	 * Daily check of the chosen AI models (see ECOMAI_API_Handler::model_health()).
	 *
	 * @return void
	 */
	public function check_model_health() {
		if ( isset( $this->api ) && method_exists( $this->api, 'model_health' ) ) {
			$this->api->model_health( true );
		}
	}

	public static function deactivate() {
		// The plugin's own scheduled tasks. 
		foreach ( array( 'ecomai_cleanup_conversations', 'ecomai_close_inactive_conversations', 'ecomai_close_stale_conversations', 'ecomai_model_health_check' ) as $ecomai_hook ) {
			wp_clear_scheduled_hook( $ecomai_hook );
		}
		wp_clear_scheduled_hook( 'ecomai_sentiment_rescore' );
	}

	/**
	 * Migrates the database to add contact info columns.
	 * Adds user_name and user_phone columns if they don't exist.
	 */
	public static function migrate_add_contact_fields() {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		try {
			// Check if table exists first
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				ecomai_log( '[ECOMAI] Conversations table does not exist' );
				return;
			}

			// Check if columns already exist.
			$columns = $wpdb->get_col( "DESC {$table}", 0 );
			if ( ! is_array( $columns ) ) {
				ecomai_log( '[ECOMAI] Could not get table columns' );
				return;
			}

			$has_name = in_array( 'user_name', $columns, true );
			$has_phone = in_array( 'user_phone', $columns, true );

			if ( ! $has_name ) {
				$result = $wpdb->query( "ALTER TABLE {$table} ADD COLUMN user_name VARCHAR(200) NOT NULL DEFAULT '' AFTER user_email" );
				if ( $result === false ) {
					ecomai_log( '[ECOMAI] Failed to add user_name column: ' . $wpdb->last_error );
				}
			}

			if ( ! $has_phone ) {
				$result = $wpdb->query( "ALTER TABLE {$table} ADD COLUMN user_phone VARCHAR(20) NOT NULL DEFAULT '' AFTER user_name" );
				if ( $result === false ) {
					ecomai_log( '[ECOMAI] Failed to add user_phone column: ' . $wpdb->last_error );
				}
			}
		} catch ( Exception $e ) {
			ecomai_log( '[ECOMAI] Migration exception: ' . $e->getMessage() );
		}
	}

	/**
	 * Migrates the database to add satisfaction rating columns.
	 * Adds satisfaction_rating and satisfaction_feedback_date columns if they don't exist.
	 *
	 * @return void
	 */
	public static function migrate_add_satisfaction_columns() {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		try {
			// Check if table exists first
			if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) !== $table ) {
				ecomai_log( '[ECOMAI] Conversations table does not exist' );
				return;
			}

			// Check if columns already exist.
			$columns = $wpdb->get_col( "DESC {$table}", 0 );
			if ( ! is_array( $columns ) ) {
				ecomai_log( '[ECOMAI] Could not get table columns' );
				return;
			}

			$has_rating = in_array( 'satisfaction_rating', $columns, true );
			$has_feedback_date = in_array( 'satisfaction_feedback_date', $columns, true );

			if ( ! $has_rating ) {
				$result = $wpdb->query( "ALTER TABLE {$table} ADD COLUMN satisfaction_rating TINYINT(1) NOT NULL DEFAULT 0" );
				if ( $result === false ) {
					ecomai_log( '[ECOMAI] Failed to add satisfaction_rating column: ' . $wpdb->last_error );
				}
			}

			if ( ! $has_feedback_date ) {
				$result = $wpdb->query( "ALTER TABLE {$table} ADD COLUMN satisfaction_feedback_date DATETIME NULL AFTER satisfaction_rating" );
				if ( $result === false ) {
					ecomai_log( '[ECOMAI] Failed to add satisfaction_feedback_date column: ' . $wpdb->last_error );
				}
			}
		} catch ( Exception $e ) {
			ecomai_log( '[ECOMAI] Satisfaction migration exception: ' . $e->getMessage() );
		}
	}

	/**
	 * Creates custom DB tables.
	 */
	public static function create_tables() {
		global $wpdb;
		$charset_collate = $wpdb->get_charset_collate();

		// Create conversations table
		$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$sql = "CREATE TABLE {$conversations_table} (
			id                          BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			session_id                  VARCHAR(64)         NOT NULL,
			user_id                     BIGINT(20) UNSIGNED NOT NULL DEFAULT 0,
			user_email                  VARCHAR(200)        NOT NULL DEFAULT '',
			user_name                   VARCHAR(200)        NOT NULL DEFAULT '',
			user_phone                  VARCHAR(20)         NOT NULL DEFAULT '',
			user_ip_hash                VARCHAR(64)         NOT NULL DEFAULT '',
			messages                    LONGTEXT            NOT NULL,
			status                      VARCHAR(20)         NOT NULL DEFAULT 'active',
			escalated                   TINYINT(1)          NOT NULL DEFAULT 0,
			satisfaction_rating         TINYINT(1)          NOT NULL DEFAULT 0,
			satisfaction_feedback_date  DATETIME            NULL,
			message_count               INT(11)             NOT NULL DEFAULT 0,
			started_at                  DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			updated_at                  DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
			PRIMARY KEY  (id),
			KEY session_id (session_id),
			KEY user_id    (user_id),
			KEY status     (status),
			KEY escalated  (escalated),
			KEY satisfaction_rating (satisfaction_rating)
		) {$charset_collate};";

		// Create agent sessions table
		$agent_sessions_table = esc_sql( $wpdb->prefix . 'ecomai_agent_sessions' );
		$sql .= "CREATE TABLE {$agent_sessions_table} (
			id               BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			conversation_id  BIGINT(20) UNSIGNED NOT NULL,
			session_id       VARCHAR(64)         NOT NULL,
			agent_id         BIGINT(20) UNSIGNED NOT NULL,
			agent_name       VARCHAR(200)        NOT NULL DEFAULT '',
			agent_email      VARCHAR(200)        NOT NULL DEFAULT '',
			taken_over_at    DATETIME            NOT NULL DEFAULT CURRENT_TIMESTAMP,
			handed_back_at   DATETIME,
			closed_at        DATETIME,
			status           VARCHAR(20)         NOT NULL DEFAULT 'active',
			PRIMARY KEY  (id),
			KEY conversation_id (conversation_id),
			KEY session_id      (session_id),
			KEY agent_id        (agent_id),
			KEY status          (status)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );

	}

	/**
	 * Sets default plugin options on first activation.
	 */
	public static function set_default_options() {
		$defaults = array(
			'ecomai_bot_name'              => 'Aria',
			// Customer texts are saved in English, as the plugin wrote them, and shown in the
			// visitor's language while they are unchanged: see customer_text().
			'ecomai_bot_role'              => self::DEFAULT_BOT_ROLE,
			'ecomai_personality_tone'      => 'friendly',
			'ecomai_welcome_message'       => self::DEFAULT_WELCOME_MESSAGE,
			'ecomai_provider'              => 'openai',
			'ecomai_model'                 => ECOMAI_API_Handler::BUILT_IN_DEFAULT_MODELS['openai'],
			'ecomai_temperature'           => 0.7,
			'ecomai_max_tokens'            => 1024,
			'ecomai_timeout'               => 30,
			'ecomai_widget_position'       => 'bottom-right',
			'ecomai_theme'                 => 'light',
			'ecomai_primary_color'         => '#6366f1',
			'ecomai_secondary_color'       => '#8b5cf6',
			'ecomai_bg_color'              => '#ffffff',
			'ecomai_text_color'            => '#1f2937',
			'ecomai_border_radius'         => 'rounded',
			'ecomai_animation'             => 'slide',
			'ecomai_rate_limit'            => 20,
			'ecomai_max_turns'             => 50,
			'ecomai_escalate_on_frustrated' => 0,
			'ecomai_escalation_keep_helping' => 1,
			'ecomai_order_agent_enabled'   => 1,
			'ecomai_wc_sync_enabled'       => 1,
			'ecomai_gdpr_hash_ip'          => 1,
			'ecomai_data_retention_days'   => 90,
			'ecomai_powered_by_text'       => 'Powered by NeoAdaptive AI Support',
			'ecomai_powered_by_show'       => 0, // credits are opt-in (WordPress.org guideline 10)
			'ecomai_ai_notice_show'        => 1,
			'ecomai_show_sources'          => 1, // links to the pages an answer came from // EU AI Act, Article 50: tell visitors they are talking to an AI
			'ecomai_ask_product_button'    => 1, // "Ask about this product" button on product pages
			'ecomai_custom_fields_in_answers' => 1, // ACF fields of pages and products read by the AI
			'ecomai_reviews_in_answers'    => 1, // product ratings and review excerpts read by the AI
			'ecomai_inject_globally'       => 1,
			// The chat is shown on the checkout page unless the admin switches it off.
			'ecomai_show_on_checkout'      => 1,
			'ecomai_response_language'     => 'auto',
			'ecomai_conversation_starters' => wp_json_encode( self::DEFAULT_STARTERS ),
			'ecomai_system_prompt'         => 'You are {bot_name}, a helpful AI assistant for {site_name}. Today is {current_date}. You help customers with product information, orders, and support. Be concise, friendly, and professional.',
			'ecomai_escalation_email'      => get_option( 'admin_email' ),
			'ecomai_font_family'           => 'system-ui',
			'ecomai_widget_width'          => 380,
			'ecomai_widget_height'         => 520,
			'ecomai_avatar_type'           => 'initials',
			// Read on every page that shows the widget: stored so that each read
			// does not cost a query for a missing option.
			'ecomai_avatar_url'            => '',
			'ecomai_product_category'      => '',
			'ecomai_product_cache_version' => 0,
			'ecomai_avatar_initials'       => 'AI',
			'ecomai_escalation_keywords'   => wp_json_encode( self::DEFAULT_ESCALATION_KEYWORDS ),
			'ecomai_notification_sound_enabled' => 1,
			'ecomai_email_transcript_enabled' => 1,
			'ecomai_read_receipts_enabled'  => 1,
			// Colours of the dashboard charts.
			'ecomai_chart_trend_positive_color'    => '#6366f1',
			'ecomai_chart_trend_escalation_color'  => '#f43f5e',
			'ecomai_chart_heatmap_hourly_colors'   => wp_json_encode( array( '#c7d2fe', '#a5b4fc', '#818cf8', '#6366f1', '#4f46e5' ) ),
			// Footer text color (manual override). Empty = use the
			// dynamic luminance-based default computed from --ecomai-bg.
			// Format: '#RRGGBB' or empty.
			'ecomai_footer_text_color'               => '',
			// Escalation master switch.
			//
			// Single global toggle that disables every escalation pathway when
			// set to 0: keyword matching, frustration auto-escalation, max-
			// turns auto-escalation, and any hand-over started through a hook. The
			// AI just continues responding without ever transferring to a
			// human. Default ON (1) for backward compat — existing installs
			// keep their current escalation behavior; admins must explicitly
			// flip it off to suppress.
			'ecomai_escalation_enabled'              => 1,

			// Site Content Sync.
			//
			// ecomai_pages_sync_enabled: master switch (default ON because
			//   the value of having the AI know what's on the site is
			//   universal — every store benefits, no abuse vector since
			//   only published content with admin already-public is read).
			// ecomai_pages_sync_post_types: JSON array of post type slugs.
			//   Default ['page'] only — admin opts into 'post' or any CPT
			//   via the checklist in the admin UI. 'product' is hard-
			//   excluded by get_synced_post_types() regardless.
			// ecomai_pages_sync_max_chars: threshold for inline vs link mode.
			//   Pages < this value get full content inlined; pages ≥ this
			//   value render as title + URL + 200-char excerpt only. 1500
			//   default fits typical FAQ / shipping policy / contact pages
			//   inline while keeping novel-length blog posts as links.
			// ecomai_pages_sync_last_run: GMT timestamp of last bulk sync run
			//   (cron OR manual button). Stamped by sync_site_pages().
			//   Empty until the first sync runs.
			'ecomai_pages_sync_enabled'              => 1,
			'ecomai_pages_sync_post_types'           => wp_json_encode( array( 'page' ) ),
			'ecomai_pages_sync_max_chars'            => 1500,
			'ecomai_pages_sync_last_run'             => '',
		);

		foreach ( $defaults as $key => $value ) {
			if ( get_option( $key ) === false ) {
				update_option( $key, $value );
			}
		}
	}

	/**
	 * Customer texts of a setting as the plugin first saves them (English), each with its
	 * translation in the current language. A saved value equal to one of these keys was never
	 * changed by the shop, so it is shown translated; anything else is the shop's own text.
	 *
	 * @param string $option Option name.
	 * @return array English text => translated text.
	 */
	public static function default_text_map( $option ) {
		switch ( $option ) {
			case 'ecomai_welcome_message':
				return array(
					self::DEFAULT_WELCOME_MESSAGE   => __( "Hi there! I'm Aria, your AI assistant. How can I help you today?", 'neoadaptive-ai-support' ),
					// The widget's fallback in earlier versions.
					'Hi! How can I help you today?' => __( 'Hi! How can I help you today?', 'neoadaptive-ai-support' ),
				);
			case 'ecomai_bot_role':
				return array(
					/* translators: the assistant's role, shown under its name in the chat header. */
					self::DEFAULT_BOT_ROLE => __( 'Support Assistant', 'neoadaptive-ai-support' ),
				);
			case 'ecomai_conversation_starters':
				return array(
					/* translators: a conversation starter button in the chat. */
					'What products do you offer?' => __( 'What products do you offer?', 'neoadaptive-ai-support' ),
					'Track my order'              => __( 'Track my order', 'neoadaptive-ai-support' ),
					/* translators: a conversation starter button in the chat. */
					'Return & refund policy'      => __( 'Return & refund policy', 'neoadaptive-ai-support' ),
					'Contact support'             => __( 'Contact support', 'neoadaptive-ai-support' ),
				);
		}
		return array();
	}

	/**
	 * An amount written as the shop writes prices (WooCommerce's currency, its position, the
	 * thousands and decimal separators and the number of decimals), as plain text for messages
	 * and e-mails. Without WooCommerce: the symbol and a number in the site's language format.
	 *
	 * @param float|string $amount   Amount.
	 * @param string       $currency Currency symbol, used only without WooCommerce.
	 * @return string
	 */
	public static function price_text( $amount, $currency = '' ) {
		if ( function_exists( 'wc_price' ) ) {
			return trim( html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' ) );
		}
		return $currency . number_format_i18n( (float) $amount, 2 );
	}

	/**
	 * A setting's text in the current language when it is still the plugin's default.
	 *
	 * @param string $option Option name (see default_text_map()).
	 * @param string $value  Saved text.
	 * @return string The translation of the default, or $value unchanged.
	 */
	public static function localize_default_text( $option, $value ) {
		$map = self::default_text_map( $option );
		$key = trim( str_replace( array( '’', "\r\n" ), array( "'", "\n" ), (string) $value ) );
		return isset( $map[ $key ] ) ? $map[ $key ] : (string) $value;
	}

	/**
	 * The text a customer sees for a setting: the shop's own text, or, while it is unchanged
	 * (or was never saved), the plugin's default in the current language — the site's, or on
	 * a WPML / Polylang shop the language of the page.
	 *
	 * @param string $option ecomai_welcome_message or ecomai_bot_role.
	 * @return string
	 */
	public static function customer_text( $option ) {
		$value = get_option( $option, false );
		if ( false === $value || null === $value ) {
			$map = self::default_text_map( $option );
			return (string) reset( $map );
		}
		return self::localize_default_text( $option, $value );
	}

	/**
	 * The conversation starters a customer sees, the default ones in the current language.
	 *
	 * @return array Starters (strings, or arrays with a 'text').
	 */
	public static function customer_starters() {
		$raw      = get_option( 'ecomai_conversation_starters', false );
		$starters = false === $raw ? self::DEFAULT_STARTERS : json_decode( (string) $raw, true );
		if ( ! is_array( $starters ) ) {
			return array();
		}
		foreach ( $starters as $i => $starter ) {
			if ( is_array( $starter ) && isset( $starter['text'] ) ) {
				$starters[ $i ]['text'] = self::localize_default_text( 'ecomai_conversation_starters', $starter['text'] );
			} elseif ( is_string( $starter ) ) {
				$starters[ $i ] = self::localize_default_text( 'ecomai_conversation_starters', $starter );
			}
		}
		return $starters;
	}

	/**
	 * After the settings are saved: a default text the admin saw translated and left as it was
	 * is stored again as the plugin's English text, so it keeps following each visitor's
	 * language. A text the admin changed is kept as typed.
	 *
	 * @return void
	 */
	public static function keep_default_texts_recognisable() {
		foreach ( array( 'ecomai_welcome_message', 'ecomai_bot_role' ) as $option ) {
			$value = get_option( $option, false );
			if ( ! is_string( $value ) ) {
				continue;
			}
			$english = array_search( trim( str_replace( "\r\n", "\n", $value ) ), self::default_text_map( $option ), true );
			if ( false !== $english && $english !== $value ) {
				update_option( $option, $english );
			}
		}
		$starters = json_decode( (string) get_option( 'ecomai_conversation_starters', '' ), true );
		if ( is_array( $starters ) ) {
			$map     = self::default_text_map( 'ecomai_conversation_starters' );
			$changed = false;
			foreach ( $starters as $i => $starter ) {
				$english = is_string( $starter ) ? array_search( trim( $starter ), $map, true ) : false;
				if ( false !== $english && $english !== $starter ) {
					$starters[ $i ] = $english;
					$changed        = true;
				}
			}
			if ( $changed ) {
				update_option( 'ecomai_conversation_starters', wp_json_encode( array_values( $starters ) ) );
			}
		}
	}

	/**
	 * Cleans the page context sent by the chat widget with a message.
	 *
	 * Text values are sanitised, the page address is kept as an address, and
	 * the keys this class sets itself later in the request are dropped so
	 * that a visitor cannot supply them.
	 *
	 * @param mixed $raw Unslashed `context` request value.
	 * @return array
	 */
	/**
	 * Cuts a visitor's message to a reasonable length before it is stored and sent to the AI provider.
	 *
	 * Every message is paid for by the shop, and the history is sent again with each later message, so
	 * an unlimited message is an unlimited bill. 4,000 characters is several long paragraphs.
	 *
	 * @param string $message Message as received.
	 * @return string
	 */
	public static function limit_message_length( $message ) {
		/**
		 * Filter the longest message a visitor can send, in characters (0 = no limit).
		 *
		 * @param int $max Default 4000.
		 */
		$max     = (int) apply_filters( 'ecomai_max_message_length', 4000 );
		$message = (string) $message;
		if ( $max <= 0 ) {
			return $message;
		}
		return function_exists( 'mb_substr' ) ? mb_substr( $message, 0, $max ) : substr( $message, 0, $max );
	}

	/**
	 * On a multilingual shop, tells the AI which language version the visitor is on, so it keeps to
	 * the product names and links of that version.
	 *
	 * @param array $context Page context (lang).
	 * @return string
	 */
	public static function shop_language_note( $context ) {
		$lang = sanitize_key( (string) ( $context['lang'] ?? '' ) );
		if ( '' === $lang || '' === ECOMAI_Multilingual::plugin() ) {
			return '';
		}
		return "\n\n## Shop Language Version\nThe visitor is on the " . ECOMAI_Multilingual::language_name( $lang ) . " version of the shop. The products and links above are from that version: use these names and links, not those of another language version.\n";
	}

	/**
	 * Tells the AI which product page the visitor is on, so "this product" or "it" is understood.
	 *
	 * @param array $context Page context (type, product_id).
	 * @return string Prompt lines, or '' when the visitor is not on a published product page.
	 */
	public function viewed_product_note( $context ) {
		if ( empty( $context['product_id'] ) || 'product' !== ( $context['type'] ?? '' ) || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$product = wc_get_product( absint( $context['product_id'] ) );
		if ( ! $product || 'publish' !== $product->get_status() ) {
			return '';
		}
		return "\n\n## Product Page\nThe visitor is on the page of \"" . wp_strip_all_tags( $product->get_name() ) . "\". When they write \"this product\", \"it\" or ask without naming a product, they mean this one: answer about it first, from its details above.\n";
	}

	private static function sanitize_client_context( $raw ) {
		if ( ! is_array( $raw ) ) {
			return array();
		}
		// Only the keys the chat window is known to send are read; anything else is dropped, so a
		// visitor can never set a value the server computes. The keys the server sets itself are
		// refused whatever the filter returns.
		$allowed = array( 'type', 'product_id', 'category', 'page_title', 'page_url', 'lang' );
		/**
		 * Filters the context keys accepted from the chat window, on top of the built-in ones.
		 *
		 * @param string[] $keys Extra keys.
		 */
		$extra   = array_filter( array_map( 'sanitize_key', array_filter( (array) apply_filters( 'ecomai_client_context_keys', array() ), 'is_string' ) ) );
		$allowed = array_diff( array_merge( $allowed, $extra ), array( 'session_id', 'user_message', 'user_email', 'user_id' ) );
		$clean   = array();
		foreach ( $raw as $key => $value ) {
			$key = sanitize_key( $key );
			if ( '' === $key || ! in_array( $key, $allowed, true ) ) {
				continue;
			}
			if ( 'page_url' === $key ) {
				$clean[ $key ] = is_scalar( $value ) ? esc_url_raw( (string) $value ) : '';
			} elseif ( is_array( $value ) ) {
				// Keys too, at every depth (map_deep() cleans values only), and no deeper than 3 levels.
				$clean[ $key ] = self::sanitize_context_array( $value, 1 );
			} elseif ( is_scalar( $value ) ) {
				$clean[ $key ] = sanitize_text_field( (string) $value );
			}
		}
		return $clean;
	}

	/**
	 * Cleans a nested context value: keys with sanitize_key(), text with sanitize_text_field().
	 *
	 * @param array $value Raw array.
	 * @param int   $depth Current depth.
	 * @return array
	 */
	private static function sanitize_context_array( $value, $depth ) {
		$out = array();
		if ( $depth > 3 ) {
			return $out;
		}
		foreach ( (array) $value as $k => $v ) {
			$k = is_int( $k ) ? $k : sanitize_key( (string) $k );
			if ( '' === $k ) {
				continue;
			}
			if ( is_array( $v ) ) {
				$out[ $k ] = self::sanitize_context_array( $v, $depth + 1 );
			} elseif ( is_scalar( $v ) ) {
				$out[ $k ] = sanitize_text_field( (string) $v );
			}
		}
		return $out;
	}

	/**
	 * A fresh security token for the chat. A page kept by a cache plugin or a CDN can carry a token older
	 * than WordPress accepts (12 to 24 hours); the chat asks for a new one here, an address no cache
	 * keeps. A token is not a secret: it only proves a request comes from a page of this site.
	 *
	 * @return void
	 */
	public function handle_fresh_nonce() {
		nocache_headers();
		wp_send_json_success( array( 'nonce' => wp_create_nonce( 'ecomai_nonce' ), 'at' => time() ) );
	}

	/**
	 * A new chat session id for a browser that has none (or holds one this site did not issue).
	 * The id is signed by the site (ecomai_new_session_id()) and nothing is stored until the first
	 * message, so asking for one creates no data. Never cached.
	 *
	 * @return void
	 */
	public function handle_new_session() {
		nocache_headers();
		wp_send_json_success( array( 'session_id' => ecomai_new_session_id() ) );
	}

	/**
	 * Handles AJAX message.
	 */
	public function handle_ajax_message() {
		// Use lenient nonce check so we return proper JSON on failure
		// instead of wp_die() which outputs non-JSON and triggers
		// "I'm having trouble connecting" on the frontend.
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ecomai_nonce' ) ) {
			wp_send_json_error( array(
				'message'       => __( 'Your session has expired. Please refresh the page to continue chatting.', 'neoadaptive-ai-support' ),
				'nonce_expired' => true,
			) );
		}

		$message    = isset( $_POST['message'] ) ? self::limit_message_length( sanitize_textarea_field( wp_unslash( $_POST['message'] ) ) ) : '';
		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		// No session yet, or an id this site did not issue: the conversation starts under a new
		// id, which the answer carries back to the chat.
		if ( '' === $session_id ) {
			$session_id = ecomai_new_session_id();
		}
		$context    = isset( $_POST['context'] ) ? self::sanitize_client_context( wp_unslash( $_POST['context'] ) ) : array(); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- cleaned field by field in sanitize_client_context().
		self::note_visitor_page_language( $context );
		/**
		 * Filters the visitor's message as it arrived, before anything is done with it.
		 *
		 * @param string $message    Message.
		 * @param string $session_id Session id.
		 */
		$message = (string) apply_filters( 'ecomai_incoming_message', $message, $session_id );
		/**
		 * Context of a message sent by the chat window (the request's nonce is already checked).
		 *
		 * @param array  $context    Page context sent by the widget, cleaned.
		 * @param string $session_id Session id.
		 */
		$context = (array) apply_filters( 'ecomai_ajax_message_context', $context, $session_id );

		ecomai_log( '[ECOMAI DEBUG] handle_ajax_message called. Session: ' . substr( $session_id, 0, 10 ) . '...' );

		if ( empty( $message ) ) {
			wp_send_json_error( array( 'message' => __( 'Message cannot be empty.', 'neoadaptive-ai-support' ) ) );
		}

		// Conversation lookup MUST happen before the rate-limit
		// gate. A live customer↔agent conversation must never be cut off by the
		// system, regardless of message frequency or duration. The rate-limit
		// gate below is now conditionally skipped when the conversation is in
		// handover (status='with_agent' or 'escalated') OR has an active agent
		// session. The rate-limit only protects AI-driven conversations from
		// abuse, which is its only legitimate purpose.
		$conversation = $this->conversation->get_by_session( $session_id );
		if ( $conversation ) {
			ecomai_log( '[ECOMAI DEBUG] Conversation found. ID: ' . $conversation['id'] . ', Status: ' . $conversation['status'] );
		} else {
			ecomai_log( '[ECOMAI DEBUG] No conversation found for session' );
		}

		// Check if user is blocked
		if ( $conversation && $conversation['status'] === 'blocked' ) {
			ecomai_log( '[ECOMAI] User blocked - conversation ' . $conversation['id'] . ' has status blocked' );
			wp_send_json_error( array(
				'message' => __( 'You have been blocked from using this service. Please contact support if you believe this is an error.', 'neoadaptive-ai-support' )
			) );
		}

		// A closed conversation the customer writes to is opened again: after the stale detector or
		// the inactivity cron, and after a member of the team closed it. The customer is never left
		// writing into a closed conversation: the assistant answers, and asking for a person again
		// goes through the normal hand-over (see ECOMAI_Conversation::reopen_closed()). The chat
		// window is told, so it stops showing the conversation as ended.
		$reopened = array();
		if ( $conversation && $conversation['status'] === 'closed' ) {
			$this->conversation->reopen_closed( $session_id );
			$conversation = $this->conversation->get_by_session( $session_id );
			$reopened     = array(
				'reopened'            => true,
				'conversation_status' => 'active',
			);
		}

		// Reactivate idle conversations — user came back.
		if ( $conversation && $conversation['status'] === 'idle' ) {
			$this->conversation->reactivate_if_idle( $session_id );
			// Refresh the conversation data after reactivation.
			$conversation = $this->conversation->get_by_session( $session_id );
			ecomai_log( '[ECOMAI] Reactivated idle conversation: ' . $session_id );
		}

		// Check if conversation has an active agent session
		$has_active_agent = $this->has_active_agent_session( $session_id );
		ecomai_log( '[ECOMAI DEBUG] has_active_agent_session result: ' . ( $has_active_agent ? 'TRUE (agent handling)' : 'FALSE (bot handling)' ) );

		// rate-limit gate is conditionally skipped when the
		// conversation is in active handover. Two trigger conditions:
		//   (a) status is 'with_agent' or 'escalated' (DB-recorded handover)
		//   (b) has_active_agent_session() returns true (live agent row exists)
		// Either signals "this is a human↔human conversation" — the rate-limit
		// must not apply. Per user guidance: "this is a conversation going on
		// between two humans and it shouldn't be stopped by anything in the
		// system. So it could be as long as it takes."
		$in_handover_status = $conversation && in_array( $conversation['status'], array( 'with_agent', 'escalated' ), true );

		// Per-address + site-wide guard The
		// widget nonce is the same for every logged-out visitor and can be
		// read from any page, so on its own it does not stop a script.
		if ( ! $has_active_agent && ! ECOMAI_Rate_Guard::allow( 'message' ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many messages. Please wait a moment.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! $in_handover_status && ! $has_active_agent ) {
			if ( ! $this->check_rate_limit( $session_id ) ) {
				wp_send_json_error( array( 'message' => __( 'Too many messages. Please wait a moment.', 'neoadaptive-ai-support' ) ) );
			}
		}

		if ( $has_active_agent ) {
			// If agent is handling, just save the message to the conversation
			// Don't send to AI - agent will respond
			ecomai_log( '[ECOMAI DEBUG] Agent is handling - saving message only' );
			$this->save_customer_message( $session_id, $message );
			global $wpdb;
			$active_agent = null;
			if ( $conversation && ! empty( $conversation['id'] ) ) {
				$active_agent = $wpdb->get_row( $wpdb->prepare(
					"SELECT agent_name, agent_email FROM {$wpdb->prefix}ecomai_agent_sessions WHERE conversation_id = %d AND status = 'active' ORDER BY id DESC LIMIT 1",
					(int) $conversation['id']
				) );
			}
			// Return empty reply - message was already rendered on client side
			// Don't send an AI reply, but do return the handover state so the
			// frontend can show an explicit "agent is connected" status instead
			// of looking like the bot silently stopped responding.
			wp_send_json_success( array(
				'reply'               => '',
				'chips'               => array(),
				'escalated'           => false,
				'session_id'          => $session_id,
				'conversation_status' => 'with_agent',
				'agent_name'          => $active_agent && ! empty( $active_agent->agent_name ) ? $active_agent->agent_name : '',
				// The agent's e-mail address is not sent to visitors.
				'agent_email'         => '',
				'last_read_at'        => $this->conversation->get_last_read_at( $session_id ),
			) );
			return;
		}

		// Escalated conversations must not receive AI replies.
		// Once status='escalated' is set (by handle_mark_escalated() after the
		// contact form is submitted), the customer is waiting for a human agent. The AI must
		// stay silent until either (a) an agent takes over,
		// (b) an agent hands back to the bot (which flips status→'active'),
		// or (c) the conversation is closed. Without this guard, any message
		// the customer types mid-wait (e.g. "Bonjour!", "anyone there?", a
		// follow-up question) was being processed by the AI, whose reply
		// looked like a takeover ("How may I help?") and — before Fix #1 in
		// this release — also silently reverted status back to 'active' via
		// conversation->save()'s protected-statuses omission. Fix #1 fixed
		// the revert; this guard fixes the "AI keeps talking to an escalated
		// customer" symptom that triggered the user report in the first
		// place (screenshot showed: urgence → form → Bonjour! → AI replied
		// "how may I help?" → later "You have been connected with the first agent").
		// A customer who asked for a person and is still waiting is never left without an
		// answer (they used to be: the message was stored and nothing came back, however many
		// times they wrote). Asking for a person again gets the state of the request: whether
		// the team is there, or when it is back. Anything else is answered by the assistant,
		// which is told that a person has been asked for, unless the shop switched that off.
		$this->waiting_for_agent = false;
		if ( $conversation && $conversation['status'] === 'escalated' ) {
			/**
			 * Whether the assistant keeps answering a customer who is waiting for a person.
			 *
			 * @param bool   $keep       Default: the "ecomai_escalation_keep_helping" option (on).
			 * @param string $session_id Chat session.
			 */
			$keep_helping = (bool) apply_filters( 'ecomai_escalation_keep_helping', (bool) get_option( 'ecomai_escalation_keep_helping', 1 ), $session_id );
			$asks_again   = $this->escalation && $this->escalation->has_trigger_signal( $message );
			$note_key     = 'ecomai_wait_note_' . md5( $session_id );
			$note_due     = ! get_transient( $note_key );

			if ( $asks_again || ! $keep_helping ) {
				ecomai_log( '[ECOMAI] Conversation escalated, awaiting agent takeover — answering with the state of the request' );
				$this->save_customer_message( $session_id, $message );
				$wait_reply = '';
				if ( $this->escalation && ( $asks_again || $note_due ) ) {
					$wait_reply = $this->in_customer_language( function () use ( $keep_helping ) {
						return $this->escalation->waiting_message( $keep_helping );
					} );
					$this->save_assistant_note( $session_id, $wait_reply );
					set_transient( $note_key, time(), 10 * MINUTE_IN_SECONDS );
				}
				// "escalated" stays true only when there is nothing to show, as before: with a reply,
				// the chat window must show it once and not announce the handoff a second time.
				// server_timestamp lets the window skip this same reply when it next polls.
				wp_send_json_success( array(
					'reply'            => $wait_reply,
					'chips'            => array(),
					'escalated'        => '' === $wait_reply,
					'waiting'          => true,
					'session_id'       => $session_id,
					'server_timestamp' => time(),
					'last_read_at'     => $this->conversation->get_last_read_at( $session_id ),
				) );
				return;
			}

			ecomai_log( '[ECOMAI] Conversation escalated, awaiting agent takeover — the assistant keeps answering' );
			$this->waiting_for_agent = true;
		}

		/**
		 * A visitor's message is being answered.
		 *
		 * @param string $session_id Session id.
		 */
		do_action( 'ecomai_message_received', $session_id );

		/**
		 * Lets a hook answer a message before the assistant does. Return the answer (an array
		 * sent to the widget) or null to let the assistant answer.
		 *
		 * @param array|null $answer     Null.
		 * @param string     $message    Visitor's message.
		 * @param string     $session_id Session id.
		 * @param array      $context    Page context sent by the widget.
		 */
		$hooked_answer = apply_filters( 'ecomai_pre_answer', null, $message, $session_id, $context );
		if ( is_array( $hooked_answer ) ) {
			$this->save_customer_message( $session_id, $message );
			/**
			 * A hook answered the message itself, and the visitor's message is saved: the
			 * hook saves what it said.
			 *
			 * @param string $session_id Session id.
			 * @param array  $answer     The answer.
			 */
			do_action( 'ecomai_pre_answer_saved', $session_id, $hooked_answer );
			wp_send_json_success( array_merge( $hooked_answer, $reopened, array(
				'session_id'       => $session_id,
				'server_timestamp' => time(),
				'last_read_at'     => $this->conversation->get_last_read_at( $session_id ),
			) ) );
			return;
		}

		ecomai_log( '[ECOMAI DEBUG] Processing message with AI' );
		$response = $this->process_message( $message, $session_id, $context );
		ecomai_log( '[ECOMAI DEBUG] process_message returned. Reply length: ' . strlen( $response['reply'] ?? '' ) );

		// Include server timestamp so frontend uses the same clock for dedup.
		// last_read_at: process_message() calls mark_read() right after producing the
		// AI reply (the AI reply IS the read signal), so this returns the freshly-bumped
		// value — exactly what the chat widget needs to flip ✓ → ✓✓ on prior user bubbles.
		wp_send_json_success( array_merge( $response, $reopened, array(
			'session_id'       => $session_id,
			'server_timestamp' => time(),
			'last_read_at'     => $this->conversation->get_last_read_at( $session_id ),
		) ) );
	}

	/**
	 * Handles AJAX order lookup.
	 */
	public function handle_order_lookup() {
		check_ajax_referer( 'ecomai_nonce', 'nonce' );

		if ( ! get_option( 'ecomai_order_agent_enabled' ) ) {
			wp_send_json_error( array( 'message' => __( 'Order lookup is disabled.', 'neoadaptive-ai-support' ) ) );
		}

		$email    = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;

		if ( ! $email || ! $order_id ) {
			wp_send_json_error( array( 'message' => __( 'Email and order ID are required.', 'neoadaptive-ai-support' ) ) );
		}

		// A few lookups per address: order numbers follow one another, so an
		// unlimited endpoint would let someone who knows a customer's e-mail
		// address try every number.
		if ( ! ECOMAI_Rate_Guard::allow( 'order_lookup', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes and try again.', 'neoadaptive-ai-support' ) ), 429 );
		}

		$result = $this->order_agent->lookup_order( $order_id, $email );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * AJAX handler: mark conversation as idle (user left page / closed tab).
	 *
	 * This does NOT fully close the conversation. It updates the status to
	 * "idle" so the dashboard correctly reflects that the user is no longer
	 * actively present. If the user returns (same session ID in localStorage),
	 * the conversation will be reactivated on their next message.
	 *
	 * Sent via navigator.sendBeacon on pagehide / beforeunload / visibilitychange.
	 */
	public function handle_mark_idle() {
		// sendBeacon POSTs with Content-Type: application/x-www-form-urlencoded
		// WordPress can still read $_POST but nonce check needs to be lenient
		// because sendBeacon doesn't send cookies in some browsers.
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ecomai_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid nonce.', 'neoadaptive-ai-support' ) ) );
		}

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		if ( ! $session_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing session ID.', 'neoadaptive-ai-support' ) ) );
		}

		$this->conversation->mark_idle( $session_id );

		wp_send_json_success();
	}

	/**
	 * AJAX handler: reactivate an idle conversation (user came back to tab).
	 */
	public function handle_reactivate_conversation() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ecomai_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid nonce.', 'neoadaptive-ai-support' ) ) );
		}

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		if ( ! $session_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing session ID.', 'neoadaptive-ai-support' ) ) );
		}

		$conversation = $this->conversation->get_by_session( $session_id );

		if ( ! $conversation ) {
			wp_send_json_success( array( 'status' => 'active' ) );
			return;
		}

		$status = $conversation['status'];

		// Reactivate idle conversations.
		if ( 'idle' === $status ) {
			$this->conversation->reactivate_if_idle( $session_id );
			$status = 'active';
		}

		// Reactivate closed conversations (auto-closed by stale detector or inactivity cron). One a
		// member of the team closed stays closed until the customer writes again: coming back to
		// the tab is not a new question, and the team would see it reopen with nothing to answer.
		if ( 'closed' === $status && ! ECOMAI_Conversation::closed_by_team( $conversation ) ) {
			$this->conversation->reopen_closed( $session_id );
			$status = 'active';
		}

		wp_send_json_success( array( 'status' => $status ) );
	}

	/**
	 * Handles AJAX contact form submission for escalations.
	 */
	public function handle_submit_contact_form() {
		check_ajax_referer( 'ecomai_nonce', 'nonce' );

		// Each submission notifies the team: a handful per address is plenty.
		if ( ! ECOMAI_Rate_Guard::allow( 'contact_form', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes and try again.', 'neoadaptive-ai-support' ) ), 429 );
		}

		try {
			$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
			$name       = isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '';
			$email      = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';
			// A phone number is digits and a little punctuation: anything else (quotes, markup) is dropped at the door.
			$phone      = isset( $_POST['phone'] ) ? substr( preg_replace( '/[^0-9+().\- ]/', '', sanitize_text_field( wp_unslash( $_POST['phone'] ) ) ), 0, 20 ) : '';
			// What the customer needs, in their own words, and the order it is about: asked before the
			// handoff so the person who picks it up does not have to open with "what is your request?".
			$need       = isset( $_POST['need'] ) ? trim( substr( sanitize_textarea_field( wp_unslash( $_POST['need'] ) ), 0, 600 ) ) : '';
			$order_ref  = isset( $_POST['order_ref'] ) ? substr( preg_replace( '/[^A-Za-z0-9#\-_\/ ]/', '', sanitize_text_field( wp_unslash( $_POST['order_ref'] ) ) ), 0, 40 ) : '';
			$order_ref  = trim( $order_ref );

			// Validate required fields.
			if ( ! $session_id ) {
				wp_send_json_error( array( 'message' => __( 'Session ID is required.', 'neoadaptive-ai-support' ) ) );
				return;
			}
			if ( ! $name || strlen( $name ) < 2 ) {
				wp_send_json_error( array( 'message' => __( 'Name is required and must be at least 2 characters.', 'neoadaptive-ai-support' ) ) );
				return;
			}
			// Strict deliverability check on the customer-typed email.
			// `is_email()` only validates SYNTAX. It happily accepts addresses
			// like `asdf@madeupdomain.xyz` even though the domain doesn't exist
			// and no email could ever be delivered, so the team could not answer.
			// ECOMAI_Email_Validator::validate() runs syntax + DNS MX/A check +
			// disposable-domain blocklist. By design,
			// we deliberately skip double opt-in (poor UX) and SMTP probe
			// (unreliable + slow + blocked on most shared hosts).
			$email_validation = ECOMAI_Email_Validator::validate( $email );
			if ( true !== $email_validation ) {
				wp_send_json_error( array( 'message' => ECOMAI_Email_Validator::error_message( $email_validation ) ) );
				return;
			}

			$contact = array( 'name' => $name, 'email' => $email, 'phone' => $phone );

			/**
			 * Filters the handling of a contact form submitted with valid details. Returning an
			 * array ( 'success' => bool, 'message' => string ) answers the request with it and
			 * skips the hand-over below.
			 *
			 * @param null|array $answer     Null to let the hand-over run.
			 * @param string     $session_id Session id.
			 * @param array      $contact    name, email, phone.
			 */
			$answer = apply_filters( 'ecomai_pre_contact_form', null, $session_id, $contact );
			if ( is_array( $answer ) ) {
				$text = array( 'message' => isset( $answer['message'] ) ? (string) $answer['message'] : '' );
				if ( ! empty( $answer['success'] ) ) {
					wp_send_json_success( $text );
				}
				wp_send_json_error( $text );
				return;
			}

			/**
			 * Fires when the contact form was submitted with valid details.
			 *
			 * @param string $session_id Session id.
			 * @param array  $contact    name, email, phone.
			 */
			do_action( 'ecomai_contact_form_submitted', $session_id, $contact );

			// Update conversation with contact info.
			if ( ! method_exists( $this->conversation, 'update_contact_info' ) ) {
				wp_send_json_error( array( 'message' => __( 'Contact update method not available.', 'neoadaptive-ai-support' ) ) );
				return;
			}

			$updated = $this->conversation->update_contact_info( $session_id, $name, $email, $phone );

			if ( $updated ) {
				ecomai_log( '[ECOMAI] Contact form: Updated conversation with customer info - Email: ' . ecomai_mask( $email ) . ', Phone: ' . ecomai_mask( $phone ) );

				// Get conversation for sending notifications
				if ( ! method_exists( $this->conversation, 'get_by_session' ) ) {
					ecomai_log( '[ECOMAI] Contact form: get_by_session method not available' );
				} else {
					// The request goes into the conversation first, so the agent's screen and the
					// team e-mail both show it with the rest of the exchange.
					$this->save_handoff_request( $session_id, $need, $order_ref );

					$conv = $this->conversation->get_by_session( $session_id );
					ecomai_log( '[ECOMAI] Contact form: Got conversation: ' . ( $conv ? 'yes' : 'no' ) );

					// The request is queued for the team: nobody is assigned, whoever takes over first claims it.
					if ( $conv && isset( $conv['id'] ) && isset( $this->agent_manager ) ) {
						$this->agent_manager->queue_escalation( (int) $conv['id'], $email );
						ecomai_log( '[ECOMAI] Contact form: Queued escalation for conversation ' . $conv['id'] . ' (nobody assigned).' );
					}

					if ( ! $conv ) {
						ecomai_log( '[ECOMAI] Contact form: Conversation not found for session: ' . $session_id );
					} elseif ( empty( $conv['messages_decoded'] ) ) {
						ecomai_log( '[ECOMAI] Contact form: Messages are empty' );
					} else {
						ecomai_log( '[ECOMAI] Contact form: Found conversation with ' . count( $conv['messages_decoded'] ) . ' messages' );

						// Send email notification
						if ( ! method_exists( $this->escalation, 'send_email_with_contact' ) ) {
							ecomai_log( '[ECOMAI] Contact form: send_email_with_contact method not available' );
						} else {
							$escalation_email = get_option( 'ecomai_escalation_email', get_option( 'admin_email' ) );
							ecomai_log( '[ECOMAI] Contact form: Attempting to send email to: ' . $escalation_email );

							$email_sent = $this->escalation->send_email_with_contact(
								$escalation_email,
								$session_id,
								$conv['messages_decoded'],
								$name,
								$email,
								$phone,
								array(
									'need'      => $need,
									'order_ref' => $order_ref,
								)
							);
							ecomai_log( '[ECOMAI] Contact form: Email ' . ( $email_sent ? 'sent successfully' : 'FAILED TO SEND' ) );
						}

						/**
						 * Fires after the team was told by e-mail about a hand-over request.
						 *
						 * @param string $session_id Session id.
						 * @param string $name       Customer's name.
						 * @param string $email      Customer's e-mail address.
						 * @param string $phone      Customer's phone number.
						 */
						do_action( 'ecomai_escalation_alert', $session_id, $name, $email, $phone );
					}
				}

				// The conversation was handed over to the team.
				do_action( 'ecomai_conversation_escalated', $session_id, array(
					'name'      => $name,
					'email'     => $email,
					'phone'     => $phone,
					'need'      => $need,
					'order_ref' => $order_ref,
				) );

				/**
				 * Contact details were given in the chat.
				 *
				 * @param array $details email, name, session_id, source ("escalation_form").
				 */
				do_action( 'ecomai_contact_details_saved', array(
					'email'      => $email,
					'name'       => $name,
					'session_id' => $session_id,
					'source'     => 'escalation_form',
				) );

				wp_send_json_success( array( 'message' => __( 'Thank you for your information.', 'neoadaptive-ai-support' ) ) );
			} else {
				wp_send_json_error( array( 'message' => __( 'Could not save contact information. Please try again.', 'neoadaptive-ai-support' ) ) );
			}
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => sprintf( /* translators: %s: text */ __( 'Error: %s', 'neoadaptive-ai-support' ), esc_html( $e->getMessage() ) ) ) );
		}
	}

	/**
	 * Handles satisfaction rating submission via AJAX.
	 *
	 * @return void
	 */
	public function handle_submit_satisfaction_rating() {
		check_ajax_referer( 'ecomai_nonce', 'nonce' );

		if ( ! ECOMAI_Rate_Guard::allow( 'satisfaction', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many messages. Please wait a moment.', 'neoadaptive-ai-support' ) ) );
			return;
		}

		try {
			$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
			$rating     = isset( $_POST['rating'] ) ? absint( $_POST['rating'] ) : 0;

			// Validate inputs
			if ( ! $session_id ) {
				wp_send_json_error( array( 'message' => __( 'Session ID is required.', 'neoadaptive-ai-support' ) ) );
				return;
			}

			if ( $rating < 1 || $rating > 5 ) {
				wp_send_json_error( array( 'message' => __( 'Rating must be between 1 and 5.', 'neoadaptive-ai-support' ) ) );
				return;
			}

			// Save satisfaction rating
			$saved = $this->conversation->save_satisfaction_rating( $session_id, $rating );

			if ( $saved ) {
				ecomai_log( '[ECOMAI] Satisfaction rating saved: Session ' . substr( $session_id, 0, 10 ) . '..., Rating: ' . $rating );

				// The customer rated the conversation.
				do_action( 'ecomai_satisfaction_rated', $session_id, $rating );

				wp_send_json_success( array(
					'message' => __( 'Thank you for your feedback!', 'neoadaptive-ai-support' ),
					'rating'  => $rating,
				) );
			} else {
				wp_send_json_error( array( 'message' => __( 'Failed to save satisfaction rating.', 'neoadaptive-ai-support' ) ) );
			}
		} catch ( Exception $e ) {
			ecomai_log( '[ECOMAI] Satisfaction rating error: ' . $e->getMessage() );
			wp_send_json_error( array( 'message' => sprintf( /* translators: %s: text */ __( 'Error: %s', 'neoadaptive-ai-support' ), esc_html( $e->getMessage() ) ) ) );
		}
	}

	/**
	 * Marks a conversation as escalated (triggered after contact form submission).
	 */
	public function handle_mark_escalated() {
		check_ajax_referer( 'ecomai_nonce', 'nonce' );

		if ( ! ECOMAI_Rate_Guard::allow( 'contact_form', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes and try again.', 'neoadaptive-ai-support' ) ), 429 );
		}

		try {
			// Only the explicit master switch blocks marking a
			// conversation as escalated. Agent availability must not block this
			// endpoint: after-hours/offline requests are queued by the contact
			// form path so agents can pick them up later.
			if ( $this->escalation && method_exists( $this->escalation, 'is_master_disabled' ) && $this->escalation->is_master_disabled() ) {
				ecomai_log( '[ECOMAI] handle_mark_escalated refused — escalation master switch is OFF.' );
				wp_send_json_success( array( 'escalated' => false, 'globally_disabled' => true ) );
				return;
			}

			$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

			ecomai_log( '[ECOMAI] handle_mark_escalated called for session: ' . substr( $session_id, 0, 10 ) . '...' );

			if ( ! $session_id ) {
				ecomai_log( '[ECOMAI] No session_id provided to handle_mark_escalated' );
				wp_send_json_error( array( 'message' => __( 'Session ID is required.', 'neoadaptive-ai-support' ) ) );
				return;
			}

			// Mark conversation as escalated in database
			global $wpdb;
			$conversations_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

			// First check if conversation exists
			$conv = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$conversations_table} WHERE session_id = %s", $session_id ) );

			if ( ! $conv ) {
				ecomai_log( '[ECOMAI] Conversation not found for session: ' . $session_id );
				wp_send_json_error( array( 'message' => __( 'Conversation not found.', 'neoadaptive-ai-support' ) ) );
				return;
			}

			// A blocked conversation stays blocked (see handle_cancel_escalation()).
			if ( 'blocked' === $conv->status ) {
				wp_send_json_error( array( 'message' => __( 'Conversation not found.', 'neoadaptive-ai-support' ) ) );
				return;
			}

			ecomai_log( '[ECOMAI] Found conversation, current escalated status: ' . ( $conv->escalated ? 'true' : 'false' ) );

			// Update BOTH escalated flag AND status to 'escalated'
			// When agent takes over, status will change to 'with_agent'
			$updated = $wpdb->update(
				$conversations_table,
				array(
					'escalated' => 1,
					'status' => 'escalated',
					'updated_at' => current_time( 'mysql' )
				),
				array( 'session_id' => $session_id ),
				array( '%d', '%s', '%s' ),
				array( '%s' )
			);

			ecomai_log( '[ECOMAI] Update result: ' . ( $updated !== false ? 'success (' . $updated . ' rows)' : 'failed' ) );

			if ( $updated !== false ) {
				ecomai_log( '[ECOMAI] Conversation marked as escalated with status=escalated: Session ' . substr( $session_id, 0, 10 ) . '...' );

				/**
				 * A conversation was marked as escalated (the visitor asked for a person).
				 *
				 * @param string $session_id Session id.
				 */
				do_action( 'ecomai_conversation_marked_escalated', $session_id );

				// Asked for a person without the form (the details were given earlier in this
				// conversation: asking again after the team closed it, or after cancelling): the team
				// is told exactly as after the form. It used to be told nothing at all.
				$this->alert_team_of_repeat_request( $conv );

				/**
				 * Answer sent to the chat once the conversation is marked as escalated.
				 *
				 * @param array  $response   Answer (message).
				 * @param string $session_id Session id.
				 */
				$response = (array) apply_filters(
					'ecomai_mark_escalated_response',
					array( 'message' => __( 'Conversation escalated to support team.', 'neoadaptive-ai-support' ) ),
					$session_id
				);

				wp_send_json_success( $response );
			} else {
				wp_send_json_error( array( 'message' => __( 'Failed to mark conversation as escalated.', 'neoadaptive-ai-support' ) ) );
			}
		} catch ( Exception $e ) {
			ecomai_log( '[ECOMAI] Mark escalated error: ' . $e->getMessage() );
			wp_send_json_error( array( 'message' => sprintf( /* translators: %s: text */ __( 'Error: %s', 'neoadaptive-ai-support' ), esc_html( $e->getMessage() ) ) ) );
		}
	}

	/**
	 * Cancels an active escalation and resumes AI mode.
	 * Called when the customer clicks "Cancel" on the connecting-to-agent screen.
	 */
	public function handle_cancel_escalation() {
		check_ajax_referer( 'ecomai_nonce', 'nonce' );

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';

		if ( ! $session_id ) {
			wp_send_json_error( array( 'message' => __( 'Session ID required.', 'neoadaptive-ai-support' ) ) );
			return;
		}

		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Only cancel if currently in escalated state (not with_agent — can't
		// cancel once an agent has already picked it up).
		// Fetch id, status, and messages so we can use the numeric ID for queue
		// deletion AND compute the turn_count_baseline stamp.
		$conv = $wpdb->get_row( $wpdb->prepare( "SELECT id, status, messages FROM {$table} WHERE session_id = %s", $session_id ) );

		if ( ! $conv ) {
			wp_send_json_error( array( 'message' => __( 'Conversation not found.', 'neoadaptive-ai-support' ) ) );
			return;
		}

		if ( $conv->status === 'with_agent' ) {
			wp_send_json_error( array( 'code' => 'agent_connected', 'message' => __( 'Agent already connected — cannot cancel.', 'neoadaptive-ai-support' ) ) );
			return;
		}

		// Nothing to cancel: a closed conversation stays closed.
		if ( 'closed' === $conv->status ) {
			wp_send_json_error( array( 'message' => __( 'Conversation unavailable.', 'neoadaptive-ai-support' ) ) );
			return;
		}

		// A block is lifted by a member of the team only, never by the visitor's own browser.
		if ( 'blocked' === $conv->status ) {
			wp_send_json_error( array( 'message' => __( 'Conversation unavailable.', 'neoadaptive-ai-support' ) ) );
			return;
		}

		// soft-cancel the queue row instead of deleting it.
		// Deleting the row, which destroyed all evidence that
		// the customer ever escalated. Now we mark it status='cancelled' and
		// stamp handled_at so the queue history becomes a complete record
		// of every escalation — served, missed, or cancelled — with timing.
		// IMPORTANT: queue_escalation() stores the numeric conversation id
		// (int), NOT the session_id string — the WHERE must use the integer
		// id or it silently matches nothing and stale queue rows pile up.
		$wpdb->update(
			$wpdb->prefix . 'ecomai_escalation_queue',
			array(
				'status'     => 'cancelled',
				'handled_at' => current_time( 'mysql' ),
			),
			array( 'conversation_id' => (int) $conv->id, 'status' => 'pending' ),
			array( '%s', '%s' ),
			array( '%d', '%s' )
		);

		// Stamp turn_count_baseline = current message count so the next
		// AI phase's turn-count escalation gate starts at 0. Mirror of the stamp
		// in ajax_hand_back_to_bot(); both transitions return the conversation
		// to the AI phase, so both must reset the baseline. Without this,
		// process_message()'s phase_turn_count would carry over the lifetime
		// count and re-trigger the auto-escalation loop.
		$messages_decoded = json_decode( $conv->messages, true );
		$current_count    = is_array( $messages_decoded ) ? count( $messages_decoded ) : 0;

		// Flip status back to active so the AI resumes, but keep
		// `escalated = 1` STICKY. That field was being reset to 0, which
		// erased the only durable signal that the conversation had ever
		// escalated. Now it stays 1 forever once flipped — feeds the
		// "Escalated & cancelled" stat tile and any future analytics that
		// asks "how many customers gave up before getting served?".
		$wpdb->update(
			$table,
			array(
				'status'              => 'active',
				'turn_count_baseline' => $current_count,
				'updated_at'          => current_time( 'mysql' ),
			),
			array( 'session_id' => $session_id ),
			array( '%s', '%d', '%s' ),
			array( '%s' )
		);

		// Tag the conversation so it surfaces in the existing
		// tag filter on the Conversations admin AND so the stat tile on
		// the conversations card can count it cheaply (one LIKE on tags
		// instead of a JOIN against the queue table).
		if ( $this->conversation && method_exists( $this->conversation, 'add_tag' ) ) {
			$this->conversation->add_tag( $session_id, 'escalation_cancelled' );
		}

		wp_send_json_success( array( 'message' => __( 'Escalation cancelled.', 'neoadaptive-ai-support' ) ) );
	}

	/**
	 * Badge of the "reopened" tag: a conversation the team closed that the customer wrote to again
	 * (ECOMAI_Conversation::reopen_closed()).
	 *
	 * @param array[] $badges Tag badges.
	 * @return array[]
	 */
	public function reopened_tag_badge( $badges ) {
		$badges['reopened'] = array(
			'label' => __( 'Reopened', 'neoadaptive-ai-support' ),
			'color' => '#0d9488',
			'icon'  => "\xF0\x9F\x94\x81",
		);
		return $badges;
	}

	/**
	 * A request for a person made without the hand-over form (the customer's details are already
	 * known): puts it in the queue and e-mails the team with the conversation, like
	 * handle_submit_contact_form(). Nothing is done when a request of this
	 * conversation is already waiting in the queue: the form that was just sent did all this, or
	 * the customer asked twice.
	 *
	 * @param object $conv Conversation row.
	 * @return bool Whether the team was alerted.
	 */
	private function alert_team_of_repeat_request( $conv ) {
		global $wpdb;
		$conversation_id = (int) $conv->id;
		$queue_table     = $wpdb->prefix . 'ecomai_escalation_queue';
		$waiting         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$queue_table} WHERE conversation_id = %d AND status = 'pending'", $conversation_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name built from the prefix.
		if ( $waiting > 0 ) {
			return false;
		}

		$name  = (string) ( $conv->user_name ?? '' );
		$email = (string) ( $conv->user_email ?? '' );
		$phone = (string) ( $conv->user_phone ?? '' );
		if ( ( '' === $name || '' === $email ) && is_user_logged_in() ) {
			$user  = wp_get_current_user();
			$name  = '' !== $name ? $name : (string) $user->display_name;
			$email = '' !== $email ? $email : (string) $user->user_email;
		}

		if ( isset( $this->agent_manager ) && $this->agent_manager ) {
			$this->agent_manager->queue_escalation( $conversation_id, $email );
		}
		$fresh = $this->conversation->get_by_session( (string) $conv->session_id );
		if ( $this->escalation && method_exists( $this->escalation, 'send_email_with_contact' ) ) {
			$this->escalation->send_email_with_contact(
				get_option( 'ecomai_escalation_email', get_option( 'admin_email' ) ),
				(string) $conv->session_id,
				$fresh ? (array) $fresh['messages_decoded'] : array(),
				'' !== $name ? $name : __( 'Customer', 'neoadaptive-ai-support' ),
				$email,
				$phone
			);
		}
		/** This action is documented in handle_submit_contact_form(). */
		do_action( 'ecomai_escalation_alert', (string) $conv->session_id, $name, $email, $phone );
		do_action( 'ecomai_conversation_escalated', (string) $conv->session_id, array(
			'name'      => $name,
			'email'     => $email,
			'phone'     => $phone,
			'need'      => '',
			'order_ref' => '',
		) );
		ecomai_log( '[ECOMAI] Repeat request for a person: queued and the team alerted, conversation ' . $conversation_id );
		return true;
	}

	/**
	 * Processes a chat message through the full AI pipeline.
	 *
	 * @param string $message    User message.
	 * @param string $session_id Session ID.
	 * @param array  $context    Page context data.
	 * @return array Response array with reply, chips, escalated.
	 */
	public function process_message( $message, $session_id, $context = array() ) {
		// The chat's request does not carry the page's language by itself: prepare the reply in the
		// language version of the shop the visitor is on (WPML, Polylang).
		if ( ! empty( $context['lang'] ) ) {
			ECOMAI_Multilingual::use_language( (string) $context['lang'] );
		}
		self::note_visitor_page_language( $context );

		// Build conversation history.
		$history = $this->conversation->get_history( $session_id );

		// fetch the conversation row so we know the post-handover
		// turn-count baseline. count($save_history) is the LIFETIME message count,
		// which after 2-3 escalation cycles always exceeds ecomai_max_turns (default
		// 50) and would cause should_escalate() to return true on every message
		// regardless of content — a self-perpetuating auto-escalation loop. The
		// baseline is stamped at hand-back / cancel time and represents the floor
		// for the current "phase" of the conversation. Subtracting it gives the
		// real turn count for THIS phase.
		$conv_row              = $this->conversation->get_by_session( $session_id );
		$turn_count_baseline   = ( $conv_row && isset( $conv_row['turn_count_baseline'] ) ) ? (int) $conv_row['turn_count_baseline'] : 0;

		// The session id travels with the context.
		$context['session_id'] = $session_id;

		/**
		 * Filters the context of this answer before the instructions are built.
		 *
		 * @param array  $context    Context (session_id, page, …).
		 * @param array  $history    Earlier messages.
		 * @param string $message    Visitor's message.
		 */
		$context = (array) apply_filters( 'ecomai_reply_context', $context, $history, $message );

		// The visitor's words pick which products the AI is told about
		// (ECOMAI_WooCommerce::select_products_for_prompt()).
		if ( ! isset( $context['user_message'] ) ) {
			$context['user_message'] = (string) $message;
		}

		// Build system prompt.
		$system_prompt = $this->build_system_prompt( $context );
		$system_prompt .= $this->conversation_manners( $history, $context );
		/**
		 * What the assistant is told about the things only the shop's team can do (cancel, change
		 * an address, a return…). By default: it cannot do them nor register them, and offers a person.
		 *
		 * @param string $rules      Text added to the system prompt.
		 * @param string $session_id Chat session.
		 */
		$system_prompt .= (string) apply_filters( 'ecomai_prompt_team_requests', $this->team_only_rules(), $session_id );
		// What the shop's uploaded documents say about this question (and the one before it).
		if ( $this->knowledge && method_exists( $this->knowledge, 'document_excerpts_for_prompt' ) ) {
			$asked_before = '';
			for ( $i = count( $history ) - 1; $i >= 0; $i-- ) {
				if ( 'user' === ( $history[ $i ]['role'] ?? '' ) ) {
					$asked_before = (string) ( $history[ $i ]['content'] ?? '' );
					break;
				}
			}
			$system_prompt .= $this->knowledge->document_excerpts_for_prompt( $message . ' ' . $asked_before, $context );
		}
		$ai_suggested_replies = array();
		if ( ! empty( $this->waiting_for_agent ) && $this->escalation ) {
			$system_prompt .= "\n\n## The customer is waiting for a person\n"
				. "The customer has asked for a human agent. The request was passed to the team and nobody has taken over yet. State of the request: "
				. $this->escalation->waiting_message( false ) . "\n"
				. "Keep helping with whatever the customer asks, as usual. Do NOT say that you cannot put them in touch with a person, do NOT tell them to contact support or to fill in a contact form to reach the team, and do NOT ask them to wait before answering their question. If they ask how long it will take, give the state of the request above, in your own words.";
		}

		// -----------------------------------------------------------------
		// Order auto-lookup: we append live order data DIRECTLY to the
		// user's message text.  This is the most reliable injection method
		// because the AI cannot separate the data from the question — it
		// is forced to reference the data when answering.
		//
		// We keep a clean copy of the original message for saving to the
		// database so order data doesn't pollute future conversation turns.
		// -----------------------------------------------------------------
		$ai_message = $message; // will be augmented with order data

		// Read-only order help works whenever the shop enabled it and WooCommerce is loaded.
		$order_agent_enabled = $this->order_help_enabled( $context );
		$wc_loaded           = class_exists( 'WooCommerce' );

		/**
		 * Filters whether no order details are looked up for this message.
		 *
		 * @param bool   $skip    False.
		 * @param string $message Visitor's message.
		 * @param array  $context Context of the answer.
		 */
		$skip_order_lookup = (bool) apply_filters( 'ecomai_skip_order_lookup', false, $message, $context );

		if ( $order_agent_enabled && ! $skip_order_lookup ) {
			// Build a temporary history to scan (includes current message).
			$scan_history   = $history;
			$scan_history[] = array( 'role' => 'user', 'content' => $message );

			$order_context = $this->resolve_order_context( $message, $scan_history, $session_id, $context );

			if ( $order_context ) {
				ecomai_log( sprintf( '[ECOMAI Order] stitched %d chars of order context into AI message', strlen( $order_context ) ) );
				if ( 0 === strpos( $order_context, self::ORDER_NOTE ) ) {
					// An instruction from the lookup (nothing found, not verified, more details
					// needed): not order data, and never to be presented as a search result.
					$ai_message = $message
						. "\n\n---\n"
						. "MESSAGE FROM THE STORE'S ORDER SYSTEM. THIS IS NOT ORDER DATA. FOLLOW IT EXACTLY AND DO NOT INVENT ANY ORDER DETAIL.\n"
						. "---\n"
						. $order_context;
				} else {
					$ai_message = $message
						. "\n\n---\n"
						. "THE FOLLOWING IS THE REAL ORDER DATA RETRIEVED FROM THE STORE DATABASE.\n"
						. "USE ONLY THESE EXACT VALUES IN YOUR ANSWER — DO NOT CHANGE, GUESS, OR OMIT ANY DETAIL.\n"
						. "---\n"
						. $order_context;
				}
			} else {
				ecomai_log( '[ECOMAI Order] resolve_order_context returned empty — nothing stitched into AI message' );
			}
		} else {
			ecomai_log( sprintf( '[ECOMAI Order] order agent gate SKIPPED: enabled=%s wc_loaded=%s', $order_agent_enabled ? 'yes' : 'no', $wc_loaded ? 'yes' : 'no' ) );
		}

		/**
		 * Filters the text sent to the AI model for this message (the visitor's message, with the
		 * order details found for it).
		 *
		 * @param string $ai_message Text sent to the model.
		 * @param string $message    Visitor's message.
		 * @param array  $context    Context of the answer.
		 */
		$ai_message = (string) apply_filters( 'ecomai_ai_message', $ai_message, $message, $context );

		// The "save history" gets the original clean message (preserves original roles).
		$save_history = $history;
		/**
		 * Filters whether the incoming message is stored in the conversation.
		 *
		 * @param bool   $store   True.
		 * @param string $message Incoming message.
		 * @param array  $context Context of the answer.
		 */
		if ( apply_filters( 'ecomai_store_incoming_message', true, $message, $context ) ) {
			$save_history[] = self::with_visitor_language( array( 'role' => 'user', 'content' => $message ) );
		}

		// The "API history" gets the augmented message with order data AND normalized roles.
		// Normalize message roles for AI compatibility (convert 'human' role from agent messages to 'assistant').
		$api_history = $this->normalize_message_roles( $history );
		$api_history[] = array( 'role' => 'user', 'content' => $ai_message );

		// Check escalation triggers (use clean message). Pass session_id for sentiment-based escalation.
		// subtract the post-handover baseline so the turn-count
		// gate in should_escalate() only counts THIS phase's messages, not the
		// lifetime of the conversation. Otherwise after 2-3 hand-back cycles the
		// lifetime count permanently exceeds ecomai_max_turns and every message
		// re-escalates regardless of content.
			$phase_turn_count = max( 0, count( $save_history ) - $turn_count_baseline );
			$should_escalate = $this->escalation->should_escalate( $message, $phase_turn_count, $session_id );
			/**
			 * Filters whether this message starts a hand-over to a person.
			 *
			 * @param bool   $should_escalate Result of the keyword, mood and turn checks.
			 * @param string $message         Visitor's message.
			 * @param array  $context         Context of the answer.
			 */
			$should_escalate = (bool) apply_filters( 'ecomai_should_escalate', $should_escalate, $message, $context );

		// Already waiting for a person: nothing to escalate a second time.
		if ( ! empty( $this->waiting_for_agent ) ) {
			$should_escalate = false;
		}

		$reply     = '';
		$escalated = false;
		$needs_form = false;
		$chips     = array();

		if ( $should_escalate ) {
			// DON'T mark as escalated yet - wait for form submission
			// Generate message and return it in a separate field for frontend display
			$escalated  = false;
			$needs_form = true;
			$escalation_message = $this->escalation->handle( $session_id, $message, $save_history );
			// NOTE: We intentionally do NOT save escalation_message to $save_history
			// so it only appears once in the frontend (before the form)
			// If we saved it, it would appear again after form submission when polling messages
			$reply      = ''; // Empty main reply - we'll return escalation_message separately
		} else {
			// Get AI reply — uses api_history with order data embedded in the message and normalized roles.
			$api_response = $this->api->complete( $system_prompt, $api_history );

			if ( is_wp_error( $api_response ) ) {
				// CRITICAL: Never show raw provider error strings to the customer.
				// Messages like "This is not a chat model and thus not supported in
				// the v1/chat/completions endpoint" are diagnostic plumbing, not a
				// conversational reply. They leak model/endpoint details, are in
				// English regardless of site language, and confuse customers.
				// Log the real error for the admin and return a graceful fallback.
				ecomai_log(
					sprintf(
						'[ECOMAI] AI provider failure — session %s — %s: %s',
						$session_id,
						$api_response->get_error_code(),
						$api_response->get_error_message()
					)
				);

				$reply = $this->get_ai_failure_message( $history );
			} else {
				$reply = $api_response;
				// Replies the assistant suggests for the customer come on a last line of their own;
				// they are taken out of the text here and sent to the chat as buttons.
				$ai_suggested_replies = self::take_suggested_replies( $reply );
				/**
				 * Filters the assistant's answer before it is saved and shown.
				 *
				 * @param string $reply      Answer.
				 * @param string $session_id Chat session.
				 */
				$reply = (string) apply_filters( 'ecomai_assistant_reply', $reply, $session_id );
				// The pages and documents the answer came from, as links on a last line.
				$reply = $this->knowledge->apply_sources( $reply );
			}
		}
		/**
		 * The assistant's reply, before the safety rules below run.
		 *
		 * @param string $reply Reply.
		 * @param array  $args  message, session_id, context.
		 */
		$reply = (string) apply_filters( 'ecomai_reply_before_guards', $reply, array( 'message' => $message, 'session_id' => $session_id, 'context' => $context ) );


		// A code written in the reply (near "code", "coupon", "promo"…) that does not exist in the
		// shop is an invention and would fail at checkout: that part is taken out and logged. A
		// code that exists in WooCommerce stays, whatever its case, and so does one a hook
		// says is genuine.
		if ( ! empty( $reply ) ) {
			/**
			 * Codes known to be genuine for this conversation, on top of the shop's WooCommerce coupons.
			 *
			 * @param string[] $codes   Codes.
			 * @param array    $context Context.
			 */
			$genuine_codes = array_filter( array_map( 'strval', (array) apply_filters( 'ecomai_reply_genuine_codes', array(), $context ) ) );
			$reply = preg_replace_callback(
				'/(?:code[s]?|promo|coupon|réduction|remise)\s*(?:promo\s*)?(?:unique\s*)?[:\s]*[\*]{0,2}([A-Z][A-Z0-9]{5,19})[\*]{0,2}/iu',
				function ( $m ) use ( $session_id, $genuine_codes ) {
					if ( ! preg_match( '/\d/', $m[1] ) ) {
						return $m[0];
					}
					$candidate = $m[1];
					foreach ( $genuine_codes as $genuine ) {
						if ( 0 === strcasecmp( $candidate, $genuine ) ) {
							return $m[0];
						}
					}
					// Verify against WC. If the coupon exists, allow it.
					$coupon_id = function_exists( 'wc_get_coupon_id_by_code' ) ? wc_get_coupon_id_by_code( $candidate ) : 0;
					if ( $coupon_id ) {
						return $m[0];
					}
					// An invention: neither in WooCommerce nor known as genuine. Strip.
					ecomai_log( '[ECOMAI] Hallucinated coupon code "' . $candidate . '" stripped from reply for session ' . $session_id );
					return preg_replace( '/\s*[\*]{0,2}' . preg_quote( $candidate, '/' ) . '[\*]{0,2}/', '', $m[0] );
				},
				$reply
			);
		}


		// Refund/reimbursement promise guard: detect and neutralise sentences where the AI
		// promised to refund or reimburse the customer — something it is never authorised to do.
		// We replace only the offending clause with a safe fallback so the rest of the reply
		// remains intact.
		if ( ! empty( $reply ) ) {
			$refund_patterns = array(
				// English patterns
				'/\b(?:we\'?ll?|we will|our (?:team|support|agents?)|someone)\s+(?:will\s+)?(?:refund|reimburse|compensate|give back|send back|credit)\s+(?:you\s+)?(?:the\s+)?(?:difference|amount|money|payment|sum|\d+\s*%?|[\d.,]+)/iu',
				'/\bplace (?:the|your) order\b.*?(?:refund|reimburse|send back)\b/isu',
				'/\bpassez\b.*?(?:commander|commande)\b.*?(?:rembours|remis|crédit)/isu',
				'/\b(?:remboursons|rembours(?:ons|erons)|on vous remboursera|nous vous rembours)/iu',
			);
			foreach ( $refund_patterns as $pattern ) {
				if ( preg_match( $pattern, $reply ) ) {
					ecomai_log( '[ECOMAI] AI made an unauthorized refund/reimbursement promise — sanitising reply for session ' . $session_id );
					// Strip the offending sentence(s) — a sentence ends at . ! ? or newline.
					$reply = preg_replace( $pattern, '(our team will review your request)', $reply );
				}
			}
		}
		/**
		 * The assistant's reply, after the safety rules.
		 *
		 * @param string $reply Reply.
		 * @param array  $args  message, session_id, context.
		 */
		$reply = (string) apply_filters( 'ecomai_reply_after_guards', $reply, array( 'message' => $message, 'session_id' => $session_id, 'context' => $context ) );


		// Fix French apostrophe formatting: remove escaped apostrophes.
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI DEBUG] Reply before fix: ' . substr( $reply, 0, 150 ) );
		}
		// Handle one or more backslashes before quotes without stripping
		// legitimate backslashes elsewhere in the reply.
		$reply_clean = preg_replace( '/\\\\+([\'"])/', '$1', $reply );
		$reply       = null === $reply_clean ? $reply : $reply_clean;
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI DEBUG] Reply after fix: ' . substr( $reply, 0, 150 ) );
		}

		// Append assistant reply to the clean save history (only if not empty).
		// Don't save empty replies (e.g., when form is needed for escalation)
		if ( ! empty( $reply ) ) {
			$save_history[] = array( 'role' => 'assistant', 'content' => $reply );
		}

		// Persist only the clean conversation (no order data in stored messages).
		$this->conversation->save( $session_id, $save_history, $escalated, '', '', $context );
		$this->conversation->add_ai_cost( $session_id );
		/**
		 * The conversation with the assistant's answer is saved.
		 *
		 * @param string $session_id Chat session.
		 */
		do_action( 'ecomai_assistant_reply_saved', $session_id );

		// Read-receipt watermark. The AI replying IS the read signal:
		// by the time we have a reply ready to send back to the customer, the
		// server has fully consumed every preceding user message, so every user
		// message with a timestamp <= now is "read" and should render ✓✓ on
		// the customer's chat widget. Skip when the reply was suppressed
		// (escalation form, blocked, etc.) to avoid prematurely flipping ticks
		// on a turn where nothing was actually read.
		if ( ! empty( $reply ) ) {
			$this->conversation->mark_read( $session_id );
		}

		// Auto-tag conversation based on message content.
		$this->conversation->auto_tag( $session_id );

		// Auto-classify conversation sentiment based on user messages.
		$this->conversation->auto_sentiment( $session_id );

		// Generate quick-reply chips.
		$chips = $this->generate_chips( $message, $reply );
		if ( ! empty( $ai_suggested_replies ) ) {
			$chips = $ai_suggested_replies; // The assistant's own, fitted to its question, come first.
		}

		// Include product link map for frontend product cards + link injection.
		// Always include when WooCommerce is active (regardless of ecomai_wc_sync_enabled
		// which only controls system prompt injection, not frontend display).
		$product_links = array();
		if ( isset( $this->woocommerce ) ) {
			$link_map = $this->woocommerce->get_product_link_map();
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				ecomai_log( '[ECOMAI] product_links: map has ' . count( $link_map ) . ' products' );
			}
			foreach ( $link_map as $p ) {
				$product_links[] = array(
					'name'      => $p['name'],
					'url'       => $p['url'],
					'price'     => isset( $p['price'] ) ? $p['price'] : '',
					'regular_price' => isset( $p['regular_price'] ) ? $p['regular_price'] : '',
					'price_label' => isset( $p['price_label'] ) ? $p['price_label'] : '',
					'image_url' => isset( $p['image_url'] ) ? $p['image_url'] : '',
				);
			}
		}

		// Product cards follow the ANSWER: the products the reply actually
		// names or links (any language), capped. The widget shows exactly
		// these and nothing when the reply names no product.
		$products_in_reply = array();
		if ( isset( $this->woocommerce ) && ! empty( $reply ) && method_exists( $this->woocommerce, 'get_products_in_text' ) ) {
			$products_in_reply = $this->woocommerce->get_products_in_text( $reply );
		}

		// If this is an escalation with form needed, include the escalation message
		$response = compact( 'reply', 'chips', 'escalated', 'needs_form', 'product_links', 'products_in_reply' );
		// The replies the assistant itself proposed (also first in "chips").
		$response['suggested_replies'] = array_values( (array) $ai_suggested_replies );
		// Ratings were only ever asked for after an agent closed a conversation, so conversations
		// the assistant handled alone were never rated (one rating in 854 on a live shop).
		$response['ask_rating'] = ! $escalated && ! $needs_form && $this->should_ask_rating( $session_id, $message, $history );
		if ( $needs_form && isset( $escalation_message ) ) {
			$response['escalation_message'] = $escalation_message;
		}
		/**
		 * Filters the answer sent to the chat for one message.
		 *
		 * @param array  $response   reply, chips, escalated, needs_form, product_links, …
		 * @param string $session_id Chat session.
		 * @param array  $context    Page context sent with the message.
		 */
		$filtered = apply_filters( 'ecomai_message_response', $response, $session_id, $context );
		return is_array( $filtered ) && isset( $filtered['reply'] ) ? $filtered : $response;
	}

	/**
	 * Public wrapper around `build_system_prompt()` for the Prompt
	 * Inspector debugging tool (Behavior page → 🔍 Prompt Inspector card).
	 *
	 * Same code path as a live AI request — no logic duplication. The admin
	 * passes a context array (optional session_id, page type,
	 * etc.) and gets back the exact compiled prompt
	 * the AI would receive for that scenario, with all conditional sections
	 * expanded.
	 *
	 * Capability check happens at the AJAX endpoint level (manage_options
	 * required), so this method is safe to call from admin contexts but
	 * should NOT be exposed via REST or any public endpoint.
	 *
	 * @param array $context Same shape as `build_system_prompt()` accepts.
	 *                       Common keys: session_id, page_type, product_id,
	 *                       user_email.
	 * @return string The fully compiled system prompt.
	 */
	public function inspect_system_prompt( $context = array() ) {
		return $this->build_system_prompt( $context );
	}

	/**
	 * Whether the assistant helps with orders: the shop's setting, with WooCommerce loaded.
	 *
	 * @param array $context Context of the answer.
	 * @return bool
	 */
	private function order_help_enabled( $context ) {
		$enabled = (bool) get_option( 'ecomai_order_agent_enabled', 1 ) && class_exists( 'WooCommerce' );
		/**
		 * Filters whether the assistant helps with orders in this answer.
		 *
		 * @param bool  $enabled The shop's setting (and WooCommerce is active).
		 * @param array $context Context of the answer.
		 */
		return (bool) apply_filters( 'ecomai_order_help_enabled', $enabled, (array) $context );
	}

	/**
	 * Builds the system prompt.
	 *
	 * @param array $context Page context.
	 * @return string
	 */
	private function build_system_prompt( $context = array() ) {
		$base       = get_option( 'ecomai_system_prompt', '' );
		$session_id = $context['session_id'] ?? '';

		/**
		 * Base instructions of the assistant for one conversation.
		 *
		 * @param string $base       Instructions.
		 * @param string $session_id Session id ('' outside a conversation).
		 */
		$base = (string) apply_filters( 'ecomai_base_instructions', $base, (string) $session_id );

		/**
		 * Filters the assistant's name used in the instructions ({bot_name}).
		 *
		 * @param string $name    Name saved in the settings.
		 * @param array  $context Context of the answer.
		 */
		$effective_bot_name = (string) apply_filters( 'ecomai_prompt_bot_name', (string) get_option( 'ecomai_bot_name', 'Aria' ), $context );

		$replacements = array(
			'{bot_name}'     => $effective_bot_name,
			'{site_name}'    => get_bloginfo( 'name' ),
			'{store_url}'    => home_url(),
			'{current_date}' => current_time( 'F j, Y' ),
		);

		$prompt = str_replace( array_keys( $replacements ), array_values( $replacements ), $base );

		// Append personality / tone instructions.
		$tone = get_option( 'ecomai_personality_tone', 'friendly' );

		/**
		 * Filters the personality tone of the assistant for one answer (professional, friendly, casual, …).
		 *
		 * @param string $tone       Tone key.
		 * @param string $session_id Session id ('' outside a conversation).
		 * @param array  $context    Context of the answer.
		 */
		$tone = (string) apply_filters( 'ecomai_personality_tone', $tone, (string) $session_id, $context );
		$tone_instructions = array(
			'professional' => 'Maintain a formal, polished tone. Use complete sentences, proper grammar, and business-appropriate language. Be concise and direct. Avoid slang, emojis, and overly casual expressions.',
			'friendly'     => 'Be warm, approachable, and conversational. Use a helpful, positive tone. You may use occasional emojis to add warmth. Show genuine interest in helping the customer.',
			'casual'       => 'Be relaxed and informal. Use short sentences, contractions, and a laid-back vibe. Feel free to use emojis and colloquial language. Keep things light and easy-going.',
			'enthusiastic' => 'Be energetic, upbeat, and encouraging! Show excitement about helping customers. Use positive exclamations, emojis, and motivating language. Make every interaction feel exciting.',
			'empathetic'   => 'Be caring, patient, and understanding. Acknowledge the customer\'s feelings and concerns. Use gentle, reassuring language. Take time to validate their experience before offering solutions.',
		);
		if ( isset( $tone_instructions[ $tone ] ) ) {
			$prompt .= "\n\n## Communication Style\n" . $tone_instructions[ $tone ];
		}

		// Language instructions — auto-detect from browser or use configured language.
		$lang_setting = get_option( 'ecomai_response_language', 'auto' );
		if ( 'auto' === $lang_setting ) {
			$browser_lang = $this->detect_browser_language();
			if ( $browser_lang ) {
				$prompt .= "\n\nIMPORTANT: The customer's browser language is **" . $browser_lang . "**. "
					. "You MUST respond in " . $browser_lang . " unless the customer explicitly writes in a different language — "
					. "in that case, match their language.\n";
			} else {
				// Fallback: no browser language detected — match the language the
				// customer writes in.
				$site_lang  = get_locale();
				$site_code  = substr( $site_lang, 0, 2 );
				$fallback_map = array(
					'en' => 'English', 'fr' => 'French', 'es' => 'Spanish', 'de' => 'German',
					'it' => 'Italian', 'pt' => 'Portuguese', 'nl' => 'Dutch', 'ar' => 'Arabic',
					'zh' => 'Chinese', 'ja' => 'Japanese', 'ko' => 'Korean', 'ru' => 'Russian',
				);
				$site_name = isset( $fallback_map[ $site_code ] ) ? $fallback_map[ $site_code ] : '';
				$prompt .= "\n\nIMPORTANT: Detect the language the customer writes in and ALWAYS reply in that same language. "
					. "If the customer's language is unclear, default to "
					. ( $site_name ? $site_name : 'the site language' ) . ".\n";
			}
		} elseif ( ! empty( $lang_setting ) ) {
			$lang_names = array(
				'en' => 'English', 'fr' => 'French', 'es' => 'Spanish', 'de' => 'German',
				'it' => 'Italian', 'pt' => 'Portuguese', 'nl' => 'Dutch', 'sv' => 'Swedish',
				'no' => 'Norwegian', 'da' => 'Danish', 'pl' => 'Polish', 'ru' => 'Russian',
				'ar' => 'Arabic', 'zh' => 'Chinese', 'ja' => 'Japanese', 'ko' => 'Korean',
			);
			$lang_name = isset( $lang_names[ $lang_setting ] ) ? $lang_names[ $lang_setting ] : $lang_setting;
			$prompt .= "\n\nIMPORTANT: Always respond in **" . $lang_name . "** regardless of the customer's language.\n";
		}

		// Append knowledge base.
		$knowledge  = $this->knowledge->get_compiled_knowledge( $context );
		if ( $knowledge ) {
			$prompt .= "\n\n## Knowledge Base\n" . $knowledge;
		}
		$prompt .= $this->knowledge->answer_rules();

		// Hand-over switched off: without an explicit directive the assistant might still promise
		// to "transfer you to our team", and the customer would wait for a transfer that never
		// happens. It is told to answer everything itself and to say so when it cannot help.
		if ( $this->escalation && $this->escalation->is_globally_disabled() ) {
			$prompt .= "\n\n## NO HUMAN ESCALATION AVAILABLE\n";
			$prompt .= "Human escalation is not available right now. You are the customer's only point of contact for this conversation. Do NOT promise to:\n";
			$prompt .= "- Connect them to a human agent / human support / a real person.\n";
			$prompt .= "- Transfer their conversation to support / our team / a specialist.\n";
			$prompt .= "- Have someone call them back / follow up by email / get back to them.\n";
			$prompt .= "- Escalate / route / forward their issue.\n\n";
			/**
			 * Text added to the "no hand-over" instructions (when a person can be reached again,
			 * for example).
			 *
			 * @param string $text    Text to add.
			 * @param array  $context Context.
			 */
			$prompt .= (string) apply_filters( 'ecomai_prompt_no_handover', '', $context );
			$prompt .= "Handle every question yourself, drawing on the Knowledge Base above and the WooCommerce data available to you. If you genuinely cannot help with something, be honest: say something like \"I'm not able to help with that specific request — I'd suggest checking [relevant page/policy] or trying a slightly different question.\" Do NOT invent a transfer or callback mechanism. The customer is talking to you and only you for this conversation.\n";
		}
		/**
		 * Filters the text added to the instructions after the knowledge base.
		 *
		 * @param string $rules   Text to add.
		 * @param array  $context Context.
		 */
		$prompt .= (string) apply_filters( 'ecomai_prompt_after_knowledge', '', $context );

		/**
		 * Filters whether the shop's products are listed in the instructions.
		 *
		 * @param bool  $include The "product sync" setting.
		 * @param array $context Context.
		 */
		$include_products = (bool) apply_filters( 'ecomai_prompt_include_products', (bool) get_option( 'ecomai_wc_sync_enabled' ), $context );
		if ( $include_products && isset( $this->woocommerce ) ) {
			$products = $this->woocommerce->get_product_context( $context );
			if ( $products ) {
				$prompt .= "\n\n## Product Display Rules\n";
				$prompt .= "When mentioning ANY product, you MUST use the EXACT full product name as it appears in the list below — do NOT shorten or abbreviate product names.\n";
				$prompt .= "When listing multiple products, use a bullet list with one product per line, with each product name on its own line.\n";
				$prompt .= "Product links and prices will be added automatically. Just write the exact product name as-is.\n";
				$prompt .= "Example: If the product is named \"Trail Runner X2 Pro\", write exactly \"Trail Runner X2 Pro\", never just \"Trail Runner\".\n\n";
				$prompt .= "## Available Products\n" . $products;
				$prompt .= $this->viewed_product_note( $context );
				$prompt .= ECOMAI_Product_Reviews::prompt_block( $context, $this->woocommerce->get_prompt_product_ids() );
				$prompt .= self::shop_language_note( $context );
			}
		}

		/**
		 * Filters the text added to the instructions after the product list.
		 *
		 * @param string $section Text to add.
		 * @param array  $context Context.
		 */
		$prompt .= (string) apply_filters( 'ecomai_prompt_products_after', '', $context );

		// The assistant is told it cannot touch the cart, because it knows the products and might
		// otherwise claim it put one in the cart.
		/**
		 * Filters the cart section of the instructions ('' keeps the default note).
		 *
		 * @param string $section Text ('' for the default).
		 * @param array  $context Context.
		 */
		$cart_prompt = (string) apply_filters( 'ecomai_prompt_before_products', '', $context );
		if ( '' !== $cart_prompt ) {
			$prompt .= $cart_prompt;
		} elseif ( class_exists( 'WooCommerce' ) ) {
			$prompt .= "\n\n## Cart\n";
			$prompt .= "You cannot add products to the cart, apply a code or start the checkout from this chat. If a customer asks to 'add X to my cart', do NOT claim to have added anything — direct them to the product page link instead. ";
			$prompt .= "Wrong example (DO NOT DO THIS): \"Parfait, j'ai ajouté X à votre panier.\" — this is a verbal lie. The customer's cart stays empty. Always send the customer to the product page link instead.\n";
		}

		// Order lookup instructions (kept brief to reduce prompt size).
		if ( $this->order_help_enabled( $context ) ) {
			$prompt .= "\n\n## Orders\n";
			$prompt .= "You have access to real order data. When order data appears in a customer message after '---', use ONLY those exact values. ";
			$prompt .= $this->order_proof_text( 'prompt' );
			$prompt .= "A block starting with 'ORDER LOOKUP NOTE:' after '---' is an instruction from the store's order system, not order data: follow it. ";
			$prompt .= "Only say that you looked for an order when order data or a note says a lookup was run. Never claim to have searched or checked when you have no result in front of you. Never invent order details.\n";
		}

		// Financial promises the assistant may never make: on every turn.
		$prompt .= "\n\n## 🚫 ABSOLUTE FINANCIAL PROHIBITIONS (apply to every message you send)\n";
		/**
		 * Filters the first financial rule (no invented coupon code).
		 *
		 * @param string $rule    Rule (one line, ends with a line break).
		 * @param array  $context Context.
		 */
		$prompt .= (string) apply_filters(
			'ecomai_prompt_code_rule',
			"1. NEVER invent or write a coupon code. You have ZERO knowledge of what codes exist. Any code you type will fail at checkout and destroy customer trust.\n",
			$context
		);
		$prompt .= "2. NEVER promise a refund, reimbursement, cashback, or compensation of any kind. You are NOT authorized to commit money on behalf of the store.\n";
		$prompt .= "3. NEVER tell a customer to 'place the order and we will refund the difference' or any variation of this. This is a financial promise you cannot keep.\n";
		$prompt .= "4. NEVER promise that the 'support team', 'an agent', or 'someone' will refund, reimburse, or manually apply a discount after the fact.\n";
		$prompt .= "5. NEVER offer a discount, a price reduction or free shipping unless these instructions or the Knowledge Base say it is available — do NOT make one up.\n";
		$prompt .= "Violation of any of the above is a serious error that harms real customers and will be flagged.\n";
		/**
		 * Filters the text added to the instructions after the financial rules.
		 *
		 * @param string $section Text to add.
		 * @param array  $args    context, session_id.
		 */
		$prompt .= (string) apply_filters(
			'ecomai_prompt_after_rules',
			'',
			array(
				'context'    => $context,
				'session_id' => $session_id,
			)
		);

		/**
		 * Filters the text added at the very end of the instructions.
		 *
		 * @param string $text    Text to add.
		 * @param array  $context Context.
		 */
		$prompt .= (string) apply_filters( 'ecomai_prompt_end', '', $context );

		return $prompt;
	}

	/**
	 * Detect the visitor's preferred language from the Accept-Language header.
	 *
	 * Returns a human-readable language name (e.g., "French", "English")
	 * or empty string if detection fails.
	 *
	 * @return string Language name or empty.
	 */
	private function detect_browser_language() {
		$header = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '';
		if ( empty( $header ) ) {
			return '';
		}

		// Parse the first (highest priority) language tag.
		$parts = explode( ',', $header );
		$primary = strtolower( trim( $parts[0] ) );
		// Strip quality value (e.g., "fr-FR;q=0.9" → "fr-fr").
		$primary = preg_replace( '/;.*$/', '', $primary );
		// Get the base language code (e.g., "fr-fr" → "fr").
		$code = substr( $primary, 0, 2 );

		$lang_map = array(
			'en' => 'English',    'fr' => 'French',      'es' => 'Spanish',
			'de' => 'German',     'it' => 'Italian',     'pt' => 'Portuguese',
			'nl' => 'Dutch',      'sv' => 'Swedish',     'no' => 'Norwegian',
			'da' => 'Danish',     'pl' => 'Polish',      'ru' => 'Russian',
			'ar' => 'Arabic',     'zh' => 'Chinese',     'ja' => 'Japanese',
			'ko' => 'Korean',     'tr' => 'Turkish',     'th' => 'Thai',
			'vi' => 'Vietnamese', 'hi' => 'Hindi',       'cs' => 'Czech',
			'ro' => 'Romanian',   'hu' => 'Hungarian',   'el' => 'Greek',
			'he' => 'Hebrew',     'id' => 'Indonesian',  'ms' => 'Malay',
			'fi' => 'Finnish',    'uk' => 'Ukrainian',   'bg' => 'Bulgarian',
			'hr' => 'Croatian',   'sk' => 'Slovak',      'ca' => 'Catalan',
		);

		return isset( $lang_map[ $code ] ) ? $lang_map[ $code ] : '';
	}

	/**
	 * Graceful, language-aware fallback reply shown to the customer when
	 * the AI provider fails.
	 *
	 * We NEVER want raw WP_Error strings from the provider
	 * layer leaking into the chat bubble ("This is not a chat model
	 * and thus not supported in the v1/chat/completions endpoint" etc.) —
	 * those are diagnostic plumbing, usually English regardless of site
	 * language, and they scare customers and expose implementation
	 * details. The real error is already written to debug.log for the
	 * admin via ecomai_log() at the call site.
	 *
	 * Returns a short, polite, localized apology in the language detected
	 * from the conversation. Falls back to English if the language isn't
	 * in our hardcoded table.
	 *
	 * @param array $history Conversation history (array of role/content pairs).
	 * @return string Localized fallback message.
	 */
	private function get_ai_failure_message( $history ) {
		$lang = $this->detect_conversation_language( $history );

		$messages = array(
			'French'     => "Désolé, je rencontre un problème technique pour le moment. Pourriez-vous réessayer dans un instant ? Si le problème persiste, je peux vous mettre en relation avec notre équipe.",
			'Spanish'    => "Lo siento, estoy teniendo un problema técnico en este momento. ¿Podrías intentarlo de nuevo en un instante? Si el problema persiste, puedo conectarte con nuestro equipo.",
			'German'     => "Entschuldigung, ich habe gerade ein technisches Problem. Könntest du es in einem Moment noch einmal versuchen? Wenn das Problem weiterhin besteht, kann ich dich mit unserem Team verbinden.",
			'Italian'    => "Mi dispiace, sto riscontrando un problema tecnico in questo momento. Potresti riprovare tra un istante? Se il problema persiste, posso metterti in contatto con il nostro team.",
			'Portuguese' => "Desculpe, estou com um problema técnico no momento. Poderia tentar novamente em um instante? Se o problema persistir, posso conectá-lo com a nossa equipe.",
			'Dutch'      => "Sorry, ik ondervind op dit moment een technisch probleem. Kun je het zo meteen opnieuw proberen? Als het probleem aanhoudt, kan ik je met ons team in contact brengen.",
			'English'    => "Sorry, I'm having a technical issue right now. Could you try again in a moment? If the problem persists, I can connect you with our team.",
		);

		if ( isset( $messages[ $lang ] ) ) {
			return $messages[ $lang ];
		}

		return $messages['English'];
	}

	/**
	 * Detects the language of a conversation. Prefers the customer's own
	 * messages, falls back to the assistant's messages, and finally to the
	 * browser header / site locale.
	 *
	 * @param array $history Conversation history (array of role/content pairs).
	 * @return string Human-readable language name, or empty string if undetectable.
	 */
	public function detect_conversation_language( $history ) {
		$customer_only = '';
		$all_text      = '';
		foreach ( (array) $history as $m ) {
			$role    = isset( $m['role'] ) ? $m['role'] : '';
			$content = isset( $m['content'] ) ? (string) $m['content'] : '';
			if ( '' === $content ) {
				continue;
			}
			/** This filter is documented in normalize_message_roles(). */
			$clean = (string) apply_filters( 'ecomai_history_content_for_ai', $content, $m );
			if ( 'user' === $role ) {
				$customer_only .= $clean . "\n";
			}
			$all_text .= $clean . "\n";
		}

		$lang = $this->detect_text_language( $customer_only, $all_text );
		if ( $lang ) {
			return $lang;
		}

		// Fallback 1: browser Accept-Language header.
		$browser = $this->detect_browser_language();
		if ( $browser ) {
			return $browser;
		}

		// Fallback 2: site locale.
		$site_lang    = get_locale();
		$site_code    = substr( $site_lang, 0, 2 );
		$fallback_map = array(
			'en' => 'English', 'fr' => 'French', 'es' => 'Spanish', 'de' => 'German',
			'it' => 'Italian', 'pt' => 'Portuguese', 'nl' => 'Dutch', 'ar' => 'Arabic',
			'zh' => 'Chinese', 'ja' => 'Japanese', 'ko' => 'Korean', 'ru' => 'Russian',
		);
		return isset( $fallback_map[ $site_code ] ) ? $fallback_map[ $site_code ] : '';
	}

	/**
	 * The language a text is written in, from its characters and common words alone (no request
	 * header, no setting): "French", "German"… or '' when there is no clear sign. Used where the
	 * request is not the customer's (an agent's action in the admin, a scheduled task).
	 *
	 * @param string $customer_text   Concatenated customer-only messages.
	 * @param string $full_transcript Full transcript, used when the customer wrote almost nothing.
	 * @return string Language name or ''.
	 */
	public static function text_language( $customer_text, $full_transcript = '' ) {
		$sample = trim( (string) $customer_text );

		// If the customer wrote almost nothing, also look at the transcript so
		// very short greetings still get a language signal.
		if ( mb_strlen( $sample ) < 10 && ! empty( $full_transcript ) ) {
			$sample = $sample . "\n" . $full_transcript;
		}

		$sample_lower = mb_strtolower( $sample );

		if ( mb_strlen( $sample_lower ) >= 3 ) {
			// Score each candidate language by distinctive markers.
			$scores = array(
				'French'     => 0,
				'Spanish'    => 0,
				'German'     => 0,
				'Italian'    => 0,
				'Portuguese' => 0,
				'Dutch'      => 0,
				'Russian'    => 0,
				'Arabic'     => 0,
				'Chinese'    => 0,
				'Japanese'   => 0,
				'English'    => 0,
			);

			// Character-class signals (strong).
			if ( preg_match_all( '/[àâçéèêëîïôùûœÉÈÊÀÂÇÎÏÔÙÛŒ]/u', $sample, $m ) ) {
				$scores['French'] += count( $m[0] ) * 3;
			}
			if ( preg_match_all( '/[ñáíóúü¿¡]/u', $sample, $m ) ) {
				$scores['Spanish'] += count( $m[0] ) * 3;
			}
			if ( preg_match_all( '/[äöüß]/u', $sample_lower, $m ) ) {
				$scores['German'] += count( $m[0] ) * 3;
			}
			if ( preg_match_all( '/[àèéìòù]/u', $sample_lower, $m ) ) {
				// Italian shares some with French; weaker weight here.
				$scores['Italian'] += count( $m[0] );
			}
			if ( preg_match_all( '/[ãõáâéêíóôú]/u', $sample_lower, $m ) ) {
				$scores['Portuguese'] += count( $m[0] );
			}
			if ( preg_match_all( '/[а-яА-ЯёЁ]/u', $sample, $m ) ) {
				$scores['Russian'] += count( $m[0] ) * 2;
			}
			if ( preg_match_all( '/[\x{0600}-\x{06FF}]/u', $sample, $m ) ) {
				$scores['Arabic'] += count( $m[0] ) * 2;
			}
			if ( preg_match_all( '/[\x{4E00}-\x{9FFF}]/u', $sample, $m ) ) {
				$scores['Chinese'] += count( $m[0] ) * 2;
			}
			if ( preg_match_all( '/[\x{3040}-\x{30FF}]/u', $sample, $m ) ) {
				$scores['Japanese'] += count( $m[0] ) * 2;
			}

			// Keyword signals (moderate). Use word boundaries where possible.
			$keywords = array(
				'French'     => array( 'bonjour', 'merci', 'salut', 'oui', 'non', 'c\'est', 'je ', 'vous', 'pour', 'avec', 'cette', 'comment', 'pourquoi', 'problème', 'commande', 'livraison' ),
				'Spanish'    => array( 'hola', 'gracias', 'buenos', 'por favor', 'donde', 'cómo', 'porqué', 'pedido', 'envío', 'problema', 'estoy', 'quiero' ),
				'German'     => array( 'hallo', 'danke', 'guten', 'bitte', 'warum', 'wie geht', 'bestellung', 'versand', 'problem', 'ich bin', 'möchte', 'nicht', 'meine', 'lieferung', 'wo ist', 'können sie' ),
				'Italian'    => array( 'ciao', 'grazie', 'buongiorno', 'prego', 'perché', 'ordine', 'spedizione', 'problema', 'voglio', 'vorrei' ),
				'Portuguese' => array( 'olá', 'obrigado', 'obrigada', 'por favor', 'pedido', 'envio', 'problema', 'gostaria', 'quero', 'você', 'não', 'encomenda', 'meu ', 'bom dia', 'boa tarde', 'onde está' ),
				'Dutch'      => array( 'hallo', 'bedankt', 'dank je', 'dank u', 'alstublieft', 'bestelling', 'bestelnummer', 'verzending', 'probleem', 'ik wil', 'graag', 'mijn ', 'niet', 'waar is', 'kunt u', 'goedemorgen', 'goedemiddag' ),
				'English'    => array( 'hello', 'hi ', 'hey', 'thanks', 'thank you', 'please', 'order', 'shipping', 'delivery', 'problem', 'help', 'where', 'what', 'how', 'why', 'i want', 'i need', 'can you' ),
			);

			foreach ( $keywords as $lang => $words ) {
				foreach ( $words as $w ) {
					$count = mb_substr_count( $sample_lower, $w );
					if ( $count > 0 ) {
						$scores[ $lang ] += $count * 2;
					}
				}
			}

			// Pick the winner if there's a clear signal.
			arsort( $scores );
			$top  = key( $scores );
			$best = current( $scores );
			if ( $best >= 2 ) {
				return $top;
			}
		}
		return '';
	}

	/**
	 * Detect the language used in a conversation, preferring the
	 * customer's own messages as ground truth.
	 *
	 * Strategy:
	 *   1. Character-frequency + keyword heuristics against the customer's text
	 *      (the AI's replies may be misconfigured and are therefore unreliable).
	 *   2. Fall back to the browser's Accept-Language header.
	 *   3. Fall back to the configured response language option (if fixed).
	 *
	 * Returns a human-readable language name matching detect_browser_language()
	 * (e.g., "English", "French") or empty string if undetectable.
	 *
	 * @param string $customer_text   Concatenated customer-only messages.
	 * @param string $full_transcript Full transcript including AI replies.
	 * @return string Language name or empty.
	 */
	public function detect_text_language( $customer_text, $full_transcript = '' ) {
		$lang = self::text_language( $customer_text, $full_transcript );
		if ( '' !== $lang ) {
			return $lang;
		}

		// Fallback 1: browser Accept-Language header.
		$browser = $this->detect_browser_language();
		if ( ! empty( $browser ) ) {
			return $browser;
		}

		// Fallback 2: configured response language (if fixed, not 'auto').
		$configured = get_option( 'ecomai_response_language', 'auto' );
		if ( 'auto' !== $configured ) {
			$lang_map = array(
				'en' => 'English',    'fr' => 'French',      'es' => 'Spanish',
				'de' => 'German',     'it' => 'Italian',     'pt' => 'Portuguese',
				'nl' => 'Dutch',      'sv' => 'Swedish',     'no' => 'Norwegian',
				'da' => 'Danish',     'pl' => 'Polish',      'ru' => 'Russian',
				'ar' => 'Arabic',     'zh' => 'Chinese',     'ja' => 'Japanese',
				'ko' => 'Korean',
			);
			if ( isset( $lang_map[ $configured ] ) ) {
				return $lang_map[ $configured ];
			}
		}

		return '';
	}

	/**
	 * Extracts the first order ID from a text string.
	 *
	 * Matches: #123, order 123, order #123, order number 123,
	 * or a standalone number when context mentions "order".
	 *
	 * @param string $text Text to search.
	 * @return int Order ID or 0.
	 */
	private function extract_order_id( $text, $allow_bare_number = true ) {
		// Pattern 1:  #123
		if ( preg_match( '/#(\d+)/', $text, $m ) ) {
			return absint( $m[1] );
		}
		// "Ordered 10 days ago", "2 items", "le 03/11/2026", "49,90 €": numbers that count or date
		// something are taken out first, so they are not read as an order number.
		$text = self::without_counted_numbers( $text );
		// Pattern 2:  order 123, order number 123, commande 123, numéro 123, pedido 123,
		//             Bestellnummer 123, bestelnummer 123, numero d'ordine 123
		$text = str_replace( '’', "'", $text );
		if ( preg_match( '/(?:' . self::order_word_pattern() . '|(?<![\p{L}])n[uú]m[eé]ro)[\s:#]*' . self::order_qualifier_pattern() . '[\s:#]*(\d+)/iu', $text, $m ) ) {
			return absint( $m[1] );
		}
		// Pattern 3:  just a bare number in a message that also mentions an order or its tracking
		if ( preg_match( '/' . self::order_word_pattern() . '|suivi|suivre|tracking|seguimiento|rastreio|rastreamento|sendungsverfolgung|tracciamento|track\s?(?:&|and|en)\s?trace/iu', $text ) && preg_match( '/\b(\d+)\b/', $text, $m ) ) {
			return absint( $m[1] );
		}
		// Pattern 4:  bare number (2+ digits) — common when user replies to "what's your order number?"
		//             Only matches if the entire message is short (likely just the number + maybe email).
		//
		//             GUARDS:
		//             (a) $allow_bare_number = false when scanning history messages — history scan
		//                 should only use explicit patterns (1-3) to avoid false positives from
		//                 messages like "Code promo de 20%" where "20" looks like an order ID.
		//             (b) Skip if message contains % or promo/coupon/discount keywords — these
		//                 are percentage references, never order IDs.
		if ( $allow_bare_number ) {
			$stripped = trim( $text );
			$is_promo_context = preg_match( '/[%]|promo|coupon|réduction|remise|discount|reduction|descuento|cup[oó]n|rabatt|gutschein|sconto|codice sconto|desconto|cupom|korting|kortingscode/iu', $stripped );
			// A number on its own is an order number only when the message is little more than that
			// number ("251564", "c'est le 251564"): three words at most beside it.
			$beside = preg_split( '/\s+/u', trim( preg_replace( '/[\w.+-]+@[\w.-]+\.\w{2,}|[\d\p{P}\p{S}]+/u', ' ', $stripped ) ), -1, PREG_SPLIT_NO_EMPTY );
			if ( ! $is_promo_context && strlen( $stripped ) < 80 && count( (array) $beside ) <= 3 && preg_match( '/\b(\d{2,})\b/', $stripped, $m ) ) {
				return absint( $m[1] );
			}
		}
		return 0;
	}

	/**
	 * A message without the numbers that count or date something: durations ("10 jours",
	 * "2 weeks ago"), quantities ("3 articles"), amounts ("49,90 €"), dates ("03/11/2026",
	 * "le 3 novembre"), times ("14h30") and percentages.
	 *
	 * @param string $text Customer message.
	 * @return string
	 */
	public static function without_counted_numbers( $text ) {
		$text  = (string) $text;
		$units = 'jours?|days?|semaines?|weeks?|mois|months?|ans?|ann[ée]es?|years?|heures?|hours?|hrs?|minutes?|mins?|secondes?|seconds?'
			. '|articles?|items?|produits?|products?|pi[èe]ces?|colis|parcels?|packages?|paquets?|fois|times?|unit[ée]s?|units?|exemplaires?|kg|cm|mm|ml'
			. '|d[ií]as?|semanas?|meses|a[ñn]os?|horas?|minutos?|segundos?|tage?n?|wochen?|monate?n?|jahre?n?|stunden?|minuten?|sekunden?|giorn[io]|settiman[ae]|mes[ei]|ann[io]|or[ae]|minuti|secondi'
			. '|dagen|weken|maanden|jaren|uur|uren|seconden'
			. '|unidad(?:es)?|unidades|art[ií]culos?|productos?|produtos?|itens|pe[çc]as|piezas|st(?:ü|ue)ck(?:e)?|artikel(?:n|en)?|produkte?|stuks?|producten|pezz[io]|articol[io]|prodott[io]|unit[àa]|paquetes?|pacotes?|pakete?|pakketten|pakjes?|pacchi|pacco';
		$months = 'janvier|f[ée]vrier|mars|avril|mai|juin|juillet|ao[uû]t|septembre|octobre|novembre|d[ée]cembre|january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|f[ée]v|apr|avr|jun|jul|juil|aug|sep|sept|oct|nov|dec|d[ée]c'
			// Spanish, Portuguese, German, Dutch, Italian.
			. '|enero|febrero|marzo|abril|mayo|junio|julio|agosto|septiembre|setiembre|octubre|noviembre|diciembre'
			. '|janeiro|fevereiro|mar[çc]o|maio|junho|julho|setembro|outubro|novembro|dezembro'
			. '|januar|februar|m[äa]rz|maerz|juni|juli|oktober|dezember'
			. '|januari|februari|maart|mei|augustus|oktober'
			. '|gennaio|febbraio|aprile|maggio|giugno|luglio|settembre|ottobre|dicembre';
		$patterns = array(
			'/\b\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4}\b/u',                          // 03/11/2026
			'/\b\d{4}-\d{2}-\d{2}\b/u',                                            // 2026-11-03
			'/\b\d{1,2}\s?[h:]\s?\d{2}\b/iu',                                      // 14h30, 14:30
			'/\b\d{1,2}(?:er|e|st|nd|rd|th|º|°|\.)?\s*(?:de\s+)?(?:' . $months . ')\b\.?(?:\s+(?:de\s+)?\d{4})?/iu', // 3 novembre 2026, 3 de diciembre, 3. Dezember
			'/\b(?:' . $months . ')\.?\s+\d{1,2}(?:st|nd|rd|th)?\b(?:,?\s+\d{4})?/iu',     // November 3, 2026
			'/[€$£]\s?\d+(?:[.,]\d+)?/u',                                          // €49.90
			'/\b\d+(?:[.,]\d+)?\s?(?:€|\$|£|%|euros?|eur|dollars?|usd|gbp|reais|real|brl|chf)(?![\p{L}\d])/iu', // 49,90 €
			'/\b\d+(?:[.,]\d+)?\s?(?:' . $units . ')(?![\p{L}\d])/iu',              // 10 jours, 3 articles
			// A postal address: "12 rue des Lilas", "12 bis, avenue Foch", "69003 Lyon", "221B Baker Street".
			'/\b\d{1,4}\s?(?:bis|ter|[a-d])?\s*,?\s+(?:rue|avenue|av|boulevard|bd|chemin|impasse|all[ée]e|place|route|quai|cours|square|passage|lotissement|r[ée]sidence|street|st|road|rd|lane|drive|way|calle|avenida|plaza|rua|travessa|via|viale|piazza|corso|stra[sß]e)(?![\p{L}])\.?/iu',
			'/\b\d{4}\s?[A-Z]{2}\s+(?=\p{Lu}[\p{L}\-\']{2,})/u',                  // 1012 AB Amsterdam (Dutch postcode)
			'/\b\d{4,5}\s+(?=\p{Lu}[\p{L}\-\']{2,})/u',                             // 69003 Lyon
			'/\b(?:cedex|bp|cs|apt|appt|appartement|b[âa]timent|b[âa]t|[ée]tage|porte|code)\s*\.?\s*\d+\b/iu',
		);
		return (string) preg_replace( $patterns, ' ', $text );
	}

	/**
	 * Extracts the first email address from a text string.
	 *
	 * @param string $text Text to search.
	 * @return string Email or empty string.
	 */
	private function extract_email( $text ) {
		if ( preg_match( '/[\w.+-]+@[\w.-]+\.\w{2,}/', $text, $m ) ) {
			return sanitize_email( $m[0] );
		}
		return '';
	}

	/**
	 * Resolves live order data from the conversation.
	 *
	 * Looks up ONE order only.  Priority: current message, then most recent
	 * history message.  For guests the e-mail address may come from any message.
	 *
	 * @param string $message       Current user message.
	 * @param array  $history       Conversation history including current message.
	 * @param string $session_id    Chat session ID.
	 * @param array  $context       Context of the answer.
	 * @return string Order data text, or empty string.
	 */
	private function resolve_order_context( $message, $history, $session_id = '', $context = array() ) {

		// Diagnostic logging — records each decision point so we can pinpoint
		// why order lookup fails in production. Logs to /wp-content/debug.log when
		// WP_DEBUG_LOG is enabled. Safe on all installs: ecomai_log() is a no-op when
		// logging is disabled.
		$log = function( $msg ) {
			ecomai_log( '[ECOMAI Order] ' . $msg );
		};

		$msg_preview = function_exists( 'mb_substr' ) ? mb_substr( $message, 0, 160 ) : substr( $message, 0, 160 );
		$log( sprintf( 'resolve_order_context START msg="%s" history_count=%d', str_replace( "\n", ' ', $msg_preview ), count( $history ) ) );

		if ( ! function_exists( 'wc_get_order' ) ) {
			$log( 'WooCommerce not loaded (wc_get_order missing) → empty result' );
			return '';
		}

		// What the visitor has given as proof so far: the last e-mail address in
		// any of their messages. Also whether any of their messages is about an
		// order at all (in the shop's language too, not only in English), so the
		// notes below are added to order conversations only.
		$email        = '';
		$about_orders = false;
		$own_order    = false; // the customer is asking about an order of theirs, not about delivery or returns in general
		foreach ( $history as $msg ) {
			if ( ( $msg['role'] ?? '' ) !== 'user' ) {
				continue;
			}
			$text        = (string) ( $msg['content'] ?? '' );
			$found_email = $this->extract_email( $text );
			if ( $found_email ) {
				$email = $found_email;
			}
			if ( $this->text_is_about_orders( $text ) ) {
				$about_orders = true;
			}
			if ( $this->text_is_about_own_order( $text ) ) {
				$own_order = true;
			}
		}
		/**
		 * Filters whether the conversation is about one of the customer's own orders.
		 *
		 * @param bool  $own_order Result of reading the customer's messages.
		 * @param array $history   Messages, the current one included.
		 * @param array $context   Context of the answer.
		 */
		$own_order = (bool) apply_filters( 'ecomai_conversation_about_own_order', $own_order, $history, (array) $context );
		if ( $own_order ) {
			$about_orders = true;
		}
		// 1. Find order ID — the current message, then history (reverse).
		// E-mail addresses and phone numbers are taken out first: "06 12 34 56 78"
		// typed as contact detail used to be read as order number 6.
		/**
		 * Filters the order number the message is about (0: read it from the messages).
		 *
		 * @param int    $order_id 0.
		 * @param string $message  Visitor's message.
		 * @param array  $context  Context of the answer.
		 */
		$order_id        = absint( apply_filters( 'ecomai_message_order_id', 0, $message, (array) $context ) );
		$order_id_source = $order_id ? 'filter' : '';
		if ( ! $order_id ) {
			$order_id = $this->explicit_order_number( $message );
			if ( ! $order_id ) {
				$order_id = $this->extract_order_id( $this->strip_contact_details( $message ) );
			}
			$order_id_source = $order_id ? 'current_message' : '';
		}
		if ( ! $order_id ) {
			// History scan uses $allow_bare_number=false so bare numbers like "20" in
			// "Code promo de 20%" are never extracted as order IDs from history messages.
			// Patterns 1-3 (explicit #NNN, "order NNN", etc.) still work in history.
			for ( $i = count( $history ) - 2; $i >= 0; $i-- ) {
				if ( ( $history[ $i ]['role'] ?? '' ) === 'user' ) {
					$order_id = $this->explicit_order_number( (string) $history[ $i ]['content'] );
					if ( ! $order_id ) {
						$order_id = $this->extract_order_id( $this->strip_contact_details( (string) $history[ $i ]['content'] ), false );
					}
					if ( $order_id ) {
						$order_id_source = 'history[' . $i . ']';
						break;
					}
				}
			}
		}
		$log( sprintf( 'extracted order_id=%d source=%s about_orders=%s', (int) $order_id, $order_id_source ?: 'none', $about_orders ? 'yes' : 'no' ) );

		$is_staff      = is_user_logged_in() && current_user_can( 'manage_woocommerce' );
		$account_email = ( is_user_logged_in() && ! $is_staff ) ? (string) wp_get_current_user()->user_email : '';

		$order = false;
		if ( $order_id ) {
			$order = wc_get_order( $order_id );
			if ( $order && ! ( $order instanceof WC_Order ) ) {
				$order = false; // a refund or another record type is not an order a customer can ask about
			}
		}

		// ----------------------------------------------------------------
		// A. No order number.
		// ----------------------------------------------------------------
		if ( ! $order_id ) {
			if ( ! $about_orders ) {
				$log( 'no order_id and the conversation is not about an order → returning empty' );
				return '';
			}

			// Signed-in customer: their own recent orders.
			if ( is_user_logged_in() ) {
				$own = $this->get_logged_in_user_orders( true );
				if ( '' !== $own ) {
					$log( 'no order_id, logged-in user with an order question → returning recent orders list' );
					return $own;
				}
			}

			// A signed-in customer's account e-mail counts as the e-mail.
			$lookup_email = $email ? $email : $account_email;
			/**
			 * An order found without its number, with other details the customer gave.
			 *
			 * @param string $found '' when nothing was looked up; else the text for the assistant
			 *                      (order data, or a note starting with ORDER_NOTE).
			 * @param array  $args  email (typed, or the signed-in account's), history, session_id.
			 */
			$found = (string) apply_filters( 'ecomai_order_lookup_without_number', '', array(
				'email'      => $lookup_email,
				'history'    => $history,
				'session_id' => $session_id,
			) );
			if ( '' !== $found ) {
				$log( 'no order_id → answered by the ecomai_order_lookup_without_number filter' );
				return $found;
			}

			// A general question (delivery times, the return policy) is not a request to find
			// an order: nothing is added, and the assistant answers it from the shop's knowledge.
			if ( ! $own_order ) {
				$log( 'order topic in general, not an order of the customer\'s → returning empty' );
				return '';
			}

			// Nothing to look up with. Say so plainly: the assistant must not
			// tell a customer it "searched and found nothing" when no search ran.
			$log( 'order question without enough details → no lookup, asking for proof' );
			return self::ORDER_NOTE . ' NO ORDER LOOKUP HAS BEEN RUN, because there is not enough to identify an order yet'
				. ( $lookup_email ? ' (so far the customer gave an e-mail address)' : '' )
				. '. Do NOT say that you searched, checked or found nothing. ' . $this->order_proof_text( 'ask', $history )
				. ( is_user_logged_in() ? ' The customer is signed in, and no order is attached to this account.' : '' );
		}

		// ----------------------------------------------------------------
		// B. An order number was given.
		// ----------------------------------------------------------------
		// What a visitor is told in every case where the order cannot be shown:
		// unknown number, no proof yet, or proof that does not match. One
		// wording for all three, so the chat cannot be used to find out which
		// order numbers exist or which detail was wrong.
		$unverified = self::ORDER_NOTE . " Order #{$order_id}: not verified, so nothing about it may be shared. " . $this->order_proof_text( 'unverified', $history );

		if ( ! $order ) {
			$log( sprintf( 'wc_get_order(%d) returned FALSE — order not in store', $order_id ) );
			return $is_staff ? self::ORDER_NOTE . " Order #{$order_id}: not found in the store." : $unverified;
		}
		$log( sprintf( 'wc_get_order(%d) FOUND — status=%s customer_id=%d billing_email=%s billing_phone=%s',
			$order_id,
			$order->get_status(),
			(int) $order->get_customer_id(),
			// Masked: this line is written before the visitor has proven the order is theirs.
			ecomai_mask( $order->get_billing_email() ),
			ecomai_mask( $order->get_billing_phone() )
		) );

		// Shop staff see any order.
		if ( $is_staff ) {
			$log( 'logged-in admin/shop_manager → returning formatted order' );
			// Staff can change any order in the admin: a request made in the chat about it (a test of
			// the order actions, or a staff member helping a customer) is carried out like a
			// customer's, instead of being dropped without a word.
			$this->remember_verified_order( $order, $session_id );
			return $this->format_order_for_prompt( $order );
		}

		$billing_email = strtolower( trim( (string) $order->get_billing_email() ) );

		// Signed-in customer: the order is theirs when it is attached to their
		// account, or when it was paid without signing in under the same e-mail
		// address as the account (order number + that address is the proof a
		// guest gives too).
		if ( is_user_logged_in() ) {
			if ( (int) $order->get_customer_id() === get_current_user_id() ) {
				$log( 'logged-in customer owns order → returning formatted order' );
				$this->remember_verified_order( $order, $session_id );
				return $this->format_order_for_prompt( $order );
			}
			// This is the same proof a guest gives by typing the order number and the billing
			// e-mail address, no more: an account's address is not verified by WordPress, so it
			// is worth exactly what a typed address is worth. It is counted against the same
			// lookup limit, so an account cannot be used to try order numbers faster than a guest.
			if ( $account_email && $billing_email ) {
				if ( ! ECOMAI_Rate_Guard::allow( 'order_lookup', false ) ) {
					$log( 'order lookup limit reached for this address' );
					return self::ORDER_NOTE . " Order #{$order_id}: too many order lookups from this visitor in a short time. Tell the customer to try again in a few minutes.";
				}
				if ( strtolower( trim( $account_email ) ) === $billing_email ) {
					$log( 'logged-in customer: order paid as a guest under the account e-mail → returning formatted order' );
				$this->remember_verified_order( $order, $session_id );
					return $this->format_order_for_prompt( $order );
				}
			}
			$log( sprintf( 'logged-in user %d is not the order\'s account (customer_id %d) and the account e-mail differs → trying the details typed in the chat', get_current_user_id(), (int) $order->get_customer_id() ) );
		}

		if ( $session_id && apply_filters( 'ecomai_order_verified_for_session', false, $order, $session_id ) ) {
			$log( 'visitor verified this order earlier in the session → returning formatted order' );
				$this->remember_verified_order( $order, $session_id );
			return $this->format_order_for_prompt( $order );
		}

		$log( sprintf( 'e-mail typed in the chat: %s', $email ? ecomai_mask( $email ) : '(none)' ) );
		if ( $email ) {
			if ( ! ECOMAI_Rate_Guard::allow( 'order_lookup', false ) ) {
				$log( 'order lookup limit reached for this address' );
				return self::ORDER_NOTE . " Order #{$order_id}: too many order lookups from this visitor in a short time. Tell the customer to try again in a few minutes.";
			}
			if ( $billing_email && strtolower( trim( $email ) ) === $billing_email ) {
				$log( 'email matched → returning formatted order' );
				$this->remember_verified_order( $order, $session_id );
				return $this->format_order_for_prompt( $order );
			}
		}

		/**
		 * The order the number names, proven with something else than its billing e-mail address.
		 *
		 * @param string   $text  '' when not proven; else the text for the assistant (order data, or a
		 *                        note starting with ORDER_NOTE).
		 * @param WC_Order $order The order.
		 * @param array    $args  history, session_id, rate_checked (this lookup was already counted
		 *                        against the visitor's lookup limit).
		 */
		$other = (string) apply_filters( 'ecomai_order_lookup_other_proof', '', $order, array(
			'history'      => $history,
			'session_id'   => $session_id,
			'rate_checked' => (bool) $email,
		) );
		if ( '' !== $other ) {
			$log( 'answered by the ecomai_order_lookup_other_proof filter' );
			return $other;
		}

		$log( $email ? 'the e-mail did not match → not verified' : 'no matching proof given → asking for proof' );
		return $unverified;
	}

	/**
	 * Start of every order-lookup message that is an instruction for the assistant, not order data.
	 */
	const ORDER_NOTE = 'ORDER LOOKUP NOTE:';

	/**
	 * Whether a text is about an order (tracking, delivery, refund, confirmation...).
	 * English, French, Spanish, Portuguese, German, Dutch and Italian stems.
	 *
	 * @param string $text Customer message.
	 * @return bool
	 */
	private function text_is_about_orders( $text ) {
		return (bool) preg_match(
			'/(?<![\p{L}])(order|tracking|track my|shipment|shipping|shipped|delivery|deliver|parcel|package|refund|cancel|invoice|receipt|confirmation'
			. '|commande|suivi|suivre|livraison|livr[ée]|colis|exp[ée]di|rembours|annul|facture'
			. '|pedido|env[ií]o|entrega|reembolso|bestellung|lieferung|sendung|paket|r[üu]ckerstattung|ordine|spedizione|consegna|rimborso'
			. '|encomenda|rastreio|rastreamento|devolu|fatura|factura|seguimiento|rechnung|stornier|bestelnummer|bestellnummer|fattura|annull|tracciamento'
			. '|bestelling|levering|verzending|pakket|zending|terugbetal|factuur|retour)/iu',
			(string) $text
		);
	}

	/**
	 * Whether a text is about an order OF THE CUSTOMER'S ("where is my order", "suivre ma
	 * commande", "pas reçu de confirmation"), as opposed to a general question about delivery
	 * or returns.
	 *
	 * @param string $text Customer message.
	 * @return bool
	 */
	private function text_is_about_own_order( $text ) {
		return (bool) preg_match(
			'/(?<![\p{L}])(?:'
			. '(?:my|mon|ma|mes|mi|mis|mein|meine|meiner|meinen|il mio|la mia|meu|minha|meus|minhas|o meu|a minha|mijn)\s+(?:\p{L}+\s+)?(?:order|parcel|package|delivery|refund|invoice|commande|colis|livraison|remboursement|facture|pedido|paquete|factura|reembolso|encomenda|pacote|entrega|fatura|bestellung|paket|lieferung|rechnung|ordine|pacco|fattura|rimborso|bestelling|pakket|levering|zending|factuur)'
			. '|track(?:ing)?\b|where\s+is|suivre|suivi\s+de|o[uù]\s+(?:en\s+)?est|d[oó]nde\s+est[aá]|onde\s+est[aá]|wo\s+ist|wo\s+bleibt|waar\s+is|dov\W?[eè]|rastre(?:io|ar|amento)'
			. '|not\s+received|never\s+(?:received|arrived)|pas\s+(?:encore\s+)?re[çc]u|rien\s+re[çc]u|jamais\s+re[çc]u|no\s+he\s+recibido|no\s+(?:me\s+)?ha\s+llegado|n[aã]o\s+(?:recebi|chegou)|nicht\s+(?:erhalten|angekommen)|non\s+ho\s+ricevuto|non\s+[èe]\s+arrivat|niet\s+(?:ontvangen|aangekomen)'
			. '|confirmation|confirmaci[oó]n|confirma[çc][aã]o|best[äa]tigung|conferma|bevestiging'
			. '|bestellnummer|bestelnummer|bestelstatus|estado\s+del?\s+pedido|status\s+do\s+pedido|n[uú]mero\s+(?:de|do|del)\s+pedido|stato\s+dell\W?ordine'
			. '|order\s+(?:status|number)|num[ée]ro\s+de\s+commande|[ée]tat\s+de\s+(?:la|ma)\s+commande|j\W?ai\s+command[ée]|i\s+ordered|d[ée]bit[ée]|charged'
			. ')/iu',
			(string) $text
		);
	}

	/**
	 * An order number the customer announced as one: "#12345", "order 12345", "commande n° 12345".
	 * Read before phone numbers are taken out of the message, so a long order number written
	 * that way is never mistaken for a phone number.
	 *
	 * @param string $text Customer message.
	 * @return int Order number, or 0.
	 */
	private function explicit_order_number( $text ) {
		$text = $this->strip_contact_details( $text, true );
		if ( preg_match( '/#\s?(\d{1,12})(?!\d)/', $text, $m ) ) {
			return absint( $m[1] );
		}
		$text = self::without_counted_numbers( $text );
		$text = str_replace( '’', "'", $text );
		// "order 123", "Bestellnummer 123", "pedido nº 123", or "número do pedido 123".
		$announced = '(?:' . self::order_word_pattern() . '\s*' . self::order_qualifier_pattern()
			. '|(?<![\p{L}])n[uú]m[eé]ro\s+(?:de|del|do|da|d\')\s*(?:la\s+)?(?:commande|pedido|encomenda|ordine))';
		if ( preg_match( '/' . $announced . '\s*[:#]?\s*(\d{1,12})(?!\d)/iu', $text, $m ) ) {
			return absint( $m[1] );
		}
		return 0;
	}

	/**
	 * The word for an order in English, French, Spanish, Portuguese, German, Dutch and Italian,
	 * as a regular-expression fragment (case-insensitive, Unicode). It must start a word, and it
	 * must not be a longer word ("bestellingen", "pedidos" are not followed by a number here).
	 *
	 * @return string
	 */
	private static function order_word_pattern() {
		return '(?<![\p{L}])(?:order(?:\s?(?:nummer|number))?|commande|pedido|encomenda|bestell(?:nummer|ung)|auftrag(?:snummer)?|bestel(?:nummer|ling)|ordine)(?![\p{L}])';
	}

	/**
	 * What may stand between the word for an order and its number: "number", "no.", "nr.",
	 * "n°", "nº", "n.º", "id", "#", "número", "de commande", "do pedido", "d'ordine"... optional.
	 *
	 * @return string
	 */
	private static function order_qualifier_pattern() {
		return '(?:(?:number|nummer|nr\.?|no\.?|n\.?\s?[°º]|n\.|num\.|n[uú]m[eé]ro|id|#)(?![\p{L}])|(?:de|del|do|da|d\'|dell\'|della)\s*(?:la\s+)?(?:commande|pedido|encomenda|ordine)(?![\p{L}]))?';
	}

	/**
	 * A message without its e-mail addresses (and, when asked, with only them removed), so a
	 * phone number or an address is not read as an order number, and digits inside an e-mail
	 * address are not read as a phone number.
	 *
	 * @param string $text        Customer message.
	 * @param bool   $emails_only Remove e-mail addresses only (used before looking for a phone number).
	 * @return string
	 */
	private function strip_contact_details( $text, $emails_only = false ) {
		$text = preg_replace( '/[\w.+-]+@[\w.-]+\.\w{2,}/u', ' ', (string) $text );
		if ( $emails_only ) {
			return $text;
		}
		// Phone numbers: at least nine digits, written together or in groups ("06 12 34 56 78", "+33 6 12 34 56 78").
		return preg_replace( '/(?<!\d)(?:\+|00)?\d(?:[\s.\-]?\d){8,14}(?!\d)/u', ' ', $text );
	}

	/**
	 * What the assistant asks for to find an order (by default the order number and the billing
	 * e-mail address).
	 *
	 * @param string $where   'prompt' (Orders section), 'ask' (not enough details yet),
	 *                        'unverified' (the order is not proven).
	 * @param array  $history Messages so far.
	 * @return string
	 */
	public function order_proof_text( $where, $history = array() ) {
		$defaults = array(
			'prompt'     => 'An order is found with its order number and the billing email address used for it: ask the customer for both. ',
			'ask'        => 'Ask the customer for the order number and the billing e-mail address used for the order. With both you can find the order.',
			'unverified' => 'Ask the customer for the billing e-mail address used for that order. If they already gave one, tell them the details do not match our records for that order number and ask them to check the number and the e-mail address, without saying which one is wrong.',
		);
		/**
		 * What the assistant asks for to find an order.
		 *
		 * @param string $text    Wording.
		 * @param string $where   'prompt', 'ask' or 'unverified'.
		 * @param array  $history Messages so far ('ask' and 'unverified' only).
		 */
		return (string) apply_filters( 'ecomai_order_proof_text', $defaults[ $where ] ?? '', $where, $history );
	}


	/**
	 * Returns a summary of recent orders for the logged-in user.
	 *
	 * @return string
	 */
	private function get_logged_in_user_orders( $empty_when_none = false ) {
		$user_id = get_current_user_id();
		if ( ! $user_id ) {
			return '';
		}

		$orders = wc_get_orders( array(
			'customer_id' => $user_id,
			'limit'       => 5,
			'orderby'     => 'date',
			'order'       => 'DESC',
		) );

		if ( empty( $orders ) ) {
			if ( $empty_when_none ) {
				return '';
			}
			return "The customer is logged in but has no orders in the store.";
		}

		$lines = array( "=== CUSTOMER'S RECENT ORDERS (from database) ===" );
		foreach ( $orders as $order ) {
			$items = array();
			foreach ( $order->get_items() as $item ) {
				$items[] = '"' . $item->get_name() . '" x' . $item->get_quantity();
			}
			$lines[] = sprintf(
				"- Order #%d | STATUS: %s | DATE: %s | TOTAL: %s | ITEMS: %s",
				$order->get_id(),
				wc_get_order_status_name( $order->get_status() ),
				$order->get_date_created()->date_i18n( 'd/m/Y' ),
				wp_strip_all_tags( $order->get_formatted_order_total() ),
				implode( ', ', $items )
			);
		}
		$lines[] = "=== END RECENT ORDERS ===";

		return implode( "\n", $lines );
	}

	/**
	 * Formats a WC_Order object into a text block for the AI prompt.
	 *
	 * @param WC_Order $order Order object.
	 * @return string
	 */
	private function format_order_for_prompt( $order ) {
		$items = array();
		foreach ( $order->get_items() as $item ) {
			$items[] = sprintf( '  - Product: "%s" | Quantity: %d | Price: %s', $item->get_name(), $item->get_quantity(), wp_strip_all_tags( wc_price( $item->get_total() ) ) );
		}

		$status_raw  = $order->get_status();
		$status_name = wc_get_order_status_name( $status_raw );

		$text  = "=== ORDER #{$order->get_id()} ===\n";
		$text .= "ORDER STATUS: {$status_name}\n";
		$text .= "ORDER DATE: " . $order->get_date_created()->date_i18n( 'd/m/Y H:i' ) . "\n";
		$text .= "ORDER TOTAL: " . wp_strip_all_tags( $order->get_formatted_order_total() ) . "\n";
		$text .= "PAYMENT METHOD: " . $order->get_payment_method_title() . "\n";
		$text .= "ITEMS IN ORDER:\n" . implode( "\n", $items ) . "\n";

		$billing = $order->get_formatted_billing_address();
		if ( $billing ) {
			$text .= "BILLING ADDRESS: " . str_replace( array( '<br/>', '<br />', '<br>' ), ', ', $billing ) . "\n";
		}

		$shipping = $order->get_formatted_shipping_address();
		if ( $shipping ) {
			$text .= "SHIPPING ADDRESS: " . str_replace( array( '<br/>', '<br />', '<br>' ), ', ', $shipping ) . "\n";
		}

		$text .= "CUSTOMER NAME: " . $order->get_formatted_billing_full_name() . "\n";
		$text .= "CUSTOMER EMAIL: " . $order->get_billing_email() . "\n";

		// Delivery: shipped or not, parcel, the carrier's latest update, and the rule that these facts win.
		$text .= $this->order_agent->shipping_facts_text( $order );

		$text .= "VIEW ORDER URL: " . $order->get_view_order_url() . "\n";
		$text .= "=== END ORDER #{$order->get_id()} ===";

		return $text;
	}

	/**
	 * How the assistant talks, whatever the subject: one greeting per conversation, short answers,
	 * one question at a time, no sending people to the page they are on, and replies the customer
	 * can tap. Added after the shop's own instructions so it holds for every tone.
	 *
	 * From 854 conversations of a live shop: the assistant said "Bonjour ! Je suis …" on almost
	 * every turn, its answers had a median of 873 characters, and it told people on the support
	 * page to go to the support page.
	 *
	 * @param array $history Messages so far (before the customer's new one).
	 * @param array $context Request context.
	 * @return string Text to append to the system prompt ('' when switched off by filter).
	 */
	private function conversation_manners( $history, $context ) {
		$already = false;
		foreach ( (array) $history as $msg ) {
			if ( in_array( $msg['role'] ?? '', array( 'assistant', 'human' ), true ) && '' !== trim( (string) ( $msg['content'] ?? '' ) ) ) {
				$already = true;
				break;
			}
		}
		$words = (int) apply_filters( 'ecomai_reply_word_target', 60, $context );
		$page  = function_exists( 'wp_get_raw_referer' ) ? (string) wp_get_raw_referer() : '';
		$page  = $page && 0 === strpos( $page, home_url() ) ? esc_url_raw( strtok( $page, '#' ) ) : '';

		$text  = "\n\n## How to talk (these rules come before any earlier instruction about style)\n";
		$text .= $already
			? "- This conversation is already under way. Do NOT greet again (no \"Hello\", \"Bonjour\", \"Hi there\"), do NOT give your name again, do NOT thank them for their message again. Start with the answer.\n"
			: "- This is your first reply: one short greeting at most, then the answer. Give your name only if the customer asks who they are talking to.\n";
		$text .= "- Keep it short: the answer first, in two to four short sentences (about {$words} words). Go longer only when the customer asks for steps or details, and then use a short numbered list. Do not repeat what they just told you, do not list things they did not ask about, do not end every message with an offer of more help.\n";
		$text .= "- When you need information, ask for ONE thing (two at most), not a list of questions.\n";
		foreach ( (array) $history as $msg ) {
			if ( 'human' === ( $msg['role'] ?? '' ) ) {
				$text .= "- Earlier in this conversation a person from the shop's team answered the customer. Treat what that person said as settled. If the customer says the matter is still not solved, do not repeat the same answer: say you will pass it back to the team and offer to put them in touch with a person again.\n";
				break;
			}
		}
		$text .= "- If you do not have the information, say so in one sentence and say what will get them an answer. Never fill the gap with general advice.\n";
		if ( '' !== $page ) {
			$text .= "- The customer is writing to you from this page: {$page} . They are already there: never tell them to go to it, to \"visit the support page\" or to use a form or chat found on it. Help them here, in this conversation.\n";
		}
		$text .= "- Replies the customer can tap: when your message ends with a question that has a few short, likely answers, add ONE last line in exactly this form: [[replies: first | second | third]] with two to four answers of at most four words each, written as the CUSTOMER would say them, in the customer's language (for example [[replies: Yes | No, another order]]). Never put your own questions or instructions there. Leave the line out when the question is open (a name, a date, a description) or when you ask nothing.\n";

		/**
		 * The "how to talk" rules added to every chat request.
		 *
		 * @param string $text    Rules (empty string to switch them off).
		 * @param array  $history Messages so far.
		 * @param array  $context Request context.
		 */
		return (string) apply_filters( 'ecomai_conversation_manners', $text, $history, $context );
	}

	/* ---------------------------------------------------------------------
	 * The order proven in a conversation, and what only the team can do
	 * ------------------------------------------------------------------ */

	/**
	 * Tells the rest of the site that this visitor has proved an order to be theirs in this conversation.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $session_id Chat session.
	 * @return void
	 */
	private function remember_verified_order( $order, $session_id ) {
		if ( $session_id && is_object( $order ) && method_exists( $order, 'get_id' ) ) {
			/**
			 * A visitor proved, in a conversation, that an order is theirs.
			 *
			 * @param WC_Order $order      Order.
			 * @param string   $session_id Chat session.
			 */
			do_action( 'ecomai_order_verified', $order, (string) $session_id );
		}
	}

	/**
	 * What the assistant is told about the things only the shop's team can do. A customer asks to
	 * cancel an order, change the address, return an item or get the invoice: the assistant must not
	 * promise it or pretend it is done, and leads them to a person.
	 *
	 * @return string
	 */
	private function team_only_rules() {
		$text  = "\n\n## Things only the shop's team can do\n";
		$text .= "You cannot cancel or change an order, change a delivery address, accept a return or an exchange, refund, send an invoice again or phone anyone, and you cannot register such a request for the team. ";
		$text .= "When a customer asks for one of these, say plainly that the shop's team handles it, never say or suggest that it is done, registered or passed on, and ";
		$text .= (bool) get_option( 'ecomai_escalation_enabled', 1 )
			? "offer to put them in touch with a person: they leave their contact details in the form that appears, and the team answers them.\n"
			: "tell them to contact the shop's team by e-mail or through the contact page.\n";
		return $text;
	}

	/**
	 * Runs a piece of code with the plugin's fixed sentences in the customer's language, so a
	 * French customer on an English site is not answered in French by the assistant and then
	 * told "Your request is registered" in English by the plugin.
	 *
	 * The customer's language is the one the chips already use (the response-language setting,
	 * else the browser's). When it is the site's, nothing is switched. When the plugin has no
	 * translation for it, English is used, as the sentence most people can read.
	 *
	 * @param callable $fn Code that builds the sentence(s).
	 * @return mixed What $fn returns.
	 */
	public function in_customer_language( $fn ) {
		$lang   = $this->resolve_chip_language();
		$site   = strtolower( substr( (string) determine_locale(), 0, 2 ) );
		$target = '';
		if ( $lang && $lang !== $site ) {
			$shipped = (array) apply_filters( 'ecomai_customer_locales', array( 'fr' => 'fr_FR', 'en' => 'en_US', 'de' => 'de_DE', 'es' => 'es_ES', 'it' => 'it_IT', 'pt' => 'pt_BR', 'nl' => 'nl_NL' ) );
			$target  = isset( $shipped[ $lang ] ) ? $shipped[ $lang ] : ( 'en' !== $site ? 'en_US' : '' );
		}
		if ( '' === $target ) {
			return $fn();
		}
		// The plugin's own files for that language are loaded even when WordPress itself has no
		// files for it (a German customer on a French site whose WordPress has only French).
		return self::in_site_language( $fn, $target );
	}

	/**
	 * Language version of the shop the visitor's current request comes from (WPML, Polylang), as
	 * sent by the chat. Set by note_visitor_page_language().
	 *
	 * @var string
	 */
	private static $visitor_page_lang = '';

	/**
	 * Keeps the language version of the shop the chat says the visitor is on, for
	 * visitor_language().
	 *
	 * @param array $context Page context sent by the chat.
	 * @return void
	 */
	public static function note_visitor_page_language( $context ) {
		$lang = is_array( $context ) ? sanitize_key( (string) ( $context['lang'] ?? '' ) ) : '';
		if ( '' !== $lang ) {
			self::$visitor_page_lang = $lang;
		}
	}

	/**
	 * The language the chat serves the visitor of this request in: the language version of the
	 * shop they are on (WPML, Polylang), else their browser's. Two letters ("de"), or ''.
	 * Only meaningful in the visitor's own requests (never in an agent's).
	 *
	 * @return string
	 */
	public static function visitor_language() {
		if ( '' !== self::$visitor_page_lang ) {
			return strtolower( substr( self::$visitor_page_lang, 0, 2 ) );
		}
		$header = isset( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) : '';
		return preg_match( '/^\s*([a-zA-Z]{2})(?![a-zA-Z])/', $header, $m ) ? strtolower( $m[1] ) : '';
	}

	/**
	 * A customer's message with the language they are served in ("lang"), so that what the team
	 * later writes into the conversation from the admin (closing note, hand-back…) is in that
	 * language. The key never reaches the AI provider (see normalize_message_roles()).
	 *
	 * @param array $message Message (role, content, timestamp).
	 * @return array
	 */
	public static function with_visitor_language( array $message ) {
		$lang = self::visitor_language();
		if ( '' !== $lang ) {
			$message['lang'] = $lang;
		}
		return $message;
	}

	/**
	 * The site's own language ("fr_FR"): the one set in Settings > General, not the language of the
	 * administrator looking at the admin, nor of a visitor's language version of the shop.
	 *
	 * @return string
	 */
	public static function site_locale() {
		$locale = (string) get_option( 'WPLANG', '' );
		if ( '' === $locale && is_multisite() ) {
			$locale = (string) get_site_option( 'WPLANG', '' );
		}
		if ( '' === $locale && defined( 'WPLANG' ) ) {
			$locale = (string) WPLANG;
		}
		/**
		 * The site's language, in which the plugin writes to the shop's team.
		 *
		 * @param string $locale Locale, "en_US" when none is set.
		 */
		return (string) apply_filters( 'ecomai_site_locale', '' !== $locale ? $locale : 'en_US' );
	}

	/**
	 * Languages the plugin has its customer texts in, by two-letter code.
	 *
	 * @return array e.g. array( 'de' => 'de_DE' ).
	 */
	private static function customer_locales() {
		return (array) apply_filters( 'ecomai_customer_locales', array( 'fr' => 'fr_FR', 'en' => 'en_US', 'de' => 'de_DE', 'es' => 'es_ES', 'it' => 'it_IT', 'pt' => 'pt_BR', 'nl' => 'nl_NL' ) );
	}

	/**
	 * The language a conversation is held in, as far as the plugin knows it: the fixed answer
	 * language of the settings, else the language the chat served the customer in (recorded with
	 * their messages: the shop's language version on a WPML / Polylang shop, else their browser's),
	 * else the language their messages are written in. Never the language of the request, so an
	 * agent's own admin language never counts.
	 *
	 * @param object|array $conversation Conversation row (with `messages`, JSON or decoded).
	 * @return string Two letters ("de"), or '' when unknown.
	 */
	public static function conversation_language( $conversation ) {
		$setting = (string) get_option( 'ecomai_response_language', 'auto' );
		if ( 'auto' !== $setting && '' !== $setting ) {
			return strtolower( substr( $setting, 0, 2 ) );
		}
		$row      = (array) $conversation;
		$messages = $row['messages_decoded'] ?? ( $row['messages'] ?? array() );
		if ( is_string( $messages ) ) {
			$messages = json_decode( $messages, true );
		}
		$messages = is_array( $messages ) ? $messages : array();

		$customer = '';
		foreach ( array_reverse( $messages ) as $msg ) {
			if ( ! is_array( $msg ) || 'user' !== ( $msg['role'] ?? '' ) ) {
				continue;
			}
			if ( ! empty( $msg['lang'] ) && preg_match( '/^[a-z]{2}$/', (string) $msg['lang'] ) ) {
				return (string) $msg['lang'];
			}
			// What the team writes for the customer (the hand-over form's summary) is not a sign.
			if ( empty( $msg['source'] ) && empty( $msg['kind'] ) ) {
				$customer .= (string) ( $msg['content'] ?? '' ) . "\n";
			}
		}
		$names = array(
			'English' => 'en', 'French' => 'fr', 'Spanish' => 'es', 'German' => 'de', 'Italian' => 'it',
			'Portuguese' => 'pt', 'Dutch' => 'nl', 'Russian' => 'ru', 'Arabic' => 'ar', 'Chinese' => 'zh', 'Japanese' => 'ja',
		);
		$name = self::text_language( $customer );
		return isset( $names[ $name ] ) ? $names[ $name ] : '';
	}

	/**
	 * The locale to write a conversation's fixed sentences in: the conversation's language when the
	 * plugin has its texts in it (English when it has not), else the site's language.
	 *
	 * @param object|array $conversation Conversation row.
	 * @return string Locale ("de_DE").
	 */
	public static function conversation_locale( $conversation ) {
		$site = self::site_locale();
		$lang = self::conversation_language( $conversation );
		if ( '' === $lang || 0 === strpos( strtolower( $site ), $lang ) ) {
			return $site;
		}
		$shipped = self::customer_locales();
		return isset( $shipped[ $lang ] ) ? (string) $shipped[ $lang ] : 'en_US';
	}

	/**
	 * Runs a piece of code with the plugin's texts in a conversation's language (see
	 * conversation_locale()): for what the team writes into the conversation from the admin (the
	 * closing note, "connected with…", the hand-back), which must not be in the agent's own admin
	 * language.
	 *
	 * @param object|array $conversation Conversation row.
	 * @param callable     $fn           Code that builds the text(s).
	 * @return mixed What $fn returns.
	 */
	public static function in_conversation_language( $conversation, callable $fn ) {
		return self::in_site_language( $fn, self::conversation_locale( $conversation ) );
	}

	/**
	 * Runs a piece of code with the plugin's texts in the site's language (site_locale()): for what
	 * the plugin sends the shop's team (alert e-mails), whoever triggered it — a visitor
	 * browsing in another language, or an administrator with another admin language.
	 *
	 * @param callable $fn Code that builds and sends the message.
	 * @return mixed What $fn returns.
	 */
	public static function in_team_language( callable $fn ) {
		return self::in_site_language( $fn, self::site_locale() );
	}

	/**
	 * Languages forced on the plugin's texts by in_site_language(), innermost last.
	 *
	 * @var string[]
	 */
	private static $text_locales = array();

	/**
	 * Runs a piece of code with the plugin's texts in the shop's own language, so that content the
	 * plugin creates for the customers (starter knowledge snippets, e-mails, canned answers) is written in the language of the shop, not in the
	 * language of the administrator who clicked the button, and not in English because the
	 * plugin's translations were not loaded yet (activation, early hooks).
	 *
	 * WordPress is switched to that language when it has its files for it; the plugin's own
	 * translation files (language packs, the plugin's folder, files named by a filter) are loaded for
	 * it in any case.
	 *
	 * @param callable $fn     Code that builds or saves the content.
	 * @param string   $locale Language to use ("de_DE"); default the site's language.
	 * @return mixed What $fn returns.
	 */
	public static function in_site_language( callable $fn, $locale = '' ) {
		$locale   = '' !== (string) $locale ? (string) $locale : (string) get_locale();
		$switched = function_exists( 'switch_to_locale' ) && $locale !== determine_locale() && switch_to_locale( $locale );
		self::load_plugin_translations( $locale );
		self::$text_locales[] = $locale;
		try {
			return $fn();
		} finally {
			array_pop( self::$text_locales );
			if ( $switched ) {
				restore_previous_locale();
			}
			self::load_plugin_translations( self::$text_locales ? end( self::$text_locales ) : determine_locale() );
		}
	}

	/**
	 * Loads every translation file of the plugin for a language: the language pack, then the
	 * file shipped in the plugin's folder, then the files added through the filter.
	 *
	 * @param string $locale Language ("fr_FR").
	 * @return void
	 */
	private static function load_plugin_translations( $locale ) {
		$domain = 'neoadaptive-ai-support';
		unload_textdomain( $domain, true );
		if ( '' === (string) $locale || 'en_US' === $locale ) {
			return;
		}
		$name  = $domain . '-' . $locale . '.mo';
		$files = array( trailingslashit( WP_LANG_DIR ) . 'plugins/' . $name, ECOMAI_PLUGIN_DIR . 'languages/' . $name );
		/**
		 * Translation files of the plugin's text domain for a language, loaded in this order.
		 * Adds a file of texts.
		 *
		 * @param string[] $files  Paths of .mo files.
		 * @param string   $name   File name ("neoadaptive-ai-support-fr_FR.mo").
		 * @param string   $locale Language.
		 */
		$files = array_filter( array_map( 'strval', (array) apply_filters( 'ecomai_translation_files', $files, $name, $locale ) ) );
		foreach ( array_unique( $files ) as $file ) {
			if ( is_readable( $file ) ) {
				load_textdomain( $domain, $file, $locale );
			}
		}
	}

	/**
	 * Whether a message closes a conversation on a note of thanks: "merci", "thanks, that's all",
	 * "parfait, bonne journée", "vielen Dank", "obrigado", "bedankt". Not when it carries on
	 * ("merci mais…", a question). English, French, Spanish, German, Italian, Portuguese, Dutch.
	 *
	 * @param string $message Customer message.
	 * @return bool
	 */
	public static function is_closing_thanks( $message ) {
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $message, 'UTF-8' ) : strtolower( (string) $message );
		$text = trim( str_replace( '’', "'", $text ) );
		$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $text ) : strlen( $text );
		if ( '' === $text || $len > 60 || false !== strpos( $text, '?' ) || false !== strpos( $text, ' > ' ) ) {
			return false;
		}
		if ( preg_match( "/(?<![\\p{L}])(?:mais|but|however|pourtant|cependant|sauf que|toujours pas|still|pas encore|not yet|pero|aber|comment|pourquoi|combien|quand|o[uù] est|quel(?:le)?s?|est-ce|how|why|when|where|what|which|can you|pouvez|peux|sin embargo|todav[ií]a no|a[uú]n no|c[oó]mo|por qu[eé]|cu[aá]ndo|d[oó]nde|puede[ns]?|jedoch|noch nicht|immer noch|wie|warum|wann|wo ist|k[öo]nnen sie|per[oò]|tuttavia|ancora|perch[eé]|dove|potete|pu[oò]|por[ée]m|no entanto|ainda n[aã]o|por que|onde|podem?|maar|echter|nog niet|nog steeds|hoe|waarom|wanneer|waar|kunt u|kun je)(?![\\p{L}])/u", $text ) ) {
			return false;
		}
		return (bool) preg_match( "/(?<![\\p{L}])(?:merci|thanks|thank you|thx|parfait|perfect|super|g[ée]nial|great|top|nickel|impeccable|c'est (?:bon|tout|r[ée]gl[ée]|parfait)|that's (?:all|it|great|perfect)|[çc]a (?:marche|ira)|au revoir|bonne (?:journ[ée]e|soir[ée]e)|goodbye|bye|have a (?:nice|good) day|gracias|danke|grazie|obrigad[oa]|perfecto|vale|listo|adi[oó]s|hasta luego|vielen dank|perfekt|toll|tsch[üu]ss|auf wiedersehen|sch[öo]nen tag|perfetto|ottimo|arrivederci|buona giornata|a presto|valeu|perfeito|[óo]timo|tchau|at[ée] logo|bedankt|dank je(?:wel)?|dank u(?:wel)?|prima|fijne dag|doei|tot ziens)(?![\\p{L}])/u", $text );
	}

	/**
	 * Whether to ask for a rating with this answer: the customer has just thanked the assistant,
	 * there was a real exchange, nothing is rated yet, and they were not asked in the last day.
	 *
	 * @param string $session_id Chat session.
	 * @param string $message    Customer message.
	 * @param array  $history    Messages before it.
	 * @return bool
	 */
	private function should_ask_rating( $session_id, $message, $history ) {
		if ( ! self::is_closing_thanks( $message ) ) {
			return false;
		}
		$said = 0;
		foreach ( (array) $history as $msg ) {
			if ( 'user' === ( $msg['role'] ?? '' ) && '' !== trim( (string) ( $msg['content'] ?? '' ) ) ) {
				$said++;
			}
		}
		$key = 'ecomai_rating_asked_' . md5( (string) $session_id );
		if ( $said < 1 || get_transient( $key ) ) {
			return false;
		}
		$conv = $this->conversation->get_by_session( $session_id );
		if ( ! $conv || (int) ( $conv['satisfaction_rating'] ?? 0 ) > 0 ) {
			return false;
		}
		/**
		 * Whether the assistant may ask for a rating when a customer thanks it.
		 *
		 * @param bool   $ask        Default true.
		 * @param string $session_id Chat session.
		 */
		if ( ! apply_filters( 'ecomai_ask_rating_after_thanks', true, $session_id ) ) {
			return false;
		}
		set_transient( $key, 1, DAY_IN_SECONDS );
		return true;
	}

	/**
	 * Takes the "[[replies: a | b | c]]" line out of an answer and returns the replies.
	 *
	 * @param string $reply Answer text; the marker is removed from it.
	 * @return string[] Up to four short replies.
	 */
	public static function take_suggested_replies( &$reply ) {
		$out = array();
		if ( ! is_string( $reply ) || false === stripos( $reply, '[[repl' ) ) {
			return $out;
		}
		if ( preg_match_all( '/\[\[\s*repl(?:y|ies)\s*:\s*(.*?)\]\]/isu', $reply, $m ) ) {
			foreach ( explode( '|', (string) end( $m[1] ) ) as $item ) {
				$item = trim( wp_strip_all_tags( preg_replace( '/[*_`\[\]]/', '', $item ) ) );
				$len  = function_exists( 'mb_strlen' ) ? mb_strlen( $item ) : strlen( $item );
				if ( '' === $item || $len > 60 || preg_match( '#https?://#i', $item ) || in_array( $item, $out, true ) ) {
					continue;
				}
				$out[] = $item;
				if ( count( $out ) >= 4 ) {
					break;
				}
			}
			$reply = trim( preg_replace( '/\s*\[\[\s*repl(?:y|ies)\s*:.*?\]\]\s*/isu', "\n", $reply ) );
		}
		// A marker the model left unfinished must never reach the customer.
		$reply = trim( preg_replace( '/\s*\[\[\s*repl(?:y|ies)\s*:[^\]]*$/isu', '', $reply ) );
		return count( $out ) >= 2 ? $out : array();
	}

	/**
	 * Generates quick-reply chip suggestions.
	 *
	 * @param string $user_message User message.
	 * @param string $bot_reply    Bot reply.
	 * @return array
	 */
	private function generate_chips( $user_message, $bot_reply ) {
		$chips = array();
		$m     = (string) $user_message;

		// Keyword triggers in English, French, Spanish, Portuguese, German, Dutch and Italian.
		$is_order   = (bool) preg_match( '/order|commande|pedido|encomenda|bestell|auftrag|ordine/iu', $m );
		$is_product = (bool) preg_match( '/product|price|produit|prix|producto|precio|produto|pre[çc]o|produkt|preis|prijs|prodott|prezz/iu', $m );
		$is_return  = (bool) preg_match( '/return|refund|retour|rembours|devoluci[oó]n|devolver|devolu[çc][aã]o|devolver|reembols|r[üu]ckgabe|ruecksendung|r[üu]cksendung|erstattung|retourneren|terugbetal|\breso\b|rimbors|restitu/iu', $m );

		// The buttons follow the customer's language (the setting, else the browser's), not only
		// the site's: WordPress switches to that language while they are written, using the
		// plugin's translation files.
		$switched = self::switch_to_customer_locale( $this->resolve_chip_language() );

		if ( $is_order ) {
			$chips = array(
				__( 'Track another order', 'neoadaptive-ai-support' ),
				__( 'Request a return', 'neoadaptive-ai-support' ),
				__( 'Contact support', 'neoadaptive-ai-support' ),
			);
		} elseif ( $is_product ) {
			$chips = array(
				__( 'Compare products', 'neoadaptive-ai-support' ),
				__( 'View all products', 'neoadaptive-ai-support' ),
				__( 'Contact support', 'neoadaptive-ai-support' ),
			);
		} elseif ( $is_return ) {
			$chips = array(
				__( 'Start a return', 'neoadaptive-ai-support' ),
				__( 'Speak to an agent', 'neoadaptive-ai-support' ),
				__( 'View return policy', 'neoadaptive-ai-support' ),
			);
		}

		if ( $switched ) {
			restore_previous_locale();
		}

		return array_slice( $chips, 0, 3 );
	}

	/**
	 * Switches WordPress to the customer's language for the texts written next, when the plugin
	 * has a translation for it and it differs from the current language. Pair a true result with
	 * restore_previous_locale().
	 *
	 * @param string $lang Two-letter language code ("fr").
	 * @return bool Whether the language was switched.
	 */
	public static function switch_to_customer_locale( $lang ) {
		$lang = strtolower( substr( (string) $lang, 0, 2 ) );
		if ( '' === $lang || 0 === strpos( strtolower( determine_locale() ), $lang ) ) {
			return false;
		}
		$found = '';
		$dirs  = array( ECOMAI_PLUGIN_DIR . 'languages/', trailingslashit( WP_LANG_DIR ) . 'plugins/' );
		foreach ( $dirs as $dir ) {
			foreach ( (array) glob( $dir . 'neoadaptive-ai-support-' . $lang . '*.mo' ) as $file ) {
				if ( preg_match( '/-(' . $lang . '(?:_[A-Z]{2})?)\.mo$/', (string) $file, $m ) ) {
					$found = $m[1];
					break 2;
				}
			}
		}
		return '' !== $found && function_exists( 'switch_to_locale' ) && switch_to_locale( $found );
	}

	/**
	 * Determines what language the quick-reply chips should render in.
	 *
	 * Respects the admin's `ecomai_response_language` setting. When set to
	 * `auto`, falls back to the detected browser language (same logic the
	 * bot uses for its own replies). When nothing can be determined, falls
	 * back to the WordPress site locale.
	 *
	 * Returned as a 2-letter code ("fr", "en", etc.) — not a full locale.
	 *
	 * @return string 2-letter language code.
	 */
	private function resolve_chip_language() {
		$setting = (string) get_option( 'ecomai_response_language', 'auto' );
		if ( 'auto' !== $setting && '' !== $setting ) {
			return strtolower( substr( $setting, 0, 2 ) );
		}

		// Auto mode — look at the browser's Accept-Language.
		if ( ! empty( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) ) {
			$raw = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ACCEPT_LANGUAGE'] ) );
			if ( preg_match( '/^([a-zA-Z]{2})/', $raw, $m ) ) {
				return strtolower( $m[1] );
			}
		}

		// Fallback — site locale.
		$locale = function_exists( 'get_locale' ) ? get_locale() : 'en_US';
		return strtolower( substr( $locale, 0, 2 ) );
	}

	/**
	 * Checks per-session rate limiting.
	 *
	 * @param string $session_id Session ID.
	 * @return bool True if allowed.
	 */
	private function check_rate_limit( $session_id ) {
		$limit = max( 1, absint( get_option( 'ecomai_rate_limit', 20 ) ) );
		$key   = 'ecomai_rl_' . md5( $session_id );
		$count = (int) get_transient( $key );
		if ( $count >= $limit ) {
			return false;
		}
		set_transient( $key, $count + 1, MINUTE_IN_SECONDS );
		return true;
	}

	/**
	 * Suggested text for the site's privacy policy (Settings > Privacy > Policy Guide).
	 *
	 * @return void
	 */
	public function add_privacy_policy_text() {
		if ( ! function_exists( 'wp_add_privacy_policy_content' ) ) {
			return;
		}
		$days = (int) get_option( 'ecomai_data_retention_days', 90 );
		$text = '<p>' . esc_html__( 'Our website has a chat assistant. When you write to it, your messages and the earlier messages of the conversation are sent to the artificial-intelligence service we use to answer you (for example OpenAI, Google or DeepSeek), together with the information needed to answer: our product and shop information and, if you ask about an order, the details of that order.', 'neoadaptive-ai-support' ) . '</p>'
			. '<p>' . esc_html__( 'If you ask to speak to a person, we also keep the name, e-mail address and phone number you give us, to reply to you.', 'neoadaptive-ai-support' )
			. ( get_option( 'ecomai_gdpr_hash_ip', 1 ) ? ' ' . esc_html__( 'Your IP address is stored only as a one-way code.', 'neoadaptive-ai-support' ) : '' ) . '</p>'
			. '<p>' . esc_html(
				sprintf(
					/* translators: %d: number of days conversations are kept */
					__( 'Conversations are deleted automatically after %d days. You can ask us for a copy of your conversations or for their deletion.', 'neoadaptive-ai-support' ),
					$days
				)
			) . '</p>';
		wp_add_privacy_policy_content( 'NeoAdaptive AI Support for WooCommerce', wp_kses_post( $text ) );
	}

	/**
	 * Registers privacy data exporter.
	 *
	 * @param array $exporters Exporters list.
	 * @return array
	 */
	public function register_privacy_exporter( $exporters ) {
		$exporters['neoadaptive-ai-support'] = array(
			'exporter_friendly_name' => __( 'NeoAdaptive AI Support', 'neoadaptive-ai-support' ),
			'callback'               => array( $this->conversation, 'export_user_data' ),
		);
		$exporters['ecomai-records'] = array(
			'exporter_friendly_name' => __( 'NeoAdaptive AI Support: contact and follow-up records', 'neoadaptive-ai-support' ),
			'callback'               => array( $this->conversation, 'export_other_records' ),
		);
		return $exporters;
	}

	/**
	 * Registers privacy data eraser.
	 *
	 * @param array $erasers Erasers list.
	 * @return array
	 */
	public function register_privacy_eraser( $erasers ) {
		$erasers['neoadaptive-ai-support'] = array(
			'eraser_friendly_name' => __( 'NeoAdaptive AI Support', 'neoadaptive-ai-support' ),
			'callback'             => array( $this->conversation, 'erase_user_data' ),
		);
		return $erasers;
	}

	/**
	 * Normalize message roles for AI API compatibility.
	 * Converts 'human' role (agent messages) to 'assistant' for OpenAI compatibility.
	 *
	 * @param array $messages Message history with mixed roles.
	 * @return array Normalized messages with API-compatible roles.
	 */
	private function normalize_message_roles( $messages ) {
		if ( ! is_array( $messages ) ) {
			return $messages;
		}

		$normalized = array();
		foreach ( $messages as $msg ) {
			if ( ! is_array( $msg ) ) {
				continue;
			}

			// Convert 'human' role to 'assistant' (agent messages).
			if ( isset( $msg['role'] ) && $msg['role'] === 'human' ) {
				$msg['role'] = 'assistant';
			}
			if ( empty( $msg['role'] ) || ! in_array( $msg['role'], array( 'user', 'assistant', 'system' ), true ) ) {
				continue;
			}

			$c = isset( $msg['content'] ) ? (string) $msg['content'] : '';
			/**
			 * Filters a message of the history as the AI will read it.
			 *
			 * @param string $content Message text.
			 * @param array  $msg     Message (role, content, …).
			 */
			$c = (string) apply_filters( 'ecomai_history_content_for_ai', $c, $msg );
			$c = trim( $c );

			// Skip messages that became empty after stripping.
			if ( '' === $c ) {
				continue;
			}

			// Provider payloads must be strict: only role and content are sent. Some providers
			// reject unknown message keys (timestamp, source…).
			$normalized[] = array(
				'role'    => $msg['role'],
				'content' => $c,
			);
		}

		return $normalized;
	}

	/**
	 * Check if a conversation has an active agent session.
	 * Also auto-repairs conversations stuck in 'with_agent' state.
	 *
	 * @param string $session_id Session ID.
	 * @return bool True if agent is actively handling this conversation.
	 */
	private function has_active_agent_session( $session_id ) {
		global $wpdb;

		try {
			// Get conversation by session_id
			$conversation = $wpdb->get_row( $wpdb->prepare(
				"SELECT id, status FROM {$wpdb->prefix}ecomai_conversations WHERE session_id = %s",
				$session_id
			) );

			if ( ! $conversation ) {
				return false;
			}

			// Check if there's an active agent session for this conversation
			$agent_session = $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM {$wpdb->prefix}ecomai_agent_sessions WHERE conversation_id = %d AND status = 'active'",
				$conversation->id
			) );

			$has_active = (int) $agent_session > 0;
			ecomai_log( '[ECOMAI DEBUG] Conv ' . $conversation->id . ': status=' . $conversation->status . ', active_agents=' . (int) $agent_session );

			// REPAIR: If conversation is stuck in 'with_agent' but has no active sessions, reset it
			if ( ! $has_active && $conversation->status === 'with_agent' ) {
				ecomai_log( '[ECOMAI] Repairing conversation ' . $conversation->id . ' - stuck in with_agent with no active session. Resetting to active.' );
				$wpdb->update(
					$wpdb->prefix . 'ecomai_conversations',
					array( 'status' => 'active' ),
					array( 'id' => $conversation->id ),
					array( '%s' ),
					array( '%d' )
				);
			}

			return $has_active;
		} catch ( Exception $e ) {
			ecomai_log( '[ECOMAI] Error checking agent session: ' . $e->getMessage() );
			return false;
		}
	}

	/**
	 * Set while a message from a customer who is waiting for a person is being answered
	 * by the assistant (see handle_ajax_message()).
	 *
	 * @var bool
	 */
	private $waiting_for_agent = false;

	/**
	 * Adds a message from the assistant's side to a conversation without calling the AI
	 * (the state of a request for a person, for example), so the team sees what the customer was told.
	 *
	 * @param string $session_id Chat session.
	 * @param string $text       Message.
	 */
	private function save_assistant_note( $session_id, $text ) {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, messages FROM {$wpdb->prefix}ecomai_conversations WHERE session_id = %s", $session_id ) );
		if ( ! $row || '' === trim( (string) $text ) ) {
			return;
		}
		$messages = json_decode( (string) $row->messages, true );
		if ( ! is_array( $messages ) ) {
			$messages = array();
		}
		$messages[] = array(
			'role'      => 'assistant',
			'content'   => (string) $text,
			'timestamp' => time(),
			'source'    => 'system',
		);
		$wpdb->update(
			$wpdb->prefix . 'ecomai_conversations',
			array(
				'messages'      => wp_json_encode( $messages ),
				'message_count' => count( $messages ),
				'updated_at'    => current_time( 'mysql' ),
			),
			array( 'id' => (int) $row->id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	/**
	 * Writes what the customer asked the team for (and the order it is about) into the conversation,
	 * as a message of theirs, when they fill in the handoff form.
	 *
	 * @param string $session_id Chat session.
	 * @param string $need       The request, in the customer's words.
	 * @param string $order_ref  Order number, as typed (not verified).
	 * @return void
	 */
	public function save_handoff_request( $session_id, $need, $order_ref ) {
		global $wpdb;
		$need      = trim( (string) $need );
		$order_ref = trim( (string) $order_ref );
		if ( '' === $need && '' === $order_ref ) {
			return;
		}
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT id, messages FROM {$wpdb->prefix}ecomai_conversations WHERE session_id = %s", $session_id ) );
		if ( ! $row ) {
			return;
		}
		$messages = json_decode( (string) $row->messages, true );
		if ( ! is_array( $messages ) ) {
			$messages = array();
		}
		$lines = array();
		if ( '' !== $need ) {
			/* translators: %s: what the customer wrote in the "what do you need" field. */
			$lines[] = sprintf( __( 'Request for the team: %s', 'neoadaptive-ai-support' ), $need );
		}
		if ( '' !== $order_ref ) {
			/* translators: %s: order number typed by the customer. */
			$lines[] = sprintf( __( 'Order number: %s', 'neoadaptive-ai-support' ), $order_ref );
		}
		$messages[] = array(
			'role'      => 'user',
			'content'   => implode( "\n", $lines ),
			'timestamp' => time(),
			'source'    => 'handoff_form',
		);
		$wpdb->update(
			$wpdb->prefix . 'ecomai_conversations',
			array(
				'messages'      => wp_json_encode( $messages ),
				'message_count' => count( $messages ),
				'updated_at'    => current_time( 'mysql' ),
			),
			array( 'id' => (int) $row->id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);
	}

	public function save_customer_message( $session_id, $message ) {
		global $wpdb;

		if ( '' === trim( (string) $message ) ) {
			return;
		}

		// Get conversation
		$conversation = $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$wpdb->prefix}ecomai_conversations WHERE session_id = %s",
			$session_id
		) );

		if ( ! $conversation ) {
			return;
		}

		// Parse existing messages
		$messages = ! empty( $conversation->messages ) ? json_decode( $conversation->messages, true ) : array();
		if ( ! is_array( $messages ) ) {
			$messages = array();
		}

		// Add new message
		$messages[] = self::with_visitor_language(
			array(
				'role'      => 'user',
				'content'   => $message,
				'timestamp' => time(),
			)
		);

		// Save updated messages
		$wpdb->update(
			$wpdb->prefix . 'ecomai_conversations',
			array(
				'messages'    => wp_json_encode( $messages ),
				'message_count' => count( $messages ),
				'updated_at'  => current_time( 'mysql' ),
			),
			array( 'id' => $conversation->id ),
			array( '%s', '%d', '%s' ),
			array( '%d' )
		);

		// The mood follows the customer while a person or the waiting queue has the conversation.
		$this->conversation->auto_sentiment( $session_id );
	}

	/* =========================================================
	   User Presence Tracking
	========================================================= */

	/**
	 * AJAX: Update user presence (online, idle, away, offline).
	 * Uses sendBeacon so nonce verification is lenient.
	 */
	public function handle_update_presence() {
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ecomai_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid nonce.', 'neoadaptive-ai-support' ) ) );
		}

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		if ( ! $session_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing session ID.', 'neoadaptive-ai-support' ) ) );
		}

		$presence = isset( $_POST['presence'] ) ? sanitize_text_field( wp_unslash( $_POST['presence'] ) ) : '';
		$allowed  = array( 'online', 'idle', 'away', 'offline' );
		if ( ! in_array( $presence, $allowed, true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid presence value.', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		$wpdb->update(
			$table,
			array(
				'user_presence'    => $presence,
				'user_presence_at' => current_time( 'mysql' ),
				'updated_at'       => current_time( 'mysql' ),
			),
			array( 'session_id' => $session_id ),
			array( '%s', '%s', '%s' ),
			array( '%s' )
		);

		wp_send_json_success();
	}

	/* =========================================================
	   Orders placed after a chat
	========================================================= */

	/**
	 * Attributes a WooCommerce order to a chat conversation.
	 *
	 * Called on checkout: the customer had a conversation within 24 hours, matched by e-mail
	 * or user ID ("assisted"). A hook that knows the conversation more precisely can name it.
	 *
	 * @param int|WC_Order $order_id_or_object Order ID or WC_Order object.
	 */
	public function attribute_order_to_chat( $order_id_or_object ) {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		$order = $order_id_or_object instanceof WC_Order ? $order_id_or_object : wc_get_order( $order_id_or_object );
		if ( ! $order ) {
			return;
		}

		// Skip if already attributed.
		if ( $order->get_meta( '_ecomai_session_id' ) ) {
			return;
		}

		$session_id  = '';
		$attribution = '';

		/**
		 * Conversation an order comes from, when a hook knows it (it may add its own meta
		 * to the order, saved with the rest). Empty session_id: the plugin looks for a recent one.
		 *
		 * @param array    $source session_id, attribution.
		 * @param WC_Order $order  Order.
		 */
		$source = (array) apply_filters( 'ecomai_order_chat_source', array( 'session_id' => '', 'attribution' => '' ), $order );
		if ( ! empty( $source['session_id'] ) && ! empty( $source['attribution'] ) ) {
			$session_id  = ecomai_clean_session_id( sanitize_text_field( (string) $source['session_id'] ) );
			$attribution = sanitize_key( (string) $source['attribution'] );
		}

		// A conversation of the same customer (e-mail or account) in the last 24 hours.
		if ( ! $session_id ) {
			global $wpdb;
			$conv_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
			$cutoff     = ECOMAI_Conversation::site_time_ago( DAY_IN_SECONDS );

			$match_conditions = array();
			$match_values     = array();

			$billing_email = $order->get_billing_email();
			if ( $billing_email ) {
				$match_conditions[] = 'user_email = %s';
				$match_values[]     = $billing_email;
			}

			$user_id = $order->get_user_id();
			if ( $user_id ) {
				$match_conditions[] = 'user_id = %d';
				$match_values[]     = $user_id;
			}

			if ( ! empty( $match_conditions ) ) {
				$where = '(' . implode( ' OR ', $match_conditions ) . ')';
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name and placeholders only.
				$recent_session = $wpdb->get_var( $wpdb->prepare(
					"SELECT session_id FROM {$conv_table}
					 WHERE {$where}
					   AND updated_at >= %s
					   AND session_id NOT LIKE %s
					   AND message_count >= 2
					 ORDER BY updated_at DESC
					 LIMIT 1",
					array_merge( $match_values, array( $cutoff, $wpdb->esc_like( 'internal_' ) . '%' ) )
				) );

				if ( $recent_session ) {
					$session_id  = $recent_session;
					$attribution = 'assisted';
				}
			}
		}

		// Save attribution data on the order.
		if ( $session_id && $attribution ) {
			$order->update_meta_data( '_ecomai_session_id', $session_id );
			$order->update_meta_data( '_ecomai_attribution', $attribution );
			$order->save();

			// An order was placed after a chat.
			do_action( 'ecomai_chat_purchase', $order->get_id(), array(
				'total'       => $order->get_total(),
				'currency'    => $order->get_currency(),
				'email'       => $order->get_billing_email(),
				'attribution' => $attribution,
				'session_id'  => (string) $session_id,
			) );

			ecomai_log( sprintf(
				'[ECOMAI] Revenue attribution: Order #%d → session %s (%s)',
				$order->get_id(),
				substr( $session_id, 0, 12 ),
				$attribution
			) );
		}
	}

	/**
	 * AJAX handler: manually set conversation tags.
	 */
	public function handle_set_tags() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$tags_raw   = isset( $_POST['tags'] ) ? sanitize_textarea_field( wp_unslash( $_POST['tags'] ) ) : ''; // JSON or comma list; each tag is sanitized again after decoding.

		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing session ID.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) && ! ECOMAI_Conversation::person_works_on( get_current_user_id(), $session_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// Accept both JSON array and comma-separated string.
		$decoded = json_decode( $tags_raw, true );
		if ( is_array( $decoded ) ) {
			$tags_array = array_filter( array_map( 'sanitize_text_field', $decoded ) );
		} else {
			$tags_array = array_filter( array_map( 'trim', explode( ',', sanitize_text_field( $tags_raw ) ) ) );
		}

		$result = $this->conversation->set_tags( $session_id, $tags_array );

		if ( $result ) {
			wp_send_json_success( array(
				'message' => __( 'Tags updated.', 'neoadaptive-ai-support' ),
				'tags'    => $tags_array,
			) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to update tags.', 'neoadaptive-ai-support' ) ) );
		}
	}

	/**
	 * Manually set conversation sentiment via AJAX.
	 */
	public function handle_set_conversation_sentiment() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$sentiment  = isset( $_POST['sentiment'] ) ? sanitize_text_field( wp_unslash( $_POST['sentiment'] ) ) : '';

		if ( empty( $session_id ) || empty( $sentiment ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing required fields.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! current_user_can( 'manage_options' ) && ! ECOMAI_Conversation::person_works_on( get_current_user_id(), $session_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$this->conversation->set_sentiment( $session_id, $sentiment );

		$labels     = ECOMAI_Conversation::get_sentiment_labels();
		$label_info = isset( $labels[ $sentiment ] ) ? $labels[ $sentiment ] : $labels['neutral'];

		wp_send_json_success( array(
			'message'   => __( 'Sentiment updated.', 'neoadaptive-ai-support' ),
			'sentiment' => $sentiment,
			'label'     => $label_info['label'],
			'icon'      => $label_info['icon'],
			'color'     => $label_info['color'],
		) );
	}

	/**
	 * AJAX: Return WooCommerce orders attributed to a given chat session.
	 *
	 * Used by the conversation takeover modal to render a deterministic
	 * order banner (no LLM involved).
	 */
	public function handle_get_session_orders() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		if ( empty( $session_id ) ) {
			wp_send_json_error( array( 'message' => __( 'Missing session ID.', 'neoadaptive-ai-support' ) ) );
		}

		$orders = array();
		if ( $this->woocommerce ) {
			$orders = $this->woocommerce->get_orders_for_session( $session_id );
		}

		wp_send_json_success( array( 'orders' => $orders ) );
	}

	/**
	 * AJAX handler: sends a test hand-over e-mail with a made-up conversation, so the shop can
	 * check that the alert arrives without a real request.
	 */
	public function handle_send_test_escalation() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! $this->escalation ) {
			wp_send_json_error( array( 'message' => __( 'Escalation system not initialized.', 'neoadaptive-ai-support' ) ) );
		}

		$to = get_option( 'ecomai_escalation_email', get_option( 'admin_email' ) );
		if ( empty( $to ) ) {
			wp_send_json_error( array( 'message' => __( 'No escalation channel is configured. Set an escalation e-mail address first.', 'neoadaptive-ai-support' ) ) );
		}

		$fake_history = array(
			array(
				'role'      => 'user',
				'content'   => __( 'Hello, I need help with my recent order.', 'neoadaptive-ai-support' ),
				'timestamp' => time() - 120,
			),
			array(
				'role'      => 'assistant',
				'content'   => __( 'Of course! Could you share your order number so I can look it up?', 'neoadaptive-ai-support' ),
				'timestamp' => time() - 60,
			),
			array(
				'role'      => 'user',
				'content'   => __( 'I would rather speak to a human agent, please.', 'neoadaptive-ai-support' ),
				'timestamp' => time() - 10,
			),
		);

		$sent = $this->escalation->send_email_with_contact(
			$to,
			'test-' . substr( md5( (string) time() ), 0, 12 ),
			$fake_history,
			__( 'Test Customer', 'neoadaptive-ai-support' ),
			wp_get_current_user()->user_email ?: get_option( 'admin_email' ),
			'+1 555 000 0000'
		);

		$label = sprintf( /* translators: %s: text */ __( 'Email (%s)', 'neoadaptive-ai-support' ), $to );
		if ( ! $sent ) {
			wp_send_json_error( array( 'message' => sprintf( /* translators: %s: text */ __( 'Failed: %s', 'neoadaptive-ai-support' ), $label ) ) );
		}
		wp_send_json_success( array( 'message' => sprintf( /* translators: %s: text */ __( 'Sent: %s', 'neoadaptive-ai-support' ), $label ) ) );
	}
}
