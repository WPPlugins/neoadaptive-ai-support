<?php
/**
 * ECOMAI_Email_Transcript — Customer-facing "email me this conversation" feature.
 *
 * Adds an ✉️ icon button to the chat widget header. When clicked, the customer
 * is asked to confirm and (if not already on file) provide an email address with
 * GDPR consent. The plugin sends a branded HTML transcript of the current
 * conversation to that email.
 *
 * Design constraints:
 *   - Rate limited per session via a 5-minute transient. Prevents misuse and
 *     accidental double-clicks. Independent of `ecomai_rate_limit` (chat-message
 *     rate limiting) — emailing yourself a transcript is a different abuse
 *     surface.
 *   - GDPR consent checkbox is REQUIRED on the inline mini-form when no email
 *     is on file (matches the v2.5.15 unified-contact-form convention).
 *   - Empty conversations and blocked conversations cannot be emailed (no
 *     transcript value, and we never want a blocked customer to use this as a
 *     re-engagement vector).
 *   - System-only messages are left out of the rendered transcript; the text of each
 *     message passes through the filter `ecomai_transcript_message_text`.
 *   - The HTML of each message passes through the filter
 *     `ecomai_transcript_message_html` before it is drawn as text.
 *   - Agent name is resolved from `ecomai_agent_sessions` for messages saved
 *     during a takeover so the transcript correctly attributes "Sarah (agent)
 *     said …" instead of generic "Support said …".
 *
 * Disabled entirely when `ecomai_email_transcript_enabled` option is `0`.
 *
 * @package ECOMAI
 * @since   2.6.9
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ECOMAI_Email_Transcript {

	/**
	 * Rate-limit window in seconds. A given session_id can only request a
	 * transcript once every 5 minutes regardless of authentication state.
	 */
	const RATE_LIMIT_SECONDS = 300;

	/**
	 * Hard cap on the number of messages rendered in the transcript. Keeps
	 * the email size sane on long conversations and prevents memory blowups
	 * if a session somehow accumulates thousands of messages.
	 */
	const MAX_MESSAGES = 200;

	/**
	 * Constructor. Registers AJAX endpoints (priv + nopriv) so guests can
	 * email themselves a transcript.
	 */
	public function __construct() {
		add_action( 'wp_ajax_ecomai_email_transcript', array( $this, 'handle_ajax_email_transcript' ) );
		add_action( 'wp_ajax_nopriv_ecomai_email_transcript', array( $this, 'handle_ajax_email_transcript' ) );
	}

	/**
	 * Master switch. Reads the admin toggle in Settings → Behavior → Features.
	 *
	 * @return bool
	 */
	public function is_enabled() {
		return (bool) get_option( 'ecomai_email_transcript_enabled', 1 );
	}

	/**
	 * AJAX handler for `ecomai_email_transcript`.
	 *
	 * Required POST params: `session_id`, `email`, `nonce` (`ecomai_nonce`).
	 * Optional POST params: `consent` (required `1` if no email is on file).
	 */
	public function handle_ajax_email_transcript() {
		// 1. Feature gate.
		if ( ! $this->is_enabled() ) {
			wp_send_json_error( array( 'message' => __( 'This feature is disabled.', 'neoadaptive-ai-support' ) ), 403 );
		}

		// 2. Nonce check — same `ecomai_nonce` used by the rest of the public API.
		$nonce = isset( $_POST['nonce'] ) ? sanitize_text_field( wp_unslash( $_POST['nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ecomai_nonce' ) ) {
			wp_send_json_error( array( 'message' => __( 'Security check failed. Please refresh the page and try again.', 'neoadaptive-ai-support' ) ), 403 );
		}

		// 3. Required params.
		$session_id = isset( $_POST['session_id'] ) ? ecomai_clean_session_id( sanitize_text_field( wp_unslash( $_POST['session_id'] ) ) ) : '';
		$email      = isset( $_POST['email'] ) ? sanitize_email( wp_unslash( $_POST['email'] ) ) : '';

		if ( '' === $session_id ) {
			wp_send_json_error( array( 'message' => __( 'Missing session.', 'neoadaptive-ai-support' ) ), 400 );
		}
		// v2.7.60 — Strict deliverability check (DNS MX/A + disposable
		// blocklist). Pre-v2.7.60 only is_email() syntax check ran here,
		// which meant a customer who fat-fingered their email got the
		// "Sent — check your inbox!" success toast even though the
		// transcript actually went nowhere. Strict check surfaces the
		// problem at submission instead of silently failing.
		if ( '' === $email ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a valid email address.', 'neoadaptive-ai-support' ) ), 400 );
		}
		$email_validation = ECOMAI_Email_Validator::validate( $email );
		if ( true !== $email_validation ) {
			wp_send_json_error( array( 'message' => ECOMAI_Email_Validator::error_message( $email_validation ) ), 400 );
		}

		// 4. Rate limits. Per address first (a new session id does not reset
		// it), then per recipient, then per session.
		if ( ! ECOMAI_Rate_Guard::allow( 'email_transcript', false ) ) {
			wp_send_json_error( array( 'message' => __( 'Too many requests. Please try again later.', 'neoadaptive-ai-support' ), 'rate_limit' => true ), 429 );
		}
		$recipient_key = 'ecomai_email_transcript_to_' . md5( strtolower( $email ) );
		if ( get_transient( $recipient_key ) ) {
			wp_send_json_error( array( 'message' => __( 'A transcript was just sent to this address. Please wait a few minutes before requesting another one.', 'neoadaptive-ai-support' ), 'rate_limit' => true ), 429 );
		}
		$rate_key = 'ecomai_email_transcript_' . md5( $session_id );
		if ( get_transient( $rate_key ) ) {
			wp_send_json_error(
				array(
					'message'    => __( 'You just requested a transcript. Please wait a few minutes before requesting another one.', 'neoadaptive-ai-support' ),
					'rate_limit' => true,
				),
				429
			);
		}

		// 5. Conversation lookup.
		$conversation = ECOMAI()->conversation->get_by_session( $session_id );
		if ( ! $conversation ) {
			wp_send_json_error( array( 'message' => __( 'Conversation not found.', 'neoadaptive-ai-support' ) ), 404 );
		}

		// 6. Block sealed/blocked conversations from emailing transcripts.
		// Blocked: don't give blocked users a re-engagement vector.
		if ( ! empty( $conversation['status'] ) && 'blocked' === $conversation['status'] ) {
			wp_send_json_error( array( 'message' => __( 'This conversation is unavailable.', 'neoadaptive-ai-support' ) ), 403 );
		}

		// 7. Decode messages and bail if empty.
		$messages = isset( $conversation['messages_decoded'] ) && is_array( $conversation['messages_decoded'] )
			? $conversation['messages_decoded']
			: array();

		if ( empty( $messages ) ) {
			wp_send_json_error( array( 'message' => __( 'There are no messages to send yet.', 'neoadaptive-ai-support' ) ), 400 );
		}

		// 8. Consent gate — required only if no email is currently on file.
		// If the conversation already has user_email set, the customer has
		// previously interacted via the contact form (which has its own GDPR
		// gate) and this is just choosing where to receive the transcript.
		$existing_email = ! empty( $conversation['user_email'] ) ? $conversation['user_email'] : '';
		if ( '' === $existing_email ) {
			$consent = isset( $_POST['consent'] ) ? sanitize_text_field( wp_unslash( $_POST['consent'] ) ) : '';
			if ( '1' !== $consent && 'true' !== $consent ) {
				wp_send_json_error( array( 'message' => __( 'Please confirm consent to receive the transcript by email.', 'neoadaptive-ai-support' ) ), 400 );
			}
		}

		// 9. Cap the message count rendered. Take the last N so the most
		// recent context is always included.
		if ( count( $messages ) > self::MAX_MESSAGES ) {
			$messages = array_slice( $messages, -self::MAX_MESSAGES );
		}

		// 10. Render and send.
		$site_name = get_bloginfo( 'name' );
		// Written in the customer's language (the one the chat uses with them), not the language
		// of the request.
		list( $subject, $html ) = ECOMAI()->in_customer_language(
			function () use ( $conversation, $messages, $site_name ) {
				return array(
					/* translators: %s: site name. */
					sprintf( __( 'Your conversation with %s', 'neoadaptive-ai-support' ), $site_name ),
					$this->render_html_email( $conversation, $messages ),
				);
			}
		);

		$headers = array(
			'Content-Type: text/html; charset=UTF-8',
		);

		// Cross-fingers send. wp_mail() returns false on failure.
		add_filter( 'wp_mail_content_type', array( $this, 'set_html_content_type' ) );
		$sent = wp_mail( $email, $subject, $html, $headers );
		remove_filter( 'wp_mail_content_type', array( $this, 'set_html_content_type' ) );

		if ( ! $sent ) {
			ecomai_log( '[ECOMAI] Email transcript send failed — session=' . $session_id . ' to=' . ecomai_mask( $email ) );
			wp_send_json_error( array( 'message' => __( 'We could not send the email right now. Please try again later.', 'neoadaptive-ai-support' ) ), 500 );
		}

		// 11. Arm the rate-limit transient AFTER successful send so a failed
		// send doesn't lock the customer out for 5 minutes.
		set_transient( $rate_key, 1, self::RATE_LIMIT_SECONDS );
		set_transient( $recipient_key, 1, self::RATE_LIMIT_SECONDS );

		// 12. Persist the email on the conversation for future reference if it
		// wasn't already on file (do not overwrite a different existing email).
		if ( '' === $existing_email ) {
			global $wpdb;
			$wpdb->update(
				$wpdb->prefix . 'ecomai_conversations',
				array( 'user_email' => $email ),
				array( 'id' => (int) $conversation['id'] ),
				array( '%s' ),
				array( '%d' )
			);
		}

		wp_send_json_success(
			array(
				'message' => __( 'Transcript sent! Check your inbox.', 'neoadaptive-ai-support' ),
			)
		);
	}

	/**
	 * Forces text/html for the wp_mail() call. Removed after send.
	 *
	 * @return string
	 */
	public function set_html_content_type() {
		return 'text/html';
	}

	/**
	 * Renders the branded HTML email body.
	 *
	 * @param array $conversation Conversation row (associative array).
	 * @param array $messages     Decoded messages array.
	 * @return string             HTML email body.
	 */
	private function render_html_email( $conversation, $messages ) {
		$site_name     = get_bloginfo( 'name' );
		$site_url      = home_url();
		$primary_color = get_option( 'ecomai_primary_color', '#6366f1' );
		$bot_name      = get_option( 'ecomai_bot_name', __( 'Assistant', 'neoadaptive-ai-support' ) );

		// Build a session_id → agent_name map for messages saved during a
		// takeover. Most conversations have at most one agent session, so
		// this single query is cheap.
		$agent_name = $this->get_primary_agent_name( $conversation );

		// Format the "requested on" timestamp in the site's timezone.
		$now_str = wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ) );

		ob_start();
		?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( get_bloginfo( 'language' ) ); ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo esc_html( $site_name ); ?></title>
