<?php
/**
 * Design Settings View.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$position       = get_option( 'ecomai_widget_position', 'bottom-right' );
if ( 'custom' === $position ) {
	$position = 'bottom-right';
}
$theme          = get_option( 'ecomai_theme', 'light' );
$primary_color  = get_option( 'ecomai_primary_color', '#6366f1' );
$secondary_color= get_option( 'ecomai_secondary_color', '#8b5cf6' );
$bg_color       = get_option( 'ecomai_bg_color', '#ffffff' );
$text_color     = get_option( 'ecomai_text_color', '#1f2937' );
$border_radius  = get_option( 'ecomai_border_radius', 'rounded' );
$animation      = get_option( 'ecomai_animation', 'slide' );
$font_family    = get_option( 'ecomai_font_family', 'system-ui' );
$widget_width   = get_option( 'ecomai_widget_width', 380 );
$widget_height  = get_option( 'ecomai_widget_height', 520 );
$avatar_type    = get_option( 'ecomai_avatar_type', 'initials' );
$avatar_initials= get_option( 'ecomai_avatar_initials', 'AI' );
$avatar_url     = get_option( 'ecomai_avatar_url', '' );
$powered_by_text= get_option( 'ecomai_powered_by_text', 'Powered by NeoAdaptive AI Support' );
$powered_by_show= get_option( 'ecomai_powered_by_show', 0 );
$ecomai_ai_notice_show = (int) get_option( 'ecomai_ai_notice_show', 1 );
$ecomai_ai_notice_text = (string) get_option( 'ecomai_ai_notice_text', '' );
// Footer text color (manual override; empty = dynamic luminance default).
$footer_text_color = get_option( 'ecomai_footer_text_color', '' );
$bot_name       = get_option( 'ecomai_bot_name', 'Aria' );
$welcome_msg    = ECOMAI_Core::customer_text( 'ecomai_welcome_message' );

// Colours of the dashboard charts.
$chart_trend_positive    = get_option( 'ecomai_chart_trend_positive_color', '#6366f1' );
$chart_trend_escalation  = get_option( 'ecomai_chart_trend_escalation_color', '#f43f5e' );
$chart_hourly_default    = array( '#c7d2fe', '#a5b4fc', '#818cf8', '#6366f1', '#4f46e5' );
$chart_hourly_raw        = get_option( 'ecomai_chart_heatmap_hourly_colors', wp_json_encode( $chart_hourly_default ) );
$chart_hourly            = is_array( $chart_hourly_raw ) ? $chart_hourly_raw : json_decode( $chart_hourly_raw, true );
if ( ! is_array( $chart_hourly ) || count( $chart_hourly ) !== 5 ) {
	$chart_hourly = $chart_hourly_default;
}

// Six chart presets: a trend pair and a 5-step hourly scale each. Used by the preset
// buttons in the Charts card to set every color in one click.
$chart_presets = array(
	'minimal' => array(
		'label'              => __( 'Minimal', 'neoadaptive-ai-support' ),
		'desc'               => __( 'Clean grayscale + soft accent', 'neoadaptive-ai-support' ),
		'trend_positive'     => '#374151',
		'trend_escalation'   => '#9ca3af',
		'heatmap_hourly'     => array( '#f3f4f6', '#e5e7eb', '#d1d5db', '#9ca3af', '#4b5563' ),
	),
	'vibrant' => array(
		'label'              => __( 'Vibrant', 'neoadaptive-ai-support' ),
		'desc'               => __( 'Indigo & rose, bold contrast', 'neoadaptive-ai-support' ),
		'trend_positive'     => '#6366f1',
		'trend_escalation'   => '#f43f5e',
		'heatmap_hourly'     => array( '#c7d2fe', '#a5b4fc', '#818cf8', '#6366f1', '#4f46e5' ),
	),
	'corporate' => array(
		'label'              => __( 'Corporate', 'neoadaptive-ai-support' ),
		'desc'               => __( 'Navy & steel, business friendly', 'neoadaptive-ai-support' ),
		'trend_positive'     => '#1e3a8a',
		'trend_escalation'   => '#b91c1c',
		'heatmap_hourly'     => array( '#dbeafe', '#bfdbfe', '#60a5fa', '#2563eb', '#1e40af' ),
	),
	'dark-gold' => array(
		'label'              => __( 'Dark Gold', 'neoadaptive-ai-support' ),
		'desc'               => __( 'Amber on slate', 'neoadaptive-ai-support' ),
		'trend_positive'     => '#f59e0b',
		'trend_escalation'   => '#ef4444',
		'heatmap_hourly'     => array( '#fef3c7', '#fde68a', '#fbbf24', '#f59e0b', '#b45309' ),
	),
	'warm' => array(
		'label'              => __( 'Warm', 'neoadaptive-ai-support' ),
		'desc'               => __( 'Coral & peach, friendly tones', 'neoadaptive-ai-support' ),
		'trend_positive'     => '#fb923c',
		'trend_escalation'   => '#dc2626',
		'heatmap_hourly'     => array( '#fed7aa', '#fdba74', '#fb923c', '#ea580c', '#9a3412' ),
	),
	'tech' => array(
		'label'              => __( 'Tech', 'neoadaptive-ai-support' ),
		'desc'               => __( 'Cyan & teal, modern accents', 'neoadaptive-ai-support' ),
		'trend_positive'     => '#06b6d4',
		'trend_escalation'   => '#f43f5e',
		'heatmap_hourly'     => array( '#cffafe', '#a5f3fc', '#22d3ee', '#06b6d4', '#0e7490' ),
	),
);

/**
 * The chart presets. Each one may carry more colours, by the `data-chart-key` of their inputs
 * (a hex colour, or a list of them for a scale).
 *
 * @param array $chart_presets Preset slug => label, desc and colours.
 */
$chart_presets = (array) apply_filters( 'ecomai_chart_presets', $chart_presets );

