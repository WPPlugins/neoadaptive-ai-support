<?php
/**
 * Runs when the plugin is deleted from the Plugins screen.
 *
 * By default settings, knowledge base and conversations are left in the
 * database, so that deleting and reinstalling does not lose them. When the
 * site owner switched on "Delete All Data on Uninstall" (Settings →
 * Behavior → Privacy & Data), everything the plugin stored is removed:
 * its tables, options, user settings, role and capability, scheduled events
 * and uploaded files.
 *
 * AI provider keys are removed in both cases.
 *
 * Nothing at all is removed while another copy of the plugin (the same plugin
 * under another folder name) is still installed.
 *
 * Replacing the plugin with another zip ("Replace current with uploaded") is
 * an update, not a deletion: this file does not run then.
 *
 * @package ECOMAI
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

$ecomai_dir = plugin_dir_path( __FILE__ );

// Another copy of the plugin is still installed (the same plugin under its old or
// new folder name, during a switch): it shares every setting, key and table, so
// nothing is removed.
foreach ( (array) glob( trailingslashit( WP_PLUGIN_DIR ) . '*/includes/class-ecomai-core.php' ) as $ecomai_other ) {
	if ( wp_normalize_path( dirname( dirname( $ecomai_other ) ) ) !== wp_normalize_path( untrailingslashit( $ecomai_dir ) ) ) {
		return;
	}
}

// Secrets never stay behind, whatever the "delete my data" setting says: AI provider keys.
// Conversations and settings are kept or deleted by the setting below; a key left in the
// database of a site that no longer runs the plugin is only a risk.
global $wpdb;
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'ecomai\_enc\_api\_key\_%'" ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

if ( get_option( 'ecomai_delete_data_on_uninstall' ) ) {

	// Scheduled events.
	$ecomai_cron = _get_cron_array();
	if ( is_array( $ecomai_cron ) ) {
		foreach ( $ecomai_cron as $ecomai_events ) {
			foreach ( array_keys( (array) $ecomai_events ) as $ecomai_hook ) {
				if ( 0 === strpos( $ecomai_hook, 'ecomai_' ) ) {
					wp_clear_scheduled_hook( $ecomai_hook );
				}
			}
		}
	}

	// Documents uploaded to the knowledge base (their paths are kept in an option).
	$ecomai_docs = get_option( 'ecomai_knowledge_documents', array() );
	if ( is_string( $ecomai_docs ) ) {
		$ecomai_docs = json_decode( $ecomai_docs, true );
	}
	$ecomai_uploads = wp_upload_dir();
	$ecomai_base    = isset( $ecomai_uploads['basedir'] ) ? wp_normalize_path( (string) $ecomai_uploads['basedir'] ) : '';
	foreach ( (array) $ecomai_docs as $ecomai_doc ) {
		$ecomai_path = is_array( $ecomai_doc ) && ! empty( $ecomai_doc['file_path'] ) ? wp_normalize_path( (string) $ecomai_doc['file_path'] ) : '';
		// Only a file inside the uploads folder.
		if ( '' !== $ecomai_path && '' !== $ecomai_base && 0 === strpos( $ecomai_path, trailingslashit( $ecomai_base ) ) && false === strpos( $ecomai_path, '..' ) && is_file( $ecomai_path ) ) {
			wp_delete_file( $ecomai_path );
		}
	}

	// Tables (all are named {prefix}ecomai_*).
	$ecomai_tables = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->prefix . 'ecomai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	// Some of the tables refer to one another: lift the check while they go.
	$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 0' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	foreach ( (array) $ecomai_tables as $ecomai_table ) {
		if ( preg_match( '/^[A-Za-z0-9_]+$/', $ecomai_table ) ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$ecomai_table}`" ); // phpcs:ignore WordPress.DB -- name read from the database and checked above.
		}
	}
	$wpdb->query( 'SET FOREIGN_KEY_CHECKS = 1' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	// Options, transients and per-user settings.
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( 'ecomai_' ) . '%', $wpdb->esc_like( '_transient_ecomai_' ) . '%', $wpdb->esc_like( '_transient_timeout_ecomai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s", $wpdb->esc_like( 'ecomai_' ) . '%' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

	// Roles created for the plugin (named ecomai_*) and its capability.
	foreach ( array_keys( wp_roles()->roles ) as $ecomai_role_name ) {
		if ( 0 === strpos( (string) $ecomai_role_name, 'ecomai_' ) ) {
			remove_role( $ecomai_role_name );
		}
	}
	foreach ( wp_roles()->role_objects as $ecomai_role ) {
		$ecomai_role->remove_cap( 'ecomai_handle_conversations' );
	}

	wp_cache_flush();
}
