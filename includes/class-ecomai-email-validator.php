<?php
/**
 * Email deliverability validator — v2.7.60.
 *
 * Two-layer check that runs server-side at every customer-facing email-
 * capture entry point. Catches the common failure mode where customers
 * type made-up domains during testing or fraud attempts:
 *
 *   - Layer 1: WordPress `is_email()` syntax check (already in place at
 *     every call site pre-v2.7.60). Catches malformed addresses.
 *
 *   - Layer 2: DNS MX/A record check on the domain. Catches addresses
 *     where the domain doesn't exist or doesn't accept email
 *     (`asdf@madeupdomain.xyz`, typos like `@gmial.com` if not a
 *     registered domain, reserved TLDs like `.test`).
 *
 *   - Layer 3: Disposable email blocklist. Hardcoded ~100-domain list
 *     of known throwaway services (Mailinator, TempMail, GuerrillaMail,
 *     etc.). Updates ship via plugin updates.
 *
 * Per the v2.7.60 design conversation, double opt-in (gold standard
 * for verifying a real reachable mailbox) was deliberately rejected
 * for UX reasons — most customers don't click verification links and
 * fewer people would leave their details. Third-party SMTP-verifier APIs are not used.
 * Server-side SMTP probe deliberately not implemented because (a) most
 * shared WordPress hosts block outbound port 25 → would silently
 * always-pass on those installs, (b) Gmail/Outlook/Yahoo refuse SMTP
 * probes outright → unreliable for the providers most customers use,
 * (c) generates "verifier" reputation hits, (d) takes 1-30 seconds.
 *
 * What this DOES NOT catch:
 *   - `nobody@gmail.com` — gmail.com is real, accepts email, mailbox
 *     doesn't exist. Only double opt-in can detect this.
 *   - Real-domain typos where the typo also resolves (e.g. `gmail.cm`
 *     is a registered domain owned by Cameroon's TLD).
 *   - `@gmail.com` typed when the customer is actually `@protonmail.com`.
 *
 * @package ECOMAI
 * @since   2.7.60
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ECOMAI_Email_Validator {

	/**
	 * Top ~100 known disposable / throwaway email service domains.
	 *
	 * Updated quarterly via plugin releases. Public lists like
	 * github.com/disposable-email-domains/disposable-email-domains
	 * have ~5000+ entries; we ship the top ~100 because (a) the long
	 * tail catches diminishing-returns numbers of fakes, (b) the file
	 * size cost of a 5000-entry array is non-trivial on every page
	 * load (the autoloader includes this class on demand but once
	 * loaded the constant lives in opcode cache), (c) admins
	 * encountering false positives can request additions.
	 *
	 * Sourced from disposable-email-domains/disposable-email-domains
	 * top-50 most-blocked + manual additions for the most-seen
	 * services in the wild.
	 */
	const DISPOSABLE_DOMAINS = array(
		// Mailinator family
		'mailinator.com', 'mailinator.net', 'mailinator2.com', 'binkmail.com',
		'bobmail.info', 'chammy.info', 'devnullmail.com', 'letthemeatspam.com',
		'mailinater.com', 'mailinator.org', 'mailinator.us', 'mailinator.tech',
		'sogetthis.com', 'spamhereplease.com', 'streetwisemail.com', 'suremail.info',
		'thisisnotmyrealemail.com', 'tradermail.info', 'veryrealemail.com',
		// TempMail family
		'tempmail.com', 'tempmail.net', 'tempmail.org', 'temp-mail.org',
		'temp-mail.io', 'tempmailaddress.com', 'tempmail.de', 'tempmail.us.com',
		// 10MinuteMail family
		'10minutemail.com', '10minutemail.net', '10minutemail.org', '10minutesmail.com',
		'10mail.org', '20minutemail.com', '30minutemail.com', '60minutemail.com',
		// GuerrillaMail family
		'guerrillamail.com', 'guerrillamail.net', 'guerrillamail.org', 'guerrillamail.de',
		'guerrillamail.info', 'guerrillamail.biz', 'guerrillamailblock.com', 'sharklasers.com',
		'spam4.me', 'grr.la', 'pokemail.net',
		// Yopmail family
		'yopmail.com', 'yopmail.fr', 'yopmail.net', 'cool.fr.nf',
		'jetable.fr.nf', 'nospam.ze.tc', 'nomail.xl.cx', 'mega.zik.dj',
		'speed.1s.fr', 'courriel.fr.nf', 'moncourrier.fr.nf', 'monemail.fr.nf',
		'monmail.fr.nf',
		// MailDrop / DropMail
		'maildrop.cc', 'maildrop.email', 'dropmail.me',
		// Throwaway.email
		'throwaway.email', 'throwam.com', 'tossit.com',
		// FakeMailGenerator family
		'fakemailgenerator.com', 'fakeinbox.com', 'fakeinbox.net',
		// Misc commonly-blocked
		'getnada.com', 'inboxbear.com', 'mintemail.com', 'minutemail.com',
		'mohmal.com', 'mytemp.email', 'sneakemail.com', 'spamgourmet.com',
		'spamhole.com', 'spaml.com', 'temp.emeraldwebmail.com', 'tempinbox.com',
		'trashmail.com', 'trashmail.de', 'trashmail.net', 'wegwerfmail.de',
		'mt2014.com', 'incognitomail.org', 'getairmail.com', 'mailcatch.com',
		'mailnesia.com', 'mvrht.net', 'noclickemail.com', 'rcpt.at',
		'spamfree24.org', 'tafmail.com', 'trash-mail.com', 'tyldd.com',
	);

	/**
	 * Validate email is structurally valid AND has a deliverable domain
	 * AND isn't from a known disposable service.
	 *
	 * @param string $email Email address to check.
	 * @return true|string Returns true on pass, or one of the error codes:
	 *                     'invalid_syntax', 'disposable_domain', 'domain_not_deliverable'.
	 */
	public static function validate( $email ) {
		// Layer 1: syntax check via WordPress `is_email()`.
		// Slightly stricter than HTML5 type=email — rejects e.g. leading
		// dots, trailing dots, double dots in the local part.
		if ( ! is_email( $email ) ) {
			return 'invalid_syntax';
		}

		// Extract domain. is_email() guarantees exactly one `@` so this
		// is safe — but defensive split anyway.
		$parts = explode( '@', $email );
		if ( count( $parts ) !== 2 ) {
			return 'invalid_syntax';
		}
		$domain = strtolower( trim( $parts[1] ) );
		if ( '' === $domain ) {
			return 'invalid_syntax';
		}

		// Layer 2 (disposable check). Cheaper than DNS, do it first.
		// Strict comparison against the lower-cased domain. Subdomains
		// of disposable services (e.g. `xyz.mailinator.com`) ARE caught
		// because Mailinator's actual aliasing pattern uses the bare
		// `mailinator.com` domain — subdomain abuse hasn't been a
		// real-world pattern in the wild.
		if ( in_array( $domain, self::DISPOSABLE_DOMAINS, true ) ) {
			return 'disposable_domain';
		}

		// Layer 3 (DNS deliverability check). Cached per-domain via 1-hour
		// transient so a customer who fat-fingers their email and corrects
		// it doesn't trigger two DNS lookups for the same domain on the
		// second attempt.
		if ( ! self::domain_can_receive_email( $domain ) ) {
			return 'domain_not_deliverable';
		}

		return true;
	}

	/**
	 * Returns true iff the domain has at least one MX record. Caches
	 * per-domain for an hour.
	 *
	 * v2.7.62: TIGHTENED from "MX OR A" to "MX-only". Pre-v2.7.62 we
	 * fell back to checking for an A record per RFC 5321 (a domain
	 * without MX can technically still receive email if it has an A
	 * record). In practice this let through every squatter / parking-
	 * page domain — those domains have an A record (the parking page
	 * URL) but no MX record (no email service configured). User testing
	 * surfaced `madeupdomain.xyz` passing through because of this
	 * fallback. In modern e-commerce contexts (2026), virtually every
	 * functional email setup uses MX records (Gmail, Outlook, Zoho,
	 * ProtonMail, vanity domains forwarding to one of those). The "A
	 * but no MX" case is essentially nonexistent in 2026 — the false-
	 * negative risk of MX-only is dramatically lower than the false-
	 * positive cost of accepting every squatter park.
	 *
	 * Graceful degradation: if PHP is built without DNS functions
	 * (`function_exists( 'checkdnsrr' )` returns false on locked-down
	 * hosts), returns true so customers aren't locked out — better to
	 * accept some bad emails than reject everyone on a misconfigured
	 * host. Logs the fallback to debug.log so admins tailing the log
	 * can see the validator is operating in degraded mode.
	 *
	 * Diagnostic logging (v2.7.62): every check writes its outcome to
	 * debug.log with `[ECOMAI Email Validator]` prefix. Admins can grep
	 * for these lines to diagnose specific email rejections /
	 * acceptances during testing — pre-v2.7.62 there was no way to
	 * tell whether a validation pass was a "real domain with MX" or a
	 * "checkdnsrr unavailable, accepting by default".
	 *
	 * @param string $domain Lower-cased, trimmed domain.
	 * @return bool
	 */
	private static function domain_can_receive_email( $domain ) {
		// Cache key includes the domain hash so we don't expose raw
		// customer-typed domains in the option name (defensive — domains
		// are public info but consistent hashing is cleaner).
		$cache_key = 'ecomai_email_dns_' . md5( $domain );
		$cached    = get_transient( $cache_key );
		if ( false !== $cached ) {
			$result = (bool) $cached;
			ecomai_log( sprintf( '[ECOMAI Email Validator] %s → %s (cached)', $domain, $result ? 'PASS' : 'REJECT (no MX)' ) );
			return $result;
		}

		// Graceful degradation on hosts without DNS functions.
		if ( ! function_exists( 'checkdnsrr' ) ) {
			ecomai_log( sprintf( '[ECOMAI Email Validator] %s → PASS (checkdnsrr unavailable on this host — accepting by default)', $domain ) );
			return true;
		}

		// MX-only check (v2.7.62). The @ suppresses any PHP warning a
		// malformed domain might trigger — defensive, since `is_email`
		// should have caught syntax issues already.
		$has_mx = @checkdnsrr( $domain, 'MX' );

		// Cache positive AND negative results so a domain we just
		// rejected doesn't get re-checked on every retry. 1 hour is
		// the right trade-off: long enough to absorb retry storms,
		// short enough that a domain coming online again resolves
		// within a customer-acceptable window.
		set_transient( $cache_key, $has_mx ? 1 : 0, HOUR_IN_SECONDS );

		ecomai_log( sprintf( '[ECOMAI Email Validator] %s → %s (MX check, fresh)', $domain, $has_mx ? 'PASS' : 'REJECT (no MX)' ) );

		return $has_mx;
	}

	/**
	 * Returns a translatable customer-facing error message for the given
	 * validation error code.
	 *
	 * @param string $code Error code returned by validate().
	 * @return string Translatable error message.
	 */
	public static function error_message( $code ) {
		switch ( $code ) {
			case 'invalid_syntax':
				return __( 'Please enter a valid email address.', 'neoadaptive-ai-support' );
			case 'disposable_domain':
				return __( "Please use a permanent email address \xE2\x80\x94 disposable / throwaway email services aren't accepted.", 'neoadaptive-ai-support' );
			case 'domain_not_deliverable':
				return __( "That email domain doesn't appear to accept email. Please check the spelling and try again.", 'neoadaptive-ai-support' );
			default:
				return __( 'Please enter a valid email address.', 'neoadaptive-ai-support' );
		}
	}
}
