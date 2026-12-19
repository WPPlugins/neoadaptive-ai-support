<?php
/**
 * AI Provider Settings View.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$current_provider = get_option( 'ecomai_provider', 'openai' );
$current_model    = get_option( 'ecomai_model', ECOMAI_API_Handler::BUILT_IN_DEFAULT_MODELS['openai'] );
$temperature      = get_option( 'ecomai_temperature', 0.7 );
$max_tokens       = get_option( 'ecomai_max_tokens', 1024 );
$timeout          = get_option( 'ecomai_timeout', 30 );
$system_prompt    = get_option( 'ecomai_system_prompt', '' );

// Single source of truth for provider metadata (icons, console URLs, colors).
// Shared with the onboarding modal so labels/icons/links stay in sync.
$providers = ECOMAI_Admin::get_providers_catalog();

// True when the saved provider cannot run on this site: the assistant then
// uses OpenAI.
$ecomai_provider_unavailable = ! isset( $providers[ $current_provider ] );
?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-settings-style-next', 'admin/assets/views/settings-next.css' ); ?>
<div class="ecomai-stn ecomai-stn-settings-api" id="ecomai-st">
<div class="ecomai-view-header">
	<div>
		<h1><?php esc_html_e( 'AI Provider', 'neoadaptive-ai-support' ); ?></h1>
		<p class="ecomai-subtitle"><?php esc_html_e( 'Configure which AI model powers your chatbot.', 'neoadaptive-ai-support' ); ?></p>
	</div>
	<button class="ecomai-btn ecomai-btn-primary ecomai-save-btn" id="ecomai-save-api-settings" data-form="ecomai-api-settings-form"><?php esc_html_e( 'Save Settings', 'neoadaptive-ai-support' ); ?></button>
</div>

<?php
// Initial health data for server-side render.
$primary_key_saved  = ECOMAI()->api->has_credentials( $current_provider );
$primary_test       = get_option( 'ecomai_last_api_test_' . $current_provider, null );

// When the saved provider cannot run here, the panel shows what really runs:
// OpenAI and a chat model, whatever an earlier setup left in the options.
if ( $ecomai_provider_unavailable ) {
	$health_primary_provider  = 'openai';
	$is_openai_model           = ( 0 === strpos( $current_model, 'gpt-' ) || 0 === strpos( $current_model, 'o1' ) || 0 === strpos( $current_model, 'o3' ) || 0 === strpos( $current_model, 'o4' ) );
	$is_chat_completions_model = $is_openai_model && false === stripos( $current_model, 'realtime' )
		&& false === stripos( $current_model, 'whisper' )
		&& false === stripos( $current_model, 'tts-' )
		&& false === stripos( $current_model, 'dall-e' )
		&& false === stripos( $current_model, 'text-embedding' )
		&& false === stripos( $current_model, 'omni-moderation' )
		&& false === stripos( $current_model, 'gpt-image' )
		&& false === stripos( $current_model, 'image-1' );
	$health_primary_model      = $is_chat_completions_model ? $current_model : ECOMAI_API_Handler::BUILT_IN_DEFAULT_MODELS['openai'];
	$health_primary_key_saved  = ! empty( ECOMAI()->api->get_api_key( 'openai' ) );
	$health_primary_test       = get_option( 'ecomai_last_api_test_openai', null );
} else {
	$health_primary_provider  = $current_provider;
	$health_primary_model     = $current_model;
	$health_primary_key_saved = $primary_key_saved;
	$health_primary_test      = $primary_test;
}

/**
 * Filters the extra provider panels of the "API Health & Usage" card.
 *
 * @param array $slots List of panels: label, provider (slug), model. A panel without a provider is not shown.
 */
$ecomai_health_extra_slots = array_filter( (array) apply_filters( 'ecomai_api_health_extra_slots', array() ), 'is_array' );

global $wpdb;
$ecomai_conv_table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
$msgs_24h = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(message_count),0) FROM $ecomai_conv_table WHERE started_at >= %s", ECOMAI_Conversation::site_time_ago( DAY_IN_SECONDS ) ) );
$msgs_7d  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(message_count),0) FROM $ecomai_conv_table WHERE started_at >= %s", ECOMAI_Conversation::site_time_ago( 7 * DAY_IN_SECONDS ) ) );
$msgs_30d = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COALESCE(SUM(message_count),0) FROM $ecomai_conv_table WHERE started_at >= %s", ECOMAI_Conversation::site_time_ago( 30 * DAY_IN_SECONDS ) ) );
$sess_24h = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $ecomai_conv_table WHERE started_at >= %s", ECOMAI_Conversation::site_time_ago( DAY_IN_SECONDS ) ) );

$render_provider_block = function( $slug, $label_text, $has_key, $test, $providers, $model = '' ) {
	$color  = isset( $providers[ $slug ] ) ? $providers[ $slug ]['color'] : '#6366f1';
	$icon   = isset( $providers[ $slug ] ) ? $providers[ $slug ]['icon'] : '';
	$plabel = isset( $providers[ $slug ] ) ? $providers[ $slug ]['label'] : $slug;

	$status_class = 'ecomai-health-dot--unknown';
	$status_txt   = __( 'Not tested', 'neoadaptive-ai-support' );
	$status_sub   = '';

	$from_connectors = 'connectors' === ECOMAI()->api->api_key_source( $slug );
	if ( ! $has_key ) {
		$status_class = 'ecomai-health-dot--bad';
		$status_txt   = __( 'No API key', 'neoadaptive-ai-support' );
		$status_sub   = __( 'Save your API key to enable this provider', 'neoadaptive-ai-support' );
	} elseif ( is_array( $test ) && ! empty( $test['success'] ) ) {
		$status_class = 'ecomai-health-dot--good';
		$status_txt   = __( 'Connection OK', 'neoadaptive-ai-support' );
		$elapsed      = ! empty( $test['elapsed_ms'] ) ? '(' . (int) $test['elapsed_ms'] . 'ms)' : '';
		$when         = ! empty( $test['timestamp'] ) ? sprintf( /* translators: %s: a duration such as "5 mins". */ __( '%s ago', 'neoadaptive-ai-support' ), human_time_diff( (int) $test['timestamp'], time() ) ) : '';
		$status_sub   = trim( __( 'Tested', 'neoadaptive-ai-support' ) . ' ' . $when . ' ' . $elapsed );
	} elseif ( is_array( $test ) && empty( $test['success'] ) ) {
		$status_class = 'ecomai-health-dot--bad';
		$status_txt   = __( 'Last test failed', 'neoadaptive-ai-support' );
		$status_sub   = ! empty( $test['message'] ) ? $test['message'] : __( 'Unknown error', 'neoadaptive-ai-support' );
	} else {
		$status_class = 'ecomai-health-dot--warn';
		$status_txt   = __( 'Key saved — not tested', 'neoadaptive-ai-support' );
		$status_sub   = __( 'Click "Test Connection" to verify.', 'neoadaptive-ai-support' );
	}

	// Balance block: only for providers that expose a balance endpoint (same list as the
	// script below and ajax_get_api_health()).
	// Note on Gemini: the generative API doesn't expose billing at all (real usage
	// lives in Google Cloud Billing which requires OAuth). We validate the key and
	// point admins at the Cloud Console.
	$balance_supported = in_array( $slug, ECOMAI_API_Handler::balance_providers(), true );
	?>
	<div class="ecomai-health-slot" data-provider-slot="<?php echo esc_attr( $slug ); ?>">
		<div class="ecomai-health-slot-label"><?php echo esc_html( $label_text ); ?></div>
		<div class="ecomai-health-slot-body">
			<div class="ecomai-health-slot-provider">
				<span class="ecomai-health-icon" style="color:<?php echo esc_attr( $color ); ?>;"><?php echo wp_kses( $icon, ECOMAI_Assets::allowed_html() ); ?></span>
				<strong><?php echo esc_html( $plabel ); ?></strong>
			</div>
			<?php
			// The active model name sits right under the provider, next to
			// "Connection OK", so a model that cannot chat is obvious without
			// scrolling down to the Provider Configuration form.
			if ( ! empty( $model ) ) :
			?>
				<div class="ecomai-health-model" data-model-slot="<?php echo esc_attr( $slug ); ?>" title="<?php esc_attr_e( 'Active model — change in Provider Configuration below', 'neoadaptive-ai-support' ); ?>">
					<span class="ecomai-health-model-label"><?php esc_html_e( 'Model:', 'neoadaptive-ai-support' ); ?></span>
					<code class="ecomai-health-model-name"><?php echo esc_html( $model ); ?></code>
				</div>
			<?php endif; ?>
			<div class="ecomai-health-status">
				<span class="ecomai-health-dot <?php echo esc_attr( $status_class ); ?>"></span>
				<span class="ecomai-health-status-txt"><?php echo esc_html( $status_txt ); ?></span>
			</div>
			<div class="ecomai-health-sub" title="<?php echo esc_attr( $status_sub ); ?>"><?php echo esc_html( $status_sub ); ?></div>
			<?php if ( $from_connectors ) : ?>
				<div class="ecomai-health-hint"><?php esc_html_e( 'Key from WordPress Settings > Connectors', 'neoadaptive-ai-support' ); ?></div>
			<?php endif; ?>
			<?php if ( $balance_supported && $has_key ) : ?>
				<div class="ecomai-health-balance" data-balance-slot="<?php echo esc_attr( $slug ); ?>">
					<div class="ecomai-health-balance-loading"><?php esc_html_e( 'Checking balance…', 'neoadaptive-ai-support' ); ?></div>
				</div>
			<?php endif; ?>
		</div>
	</div>
	<?php
};
?>

