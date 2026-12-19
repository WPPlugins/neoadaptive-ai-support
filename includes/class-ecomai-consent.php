<?php
/**
 * WP Consent API (wordpress.org/plugins/wp-consent-api): the plugin declares that it follows it,
 * and lists what it keeps in the visitor's browser so consent plugins can show it.
 *
 * The chat itself only keeps what it needs to work once the visitor uses it (the conversation
 * and its settings), which is "functional": it never waits for consent.
 *
 * @package NeoAdaptive_AI_Support
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Consent of the visitor.
 */
class ECOMAI_Consent {

	/**
	 * Registers the hooks.
	 */
	public static function init() {
		add_filter( 'wp_consent_api_registered_' . plugin_basename( ECOMAI_PLUGIN_FILE ), '__return_true' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WP Consent API's own hook.
		add_action( 'init', array( __CLASS__, 'register_storage' ), 20 );
	}

	/**
	 * What the plugin keeps in the browser, for the consent plugin's list.
	 *
	 * @return array[] Each: name, category, expires, function, data, admin_only, type.
	 */
	public static function storage() {
		$service = 'NeoAdaptive AI Support';
		$days    = max( 1, (int) get_option( 'ecomai_data_retention_days', 90 ) );
		/* translators: %d: number of days */
		$keep  = sprintf( _n( '%d day', '%d days', $days, 'neoadaptive-ai-support' ), $days );
		$items = array(
			array(
				'name'     => 'ecomai_session_id',
				'category' => 'functional',
				'expires'  => $keep,
				'function' => __( 'Keeps your chat conversation going from one page to the next.', 'neoadaptive-ai-support' ),
				'data'     => '',
			),
			array(
				'name'     => 'ecomai_history_*',
				'category' => 'functional',
				'expires'  => $keep,
				'function' => __( 'Shows your recent chat messages again on the next page.', 'neoadaptive-ai-support' ),
				'data'     => __( 'Chat messages', 'neoadaptive-ai-support' ),
			),
			array(
				'name'     => 'ecomai_*',
				'category' => 'functional',
				'expires'  => $keep,
				'function' => __( 'Chat settings: unread replies, sound off, contact form already sent.', 'neoadaptive-ai-support' ),
				'data'     => '',
			),
		);
		/**
		 * Filters the list of what the plugin keeps in the browser, as given to consent plugins.
		 *
		 * @param array[] $items Name, category, expires, function, data, admin_only, type, service.
		 */
		$items = (array) apply_filters( 'ecomai_consent_storage', $items );
		foreach ( $items as &$item ) {
			$item['service'] = $item['service'] ?? $service;
		}
		unset( $item );
		return $items;
	}

	/**
	 * Lists the plugin's browser storage with the WP Consent API.
	 *
	 * @return void
	 */
	public static function register_storage() {
		if ( ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}
		foreach ( self::storage() as $item ) {
			wp_add_cookie_info(
				(string) $item['name'],
				(string) $item['service'],
				(string) $item['category'],
				(string) $item['expires'],
				(string) $item['function'],
				(string) ( $item['data'] ?? '' ),
				false,
				! empty( $item['admin_only'] ),
				(string) ( $item['type'] ?? 'LOCALSTORAGE' )
			);
		}
	}
}