</head>
<body style="margin:0;padding:0;background:#f3f4f6;font-family:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:#111827;">
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="100%" style="background:#f3f4f6;padding:24px 0;">
<tr><td align="center">
<table role="presentation" cellpadding="0" cellspacing="0" border="0" width="600" style="max-width:600px;width:100%;background:#ffffff;border-radius:12px;overflow:hidden;box-shadow:0 1px 3px rgba(0,0,0,0.06);">

<!-- Header -->
<tr>
<td style="background:<?php echo esc_attr( $primary_color ); ?>;padding:24px 28px;color:#ffffff;">
<h1 style="margin:0;font-size:20px;line-height:1.3;font-weight:600;color:#ffffff;">
<?php echo esc_html( sprintf(
	/* translators: %s: site name. */
	__( 'Your conversation with %s', 'neoadaptive-ai-support' ),
	$site_name
) ); ?>
</h1>
<p style="margin:8px 0 0;font-size:13px;color:rgba(255,255,255,0.85);">
<?php echo esc_html( sprintf(
	/* translators: %s: formatted date and time. */
	__( 'Requested on %s', 'neoadaptive-ai-support' ),
	$now_str
) ); ?>
</p>
</td>
</tr>

<!-- Intro -->
<tr>
<td style="padding:20px 28px 0;">
<p style="margin:0 0 16px;font-size:14px;line-height:1.6;color:#4b5563;">
<?php echo esc_html__( 'Here is a copy of your recent conversation. Keep it for your records — we have it on file too.', 'neoadaptive-ai-support' ); ?>
</p>
</td>
</tr>

