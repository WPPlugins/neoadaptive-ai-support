<?php
/**
 * Chat widget HTML template.
 *
 * Variables available from ECOMAI_Chat_Widget::render_widget():
 * @var array $config  JS config array (bot_name, design, etc.)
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
// v2.7.2 — `Powered by` text now allows simple HTML (links, bold, italic).
// wp_kses with ECOMAI_Chat_Widget::footer_html_allowlist() preserves the
// allowlisted tags while stripping anything else. Save-side sanitization
// (in ECOMAI_Admin) uses the same allowlist so the stored value is already
// safe; this render-side wp_kses is belt-and-braces in case the option
// was ever populated through a different path.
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
$position      = isset( $config['design']['position'] ) ? esc_attr( $config['design']['position'] ) : 'bottom-right';
$border_radius = isset( $config['design']['borderRadius'] ) ? esc_attr( $config['design']['borderRadius'] ) : 'rounded';
$font_family   = ECOMAI_Assets::css_font( $config['design']['fontFamily'] ?? '', 'system-ui' );
$animation     = isset( $config['design']['animation'] ) ? esc_attr( $config['design']['animation'] ) : 'slide';
$theme         = isset( $config['design']['theme'] ) ? esc_attr( $config['design']['theme'] ) : 'light';
$scale         = isset( $config['design']['scale'] ) ? floatval( $config['design']['scale'] ) : 1.0;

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
:root {
	--ecomai-primary:       <?php echo esc_html( ECOMAI_Assets::css_color( $primary_color, '#000000' ) ); ?>;
	--ecomai-primary-dark:  <?php echo esc_html( ECOMAI_Assets::css_color( $primary_color_dark, '#000000' ) ); ?>;
	--ecomai-secondary:     <?php echo esc_html( ECOMAI_Assets::css_color( $secondary_color, '#000000' ) ); ?>;
	--ecomai-bg:            <?php echo esc_html( ECOMAI_Assets::css_color( $bg_color, '#000000' ) ); ?>;
	/* v2.6.105 — --ecomai-bg-alt is used by .ecomai-messages (the scrollable region
	   where bubbles render — the dominant visible surface inside the widget).
	   Pre-v2.6.105 it stayed at its hardcoded chat.css default `#f8fafc` light
	   gray regardless of what the admin set as Background Color, so the
	   configured color only painted a thin strip around the messages area
	   while the messages area itself stayed gray — making the Background
	   Color setting feel like it wasn't working. Now overridden to the same
	   value as --ecomai-bg so the entire widget surface (panel + messages area)
	   honors the configured color. Message bubbles inside still differentiate
	   visually via their own backgrounds (--ecomai-primary for user bubbles,
	   #ffffff/var(--ecomai-surface) for bot bubbles), so visual hierarchy is
	   preserved. */
	--ecomai-bg-alt:        <?php echo esc_html( ECOMAI_Assets::css_color( $bg_color, '#000000' ) ); ?>;
	--ecomai-text:          <?php echo esc_html( ECOMAI_Assets::css_color( $text_color, '#000000' ) ); ?>;
	/* v2.7.2 — Contrast-aware footer text color. Resolved server-side via
	   ECOMAI_Chat_Widget::resolve_footer_text_color(): uses manual override
	   (admin's Footer Text Color picker) if set, otherwise falls back to a
	   luminance-based subtle dark/light value computed from --ecomai-bg.
	   Consumed by .ecomai-powered-by in chat.css. */
	--ecomai-footer-text-color: <?php echo esc_html( ECOMAI_Assets::css_color( $config['design']['footerTextColor'] ?? '', 'rgba(0, 0, 0, 0.55)' ) ); ?>;
	/* Readable text whatever the brand colour: --ecomai-on-primary is written ON the primary colour (header,
	   visitor bubble, buttons) and turns dark when white would be too faint; --ecomai-primary-ink is the
	   primary colour used AS text on the widget background (outlined chips), darkened or lightened if needed. */
	--ecomai-on-primary:    <?php echo esc_html( ECOMAI_Assets::css_color( ECOMAI_Chat_Widget::text_on_color( $primary_color ), '#000000' ) ); ?>;
	--ecomai-on-secondary:  <?php echo esc_html( ECOMAI_Assets::css_color( ECOMAI_Chat_Widget::text_on_color( $secondary_color ), '#000000' ) ); ?>;
	--ecomai-primary-ink:   <?php echo esc_html( ECOMAI_Assets::css_color( ECOMAI_Chat_Widget::readable_ink( $primary_color, $bg_color ), '#000000' ) ); ?>;
	--ecomai-font:          '<?php echo esc_html( ECOMAI_Assets::css_font( $font_family ) ); ?>', system-ui, sans-serif;
	--ecomai-radius-sm:     <?php echo esc_html( $border_radius === 'square' ? '2px' : ( $border_radius === 'pill' ? '999px' : '8px' ) ); ?>;
	--ecomai-radius-md:     <?php echo esc_html( $border_radius === 'square' ? '4px' : ( $border_radius === 'pill' ? '999px' : '14px' ) ); ?>;
	--ecomai-radius-lg:     <?php echo esc_html( $border_radius === 'square' ? '6px' : ( $border_radius === 'pill' ? '24px' : '20px' ) ); ?>;
	--ecomai-radius-widget: <?php echo esc_html( $border_radius === 'square' ? '4px' : ( $border_radius === 'pill' ? '24px' : '16px' ) ); ?>;
	--ecomai-scale:         <?php echo (float) $scale; ?>;
}

