<?php
/**
 * Inline chat, for a chat placed in the page: [ecomai_chatbot mode="inline"].
 *
 * Variables available from ECOMAI_Chat_Widget::render_inline_chat():
 * @var array $config  JS config array (bot_name, design, etc.)
 * @var string $width  CSS width for the chat container
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$bot_name      = isset( $config['botName'] ) ? (string) $config['botName'] : 'Aria';
$bot_role      = isset( $config['botRole'] ) ? (string) $config['botRole'] : ECOMAI_Core::customer_text( 'ecomai_bot_role' );
$avatar_url    = ! empty( $config['avatarUrl'] ) ? esc_url( $config['avatarUrl'] ) : '';
$initials      = isset( $config['initials'] ) ? (string) $config['initials'] : 'A';
// v2.7.2 — `Powered by` text now allows simple HTML (links, bold, italic) —
// see ECOMAI_Chat_Widget::footer_html_allowlist() for the exact tag/attribute
// allowlist. wp_kses preserves allowlisted tags + strips everything else.
$ecomai_ai_notice     = ECOMAI_Chat_Widget::resolve_ai_notice();
$ecomai_staff_note    = ECOMAI_Chat_Widget::staff_note();
$powered_by    = isset( $config['poweredByText'] ) ? wp_kses( $config['poweredByText'], ECOMAI_Chat_Widget::footer_html_allowlist() ) : '';
$primary_color   = ECOMAI_Assets::css_color( $config['design']['primaryColor'] ?? '', '#6366f1' );
// Compute a 15% darker shade of the primary colour for hover states.
$_ph = ltrim( $primary_color, '#' );
if ( strlen( $_ph ) === 6 ) {
	$_pr = max( 0, round( hexdec( substr( $_ph, 0, 2 ) ) * 0.85 ) );
	$_pg = max( 0, round( hexdec( substr( $_ph, 2, 2 ) ) * 0.85 ) );
	$_pb = max( 0, round( hexdec( substr( $_ph, 4, 2 ) ) * 0.85 ) );
	$primary_color_dark = sprintf( '#%02x%02x%02x', $_pr, $_pg, $_pb );
} else {
	$primary_color_dark = $primary_color;
}
$secondary_color = ECOMAI_Assets::css_color( $config['design']['secondaryColor'] ?? '', '#8b5cf6' );
$bg_color        = ECOMAI_Assets::css_color( $config['design']['bgColor'] ?? '', '#ffffff' );
$text_color      = ECOMAI_Assets::css_color( $config['design']['textColor'] ?? '', '#1f2937' );
$border_radius = isset( $config['design']['borderRadius'] ) ? esc_attr( $config['design']['borderRadius'] ) : 'rounded';
$font_family   = ECOMAI_Assets::css_font( $config['design']['fontFamily'] ?? '', 'system-ui' );
$theme         = isset( $config['design']['theme'] ) ? esc_attr( $config['design']['theme'] ) : 'light';
// The visitor's own system font by default. A Google Font is fetched only
// when the site owner typed its name on the Design screen.
$system_fonts = array( '', 'Arial', 'Helvetica', 'Georgia', 'Times New Roman', 'Courier New', 'system-ui' );
if ( ! in_array( $font_family, $system_fonts, true ) ) {
	// Printed with the footer styles (the widget is rendered after <head>).
	wp_enqueue_style(
		'ecomai-font-' . sanitize_title( $font_family ),
		'https://fonts.googleapis.com/css2?family=' . urlencode( $font_family ) . ':wght@400;500;600&display=swap',
		array(),
		ECOMAI_VERSION
	);
}
?>

<?php ECOMAI_Assets::capture(); ?>
/* Inline chat widget styling */
:root {
	--ecomai-primary:       <?php echo esc_html( ECOMAI_Assets::css_color( $primary_color, '#000000' ) ); ?>;
	--ecomai-primary-dark:  <?php echo esc_html( ECOMAI_Assets::css_color( $primary_color_dark, '#000000' ) ); ?>;
	--ecomai-secondary:     <?php echo esc_html( ECOMAI_Assets::css_color( $secondary_color, '#000000' ) ); ?>;
	--ecomai-bg:            <?php echo esc_html( ECOMAI_Assets::css_color( $bg_color, '#000000' ) ); ?>;
	--ecomai-text:          <?php echo esc_html( ECOMAI_Assets::css_color( $text_color, '#000000' ) ); ?>;
	/* Text written ON the primary colour (header, send button, primary buttons): white, or dark when
	   white would be too faint on a light brand colour. Same rule as the floating chat (chat-widget.php). */
	--ecomai-on-primary:        <?php echo esc_html( ECOMAI_Assets::css_color( ECOMAI_Chat_Widget::text_on_color( $primary_color ), '#000000' ) ); ?>;
	--ecomai-inline-on-primary: var(--ecomai-on-primary);
	/* v2.7.2 — Contrast-aware footer text color. See chat-widget.php
	   for the full rationale; same logic for inline widgets — resolved
	   server-side via ECOMAI_Chat_Widget::resolve_footer_text_color()
	   honoring the saved override → dynamic
	   luminance from --ecomai-bg. */
	--ecomai-footer-text-color: <?php echo esc_html( ECOMAI_Assets::css_color( $config['design']['footerTextColor'] ?? '', 'rgba(0, 0, 0, 0.55)' ) ); ?>;
	--ecomai-font:          '<?php echo esc_html( ECOMAI_Assets::css_font( $font_family ) ); ?>', system-ui, sans-serif;
	--ecomai-radius-sm:     <?php echo esc_html( $border_radius === 'square' ? '2px' : ( $border_radius === 'pill' ? '999px' : '8px' ) ); ?>;
	--ecomai-radius-md:     <?php echo esc_html( $border_radius === 'square' ? '4px' : ( $border_radius === 'pill' ? '999px' : '14px' ) ); ?>;
	--ecomai-radius-lg:     <?php echo esc_html( $border_radius === 'square' ? '6px' : ( $border_radius === 'pill' ? '24px' : '20px' ) ); ?>;
	--ecomai-radius-widget: <?php echo esc_html( $border_radius === 'square' ? '4px' : ( $border_radius === 'pill' ? '24px' : '16px' ) ); ?>;
	/* Values the stylesheet public/assets/chat-inline.css reads (set per chat). */
	--ecomai-inline-width:  <?php echo esc_html( ECOMAI_Assets::css_length( $width, '100%' ) ); ?>;
	--ecomai-inline-height: <?php echo esc_html( ECOMAI_Assets::css_length( $height, '600px' ) ); ?>;
}
<?php ECOMAI_Assets::print_captured_style( 'ecomai-chat-widget-inline-style' ); ?>
<?php ECOMAI_Assets::print_style_file_each_time( 'ecomai-chat-inline', 'public/assets/chat-inline.css' ); ?>

