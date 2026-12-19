<?php
/**
 * Everything the plugin sets up once its main file has checked that no other
 * copy of the plugin is running. Kept out of the main file because PHP declares
 * a file's functions before running it: two copies sharing these functions in
 * their main files would stop the site before that check could run.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Makes a row safe to write to a CSV export.
 *
 * Names, phone numbers and other text typed by visitors end up in exports. A cell that starts with
 * = + - @ is read as a formula by spreadsheet programs: it gets a leading apostrophe, which they show as text.
 * Numbers are left as they are.
 *
 * @param array $row Cells.
 * @return array
 */
function ecomai_csv_safe_row( $row ) {
	foreach ( (array) $row as $i => $cell ) {
		if ( is_int( $cell ) || is_float( $cell ) || is_numeric( $cell ) ) {
			continue;
		}
		$cell = trim( str_replace( array( "\r", "\n" ), ' ', (string) $cell ) );
		if ( '' !== $cell && preg_match( '/^[=+\-@\t]/', $cell ) ) {
			$cell = "'" . $cell;
		}
		$row[ $i ] = $cell;
	}
	return $row;
}

/**
 * Shortens an e-mail address or phone number for a log line: enough to recognise it, not enough to use it.
 * "camille.martin@example.com" becomes "c…@example.com"; "06 12 34 56 78" becomes "…78".
 *
 * @param string $value Address or number.
 * @return string
 */
function ecomai_mask( $value ) {
	$value = trim( (string) $value );
	if ( '' === $value ) {
		return '(empty)';
	}
	$at = strrpos( $value, '@' );
	if ( false !== $at ) {
		return substr( $value, 0, 1 ) . '…' . substr( $value, $at );
	}
	return '…' . substr( preg_replace( '/\D/', '', $value ), -2 );
}

/**
 * Writes a diagnostic line to the PHP error log, only when ECOMAI_DEBUG is set
 * in wp-config.php. On a normal site nothing is written.
 *
 * @param string $message Line to write.
 * @return void
 */
