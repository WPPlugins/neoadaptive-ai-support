<?php
/**
 * Admin AJAX handlers for general settings and maintenance tools.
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
 * Admin AJAX handlers for general settings and maintenance tools.
 */
class ECOMAI_Admin_Settings_Actions {

	/**
	 * Registers the AJAX actions handled here.
	 */
	public function __construct() {
		add_action( 'wp_ajax_ecomai_save_settings', array( $this, 'ajax_save_settings' ) );
		add_action( 'wp_ajax_ecomai_clear_cache', array( $this, 'ajax_clear_cache' ) );
	}

	/**
	 * Saves plugin settings via AJAX.
	 */
	public function ajax_save_settings() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.MissingUnslash, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value is unslashed and sanitised by type in the loop below; only allow-listed option names are saved.
		$settings = isset( $_POST['settings'] ) ? (array) $_POST['settings'] : array();

		// Settings this form may save, by type: text, textarea, int, float, bool, email, provider, footer.
		$types = array(
			'ecomai_system_prompt'           => 'textarea',
			'ecomai_base_knowledge'          => 'textarea',
			'ecomai_welcome_message'         => 'textarea',
			'ecomai_temperature'             => 'float',
			'ecomai_ai_monthly_budget'       => 'float',
			'ecomai_max_tokens'              => 'int',
			'ecomai_timeout'                 => 'int',
			'ecomai_rate_limit'              => 'int',
			'ecomai_max_turns'               => 'int',
			'ecomai_ai_daily_limit'          => 'int',
			'ecomai_data_retention_days'     => 'int',
			'ecomai_inactivity_days'         => 'int',
			'ecomai_widget_width'            => 'int',
			'ecomai_widget_height'           => 'int',
			'ecomai_order_agent_enabled'     => 'bool',
			'ecomai_wc_sync_enabled'         => 'bool',
			'ecomai_gdpr_hash_ip'            => 'bool',
			'ecomai_delete_data_on_uninstall' => 'bool',
			'ecomai_powered_by_show'         => 'bool',
			'ecomai_ai_notice_show'          => 'bool',
			'ecomai_inject_globally'         => 'bool',
			'ecomai_show_on_checkout'        => 'bool',
			'ecomai_escalate_on_frustrated'  => 'bool',
			'ecomai_escalation_keep_helping' => 'bool',
			'ecomai_escalation_enabled'      => 'bool',
			'ecomai_notification_sound_enabled' => 'bool',
			'ecomai_email_transcript_enabled' => 'bool',
			'ecomai_read_receipts_enabled'   => 'bool',
			'ecomai_show_sources'            => 'bool',
			'ecomai_ask_product_button'      => 'bool',
			'ecomai_custom_fields_in_answers' => 'bool',
			'ecomai_reviews_in_answers'      => 'bool',
			'ecomai_escalation_email'        => 'email',
			'ecomai_provider'                => 'provider',
			'ecomai_powered_by_text'         => 'footer',
		);
		foreach ( array( 'ecomai_bot_name', 'ecomai_bot_role', 'ecomai_model', 'ecomai_widget_position', 'ecomai_theme', 'ecomai_primary_color', 'ecomai_secondary_color', 'ecomai_bg_color', 'ecomai_text_color', 'ecomai_border_radius', 'ecomai_animation', 'ecomai_footer_text_color', 'ecomai_response_language', 'ecomai_conversation_starters', 'ecomai_escalation_keywords', 'ecomai_font_family', 'ecomai_avatar_type', 'ecomai_avatar_initials', 'ecomai_avatar_url', 'ecomai_product_category', 'ecomai_personality_tone', 'ecomai_ai_notice_text' ) as $text_key ) {
			$types[ $text_key ] = 'text';
		}
		/**
		 * Settings the settings form may save (option name => type). A filter adds its own.
		 *
		 * @param array $types Types: text, textarea, int, float, bool, email, provider, footer.
		 */
		$types           = (array) apply_filters( 'ecomai_setting_types', $types );
		$allowed_options = array_keys( $types );

		$ecomai_providers = ECOMAI_API_Handler::providers();