<div id="ecomai-chatbot-inline" data-nosnippet class="ecomai-theme--<?php echo esc_attr( $theme ); ?>" style="display: flex; flex-direction: column;">
	<!-- Chat Panel -->
	<div id="ecomai-panel-inline">
		<!-- Messages Area -->
		<div id="ecomai-messages-inline" role="log" aria-live="polite" aria-relevant="additions" aria-label="<?php esc_attr_e( 'Conversation', 'neoadaptive-ai-support' ); ?>">
			<!-- Scroll to Latest Button -->
			<button type="button" id="ecomai-scroll-to-latest"><?php esc_html_e( '↓ Scroll to Latest', 'neoadaptive-ai-support' ); ?></button>
		</div>

		<!-- Typing Indicator -->
		<div id="ecomai-typing-inline">
			<div class="ecomai-typing-dot"></div>
			<div class="ecomai-typing-dot"></div>
			<div class="ecomai-typing-dot"></div>
		</div>

		<!-- Input Area -->
		<div id="ecomai-input-wrapper-inline">
			<textarea id="ecomai-message-input-inline" dir="auto" aria-label="<?php esc_attr_e( 'Chat message', 'neoadaptive-ai-support' ); ?>" placeholder="<?php esc_attr_e( 'Type a message…', 'neoadaptive-ai-support' ); ?>" rows="1"></textarea>
			<?php
			/**
			 * Fires in the message bar of the chat, after the text field.
			 *
			 * @param string $widget 'inline'.
			 */
			do_action( 'ecomai_chat_input_buttons', 'inline' );
			?>
			<button type="button" id="ecomai-send-btn-inline"><?php esc_html_e( 'Send', 'neoadaptive-ai-support' ); ?></button>
		</div>

		<!-- Bot Header (Moved to Bottom) -->
		<div id="ecomai-header-inline">
			<div id="ecomai-avatar-inline">
				<?php
				if ( $avatar_url ) {
					echo '<img src="' . esc_url( $avatar_url ) . '" alt="' . esc_attr( $bot_name ) . '">';
				} else {
					echo esc_html( $initials );
				}
				?>
			</div>
			<div id="ecomai-header-info">
				<h3 id="ecomai-bot-name"><?php echo esc_html( $bot_name ); ?></h3>
				<p id="ecomai-bot-role"><?php echo esc_html( $bot_role ); ?></p>
			</div>
		</div>

		<!-- Shop staff only: why every order is shown to them -->
		<?php if ( $ecomai_staff_note ) : ?>
			<p id="ecomai-staff-note-inline"><?php echo esc_html( $ecomai_staff_note ); ?></p>
		<?php endif; ?>

		<!-- AI notice (EU AI Act, Article 50) -->
		<?php if ( $ecomai_ai_notice ) : ?>
			<p id="ecomai-ai-notice-inline"><?php echo esc_html( $ecomai_ai_notice ); ?></p>
		<?php endif; ?>

		<!-- Powered By -->
		<?php if ( $powered_by ) : ?>
			<div id="ecomai-powered-by-inline"><?php echo wp_kses_post( $powered_by ); ?></div>
		<?php endif; ?>
	</div>