function ecomai_log( $message ) {
	// Silent unless asked for: define( 'ECOMAI_DEBUG', true ) in wp-config.php (or the filter
	// `ecomai_debug_log`). WP_DEBUG alone does not fill the shop's debug.log with the plugin's
	// diagnostics.
	$on = ( defined( 'ECOMAI_DEBUG' ) && ECOMAI_DEBUG ) || apply_filters( 'ecomai_debug_log', false );
	if ( $on ) {
		error_log( (string) $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- debugging aid, only when ECOMAI_DEBUG is set.
	}
}

/**
 * Schedules a recurring task, once WordPress has started.
 *
 * Scheduling runs the "cron_schedules" filter, where other plugins (WooCommerce
 * among them) translate their labels. Before "init" that loads their translations
 * too early and WordPress warns about it, so a call made earlier waits for "init".
 *
 * @param int    $timestamp  First run.
 * @param string $recurrence Schedule name.
 * @param string $hook       Action hook.
 * @param array  $args       Arguments of the hook.
 * @return bool|WP_Error
 */
function ecomai_schedule_event( $timestamp, $recurrence, $hook, $args = array() ) {
	if ( did_action( 'init' ) ) {
		return wp_schedule_event( $timestamp, $recurrence, $hook, $args );
	}
	add_action(
		'init',
		function () use ( $timestamp, $recurrence, $hook, $args ) {
			if ( ! wp_next_scheduled( $hook, $args ) ) {
				wp_schedule_event( max( (int) $timestamp, time() ), $recurrence, $hook, $args );
			}
		}
	);
	return true;
}

/**
 * The signature the site gives a chat session id it issues (see ecomai_new_session_id()).
 *
 * @param string $random The random part of the id (32 hexadecimal characters).
 * @return string 24 hexadecimal characters.
 */
function ecomai_session_signature( $random ) {
	return substr( hash_hmac( 'sha256', 'ecomai-session|' . $random, wp_salt( 'auth' ) ), 0, 24 );
}

/**
 * A new chat session id, issued by the site: 128 random bits from the server's cryptographic
 * generator, followed by the site's signature of them. A browser cannot make one up, and
 * ecomai_clean_session_id() accepts no other kind from a visitor, so holding a session id proves
 * the site gave it to that browser: it is what gives access to the conversation.
 *
 * @return string 64 characters: "ecomai_" + 32 hex + "_" + 24 hex.
 */
function ecomai_new_session_id() {
	try {
		$random = bin2hex( random_bytes( 16 ) );
	} catch ( Exception $e ) {
		$random = substr( hash( 'sha256', wp_generate_password( 64, true, true ) . microtime( true ) ), 0, 32 );
	}
	return 'ecomai_' . $random . '_' . ecomai_session_signature( $random );
}

/**
 * Whether a chat session id was issued by this site (see ecomai_new_session_id()).
 *
 * @param string $id Session id.
 * @return bool
 */
function ecomai_session_id_is_issued( $id ) {
	if ( ! is_string( $id ) || ! preg_match( '/^ecomai_([0-9a-f]{32})_([0-9a-f]{24})$/', $id, $m ) ) {
		return false;
	}
	return hash_equals( ecomai_session_signature( $m[1] ), $m[2] );
}

/**
 * Checks a chat session id received in a request, and returns it only when the caller may use it.
 *
 * A visitor may only use an id this site issued (ecomai_new_session_id()): an id the browser made
 * up, a short or guessable one, or one signed by another site gives an empty string, which every
 * handler treats as "no session" (the message handlers then start a new conversation under a new
 * id). Shop staff (administrators and users who handle conversations) work on conversations from
 * the admin screens, including older ones, so for them any well-formed id is accepted (letters,
 * digits, "_" and "-", 6 to 64 of them). Ids that start with `internal_` are reserved for test chats run by staff
 * from the admin area; they are left out of the inbox and the statistics, and a visitor can
 * never use one.
 *
 * @param mixed $raw Unslashed request value.
 * @return string
 */
function ecomai_clean_session_id( $raw ) {
	$id = is_scalar( $raw ) ? sanitize_text_field( (string) $raw ) : '';
	if ( ! preg_match( '/^[A-Za-z0-9_-]{6,64}$/', $id ) ) {
		return '';
	}
	if ( current_user_can( 'manage_options' ) || current_user_can( 'ecomai_handle_conversations' ) ) {
		return $id;
	}
	return ecomai_session_id_is_issued( $id ) ? $id : '';
}

/**
 * The minified copy of a script when the release carries one (`chat.min.js` next to `chat.js`),
 * unless SCRIPT_DEBUG asks for the readable files. The working copy has no minified files, so it
 * always serves the readable ones.
 *
 * @param string $file Absolute path of the readable script.
 * @param string $url  Its address.
 * @return array { file, url } of the script to serve.
 */
function ecomai_min_asset( $file, $url ) {
	if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
		return array( 'file' => $file, 'url' => $url );
	}
	$min = preg_replace( '/\.js$/', '.min.js', (string) $file );
	if ( $min === $file || ! file_exists( $min ) ) {
		return array( 'file' => $file, 'url' => $url );
	}
	return array( 'file' => $min, 'url' => preg_replace( '/\.js(?=$|\?)/', '.min.js', (string) $url ) );
}

/**
 * Get cache-busting version for assets based on file modification times.
 * This automatically updates when CSS/JS files change, preventing cache issues.
 *
 * @return string Version string with timestamp
 */