<!-- Transcript -->
<tr>
<td style="padding:0 28px 8px;">

<?php
		$rendered_count = 0;
		foreach ( $messages as $msg ) {
			$rendered = $this->render_message_html( $msg, $bot_name, $agent_name, $primary_color );
			if ( '' !== $rendered ) {
				echo $rendered; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- pre-escaped per branch.
				$rendered_count++;
			}
		}

		// If after stripping system messages and action markers there's nothing
		// to show, render a friendly placeholder rather than a blank email.
		if ( 0 === $rendered_count ) {
			?>
<p style="margin:16px 0;padding:16px;background:#f9fafb;border-radius:8px;font-size:14px;color:#6b7280;text-align:center;">
<?php echo esc_html__( 'This conversation does not contain any messages yet.', 'neoadaptive-ai-support' ); ?>
</p>
<?php
		}
		?>

</td>
</tr>

<!-- Footer -->
<tr>
<td style="padding:24px 28px;border-top:1px solid #e5e7eb;background:#f9fafb;">
<p style="margin:0;font-size:12px;line-height:1.5;color:#6b7280;text-align:center;">
<a href="<?php echo esc_url( $site_url ); ?>" style="color:<?php echo esc_attr( $primary_color ); ?>;text-decoration:none;font-weight:500;"><?php echo esc_html( $site_name ); ?></a>
<br>
<?php echo esc_html__( 'You requested this transcript from our chat widget. We will not use this email for marketing without your consent.', 'neoadaptive-ai-support' ); ?>
</p>
</td>
</tr>

