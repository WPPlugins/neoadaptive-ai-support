<?php
/**
 * Admin AJAX handlers for the AI provider: API key, connection test, health, balance, models, Cost Estimator and Prompt Inspector.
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
 * Admin AJAX handlers for the AI provider: API key, connection test, health, balance, models, Cost Estimator and Prompt Inspector.
 */
class ECOMAI_Admin_Provider_Actions {

	/**
	 * Registers the AJAX actions handled here.
	 */
	public function __construct() {
		add_action( 'wp_ajax_ecomai_save_api_key', array( $this, 'ajax_save_api_key' ) );
		add_action( 'wp_ajax_ecomai_test_api', array( $this, 'ajax_test_api' ) );
		add_action( 'wp_ajax_ecomai_get_api_health', array( $this, 'ajax_get_api_health' ) );
		add_action( 'wp_ajax_ecomai_get_api_balance', array( $this, 'ajax_get_api_balance' ) );
		add_action( 'wp_ajax_ecomai_get_models', array( $this, 'ajax_get_models' ) );
		add_action( 'wp_ajax_ecomai_estimate_cost', array( $this, 'ajax_estimate_cost' ) );
		add_action( 'wp_ajax_ecomai_inspect_prompt', array( $this, 'ajax_inspect_prompt' ) );
		add_action( 'wp_ajax_ecomai_inspect_prompt_recent_sessions', array( $this, 'ajax_inspect_prompt_recent_sessions' ) );
	}

	/**
	 * Saves an API key via AJAX.
	 */
	public function ajax_save_api_key() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// A new key may open other models: the lists are asked again, and the warnings worked out again.
		delete_transient( 'ecomai_gemini_models' );
		ECOMAI_API_Handler::forget_model_catalog();
		delete_option( 'ecomai_model_health' );

		$provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';
		// The key is unslashed, sanitized as a text field and trimmed.
		$key      = isset( $_POST['api_key'] ) ? trim( sanitize_text_field( wp_unslash( $_POST['api_key'] ) ) ) : '';

		if ( ! in_array( $provider, ECOMAI_API_Handler::providers(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid provider.', 'neoadaptive-ai-support' ) ) );
		}

		if ( empty( $key ) ) {
			wp_send_json_error( array( 'message' => __( 'API key cannot be empty.', 'neoadaptive-ai-support' ) ) );
		}

		ECOMAI()->api->save_api_key( $provider, $key );
		update_option( 'ecomai_provider', $provider );

		wp_send_json_success( array( 'message' => __( 'API key saved!', 'neoadaptive-ai-support' ) ) );
	}

	/**
	 * Tests API connection via AJAX.
	 */
	public function ajax_test_api() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

			$provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : get_option( 'ecomai_provider', 'openai' );

		// Validate provider is supported.
		if ( ! in_array( $provider, ECOMAI_API_Handler::providers(), true ) ) {
			wp_send_json_error( array( 'message' => sprintf( /* translators: %s: text */ __( 'Invalid provider: %s', 'neoadaptive-ai-support' ), $provider ) ) );
		}

		$started = microtime( true );
		$result  = ECOMAI()->api->test_connection( $provider );
		$elapsed = (int) round( ( microtime( true ) - $started ) * 1000 );

		if ( is_wp_error( $result ) ) {
			// Persist last test result for this provider (used by the API health panel).
			update_option( 'ecomai_last_api_test_' . $provider, array(
				'success'    => false,
				'timestamp'  => time(),
				'elapsed_ms' => $elapsed,
				'message'    => $result->get_error_message(),
				'code'       => $result->get_error_code(),
			), false );

			wp_send_json_error( array(
				'message'  => $result->get_error_message(),
				'code'     => $result->get_error_code(),
				'provider' => $provider,
			) );
		}

		update_option( 'ecomai_last_api_test_' . $provider, array(
			'success'    => true,
			'timestamp'  => time(),
			'elapsed_ms' => $elapsed,
			'message'    => '',
			'code'       => '',
		), false );

		$result['elapsed_ms'] = $elapsed;
		wp_send_json_success( $result );
	}

	/**
	 * Returns API health + usage stats for the API Health panel.
	 */
	public function ajax_get_api_health() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		$primary = get_option( 'ecomai_provider', 'openai' );