function ecomai_get_asset_version() {
	static $version = null;
	if ( null !== $version ) {
		return $version;
	}
	$key_files = array(
		ECOMAI_PLUGIN_DIR . 'admin/assets/admin.css',
		ECOMAI_PLUGIN_DIR . 'admin/assets/admin.js',
		ECOMAI_PLUGIN_DIR . 'public/assets/chat.css',
		ECOMAI_PLUGIN_DIR . 'public/assets/chat.js',
	);

	$latest_time = 0;

	foreach ( $key_files as $file ) {
		if ( file_exists( $file ) ) {
			$time = filemtime( $file );
			if ( $time ) {
				$latest_time = max( $latest_time, $time );
			}
		}
	}

	// Return base version + timestamp hash to force cache refresh
	$version = $latest_time > 0 ? ECOMAI_VERSION . '.' . substr( md5( $latest_time ), 0, 8 ) : ECOMAI_VERSION;

	return $version;
}

/**
 * Autoloader for the plugin's classes (class ECOMAI_Some_Name is file class-ecomai-some-name.php).
 *
 * @param string $class_name Class name to load.
 */
function ecomai_autoload( $class_name ) {
	if ( strpos( $class_name, 'ECOMAI_' ) !== 0 ) {
		return;
	}
	$file_name = 'class-' . str_replace( '_', '-', strtolower( $class_name ) ) . '.php';
	$dirs      = array(
		ECOMAI_PLUGIN_DIR . 'includes/',
		ECOMAI_PLUGIN_DIR . 'admin/',
		ECOMAI_PLUGIN_DIR . 'public/',
	);
	/**
	 * Filters the extra folders in which classes named ECOMAI_* are looked up, after this plugin's own.
	 *
	 * @param string[] $dirs Folder paths with a trailing slash.
	 */
	foreach ( (array) apply_filters( 'ecomai_class_dirs', array() ) as $dir ) {
		if ( is_string( $dir ) && '' !== $dir ) {
			$dirs[] = trailingslashit( $dir );
		}
	}
	foreach ( $dirs as $dir ) {
		if ( file_exists( $dir . $file_name ) ) {
			require_once $dir . $file_name;
			return;
		}
	}
}
/**
 * What this server is missing for the plugin to run ('' when nothing is missing).
 * The PHP extensions are part of almost every host's standard set; without them the
 * plugin cannot store the API key safely (openssl) or handle text in every language
 * (mbstring), so it does not start and says why.
 *
 * @return string
 */
function ecomai_missing_requirements() {
	$missing = array();
	foreach ( array( 'openssl', 'mbstring', 'json' ) as $extension ) {
		if ( ! extension_loaded( $extension ) ) {
			$missing[] = $extension;
		}
	}
	return implode( ', ', $missing );
}

if ( '' !== ecomai_missing_requirements() ) {
	add_action(
		'admin_notices',
		function () {
			if ( ! current_user_can( 'activate_plugins' ) ) {
				return;
			}
			printf(
				'<div class="notice notice-error"><p>%s</p></div>',
				esc_html(
					sprintf(
						/* translators: %s: names of PHP extensions, separated by commas. */
						__( 'NeoAdaptive AI Support is not running: this server\'s PHP is missing the extension(s) %s. Ask your host to enable them.', 'neoadaptive-ai-support' ),
						ecomai_missing_requirements()
					)
				)
			);
		}
	);
	return;
}

spl_autoload_register( 'ecomai_autoload' );

// Data left by the plugin's former name is moved before anything reads it
// (also covers a site where the files were swapped without an activation).
add_action( 'plugins_loaded', array( 'ECOMAI_Legacy_Migration', 'maybe_run' ), 0 );

register_activation_hook( ECOMAI_PLUGIN_FILE, array( 'ECOMAI_Core', 'activate' ) );
add_filter( 'wp_default_autoload_value', array( 'ECOMAI_Core', 'filter_default_autoload' ), 10, 2 );
register_deactivation_hook( ECOMAI_PLUGIN_FILE, array( 'ECOMAI_Core', 'deactivate' ) );

/**
 * Returns the main ECOMAI_Core instance.
 *
 * @return ECOMAI_Core
 */
function ECOMAI() {
	return ECOMAI_Core::instance();
}


add_action( 'plugins_loaded', 'ECOMAI' );