<!-- API Health & Usage -->
<div class="ecomai-card ecomai-api-health-card ecomai-mb-24">
	<div class="ecomai-card-header">
		<h2><?php esc_html_e( 'API Health & Usage', 'neoadaptive-ai-support' ); ?></h2>
		<button type="button" id="ecomai-refresh-api-health" class="ecomai-btn ecomai-btn-ghost ecomai-btn-xs" title="<?php esc_attr_e( 'Refresh', 'neoadaptive-ai-support' ); ?>">
			<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"></polyline><path d="M3.51 15a9 9 0 1 0 .49-3.51"></path></svg>
		</button>
	</div>
	<div class="ecomai-card-body">
		<div class="ecomai-health-grid">
			<?php $render_provider_block( $health_primary_provider, __( 'AI Provider', 'neoadaptive-ai-support' ), $health_primary_key_saved, $health_primary_test, $providers, $health_primary_model ); ?>
			<?php
			foreach ( $ecomai_health_extra_slots as $ecomai_slot ) {
				$ecomai_slot_provider = isset( $ecomai_slot['provider'] ) ? sanitize_key( $ecomai_slot['provider'] ) : '';
				if ( '' === $ecomai_slot_provider ) {
					continue;
				}
				$render_provider_block(
					$ecomai_slot_provider,
					isset( $ecomai_slot['label'] ) ? (string) $ecomai_slot['label'] : '',
					ECOMAI()->api->has_credentials( $ecomai_slot_provider ),
					get_option( 'ecomai_last_api_test_' . $ecomai_slot_provider, null ),
					$providers,
					isset( $ecomai_slot['model'] ) ? (string) $ecomai_slot['model'] : ''
				);
			}
			?>
			<div class="ecomai-health-slot ecomai-health-slot--usage">
				<div class="ecomai-health-slot-label"><?php esc_html_e( 'Usage', 'neoadaptive-ai-support' ); ?></div>
				<div class="ecomai-health-slot-body">
					<div class="ecomai-usage-grid">
						<div><strong id="ecomai-usage-msgs-24h"><?php echo (int) $msgs_24h; ?></strong><small><?php esc_html_e( 'msgs / 24h', 'neoadaptive-ai-support' ); ?></small></div>
						<div><strong id="ecomai-usage-msgs-7d"><?php echo (int) $msgs_7d; ?></strong><small><?php esc_html_e( 'msgs / 7d', 'neoadaptive-ai-support' ); ?></small></div>
						<div><strong id="ecomai-usage-msgs-30d"><?php echo (int) $msgs_30d; ?></strong><small><?php esc_html_e( 'msgs / 30d', 'neoadaptive-ai-support' ); ?></small></div>
						<div><strong id="ecomai-usage-sess-24h"><?php echo (int) $sess_24h; ?></strong><small><?php esc_html_e( 'sessions / 24h', 'neoadaptive-ai-support' ); ?></small></div>
					</div>
				</div>
			</div>
		</div>
	</div>
</div>

<?php ECOMAI_Assets::print_style_file( 'ecomai-settings-api-style', 'admin/assets/views/settings-api.css' ); ?>