		foreach ( $settings as $key => $value ) {
			if ( ! isset( $types[ $key ] ) ) {
				continue;
			}
			// The visible textarea is the source of truth for the keywords: a stale hidden JSON
			// field must not overwrite the list parsed further down.
			if ( 'ecomai_escalation_keywords' === $key && isset( $settings['ecomai_escalation_keywords_raw'] ) ) {
				continue;
			}
			switch ( $types[ $key ] ) {
				case 'footer':
					// A small allowlist of HTML (links, inline formatting), shared with the widget's
					// output; also keeps emoji safe on databases that are not utf8mb4.
					update_option( $key, ECOMAI_Chat_Widget::sanitize_footer_text( wp_unslash( $value ) ) );
					break;
				case 'provider':
					// Only a provider this site can use (covers forged or stale posts).
					$provider_value = sanitize_text_field( wp_unslash( $value ) );
					update_option( $key, in_array( $provider_value, $ecomai_providers, true ) ? $provider_value : 'openai' );
					break;
				case 'textarea':
					update_option( $key, sanitize_textarea_field( wp_unslash( $value ) ) );
					break;
				case 'float':
					update_option( $key, 'ecomai_ai_monthly_budget' === $key ? max( 0, round( floatval( str_replace( ',', '.', (string) $value ) ), 2 ) ) : floatval( $value ) );
					break;
				case 'int':
					$int_val = absint( $value );
					// A very low turn limit would hand every conversation over at once.
					if ( 'ecomai_max_turns' === $key && $int_val < 5 ) {
						$int_val = 50;
					}
					// Days without activity before a conversation is closed: 1 to 365.
					if ( 'ecomai_inactivity_days' === $key ) {
						$int_val = min( 365, max( 1, $int_val ) );
					}
					update_option( $key, $int_val );
					break;
				case 'bool':
					update_option( $key, absint( $value ) ? 1 : 0 );
					break;
				case 'email':
					update_option( $key, sanitize_email( wp_unslash( $value ) ) );
					break;
				default:
					update_option( $key, sanitize_text_field( wp_unslash( $value ) ) );
			}
		}

		// Checkboxes that are unchecked are not submitted by the browser at all.
		// Explicitly set them to 0 ONLY if they belong to the current form section.
		// Otherwise, saving the Design tab would reset Behavior tab checkboxes to 0.
		$section = isset( $_POST['_section'] ) ? sanitize_text_field( wp_unslash( $_POST['_section'] ) ) : '';

		// Checkboxes by section: only those of the saved section are reset when unticked.
		$section_checkboxes = array(
			'behavior'  => array( 'ecomai_order_agent_enabled', 'ecomai_wc_sync_enabled', 'ecomai_gdpr_hash_ip', 'ecomai_delete_data_on_uninstall', 'ecomai_inject_globally', 'ecomai_show_on_checkout', 'ecomai_escalate_on_frustrated', 'ecomai_escalation_keep_helping', 'ecomai_escalation_enabled', 'ecomai_notification_sound_enabled', 'ecomai_email_transcript_enabled', 'ecomai_read_receipts_enabled', 'ecomai_show_sources', 'ecomai_ask_product_button', 'ecomai_custom_fields_in_answers', 'ecomai_reviews_in_answers' ),
			'knowledge' => array( 'ecomai_wc_sync_enabled' ),
			'design'    => array( 'ecomai_powered_by_show', 'ecomai_ai_notice_show' ),
		);
		/**
		 * Checkboxes of each settings form section, cleared when the section is saved without them.
		 * A filter adds its own checkboxes and sections.
		 *
		 * @param array $section_checkboxes Section => option names.
		 */
		$section_checkboxes = (array) apply_filters( 'ecomai_settings_section_checkboxes', $section_checkboxes );

		// A switch saved on its own (`_single_setting=1`) carries one option: the other
		// checkboxes are left alone.
		$is_single_setting = isset( $_POST['_single_setting'] ) && '1' === $_POST['_single_setting'];

		$checkboxes_to_reset = array();
		if ( $is_single_setting ) {
			// Auto-save: never reset siblings.
			$checkboxes_to_reset = array();
		} elseif ( $section && isset( $section_checkboxes[ $section ] ) ) {
			$checkboxes_to_reset = $section_checkboxes[ $section ];
		} elseif ( ! $section ) {
			// Legacy fallback: if no section sent, reset all (old behavior).
			$checkboxes_to_reset = array_merge( ...array_values( $section_checkboxes ) );
		}

