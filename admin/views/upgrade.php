<?php
/**
 * "Upgrade to Pro" screen — Free build only.
 *
 * Shows the plugin's own menu as it looks with the Pro add-on: the sections Pro
 * adds, and the screens where Pro adds features, each linked by a line to a short
 * explanation. Then the three plans and how to switch. Nothing here is a locked
 * control: the page describes, and links to the pricing page.
 *
 * Included from ECOMAI_Admin::render_view(), so $this is the ECOMAI_Admin instance.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$ecomai_pricing_url = ECOMAI_Edition::PRICING_URL;

/*
 * The menu with Pro, section by section, in the order of the real menu.
 * kind: free = already in this plugin; new = a screen Pro adds; more = Pro adds to this screen.
 */
$ecomai_up_menu = array(
	array(
		'icon'  => '🏠',
		'label' => __( 'Overview', 'neoadaptive-ai-support' ),
		'items' => array(
			array( 'id' => 'dashboard', 'label' => __( 'Dashboard', 'neoadaptive-ai-support' ), 'kind' => 'free' ),
		),
	),
	array(
		'icon'  => '💬',
		'label' => __( 'Inbox', 'neoadaptive-ai-support' ),
		'items' => array(
			array(
				'id'    => 'conversations',
				'label' => __( 'Conversations', 'neoadaptive-ai-support' ),
				'kind'  => 'more',
				'text'  => __( 'A two-line summary of each chat written by AI.', 'neoadaptive-ai-support' ),
			),
			array( 'id' => 'canned', 'label' => __( 'Canned Responses', 'neoadaptive-ai-support' ), 'kind' => 'free' ),
			array(
				'id'    => 'agents',
				'label' => __( 'Agent Management', 'neoadaptive-ai-support' ),
				'kind'  => 'new',
				'text'  => __( 'Your support team in the chat: each person\'s hours and status, conversations shared out in turn, Slack and WhatsApp alerts, and "reply later" by e-mail.', 'neoadaptive-ai-support' ),
			),
		),
	),
	array(
		'icon'  => '🤖',
		'label' => __( 'Automations', 'neoadaptive-ai-support' ),
		'items' => array(
			array(
				'id'    => 'flows',
				'label' => __( 'Flow Builder', 'neoadaptive-ai-support' ),
				'kind'  => 'new',
				'text'  => __( 'Draw guided conversations: questions, conditions, photos and invoices read by AI, e-mails and webhooks. Eight ready-made templates, from warranty claims to returns.', 'neoadaptive-ai-support' ),
			),
			array(
				'id'    => 'cart',
				'label' => __( 'Cart Recovery', 'neoadaptive-ai-support' ),
				'kind'  => 'new',
				'text'  => __( 'Opens the chat when a shopper hesitates or is about to leave a full cart, mentions what is in it, and can offer a discount within the margin you set.', 'neoadaptive-ai-support' ),
			),
			array(
				'id'    => 'leads',
				'label' => __( 'Leads & Emails', 'neoadaptive-ai-support' ),
				'kind'  => 'new',
				'text'  => __( 'Collects e-mail addresses in the chat, and sends review requests and product suggestions after a purchase.', 'neoadaptive-ai-support' ),
			),
			array(
				'id'    => 'ab',
				'label' => __( 'A/B Testing', 'neoadaptive-ai-support' ),
				'kind'  => 'new',
				'text'  => __( 'Tries two welcome messages, tones or triggers side by side and tells you which one brings more sales.', 'neoadaptive-ai-support' ),
			),
		),
	),
	array(
		'icon'  => '📚',
		'label' => __( 'Knowledge', 'neoadaptive-ai-support' ),
		'items' => array(
			array(
				'id'    => 'kb',
				'label' => __( 'Knowledge Base', 'neoadaptive-ai-support' ),
				'kind'  => 'more',
				'text'  => __( 'Google Sheets, Google Docs, Excel files and YouTube videos, refreshed on a schedule, and scanned documents or photos read by AI.', 'neoadaptive-ai-support' ),
			),
			array(
				'id'    => 'support',
				'label' => __( 'Support Bot', 'neoadaptive-ai-support' ),
				'kind'  => 'new',
				'text'  => __( 'An after-sale help page: the customer\'s orders, live delivery updates, returns, damaged or missing parcels, cancellations and invoice resends passed to your team.', 'neoadaptive-ai-support' ),
			),
		),
	),
	array(
		'icon'  => '⚙️',
		'label' => __( 'Settings', 'neoadaptive-ai-support' ),
		'items' => array(
			array(
				'id'    => 'providers',
				'label' => __( 'AI Provider', 'neoadaptive-ai-support' ),
				'kind'  => 'more',
				'text'  => __( 'Six more AI providers (Anthropic, Mistral, Meta Llama, xAI Grok, Alibaba Qwen or your own address) and a backup provider that answers when the first one fails.', 'neoadaptive-ai-support' ),
			),
			array(
				'id'    => 'behavior',
				'label' => __( 'Behavior', 'neoadaptive-ai-support' ),
				'kind'  => 'more',
				'text'  => __( 'Orders found with e-mail and phone, the carrier\'s live updates, and voice messages and photos sent by customers in the chat.', 'neoadaptive-ai-support' ),
			),
			array( 'id' => 'design', 'label' => __( 'Design', 'neoadaptive-ai-support' ), 'kind' => 'free' ),
			array(
				'id'    => 'integrations',
				'label' => __( 'Integrations', 'neoadaptive-ai-support' ),
				'kind'  => 'new',
				'text'  => __( 'Webhooks for Zapier, Make or your CRM, and a daily or weekly e-mail with your numbers.', 'neoadaptive-ai-support' ),
			),
		),
	),
);