// Built-in design presets (matching your 6 starter themes).
$presets = array(
	'minimal' => array(
		'label'          => __( 'Minimal', 'neoadaptive-ai-support' ),
		'desc'           => __( 'Clean white, subtle shadow', 'neoadaptive-ai-support' ),
		'primary_color'  => '#111827',
		'secondary_color'=> '#6b7280',
		'bg_color'       => '#ffffff',
		'text_color'     => '#111827',
		'border_radius'  => 'rounded',
		'animation'      => 'fade',
		'theme'          => 'custom',
	),
	'vibrant' => array(
		'label'          => __( 'Vibrant', 'neoadaptive-ai-support' ),
		'desc'           => __( 'Indigo → purple gradient, bold', 'neoadaptive-ai-support' ),
		'primary_color'  => '#6366f1',
		'secondary_color'=> '#8b5cf6',
		'bg_color'       => '#ffffff',
		'text_color'     => '#1f2937',
		'border_radius'  => 'pill',
		'animation'      => 'slide',
		'theme'          => 'custom',
	),
	'corporate' => array(
		'label'          => __( 'Corporate', 'neoadaptive-ai-support' ),
		'desc'           => __( 'Navy, conservative, subtle', 'neoadaptive-ai-support' ),
		'primary_color'  => '#1e3a8a',
		'secondary_color'=> '#3b82f6',
		'bg_color'       => '#ffffff',
		'text_color'     => '#1f2937',
		'border_radius'  => 'square',
		'animation'      => 'fade',
		'theme'          => 'custom',
	),
	'dark-gold' => array(
		'label'          => __( 'Dark Gold', 'neoadaptive-ai-support' ),
		'desc'           => __( 'Black and gold', 'neoadaptive-ai-support' ),
		'primary_color'  => '#f59e0b',
		'secondary_color'=> '#d97706',
		'bg_color'       => '#0f172a',
		'text_color'     => '#f8fafc',
		'border_radius'  => 'rounded',
		'animation'      => 'fade',
		'theme'          => 'custom',
	),
	'warm' => array(
		'label'          => __( 'Warm', 'neoadaptive-ai-support' ),
		'desc'           => __( 'Coral / peach, friendly', 'neoadaptive-ai-support' ),
		'primary_color'  => '#f43f5e',
		'secondary_color'=> '#fb923c',
		'bg_color'       => '#fffbeb',
		'text_color'     => '#451a03',
		'border_radius'  => 'pill',
		'animation'      => 'bounce',
		'theme'          => 'custom',
	),
	'tech' => array(
		'label'          => __( 'Tech', 'neoadaptive-ai-support' ),
		'desc'           => __( 'Cyan accents, modern', 'neoadaptive-ai-support' ),
		'primary_color'  => '#06b6d4',
		'secondary_color'=> '#0891b2',
		'bg_color'       => '#ffffff',
		'text_color'     => '#0c4a6e',
		'border_radius'  => 'rounded',
		'animation'      => 'slide',
		'theme'          => 'custom',
	),
);
?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-settings-style-next', 'admin/assets/views/settings-next.css' ); ?>
<div class="ecomai-stn ecomai-stn-settings-design" id="ecomai-st">
<div class="ecomai-view-header">
	<div>
		<h1><?php esc_html_e( 'Design', 'neoadaptive-ai-support' ); ?></h1>
		<p class="ecomai-subtitle"><?php esc_html_e( 'Customise the chat widget appearance. Changes preview in real time — click Save to publish.', 'neoadaptive-ai-support' ); ?></p>
	</div>
	<div class="ecomai-header-actions">
		<!-- Auto-save status indicator: hidden by default, shows "Saving…" during
		     an auto-save and "✓ Saved" briefly after it. -->
		<span id="ecomai-autosave-status" class="ecomai-autosave-status" aria-live="polite" style="display:none;"></span>
		<button class="ecomai-btn ecomai-btn-ghost" id="ecomai-revert-design" title="<?php esc_attr_e( 'Revert any unsaved changes', 'neoadaptive-ai-support' ); ?>"><?php esc_html_e( 'Revert Changes', 'neoadaptive-ai-support' ); ?></button>
		<button class="ecomai-btn ecomai-btn-primary ecomai-save-btn" id="ecomai-save-design-settings" data-form="ecomai-design-settings-form" data-label="Save Settings"><?php esc_html_e( 'Save Settings', 'neoadaptive-ai-support' ); ?></button>
	</div>
</div>

<!-- Top-level tabs for the Design page (Widget Design vs. Charts customization). -->
<div class="ecomai-design-section-tabs" role="tablist">
	<button type="button" class="ecomai-design-section-tab active" data-target="widget-design" role="tab" aria-selected="true"><?php esc_html_e( 'Widget Design', 'neoadaptive-ai-support' ); ?></button>
	<button type="button" class="ecomai-design-section-tab" data-target="charts" role="tab" aria-selected="false"><?php esc_html_e( 'Charts', 'neoadaptive-ai-support' ); ?></button>
</div>