<form id="ecomai-api-settings-form" data-section="api">
	<!-- Provider Cards -->
	<div class="ecomai-card ecomai-mb-24">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Select Provider', 'neoadaptive-ai-support' ); ?></h2>
		</div>
		<div class="ecomai-card-body">
			<?php
			$display_selected_provider = isset( $providers[ $current_provider ] ) ? $current_provider : 'openai';
			?>
			<div class="ecomai-provider-grid">
				<?php foreach ( $providers as $key => $provider ) : ?>
					<?php
					// The "Get API key" link is for providers whose keys come from another site.
					$has_external_console = ! empty( $provider['console_url'] ) && 0 !== strpos( (string) $provider['console_url'], admin_url() );
					$ecomai_card_classes = 'ecomai-provider-card';
					if ( $display_selected_provider === $key ) {
						$ecomai_card_classes .= ' selected';
					}
					?>
					<label class="<?php echo esc_attr( $ecomai_card_classes ); ?>" data-provider="<?php echo esc_attr( $key ); ?>" style="--ecomai-provider-color:<?php echo esc_attr( $provider['color'] ); ?>;">
						<input type="radio" name="settings[ecomai_provider]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $display_selected_provider, $key ); ?> class="ecomai-provider-radio">
					<div class="ecomai-provider-icon" style="color:<?php echo esc_attr( $provider['color'] ); ?>">
							<?php echo wp_kses( $provider['icon'], ECOMAI_Assets::allowed_html() ); ?>
						</div>
						<div class="ecomai-provider-info">
							<strong>
								<?php echo esc_html( $provider['label'] ); ?>
							</strong>
							<span><?php echo esc_html( $provider['description'] ); ?></span>
						</div>
						<?php if ( $has_external_console ) : ?>
							<a href="<?php echo esc_url( $provider['console_url'] ); ?>" target="_blank" rel="noopener noreferrer"
								class="ecomai-provider-card-link"
								title="<?php echo esc_attr( sprintf( /* translators: %s: text */ __( 'Get an API key from %s', 'neoadaptive-ai-support' ), $provider['label'] ) ); ?>"
								aria-label="<?php echo esc_attr( sprintf( /* translators: %s: text */ __( 'Get an API key from %s (opens in a new tab)', 'neoadaptive-ai-support' ), $provider['label'] ) ); ?>">
								<span class="ecomai-provider-card-link-label"><?php esc_html_e( 'Get API key', 'neoadaptive-ai-support' ); ?></span>
								<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17L17 7"/><path d="M7 7h10v10"/></svg>
							</a>
						<?php endif; ?>
						<div class="ecomai-provider-check">
							<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3"><polyline points="20 6 9 17 4 12"></polyline></svg>
						</div>
					</label>
				<?php endforeach; ?>
			</div>
		</div>
	</div>

	<!-- API Key -->
	<div class="ecomai-card ecomai-mb-24">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'API Key', 'neoadaptive-ai-support' ); ?></h2>
			<span id="ecomai-api-live-status" class="ecomai-badge"></span>
		</div>
		<div class="ecomai-card-body">
			<div class="ecomai-form-row">
				<label class="ecomai-label"><?php esc_html_e( 'API Key', 'neoadaptive-ai-support' ); ?></label>
				<div class="ecomai-input-group">
					<input type="password" id="ecomai-api-key-input" class="ecomai-input ecomai-input-mono" placeholder="sk-…" autocomplete="off">
					<button type="button" id="ecomai-api-key-toggle" class="ecomai-input-addon" title="<?php esc_attr_e( 'Show/hide key', 'neoadaptive-ai-support' ); ?>">
						<svg class="ecomai-eye-show" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"></path><circle cx="12" cy="12" r="3"></circle></svg>
						<svg class="ecomai-eye-hide ecomai-hidden" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line></svg>
					</button>
				</div>
				<div class="ecomai-form-actions">
					<button type="button" id="ecomai-save-key-btn" class="ecomai-btn ecomai-btn-primary"><?php esc_html_e( 'Save Key', 'neoadaptive-ai-support' ); ?></button>
					<button type="button" id="ecomai-test-api-btn" class="ecomai-btn ecomai-btn-secondary"><?php esc_html_e( 'Test Connection', 'neoadaptive-ai-support' ); ?></button>
				</div>
				<p class="ecomai-help">
					<?php esc_html_e( 'Your API key is stored encrypted in the WordPress database.', 'neoadaptive-ai-support' ); ?>
					<strong id="ecomai-key-stored-indicator" class="ecomai-text-success <?php echo '' === ECOMAI()->api->get_own_api_key( $current_provider ) ? 'ecomai-hidden' : ''; ?>"><?php esc_html_e( 'Key saved', 'neoadaptive-ai-support' ); ?></strong>
				</p>
				<?php if ( 'connectors' === ECOMAI()->api->api_key_source( $current_provider ) ) : ?>
					<p class="ecomai-help ecomai-text-success" id="ecomai-key-connectors-note">
						<?php if ( ECOMAI_API_Handler::WP_AI === $current_provider ) : ?>
							<?php esc_html_e( 'WordPress AI uses the AI providers connected in Settings > Connectors: nothing to enter here.', 'neoadaptive-ai-support' ); ?>
						<?php else : ?>
							<?php esc_html_e( 'Using the key saved in WordPress Settings > Connectors. A key saved here takes priority.', 'neoadaptive-ai-support' ); ?>
						<?php endif; ?>
					</p>
				<?php endif; ?>
			</div>
		</div>
	</div>

	<!-- Model Selection -->
	<div class="ecomai-card ecomai-mb-24">
		<div class="ecomai-card-header">
			<h2><?php esc_html_e( 'Model', 'neoadaptive-ai-support' ); ?></h2>
		</div>
		<div class="ecomai-card-body">
			<div class="ecomai-form-row">
				<label class="ecomai-label"><?php esc_html_e( 'AI Model', 'neoadaptive-ai-support' ); ?></label>
				<div class="ecomai-select-with-refresh">
					<select name="settings[ecomai_model]" id="ecomai-model-select" class="ecomai-select">
						<option value="<?php echo esc_attr( $current_model ); ?>"><?php echo esc_html( $current_model ); ?></option>
					</select>
					<button type="button" id="ecomai-load-models-btn" class="ecomai-btn ecomai-btn-ghost ecomai-btn-icon" title="<?php esc_attr_e( 'Load available models', 'neoadaptive-ai-support' ); ?>">
						<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="1 4 1 10 7 10"></polyline><path d="M3.51 15a9 9 0 1 0 .49-3.51"></path></svg>
					</button>
					</div>
					<p class="ecomai-help"><?php esc_html_e( 'Click the refresh icon to load available models from the API.', 'neoadaptive-ai-support' ); ?></p>
			</div>
		</div>
	</div>

	<!-- Advanced Settings Accordion -->
	<div class="ecomai-card ecomai-mb-24">
		<button type="button" class="ecomai-accordion-header" data-accordion="ecomai-advanced-settings">
			<span><?php esc_html_e( 'Advanced Settings', 'neoadaptive-ai-support' ); ?></span>
			<svg class="ecomai-accordion-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
		</button>
		<div id="ecomai-advanced-settings" class="ecomai-accordion-body">
			<div class="ecomai-card-body">
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Temperature', 'neoadaptive-ai-support' ); ?> <span class="ecomai-range-value" id="temp-value"><?php echo esc_html( $temperature ); ?></span></label>
					<input type="range" name="settings[ecomai_temperature]" id="ecomai-temperature" min="0" max="2" step="0.1" value="<?php echo esc_attr( $temperature ); ?>" class="ecomai-range" data-display="temp-value">
					<div class="ecomai-temp-presets">
						<button type="button" class="ecomai-temp-preset" data-value="0.2"><?php esc_html_e( 'Factual (0.2)', 'neoadaptive-ai-support' ); ?></button>
						<button type="button" class="ecomai-temp-preset" data-value="0.7"><?php esc_html_e( 'Balanced (0.7)', 'neoadaptive-ai-support' ); ?></button>
						<button type="button" class="ecomai-temp-preset" data-value="1.2"><?php esc_html_e( 'Creative (1.2)', 'neoadaptive-ai-support' ); ?></button>
					</div>
					<p class="ecomai-help"><?php esc_html_e( '0 = deterministic, 2 = highly creative. Recommended: 0.5–0.9 for support bots.', 'neoadaptive-ai-support' ); ?></p>
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Max Tokens', 'neoadaptive-ai-support' ); ?></label>
					<input type="number" name="settings[ecomai_max_tokens]" value="<?php echo esc_attr( $max_tokens ); ?>" min="128" max="8192" class="ecomai-input ecomai-input-sm">
					<p class="ecomai-help"><?php esc_html_e( 'Maximum reply length in tokens (~4 chars each). 512–2048 recommended.', 'neoadaptive-ai-support' ); ?></p>
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Request Timeout (seconds)', 'neoadaptive-ai-support' ); ?></label>
					<input type="number" name="settings[ecomai_timeout]" value="<?php echo esc_attr( $timeout ); ?>" min="10" max="120" class="ecomai-input ecomai-input-sm">
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label">
						<?php esc_html_e( 'System Prompt', 'neoadaptive-ai-support' ); ?>
					</label>
					<textarea name="settings[ecomai_system_prompt]" id="ecomai-system-prompt" class="ecomai-textarea ecomai-textarea-lg" rows="8"><?php echo esc_textarea( $system_prompt ); ?></textarea>
					<p class="ecomai-help">
						<?php esc_html_e( 'Available variables: ', 'neoadaptive-ai-support' ); ?>
						<code>{bot_name}</code>, <code>{site_name}</code>, <code>{store_url}</code>, <code>{current_date}</code>
					</p>
				</div>
			</div>
		</div>
	</div>

	<?php
	/**
	 * Fires at the end of the AI Provider settings form, after the provider,
	 * key, model and advanced settings. Fields printed here are sent with the form.
	 *
	 * @param array  $providers        Provider cards keyed by slug.
	 * @param string $current_provider Saved provider.
	 */
	do_action( 'ecomai_settings_api_after_provider', $providers, $current_provider );
	?>
</form>

<?php
/**
 * Cost Estimator card.
 *
 * Projects the cost of running the current prompt (per message, per
 * conversation, per month) for the active provider and model and for every
 * other model in the pricing table. Each comparison row carries a left border
 * in the provider's colour, a coloured dot and the provider's label.
 */
