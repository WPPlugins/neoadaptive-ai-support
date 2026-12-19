<?php
/**
 * Behavior Settings View.
 *
 * Single-pane card layout.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
  * Renders the standard auto-save toggle for a boolean Behavior setting.
 *
 * Each invocation produces:
 *   - hidden checkbox (inputs the form's serialized save still picks up)
 *   - 44×24 slider + circle (the existing .ecomai-toggle CSS handles green
 *     checked state, .ecomai-auto-toggle class is added defensively)
 *   - 🟢 Active / 🔴 Inactive label that flips on every toggle change
 *
 * The corresponding inline JS at the bottom of this file calls
 * `window.ecomaiToggleAutoSave( $id, $option_key )` for each toggle so
 * change events POST to ecomai_save_settings + show the green Saved! toast.
 *
 * @param string $option_key      WordPress option key (e.g. 'ecomai_wc_sync_enabled').
 * @param mixed  $default         Default value if option not set (0 or 1).
 * @return void Outputs HTML directly.
 */
if ( ! function_exists( 'ecomai_render_behavior_toggle' ) ) {
	function ecomai_render_behavior_toggle( $option_key, $default = 0 ) {
		$val = (int) get_option( $option_key, $default );
		// Stable ID convention: strip 'ecomai_' prefix → prefix with 'ecomai-bh-'.
		$id  = 'ecomai-bh-' . str_replace( '_', '-', preg_replace( '/^ecomai_/', '', $option_key ) );
		?>
		<div class="ecomai-toggle-control">
			<label class="ecomai-toggle">
				<input type="checkbox" id="<?php echo esc_attr( $id ); ?>" class="ecomai-auto-toggle" name="settings[<?php echo esc_attr( $option_key ); ?>]" value="1" <?php checked( $val, 1 ); ?> data-ecomai-bh-key="<?php echo esc_attr( $option_key ); ?>">
				<span class="ecomai-toggle-slider"></span>
			</label>
			<span class="<?php echo esc_attr( $id ); ?>-status-text ecomai-toggle-status-text">
				<?php if ( $val ) : ?>
					<span style="color:#10b981;font-size:16px;">🟢</span><span style="color:#10b981;"><?php esc_html_e( 'On', 'neoadaptive-ai-support' ); ?></span>
				<?php else : ?>
					<span style="color:#ef4444;font-size:16px;">🔴</span><span style="color:#ef4444;"><?php esc_html_e( 'Off', 'neoadaptive-ai-support' ); ?></span>
				<?php endif; ?>
			</span>
		</div>
		<?php
	}
}

$bot_name      = get_option( 'ecomai_bot_name', 'Aria' );
$bot_role      = ECOMAI_Core::customer_text( 'ecomai_bot_role' ); // The default in the admin's language; saved back as the default.
$personality   = get_option( 'ecomai_personality_tone', 'friendly' );
$welcome_msg   = ECOMAI_Core::customer_text( 'ecomai_welcome_message' );
// The default starters in the admin's language; saved back as the defaults when left unchanged.
$starters      = ECOMAI_Core::customer_starters();
// Fix French apostrophe formatting: remove escaped apostrophes.
$starters = array_map( function( $starter ) {
	$clean = preg_replace( '/\\\\+([\'"])/', '$1', $starter );
	return null === $clean ? $starter : $clean;
}, $starters );
$max_turns     = get_option( 'ecomai_max_turns', 50 );
$rate_limit    = get_option( 'ecomai_rate_limit', 20 );
$language      = get_option( 'ecomai_response_language', 'auto' );
$escalation_enabled   = (int) get_option( 'ecomai_escalation_enabled', 1 ); // Master switch.
$escalation_email     = get_option( 'ecomai_escalation_email', get_option( 'admin_email' ) );
$escalation_keywords  = json_decode( get_option( 'ecomai_escalation_keywords', '[]' ), true ) ?: array();
$inactivity_days      = get_option( 'ecomai_inactivity_days', 7 );
$product_category     = get_option( 'ecomai_product_category', '' );

// Get WooCommerce product categories for the dropdown.
$wc_categories = array();
if ( taxonomy_exists( 'product_cat' ) ) {
	$terms = get_terms( array(
		'taxonomy'   => 'product_cat',
		'hide_empty' => false,
		'number'     => 100,
	) );
	if ( ! is_wp_error( $terms ) ) {
		foreach ( $terms as $term ) {
			$wc_categories[ $term->slug ] = $term->name;
		}
	}
}

$languages = array(
	'auto' => __( 'Auto-detect (match user)', 'neoadaptive-ai-support' ),
	'en'   => 'English',
	'es'   => 'Spanish / Español',
	'fr'   => 'French / Français',
	'de'   => 'German / Deutsch',
	'it'   => 'Italian / Italiano',
	'pt'   => 'Portuguese / Português',
	'nl'   => 'Dutch / Nederlands',
	'sv'   => 'Swedish / Svenska',
	'no'   => 'Norwegian / Norsk',
	'da'   => 'Danish / Dansk',
	'pl'   => 'Polish / Polski',
	'ru'   => 'Russian / Русский',
	'ar'   => 'Arabic / العربية',
	'zh'   => 'Chinese / 中文',
	'ja'   => 'Japanese / 日本語',
	'ko'   => 'Korean / 한국어',
);
?>