		// When the saved provider cannot run here, the panel shows what really runs:
		// OpenAI and a chat model, whatever an earlier setup left in the options.
		$provider_unavailable = ! in_array( $primary, ECOMAI_API_Handler::providers(), true );
		if ( $provider_unavailable ) {
			$saved_model     = (string) get_option( 'ecomai_model', '' );
			$is_openai_model = ( 0 === strpos( $saved_model, 'gpt-' ) || 0 === strpos( $saved_model, 'o1' ) || 0 === strpos( $saved_model, 'o3' ) || 0 === strpos( $saved_model, 'o4' ) );
			// A saved model that is not a chat model (realtime, speech, image,
			// embedding, moderation) is not shown as the running model.
			$is_chat_completions = $is_openai_model
				&& false === stripos( $saved_model, 'realtime' )
				&& false === stripos( $saved_model, 'whisper' )
				&& false === stripos( $saved_model, 'tts-' )
				&& false === stripos( $saved_model, 'dall-e' )
				&& false === stripos( $saved_model, 'text-embedding' )
				&& false === stripos( $saved_model, 'omni-moderation' )
				&& false === stripos( $saved_model, 'gpt-image' )
				&& false === stripos( $saved_model, 'image-1' );
			$primary = 'openai';
			// Default OpenAI model: the plugin's default (low cost, made for many short answers).
			$primary_model = $is_chat_completions ? $saved_model : ECOMAI_API_Handler::BUILT_IN_DEFAULT_MODELS['openai'];
		} else {
			$primary_model = (string) get_option( 'ecomai_model', '' );
		}

		$provider_info = function( $p, $model ) {
			if ( empty( $p ) ) {
				return array(
					'provider'   => '',
					'has_key'    => false,
					'last_test'  => null,
					'balance'    => null,
					'model'      => '',
				);
			}

			$has_key = ECOMAI()->api->has_credentials( $p );
			$balance = null;

			// Only attempt balance fetch for providers we support AND only when a key exists.
			// Uses the internal 5-min transient cache in get_balance().
			if ( $has_key && in_array( $p, ECOMAI_API_Handler::balance_providers(), true ) ) {
				$result = ECOMAI()->api->get_balance( $p );
				if ( ! is_wp_error( $result ) ) {
					$balance = $result;
				} else {
					$balance = array(
						'error' => $result->get_error_message(),
						'code'  => $result->get_error_code(),
					);
				}
			}

			// The active model name is returned too, so the API Health card can
			// show "Model: gpt-4o-mini" under the provider name.

			return array(
				'provider'  => $p,
				'has_key'   => $has_key,
				'key_source' => ECOMAI()->api->api_key_source( $p ),
				'last_test' => get_option( 'ecomai_last_api_test_' . $p, null ),
				'balance'   => $balance,
				'model'     => $model,
			);
		};