<div class="ecomai-design-section" data-section="widget-design">
<div class="ecomai-design-layout">
	<!-- Settings Panel -->
	<div class="ecomai-design-settings">
		<form id="ecomai-design-settings-form" data-section="design">
			<!-- ================= PRESETS ================= -->
			<div class="ecomai-card ecomai-mb-24">
				<div class="ecomai-card-header">
					<h2><?php esc_html_e( 'Design Presets', 'neoadaptive-ai-support' ); ?></h2>
					<span class="ecomai-card-hint"><?php esc_html_e( 'Click any preset to apply it instantly. You can still fine-tune colors below.', 'neoadaptive-ai-support' ); ?></span>
				</div>
				<div class="ecomai-card-body">
					<div class="ecomai-preset-grid">
						<?php foreach ( $presets as $key => $p ) : ?>
							<?php
							$preset_json = wp_json_encode( array(
								'primary_color'   => $p['primary_color'],
								'secondary_color' => $p['secondary_color'],
								'bg_color'        => $p['bg_color'],
								'text_color'      => $p['text_color'],
								'border_radius'   => $p['border_radius'],
								'animation'       => $p['animation'],
								'theme'           => $p['theme'],
							) );
							?>
							<button type="button" class="ecomai-preset-card" data-preset="<?php echo esc_attr( $preset_json ); ?>" title="<?php echo esc_attr( $p['desc'] ); ?>">
								<div class="ecomai-preset-swatch" style="background: <?php echo esc_attr( $p['bg_color'] ); ?>;">
									<span class="ecomai-preset-dot ecomai-preset-dot-1" style="background: <?php echo esc_attr( $p['primary_color'] ); ?>;"></span>
									<span class="ecomai-preset-dot ecomai-preset-dot-2" style="background: <?php echo esc_attr( $p['secondary_color'] ); ?>;"></span>
									<span class="ecomai-preset-bubble" style="background: linear-gradient(135deg, <?php echo esc_attr( $p['primary_color'] ); ?>, <?php echo esc_attr( $p['secondary_color'] ); ?>);"></span>
								</div>
								<div class="ecomai-preset-label">
									<strong><?php echo esc_html( $p['label'] ); ?></strong>
									<span><?php echo esc_html( $p['desc'] ); ?></span>
								</div>
							</button>
						<?php endforeach; ?>
					</div>
				</div>
			</div>

			<!-- ================= WIDGET POSITION ================= -->
			<div class="ecomai-card ecomai-mb-24">
				<div class="ecomai-card-header"><h2><?php esc_html_e( 'Widget Position', 'neoadaptive-ai-support' ); ?></h2></div>
				<div class="ecomai-card-body">
					<div class="ecomai-position-cards">
						<label class="ecomai-position-card <?php echo $position === 'bottom-right' ? 'selected' : ''; ?>">
							<input type="radio" name="settings[ecomai_widget_position]" value="bottom-right" <?php checked( $position, 'bottom-right' ); ?>>
							<div class="ecomai-position-preview">
								<div class="ecomai-pos-dot ecomai-pos-br"></div>
							</div>
							<span><?php esc_html_e( 'Bottom Right', 'neoadaptive-ai-support' ); ?></span>
						</label>
						<label class="ecomai-position-card <?php echo $position === 'bottom-left' ? 'selected' : ''; ?>">
							<input type="radio" name="settings[ecomai_widget_position]" value="bottom-left" <?php checked( $position, 'bottom-left' ); ?>>
							<div class="ecomai-position-preview">
								<div class="ecomai-pos-dot ecomai-pos-bl"></div>
							</div>
							<span><?php esc_html_e( 'Bottom Left', 'neoadaptive-ai-support' ); ?></span>
						</label>
					</div>
				</div>
			</div>

			<!-- ================= THEME & COLORS ================= -->
			<div class="ecomai-card ecomai-mb-24">
				<div class="ecomai-card-header">
					<h2><?php esc_html_e( 'Theme & Colors', 'neoadaptive-ai-support' ); ?></h2>
					<span class="ecomai-card-hint"><?php esc_html_e( 'Pick a base theme, then tune your brand colors.', 'neoadaptive-ai-support' ); ?></span>
				</div>
				<div class="ecomai-card-body">
					<div class="ecomai-theme-tabs">
						<button type="button" class="ecomai-theme-tab <?php echo $theme === 'light' ? 'active' : ''; ?>" data-theme="light"><?php esc_html_e( 'Light', 'neoadaptive-ai-support' ); ?></button>
						<button type="button" class="ecomai-theme-tab <?php echo $theme === 'dark' ? 'active' : ''; ?>" data-theme="dark"><?php esc_html_e( 'Dark', 'neoadaptive-ai-support' ); ?></button>
						<button type="button" class="ecomai-theme-tab <?php echo $theme === 'auto' ? 'active' : ''; ?>" data-theme="auto"><?php esc_html_e( 'System', 'neoadaptive-ai-support' ); ?></button>
						<button type="button" class="ecomai-theme-tab <?php echo $theme === 'custom' ? 'active' : ''; ?>" data-theme="custom"><?php esc_html_e( 'Custom', 'neoadaptive-ai-support' ); ?></button>
					</div>
					<input type="hidden" name="settings[ecomai_theme]" id="ecomai-theme-value" value="<?php echo esc_attr( $theme ); ?>">

					<!-- Colors: always visible. Light/Dark/System ignore these; Custom uses them. -->
					<div class="ecomai-mt-16">
						<div class="ecomai-form-grid ecomai-form-grid-2">
							<div class="ecomai-form-row">
								<label class="ecomai-label"><?php esc_html_e( 'Primary Color', 'neoadaptive-ai-support' ); ?> <span class="ecomai-help-inline"><?php esc_html_e( '(header, send button)', 'neoadaptive-ai-support' ); ?></span></label>
								<div class="ecomai-color-picker-wrap">
									<input type="color" name="settings[ecomai_primary_color]" id="ecomai-primary-color" value="<?php echo esc_attr( $primary_color ); ?>" class="ecomai-color-picker">
									<input type="text" class="ecomai-color-text" data-for="ecomai-primary-color" value="<?php echo esc_attr( $primary_color ); ?>" maxlength="7">
									<span class="ecomai-contrast-badge" data-fg="ecomai-primary-color" data-ink="auto" title="<?php esc_attr_e( 'Contrast of the text the chat writes on this color (WCAG): white, or dark on a light color. 4.5:1 is advised for small text, 3:1 for large text and icons.', 'neoadaptive-ai-support' ); ?>">…</span>
								</div>
							</div>
							<div class="ecomai-form-row">
								<label class="ecomai-label"><?php esc_html_e( 'Secondary Color', 'neoadaptive-ai-support' ); ?> <span class="ecomai-help-inline"><?php esc_html_e( '(gradients, accents)', 'neoadaptive-ai-support' ); ?></span></label>
								<div class="ecomai-color-picker-wrap">
									<input type="color" name="settings[ecomai_secondary_color]" id="ecomai-secondary-color" value="<?php echo esc_attr( $secondary_color ); ?>" class="ecomai-color-picker">
									<input type="text" class="ecomai-color-text" data-for="ecomai-secondary-color" value="<?php echo esc_attr( $secondary_color ); ?>" maxlength="7">
								</div>
							</div>
							<div class="ecomai-form-row">
								<label class="ecomai-label"><?php esc_html_e( 'Background Color', 'neoadaptive-ai-support' ); ?> <span class="ecomai-help-inline"><?php esc_html_e( '(widget panel bg)', 'neoadaptive-ai-support' ); ?></span></label>
								<div class="ecomai-color-picker-wrap">
									<input type="color" name="settings[ecomai_bg_color]" id="ecomai-bg-color" value="<?php echo esc_attr( $bg_color ); ?>" class="ecomai-color-picker">
									<input type="text" class="ecomai-color-text" data-for="ecomai-bg-color" value="<?php echo esc_attr( $bg_color ); ?>" maxlength="7">
								</div>
							</div>
							<div class="ecomai-form-row">
								<label class="ecomai-label"><?php esc_html_e( 'Text Color', 'neoadaptive-ai-support' ); ?> <span class="ecomai-help-inline"><?php esc_html_e( '(message text)', 'neoadaptive-ai-support' ); ?></span></label>
								<div class="ecomai-color-picker-wrap">
									<input type="color" name="settings[ecomai_text_color]" id="ecomai-text-color" value="<?php echo esc_attr( $text_color ); ?>" class="ecomai-color-picker">
									<input type="text" class="ecomai-color-text" data-for="ecomai-text-color" value="<?php echo esc_attr( $text_color ); ?>" maxlength="7">
									<span class="ecomai-contrast-badge" data-fg="ecomai-text-color" data-bg="ecomai-bg-color" title="<?php esc_attr_e( 'Text vs background contrast (WCAG)', 'neoadaptive-ai-support' ); ?>">…</span>
								</div>
							</div>
						</div>
						<p class="ecomai-help ecomai-mt-8" id="ecomai-theme-color-note" style="<?php echo $theme !== 'custom' ? '' : 'display:none;'; ?>">
							<?php esc_html_e( 'These colors are only applied when the theme is set to Custom. Switch to Custom above to use them.', 'neoadaptive-ai-support' ); ?>
						</p>
					</div>
				</div>
			</div>

			<!-- ================= TYPOGRAPHY & SHAPE ================= -->
			<div class="ecomai-card ecomai-mb-24">
				<div class="ecomai-card-header"><h2><?php esc_html_e( 'Typography & Shape', 'neoadaptive-ai-support' ); ?></h2></div>
				<div class="ecomai-card-body">
					<div class="ecomai-form-row">
						<label class="ecomai-label"><?php esc_html_e( 'Font Family', 'neoadaptive-ai-support' ); ?></label>
						<input type="text" name="settings[ecomai_font_family]" value="<?php echo esc_attr( $font_family ); ?>" class="ecomai-input" placeholder="system-ui">
						<p class="ecomai-help"><?php esc_html_e( 'Leave "system-ui" to use each visitor\'s own system font (nothing is fetched). Or enter a Google Font name (e.g. Inter, Roboto, Open Sans): the font is then loaded from Google Fonts for every visitor.', 'neoadaptive-ai-support' ); ?></p>
					</div>
					<div class="ecomai-form-row">
						<label class="ecomai-label"><?php esc_html_e( 'Border Radius', 'neoadaptive-ai-support' ); ?></label>
						<div class="ecomai-radio-pills">
							<label class="ecomai-radio-pill <?php echo $border_radius === 'square' ? 'selected' : ''; ?>">
								<input type="radio" name="settings[ecomai_border_radius]" value="square" <?php checked( $border_radius, 'square' ); ?>> <?php esc_html_e( 'Square', 'neoadaptive-ai-support' ); ?>
							</label>
							<label class="ecomai-radio-pill <?php echo $border_radius === 'rounded' ? 'selected' : ''; ?>">
								<input type="radio" name="settings[ecomai_border_radius]" value="rounded" <?php checked( $border_radius, 'rounded' ); ?>> <?php esc_html_e( 'Rounded', 'neoadaptive-ai-support' ); ?>
							</label>
							<label class="ecomai-radio-pill <?php echo $border_radius === 'pill' ? 'selected' : ''; ?>">
								<input type="radio" name="settings[ecomai_border_radius]" value="pill" <?php checked( $border_radius, 'pill' ); ?>> <?php esc_html_e( 'Pill', 'neoadaptive-ai-support' ); ?>
							</label>
						</div>
					</div>
				</div>
			</div>

			<!-- ================= DIMENSIONS ================= -->
			<div class="ecomai-card ecomai-mb-24">
				<div class="ecomai-card-header"><h2><?php esc_html_e( 'Dimensions', 'neoadaptive-ai-support' ); ?></h2></div>
				<div class="ecomai-card-body">
					<div class="ecomai-form-grid">
						<div class="ecomai-form-row">
							<label class="ecomai-label"><?php esc_html_e( 'Widget Width (px)', 'neoadaptive-ai-support' ); ?></label>
							<input type="number" name="settings[ecomai_widget_width]" value="<?php echo esc_attr( $widget_width ); ?>" min="280" max="600" class="ecomai-input ecomai-input-sm">
						</div>
						<div class="ecomai-form-row">
							<label class="ecomai-label"><?php esc_html_e( 'Widget Height (px)', 'neoadaptive-ai-support' ); ?></label>
							<input type="number" name="settings[ecomai_widget_height]" value="<?php echo esc_attr( $widget_height ); ?>" min="300" max="900" class="ecomai-input ecomai-input-sm">
						</div>
					</div>
				</div>
			</div>

			<!-- ================= ANIMATION ================= -->
			<div class="ecomai-card ecomai-mb-24">
				<div class="ecomai-card-header"><h2><?php esc_html_e( 'Animation', 'neoadaptive-ai-support' ); ?></h2></div>
				<div class="ecomai-card-body">
					<div class="ecomai-radio-pills">
						<label class="ecomai-radio-pill <?php echo $animation === 'slide' ? 'selected' : ''; ?>">
							<input type="radio" name="settings[ecomai_animation]" value="slide" <?php checked( $animation, 'slide' ); ?>> <?php esc_html_e( 'Slide Up', 'neoadaptive-ai-support' ); ?>
						</label>
						<label class="ecomai-radio-pill <?php echo $animation === 'fade' ? 'selected' : ''; ?>">
							<input type="radio" name="settings[ecomai_animation]" value="fade" <?php checked( $animation, 'fade' ); ?>> <?php esc_html_e( 'Fade', 'neoadaptive-ai-support' ); ?>
						</label>
						<label class="ecomai-radio-pill <?php echo $animation === 'bounce' ? 'selected' : ''; ?>">
							<input type="radio" name="settings[ecomai_animation]" value="bounce" <?php checked( $animation, 'bounce' ); ?>> <?php esc_html_e( 'Bounce', 'neoadaptive-ai-support' ); ?>
						</label>
					</div>
				</div>
			</div>

			<!-- ================= AVATAR ================= -->
			<div class="ecomai-card ecomai-mb-24">
				<div class="ecomai-card-header"><h2><?php esc_html_e( 'Avatar', 'neoadaptive-ai-support' ); ?></h2></div>
				<div class="ecomai-card-body">
					<div class="ecomai-radio-pills ecomai-mb-16">
						<label class="ecomai-radio-pill <?php echo $avatar_type === 'initials' ? 'selected' : ''; ?>">
							<input type="radio" name="settings[ecomai_avatar_type]" value="initials" <?php checked( $avatar_type, 'initials' ); ?>> <?php esc_html_e( 'Initials', 'neoadaptive-ai-support' ); ?>
						</label>
						<label class="ecomai-radio-pill <?php echo ( $avatar_type === 'image' ) ? 'selected' : ''; ?>">
							<input type="radio" name="settings[ecomai_avatar_type]" value="image" <?php checked( $avatar_type, 'image' ); ?>> <?php esc_html_e( 'Custom Image', 'neoadaptive-ai-support' ); ?>
						</label>
					</div>
					<div id="ecomai-avatar-initials-row" class="<?php echo $avatar_type !== 'initials' ? 'ecomai-hidden' : ''; ?>">
						<label class="ecomai-label"><?php esc_html_e( 'Initials (1–2 characters)', 'neoadaptive-ai-support' ); ?></label>
						<input type="text" name="settings[ecomai_avatar_initials]" id="ecomai-avatar-initials-input" value="<?php echo esc_attr( $avatar_initials ); ?>" class="ecomai-input ecomai-input-xs" maxlength="2">
					</div>
					<div id="ecomai-avatar-image-row" class="<?php echo ( $avatar_type !== 'image' ) ? 'ecomai-hidden' : ''; ?>">
						<label class="ecomai-label"><?php esc_html_e( 'Avatar Image', 'neoadaptive-ai-support' ); ?></label>
						<div class="ecomai-avatar-picker">
							<div class="ecomai-avatar-thumb<?php echo empty( $avatar_url ) ? ' ecomai-avatar-thumb--empty' : ''; ?>" id="ecomai-avatar-thumb">
								<?php if ( ! empty( $avatar_url ) ) : ?>
									<img src="<?php echo esc_url( $avatar_url ); ?>" alt="<?php esc_attr_e( 'Avatar preview', 'neoadaptive-ai-support' ); ?>">
								<?php else : ?>
									<span class="ecomai-avatar-thumb-placeholder" aria-hidden="true">🖼</span>
								<?php endif; ?>
							</div>
							<div class="ecomai-avatar-picker-controls">
								<input type="url" name="settings[ecomai_avatar_url]" id="ecomai-avatar-url-input" value="<?php echo esc_attr( $avatar_url ); ?>" class="ecomai-input" placeholder="https://example.com/avatar.png">
								<div class="ecomai-avatar-picker-buttons">
									<button type="button" class="ecomai-btn ecomai-btn-secondary" id="ecomai-avatar-pick-media"><?php esc_html_e( 'Choose from Media Library', 'neoadaptive-ai-support' ); ?></button>
									<button type="button" class="ecomai-btn ecomai-btn-ghost ecomai-btn-xs <?php echo empty( $avatar_url ) ? 'ecomai-hidden' : ''; ?>" id="ecomai-avatar-clear"><?php esc_html_e( 'Clear', 'neoadaptive-ai-support' ); ?></button>
								</div>
								<p class="ecomai-help"><?php esc_html_e( 'Pick an image from the WordPress Media Library, or paste an absolute URL. Square images render best (display is 32×32).', 'neoadaptive-ai-support' ); ?></p>
							</div>
						</div>
					</div>
				</div>
			</div>

			<!-- ================= FOOTER ================= -->
			<div class="ecomai-card ecomai-mb-24">
				<div class="ecomai-card-header"><h2><?php esc_html_e( 'Footer', 'neoadaptive-ai-support' ); ?></h2></div>
				<div class="ecomai-card-body">
					<div class="ecomai-toggle-item ecomai-mb-16">
						<div class="ecomai-toggle-info">
							<strong><?php esc_html_e( 'Tell visitors they are chatting with an AI', 'neoadaptive-ai-support' ); ?></strong>
							<p class="ecomai-help"><?php esc_html_e( 'A short line under the chat. In the European Union the AI Act (Article 50) has required it since 2 August 2026, unless your chat already makes it obvious.', 'neoadaptive-ai-support' ); ?></p>
						</div>
						<div style="display:flex;align-items:center;gap:12px;">
							<label class="ecomai-toggle">
								<input type="checkbox" id="ecomai-design-ai-notice-show" class="ecomai-auto-toggle" name="settings[ecomai_ai_notice_show]" value="1" <?php checked( $ecomai_ai_notice_show, 1 ); ?>>
								<span class="ecomai-toggle-slider"></span>
							</label>
							<span class="ecomai-design-ai-notice-show-status-text" style="font-size:12px;font-weight:500;min-width:80px;display:flex;align-items:center;gap:6px;">
								<?php if ( $ecomai_ai_notice_show ) : ?>
									<span style="color:#10b981;font-size:16px;">🟢</span><span style="color:#10b981;"><?php esc_html_e( 'On', 'neoadaptive-ai-support' ); ?></span>
								<?php else : ?>
									<span style="color:#ef4444;font-size:16px;">🔴</span><span style="color:#ef4444;"><?php esc_html_e( 'Off', 'neoadaptive-ai-support' ); ?></span>
								<?php endif; ?>
							</span>
						</div>
					</div>
					<div class="ecomai-form-row ecomai-mb-24">
						<label class="ecomai-label" for="ecomai-design-ai-notice-text"><?php esc_html_e( 'AI notice text', 'neoadaptive-ai-support' ); ?></label>
						<input type="text" id="ecomai-design-ai-notice-text" name="settings[ecomai_ai_notice_text]" value="<?php echo esc_attr( $ecomai_ai_notice_text ); ?>" class="ecomai-input" placeholder="<?php echo esc_attr( ECOMAI_Chat_Widget::default_ai_notice() ); ?>" maxlength="200" data-default="<?php echo esc_attr( ECOMAI_Chat_Widget::default_ai_notice() ); ?>">
						<p class="ecomai-help" style="margin-top: 6px;"><?php esc_html_e( 'Leave empty to use the default sentence, shown in each visitor\'s language.', 'neoadaptive-ai-support' ); ?></p>
					</div>
					<div class="ecomai-toggle-item ecomai-mb-16">
						<div class="ecomai-toggle-info">
							<strong>
								<?php esc_html_e( 'Show "Powered by" Text', 'neoadaptive-ai-support' ); ?>
							</strong>
						</div>
						<!-- Auto-save toggle. -->
						<div style="display:flex;align-items:center;gap:12px;">
							<label class="ecomai-toggle">
								<input type="checkbox" id="ecomai-design-powered-by-show" class="ecomai-auto-toggle" name="settings[ecomai_powered_by_show]" value="1" <?php checked( $powered_by_show, 1 ); ?>>
								<span class="ecomai-toggle-slider"></span>
							</label>
							<span class="ecomai-design-powered-by-show-status-text" style="font-size:12px;font-weight:500;min-width:80px;display:flex;align-items:center;gap:6px;">
								<?php if ( $powered_by_show ) : ?>
									<span style="color:#10b981;font-size:16px;">🟢</span><span style="color:#10b981;"><?php esc_html_e( 'On', 'neoadaptive-ai-support' ); ?></span>
								<?php else : ?>
									<span style="color:#ef4444;font-size:16px;">🔴</span><span style="color:#ef4444;"><?php esc_html_e( 'Off', 'neoadaptive-ai-support' ); ?></span>
								<?php endif; ?>
							</span>
						</div>
					</div>
					<div class="ecomai-form-row">
						<label class="ecomai-label">
							<?php esc_html_e( '"Powered by" Text', 'neoadaptive-ai-support' ); ?>
						</label>
						<input type="text" name="settings[ecomai_powered_by_text]" value="<?php echo esc_attr( $powered_by_text ); ?>" class="ecomai-input">
						<!-- v2.7.2 — HTML allowed for adding a link to the admin's own site. -->
						<p class="ecomai-help" style="margin-top: 6px;">
							<?php
							printf(
								/* translators: 1: example HTML snippet showing how to add a link, 2: list of allowed HTML tags */
								esc_html__( 'You can add a link with simple HTML, e.g. %1$s. Allowed tags: %2$s.', 'neoadaptive-ai-support' ),
								'<code>&lt;a href="https://example.com" target="_blank"&gt;Your Brand&lt;/a&gt;</code>',
								'<code>&lt;a&gt; &lt;strong&gt; &lt;em&gt; &lt;br&gt; &lt;span&gt;</code>'
							);
							?>
						</p>
					</div>

					<!-- Footer Text Color manual override.
					     Default empty = dynamic contrast-aware color computed at
					     render time from the configured Background Color (light
					     bg → subtle dark text; dark bg → subtle light text).
					     Pick a hex value to override with a specific brand color.
					     -->
					<div class="ecomai-form-row" style="margin-top: 12px;">
						<label class="ecomai-label" for="ecomai-footer-text-color">
							<?php esc_html_e( 'Footer Text Color', 'neoadaptive-ai-support' ); ?>
						</label>
						<div style="display: flex; gap: 8px; align-items: center;">
							<input type="color" id="ecomai-footer-text-color-picker" value="<?php echo esc_attr( $footer_text_color ?: '#6b7280' ); ?>" style="width: 48px; height: 36px; padding: 0; border: 1px solid var(--ecomai-gray-300, #d1d5db); border-radius: 4px; cursor: pointer; flex-shrink: 0;">
							<input type="text" id="ecomai-footer-text-color" name="settings[ecomai_footer_text_color]" value="<?php echo esc_attr( $footer_text_color ); ?>" class="ecomai-input" placeholder="<?php esc_attr_e( '— Auto contrast-aware —', 'neoadaptive-ai-support' ); ?>" maxlength="7" style="flex: 1; font-family: monospace;">
							<button type="button" class="ecomai-btn ecomai-btn-ghost ecomai-btn-xs" id="ecomai-footer-text-color-clear" title="<?php esc_attr_e( 'Clear (use auto contrast-aware default)', 'neoadaptive-ai-support' ); ?>" style="flex-shrink: 0;">×</button>
						</div>
						<p class="ecomai-help" style="margin-top: 6px;">
							<?php esc_html_e( 'Leave empty for an automatic contrast-aware footer text color (computed from the Background Color so it stays readable on both light and dark backgrounds). Pick a hex color to override with your own brand color.', 'neoadaptive-ai-support' ); ?>
						</p>
					</div>
				</div>
			</div>
		</form>
	</div>

	<!-- ================= LIVE PREVIEW ================= -->
	<div class="ecomai-design-preview-panel">
		<div class="ecomai-preview-sticky">
			<div class="ecomai-preview-header">
				<span><?php esc_html_e( 'Live Preview', 'neoadaptive-ai-support' ); ?></span>
				<div class="ecomai-preview-device-toggle" role="tablist">
					<button type="button" class="ecomai-device-btn active" data-device="desktop" title="<?php esc_attr_e( 'Desktop', 'neoadaptive-ai-support' ); ?>">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
					</button>
					<button type="button" class="ecomai-device-btn" data-device="mobile" title="<?php esc_attr_e( 'Mobile', 'neoadaptive-ai-support' ); ?>">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12" y2="18"/></svg>
					</button>
				</div>
			</div>

			<div class="ecomai-preview-state-tabs">
				<button type="button" class="ecomai-state-tab active" data-state="open"><?php esc_html_e( 'Open', 'neoadaptive-ai-support' ); ?></button>
				<button type="button" class="ecomai-state-tab" data-state="closed"><?php esc_html_e( 'Closed (FAB)', 'neoadaptive-ai-support' ); ?></button>
				<button type="button" class="ecomai-state-tab" data-state="typing"><?php esc_html_e( 'Typing', 'neoadaptive-ai-support' ); ?></button>
			</div>

			<div class="ecomai-preview-frame-wrap" id="ecomai-preview-frame" data-device="desktop">
				<!-- Fake site background -->
				<div class="ecomai-preview-site-bg">
					<div class="ecomai-preview-fake-header"></div>
					<div class="ecomai-preview-fake-content">
						<div class="ecomai-preview-fake-line" style="width:70%;"></div>
						<div class="ecomai-preview-fake-line" style="width:50%;"></div>
						<div class="ecomai-preview-fake-card">
							<div class="ecomai-preview-fake-img"></div>
							<div class="ecomai-preview-fake-line" style="width:60%;"></div>
							<div class="ecomai-preview-fake-line" style="width:40%;"></div>
						</div>
					</div>

					<!-- The fake chat widget that updates in real time -->
					<div class="ecomai-fake-widget" id="ecomai-fake-widget" data-position="<?php echo esc_attr( $position ); ?>" data-state="open">
						<!-- Open panel -->
						<div class="ecomai-fw-panel">
							<div class="ecomai-fw-header">
								<div class="ecomai-fw-avatar" id="ecomai-fw-avatar"><?php echo esc_html( $avatar_initials ); ?></div>
								<div class="ecomai-fw-header-info">
									<div class="ecomai-fw-bot-name"><?php echo esc_html( $bot_name ); ?></div>
									<div class="ecomai-fw-status"><span class="ecomai-fw-status-dot"></span> <?php esc_html_e( 'Online', 'neoadaptive-ai-support' ); ?></div>
								</div>
								<button type="button" class="ecomai-fw-close" aria-label="Close">×</button>
							</div>
							<div class="ecomai-fw-body">
								<div class="ecomai-fw-msg ecomai-fw-msg-bot">
									<div class="ecomai-fw-bubble"><?php echo esc_html( $welcome_msg ); ?></div>
								</div>
								<div class="ecomai-fw-msg ecomai-fw-msg-user">
									<div class="ecomai-fw-bubble"><?php esc_html_e( 'Do you have this in blue?', 'neoadaptive-ai-support' ); ?></div>
								</div>
								<div class="ecomai-fw-msg ecomai-fw-msg-bot">
									<div class="ecomai-fw-bubble"><?php esc_html_e( 'Yes! Here\'s the blue variant — €29.99.', 'neoadaptive-ai-support' ); ?></div>
									<div class="ecomai-fw-product-card">
										<div class="ecomai-fw-product-img"></div>
										<div class="ecomai-fw-product-info">
											<div class="ecomai-fw-product-name"><?php esc_html_e( 'Sample Product', 'neoadaptive-ai-support' ); ?></div>
											<div class="ecomai-fw-product-price">€29.99</div>
										</div>
									</div>
								</div>
								<div class="ecomai-fw-msg ecomai-fw-msg-bot ecomai-fw-typing-row" style="display:none;">
									<div class="ecomai-fw-bubble ecomai-fw-typing">
										<span></span><span></span><span></span>
									</div>
								</div>
								<div class="ecomai-fw-chips">
									<span class="ecomai-fw-chip"><?php esc_html_e( 'Size guide', 'neoadaptive-ai-support' ); ?></span>
									<span class="ecomai-fw-chip"><?php esc_html_e( 'Shipping info', 'neoadaptive-ai-support' ); ?></span>
								</div>
							</div>
							<div class="ecomai-fw-input-row">
								<input type="text" class="ecomai-fw-input" placeholder="<?php esc_attr_e( 'Type a message…', 'neoadaptive-ai-support' ); ?>" readonly>
								<button type="button" class="ecomai-fw-send" aria-label="Send">
									<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>
								</button>
							</div>
							<div class="ecomai-fw-ai-notice" id="ecomai-fw-ai-notice"<?php echo $ecomai_ai_notice_show ? '' : ' style="display:none"'; ?>><?php echo esc_html( '' !== trim( $ecomai_ai_notice_text ) ? $ecomai_ai_notice_text : ECOMAI_Chat_Widget::default_ai_notice() ); ?></div>
							<?php if ( $powered_by_show ) : ?>
								<?php
								// Render footer with wp_kses + the
								// shared allowlist so admin-saved HTML links
								// (e.g. `<a href="...">Powered by Brand</a>`)
								// render as actual links in the preview, not
								// as escaped raw HTML. Mirrors what the live
								// chat widget does in templates/chat-widget.php.
								// Stored value is already sanitized at save
								// time by ajax_save_settings(), so this
								// re-application is belt-and-braces.
								?>
								<div class="ecomai-fw-powered-by" id="ecomai-fw-powered"><?php echo wp_kses( $powered_by_text, ECOMAI_Chat_Widget::footer_html_allowlist() ); ?></div>
							<?php endif; ?>
						</div>
						<!-- FAB bubble -->
						<button type="button" class="ecomai-fw-fab" aria-label="Open chat" id="ecomai-fw-fab">
							<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
						</button>
					</div>
				</div>
			</div>
			<p class="ecomai-preview-note">
				<?php esc_html_e( 'This is a real-time preview. Click Save Settings to publish.', 'neoadaptive-ai-support' ); ?>
			</p>
		</div>
	</div>