<?php ECOMAI_Assets::print_style_file( 'ecomai-settings-style-next', 'admin/assets/views/settings-next.css' ); ?>
<div class="ecomai-stn ecomai-stn-settings-behavior" id="ecomai-st">
<div class="ecomai-view-header">
	<div>
		<h1><?php esc_html_e( 'Behavior', 'neoadaptive-ai-support' ); ?></h1>
		<p class="ecomai-subtitle"><?php esc_html_e( 'Customise how the chatbot speaks and acts.', 'neoadaptive-ai-support' ); ?></p>
	</div>
	<button class="ecomai-btn ecomai-btn-primary ecomai-save-btn" id="ecomai-save-behavior-settings" data-form="ecomai-behavior-settings-form"><?php esc_html_e( 'Save Settings', 'neoadaptive-ai-support' ); ?></button>
</div>

<form id="ecomai-behavior-settings-form" data-section="behavior">

	<!-- Bot Identity -->
	<?php
	/* Bot Identity card: a 3-column row (Bot Name | Bot Role | Personality Tone),
	   then the Welcome Message on its own full-width row. */
	?>
	<div class="ecomai-card ecomai-mb-24">
		<div class="ecomai-card-header"><h2><?php esc_html_e( 'Bot Identity', 'neoadaptive-ai-support' ); ?></h2></div>
		<div class="ecomai-card-body">
			<div class="ecomai-form-grid ecomai-bot-identity-grid" style="display:grid;grid-template-columns:1fr 1fr 1fr;gap:16px;">
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Bot Name', 'neoadaptive-ai-support' ); ?></label>
					<input type="text" name="settings[ecomai_bot_name]" value="<?php echo esc_attr( $bot_name ); ?>" class="ecomai-input">
					<p class="ecomai-help"><?php esc_html_e( 'The name displayed in the chat header and used in system prompts.', 'neoadaptive-ai-support' ); ?></p>
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Bot Role / Title', 'neoadaptive-ai-support' ); ?></label>
					<input type="text" name="settings[ecomai_bot_role]" value="<?php echo esc_attr( $bot_role ); ?>" class="ecomai-input">
					<p class="ecomai-help"><?php esc_html_e( 'Displayed below the bot name in the chat header.', 'neoadaptive-ai-support' ); ?></p>
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Personality / Tone', 'neoadaptive-ai-support' ); ?></label>
					<select name="settings[ecomai_personality_tone]" class="ecomai-select">
						<option value="friendly" <?php selected( $personality, 'friendly' ); ?>><?php esc_html_e( 'Friendly', 'neoadaptive-ai-support' ); ?></option>
						<option value="professional" <?php selected( $personality, 'professional' ); ?>><?php esc_html_e( 'Professional', 'neoadaptive-ai-support' ); ?></option>
						<option value="casual" <?php selected( $personality, 'casual' ); ?>><?php esc_html_e( 'Casual', 'neoadaptive-ai-support' ); ?></option>
						<option value="enthusiastic" <?php selected( $personality, 'enthusiastic' ); ?>><?php esc_html_e( 'Enthusiastic', 'neoadaptive-ai-support' ); ?></option>
						<option value="concise" <?php selected( $personality, 'concise' ); ?>><?php esc_html_e( 'Concise', 'neoadaptive-ai-support' ); ?></option>
					</select>
					<p class="ecomai-help"><?php esc_html_e( 'Controls the overall communication style the AI uses.', 'neoadaptive-ai-support' ); ?></p>
				</div>
			</div>
			<div class="ecomai-form-row ecomai-mt-16">
				<label class="ecomai-label"><?php esc_html_e( 'Welcome Message', 'neoadaptive-ai-support' ); ?></label>
				<textarea name="settings[ecomai_welcome_message]" rows="3" class="ecomai-input"><?php echo esc_textarea( $welcome_msg ); ?></textarea>
				<p class="ecomai-help"><?php esc_html_e( 'The first message the bot sends when the chat window opens.', 'neoadaptive-ai-support' ); ?></p>
			</div>
		</div>
	</div>
	<?php ECOMAI_Assets::print_style_file( 'ecomai-settings-behavior-style-1', 'admin/assets/views/settings-behavior-1.css' ); ?>

	<!-- Conversation Starters -->
	<div class="ecomai-card ecomai-mb-24">
		<div class="ecomai-card-header"><h2><?php esc_html_e( 'Conversation Starters', 'neoadaptive-ai-support' ); ?></h2></div>
		<div class="ecomai-card-body">
			<p class="ecomai-help" style="margin-bottom:12px;"><?php esc_html_e( 'Up to 6 quick-start buttons shown to the user before they type. Drag handles to reorder.', 'neoadaptive-ai-support' ); ?></p>
			<div id="ecomai-starters-list" class="ecomai-sortable-list">
				<?php foreach ( $starters as $starter ) : ?>
					<div class="ecomai-sortable-item" draggable="true">
						<span class="ecomai-drag-handle" title="<?php esc_attr_e( 'Drag to reorder', 'neoadaptive-ai-support' ); ?>">
							<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
						</span>
						<input type="text" name="conversation_starters[]" value="<?php echo esc_attr( $starter ); ?>" class="ecomai-input ecomai-input-starter">
						<button type="button" class="ecomai-btn ecomai-btn-danger ecomai-btn-xs ecomai-remove-starter" title="<?php esc_attr_e( 'Delete', 'neoadaptive-ai-support' ); ?>"><?php esc_html_e( 'Delete', 'neoadaptive-ai-support' ); ?></button>
					</div>
				<?php endforeach; ?>
			</div>
			<button type="button" id="ecomai-add-starter" class="ecomai-btn ecomai-btn-ghost ecomai-btn-sm">+ <?php esc_html_e( 'Add Starter', 'neoadaptive-ai-support' ); ?></button>
		</div>
	</div>

	<!-- Features -->
	<div class="ecomai-card ecomai-mb-24">
		<div class="ecomai-card-header"><h2><?php esc_html_e( 'Features', 'neoadaptive-ai-support' ); ?></h2></div>
		<div class="ecomai-card-body">
			<div class="ecomai-feature-group">
				<h3 class="ecomai-feature-group-title"><?php esc_html_e( 'Core WooCommerce', 'neoadaptive-ai-support' ); ?></h3>
				<div class="ecomai-toggle-list">
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'WooCommerce Product Sync', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Adds product catalogue context to AI replies.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_wc_sync_enabled', 1 ); ?>
					</div>
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Order Lookup & Self-Service', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Lets customers check orders and shipment details.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_order_agent_enabled', 1 ); ?>
					</div>
					<?php do_action( 'ecomai_behavior_toggle_rows', 'commerce' ); ?>
				</div>
			</div>

			<div class="ecomai-feature-group">
				<h3 class="ecomai-feature-group-title"><?php esc_html_e( 'Customer Experience', 'neoadaptive-ai-support' ); ?></h3>
				<div class="ecomai-toggle-list">
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Notification Sound', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Alerts customers when a reply arrives in the background.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_notification_sound_enabled', 1 ); ?>
					</div>
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Show Sources Under Answers', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Adds links to the pages or documents an answer came from (at most two).', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_show_sources', 1 ); ?>
					</div>
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( '"Ask About This Product" Button', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Adds a button on product pages that opens the chat with a question about that product. With a page builder, place the shortcode [ecomai_ask_product] where you want it.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_ask_product_button', 1 ); ?>
					</div>
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Use Custom Fields (ACF)', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Reads the Advanced Custom Fields of your pages and products (for example sizes, materials, opening hours), so answers can use them. Synced pages pick them up at their next sync.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_custom_fields_in_answers', 1 ); ?>
					</div>
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Use Product Reviews', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Gives the AI each product\'s rating, and a few recent reviews when a visitor asks what customers think (on the product\'s page, or naming the product). Reviewer names are never shared.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_reviews_in_answers', 1 ); ?>
					</div>
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Email Transcript to Customer', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Lets customers email themselves a copy of the chat.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_email_transcript_enabled', 1 ); ?>
					</div>
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Read Receipts', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Shows delivered and read ticks below customer messages.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_read_receipts_enabled', 1 ); ?>
					</div>
					<?php do_action( 'ecomai_behavior_toggle_rows', 'experience' ); ?>
				</div>
			</div>

			<?php do_action( 'ecomai_behavior_toggle_groups' ); ?>

			<div class="ecomai-feature-group">
				<h3 class="ecomai-feature-group-title"><?php esc_html_e( 'Widget Deployment / Safety', 'neoadaptive-ai-support' ); ?></h3>
				<div class="ecomai-toggle-list">
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Auto-Inject on All Pages', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Shows the chat widget across the site automatically.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_inject_globally', 1 ); ?>
					</div>
					<div class="ecomai-toggle-item">
						<div class="ecomai-toggle-info">
							<strong class="ecomai-feature-name"><?php esc_html_e( 'Show on Checkout', 'neoadaptive-ai-support' ); ?></strong>
							<span><?php esc_html_e( 'Keeps chat available during checkout.', 'neoadaptive-ai-support' ); ?></span>
						</div>
						<?php ecomai_render_behavior_toggle( 'ecomai_show_on_checkout', 1 ); ?>
					</div>
				</div>
			</div>

			<div class="ecomai-feature-group">
				<h3 class="ecomai-feature-group-title"><?php esc_html_e( 'Product Scope', 'neoadaptive-ai-support' ); ?></h3>
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Product Category Filter', 'neoadaptive-ai-support' ); ?></label>
					<select name="settings[ecomai_product_category]" class="ecomai-select">
						<option value=""><?php esc_html_e( 'All Categories (include all products)', 'neoadaptive-ai-support' ); ?></option>
						<?php foreach ( $wc_categories as $slug => $name ) : ?>
							<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $product_category, $slug ); ?>>
								<?php echo esc_html( $name ); ?>
							</option>
						<?php endforeach; ?>
					</select>
					<p class="ecomai-help"><?php esc_html_e( 'Limit product display to a specific category. Leave empty to include all products.', 'neoadaptive-ai-support' ); ?></p>
				</div>
			</div>
		</div>
	</div>

	<!-- Limits & Language -->
	<div class="ecomai-card ecomai-mb-24">
		<div class="ecomai-card-header"><h2><?php esc_html_e( 'Limits & Language', 'neoadaptive-ai-support' ); ?></h2></div>
		<div class="ecomai-card-body">
			<div class="ecomai-form-grid">
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Response Language', 'neoadaptive-ai-support' ); ?></label>
					<select name="settings[ecomai_response_language]" class="ecomai-select">
						<?php foreach ( $languages as $code => $label ) : ?>
							<option value="<?php echo esc_attr( $code ); ?>" <?php selected( $language, $code ); ?>><?php echo esc_html( $label ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Max Conversation Turns', 'neoadaptive-ai-support' ); ?></label>
					<input type="number" name="settings[ecomai_max_turns]" value="<?php echo esc_attr( $max_turns ); ?>" min="5" max="200" class="ecomai-input ecomai-input-sm">
					<p class="ecomai-help"><?php esc_html_e( 'Max back-and-forth exchanges before the conversation is escalated or closed.', 'neoadaptive-ai-support' ); ?></p>
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Daily Limit of AI Requests', 'neoadaptive-ai-support' ); ?></label>
					<?php $ecomai_ai_today = ECOMAI_API_Handler::requests_today(); ?>
					<input type="number" name="settings[ecomai_ai_daily_limit]" value="<?php echo esc_attr( (int) get_option( 'ecomai_ai_daily_limit', 5000 ) ); ?>" min="0" max="1000000" step="100" class="ecomai-input ecomai-input-sm">
					<p class="ecomai-help">
						<?php
						/* translators: %s: number of AI requests made today. */
						echo esc_html( sprintf( __( 'Today so far: %s.', 'neoadaptive-ai-support' ), number_format_i18n( $ecomai_ai_today['used'] ) ) ) . ' ';
						esc_html_e( 'A ceiling on what the assistant can spend in one day, whatever happens: every request sent to the AI provider counts. When it is reached, you get an e-mail and customers are offered your team until midnight. Set 0 for no limit.', 'neoadaptive-ai-support' );
						?>
					</p>
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label" for="ecomai-ai-monthly-budget"><?php esc_html_e( 'Monthly AI Budget (US dollars)', 'neoadaptive-ai-support' ); ?></label>
					<input type="number" id="ecomai-ai-monthly-budget" name="settings[ecomai_ai_monthly_budget]" value="<?php echo esc_attr( (string) ECOMAI_API_Handler::monthly_budget() ); ?>" min="0" step="1" class="ecomai-input ecomai-input-sm">
					<p class="ecomai-help">
						<?php
						/* translators: %s: amount in US dollars. */
						echo esc_html( sprintf( __( 'This month so far: about %s.', 'neoadaptive-ai-support' ), ECOMAI_API_Handler::format_usd( ECOMAI_API_Handler::spend_this_month() ) ) ) . ' ';
						esc_html_e( 'Estimated from your AI provider\'s list prices and the tokens each answer used. You get an e-mail at 80%. When the budget is reached, the assistant stops calling the AI until the end of the month and offers customers your team. Set 0 for no budget. Each conversation shows its own cost on the Conversations screen.', 'neoadaptive-ai-support' );
						?>
					</p>
				</div>
				<div class="ecomai-form-row">
					<label class="ecomai-label"><?php esc_html_e( 'Rate Limit (messages/minute)', 'neoadaptive-ai-support' ); ?></label>
					<input type="number" name="settings[ecomai_rate_limit]" value="<?php echo esc_attr( $rate_limit ); ?>" min="1" max="100" class="ecomai-input ecomai-input-sm">
					<p class="ecomai-help"><?php esc_html_e( 'Maximum messages per session per minute. Prevents abuse.', 'neoadaptive-ai-support' ); ?></p>
				</div>
			</div>
		</div>
	</div>

	<!-- Escalation -->
	<!-- The card body is hidden (class `is-master-off`) while the master toggle is off;
	     only the header with the toggle stays visible. -->
	<div class="ecomai-card ecomai-mb-24 ecomai-card--escalation <?php echo $escalation_enabled ? '' : 'is-master-off'; ?>">
		<div class="ecomai-card-header" style="display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;">
			<h2 style="margin:0;"><?php esc_html_e( 'Escalation Settings', 'neoadaptive-ai-support' ); ?></h2>
			<!-- Master toggle of the card. When off, keyword triggers, frustration
			     auto-escalation and max-turns auto-escalation are all suppressed. -->
			<label style="display:flex;align-items:center;gap:10px;cursor:pointer;font-weight:500;flex-shrink:0;">
				<label style="position:relative;display:inline-block;width:44px;height:24px;margin:0;flex-shrink:0;">
					<input type="checkbox" id="ecomai-escalation-enabled" class="ecomai-auto-toggle" name="settings[ecomai_escalation_enabled]" value="1" <?php checked( (bool) $escalation_enabled ); ?> data-ecomai-bh-key="ecomai_escalation_enabled" style="opacity:0;width:0;height:0;">
					<span style="position:absolute;cursor:pointer;top:0;left:0;right:0;bottom:0;background-color:#ccc;transition:0.3s;border-radius:24px;" class="ecomai-toggle-slider"></span>
					<span style="position:absolute;content:'';height:18px;width:18px;left:3px;bottom:3px;background-color:white;transition:0.3s;border-radius:50%;top:50%;transform:translateY(-50%);" class="ecomai-toggle-circle"></span>
				</label>
				<span class="ecomai-escalation-enabled-status-text" style="font-size:12px;font-weight:500;min-width:80px;display:flex;align-items:center;gap:6px;">
					<?php if ( $escalation_enabled ) : ?>
						<span style="color:#10b981;font-size:16px;">🟢</span>
						<span style="color:#10b981;"><?php esc_html_e( 'On', 'neoadaptive-ai-support' ); ?></span>
					<?php else : ?>
						<span style="color:#ef4444;font-size:16px;">🔴</span>
						<span style="color:#ef4444;"><?php esc_html_e( 'Off', 'neoadaptive-ai-support' ); ?></span>
					<?php endif; ?>
				</span>
			</label>
		</div>
		<div class="ecomai-card-body">
			<!-- Inline help explaining the effect of the master toggle. -->
			<p class="ecomai-help ecomai-mb-24" style="border-left:3px solid var(--ecomai-primary,#6366f1);padding:10px 12px;background:rgba(99,102,241,0.04);border-radius:6px;font-size:12px;line-height:1.5;">
				<strong><?php esc_html_e( 'Master switch (top-right):', 'neoadaptive-ai-support' ); ?></strong> <?php esc_html_e( 'When OFF, every escalation pathway is silently suppressed: keyword triggers, frustration auto-escalation and max-turn auto-escalation all become no-ops. The AI continues responding to every message itself. The fields below stay editable but become inert until the master is flipped back on. Existing in-flight escalated conversations are not affected — they finish their handover normally.', 'neoadaptive-ai-support' ); ?>
			</p>
			<div class="ecomai-form-row">
				<label class="ecomai-label"><?php esc_html_e( 'Escalation Email', 'neoadaptive-ai-support' ); ?></label>
				<input type="email" name="settings[ecomai_escalation_email]" value="<?php echo esc_attr( $escalation_email ); ?>" class="ecomai-input">
				<p class="ecomai-help"><?php esc_html_e( 'Escalation alerts are sent to this address.', 'neoadaptive-ai-support' ); ?></p>
			</div>
			<div class="ecomai-form-row">
				<label class="ecomai-label"><?php esc_html_e( 'Trigger Keywords', 'neoadaptive-ai-support' ); ?></label>
				<textarea name="settings[ecomai_escalation_keywords_raw]" id="ecomai-escalation-keywords-display" class="ecomai-input" rows="5" style="min-height:120px;resize:vertical;" placeholder="human&#10;agent&#10;speak to someone"><?php echo esc_textarea( implode( "\n", $escalation_keywords ) ); ?></textarea>
				<p class="ecomai-help"><?php esc_html_e( 'Enter one keyword or phrase per line, or separate them with commas. When a user message contains any of these words or phrases, it triggers escalation.', 'neoadaptive-ai-support' ); ?></p>
			</div>
			<div class="ecomai-form-row">
				<label class="ecomai-label"><?php esc_html_e( 'Auto-Escalate Frustrated Conversations', 'neoadaptive-ai-support' ); ?></label>
				<?php ecomai_render_behavior_toggle( 'ecomai_escalate_on_frustrated', 0 ); ?>
				<p class="ecomai-help"><?php esc_html_e( 'When enabled, conversations with "Frustrated" sentiment are automatically escalated to a human agent.', 'neoadaptive-ai-support' ); ?></p>
			</div>
			<div class="ecomai-form-row">
				<label class="ecomai-label"><?php esc_html_e( 'Keep Answering While a Customer Waits', 'neoadaptive-ai-support' ); ?></label>
				<?php ecomai_render_behavior_toggle( 'ecomai_escalation_keep_helping', 1 ); ?>
				<p class="ecomai-help"><?php esc_html_e( 'After a customer asks for a person and until someone on your team takes the conversation, the assistant goes on answering their questions. When off, they only get a short note that the team has been told and when to expect a reply.', 'neoadaptive-ai-support' ); ?></p>
			</div>
			<?php do_action( 'ecomai_behavior_escalation_channels' ); ?>
			<div class="ecomai-form-row" style="border-top:1px solid var(--ecomai-border);padding-top:16px;margin-top:8px;">
				<label class="ecomai-label"><?php esc_html_e( 'Test Notifications', 'neoadaptive-ai-support' ); ?></label>
				<p class="ecomai-help" style="margin-bottom:10px;"><?php esc_html_e( 'Send a test escalation alert using a fake conversation, so you can verify delivery end-to-end.', 'neoadaptive-ai-support' ); ?></p>
				<button type="button" id="ecomai-send-test-escalation" class="ecomai-btn ecomai-btn-secondary">
					<?php esc_html_e( 'Send Test Escalation Alert', 'neoadaptive-ai-support' ); ?>
				</button>
			</div>
		</div>
	</div>

	<!-- Privacy -->
	<div class="ecomai-card ecomai-mb-24">
		<div class="ecomai-card-header"><h2><?php esc_html_e( 'Privacy & Data', 'neoadaptive-ai-support' ); ?></h2></div>
		<div class="ecomai-card-body">
			<div class="ecomai-toggle-list">
				<div class="ecomai-toggle-item">
					<div class="ecomai-toggle-info">
						<strong><?php esc_html_e( 'Hash IP Addresses', 'neoadaptive-ai-support' ); ?></strong>
						<span><?php esc_html_e( 'Store SHA-256 hash of IP instead of raw IP (GDPR-friendly).', 'neoadaptive-ai-support' ); ?></span>
					</div>
					<?php ecomai_render_behavior_toggle( 'ecomai_gdpr_hash_ip', 1 ); ?>
				</div>
				<div class="ecomai-toggle-item">
					<div class="ecomai-toggle-info">
						<strong><?php esc_html_e( 'Delete All Data on Uninstall', 'neoadaptive-ai-support' ); ?></strong>
						<span><?php esc_html_e( 'Off: deleting the plugin keeps your settings, knowledge base and conversations, so a reinstall finds them again. On: deleting the plugin from the Plugins screen also removes all of them, for good.', 'neoadaptive-ai-support' ); ?></span>
					</div>
					<?php ecomai_render_behavior_toggle( 'ecomai_delete_data_on_uninstall', 0 ); ?>
				</div>
			</div>
			<div class="ecomai-form-row ecomai-mt-16">
				<label class="ecomai-label"><?php esc_html_e( 'Auto-Close Inactive Conversations (days)', 'neoadaptive-ai-support' ); ?></label>
				<input type="number" name="settings[ecomai_inactivity_days]" value="<?php echo esc_attr( $inactivity_days ); ?>" min="1" max="365" class="ecomai-input ecomai-input-sm">
				<p class="ecomai-help"><?php esc_html_e( 'Conversations with no activity for this many days are automatically marked as closed.', 'neoadaptive-ai-support' ); ?></p>
			</div>
			<div class="ecomai-form-row ecomai-mt-16">
				<label class="ecomai-label"><?php esc_html_e( 'Data Retention (days)', 'neoadaptive-ai-support' ); ?></label>
				<input type="number" name="settings[ecomai_data_retention_days]" value="<?php echo esc_attr( get_option( 'ecomai_data_retention_days', 90 ) ); ?>" min="1" max="3650" class="ecomai-input ecomai-input-sm">
				<p class="ecomai-help"><?php esc_html_e( 'Conversations older than this are automatically deleted.', 'neoadaptive-ai-support' ); ?></p>
			</div>
		</div>
	</div>

</form>

<?php
// Prompt Inspector: shows the exact system prompt the AI receives for a given
// conversation context. Admin-only (manage_options + nonce). The card is
// collapsed by default.
?>
<div class="ecomai-card ecomai-card--collapsible ecomai-collapsed" id="ecomai-prompt-inspector-card">
	<div class="ecomai-card-header">
		<h2>
			<span style="display:inline-flex;align-items:center;justify-content:center;width:28px;height:28px;border-radius:6px;background:rgba(99,102,241,0.1);color:#6366f1;margin-right:8px;vertical-align:middle;">🔍</span>
			<?php esc_html_e( 'Prompt Inspector', 'neoadaptive-ai-support' ); ?>
			<span class="ecomai-badge ecomai-badge-gray" style="margin-left: 8px; font-size: 10px; vertical-align: middle;"><?php esc_html_e( 'Developer Tool', 'neoadaptive-ai-support' ); ?></span>
		</h2>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body">
		<p class="ecomai-help ecomai-mb-16">
			<?php esc_html_e( 'See the exact system prompt the AI receives for any conversation, with all conditional sections expanded. Useful for debugging unexpected AI responses — verify the knowledge base reached the prompt, see which sections were added for a given chat or page, etc.', 'neoadaptive-ai-support' ); ?>
		</p>

		<div class="ecomai-form-row ecomai-mb-16">
			<label class="ecomai-label" for="ecomai-pi-session-id"><?php esc_html_e( 'Session ID', 'neoadaptive-ai-support' ); ?></label>
			<div style="display: flex; gap: 8px; align-items: center;">
				<input type="text" id="ecomai-pi-session-id" class="ecomai-input" placeholder="<?php esc_attr_e( '(empty = blank session)', 'neoadaptive-ai-support' ); ?>" style="flex: 1; font-family: monospace;">
				<button type="button" id="ecomai-pi-recent-sessions-btn" class="ecomai-btn ecomai-btn-ghost ecomai-btn-xs" style="white-space: nowrap; flex-shrink: 0;"><?php esc_html_e( 'Use recent…', 'neoadaptive-ai-support' ); ?></button>
			</div>
			<p class="ecomai-help"><?php esc_html_e( 'Optional. Inspect the prompt for a specific live session (picks up its escalation tags, conversation history, etc.). Leave empty to see the prompt for a fresh session.', 'neoadaptive-ai-support' ); ?></p>
			<div id="ecomai-pi-recent-sessions-list" style="display: none; margin-top: 10px; padding: 10px; background: var(--ecomai-gray-50, #f9fafb); border: 1px solid var(--ecomai-gray-200, #e5e7eb); border-radius: 6px; max-height: 280px; overflow-y: auto;"></div>
		</div>

		<?php
		/**
		 * More fields of the Prompt Inspector. A script sends their values with the
		 * request through the browser event ecomai:prompt-inspector-request.
		 */
		do_action( 'ecomai_prompt_inspector_fields' );
		?>

		<div class="ecomai-form-row ecomai-mb-16">
			<label class="ecomai-label" for="ecomai-pi-page-type"><?php esc_html_e( 'Page Context', 'neoadaptive-ai-support' ); ?></label>
			<select id="ecomai-pi-page-type" class="ecomai-input" style="max-width: 300px;">
				<option value=""><?php esc_html_e( '— Default (no specific page) —', 'neoadaptive-ai-support' ); ?></option>
				<option value="product"><?php esc_html_e( 'Product page', 'neoadaptive-ai-support' ); ?></option>
				<option value="cart"><?php esc_html_e( 'Cart page', 'neoadaptive-ai-support' ); ?></option>
				<option value="checkout"><?php esc_html_e( 'Checkout page', 'neoadaptive-ai-support' ); ?></option>
				<option value="account"><?php esc_html_e( 'Account page', 'neoadaptive-ai-support' ); ?></option>
				<option value="category"><?php esc_html_e( 'Category page', 'neoadaptive-ai-support' ); ?></option>
			</select>
		</div>

		<div class="ecomai-form-row ecomai-mb-16">
			<label class="ecomai-label" for="ecomai-pi-user-message"><?php esc_html_e( 'Sample User Message', 'neoadaptive-ai-support' ); ?></label>
			<textarea id="ecomai-pi-user-message" class="ecomai-input" rows="2" placeholder="<?php esc_attr_e( 'e.g. "Where is my order?" or "Add the X to my cart"', 'neoadaptive-ai-support' ); ?>"></textarea>
			<p class="ecomai-help"><?php esc_html_e( 'Optional. Shown in the statistics below for context only; it does not change the prompt.', 'neoadaptive-ai-support' ); ?></p>
		</div>

		<div class="ecomai-form-row ecomai-mb-16" style="display: flex; gap: 8px; align-items: center;">
			<button type="button" id="ecomai-pi-generate-btn" class="ecomai-btn ecomai-btn-primary"><?php esc_html_e( 'Generate Prompt', 'neoadaptive-ai-support' ); ?></button>
			<button type="button" id="ecomai-pi-copy-btn" class="ecomai-btn ecomai-btn-ghost" style="display: none;"><?php esc_html_e( 'Copy to clipboard', 'neoadaptive-ai-support' ); ?></button>
			<span id="ecomai-pi-status" style="margin-left: 8px; font-size: 13px; color: var(--ecomai-gray-500, #6b7280);"></span>
		</div>

		<div id="ecomai-pi-stats" style="display: none; margin-bottom: 12px; padding: 10px 14px; background: var(--ecomai-gray-50, #f9fafb); border-left: 3px solid var(--ecomai-primary, #6366f1); border-radius: 4px; font-size: 13px;"></div>

		<pre id="ecomai-pi-output" style="display: none; max-height: 600px; overflow: auto; padding: 16px; background: #0f172a; color: #e2e8f0; border-radius: 6px; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 12px; line-height: 1.55; white-space: pre-wrap; word-wrap: break-word;"></pre>
	</div>
</div>

<?php
/* Strings of the Prompt Inspector, passed to its script as one JSON object. */
$ecomai_pi_strings = array(
	'loadingSessions'    => __( 'Loading recent sessions…', 'neoadaptive-ai-support' ),
	'sessionsLoadFailed' => __( 'Could not load sessions.', 'neoadaptive-ai-support' ),
	'noConversationsYet' => __( 'No conversations yet.', 'neoadaptive-ai-support' ),
	'networkError'       => __( 'Network error.', 'neoadaptive-ai-support' ),
	'generating'         => __( 'Generating…', 'neoadaptive-ai-support' ),
	'generateBtn'        => __( 'Generate Prompt', 'neoadaptive-ai-support' ),
	'genFailed'          => __( 'Could not generate prompt.', 'neoadaptive-ai-support' ),
	'statsLabel'         => __( 'Stats:', 'neoadaptive-ai-support' ),
	'chars'              => __( 'Characters:', 'neoadaptive-ai-support' ),
	'tokens'             => __( 'Token estimate:', 'neoadaptive-ai-support' ),
	'sections'           => __( 'Sections:', 'neoadaptive-ai-support' ),
	'buildTime'          => __( 'Build time:', 'neoadaptive-ai-support' ),
	'tokensNote'         => __( 'Token estimate is rough (chars / 4); actual count varies by tokenizer.', 'neoadaptive-ai-support' ),
	'promptGenerated'    => __( 'Prompt generated.', 'neoadaptive-ai-support' ),
	'copied'             => __( 'Copied to clipboard.', 'neoadaptive-ai-support' ),
	'copyFailed'         => __( 'Copy failed — select the prompt manually.', 'neoadaptive-ai-support' ),
);
?>
</div><!-- #ecomai-st -->
<?php ECOMAI_Assets::capture(); ?>
(function() {
	'use strict';

	var nonce   = <?php echo wp_json_encode( wp_create_nonce( 'ecomai_admin_nonce' ) ); ?>;
	var ajaxUrl = <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
	var T       = <?php echo wp_json_encode( $ecomai_pi_strings ); ?>;

	var sessionInput = document.getElementById( 'ecomai-pi-session-id' );
	var recentBtn    = document.getElementById( 'ecomai-pi-recent-sessions-btn' );
	var recentList   = document.getElementById( 'ecomai-pi-recent-sessions-list' );
	var generateBtn  = document.getElementById( 'ecomai-pi-generate-btn' );
	var copyBtn      = document.getElementById( 'ecomai-pi-copy-btn' );
	var statusEl     = document.getElementById( 'ecomai-pi-status' );
	var statsEl      = document.getElementById( 'ecomai-pi-stats' );
	var outputEl     = document.getElementById( 'ecomai-pi-output' );

	if ( ! generateBtn ) return;

	function setStatus( msg, isError ) {
		if ( ! statusEl ) return;
		statusEl.textContent = msg || '';
		statusEl.style.color = isError ? '#b91c1c' : 'var(--ecomai-gray-500, #6b7280)';
	}

	function escapeHtml( s ) {
		return String( s ).replace( /[&<>"']/g, function( c ) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ c ];
		});
	}

	// "Use recent…" → fetch last 10 sessions, render a clickable list.
	if ( recentBtn ) {
		recentBtn.addEventListener( 'click', function() {
			if ( recentList.style.display !== 'none' ) {
				recentList.style.display = 'none';
				return;
			}
			recentList.style.display = '';
			recentList.innerHTML = '<p style="color: var(--ecomai-gray-500, #6b7280); font-size: 13px; margin: 0;">' +
				escapeHtml( T.loadingSessions ) + '</p>';
			var fd = new FormData();
			fd.append( 'action', 'ecomai_inspect_prompt_recent_sessions' );
			fd.append( 'nonce', nonce );
			fetch( ajaxUrl, { method: 'POST', body: fd } )
				.then( function( r ) { return r.json(); } )
				.then( function( res ) {
					if ( ! res.success || ! res.data || ! res.data.sessions ) {
						recentList.innerHTML = '<p style="color: #b91c1c; font-size: 13px; margin: 0;">' +
							escapeHtml( T.sessionsLoadFailed ) + '</p>';
						return;
					}
					var sessions = res.data.sessions;
					if ( ! sessions.length ) {
						recentList.innerHTML = '<p style="color: var(--ecomai-gray-500, #6b7280); font-size: 13px; margin: 0;">' +
							escapeHtml( T.noConversationsYet ) + '</p>';
						return;
					}
					recentList.innerHTML = sessions.map( function( s ) {
						return '<div class="ecomai-pi-session-item" data-sid="' + escapeHtml( s.session_id ) + '">' +
							'<div style="font-family: monospace; font-size: 11px; color: var(--ecomai-gray-700, #374151);">' + escapeHtml( s.session_id ) + '</div>' +
							'<div style="font-size: 12px; margin-top: 2px;">' + escapeHtml( s.preview ) + '</div>' +
							'<div style="font-size: 10px; color: var(--ecomai-gray-500, #6b7280); margin-top: 2px;">' + escapeHtml( s.started_at ) + ( s.email ? ' · ' + escapeHtml( s.email ) : '' ) + '</div>' +
							'</div>';
					}).join( '' );
					// Wire click handlers.
					recentList.querySelectorAll( '.ecomai-pi-session-item' ).forEach( function( item ) {
						item.addEventListener( 'click', function() {
							sessionInput.value = item.dataset.sid;
							recentList.style.display = 'none';
						});
					});
				})
				.catch( function() {
					recentList.innerHTML = '<p style="color: #b91c1c; font-size: 13px; margin: 0;">' +
						escapeHtml( T.networkError ) + '</p>';
				});
		});
	}

	// Generate prompt.
	generateBtn.addEventListener( 'click', function() {
		generateBtn.disabled = true;
		generateBtn.textContent = T.generating;
		setStatus( '' );
		statsEl.style.display = 'none';
		outputEl.style.display = 'none';
		copyBtn.style.display = 'none';

		var fd = new FormData();
		fd.append( 'action', 'ecomai_inspect_prompt' );
		fd.append( 'nonce', nonce );
		fd.append( 'session_id', sessionInput.value );
		fd.append( 'page_type', document.getElementById( 'ecomai-pi-page-type' ).value );
		// Another script can add fields to the request (event detail.body).
		document.dispatchEvent( new CustomEvent( 'ecomai:prompt-inspector-request', { detail: { body: fd } } ) );
		fd.append( 'user_message', document.getElementById( 'ecomai-pi-user-message' ).value );

		fetch( ajaxUrl, { method: 'POST', body: fd } )
			.then( function( r ) { return r.json(); } )
			.then( function( res ) {
				generateBtn.disabled = false;
				generateBtn.textContent = T.generateBtn;

				if ( ! res.success || ! res.data ) {
					setStatus( ( res.data && res.data.message ) || T.genFailed, true );
					return;
				}
				var d = res.data;

				// Stats panel.
				statsEl.innerHTML =
					'<strong>' + escapeHtml( T.statsLabel ) + '</strong> ' +
					escapeHtml( T.chars ) + ' <code>' + d.char_count + '</code> &nbsp;·&nbsp; ' +
					escapeHtml( T.tokens ) + ' <code>~' + d.token_estimate + '</code> &nbsp;·&nbsp; ' +
					escapeHtml( T.sections ) + ' <code>' + d.section_count + '</code> &nbsp;·&nbsp; ' +
					escapeHtml( T.buildTime ) + ' <code>' + d.elapsed_ms + ' ms</code>' +
					'<br><small style="color: var(--ecomai-gray-500, #6b7280);">' + escapeHtml( T.tokensNote ) + '</small>';
				statsEl.style.display = '';

				// Output: highlight `## Section Headers` so admin can scan structure quickly.
				var html = escapeHtml( d.prompt )
					.replace( /\n## ([^\n]+)/g, '\n<span style="color:#fbbf24;font-weight:600;">## $1</span>' )
					.replace( /\n### ([^\n]+)/g, '\n<span style="color:#a5b4fc;">### $1</span>' );
				outputEl.innerHTML = html;
				outputEl.style.display = '';
				copyBtn.style.display = '';
				copyBtn.dataset.text = d.prompt;
				setStatus( T.promptGenerated );
			})
			.catch( function() {
				generateBtn.disabled = false;
				generateBtn.textContent = T.generateBtn;
				setStatus( T.networkError, true );
			});
	});

	// Copy to clipboard.
	copyBtn.addEventListener( 'click', function() {
		var text = copyBtn.dataset.text || '';
		if ( ! text ) return;
		if ( navigator.clipboard && navigator.clipboard.writeText ) {
			navigator.clipboard.writeText( text ).then( function() {
				setStatus( T.copied );
			}).catch( function() {
				setStatus( T.copyFailed, true );
			});
		} else {
			// Fallback: select text in a temporary textarea.
			var ta = document.createElement( 'textarea' );
			ta.value = text;
			document.body.appendChild( ta );
			ta.select();
			try { document.execCommand( 'copy' ); setStatus( T.copied ); }
			catch ( e ) { setStatus( T.copyFailed, true ); }
			document.body.removeChild( ta );
		}
	});
})();
<?php ECOMAI_Assets::print_captured_script( 'ecomai-settings-behavior-script-1' ); ?>

<?php ECOMAI_Assets::print_style_file( 'ecomai-settings-behavior-style-2', 'admin/assets/views/settings-behavior-2.css' ); ?>
<?php ECOMAI_Assets::print_script_file( 'ecomai-settings-behavior-script-2', 'admin/assets/views/settings-behavior-2.js' ); ?>
<?php ECOMAI_Assets::print_script_file( 'ecomai-settings-behavior-script-3', 'admin/assets/views/settings-behavior-3.js' ); ?>
