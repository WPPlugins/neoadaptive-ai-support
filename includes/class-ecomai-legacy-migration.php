<?php
/**
 * One-time move of a site's data from the plugin's former name.
 *
 * Until 2.8.137 everything the plugin stored was prefixed `wai_`. From 2.9.0
 * the prefix is `ecomai_`, in a new plugin folder. A site that ran the old
 * plugin keeps its settings and conversations: on the first load
 * of the new plugin (activation included) this class renames the old
 * tables, options, user meta, role and shortcode, and clears the old
 * scheduled tasks. Deactivate the old plugin first; it is not needed
 * afterwards.
 *
 * Nothing happens on a site that never had the old plugin (its conversations
 * table `{prefix}wai_conversations`, or its setting `wai_provider`, is the
 * sign it was there), and nothing
 * happens twice (flag `ecomai_legacy_migrated`). Tables, the role, the
 * capability and the scheduled tasks are moved by name, from the lists below.
 *
 * The two order meta keys that kept the old prefix until 2.10.21
 * (`_wai_session_id`, `_wai_attribution`) are renamed once as well (flag
 * `ecomai_order_meta_renamed`).
 *
 * Encrypted values (AI keys and other saved secrets) stay readable: the constants
 * mixed into their encryption keys were deliberately not renamed.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ECOMAI_Legacy_Migration {

	const FLAG       = 'ecomai_legacy_migrated';
	const OLD_PREFIX = 'wai_';
	const NEW_PREFIX = 'ecomai_';

	const ORDER_META_FLAG = 'ecomai_order_meta_renamed';

	/** Table of the old plugin whose presence shows it ran on this site (without prefixes). */
	const MARKER_TABLE = 'conversations';

	/** Tables of the old plugin, without `{prefix}wai_`. */
	const TABLES = array( 'agent_sessions', 'blocked_users', 'canned_responses', 'chat_page_views', 'conversations', 'escalation_queue' );

	/** Role and capability of the old plugin, without `wai_`. */
	const ROLES = array( 'support_agent' );
	const CAPS  = array( 'handle_conversations' );

	/** Scheduled tasks of the old plugin, without `wai_`. */
	const CRON_HOOKS = array( 'cleanup_conversations', 'close_inactive_conversations', 'close_stale_conversations' );

	/**
	 * Runs the move once. Safe to call on every load.
	 *
	 * @return void
	 */
	public static function maybe_run() {
		self::maybe_rename_order_meta();
		if ( get_option( self::FLAG ) ) {
			return;
		}
		global $wpdb;

		// The old plugin created its conversations table on activation: no such table, no old plugin.
		$marker  = $wpdb->prefix . self::OLD_PREFIX . self::MARKER_TABLE;
		$has_old = null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $marker ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		// A move that stopped half-way has renamed that table already: the old plugin's provider
		// setting, written on its activation, is the second sign.
		$has_old = $has_old || false !== get_option( self::OLD_PREFIX . 'provider', false );

		if ( $has_old ) {
			self::move_tables();
			self::move_options();
			self::move_user_meta();
			self::move_roles();
			self::move_shortcodes();
			self::clear_old_cron();
			wp_cache_flush();
			ecomai_log( '[ECOMAI] Data of the former plugin name (wai_) moved to ecomai_.' );
		}
		update_option( self::FLAG, $has_old ? 'moved' : 'nothing', true ); // read on every request
	}

	/**
	 * Renames the meta keys `_wai_session_id` and `_wai_attribution` to `_ecomai_session_id` and
	 * `_ecomai_attribution`, once: in the post meta table and, when WooCommerce keeps orders in
	 * its own tables, in the order meta table. Running it again changes nothing.
	 *
	 * @return void
	 */
	private static function maybe_rename_order_meta() {
		if ( get_option( self::ORDER_META_FLAG ) ) {
			return;
		}
		global $wpdb;

		$keys = array(
			'_wai_session_id'  => '_ecomai_session_id',
			'_wai_attribution' => '_ecomai_attribution',
		);
		$orders_meta     = $wpdb->prefix . 'wc_orders_meta';
		$has_orders_meta = null !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders_meta ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$orders_meta     = esc_sql( $orders_meta );
		$changed         = 0;

		foreach ( $keys as $old => $new ) {
			$changed += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->postmeta} SET meta_key = %s WHERE meta_key = %s", $new, $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $has_orders_meta ) {
				$changed += (int) $wpdb->query( $wpdb->prepare( "UPDATE {$orders_meta} SET meta_key = %s WHERE meta_key = %s", $new, $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table name built from the site prefix.
			}
		}
		if ( $changed > 0 ) {
			wp_cache_flush();
		}
		update_option( self::ORDER_META_FLAG, 1, true ); // read on every request
	}

	/**
	 * Renames the old plugin's tables (`{prefix}wai_<name>` to `{prefix}ecomai_<name>`). A new,
	 * empty table of the same name (created by an earlier load) is dropped first.
	 *
	 * @return void
	 */
	private static function move_tables() {
		global $wpdb;
		foreach ( self::TABLES as $name ) {
			$old = $wpdb->prefix . self::OLD_PREFIX . $name;
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $old ) || null === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $old ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
				continue;
			}
			$new    = $wpdb->prefix . self::NEW_PREFIX . $name;
			$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $new ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			if ( $exists ) {
				$rows = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$new}`" ); // phpcs:ignore WordPress.DB
				if ( $rows > 0 ) {
					continue; // The new table already has data: leave both alone.
				}
				$wpdb->query( "DROP TABLE `{$new}`" ); // phpcs:ignore WordPress.DB
			}
			$wpdb->query( "RENAME TABLE `{$old}` TO `{$new}`" ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Renames `wai_*` options (transients are dropped). An option the new
	 * plugin already wrote (a default) is replaced by the site's old value.
	 *
	 * @return void
	 */
	private static function move_options() {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_' . self::OLD_PREFIX ) . '%', $wpdb->esc_like( '_transient_timeout_' . self::OLD_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( self::OLD_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $names as $old ) {
			$new = self::NEW_PREFIX . substr( $old, strlen( self::OLD_PREFIX ) );
			if ( self::FLAG === $new ) {
				continue;
			}
			$wpdb->delete( $wpdb->options, array( 'option_name' => $new ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->update( $wpdb->options, array( 'option_name' => $new ), array( 'option_name' => $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
	}

	/**
	 * Renames `wai_*` user meta keys.
	 *
	 * @return void
	 */
	private static function move_user_meta() {
		global $wpdb;
		$keys = $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( self::OLD_PREFIX ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		foreach ( $keys as $old ) {
			$wpdb->update( $wpdb->usermeta, array( 'meta_key' => self::NEW_PREFIX . substr( $old, strlen( self::OLD_PREFIX ) ) ), array( 'meta_key' => $old ) ); // phpcs:ignore WordPress.DB
		}
	}

	/**
	 * Gives the new role and capabilities to whoever had the old ones, and
	 * removes the old role.
	 *
	 * @return void
	 */
	private static function move_roles() {
		$renamed = array();
		foreach ( wp_roles()->roles as $slug => $role ) {
			$slug = (string) $slug;
			if ( 0 === strpos( $slug, self::OLD_PREFIX ) && in_array( substr( $slug, strlen( self::OLD_PREFIX ) ), self::ROLES, true ) ) {
				$new_slug = self::NEW_PREFIX . substr( $slug, strlen( self::OLD_PREFIX ) );
				if ( ! get_role( $new_slug ) ) {
					$caps = array();
					foreach ( (array) $role['capabilities'] as $cap => $granted ) {
						$caps[ self::new_cap( (string) $cap ) ] = $granted;
					}
					add_role( $new_slug, $role['name'], $caps );
				}
				$renamed[ $slug ] = $new_slug;
				continue;
			}
			$object = get_role( $slug );
			foreach ( (array) $role['capabilities'] as $cap => $granted ) {
				$new_cap = self::new_cap( (string) $cap );
				if ( $object && $granted && $new_cap !== (string) $cap ) {
					$object->add_cap( $new_cap );
				}
			}
		}
		foreach ( $renamed as $old_slug => $new_slug ) {
			foreach ( get_users( array( 'role' => $old_slug, 'fields' => 'ID' ) ) as $user_id ) {
				$user = new WP_User( $user_id );
				$user->add_role( $new_slug );
				$user->remove_role( $old_slug );
			}
			remove_role( $old_slug );
		}
	}

	/**
	 * Pages that embed the chat keep working: `[wai_chatbot …]` becomes
	 * `[ecomai_chatbot …]`.
	 *
	 * @return void
	 */
	private static function move_shortcodes() {
		global $wpdb;
		$wpdb->query( "UPDATE {$wpdb->posts} SET post_content = REPLACE(post_content, '[wai_chatbot', '[ecomai_chatbot') WHERE post_content LIKE '%[wai\\_chatbot%'" ); // phpcs:ignore WordPress.DB
	}

	/**
	 * Unschedules the old plugin's tasks (the new plugin schedules its own).
	 *
	 * @return void
	 */
	private static function clear_old_cron() {
		foreach ( self::CRON_HOOKS as $name ) {
			wp_unschedule_hook( self::OLD_PREFIX . $name );
		}
	}

	/**
	 * The new name of a capability of the old plugin; any other capability is returned as it is.
	 *
	 * @param string $cap Capability.
	 * @return string
	 */
	private static function new_cap( $cap ) {
		if ( 0 === strpos( $cap, self::OLD_PREFIX ) && in_array( substr( $cap, strlen( self::OLD_PREFIX ) ), self::CAPS, true ) ) {
			return self::NEW_PREFIX . substr( $cap, strlen( self::OLD_PREFIX ) );
		}
		return $cap;
	}
}
