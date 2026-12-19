<?php
/**
 * Knowledge Base Starter Snippets.
 *
 * Returns an array of 10 starter snippet definitions covering the universal
 * e-commerce topics customers most commonly ask about. Each snippet ships
 * with `__REPLACE_ME_*__` placeholder markers in fields the admin must fill
 * in with store-specific facts (shipping times, return windows, support
 * email addresses, etc.) before the snippet contributes to the AI prompt.
 *
 * Topics:
 *   1. Shipping & delivery times
 *   2. Returns & refunds
 *   3. Warranty
 *   4. Order tracking
 *   5. Payment methods
 *   6. Order modification & cancellation
 *   7. International shipping
 *   8. Discount & coupon usage
 *   9. Contact & support hours
 *  10. Privacy & data protection
 *
 * Content shape:
 * each snippet contains visible `__REPLACE_ME_*__` markers. The runtime
 * filter in `ECOMAI_Knowledge_Base::get_compiled_knowledge()` skips any
 * snippet whose content matches `ECOMAI_KB_Templates::PLACEHOLDER_REGEX`,
 * so customers never see literal placeholder text — but the snippet IS
 * stored in the option array so admin sees it in the table with a
 * "⚠ Contains placeholders" warning badge until customized.
 *
 * Marker naming convention: `__REPLACE_ME_NAME__` where NAME describes
 * what the admin should fill in (uppercase, underscore-separated).
 * Named markers are the right call here because each snippet has 3-8 distinct fields and named markers communicate
 * intent at a glance.
 *
 * @package ECOMAI
 * @since   2.8.26
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

return array(

	// ─────────────────────────────────────────────────────────────────
	// 1. Shipping & delivery times
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'shipping_delivery',
		'title'       => __( 'Shipping & delivery times', 'neoadaptive-ai-support' ),
		'description' => __( 'How long orders take to ship + deliver, plus free-shipping thresholds.', 'neoadaptive-ai-support' ),
		'weight'      => 8, // High weight — shipping is one of the most common pre-purchase questions.
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "We aim to ship orders within __REPLACE_ME_PROCESSING_DAYS__ business days after payment confirmation.\n\nStandard delivery times:\n- Domestic standard: __REPLACE_ME_DOMESTIC_STANDARD_DAYS__ business days\n- Domestic express: __REPLACE_ME_DOMESTIC_EXPRESS_DAYS__ business days\n\nYou'll receive a tracking link by email as soon as your order ships.\n\nFree shipping: orders over __REPLACE_ME_FREE_SHIPPING_THRESHOLD__ qualify for free standard shipping.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 2. Returns & refunds
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'returns_refunds',
		'title'       => __( 'Returns & refunds', 'neoadaptive-ai-support' ),
		'description' => __( 'Return window, conditions, and refund processing time.', 'neoadaptive-ai-support' ),
		'weight'      => 8, // High weight — returns are a top customer concern.
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "You can return any item within __REPLACE_ME_RETURN_WINDOW_DAYS__ days of delivery for a full refund.\n\nConditions:\n- Item must be in its original condition and packaging\n- Original receipt or order confirmation required\n- __REPLACE_ME_ADDITIONAL_CONDITIONS__\n\nTo start a return, contact us at __REPLACE_ME_RETURNS_EMAIL__ with your order number.\n\nRefunds are processed within __REPLACE_ME_REFUND_PROCESSING_DAYS__ business days after we receive the returned item, back to your original payment method.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 3. Warranty
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'warranty',
		'title'       => __( 'Warranty', 'neoadaptive-ai-support' ),
		'description' => __( 'Warranty period, what is and is not covered, claim process.', 'neoadaptive-ai-support' ),
		'weight'      => 6,
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "Our products come with a __REPLACE_ME_WARRANTY_PERIOD__ warranty covering manufacturing defects.\n\nWhat's covered:\n- Manufacturing defects\n- __REPLACE_ME_COVERED_DEFECTS__\n\nWhat's not covered:\n- Normal wear and tear\n- Damage from misuse, accidents, or unauthorized repairs\n- __REPLACE_ME_EXCLUSIONS__\n\nTo claim warranty: contact __REPLACE_ME_WARRANTY_EMAIL__ with your order number, a description of the issue, and a photo or video showing the defect. Most claims are reviewed within __REPLACE_ME_WARRANTY_REVIEW_DAYS__ business days.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 4. Order tracking
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'order_tracking',
		'title'       => __( 'Order tracking', 'neoadaptive-ai-support' ),
		'description' => __( 'How customers can track their shipped orders.', 'neoadaptive-ai-support' ),
		'weight'      => 7,
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "Once your order ships, you'll receive a shipping confirmation email with a tracking link.\n\nTo track your order:\n1. Open the shipping confirmation email\n2. Click the tracking link, OR\n3. Visit __REPLACE_ME_TRACKING_PAGE_URL__ and enter your tracking number\n\nIf you can't find your shipping email, check your spam folder. If it's still missing, contact us with your order number.\n\nMost orders are delivered within __REPLACE_ME_TYPICAL_DELIVERY_WINDOW__ business days after shipping. Tracking updates can take up to 24 hours to appear after the carrier picks up the parcel.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 5. Payment methods
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'payment_methods',
		'title'       => __( 'Payment methods', 'neoadaptive-ai-support' ),
		'description' => __( 'Accepted payment options and what to do if a payment fails.', 'neoadaptive-ai-support' ),
		'weight'      => 6,
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "We accept the following payment methods:\n- __REPLACE_ME_ACCEPTED_PAYMENT_METHODS__\n\nAll payments are processed securely. We never store your full card details on our servers.\n\nIf your payment fails:\n1. Verify your card details and billing address are correct\n2. Check with your bank that the transaction is permitted\n3. Try a different payment method\n\nFor payment-related questions, contact __REPLACE_ME_BILLING_EMAIL__.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 6. Order modification & cancellation
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'order_modification_cancellation',
		'title'       => __( 'Order modification & cancellation', 'neoadaptive-ai-support' ),
		'description' => __( 'How customers can cancel or modify orders before they ship.', 'neoadaptive-ai-support' ),
		'weight'      => 6,
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "You can modify or cancel your order within __REPLACE_ME_MODIFICATION_WINDOW__ after placing it, before it enters our shipping queue.\n\nTo modify or cancel:\n1. Email __REPLACE_ME_ORDERS_EMAIL__ with your order number in the subject line\n2. Include the word \"Cancel\" or \"Modify\" + the change you need\n\nOnce an order has been shipped, it cannot be cancelled. To return it, please follow our standard returns process.\n\nFor changes after shipping (delivery address corrections, etc.), contact us as soon as possible — we'll work with the carrier to update what we can, but we can't guarantee changes once the parcel is in transit.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 7. International shipping
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'international_shipping',
		'title'       => __( 'International shipping', 'neoadaptive-ai-support' ),
		'description' => __( 'Countries served, rates, and customs/duties responsibility.', 'neoadaptive-ai-support' ),
		'weight'      => 5,
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "We ship to: __REPLACE_ME_SHIPPING_COUNTRIES__.\n\nInternational rates and delivery times:\n- __REPLACE_ME_REGION_1_NAME__: __REPLACE_ME_REGION_1_DAYS__ business days, from __REPLACE_ME_REGION_1_PRICE__\n- __REPLACE_ME_REGION_2_NAME__: __REPLACE_ME_REGION_2_DAYS__ business days, from __REPLACE_ME_REGION_2_PRICE__\n\nCustoms and import duties:\nRecipients are responsible for any customs duties, taxes, or import fees imposed by their destination country. These charges are not included in the shipping cost we collect at checkout.\n\nInternational tracking handover between carriers can take 24–72 hours, so please allow extra time before assuming a parcel is delayed.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 8. Discount & coupon usage
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'discount_coupon_usage',
		'title'       => __( 'Discount & coupon usage', 'neoadaptive-ai-support' ),
		'description' => __( 'How to apply discount codes and common rules (stacking, minimums, expiry).', 'neoadaptive-ai-support' ),
		'weight'      => 6,
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "To apply a discount or coupon code at checkout:\n1. Add items to your cart\n2. Go to the checkout page\n3. Enter the code in the \"Discount code\" field\n4. Click \"Apply\"\n\nImportant rules:\n- Only one discount code can be used per order — codes don't stack\n- Some codes have a minimum order value (shown when the code fails to apply)\n- Codes have expiration dates — make sure yours is still valid\n- __REPLACE_ME_ADDITIONAL_DISCOUNT_RULES__\n\nIf your code isn't working, double-check the spelling (codes are case-sensitive). For help, contact __REPLACE_ME_SUPPORT_EMAIL__.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 9. Contact & support hours
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'contact_support_hours',
		'title'       => __( 'Contact & support hours', 'neoadaptive-ai-support' ),
		'description' => __( 'How customers can reach support and when the team is available.', 'neoadaptive-ai-support' ),
		'weight'      => 7,
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "You can reach our support team by:\n- Email: __REPLACE_ME_SUPPORT_EMAIL__\n- Phone: __REPLACE_ME_SUPPORT_PHONE__\n- Live chat: this chatbot, or click the chat icon on any page\n\nSupport hours (__REPLACE_ME_TIMEZONE__):\n- Monday–Friday: __REPLACE_ME_WEEKDAY_HOURS__\n- Saturday: __REPLACE_ME_SATURDAY_HOURS__\n- Sunday: __REPLACE_ME_SUNDAY_HOURS__\n\nWe typically respond to emails within __REPLACE_ME_EMAIL_RESPONSE_TIME__ during business hours. Outside business hours, expect replies on the next business day.\n\nFor urgent matters, please use live chat or phone — emails may take longer outside hours.", 'neoadaptive-ai-support' ),
	),

	// ─────────────────────────────────────────────────────────────────
	// 10. Privacy & data protection
	// ─────────────────────────────────────────────────────────────────
	array(
		'id'          => 'privacy_data_protection',
		'title'       => __( 'Privacy & data protection', 'neoadaptive-ai-support' ),
		'description' => __( 'Customer-facing summary of what data is collected and how it is used.', 'neoadaptive-ai-support' ),
		'weight'      => 4,
		'content'     => /* translators: starter knowledge snippet. Keep each __REPLACE_ME_…__ marker exactly as it is: the shop owner replaces it with the shop's own details. */
			__( "We take your privacy seriously. Here's a plain-English summary:\n\nWhat we collect:\n- Order information (name, address, email, phone) for fulfillment\n- Payment data (processed by our secure payment provider, never stored by us)\n- Browsing data (cookies and analytics) to improve our service\n\nHow we use it:\n- Fulfilling your orders and providing customer support\n- Improving our website and products\n- __REPLACE_ME_OTHER_DATA_USES__\n\nWe never sell your data to third parties.\n\nYour rights:\n- Request a copy of your data\n- Ask us to delete your data\n- Opt out of marketing communications\n\nFor privacy requests, contact __REPLACE_ME_PRIVACY_EMAIL__. Our full privacy policy is at __REPLACE_ME_PRIVACY_POLICY_URL__.", 'neoadaptive-ai-support' ),
	),
);