/* Widget scaling (for shortcode customization) */
/* Only apply transform on desktop to avoid mobile rendering issues */
@media (min-width: 481px) {
	#ecomai-chatbot-wrapper {
		transform: scale(var(--ecomai-scale));
		transform-origin: bottom right;
	}
}

/* On mobile, reset to 1.0 scale to prevent transform issues */
@media (max-width: 480px) {
	#ecomai-chatbot-wrapper {
		transform: none;
	}
}

/* Contact form styles */
.ecomai-msg--form {
	max-width: 95% !important;
	align-self: center !important;
}

.ecomai-msg--form .ecomai-msg__bubble {
	width: 90%;
	max-width: 90%;
	padding: 20px;
	background: var(--ecomai-bg, white);
	border: 1px solid var(--ecomai-border, #e5e7eb);
	border-radius: 10px;
	box-shadow: 0 4px 12px rgba(0, 0, 0, 0.08);
}

.ecomai-form-title {
	font-size: 16px;
	font-weight: 700;
	margin-bottom: 16px;
	color: var(--ecomai-text, #1f2937);
}

.ecomai-contact-form {
	display: flex;
	flex-direction: column;
	gap: 12px;
}

.ecomai-form-group {
	display: flex;
	flex-direction: column;
	gap: 4px;
}

.ecomai-form-label {
	font-size: 12px;
	font-weight: 500;
	color: #374151;
}

.ecomai-form-input {
	padding: 8px 10px;
	border: 1px solid #d1d5db;
	border-radius: var(--ecomai-radius-sm);
	font-size: 13px;
	font-family: var(--ecomai-font);
	color: #1f2937;
	background: white;
	transition: border-color 0.2s;
}

.ecomai-form-input:focus {
	outline: none;
	border-color: var(--ecomai-primary);
	box-shadow: 0 0 0 2px rgba(99, 102, 241, 0.1);
}

.ecomai-form-input:disabled {
	background: #f3f4f6;
	color: #9ca3af;
}

.ecomai-form-error {
	padding: 8px 10px;
	background: #fee2e2;
	border: 1px solid #fecaca;
	border-radius: var(--ecomai-radius-sm);
	font-size: 12px;
	color: #dc2626;
}

.ecomai-form-buttons {
	display: flex;
	gap: 10px;
	margin-top: 12px;
	width: 100%;
}

.ecomai-form-btn {
	flex: 1;
	padding: 10px 14px;
	border: none;
	border-radius: var(--ecomai-radius-sm);
	font-size: 13px;
	font-weight: 600;
	cursor: pointer;
	transition: all 0.2s;
	font-family: var(--ecomai-font);
	text-transform: capitalize;
}

/* Scoped under #ecomai-chatbot-wrapper so these rules beat any !important from
   page-builder themes (Divi, Elementor, etc.) that target the same class. */
#ecomai-chatbot-wrapper .ecomai-form-btn-primary {
	background: var(--ecomai-primary, #6366f1) !important;
	color: #ffffff !important;
	border: none !important;
	box-shadow: 0 2px 8px rgba(0, 0, 0, 0.2) !important;
}

#ecomai-chatbot-wrapper .ecomai-form-btn-primary:hover:not(:disabled) {
	background: var(--ecomai-primary-dark, #4f46e5) !important;
	opacity: 1 !important;
	transform: translateY(-1px) !important;
	box-shadow: 0 4px 12px rgba(0, 0, 0, 0.25) !important;
}

#ecomai-chatbot-wrapper .ecomai-form-btn-primary:disabled {
	opacity: 0.5 !important;
	cursor: not-allowed !important;
}

.ecomai-form-btn-secondary {
	background: #e5e7eb;
	color: #374151;
}

.ecomai-form-btn-secondary:hover {
	background: #d1d5db;
}
<?php ECOMAI_Assets::print_captured_style( 'ecomai-chat-widget-style' ); ?>

<div
	id="ecomai-chatbot-wrapper"
	data-nosnippet
	class="ecomai-widget ecomai-widget--<?php echo esc_attr( $position ); ?> ecomai-widget--<?php echo esc_attr( $theme ); ?> ecomai-widget--anim-<?php echo esc_attr( $animation ); ?>"
	role="region"
	aria-label="<?php echo esc_attr( sprintf( /* translators: %s: text */ __( '%s chat assistant', 'neoadaptive-ai-support' ), $bot_name ) ); ?>"
	data-position="<?php echo esc_attr( $position ); ?>"
>

	<!-- ================================================
	     Floating Action Button
	================================================ -->
	<button
		id="ecomai-fab"
		class="ecomai-fab"
		aria-expanded="false"
		aria-controls="ecomai-panel"
		aria-label="<?php echo esc_attr( sprintf( /* translators: %s: text */ __( 'Open %s chat', 'neoadaptive-ai-support' ), $bot_name ) ); ?>"
		type="button"
	>
		<span class="ecomai-fab__icon ecomai-fab__icon--open" aria-hidden="true">
			<svg width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
				<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>
			</svg>
		</span>
		<span class="ecomai-fab__icon ecomai-fab__icon--close" aria-hidden="true">
			<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
				<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
			</svg>
		</span>
		<span id="ecomai-unread-badge" class="ecomai-badge-dot" aria-label="<?php esc_attr_e( 'Unread messages', 'neoadaptive-ai-support' ); ?>" style="display:none;"></span>
	</button>

	<!-- ================================================
	     Chat Panel
	================================================ -->
	<div
		id="ecomai-panel"
		class="ecomai-panel"
		role="dialog"
		aria-modal="true"
		aria-label="<?php echo esc_attr( $bot_name ); ?>"
		aria-hidden="true"
	>

		<!-- Header -->
		<div class="ecomai-panel__header" role="banner">
			<div class="ecomai-panel__avatar" aria-hidden="true">
				<?php if ( $avatar_url ) : ?>
					<img src="<?php echo esc_url( $avatar_url ); ?>" alt="<?php echo esc_attr( $bot_name ); ?>" class="ecomai-avatar-img" />
				<?php else : ?>
					<span class="ecomai-avatar-initials" style="background:var(--ecomai-primary)"><?php echo esc_html( $initials ); ?></span>
				<?php endif; ?>
				<span class="ecomai-status-dot" aria-label="<?php esc_attr_e( 'Online', 'neoadaptive-ai-support' ); ?>"></span>
			</div>
			<div class="ecomai-panel__header-info">
				<span class="ecomai-panel__bot-name"><?php echo esc_html( $bot_name ); ?></span>
				<span class="ecomai-panel__bot-status">⚡ <?php esc_html_e( 'Instant AI response', 'neoadaptive-ai-support' ); ?></span>
				<?php
				/**
				 * Fires under the name and status line of the chat header.
				 *
				 * @param string $widget 'floating'.
				 * @param array  $config Settings of this chat.
				 */
				do_action( 'ecomai_chat_header_info', 'floating', $config );
				?>
			</div>
			<div class="ecomai-panel__header-actions">
				<button
					id="ecomai-mute-toggle"
					class="ecomai-icon-btn ecomai-mute-toggle"
					aria-label="<?php esc_attr_e( 'Mute notifications', 'neoadaptive-ai-support' ); ?>"
					aria-pressed="false"
					type="button"
				>
					<svg class="ecomai-mute-icon--on" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/>
						<path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>
					</svg>
					<svg class="ecomai-mute-icon--off" width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="display:none">
						<path d="M13.73 21a2 2 0 0 1-3.46 0"/>
						<path d="M18.63 13A17.89 17.89 0 0 1 18 8"/>
						<path d="M6.26 6.26A5.86 5.86 0 0 0 6 8c0 7-3 9-3 9h14"/>
						<path d="M18 8a6 6 0 0 0-9.33-5"/>
						<line x1="1" y1="1" x2="23" y2="23"/>
					</svg>
				</button>
				<button
					id="ecomai-email-transcript"
					class="ecomai-icon-btn ecomai-email-transcript-btn"
					aria-label="<?php esc_attr_e( 'Email me this conversation', 'neoadaptive-ai-support' ); ?>"
					title="<?php esc_attr_e( 'Email me this conversation', 'neoadaptive-ai-support' ); ?>"
					type="button"
					style="display:none"
				>
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
						<path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/>
						<polyline points="22,6 12,13 2,6"/>
					</svg>
				</button>
				<button
					id="ecomai-minimize"
					class="ecomai-icon-btn"
					aria-label="<?php esc_attr_e( 'Minimize chat', 'neoadaptive-ai-support' ); ?>"
					type="button"
				>
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round">
						<line x1="5" y1="12" x2="19" y2="12"/>
					</svg>
				</button>
				<button
					id="ecomai-close"
					class="ecomai-icon-btn"
					aria-label="<?php esc_attr_e( 'Close chat', 'neoadaptive-ai-support' ); ?>"
					type="button"
				>
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round">
						<line x1="18" y1="6" x2="6" y2="18"/><line x1="6" y1="6" x2="18" y2="18"/>
					</svg>
				</button>
			</div>
		</div><!-- /.ecomai-panel__header -->

		<!-- Messages -->
		<div
			id="ecomai-messages"
			class="ecomai-messages"
			role="log"
			aria-live="polite"
			aria-relevant="additions"
			aria-label="<?php esc_attr_e( 'Conversation', 'neoadaptive-ai-support' ); ?>"
		></div><!-- /.ecomai-messages -->

		<!-- Typing indicator (hidden by default) -->
		<div id="ecomai-typing" class="ecomai-typing" aria-hidden="true" style="display:none;">
			<div class="ecomai-typing__avatar" aria-hidden="true">
				<?php if ( $avatar_url ) : ?>
					<img src="<?php echo esc_url( $avatar_url ); ?>" alt="" />
				<?php else : ?>
					<span style="background:var(--ecomai-primary)"><?php echo esc_html( $initials ); ?></span>
				<?php endif; ?>
			</div>
			<div class="ecomai-typing__dots" aria-label="<?php esc_attr_e( 'Bot is typing', 'neoadaptive-ai-support' ); ?>">
				<span></span><span></span><span></span>
			</div>
		</div>

		<!-- Quick-reply chips -->
		<div id="ecomai-chips" class="ecomai-chips" role="group" aria-label="<?php esc_attr_e( 'Quick replies', 'neoadaptive-ai-support' ); ?>"></div>

		<!-- Order lookup form (hidden, shown by JS when needed) -->
		<div id="ecomai-order-form" class="ecomai-order-form" role="group" aria-labelledby="ecomai-order-form-title" style="display:none;">
			<div class="ecomai-order-form__head">
				<p class="ecomai-order-form__title" id="ecomai-order-form-title"><?php esc_html_e( 'Find your order', 'neoadaptive-ai-support' ); ?></p>
				<button type="button" id="ecomai-order-form-close" class="ecomai-order-form__close" aria-label="<?php esc_attr_e( 'Close', 'neoadaptive-ai-support' ); ?>">
					<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M6 6l12 12M18 6L6 18"/></svg>
				</button>
			</div>
			<label class="ecomai-order-form__label" for="ecomai-order-email"><?php esc_html_e( 'Email address', 'neoadaptive-ai-support' ); ?></label>
			<input type="email" id="ecomai-order-email" class="ecomai-order-input" placeholder="you@example.com" autocomplete="email" aria-describedby="ecomai-order-error" />
			<label class="ecomai-order-form__label" for="ecomai-order-number"><?php esc_html_e( 'Order number', 'neoadaptive-ai-support' ); ?></label>
			<input type="text" id="ecomai-order-number" class="ecomai-order-input" placeholder="#12345" inputmode="numeric" aria-describedby="ecomai-order-error" />
			<p id="ecomai-order-error" class="ecomai-order-form__error" role="alert" hidden></p>
			<button id="ecomai-order-lookup-btn" class="ecomai-order-submit" type="button"><?php esc_html_e( 'Look Up Order', 'neoadaptive-ai-support' ); ?></button>
		</div>

		<!-- Input area -->
		<div class="ecomai-input-area" role="form" aria-label="<?php esc_attr_e( 'Send a message', 'neoadaptive-ai-support' ); ?>">
			<textarea
				id="ecomai-input"
				dir="auto"
				class="ecomai-textarea"
				rows="1"
				placeholder="<?php esc_attr_e( 'Type a message…', 'neoadaptive-ai-support' ); ?>"
				aria-label="<?php esc_attr_e( 'Chat message', 'neoadaptive-ai-support' ); ?>"
				maxlength="2000"
			></textarea>
			<?php
			/**
			 * Fires in the message bar of the chat, after the text field.
			 *
			 * @param string $widget 'floating'.
			 */
			do_action( 'ecomai_chat_input_buttons', 'floating' );
			?>
			<button
				id="ecomai-send"
				class="ecomai-send-btn"
				type="button"
				aria-label="<?php esc_attr_e( 'Send message', 'neoadaptive-ai-support' ); ?>"
				disabled
			>
				<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
					<line x1="22" y1="2" x2="11" y2="13"/>
					<polygon points="22 2 15 22 11 13 2 9 22 2"/>
				</svg>
			</button>
		</div><!-- /.ecomai-input-area -->

		<!-- Footer -->
		<?php if ( $ecomai_ai_notice || $powered_by || $ecomai_staff_note ) : ?>
		<div class="ecomai-footer" role="contentinfo">
			<?php if ( $ecomai_staff_note ) : ?>
				<p class="ecomai-staff-note"><?php echo esc_html( $ecomai_staff_note ); ?></p>
			<?php endif; ?>
			<?php if ( $ecomai_ai_notice ) : ?>
				<p class="ecomai-ai-notice"><?php echo esc_html( $ecomai_ai_notice ); ?></p>
			<?php endif; ?>
			<?php if ( $powered_by ) : ?>
				<span class="ecomai-powered-by"><?php echo wp_kses( $powered_by, ECOMAI_Chat_Widget::footer_html_allowlist() ); ?></span>
			<?php endif; ?>
		</div>
		<?php endif; ?>

	</div><!-- /#ecomai-panel -->

</div><!-- /#ecomai-chatbot-wrapper -->