</div>

<?php
// Translated texts of the inline chat script, by group. Same escaping as before the script moved
// to its own file: HTML special characters encoded, apostrophes kept.
$ecomai_inline_text = static function ( $text ) {
	return str_replace( '&#039;', "'", esc_html( $text ) );
};
$ecomai_inline_i18n = array(
	'suggestedReply' => array(
		'sendSuggestedReply' => $ecomai_inline_text( __( 'Send suggested reply: {reply}', 'neoadaptive-ai-support' ) ),
	),
	'escalation' => array(
		'assistantFallback' => $ecomai_inline_text( __( 'the assistant', 'neoadaptive-ai-support' ) ),
		'close' => $ecomai_inline_text( __( 'Close', 'neoadaptive-ai-support' ) ),
		'humanSupport' => $ecomai_inline_text( __( 'Human support', 'neoadaptive-ai-support' ) ),
		'title' => $ecomai_inline_text( __( 'Connect with a support agent', 'neoadaptive-ai-support' ) ),
		'contactFormTitle' => $ecomai_inline_text( __( 'Please share your contact information', 'neoadaptive-ai-support' ) ),
		'copy' => $ecomai_inline_text( __( 'Share your details so our team can follow up if you leave the page. {bot_name} will stay here while we connect you.', 'neoadaptive-ai-support' ) ),
		'name' => $ecomai_inline_text( __( 'Name', 'neoadaptive-ai-support' ) ),
		'email' => $ecomai_inline_text( __( 'Email', 'neoadaptive-ai-support' ) ),
		'namePlaceholder' => $ecomai_inline_text( __( 'Your name', 'neoadaptive-ai-support' ) ),
		'needLabel' => $ecomai_inline_text( __( 'What do you need help with?', 'neoadaptive-ai-support' ) ),
		'needPlaceholder' => $ecomai_inline_text( __( 'A few words are enough', 'neoadaptive-ai-support' ) ),
		'needRequired' => $ecomai_inline_text( __( 'Please tell us in a few words what you need.', 'neoadaptive-ai-support' ) ),
		'orderLabel' => $ecomai_inline_text( __( 'Order number (if you have one)', 'neoadaptive-ai-support' ) ),
		'emailPlaceholder' => $ecomai_inline_text( __( 'your@email.com', 'neoadaptive-ai-support' ) ),
		'consent' => $ecomai_inline_text( __( 'I consent to sharing my information for the purpose of this support request.', 'neoadaptive-ai-support' ) ),
		'cancel' => $ecomai_inline_text( __( 'Cancel', 'neoadaptive-ai-support' ) ),
		'connectToAgent' => $ecomai_inline_text( __( 'Connect to agent', 'neoadaptive-ai-support' ) ),
		'cancelled' => $ecomai_inline_text( __( 'No problem. You can keep chatting with {bot_name}.', 'neoadaptive-ai-support' ) ),
		'validName' => $ecomai_inline_text( __( 'Please enter a valid name (at least 2 characters).', 'neoadaptive-ai-support' ) ),
		'validEmail' => $ecomai_inline_text( __( 'Please enter a valid email address.', 'neoadaptive-ai-support' ) ),
		'confirmConsent' => $ecomai_inline_text( __( 'Please confirm you consent to sharing your information.', 'neoadaptive-ai-support' ) ),
		'connecting' => $ecomai_inline_text( __( 'Connecting...', 'neoadaptive-ai-support' ) ),
		'connectingThanks' => $ecomai_inline_text( __( "Thanks, {name}. We're connecting you to a support agent now.", 'neoadaptive-ai-support' ) ),
		'errorSubmitting' => $ecomai_inline_text( __( 'Error submitting form. Please try again.', 'neoadaptive-ai-support' ) ),
		'connectingAgent' => $ecomai_inline_text( __( 'Connecting to an agent…', 'neoadaptive-ai-support' ) ),
		'cancelReturnToAi' => $ecomai_inline_text( __( '✕ Cancel — return to AI', 'neoadaptive-ai-support' ) ),
		'cancelling' => $ecomai_inline_text( __( 'Cancelling…', 'neoadaptive-ai-support' ) ),
		'escalationCancelled' => $ecomai_inline_text( __( '↩️ Escalation cancelled — AI is back.', 'neoadaptive-ai-support' ) ),
		'cancelFailed' => $ecomai_inline_text( __( '⚠️ Could not cancel right now. Please try again.', 'neoadaptive-ai-support' ) ),
	),
	'agent' => array(
		'supportAgent' => $ecomai_inline_text( __( 'a support agent', 'neoadaptive-ai-support' ) ),
		'connectedToAgent' => $ecomai_inline_text( __( 'Connected to {agent_name}', 'neoadaptive-ai-support' ) ),
		'agentConnected' => $ecomai_inline_text( __( 'Agent connected', 'neoadaptive-ai-support' ) ),
		'connectedToAgentMessage' => $ecomai_inline_text( __( 'You are connected to {agent_name}. They will reply here shortly.', 'neoadaptive-ai-support' ) ),
	),
	'rating' => array(
		'prompt' => $ecomai_inline_text( __( 'How was your experience?', 'neoadaptive-ai-support' ) ),
		'poor' => $ecomai_inline_text( __( '😞 Poor', 'neoadaptive-ai-support' ) ),
		'fair' => $ecomai_inline_text( __( '😐 Fair', 'neoadaptive-ai-support' ) ),
		'good' => $ecomai_inline_text( __( '😊 Good', 'neoadaptive-ai-support' ) ),
		'great' => $ecomai_inline_text( __( '😀 Great', 'neoadaptive-ai-support' ) ),
		'excellent' => $ecomai_inline_text( __( '😍 Excellent', 'neoadaptive-ai-support' ) ),
		'thankYou' => $ecomai_inline_text( __( 'Thank you for your feedback!', 'neoadaptive-ai-support' ) ),
	),
);
ECOMAI_Assets::print_script_file_and_call(
	'ecomai-chat-inline',
	'public/assets/chat-inline.js',
	'window.ecomaiInlineChatStart(' . wp_json_encode( $config ) . ',' . wp_json_encode( $ecomai_inline_i18n ) . ');'
);
?>