$ecomai_up_plans = array(
	array(
		'name'  => __( '1 site', 'neoadaptive-ai-support' ),
		'price' => '$59',
		'sites' => __( 'For one shop', 'neoadaptive-ai-support' ),
	),
	array(
		'name'  => __( '5 sites', 'neoadaptive-ai-support' ),
		'price' => '$129',
		'sites' => __( 'For up to five shops', 'neoadaptive-ai-support' ),
	),
	array(
		'name'  => __( 'Agency', 'neoadaptive-ai-support' ),
		'price' => '$249',
		'sites' => __( 'For all your clients\' shops, no limit', 'neoadaptive-ai-support' ),
	),
);
?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-upgrade-style', 'admin/assets/views/upgrade.css' ); ?>
<div class="ecomai-up">
	<header class="ecomai-up-head">
		<h1><?php esc_html_e( 'What Pro adds to your assistant', 'neoadaptive-ai-support' ); ?></h1>
		<p>
			<?php
			/* translators: %s: edition name, e.g. "Free edition". */
			printf( esc_html__( 'You are using the %s. Pro is a second plugin installed next to this one: your settings, knowledge and conversations stay where they are, and the menu gains the sections below.', 'neoadaptive-ai-support' ), esc_html( ECOMAI_Edition::label() ) );
			?>
		</p>
	</header>

	<section class="ecomai-up-map" aria-label="<?php esc_attr_e( 'The menu with Pro', 'neoadaptive-ai-support' ); ?>">
		<div class="ecomai-up-menu" aria-hidden="true">
			<div class="ecomai-up-menu-title"><?php esc_html_e( 'Your menu with Pro', 'neoadaptive-ai-support' ); ?></div>
			<?php foreach ( $ecomai_up_menu as $ecomai_up_section ) : ?>
				<div class="ecomai-up-menu-section">
					<span aria-hidden="true"><?php echo esc_html( $ecomai_up_section['icon'] ); ?></span>
					<?php echo esc_html( $ecomai_up_section['label'] ); ?>
				</div>
				<?php foreach ( $ecomai_up_section['items'] as $ecomai_up_item ) : ?>
					<div class="ecomai-up-menu-item is-<?php echo esc_attr( $ecomai_up_item['kind'] ); ?>" data-up="<?php echo esc_attr( $ecomai_up_item['id'] ); ?>">
						<span class="ecomai-up-menu-label"><?php echo esc_html( $ecomai_up_item['label'] ); ?></span>
						<?php if ( 'new' === $ecomai_up_item['kind'] ) : ?>
							<span class="ecomai-up-tag"><?php esc_html_e( 'Pro', 'neoadaptive-ai-support' ); ?></span>
						<?php elseif ( 'more' === $ecomai_up_item['kind'] ) : ?>
							<span class="ecomai-up-tag ecomai-up-tag--more">+</span>
						<?php endif; ?>
					</div>
				<?php endforeach; ?>
			<?php endforeach; ?>
			<div class="ecomai-up-legend">
				<span><span class="ecomai-up-tag"><?php esc_html_e( 'Pro', 'neoadaptive-ai-support' ); ?></span> <?php esc_html_e( 'new section', 'neoadaptive-ai-support' ); ?></span>
				<span><span class="ecomai-up-tag ecomai-up-tag--more">+</span> <?php esc_html_e( 'more in a screen you have', 'neoadaptive-ai-support' ); ?></span>
			</div>
		</div>

		<svg class="ecomai-up-lines" aria-hidden="true" focusable="false"></svg>

		<ul class="ecomai-up-list">
			<?php foreach ( $ecomai_up_menu as $ecomai_up_section ) : ?>
				<?php foreach ( $ecomai_up_section['items'] as $ecomai_up_item ) : ?>
					<?php
					if ( 'free' === $ecomai_up_item['kind'] ) {
						continue;
					}
					?>
					<li class="ecomai-up-row is-<?php echo esc_attr( $ecomai_up_item['kind'] ); ?>" data-up="<?php echo esc_attr( $ecomai_up_item['id'] ); ?>" tabindex="0">
						<h2>
							<?php echo esc_html( $ecomai_up_item['label'] ); ?>
							<span class="ecomai-up-kind">
								<?php echo 'new' === $ecomai_up_item['kind'] ? esc_html__( 'New section', 'neoadaptive-ai-support' ) : esc_html__( 'Added to this screen', 'neoadaptive-ai-support' ); ?>
							</span>
						</h2>
						<p><?php echo esc_html( $ecomai_up_item['text'] ); ?></p>
					</li>
				<?php endforeach; ?>
			<?php endforeach; ?>
		</ul>
	</section>

	<section class="ecomai-up-plans" aria-labelledby="ecomai-up-plans-title">
		<h2 id="ecomai-up-plans-title"><?php esc_html_e( 'Choose your plan', 'neoadaptive-ai-support' ); ?></h2>
		<p class="ecomai-up-note"><?php esc_html_e( 'Every plan has every Pro feature, updates and priority support. Only the number of sites changes. Yearly subscription, prices excluding VAT, 30-day money-back guarantee.', 'neoadaptive-ai-support' ); ?></p>
		<div class="ecomai-up-plan-grid">
			<?php foreach ( $ecomai_up_plans as $ecomai_up_plan ) : ?>
				<div class="ecomai-up-plan">
					<div class="ecomai-up-plan-name"><?php echo esc_html( $ecomai_up_plan['name'] ); ?></div>
					<div class="ecomai-up-plan-price"><?php echo esc_html( $ecomai_up_plan['price'] ); ?><span><?php esc_html_e( '/year', 'neoadaptive-ai-support' ); ?></span></div>
					<div class="ecomai-up-plan-sites"><?php echo esc_html( $ecomai_up_plan['sites'] ); ?></div>
					<a class="ecomai-btn ecomai-btn-primary" href="<?php echo esc_url( $ecomai_pricing_url ); ?>" target="_blank" rel="noopener noreferrer">
						<?php
						/* translators: %s: plan name, e.g. "5 sites". */
						printf( esc_html__( 'Get Pro for %s', 'neoadaptive-ai-support' ), esc_html( $ecomai_up_plan['name'] ) );
						?>
					</a>
				</div>
			<?php endforeach; ?>
		</div>
	</section>

	<section class="ecomai-up-steps" aria-labelledby="ecomai-up-steps-title">
		<h2 id="ecomai-up-steps-title"><?php esc_html_e( 'How to switch', 'neoadaptive-ai-support' ); ?></h2>
		<ol>
			<li><?php esc_html_e( 'Buy a plan. Your licence key and the Pro add-on arrive by e-mail and in your account.', 'neoadaptive-ai-support' ); ?></li>
			<li><?php esc_html_e( 'Keep this plugin active. In WordPress, go to Plugins → Add New → Upload Plugin, choose the add-on file, install it and activate it.', 'neoadaptive-ai-support' ); ?></li>
			<li><?php esc_html_e( 'Open AI Assistant → License and enter your key. The new sections appear in the menu straight away.', 'neoadaptive-ai-support' ); ?></li>
		</ol>
	</section>
</div>
<?php ECOMAI_Assets::print_script_file( 'ecomai-upgrade-script', 'admin/assets/views/upgrade.js' ); ?>
