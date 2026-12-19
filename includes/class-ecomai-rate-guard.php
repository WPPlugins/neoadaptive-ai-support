<?php
/**
 * Server-side request guard for the public chat endpoints.
 *
 * The per-session limit in ECOMAI_Core::check_rate_limit() is keyed on a
 * session id that the caller chooses, so a script can sidestep it by sending
 * a new id with every request. This guard counts on things the caller does
 * not control:
 *
 *   - the client IP address (per minute and per hour), and
 *   - the whole site (per minute), as a ceiling on what any number of
 *     addresses can spend together.
 *
 * Counters live in transients (the object cache when one is configured); no
 * table is added. The IP address is never stored: only a salted SHA-256
 * digest of it is used, and only as part of the transient name, whatever the
 * "hash IP addresses" privacy setting says.
 *
 * Windows are fixed (they start with the first request and reset when they
 * run out), so a short burst across a window boundary can reach twice the
 * limit. Reads and writes are not atomic, so parallel requests can be
 * under-counted slightly. Both are acceptable for a spend ceiling.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Rate_Guard
 */
class ECOMAI_Rate_Guard {

	/**
	 * Default limits. A visitor typing as fast as the widget allows sends a
	 * message every few seconds (about 10 to 20 a minute), and several
	 * visitors can share one address (office, campus, mobile carrier), so
	 * the per-address numbers sit well above one person's use.
	 */
	const IP_PER_MINUTE   = 40;
	const IP_PER_HOUR     = 400;
	const SITE_PER_MINUTE = 120;

	/**
	 * Count one request and say whether it may proceed.
	 *
	 * @param string $bucket     Counter family: 'message' (calls that can
	 *                           reach the AI provider) or any other name for
	 *                           an endpoint that should be counted apart.
	 * @param bool   $count_site Whether the site-wide ceiling applies.
	 * @return bool True when the request is allowed.
	 */
	public static function allow( $bucket = 'message', $count_site = true ) {
		$bucket = sanitize_key( $bucket );
		$limits = self::limits( $bucket );

		/**
		 * Short-circuit the guard. Return true to allow or false to refuse
		 * without counting; null (default) runs the normal checks.
		 *
		 * @param null|bool $decision Decision, or null.
		 * @param string    $bucket   Counter family.
		 */
		$pre = apply_filters( 'ecomai_rate_guard_pre_allow', null, $bucket );
		if ( null !== $pre ) {
			return (bool) $pre;
		}

		// 1. Per address. Checked first, and a refused request is not added
		// to the site counter, so one address cannot use up the site
		// ceiling for everybody else.
		$ip_key = 'ecomai_rg_' . $bucket . '_' . self::client_key();
		$ip     = self::read( $ip_key );
		$now    = time();

		$ip['m'] = self::roll( $ip['m'], MINUTE_IN_SECONDS, $now );
		$ip['h'] = self::roll( $ip['h'], HOUR_IN_SECONDS, $now );

		if ( ( $limits['ip_per_minute'] > 0 && $ip['m'][1] >= $limits['ip_per_minute'] )
			|| ( $limits['ip_per_hour'] > 0 && $ip['h'][1] >= $limits['ip_per_hour'] ) ) {
			return false;
		}

		// 2. Whole site.
		$site_key = 'ecomai_rg_' . $bucket . '_site';
		$site     = array();
		if ( $count_site && $limits['site_per_minute'] > 0 ) {
			$site      = self::read( $site_key );
			$site['m'] = self::roll( $site['m'], MINUTE_IN_SECONDS, $now );
			if ( $site['m'][1] >= $limits['site_per_minute'] ) {
				return false;
			}
			$site['m'][1]++;
			set_transient( $site_key, $site, MINUTE_IN_SECONDS );
		}

		$ip['m'][1]++;
		$ip['h'][1]++;
		set_transient( $ip_key, $ip, HOUR_IN_SECONDS );

		return true;
	}

	/**
	 * Limits in force for a bucket.
	 *
	 * @param string $bucket Counter family.
	 * @return array { ip_per_minute, ip_per_hour, site_per_minute } — 0 disables one.
	 */
	public static function limits( $bucket = 'message' ) {
		$defaults = array(
			'ip_per_minute'   => self::IP_PER_MINUTE,
			'ip_per_hour'     => self::IP_PER_HOUR,
			'site_per_minute' => self::SITE_PER_MINUTE,
		);
		// Endpoints a person uses a few times at most: an order lookup, the
		// hand-over contact form, a transcript by e-mail.
		$strict = array(
			'order_lookup'     => array( 6, 30 ),
			'contact_form'     => array( 4, 20 ),
			'email_transcript' => array( 3, 10 ),
		);
		if ( isset( $strict[ $bucket ] ) ) {
			$defaults['ip_per_minute'] = $strict[ $bucket ][0];
			$defaults['ip_per_hour']   = $strict[ $bucket ][1];
		}

		/**
		 * Filter the request guard limits.
		 *
		 * @param array  $limits { ip_per_minute, ip_per_hour, site_per_minute }. 0 disables one.
		 * @param string $bucket Counter family ('message', 'satisfaction').
		 */
		$limits = apply_filters( 'ecomai_rate_guard_limits', $defaults, $bucket );
		$limits = is_array( $limits ) ? array_merge( $defaults, $limits ) : $defaults;

		return array(
			'ip_per_minute'   => max( 0, (int) $limits['ip_per_minute'] ),
			'ip_per_hour'     => max( 0, (int) $limits['ip_per_hour'] ),
			'site_per_minute' => max( 0, (int) $limits['site_per_minute'] ),
		);
	}

	/**
	 * Digest that stands for the caller's address in counter names.
	 *
	 * Reads the address the same way the rest of the plugin does
	 * (REMOTE_ADDR only — forwarded headers are caller-controlled and would
	 * let a script pick a new "address" per request). A site behind a
	 * reverse proxy that does not restore REMOTE_ADDR can supply the real
	 * address through the filter.
	 *
	 * @return string 20 hex characters.
	 */
	public static function client_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';

		/**
		 * Filter the client address used by the request guard.
		 *
		 * @param string $ip Address from REMOTE_ADDR.
		 */
		$ip = (string) apply_filters( 'ecomai_rate_guard_client_ip', $ip );

		if ( '' === $ip ) {
			$ip = 'unknown';
		}

		return substr( hash( 'sha256', $ip . '|' . wp_salt( 'nonce' ) ), 0, 20 );
	}

	/**
	 * Read a counter record, always in the expected shape.
	 *
	 * @param string $key Transient name.
	 * @return array { m: [start, count], h: [start, count] }
	 */
	private static function read( $key ) {
		$value = get_transient( $key );
		$out   = array(
			'm' => array( 0, 0 ),
			'h' => array( 0, 0 ),
		);
		foreach ( array( 'm', 'h' ) as $slot ) {
			if ( is_array( $value ) && isset( $value[ $slot ][0], $value[ $slot ][1] ) ) {
				$out[ $slot ] = array( (int) $value[ $slot ][0], (int) $value[ $slot ][1] );
			}
		}
		return $out;
	}

	/**
	 * Start a new window when the current one has run out.
	 *
	 * @param array $slot   [start, count].
	 * @param int   $length Window length in seconds.
	 * @param int   $now    Current timestamp.
	 * @return array [start, count]
	 */
	private static function roll( $slot, $length, $now ) {
		if ( $slot[0] <= 0 || ( $now - $slot[0] ) >= $length ) {
			return array( $now, 0 );
		}
		return $slot;
	}
}