</table>
</td></tr>
</table>
</body>
</html>
		<?php
		return (string) ob_get_clean();
	}

	/**
	 * Renders a single message as HTML. Returns empty string for messages
	 * that should not appear in the customer-facing transcript (system
	 * messages, messages left empty by a filter, etc.).
	 *
	 * @param array  $msg           Message entry.
	 * @param string $bot_name      Bot display name.
	 * @param string $agent_name    Resolved agent name (may be empty).
	 * @param string $primary_color Primary brand color (used as accent).
	 * @return string
	 */
	private function render_message_html( $msg, $bot_name, $agent_name, $primary_color ) {
		if ( ! is_array( $msg ) ) {
			return '';
		}

		$role = isset( $msg['role'] ) ? (string) $msg['role'] : '';

		// Skip system role entirely — these are AI internals.
		if ( 'system' === $role ) {
			return '';
		}

		/**
		 * Filters the HTML of a message in the e-mailed transcript. Return null to have the
		 * message drawn as text, '' to leave it out of the e-mail, or the HTML to print (it is
		 * passed through wp_kses_post()).
		 *
		 * @param string|null $html Null.
		 * @param array       $msg  Message entry as stored with the conversation.
		 * @param array       $args 'bot_name', 'agent_name', 'primary_color'.
		 */
		$custom = apply_filters(
			'ecomai_transcript_message_html',
			null,
			$msg,
			array(
				'bot_name'      => (string) $bot_name,
				'agent_name'    => (string) $agent_name,
				'primary_color' => (string) $primary_color,
			)
		);
		if ( null !== $custom ) {
			return wp_kses_post( (string) $custom );
		}

		// Standard text message; skipped if nothing remains.
		$content = isset( $msg['content'] ) ? (string) $msg['content'] : '';
		/**
		 * Filters the text of a message before it is drawn in the e-mailed transcript.
		 *
		 * @param string $content Message text.
		 * @param array  $msg     Message entry.
		 */
		$content = (string) apply_filters( 'ecomai_transcript_message_text', $content, $msg );
		$content = trim( $content );
		if ( '' === $content ) {
			return '';
		}

		// Convert plain newlines to <br> for the email.
		$content_html = nl2br( esc_html( $content ) );

		if ( 'user' === $role ) {
			return sprintf(
				'<div style="margin:12px 0;text-align:right;"><div style="display:inline-block;max-width:75%%;padding:10px 14px;background:%s;color:#ffffff;border-radius:14px 14px 4px 14px;font-size:14px;line-height:1.5;text-align:left;"><div style="font-size:11px;opacity:0.85;margin-bottom:4px;font-weight:500;">%s</div>%s</div></div>',
				esc_attr( $primary_color ),
				esc_html__( 'You', 'neoadaptive-ai-support' ),
				$content_html
			);
		}

		// Assistant or human (agent) bubble. The "human" role is set when
		// the message was sent by an agent during takeover.
		$is_agent = ( 'human' === $role );
		$author   = $is_agent
			? ( '' !== $agent_name ? $agent_name : __( 'Support', 'neoadaptive-ai-support' ) )
			: $bot_name;

		return sprintf(
			'<div style="margin:12px 0;text-align:left;"><div style="display:inline-block;max-width:75%%;padding:10px 14px;background:#f3f4f6;color:#111827;border-radius:14px 14px 14px 4px;font-size:14px;line-height:1.5;"><div style="font-size:11px;color:#6b7280;margin-bottom:4px;font-weight:500;">%s</div>%s</div></div>',
			esc_html( $author ),
			$content_html
		);
	}

	/**
	 * Resolves the most relevant agent name for a conversation. If multiple
	 * agents handled the conversation (rare), returns the most recent one.
	 *
	 * @param array $conversation Conversation row.
	 * @return string Agent display name or empty string.
	 */
	private function get_primary_agent_name( $conversation ) {
		if ( empty( $conversation['session_id'] ) ) {
			return '';
		}

		global $wpdb;
		$row = $wpdb->get_row(
			$wpdb->prepare(
				"SELECT agent_name FROM {$wpdb->prefix}ecomai_agent_sessions WHERE session_id = %s ORDER BY taken_over_at DESC LIMIT 1",
				$conversation['session_id']
			)
		);

		return $row && ! empty( $row->agent_name ) ? (string) $row->agent_name : '';
	}
}