$ecomai_ce_strings = array(
	'computing'             => __( 'Computing…', 'neoadaptive-ai-support' ),
	'recompute'             => __( 'Recompute', 'neoadaptive-ai-support' ),
	'computeFailed'         => __( 'Could not compute estimate.', 'neoadaptive-ai-support' ),
	'networkError'          => __( 'Network error.', 'neoadaptive-ai-support' ),
	'activeSetup'           => __( 'Your current setup', 'neoadaptive-ai-support' ),
	'promptSize'            => __( 'Prompt size:', 'neoadaptive-ai-support' ),
	'firstMsg'              => __( 'First message:', 'neoadaptive-ai-support' ),
	'subsequentMsg'         => __( 'Each follow-up:', 'neoadaptive-ai-support' ),
	'perConversation'       => __( 'Per conversation:', 'neoadaptive-ai-support' ),
	'perMonth'              => __( 'Per month:', 'neoadaptive-ai-support' ),
	'approxPricing'         => /* translators: 1: text, 2: text */ __( 'Pricing for "%1$s" is unknown — falling back to "%2$s" pricing.', 'neoadaptive-ai-support' ),
	'comparisonTitle'       => __( 'Provider comparison (cheapest first)', 'neoadaptive-ai-support' ),
	'cheapestBadge'         => __( 'Cheapest', 'neoadaptive-ai-support' ),
	'currentBadge'          => __( 'Current', 'neoadaptive-ai-support' ),
	'deprecatedBadge'       => __( 'Deprecated', 'neoadaptive-ai-support' ),
	'removedBadge'          => __( 'Removed', 'neoadaptive-ai-support' ),
	'deprecatedTooltip'     => __( 'This model is flagged as deprecated by the provider — pricing data is shown for reference only. Avoid selecting it for new conversations.', 'neoadaptive-ai-support' ),
	'removedTooltip'        => __( 'This model is no longer in the available-models list — it was retired by the provider or pruned from the plugin. Pricing data is shown for reference only.', 'neoadaptive-ai-support' ),
	'savings'               => /* translators: %s: text */ __( 'You\'d save %s/month by switching to this model.', 'neoadaptive-ai-support' ),
	'pricingNote'           => __( 'Prices are approximate and providers change them: check your provider\'s current prices before deciding.', 'neoadaptive-ai-support' ),
);
?>
<?php
/**
 * Cost Estimator: what the current model costs for a given number of conversations,
 * and the same for the other models.
 */
?>
<div class="ecomai-card ecomai-card--collapsible" id="ecomai-cost-estimator-card" style="margin-top: 24px;">
	<div class="ecomai-card-header">
		<h2>
			<span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:6px;background:rgba(16,185,129,0.1);color:#10b981;margin-right:8px;vertical-align:middle;">💰</span>
			<?php esc_html_e( 'Cost Estimator', 'neoadaptive-ai-support' ); ?>
			<span class="ecomai-badge ecomai-badge-gray" style="margin-left: 8px; font-size: 10px; vertical-align: middle;"><?php esc_html_e( 'Developer Tool', 'neoadaptive-ai-support' ); ?></span>
		</h2>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body">
		<p class="ecomai-help ecomai-mb-16">
			<?php esc_html_e( 'Project the per-message, per-conversation, and monthly cost of running the chatbot at scale based on your active AI provider+model. Compare every supported provider side-by-side to see if a cheaper model would save you money.', 'neoadaptive-ai-support' ); ?>
		</p>

		<!-- Inputs -->
		<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 16px; margin-bottom: 16px;">
			<div class="ecomai-form-row">
				<label class="ecomai-label" for="ecomai-ce-conv-per-day"><?php esc_html_e( 'Conversations per day', 'neoadaptive-ai-support' ); ?></label>
				<input type="number" id="ecomai-ce-conv-per-day" class="ecomai-input" min="0" max="100000" step="1" value="50">
			</div>
			<div class="ecomai-form-row">
				<label class="ecomai-label" for="ecomai-ce-msgs-per-conv"><?php esc_html_e( 'Messages / conversation', 'neoadaptive-ai-support' ); ?></label>
				<input type="number" id="ecomai-ce-msgs-per-conv" class="ecomai-input" min="1" max="50" step="1" value="5">
			</div>
			<div class="ecomai-form-row">
				<label class="ecomai-label" for="ecomai-ce-output-tokens"><?php esc_html_e( 'Avg output tokens / reply', 'neoadaptive-ai-support' ); ?></label>
				<input type="number" id="ecomai-ce-output-tokens" class="ecomai-input" min="50" max="2000" step="50" value="200">
			</div>
		</div>

		<button type="button" id="ecomai-ce-recompute-btn" class="ecomai-btn ecomai-btn-primary" style="margin-bottom: 16px;"><?php esc_html_e( 'Recompute', 'neoadaptive-ai-support' ); ?></button>
		<span id="ecomai-ce-status" style="margin-left: 8px; font-size: 13px; color: var(--ecomai-gray-500, #6b7280);"></span>

		<!-- Active setup summary -->
		<div id="ecomai-ce-active-summary" style="display:none;"></div>

		<!-- Comparison table -->
		<div id="ecomai-ce-comparison-wrap" style="display:none;">
			<h3 style="font-size: 14px; font-weight: 600; margin: 0 0 12px 0; color: var(--ecomai-gray-700, #374151);"><?php esc_html_e( 'Provider comparison (cheapest first)', 'neoadaptive-ai-support' ); ?></h3>
			<div style="overflow-x: auto; border: 1px solid var(--ecomai-gray-200, #e5e7eb); border-radius: 8px;">
				<table id="ecomai-ce-comparison-table" style="width: 100%; border-collapse: collapse; font-size: 13px;">
					<thead>
						<tr style="background: var(--ecomai-gray-50, #f9fafb); border-bottom: 1px solid var(--ecomai-gray-200, #e5e7eb);">
							<th style="text-align: left; padding: 10px 14px; font-weight: 600; white-space: nowrap;"><?php esc_html_e( 'Provider · Model', 'neoadaptive-ai-support' ); ?></th>
							<th style="text-align: right; padding: 10px 14px; font-weight: 600; white-space: nowrap;"><?php esc_html_e( 'Per first msg', 'neoadaptive-ai-support' ); ?></th>
							<th style="text-align: right; padding: 10px 14px; font-weight: 600; white-space: nowrap;"><?php esc_html_e( 'Per follow-up', 'neoadaptive-ai-support' ); ?></th>
							<th style="text-align: right; padding: 10px 14px; font-weight: 600; white-space: nowrap;"><?php esc_html_e( 'Per conv.', 'neoadaptive-ai-support' ); ?></th>
							<th style="text-align: right; padding: 10px 14px; font-weight: 600; white-space: nowrap;"><?php esc_html_e( 'Per month', 'neoadaptive-ai-support' ); ?></th>
						</tr>
					</thead>
					<tbody id="ecomai-ce-comparison-tbody"></tbody>
				</table>
			</div>
			<p class="ecomai-help" style="margin-top: 12px; font-size: 12px;">
				<?php esc_html_e( 'Prices are approximate: check your provider\'s current prices before deciding. The numbers assume prompt caching is enabled (most providers). The output token estimate is rough — actual costs vary with reply length.', 'neoadaptive-ai-support' ); ?>
			</p>
		</div>
	</div>
</div>