		$usage = array(
			'messages_24h' => (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COALESCE(SUM(message_count), 0) FROM $table WHERE started_at >= %s",
				ECOMAI_Conversation::site_time_ago( DAY_IN_SECONDS )
			) ),
			'messages_7d'  => (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COALESCE(SUM(message_count), 0) FROM $table WHERE started_at >= %s",
				ECOMAI_Conversation::site_time_ago( 7 * DAY_IN_SECONDS )
			) ),
			'messages_30d' => (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COALESCE(SUM(message_count), 0) FROM $table WHERE started_at >= %s",
				ECOMAI_Conversation::site_time_ago( 30 * DAY_IN_SECONDS )
			) ),
			'sessions_24h' => (int) $wpdb->get_var( $wpdb->prepare(
				"SELECT COUNT(*) FROM $table WHERE started_at >= %s",
				ECOMAI_Conversation::site_time_ago( DAY_IN_SECONDS )
			) ),
		);

		// Formats the last-test timestamp as a relative string.
		$with_relative_time = static function ( array $info ) {
			if ( ! empty( $info['last_test'] ) && ! empty( $info['last_test']['timestamp'] ) ) {
				$info['last_test']['relative'] = sprintf( /* translators: %s: a duration such as "5 mins". */ __( '%s ago', 'neoadaptive-ai-support' ), human_time_diff( $info['last_test']['timestamp'], time() ) );
			}
			return $info;
		};

		/** This filter is documented in admin/views/settings-api.php */
		$extra = array();
		foreach ( (array) apply_filters( 'ecomai_api_health_extra_slots', array() ) as $slot ) {
			if ( ! is_array( $slot ) ) {
				continue;
			}
			$slot_provider = isset( $slot['provider'] ) ? sanitize_key( $slot['provider'] ) : '';
			if ( '' === $slot_provider ) {
				continue;
			}
			$info          = $with_relative_time( $provider_info( $slot_provider, isset( $slot['model'] ) ? (string) $slot['model'] : '' ) );
			$info['label'] = isset( $slot['label'] ) ? (string) $slot['label'] : '';
			$extra[]       = $info;
		}

		wp_send_json_success( array(
			'primary' => $with_relative_time( $provider_info( $primary, $primary_model ) ),
			'extra'   => $extra,
			'usage'   => $usage,
		) );
	}

	/**
	 * Fetches account balance for a provider (with optional force refresh).
	 */
	public function ajax_get_api_balance() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : '';
		$force    = ! empty( $_POST['force'] );

		if ( empty( $provider ) ) {
			wp_send_json_error( array( 'message' => __( 'Provider is required.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! in_array( $provider, ECOMAI_API_Handler::providers(), true ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid provider.', 'neoadaptive-ai-support' ) ) );
		}

		$result = ECOMAI()->api->get_balance( $provider, $force );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array(
				'message' => $result->get_error_message(),
				'code'    => $result->get_error_code(),
			) );
		}

		wp_send_json_success( $result );
	}

	/**
	 * Fetches available models from the API via AJAX.
	 */
	public function ajax_get_models() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$provider = isset( $_POST['provider'] ) ? sanitize_text_field( wp_unslash( $_POST['provider'] ) ) : get_option( 'ecomai_provider', 'openai' );

		if ( ! in_array( $provider, ECOMAI_API_Handler::providers(), true ) ) {
			$provider = 'openai';
		}

		// "Refresh list" asks the provider again instead of using the list kept for 12 hours.
		if ( ! empty( $_POST['refresh'] ) ) {
			ECOMAI_API_Handler::forget_model_catalog( $provider );
			delete_transient( 'ecomai_gemini_models' );
			delete_option( 'ecomai_model_health' );
		}

		$models = ECOMAI()->api->get_models( $provider );

		// Before an OpenAI key is saved the list cannot be fetched: offer the usual models.
		if ( 'openai' === $provider && ( is_wp_error( $models ) || empty( $models ) ) ) {
			$models = ECOMAI_API_Handler::default_openai_models();
		}

		if ( is_wp_error( $models ) ) {
			wp_send_json_error( array( 'message' => $models->get_error_message() ) );
		}

		$catalog = ECOMAI()->api->model_catalog( $provider );
		wp_send_json_success(
			array(
				'models' => $models,
				'live'   => ! empty( $catalog['live'] ),
				/* translators: %s: model name */
				'unlisted' => __( '%s (no longer listed by the provider)', 'neoadaptive-ai-support' ),
				'source' => ! empty( $catalog['live'] )
					/* translators: %s: time, e.g. "2 hours" */
					? sprintf( __( 'List received from the provider %s ago.', 'neoadaptive-ai-support' ), human_time_diff( (int) $catalog['at'] ) )
					: __( 'Built-in list: the provider\'s own list could not be read (no key saved, or the provider did not answer).', 'neoadaptive-ai-support' ),
			)
		);
	}

	/**
	 * v2.7.6 — Cost Estimator AJAX handler.
	 *
	 * Builds the default-context system prompt, measures its size, then
	 * computes per-message / per-conversation / per-month costs for the
	 * admin's currently-configured provider+model AND a comparison table
	 * of every other provider+model in PROVIDER_PRICING.
	 *
	 * Math:
	 *   - Input tokens for FIRST message in a conversation:
	 *     ceil( prompt_chars / 4 ) tokens (no history yet, no cache hits)
	 *   - Input tokens for SUBSEQUENT messages:
	 *     prompt is the same (cached) + ~100 token avg history per turn
	 *     Most modern providers cache the system prompt portion, so the
	 *     bulk of input tokens get the cached_input rate.
	 *   - Output tokens per message:
	 *     ~200 tokens default (typical 1-2 paragraph reply). Configurable
	 *     via input.
	 *   - Per-conversation cost: 1 cold message + (N-1) warm messages
	 *   - Monthly cost: per-conversation × conversations/day × 30
	 *
	 * Strictly admin-only (manage_options + nonce). Returns JSON; no DB writes.
	 */
	public function ajax_estimate_cost() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// Inputs from the admin (all optional with sensible defaults).
		$conversations_per_day = isset( $_POST['conversations_per_day'] ) ? absint( $_POST['conversations_per_day'] ) : 50;
		$messages_per_conv     = isset( $_POST['messages_per_conv'] ) ? absint( $_POST['messages_per_conv'] ) : 5;
		$avg_output_tokens     = isset( $_POST['avg_output_tokens'] ) ? absint( $_POST['avg_output_tokens'] ) : 200;

		// Sane bounds.
		if ( $conversations_per_day < 0 )  $conversations_per_day = 0;
		if ( $conversations_per_day > 100000 ) $conversations_per_day = 100000;
		if ( $messages_per_conv < 1 ) $messages_per_conv = 1;
		if ( $messages_per_conv > 50 ) $messages_per_conv = 50;
		if ( $avg_output_tokens < 50 ) $avg_output_tokens = 50;
		if ( $avg_output_tokens > 2000 ) $avg_output_tokens = 2000;

		// Prompt size: build the default-context prompt and measure it.
		$prompt = ECOMAI()->inspect_system_prompt( array(
			'session_id'      => '',
		) );
		$prompt_chars = strlen( $prompt );

		// Token estimate: chars / 4 is the generic rule of thumb.
		$prompt_tokens = (int) ceil( $prompt_chars / 4 );

		// Per-message token assumptions:
		//   - First message in a conversation: full system prompt + small user message (~50 tokens).
		//   - Subsequent messages: same system prompt (mostly cached) + accumulated history + new user message.
		//     Approximation: history adds ~100 tokens per prior turn on average.
		$user_msg_tokens     = 50;   // Avg user message length.
		$history_per_turn    = 100;  // Avg tokens added to context per prior turn.

		// Active provider + model.
		// What really runs: the handler's own answer (an option left by an earlier setup may name a provider this site cannot use).
		$active_provider = (string) get_option( 'ecomai_provider', 'openai' );
		if ( ! in_array( $active_provider, ECOMAI_API_Handler::providers(), true ) ) {
			$active_provider = 'openai';
		}
		$active_config = ECOMAI()->api->get_provider_config( $active_provider );
		$active_model  = is_wp_error( $active_config ) ? (string) get_option( 'ecomai_model', ECOMAI_API_Handler::BUILT_IN_DEFAULT_MODELS['openai'] ) : (string) $active_config['model'];

		// Compute cost for a given pricing tuple.
		$compute_cost = function( $pricing ) use ( $prompt_tokens, $user_msg_tokens, $history_per_turn, $messages_per_conv, $avg_output_tokens, $conversations_per_day ) {
			// First message: full prompt at full price.
			$first_input_full   = $prompt_tokens + $user_msg_tokens;
			$first_input_cost   = ( $first_input_full / 1000000 ) * $pricing['input'];
			$first_output_cost  = ( $avg_output_tokens / 1000000 ) * $pricing['output'];
			$first_total        = $first_input_cost + $first_output_cost;

			// Subsequent messages: prompt portion cached, plus growing history + new user msg.
			// Assume avg subsequent message has prompt cached + half-of-history full-price + new user msg.
			$avg_history_tokens     = $history_per_turn * ( ( $messages_per_conv - 1 ) / 2 );
			$subsequent_cached      = $prompt_tokens; // System prompt always re-sent but cached
			$subsequent_full_input  = $avg_history_tokens + $user_msg_tokens;
			$subsequent_input_cost  = ( $subsequent_cached / 1000000 ) * $pricing['cached_input']
									+ ( $subsequent_full_input / 1000000 ) * $pricing['input'];
			$subsequent_output_cost = ( $avg_output_tokens / 1000000 ) * $pricing['output'];
			$subsequent_total       = $subsequent_input_cost + $subsequent_output_cost;

			// Per conversation: 1 cold + (N-1) warm.
			$per_conv = $first_total + ( $messages_per_conv - 1 ) * $subsequent_total;

			// Monthly: 30 days at the daily rate.
			$per_month = $per_conv * $conversations_per_day * 30;

			return array(
				'first_message_cost'      => round( $first_total, 6 ),
				'subsequent_message_cost' => round( $subsequent_total, 6 ),
				'per_conversation_cost'   => round( $per_conv, 4 ),
				'per_month_cost'          => round( $per_month, 2 ),
			);
		};

		// Active model cost.
		$active_pricing = ECOMAI_API_Handler::get_model_pricing( $active_provider, $active_model );
		$active_cost    = $compute_cost( $active_pricing );

		// Comparison table: every model in the pricing table, ranked by per-month cost.
		// Each row carries the provider's colour and label, and is checked against
		// get_models(): a model marked as ending, or no longer listed, is flagged and
		// left out of the "Cheapest" calculation. The model lists are kept in a
		// transient for 15 minutes.
		$providers_catalog = ECOMAI_Admin::get_providers_catalog();
		$api_handler       = ECOMAI()->api;

		// Build a map of {provider => array of {id, name}} from get_models() so
		// we can answer "is model X listed?" and "does its name say deprecated?"
		// for every row in PROVIDER_PRICING. WP_Error or empty results are
		// stored as null so the per-row check can fall through gracefully
		// (no model-list data → no deprecation flag, treat row as active).
		$known_models_by_provider = array();
		foreach ( array_keys( ECOMAI_API_Handler::pricing() ) as $provider_slug ) {
			$cache_key = 'ecomai_ce_models_' . $provider_slug;
			$cached    = get_transient( $cache_key );
			if ( false !== $cached ) {
				$known_models_by_provider[ $provider_slug ] = is_array( $cached ) ? $cached : null;
				continue;
			}

			$result = $api_handler ? $api_handler->get_models( $provider_slug ) : array();
			if ( is_wp_error( $result ) || empty( $result ) || ! is_array( $result ) ) {
				$known_models_by_provider[ $provider_slug ] = null;
				// A failed lookup is kept too, for 5 minutes only, so it is not
				// tried again on every recompute.
				set_transient( $cache_key, array( '__ecomai_no_data__' => true ), 5 * MINUTE_IN_SECONDS );
				continue;
			}

			// Index by model ID for O(1) per-row lookup, preserving the name
			// for the deprecation regex.
			$indexed = array();
			foreach ( $result as $entry ) {
				if ( isset( $entry['id'] ) ) {
					$indexed[ $entry['id'] ] = isset( $entry['name'] ) ? $entry['name'] : $entry['id'];
				}
			}
			$known_models_by_provider[ $provider_slug ] = $indexed;
			set_transient( $cache_key, $indexed, 15 * MINUTE_IN_SECONDS );
		}

		// Regex catches the curated tags the plugin uses in get_models() display
		// names (case-insensitive). Adding new ones is cheap — keep the pattern
		// exhaustive enough that any "this model is on the way out" tag the
		// plugin author writes will be picked up automatically.
		$deprecation_pattern = '/\((deprecated|legacy|preview|beta|sunset|retired)\)/i';

		$comparison = array();
		foreach ( ECOMAI_API_Handler::pricing() as $provider => $models ) {
			$catalog_row    = isset( $providers_catalog[ $provider ] ) ? $providers_catalog[ $provider ] : null;
			$provider_color = $catalog_row && ! empty( $catalog_row['color'] ) ? $catalog_row['color'] : '#6366f1';
			$provider_label = $catalog_row && ! empty( $catalog_row['label'] ) ? $catalog_row['label'] : ucfirst( $provider );
			$known_models   = isset( $known_models_by_provider[ $provider ] ) ? $known_models_by_provider[ $provider ] : null;

			foreach ( $models as $model => $row ) {
				$pricing = array(
					'input'        => $row[0],
					'output'       => $row[1],
					'cached_input' => isset( $row[2] ) ? $row[2] : $row[0],
				);
				$cost = $compute_cost( $pricing );

				// Deprecation / removal classification.
				// - is_deprecated: get_models() lists this model BUT its name
				//   carries a deprecation tag (e.g. "Gemini 2.0 Flash (deprecated)").
				// - is_removed:    PROVIDER_PRICING has this model BUT
				//   get_models() does NOT — the model was removed from the
				//   plugin's curated list (or the provider took it down) and
				//   PROVIDER_PRICING just hasn't been updated yet.
				// - When known_models is null (no data: WP_Error, empty
				//   response, or no API key), neither flag fires
				//   and the row is treated as current. Conservative default.
				$is_deprecated = isset( ECOMAI_API_Handler::ENDING_MODELS[ $provider . '|' . $model ] ); // Announced end.
				$is_removed    = false;
				if ( is_array( $known_models ) && ! isset( $known_models['__ecomai_no_data__'] ) ) {
					if ( ! isset( $known_models[ $model ] ) ) {
						$is_removed = true;
					} elseif ( preg_match( $deprecation_pattern, (string) $known_models[ $model ] ) ) {
						$is_deprecated = true;
					}
				}

				$comparison[] = array(
					'provider'                => $provider,
					'provider_label'          => $provider_label,
					'provider_color'          => $provider_color,
					'model'                   => $model,
					'input_per_1m'            => $row[0],
					'output_per_1m'           => $row[1],
					'cached_input_per_1m'     => isset( $row[2] ) ? $row[2] : $row[0],
					'first_message_cost'      => $cost['first_message_cost'],
					'subsequent_message_cost' => $cost['subsequent_message_cost'],
					'per_conversation_cost'   => $cost['per_conversation_cost'],
					'per_month_cost'          => $cost['per_month_cost'],
					'is_active'               => ( $provider === $active_provider && $model === $active_model ),
					'is_deprecated'           => $is_deprecated,
					'is_removed'              => $is_removed,
				);
			}
		}

		// v2.7.9 — Two-tier sort:
		//   1. Current models (not deprecated, not removed) cheapest-first
		//   2. Deprecated/removed models cheapest-first below them
		// Within the same group, ascending per-month cost. The active model
		// stays wherever its cost slot puts it within its tier — even if the
		// admin's currently-configured model is itself deprecated, we don't
		// hide it (the admin needs to see it's deprecated and decide). The
		// "Cheapest" badge is then awarded by the client to the FIRST current
		// row that isn't the active model, so it never lands on a deprecated
		// model.
		usort( $comparison, function( $a, $b ) {
			$a_outdated = ! empty( $a['is_deprecated'] ) || ! empty( $a['is_removed'] );
			$b_outdated = ! empty( $b['is_deprecated'] ) || ! empty( $b['is_removed'] );
			if ( $a_outdated !== $b_outdated ) {
				return $a_outdated ? 1 : -1;
			}
			return $a['per_month_cost'] <=> $b['per_month_cost'];
		} );

		// The active provider's colour and label are also returned at the top level,
		// for the "Your current setup" panel when the active model has no row in
		// the comparison table.
		$active_catalog = isset( $providers_catalog[ $active_provider ] ) ? $providers_catalog[ $active_provider ] : null;
		$active_color   = $active_catalog && ! empty( $active_catalog['color'] ) ? $active_catalog['color'] : '#6366f1';
		$active_label   = $active_catalog && ! empty( $active_catalog['label'] ) ? $active_catalog['label'] : ucfirst( $active_provider );

		wp_send_json_success( array(
			'prompt_chars'           => $prompt_chars,
			'prompt_tokens'          => $prompt_tokens,
			'active_provider'        => $active_provider,
			'active_provider_label'  => $active_label,
			'active_provider_color'  => $active_color,
			'active_model'           => $active_model,
			'active_pricing'         => $active_pricing,
			'active_cost'            => $active_cost,
			'comparison'             => $comparison,
			'inputs'                 => array(
				'conversations_per_day' => $conversations_per_day,
				'messages_per_conv'     => $messages_per_conv,
				'avg_output_tokens'     => $avg_output_tokens,
			),
		) );
	}

	/**
	 * v2.7.3 — Prompt Inspector AJAX handler.
	 *
	 * Builds the system prompt as it would be assembled for a real AI request,
	 * given the admin's input context (session_id, chat, sample
	 * user message). Returns the full compiled prompt + stats so the admin
	 * can verify which sections appear, what conditional logic ran, and
	 * how big the prompt is in tokens.
	 *
	 * Strictly admin-only (manage_options + nonce). Should NEVER be exposed
	 * via REST or any public endpoint — the prompt may contain knowledge
	 * base content, customer order data, or other internal details.
	 */
	public function ajax_inspect_prompt() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// Build the inspection context from POST. Every field is optional —
		// admin can leave them blank to see the "default / blank session"
		// prompt, or fill them in to simulate a specific scenario.
		$session_id      = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$user_message    = isset( $_POST['user_message'] ) ? sanitize_textarea_field( wp_unslash( $_POST['user_message'] ) ) : '';
		$page_type       = isset( $_POST['page_type'] ) ? sanitize_text_field( wp_unslash( $_POST['page_type'] ) ) : '';

		$context = array(
			'session_id' => $session_id,
		);
		/**
		 * Filters the context of a Prompt Inspector run.
		 *
		 * @param array $context Context given to the prompt builder.
		 */
		$context = (array) apply_filters( 'ecomai_prompt_inspector_context', $context );
		if ( '' !== $page_type ) {
			$context['type'] = $page_type;
		}
		if ( '' !== $user_message ) {
			$context['user_message'] = $user_message;
		}

		// Time the build for diagnostics — useful when the prompt is slow to
		// assemble (large knowledge base, lots of products, etc.).
		$start  = microtime( true );
		$prompt = ECOMAI()->inspect_system_prompt( $context );
		$elapsed_ms = round( ( microtime( true ) - $start ) * 1000, 2 );

		// Stats: char count, rough token estimate (chars ÷ 4 — a generic
		// rule of thumb that's close enough for most LLMs), section count
		// (counts `\n## ` headers — every major section in build_system_prompt
		// uses this convention).
		$char_count    = strlen( $prompt );
		$token_estimate = (int) ceil( $char_count / 4 );
		$section_count = preg_match_all( '/\n## /', $prompt );

		wp_send_json_success( array(
			'prompt'          => $prompt,
			'char_count'      => $char_count,
			'token_estimate'  => $token_estimate,
			'section_count'   => $section_count,
			'elapsed_ms'      => $elapsed_ms,
			'context_applied' => array(
				'session_id'      => $session_id,
				'page_type'       => $page_type,
				'user_message'    => $user_message,
			),
		) );
	}

	/**
	 * Returns the 10 most-recent session IDs from ecomai_conversations,
	 * for the Prompt Inspector's "Use recent" dropdown. Each entry includes
	 * the session_id, a short preview of the first user message (so admin
	 * can recognize which session is which), and the started_at date.
	 *
	 * Admin-only (manage_options + nonce).
	 */
	public function ajax_inspect_prompt_recent_sessions() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$rows  = $wpdb->get_results(
			"SELECT id, session_id, messages, started_at, user_email
			 FROM {$table}
			 ORDER BY started_at DESC
			 LIMIT 10"
		);

		$result = array();
		foreach ( (array) $rows as $row ) {
			// Get first user message as preview, truncated to ~60 chars.
			$preview      = '';
			$messages     = json_decode( $row->messages, true );
			if ( is_array( $messages ) ) {
				foreach ( $messages as $msg ) {
					if ( isset( $msg['role'] ) && 'user' === $msg['role'] && ! empty( $msg['content'] ) ) {
						$preview = substr( wp_strip_all_tags( $msg['content'] ), 0, 60 );
						if ( strlen( $msg['content'] ) > 60 ) $preview .= '…';
						break;
					}
				}
			}
			$result[] = array(
				'session_id' => $row->session_id,
				'preview'    => $preview ?: __( '(no user messages yet)', 'neoadaptive-ai-support' ),
				'started_at' => $row->started_at,
				'email'      => $row->user_email ?: '',
			);
		}

		wp_send_json_success( array( 'sessions' => $result ) );
	}
}