		foreach ( $checkboxes_to_reset as $cb_key ) {
			if ( ! isset( $settings[ $cb_key ] ) && in_array( $cb_key, $allowed_options, true ) ) {
				update_option( $cb_key, 0 );
			}
		}

		// Handle base knowledge separately if sent.
		if ( isset( $settings['ecomai_base_knowledge'] ) ) {
			ECOMAI()->knowledge->save_base_knowledge( wp_unslash( $settings['ecomai_base_knowledge'] ) );
		}

		// Handle conversation starters (sent as top-level array, not nested under settings[]).
		if ( isset( $_POST['conversation_starters'] ) && is_array( $_POST['conversation_starters'] ) ) {
			$starters = array_values( array_filter( array_map(
				'sanitize_text_field',
				wp_unslash( $_POST['conversation_starters'] )
			) ) );
			// Fix apostrophe escaping (v1.5.7): remove escaped quotes before saving (v1.5.7 fix).
			$starters = array_map( function( $starter ) {
				$clean = preg_replace( '/\\\\+([\'"])/', '$1', $starter );
				return null === $clean ? $starter : $clean;
			}, $starters );
			update_option( 'ecomai_conversation_starters', wp_json_encode( $starters ) );
		}

		// Handle escalation keywords: convert the raw textarea field to a JSON
		// array. Admins can use one keyword/phrase per line or comma-separated
		// values; both are accepted for paste-friendly editing.
		if ( isset( $settings['ecomai_escalation_keywords_raw'] ) ) {
			$raw      = sanitize_textarea_field( wp_unslash( $settings['ecomai_escalation_keywords_raw'] ) );
			$keywords = array_values( array_filter( array_map( 'trim', preg_split( '/[\r\n,]+/', $raw ) ) ) );
			update_option( 'ecomai_escalation_keywords', wp_json_encode( $keywords ) );
		}

		// Default texts shown translated on the settings page and left unchanged stay the
		// plugin's defaults, so they keep following each visitor's language.
		ECOMAI_Core::keep_default_texts_recognisable();

		// If an API key was submitted with the settings (from the API provider form),
		// save it so the user doesn't have to click both "Save Key" and "Save Settings".
		if ( ! empty( $_POST['api_key'] ) ) {
			$save_provider = isset( $settings['ecomai_provider'] )
				? sanitize_text_field( wp_unslash( $settings['ecomai_provider'] ) )
				: get_option( 'ecomai_provider', 'openai' );
			if ( in_array( $save_provider, ECOMAI_API_Handler::providers(), true ) ) {
				ECOMAI()->api->save_api_key( $save_provider, trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) );
			}
		}

		// Clear product cache if category filter was changed.
	if ( isset( $settings['ecomai_product_category'] ) ) {
		update_option( 'ecomai_product_cache_version', (int) get_option( 'ecomai_product_cache_version', 0 ) + 1, true );
		global $wpdb;
		// Only this plugin's own transients (ecomai_product_link_map_*).
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_ecomai_product_link_map_' ) . '%' ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_timeout_ecomai_product_link_map_' ) . '%' ) );
	}

	delete_option( 'ecomai_model_health' ); // A model may have been changed: worked out again on the next admin page.
	wp_send_json_success( array( 'message' => __( 'Settings saved successfully!', 'neoadaptive-ai-support' ) ) );
	}

	/**
	 * Clears product and other caches via AJAX.
	 */
	public function ajax_clear_cache() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like( '_transient_ecomai_' ) . '%', $wpdb->esc_like( '_transient_timeout_ecomai_' ) . '%' ) );

		$msg = __( 'Cache cleared successfully!', 'neoadaptive-ai-support' );

		/**
		 * Message shown after "Clear Cache". Other scripts refresh their own
		 * cached data here and may add a sentence about it.
		 *
		 * @param string $msg Message.
		 */
		$msg = (string) apply_filters( 'ecomai_clear_cache_message', $msg );

		wp_send_json_success( array( 'message' => $msg ) );
	}
}