</div><!-- #ecomai-st -->
<?php ECOMAI_Assets::capture(); ?>
(function() {
	'use strict';

	var ceNonce   = <?php echo wp_json_encode( wp_create_nonce( 'ecomai_admin_nonce' ) ); ?>;
	var ceAjaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
	var T         = <?php echo wp_json_encode( $ecomai_ce_strings ); ?>;

	var convInput      = document.getElementById( 'ecomai-ce-conv-per-day' );
	var msgsInput      = document.getElementById( 'ecomai-ce-msgs-per-conv' );
	var outputInput    = document.getElementById( 'ecomai-ce-output-tokens' );
	var recomputeBtn   = document.getElementById( 'ecomai-ce-recompute-btn' );
	var statusEl       = document.getElementById( 'ecomai-ce-status' );
	var summaryEl      = document.getElementById( 'ecomai-ce-active-summary' );
	var comparisonWrap = document.getElementById( 'ecomai-ce-comparison-wrap' );
	var tbody          = document.getElementById( 'ecomai-ce-comparison-tbody' );

	if ( ! recomputeBtn ) return;

	function setStatus( msg, isError ) {
		statusEl.textContent = msg || '';
		statusEl.style.color = isError ? '#b91c1c' : 'var(--ecomai-gray-500, #6b7280)';
	}

	function formatCurrency( n ) {
		// Adaptive precision: small numbers need more decimals to be meaningful.
		var decimals;
		if ( n < 0.001 )      decimals = 6;
		else if ( n < 0.01 )  decimals = 5;
		else if ( n < 0.1 )   decimals = 4;
		else if ( n < 1 )     decimals = 3;
		else if ( n < 100 )   decimals = 2;
		else                  decimals = 0;
		return '$' + n.toFixed( decimals );
	}

	function escapeHtml( s ) {
		return String( s ).replace( /[&<>"']/g, function( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		});
	}

	// Tiny color util: convert "#RRGGBB" → "rgba(R,G,B,a)" so we can paint a soft
	// tinted background derived from the brand color without needing per-provider
	// rgba values. Falls back to indigo if the input isn't 6-digit hex.
	function hexToRgba( hex, alpha ) {
		var m = String( hex || '' ).match( /^#?([0-9a-f]{6})$/i );
		if ( ! m ) return 'rgba(99,102,241,' + alpha + ')';
		var n = parseInt( m[ 1 ], 16 );
		var r = ( n >> 16 ) & 255;
		var g = ( n >>  8 ) & 255;
		var b =   n         & 255;
		return 'rgba(' + r + ',' + g + ',' + b + ',' + alpha + ')';
	}

	function recompute() {
		recomputeBtn.disabled = true;
		recomputeBtn.textContent = T.computing;
		setStatus( '' );

		var fd = new FormData();
		fd.append( 'action', 'ecomai_estimate_cost' );
		fd.append( 'nonce', ceNonce );
		fd.append( 'conversations_per_day', convInput.value || '50' );
		fd.append( 'messages_per_conv', msgsInput.value || '5' );
		fd.append( 'avg_output_tokens', outputInput.value || '200' );

		fetch( ceAjaxUrl, { method: 'POST', body: fd } )
			.then( function( r ) { return r.json(); } )
			.then( function( res ) {
				recomputeBtn.disabled = false;
				recomputeBtn.textContent = T.recompute;

				if ( ! res.success || ! res.data ) {
					setStatus( ( res.data && res.data.message ) || T.computeFailed, true );
					return;
				}
				var d = res.data;

				// Active setup summary — branded with the active provider's color
				// (4px left stripe + soft tinted background derived from the same hex).
				var activeRow      = d.active_pricing;
				var activeCost     = d.active_cost;
				var activeColor    = d.active_provider_color || '#6366f1';
				var activeLabel    = d.active_provider_label || d.active_provider;
				var activeBgTint   = hexToRgba( activeColor, 0.06 );
				var activeBorder   = hexToRgba( activeColor, 0.2 );
				var approxNote = '';
				if ( activeRow.is_approximate ) {
					approxNote = '<p style="margin: 8px 0 0 0; font-size: 12px; color: #b45309;">' +
						escapeHtml( T.approxPricing.replace( '%1$s', d.active_model ).replace( '%2$s', activeRow.matched_model ) ) +
						'</p>';
				}
				summaryEl.style.cssText =
					'padding: 14px 16px;' +
					'background: ' + activeBgTint + ';' +
					'border: 1px solid ' + activeBorder + ';' +
					'border-left: 4px solid ' + activeColor + ';' +
					'border-radius: 8px;' +
					'margin-bottom: 16px;';
				summaryEl.innerHTML =
					'<div style="font-size: 14px; font-weight: 600; margin-bottom: 8px; color: var(--ecomai-gray-900, #111827); display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">' +
						'<span style="display:inline-block; width:10px; height:10px; border-radius:50%; background:' + escapeHtml( activeColor ) + '; flex-shrink: 0;"></span>' +
						escapeHtml( T.activeSetup ) + ' · ' +
						'<strong style="color: ' + escapeHtml( activeColor ) + ';">' + escapeHtml( activeLabel ) + '</strong>' +
						' · <code style="background: rgba(0,0,0,0.04); padding: 2px 6px; border-radius: 4px; font-size: 12px;">' + escapeHtml( d.active_model ) + '</code>' +
					'</div>' +
					'<div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 12px; font-size: 13px;">' +
						'<div><strong>' + escapeHtml( T.promptSize ) + '</strong><br>' + d.prompt_chars.toLocaleString() + ' chars / ~' + d.prompt_tokens.toLocaleString() + ' tokens</div>' +
						'<div><strong>' + escapeHtml( T.firstMsg ) + '</strong><br>' + formatCurrency( activeCost.first_message_cost ) + '</div>' +
						'<div><strong>' + escapeHtml( T.subsequentMsg ) + '</strong><br>' + formatCurrency( activeCost.subsequent_message_cost ) + '</div>' +
						'<div><strong>' + escapeHtml( T.perConversation ) + '</strong><br>' + formatCurrency( activeCost.per_conversation_cost ) + '</div>' +
						'<div><strong>' + escapeHtml( T.perMonth ) + '</strong><br><span style="font-size: 18px; font-weight: 700; color: ' + escapeHtml( activeColor ) + ';">' + formatCurrency( activeCost.per_month_cost ) + '</span></div>' +
					'</div>' +
					approxNote;
				summaryEl.style.display = '';

				// Comparison table — find the cheapest CURRENT (non-deprecated,
				// non-removed, non-active) model for the "savings" hint and the
				// "Cheapest" badge. The server sorts current
				// models first, then deprecated/removed below them — so we walk
				// the array and pick the first row that's both not-active and
				// not-outdated.
				var cheapest      = null;
				var cheapestIndex = -1;
				for ( var i = 0; i < d.comparison.length; i++ ) {
					var row = d.comparison[ i ];
					if ( ! row.is_deprecated && ! row.is_removed ) {
						// The cheapest current model. When it is the one in use, nothing cheaper
						// exists and no other row gets the badge.
						if ( ! row.is_active ) {
							cheapest      = row;
							cheapestIndex = i;
						}
						break;
					}
				}
				var activeMonthly = activeCost.per_month_cost;

				tbody.innerHTML = d.comparison.map( function( m, idx ) {
					var isActive     = m.is_active;
					var isCheapest   = ( idx === cheapestIndex );
					var isDeprecated = !! m.is_deprecated;
					var isRemoved    = !! m.is_removed;
					var isOutdated   = isDeprecated || isRemoved;
					var brandColor   = m.provider_color || '#6366f1';
					var brandLabel   = m.provider_label || m.provider;

					// Row bg precedence:
					//   - Outdated (deprecated/removed): soft gray tint, full row dimmed via opacity
					//   - Active: indigo tint
					//   - Cheapest: green tint
					//   - None: bare row
					// Brand color is a 4px left border so it's always visible
					// regardless of the row tint. Outdated rows use a paler
					// version of the brand color so they read as visibly
					// secondary without losing the provider identity.
					var rowBg = isOutdated ? 'background: rgba(107,114,128,0.06);' :
						( isActive ? 'background: rgba(99,102,241,0.08);' :
							( isCheapest ? 'background: rgba(16,185,129,0.06);' : '' ) );
					var rowOpacity = isOutdated ? ' opacity: 0.7;' : '';

					var badges = '';
					if ( isActive ) {
						badges += '<span style="display:inline-block; padding: 2px 8px; background: var(--ecomai-primary, #6366f1); color: #fff; border-radius: 999px; font-size: 10px; font-weight: 600; margin-left: 6px;">' + escapeHtml( T.currentBadge ) + '</span>';
					}
					if ( isCheapest && ! isActive ) {
						badges += '<span style="display:inline-block; padding: 2px 8px; background: #10b981; color: #fff; border-radius: 999px; font-size: 10px; font-weight: 600; margin-left: 6px;">' + escapeHtml( T.cheapestBadge ) + '</span>';
					}
					if ( isDeprecated ) {
						badges += '<span title="' + escapeHtml( T.deprecatedTooltip ) + '" style="display:inline-block; padding: 2px 8px; background: #6b7280; color: #fff; border-radius: 999px; font-size: 10px; font-weight: 600; margin-left: 6px;">⚠ ' + escapeHtml( T.deprecatedBadge ) + '</span>';
					}
					if ( isRemoved ) {
						badges += '<span title="' + escapeHtml( T.removedTooltip ) + '" style="display:inline-block; padding: 2px 8px; background: #4b5563; color: #fff; border-radius: 999px; font-size: 10px; font-weight: 600; margin-left: 6px;">✕ ' + escapeHtml( T.removedBadge ) + '</span>';
					}

					// Provider cell: colored dot + label + model code.
					// Outdated rows: model name gets line-through to reinforce
					// "do not use this" without obscuring the actual model ID.
					var modelStyle = isOutdated ?
						'font-size: 12px; background: rgba(0,0,0,0.04); padding: 1px 6px; border-radius: 4px; text-decoration: line-through; text-decoration-color: rgba(0,0,0,0.45);' :
						'font-size: 12px; background: rgba(0,0,0,0.04); padding: 1px 6px; border-radius: 4px;';
					var providerCell =
						'<span style="display:inline-flex; align-items:center; gap: 8px;">' +
							'<span style="display:inline-block; width:10px; height:10px; border-radius:50%; background:' + escapeHtml( brandColor ) + '; flex-shrink: 0;" aria-hidden="true"></span>' +
							'<strong style="color:' + escapeHtml( brandColor ) + '; font-weight: 600;">' + escapeHtml( brandLabel ) + '</strong>' +
							'<span style="color: var(--ecomai-gray-400, #9ca3af);">·</span>' +
							'<code style="' + modelStyle + '">' + escapeHtml( m.model ) + '</code>' +
						'</span>';

					return '<tr style="border-bottom: 1px solid var(--ecomai-gray-100, #f3f4f6); border-left: 4px solid ' + escapeHtml( brandColor ) + ';' + rowBg + rowOpacity + '">' +
						'<td style="padding: 10px 14px;">' + providerCell + badges + '</td>' +
						'<td style="padding: 10px 14px; text-align: right; font-variant-numeric: tabular-nums;">' + formatCurrency( m.first_message_cost ) + '</td>' +
						'<td style="padding: 10px 14px; text-align: right; font-variant-numeric: tabular-nums;">' + formatCurrency( m.subsequent_message_cost ) + '</td>' +
						'<td style="padding: 10px 14px; text-align: right; font-variant-numeric: tabular-nums;">' + formatCurrency( m.per_conversation_cost ) + '</td>' +
						'<td style="padding: 10px 14px; text-align: right; font-variant-numeric: tabular-nums; font-weight: ' + ( isActive || isCheapest ? '700' : '500' ) + ';">' + formatCurrency( m.per_month_cost ) + '</td>' +
						'</tr>';
				}).join( '' );

				// Savings hint: unique ID, removed before it is inserted again. Its
				// left stripe takes the colour of the cheapest provider.
				var existingHint = document.getElementById( 'ecomai-ce-savings-hint' );
				if ( existingHint ) existingHint.remove();
				if ( cheapest && cheapest.per_month_cost < activeMonthly ) {
					var savings        = activeMonthly - cheapest.per_month_cost;
					var cheapestColor  = cheapest.provider_color || '#10b981';
					var cheapestLabel  = cheapest.provider_label || cheapest.provider;
					var savingsHint = '<div id="ecomai-ce-savings-hint" style="padding: 10px 14px; background: ' + hexToRgba( cheapestColor, 0.08 ) + '; border-left: 3px solid ' + escapeHtml( cheapestColor ) + '; border-radius: 4px; margin-bottom: 12px; font-size: 13px;">' +
						'💡 ' + escapeHtml( T.savings.replace( '%s', formatCurrency( savings ) ) ) + ' (' +
							'<span style="display:inline-block; width:8px; height:8px; border-radius:50%; background:' + escapeHtml( cheapestColor ) + '; vertical-align: middle; margin-right: 4px;"></span>' +
							'<strong style="color:' + escapeHtml( cheapestColor ) + ';">' + escapeHtml( cheapestLabel ) + '</strong> · ' +
							'<code>' + escapeHtml( cheapest.model ) + '</code>' +
						')' +
					'</div>';
					comparisonWrap.querySelector( 'h3' ).insertAdjacentHTML( 'afterend', savingsHint );
				}

				comparisonWrap.style.display = '';
				setStatus( '' );
			})
			.catch( function() {
				recomputeBtn.disabled = false;
				recomputeBtn.textContent = T.recompute;
				setStatus( T.networkError, true );
			});
	}

	recomputeBtn.addEventListener( 'click', recompute );

	// Live recompute on input change (debounced).
	var liveTimer = null;
	function scheduleRecompute() {
		if ( liveTimer ) clearTimeout( liveTimer );
		liveTimer = setTimeout( recompute, 500 );
	}
	convInput.addEventListener( 'input', scheduleRecompute );
	msgsInput.addEventListener( 'input', scheduleRecompute );
	outputInput.addEventListener( 'input', scheduleRecompute );

	// Auto-run once when card is first expanded.
	var card = document.getElementById( 'ecomai-cost-estimator-card' );
	var hasRun = false;
	function maybeAutoRun() {
		if ( hasRun ) return;
		if ( card.classList.contains( 'ecomai-collapsed' ) ) return;
		hasRun = true;
		recompute();
	}
	if ( card ) {
		card.addEventListener( 'click', function() {
			setTimeout( maybeAutoRun, 50 );
		});
		maybeAutoRun();
	}
})();
<?php ECOMAI_Assets::print_captured_script( 'ecomai-settings-api-script-1' ); ?>

<?php ECOMAI_Assets::capture(); ?>
(function() {
	'use strict';

	const AJAX_URL = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
	const NONCE    = '<?php echo esc_js( wp_create_nonce( 'ecomai_admin_nonce' ) ); ?>';

	// Provider metadata (icons/colors/labels) keyed by slug — used to rebuild the Health card in JS.
	const PROVIDERS_META = <?php
		$js_meta = array();
		foreach ( $providers as $slug => $p ) {
			$js_meta[ $slug ] = array(
				'label' => $p['label'],
				'color' => $p['color'],
				'icon'  => $p['icon'],
			);
		}
		echo wp_json_encode( $js_meta );
	?>;

	const LABELS = {
		primary:         '<?php echo esc_js( __( 'AI Provider', 'neoadaptive-ai-support' ) ); ?>',
		notTested:       '<?php echo esc_js( __( 'Not tested', 'neoadaptive-ai-support' ) ); ?>',
		noKey:           '<?php echo esc_js( __( 'No API key', 'neoadaptive-ai-support' ) ); ?>',
		noKeySub:        '<?php echo esc_js( __( 'Save your API key to enable this provider', 'neoadaptive-ai-support' ) ); ?>',
		fromConnectors:  '<?php echo esc_js( __( 'Key from WordPress Settings > Connectors', 'neoadaptive-ai-support' ) ); ?>',
		connOk:          '<?php echo esc_js( __( 'Connection OK', 'neoadaptive-ai-support' ) ); ?>',
		tested:          '<?php echo esc_js( __( 'Tested', 'neoadaptive-ai-support' ) ); ?>',
		lastTestFailed:  '<?php echo esc_js( __( 'Last test failed', 'neoadaptive-ai-support' ) ); ?>',
		unknownErr:      '<?php echo esc_js( __( 'Unknown error', 'neoadaptive-ai-support' ) ); ?>',
		keySavedNoTest:  '<?php echo esc_js( __( 'Key saved — not tested', 'neoadaptive-ai-support' ) ); ?>',
		clickToTest:     '<?php echo esc_js( __( 'Click "Test Connection" to verify.', 'neoadaptive-ai-support' ) ); ?>',
		balance:         '<?php echo esc_js( __( 'Balance', 'neoadaptive-ai-support' ) ); ?>',
		granted:         '<?php echo esc_js( __( 'Granted', 'neoadaptive-ai-support' ) ); ?>',
		toppedUp:        '<?php echo esc_js( __( 'Topped up', 'neoadaptive-ai-support' ) ); ?>',
		checkingBalance: '<?php echo esc_js( __( 'Checking balance…', 'neoadaptive-ai-support' ) ); ?>',
		balanceUnsupported: '<?php echo esc_js( __( 'Balance lookup not supported for this provider.', 'neoadaptive-ai-support' ) ); ?>',
		refreshBalance:  '<?php echo esc_js( __( 'Refresh balance', 'neoadaptive-ai-support' ) ); ?>',
		modelLabel:      '<?php echo esc_js( __( 'Model:', 'neoadaptive-ai-support' ) ); ?>',
		modelTooltip:    '<?php echo esc_js( __( 'Active model — change in Provider Configuration below', 'neoadaptive-ai-support' ) ); ?>',
	};

	// Providers with balance lookup supported.
	// Gemini is included although Google doesn't expose billing via API key:
	// we validate the key and link to Cloud Console billing.
	const BALANCE_PROVIDERS = <?php echo wp_json_encode( ECOMAI_API_Handler::balance_providers() ); ?>;

	// Format a number as a currency string. Uses the browser locale; falls back to a plain number.
	function fmtMoney( amount, currency ) {
		const n = parseFloat( amount );
		if ( isNaN( n ) ) return '—';
		const cur = ( currency || 'USD' ).toUpperCase();
		try {
			return new Intl.NumberFormat( undefined, { style: 'currency', currency: cur, maximumFractionDigits: 2 } ).format( n );
		} catch ( e ) {
			return n.toFixed( 2 ) + ' ' + cur;
		}
	}

	// ── Temperature presets ──
	const tempInput   = document.getElementById( 'ecomai-temperature' );
	const tempDisplay = document.getElementById( 'temp-value' );
	const presetBtns  = document.querySelectorAll( '.ecomai-temp-preset' );

	function syncPresetActive() {
		if ( ! tempInput ) return;
		const v = parseFloat( tempInput.value );
		presetBtns.forEach( btn => {
			const pv = parseFloat( btn.dataset.value );
			btn.classList.toggle( 'ecomai-temp-preset--active', Math.abs( pv - v ) < 0.05 );
		} );
	}

	presetBtns.forEach( btn => {
		btn.addEventListener( 'click', e => {
			e.preventDefault();
			if ( ! tempInput ) return;
			tempInput.value = btn.dataset.value;
			if ( tempDisplay ) tempDisplay.textContent = btn.dataset.value;
			tempInput.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			syncPresetActive();
		} );
	} );

	if ( tempInput ) {
		tempInput.addEventListener( 'input', syncPresetActive );
		syncPresetActive();
	}

	// Escape HTML safely.
	function escHtml( s ) {
		return String( s == null ? '' : s )
			.replace( /&/g, '&amp;' ).replace( /</g, '&lt;' ).replace( />/g, '&gt;' ).replace( /"/g, '&quot;' );
	}

	// Escape HTML first, then auto-linkify http(s) URLs in the result. Used for
	// balance diagnostic messages that carry a "go check the console" pointer
	// (e.g. Gemini). The URL is still escaped before being placed into the href.
	function linkifyMessage( s ) {
		const escaped = escHtml( s );
		return escaped.replace( /(https?:\/\/[^\s<]+[^\s<.,;:!?)\]'"])/g, function( url ) {
			return '<a href="' + url + '" target="_blank" rel="noopener noreferrer">' + url + '</a>';
		} );
	}

	// Render balance block HTML from a balance object returned by the server / AJAX.
	function renderBalanceHTML( slug, balance ) {
		const refreshIcon = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"></polyline><path d="M3.51 15a9 9 0 1 0 .49-3.51"></path></svg>';
		const refreshBtn = '<button type="button" class="ecomai-health-balance-refresh" data-balance-refresh="' + escHtml( slug ) + '" title="' + escHtml( LABELS.refreshBalance ) + '" aria-label="' + escHtml( LABELS.refreshBalance ) + '">' + refreshIcon + '</button>';

		if ( ! balance ) {
			return '<div class="ecomai-health-balance-loading">' + escHtml( LABELS.checkingBalance ) + '</div>';
		}
		// Server-side error payload: { error, code }
		if ( balance.error ) {
			if ( balance.code === 'unsupported' ) {
				// If the backend returned a specific pointer (e.g. "check the Cloud Console"),
				// render that with any URL auto-linkified. Falls back to the generic label.
				const specific = balance.error && balance.error.length > LABELS.balanceUnsupported.length
					? balance.error
					: '';
				if ( specific ) {
					return '<div class="ecomai-health-balance-unsupported">' + linkifyMessage( specific ) + '</div>';
				}
				return '<div class="ecomai-health-balance-unsupported">' + escHtml( LABELS.balanceUnsupported ) + '</div>';
			}
			return '<div class="ecomai-health-balance-error">⚠ ' + linkifyMessage( balance.error ) + ' ' + refreshBtn + '</div>';
		}
		// Successful balance payload.
		const total = fmtMoney( balance.total_balance, balance.currency );
		let html = '<div class="ecomai-health-balance-main">' +
			'<span class="ecomai-health-balance-main-label">' + escHtml( LABELS.balance ) + '</span>' +
			'<span class="ecomai-health-balance-main-value">' + escHtml( total ) + ' ' + refreshBtn + '</span>' +
			'</div>';
		// Breakdown (granted vs topped-up) when at least one is non-zero.
		const granted  = parseFloat( balance.granted_balance ) || 0;
		const toppedUp = parseFloat( balance.topped_up_balance ) || 0;
		if ( granted > 0 || toppedUp > 0 ) {
			html += '<div class="ecomai-health-balance-breakdown">' +
				'<div class="ecomai-health-balance-row"><span>' + escHtml( LABELS.granted ) + '</span><b>' + escHtml( fmtMoney( granted, balance.currency ) ) + '</b></div>' +
				'<div class="ecomai-health-balance-row"><span>' + escHtml( LABELS.toppedUp ) + '</span><b>' + escHtml( fmtMoney( toppedUp, balance.currency ) ) + '</b></div>' +
				'</div>';
		}
		return html;
	}

	// ── Build a single health slot HTML ──
	function buildSlot( labelText, info ) {
		const slug = info && info.provider ? info.provider : '';
		if ( ! slug ) {
			return '';
		}
		const meta = PROVIDERS_META[ slug ] || { label: slug, color: '#6366f1', icon: '' };
		const test = info.last_test;
		let dotClass = 'ecomai-health-dot--unknown', txt = LABELS.notTested, sub = '';
		if ( ! info.has_key ) {
			dotClass = 'ecomai-health-dot--bad'; txt = LABELS.noKey; sub = LABELS.noKeySub;
		} else if ( test && test.success ) {
			dotClass = 'ecomai-health-dot--good'; txt = LABELS.connOk;
			const elapsed = test.elapsed_ms ? '(' + parseInt( test.elapsed_ms, 10 ) + 'ms)' : '';
			const when    = test.relative || '';
			sub = ( LABELS.tested + ' ' + when + ' ' + elapsed ).trim();
		} else if ( test && test.success === false ) {
			dotClass = 'ecomai-health-dot--bad'; txt = LABELS.lastTestFailed;
			sub = test.message || LABELS.unknownErr;
		} else {
			dotClass = 'ecomai-health-dot--warn'; txt = LABELS.keySavedNoTest; sub = LABELS.clickToTest;
		}

		let balanceHtml = '';
		if ( BALANCE_PROVIDERS.indexOf( slug ) !== -1 && info.has_key ) {
			balanceHtml = '<div class="ecomai-health-balance" data-balance-slot="' + escHtml( slug ) + '">' + renderBalanceHTML( slug, info.balance ) + '</div>';
		}

		// Model name line, from info.model. Hidden when empty.
		let modelHtml = '';
		if ( info.model ) {
			modelHtml = '<div class="ecomai-health-model" data-model-slot="' + escHtml( slug ) + '" title="' + escHtml( LABELS.modelTooltip ) + '">' +
				'<span class="ecomai-health-model-label">' + escHtml( LABELS.modelLabel ) + '</span>' +
				'<code class="ecomai-health-model-name">' + escHtml( info.model ) + '</code>' +
				'</div>';
		}

		return '<div class="ecomai-health-slot" data-provider-slot="' + escHtml( slug ) + '">' +
			'<div class="ecomai-health-slot-label">' + escHtml( labelText ) + '</div>' +
			'<div class="ecomai-health-slot-body">' +
			'<div class="ecomai-health-slot-provider">' +
			'<span class="ecomai-health-icon" style="color:' + escHtml( meta.color ) + ';">' + meta.icon + '</span>' +
			'<strong>' + escHtml( meta.label ) + '</strong>' +
			'</div>' +
			modelHtml +
			'<div class="ecomai-health-status">' +
			'<span class="ecomai-health-dot ' + dotClass + '"></span>' +
			'<span class="ecomai-health-status-txt">' + escHtml( txt ) + '</span>' +
			'</div>' +
			'<div class="ecomai-health-sub" title="' + escHtml( sub ) + '">' + escHtml( sub ) + '</div>' +
			( info.key_source === 'connectors' ? '<div class="ecomai-health-hint">' + escHtml( LABELS.fromConnectors ) + '</div>' : '' ) +
			balanceHtml +
			'</div></div>';
	}

	// Updates an existing balance block without re-rendering the whole slot.
	function updateBalanceBlock( slug, balance ) {
		const container = document.querySelector( '[data-balance-slot="' + slug + '"]' );
		if ( container ) container.innerHTML = renderBalanceHTML( slug, balance );
	}

	// Fetch a single provider's balance and update its block.
	async function fetchBalance( slug, force ) {
		const container = document.querySelector( '[data-balance-slot="' + slug + '"]' );
		if ( container ) {
			container.innerHTML = '<div class="ecomai-health-balance-loading">' + escHtml( LABELS.checkingBalance ) + '</div>';
		}
		try {
			const fd = new FormData();
			fd.append( 'action', 'ecomai_get_api_balance' );
			fd.append( 'nonce', NONCE );
			fd.append( 'provider', slug );
			if ( force ) fd.append( 'force', '1' );
			const res = await fetch( AJAX_URL, { method: 'POST', body: fd, credentials: 'same-origin' } );
			const json = await res.json();
			if ( json.success ) {
				updateBalanceBlock( slug, json.data );
			} else {
				updateBalanceBlock( slug, { error: ( json.data && json.data.message ) || 'Unknown error', code: json.data && json.data.code } );
			}
		} catch ( e ) {
			updateBalanceBlock( slug, { error: e.message || 'Network error' } );
		}
	}

	// Delegate click on balance refresh buttons.
	document.addEventListener( 'click', function( e ) {
		const btn = e.target.closest( '[data-balance-refresh]' );
		if ( ! btn ) return;
		e.preventDefault();
		const slug = btn.getAttribute( 'data-balance-refresh' );
		if ( ! slug ) return;
		btn.classList.add( 'is-loading' );
		fetchBalance( slug, true ).finally( () => btn.classList.remove( 'is-loading' ) );
	} );

	// ── Refresh API Health card: usage + provider slots (status dots) ──
	async function refreshHealth() {
		try {
			const fd = new FormData();
			fd.append( 'action', 'ecomai_get_api_health' );
			fd.append( 'nonce', NONCE );
			const res = await fetch( AJAX_URL, { method: 'POST', body: fd, credentials: 'same-origin' } );
			const json = await res.json();
			if ( ! json.success ) return;

			// Update usage numbers.
			const u = json.data.usage || {};
			const set = ( id, v ) => { const el = document.getElementById( id ); if ( el ) el.textContent = v; };
			set( 'ecomai-usage-msgs-24h', u.messages_24h );
			set( 'ecomai-usage-msgs-7d', u.messages_7d );
			set( 'ecomai-usage-msgs-30d', u.messages_30d );
			set( 'ecomai-usage-sess-24h', u.sessions_24h );

			// Rebuild the provider slots (so status dots reflect current provider).
			const grid = document.querySelector( '.ecomai-api-health-card .ecomai-health-grid' );
			if ( grid ) {
				const usageSlot = grid.querySelector( '.ecomai-health-slot--usage' );
				let slotsHtml = buildSlot( LABELS.primary, json.data.primary );
				( Array.isArray( json.data.extra ) ? json.data.extra : [] ).forEach( ( info ) => {
					slotsHtml += buildSlot( info && info.label ? info.label : '', info );
				} );
				// Rebuild: keep the usage slot (it has live-updated spans) at the end.
				grid.innerHTML = slotsHtml;
				if ( usageSlot ) {
					grid.appendChild( usageSlot );
				}
			}
		} catch ( e ) {
			console.error( 'Health refresh failed:', e );
		}
	}

	const refreshBtn = document.getElementById( 'ecomai-refresh-api-health' );
	if ( refreshBtn ) refreshBtn.addEventListener( 'click', refreshHealth );

	// Auto-refresh the Health card when settings are saved (esp. after provider change).
	document.addEventListener( 'ecomai:settings-saved', e => {
		if ( ! e.detail || e.detail.section === 'api' ) {
			// Small delay lets the server-side option commit fully.
			setTimeout( refreshHealth, 250 );
		}
	} );

	// Auto-fetch balance(s) on initial page load for every supported provider that
	// has a saved key (server rendered a "Checking balance…" placeholder for those).
	function autoLoadInitialBalances() {
		const slots = document.querySelectorAll( '[data-balance-slot]' );
		slots.forEach( slot => {
			const slug = slot.getAttribute( 'data-balance-slot' );
			if ( slug ) fetchBalance( slug, false );
		} );
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', autoLoadInitialBalances );
	} else {
		autoLoadInitialBalances();
	}
})();
<?php ECOMAI_Assets::print_captured_script( 'ecomai-settings-api-script-2' ); ?>