</div>
</div><!-- /.ecomai-design-section[widget-design] -->

<!-- ================= CHARTS SECTION (its own tab) ================= -->
<div class="ecomai-design-section" data-section="charts" style="display:none;">
	<form id="ecomai-chart-colors-form">
		<?php wp_nonce_field( 'ecomai_design_nonce', 'ecomai_chart_colors_nonce' ); ?>
		<!-- ===== Chart Presets card ===== -->
		<div class="ecomai-card ecomai-mb-24">
			<div class="ecomai-card-header">
				<h2><?php esc_html_e( 'Chart Presets', 'neoadaptive-ai-support' ); ?></h2>
				<span class="ecomai-card-hint"><?php esc_html_e( 'Click a preset to fill every chart color at once. You can fine-tune each section below.', 'neoadaptive-ai-support' ); ?></span>
			</div>
			<div class="ecomai-card-body">
				<div class="ecomai-chart-preset-grid">
					<?php foreach ( $chart_presets as $key => $cp ) :
						$cp_json = wp_json_encode( array_diff_key( $cp, array( 'label' => 1, 'desc' => 1 ) ) );
					?>
						<button type="button" class="ecomai-chart-preset-card" data-chart-preset="<?php echo esc_attr( $cp_json ); ?>" title="<?php echo esc_attr( $cp['desc'] ); ?>">
							<div class="ecomai-chart-preset-bars">
								<span style="background: linear-gradient(135deg, <?php echo esc_attr( $cp['trend_positive'] ); ?>, <?php echo esc_attr( $cp['trend_escalation'] ); ?>);"></span>
							</div>
							<div class="ecomai-chart-preset-scale">
								<?php foreach ( $cp['heatmap_hourly'] as $c ) : ?>
									<span style="background: <?php echo esc_attr( $c ); ?>;"></span>
								<?php endforeach; ?>
							</div>
							<?php
							/**
							 * More colour swatches of a chart preset button.
							 *
							 * @param array $cp The preset.
							 */
							do_action( 'ecomai_chart_preset_swatches', $cp );
							?>
							<div class="ecomai-chart-preset-label"><?php echo esc_html( $cp['label'] ); ?></div>
						</button>
					<?php endforeach; ?>
				</div>
			</div>
		</div>

		<!-- ===== Dashboard charts ===== -->
		<div class="ecomai-card ecomai-mb-24">
			<div class="ecomai-card-header">
				<h2><?php esc_html_e( 'Dashboard', 'neoadaptive-ai-support' ); ?></h2>
				<span class="ecomai-card-hint"><?php esc_html_e( 'Charts on the main Dashboard page.', 'neoadaptive-ai-support' ); ?></span>
			</div>
			<div class="ecomai-card-body">
				<!-- Subsection: Day Trend Chart -->
				<h3 class="ecomai-chart-subsection-title"><?php esc_html_e( 'Day Trend Chart', 'neoadaptive-ai-support' ); ?></h3>
				<p class="ecomai-help"><?php esc_html_e( 'The two-color bar chart showing daily conversation volume vs escalations.', 'neoadaptive-ai-support' ); ?></p>
				<div class="ecomai-form-grid ecomai-form-grid-2">
					<div class="ecomai-form-row">
						<label class="ecomai-label"><?php esc_html_e( 'Positive (conversations)', 'neoadaptive-ai-support' ); ?></label>
						<div class="ecomai-color-picker-wrap">
							<input type="color" id="ecomai-chart-trend-positive" class="ecomai-color-picker ecomai-chart-color" data-chart-key="trend_positive" data-chart-var="--ecomai-chart-trend-positive" data-default="#6366f1" value="<?php echo esc_attr( $chart_trend_positive ); ?>">
							<input type="text" class="ecomai-color-text" data-for="ecomai-chart-trend-positive" value="<?php echo esc_attr( $chart_trend_positive ); ?>" maxlength="7">
						</div>
					</div>
					<div class="ecomai-form-row">
						<label class="ecomai-label"><?php esc_html_e( 'Escalation (alert)', 'neoadaptive-ai-support' ); ?></label>
						<div class="ecomai-color-picker-wrap">
							<input type="color" id="ecomai-chart-trend-escalation" class="ecomai-color-picker ecomai-chart-color" data-chart-key="trend_escalation" data-chart-var="--ecomai-chart-trend-escalation" data-default="#f43f5e" value="<?php echo esc_attr( $chart_trend_escalation ); ?>">
							<input type="text" class="ecomai-color-text" data-for="ecomai-chart-trend-escalation" value="<?php echo esc_attr( $chart_trend_escalation ); ?>" maxlength="7">
						</div>
					</div>
				</div>

				<hr class="ecomai-chart-subsection-divider" />

				<!-- Subsection: Hourly Chat Heatmap -->
				<h3 class="ecomai-chart-subsection-title"><?php esc_html_e( 'Hourly Chat Heatmap', 'neoadaptive-ai-support' ); ?></h3>
				<p class="ecomai-help"><?php esc_html_e( 'The 5-level intensity scale (light → dark) for the hourly chat activity heatmap.', 'neoadaptive-ai-support' ); ?></p>
				<div class="ecomai-form-grid ecomai-form-grid-5">
					<?php for ( $i = 0; $i < 5; $i++ ) : ?>
						<div class="ecomai-form-row">
							<label class="ecomai-label"><?php
								/* translators: %d is the heatmap intensity level (1-5). */
								echo esc_html( sprintf( __( 'Level %d', 'neoadaptive-ai-support' ), $i + 1 ) );
							?></label>
							<div class="ecomai-color-picker-wrap">
								<input type="color" id="ecomai-chart-heatmap-hourly-<?php echo (int) $i; ?>" class="ecomai-color-picker ecomai-chart-color" data-chart-key="heatmap_hourly" data-chart-index="<?php echo (int) $i; ?>" data-chart-var="--ecomai-chart-heatmap-" data-default="<?php echo esc_attr( $chart_hourly_default[ $i ] ); ?>" value="<?php echo esc_attr( $chart_hourly[ $i ] ); ?>">
								<input type="text" class="ecomai-color-text" data-for="ecomai-chart-heatmap-hourly-<?php echo (int) $i; ?>" value="<?php echo esc_attr( $chart_hourly[ $i ] ); ?>" maxlength="7">
							</div>
						</div>
					<?php endfor; ?>
				</div>

				<!-- Mini-preview row for the Dashboard section. Bars per day-group are
				     stacked (esc on top, conv at bottom), as on the dashboard. -->
				<div class="ecomai-chart-preview-grid ecomai-mt-16">
					<div class="ecomai-chart-preview-card">
						<div class="ecomai-chart-preview-title"><?php esc_html_e( 'Day Trend', 'neoadaptive-ai-support' ); ?></div>
						<div class="ecomai-chart-preview-trend">
							<?php
							// Heights are % of the 80px-tall preview surface. Esc is intentionally
							// smaller than conv to match a typical real-world ratio.
							$trend_demo = array( 35, 60, 45, 75, 55, 50, 70 );
							$esc_demo   = array( 6, 14, 8, 18, 12, 10, 16 );
							for ( $i = 0; $i < 7; $i++ ) :
							?>
								<div class="ecomai-chart-preview-trend-group">
									<!-- esc renders ABOVE conv because flex-direction:column +
									     justify-content:flex-end pushes both to the bottom in DOM order. -->
									<div class="ecomai-chart-preview-trend-bar ecomai-chart-preview-trend-bar--esc" style="height: <?php echo (int) $esc_demo[ $i ]; ?>%; background: var(--ecomai-chart-trend-escalation, #f43f5e);"></div>
									<div class="ecomai-chart-preview-trend-bar ecomai-chart-preview-trend-bar--conv" style="height: <?php echo (int) $trend_demo[ $i ]; ?>%; background: var(--ecomai-chart-trend-positive, #6366f1);"></div>
								</div>
							<?php endfor; ?>
						</div>
					</div>
					<div class="ecomai-chart-preview-card">
						<div class="ecomai-chart-preview-title"><?php esc_html_e( 'Hourly Chat Heatmap', 'neoadaptive-ai-support' ); ?></div>
						<div class="ecomai-chart-preview-scale">
							<?php for ( $i = 1; $i <= 5; $i++ ) : ?>
								<span style="background: var(--ecomai-chart-heatmap-<?php echo (int) $i; ?>, <?php echo esc_attr( $chart_hourly[ $i - 1 ] ); ?>);"></span>
							<?php endfor; ?>
						</div>
					</div>
				</div>
			</div>
		</div>

		<?php
		/**
		 * More cards of chart colours, printed inside the chart colours form. A colour input with
		 * the class `ecomai-chart-color` and the attributes `data-chart-key`, `data-chart-var`
		 * and `data-default` (plus `data-chart-index` for a scale) is previewed and sent with
		 * the form by the screen's script; `ecomai_save_chart_colors_extra` stores it.
		 */
		do_action( 'ecomai_design_chart_cards' );
		?>

		<!-- ===== Footer actions ===== -->
		<div class="ecomai-card ecomai-mb-24">
			<div class="ecomai-card-body">
				<div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
					<button type="submit" class="ecomai-btn ecomai-btn-primary" id="ecomai-save-chart-colors"><?php esc_html_e( 'Save Chart Colors', 'neoadaptive-ai-support' ); ?></button>
					<button type="button" class="ecomai-btn ecomai-btn-ghost" id="ecomai-reset-chart-colors"><?php esc_html_e( 'Reset to Defaults', 'neoadaptive-ai-support' ); ?></button>
					<span class="ecomai-chart-save-status" aria-live="polite" style="margin-left:8px;"></span>
				</div>
			</div>
		</div>
	</form>
</div><!-- /.ecomai-design-section[charts] -->

<?php ECOMAI_Assets::print_style_file( 'ecomai-settings-design-style', 'admin/assets/views/settings-design.css' ); ?>

</div><!-- #ecomai-st -->
<?php ECOMAI_Assets::print_script_file( 'ecomai-settings-design-script-1', 'admin/assets/views/settings-design-1.js' ); ?>

<!-- Auto-save of the Design page: a change inside #ecomai-design-settings-form
     is saved after a short delay, and the status indicator next to the Save
     button shows the result. -->
<?php ECOMAI_Assets::print_script_file( 'ecomai-settings-design-script-2', 'admin/assets/views/settings-design-2.js' ); ?>

<!-- The auto-save status indicator styles live in admin/assets/admin.css
     (.ecomai-autosave-status next to Save Settings). -->

