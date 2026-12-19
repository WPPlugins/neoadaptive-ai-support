<?php
/**
 * Prints the plugin's page-specific styles and scripts through WordPress's
 * script and style registries, at the place where the page needs them.
 *
 * The admin screens and the chat templates each carry code that belongs to
 * one screen only. Instead of writing <style> and <script> tags into the
 * page, they call this class:
 *
 *   - code that never changes lives in a .css / .js file and is printed with
 *     print_style_file() / print_script_file();
 *   - code that carries values from PHP (texts, settings, colours) is
 *     captured between capture() and print_captured_style() /
 *     print_captured_script(), or passed as a string to print_inline_style()
 *     / print_inline_script(), and attached to a registered handle with
 *     wp_add_inline_style() / wp_add_inline_script().
 *
 * Every handle is registered, so another plugin or a site owner can dequeue
 * or filter it like any other WordPress asset. Printing happens immediately
 * (not in the footer): the order relative to the page's markup and to the
 * other scripts stays exactly what it was.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ECOMAI_Assets {

	/**
	 * Counter that keeps the handles of inline blocks unique when a screen
	 * or a shortcode is rendered more than once on a page.
	 *
	 * @var int
	 */
	private static $serial = 0;

	/**
	 * Version string for a file of the plugin: plugin version plus the file's
	 * modification time, so a changed file is never served from a stale cache.
	 *
	 * @param string $path Path relative to the plugin folder.
	 * @return string
	 */
	private static function file_version( $path ) {
		$file = self::locate( $path )['file'];
		return ECOMAI_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' );
	}

	/**
	 * Where a script or style file lives: its path on disk and its address.
	 *
	 * @param string $path Path relative to the plugin folder.
	 * @return array { file: string, url: string }
	 */
	public static function locate( $path ) {
		if ( ! file_exists( ECOMAI_PLUGIN_DIR . $path ) ) {
			/**
			 * Filters where a file that is not in this plugin's folder is found.
			 *
			 * @param array|null $found { file: string, url: string }, or null when unknown.
			 * @param string     $path  Path relative to the plugin folder.
			 */
			$found = apply_filters( 'ecomai_asset_location', null, (string) $path );
			if ( is_array( $found ) && ! empty( $found['file'] ) && ! empty( $found['url'] ) && file_exists( (string) $found['file'] ) ) {
				return array( 'file' => (string) $found['file'], 'url' => (string) $found['url'] );
			}
		}
		return array( 'file' => ECOMAI_PLUGIN_DIR . $path, 'url' => ECOMAI_PLUGIN_URL . $path );
	}

	/**
	 * Enqueues a stylesheet of the plugin and prints its tag now. Printed once
	 * per page, whatever the number of calls.
	 *
	 * @param string $handle Style handle.
	 * @param string $path   Path relative to the plugin folder.
	 * @return void
	 */
	public static function print_style_file( $handle, $path ) {
		if ( wp_style_is( $handle, 'done' ) ) {
			return;
		}
		wp_enqueue_style( $handle, self::locate( $path )['url'], array(), self::file_version( $path ) );
		wp_styles()->do_items( array( $handle ) );
	}

	/**
	 * Enqueues a script of the plugin and prints its tag now. Printed once per
	 * page, whatever the number of calls.
	 *
	 * @param string $handle Script handle.
	 * @param string $path   Path relative to the plugin folder.
	 * @return void
	 */
	public static function print_script_file( $handle, $path ) {
		if ( wp_script_is( $handle, 'done' ) ) {
			return;
		}
		wp_enqueue_script( $handle, self::locate( $path )['url'], array(), self::file_version( $path ), false );
		wp_scripts()->do_items( array( $handle ) );
	}

	/**
	 * Prints a stylesheet of the plugin on every call, not once per page. For markup that a
	 * shortcode returns: WordPress or a theme may run a shortcode, throw its output away (an
	 * excerpt, a meta description) and run it again; a "printed once" tag would then be lost
	 * with the first output. A repeated tag costs nothing: the browser loads the file once.
	 *
	 * @param string $handle Style handle (a serial number is appended after the first call).
	 * @param string $path   Path relative to the plugin folder.
	 * @return void
	 */
	public static function print_style_file_each_time( $handle, $path ) {
		if ( wp_style_is( $handle, 'registered' ) ) {
			$handle .= '-' . ( ++self::$serial );
		}
		wp_enqueue_style( $handle, self::locate( $path )['url'], array(), self::file_version( $path ) );
		wp_styles()->do_items( array( $handle ) );
	}

	/**
	 * Prints a script file of the plugin (its minified copy when there is one and SCRIPT_DEBUG
	 * is off), followed by a call that starts it with this render's values. Printed on every
	 * call, for the reason given at print_style_file_each_time(); running the file again only
	 * redefines its start function. The call is attached to the file's handle, so optimisers
	 * that delay or combine scripts keep the two together.
	 *
	 * @param string $handle Script handle (a serial number is appended after the first call).
	 * @param string $path   Path relative to the plugin folder.
	 * @param string $call   JavaScript that starts the script.
	 * @return void
	 */
	public static function print_script_file_and_call( $handle, $path, $call ) {
		if ( wp_script_is( $handle, 'registered' ) ) {
			$handle .= '-' . ( ++self::$serial );
		}
		$where = self::locate( $path );
		if ( function_exists( 'ecomai_min_asset' ) ) {
			$where = ecomai_min_asset( $where['file'], $where['url'] );
		}
		wp_enqueue_script( $handle, $where['url'], array(), self::file_version( $path ), false );
		wp_add_inline_script( $handle, $call, 'after' );
		wp_scripts()->do_items( array( $handle ) );
	}

	/**
	 * A colour that is safe to print in CSS: a hexadecimal colour, an rgb()/rgba()/hsl()/hsla()
	 * value made of digits only, or "transparent" / "currentColor" / "inherit". Anything else gives
	 * the fallback, so no declaration or rule can be injected through a colour setting.
	 *
	 * @param mixed  $value    Value from a setting or a shortcode attribute.
	 * @param string $fallback Colour used when the value is not one.
	 * @return string
	 */
	public static function css_color( $value, $fallback = '' ) {
		$value = is_scalar( $value ) ? trim( (string) $value ) : '';
		if ( preg_match( '/^#(?:[0-9a-fA-F]{3,4}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $value ) ) {
			return $value;
		}
		if ( preg_match( '/^(?:rgb|rgba|hsl|hsla)\(\s*[0-9.]+%?(?:\s*[,\/\s]\s*[0-9.]+(?:%|deg)?){2,3}\s*\)$/i', $value ) ) {
			return $value;
		}
		if ( in_array( strtolower( $value ), array( 'transparent', 'currentcolor', 'inherit' ), true ) ) {
			return $value;
		}
		return (string) $fallback;
	}

	/**
	 * A length that is safe to print in CSS: a number with one of the usual units (a bare number
	 * is read as pixels), or "auto". Anything else gives the fallback.
	 *
	 * @param mixed  $value    Value from a setting or a shortcode attribute.
	 * @param string $fallback Length used when the value is not one.
	 * @return string
	 */
	public static function css_length( $value, $fallback = '' ) {
		$value = is_scalar( $value ) ? strtolower( trim( (string) $value ) ) : '';
		if ( preg_match( '/^[0-9]{1,5}(?:\.[0-9]{1,3})?$/', $value ) ) {
			return $value . 'px';
		}
		if ( preg_match( '/^[0-9]{1,5}(?:\.[0-9]{1,3})?(?:px|%|em|rem|vh|vw|vmin|vmax|dvh|svh|lvh)$/', $value ) || 'auto' === $value ) {
			return $value;
		}
		return (string) $fallback;
	}

	/**
	 * A font family name that is safe to print in CSS between quotes: letters, digits, spaces
	 * and hyphens only.
	 *
	 * @param mixed  $value    Value from a setting.
	 * @param string $fallback Family used when nothing is left.
	 * @return string
	 */
	public static function css_font( $value, $fallback = 'system-ui' ) {
		$value = is_scalar( $value ) ? trim( preg_replace( '/[^A-Za-z0-9 \-]/', '', (string) $value ) ) : '';
		return '' !== $value ? $value : (string) $fallback;
	}

	/**
	 * Prints CSS built in PHP, as the inline style of a registered handle.
	 *
	 * @param string $handle Base handle; a serial number is appended.
	 * @param string $css    CSS text, without <style> tags.
	 * @return void
	 */
	public static function print_inline_style( $handle, $css ) {
		// CSS only: no markup can leave a style block. Each value placed in the CSS by the
		// callers is validated for its own kind first (css_color(), css_length(), css_font()).
		$css = trim( wp_strip_all_tags( (string) $css ) );
		if ( '' === $css ) {
			return;
		}
		$handle .= '-' . ( ++self::$serial );
		wp_register_style( $handle, false, array(), ECOMAI_VERSION );
		wp_enqueue_style( $handle );
		wp_add_inline_style( $handle, $css );
		wp_styles()->do_items( array( $handle ) );
	}

	/**
	 * Prints JavaScript built in PHP, as the inline script of a registered
	 * handle.
	 *
	 * @param string $handle Base handle; a serial number is appended.
	 * @param string $js     JavaScript text, without <script> tags.
	 * @return void
	 */
	public static function print_inline_script( $handle, $js ) {
		$js = trim( (string) $js );
		if ( '' === $js ) {
			return;
		}
		$handle .= '-' . ( ++self::$serial );
		wp_register_script( $handle, false, array(), ECOMAI_VERSION, false );
		wp_enqueue_script( $handle );
		wp_add_inline_script( $handle, $js );
		wp_scripts()->do_items( array( $handle ) );
	}

	/**
	 * Starts capturing output. Follow with print_captured_style() or
	 * print_captured_script().
	 *
	 * @return void
	 */
	public static function capture() {
		ob_start();
	}

	/**
	 * Ends a capture started with capture() and prints it as inline CSS.
	 *
	 * @param string $handle Base handle.
	 * @return void
	 */
	public static function print_captured_style( $handle ) {
		self::print_inline_style( $handle, (string) ob_get_clean() );
	}

	/**
	 * Ends a capture started with capture() and prints it as inline
	 * JavaScript.
	 *
	 * @param string $handle Base handle.
	 * @return void
	 */
	public static function print_captured_script( $handle ) {
		self::print_inline_script( $handle, (string) ob_get_clean() );
	}

	/**
	 * HTML the plugin's own admin markup may contain, for wp_kses() at the point of output:
	 * WordPress's post tags plus SVG icons and form controls, with class, id, style, title,
	 * role, aria-* and data-* attributes on every tag.
	 *
	 * @return array
	 */
	public static function allowed_html() {
		static $allowed = null;
		if ( null !== $allowed ) {
			return $allowed;
		}
		$common  = array(
			'class' => true, 'id' => true, 'style' => true, 'title' => true, 'role' => true,
			'tabindex' => true, 'hidden' => true, 'lang' => true, 'dir' => true,
			'aria-*' => true, 'data-*' => true,
		);
		$allowed = wp_kses_allowed_html( 'post' );
		$extra   = array(
			'svg'            => array( 'xmlns' => true, 'width' => true, 'height' => true, 'viewbox' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'preserveaspectratio' => true, 'focusable' => true, 'aria-hidden' => true ),
			'g'              => array( 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'transform' => true, 'opacity' => true ),
			'path'           => array( 'd' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'fill-rule' => true, 'clip-rule' => true, 'opacity' => true, 'transform' => true ),
			'polyline'       => array( 'points' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-linejoin' => true, 'vector-effect' => true ),
			'polygon'        => array( 'points' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'opacity' => true ),
			'line'           => array( 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'stroke' => true, 'stroke-width' => true, 'stroke-linecap' => true, 'stroke-dasharray' => true, 'opacity' => true ),
			'circle'         => array( 'cx' => true, 'cy' => true, 'r' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'opacity' => true ),
			'ellipse'        => array( 'cx' => true, 'cy' => true, 'rx' => true, 'ry' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true ),
			'rect'           => array( 'x' => true, 'y' => true, 'width' => true, 'height' => true, 'rx' => true, 'ry' => true, 'fill' => true, 'stroke' => true, 'stroke-width' => true, 'opacity' => true ),
			'defs'           => array(),
			'lineargradient' => array( 'x1' => true, 'y1' => true, 'x2' => true, 'y2' => true, 'gradientunits' => true ),
			'stop'           => array( 'offset' => true, 'stop-color' => true, 'stop-opacity' => true ),
			'text'           => array( 'x' => true, 'y' => true, 'fill' => true, 'font-size' => true, 'text-anchor' => true, 'dominant-baseline' => true ),
			'title'          => array(),
			'button'         => array( 'type' => true, 'name' => true, 'value' => true, 'disabled' => true ),
			'input'          => array( 'type' => true, 'name' => true, 'value' => true, 'checked' => true, 'disabled' => true, 'placeholder' => true, 'min' => true, 'max' => true, 'step' => true, 'readonly' => true ),
			'select'         => array( 'name' => true, 'disabled' => true ),
			'option'         => array( 'value' => true, 'selected' => true ),
			'label'          => array( 'for' => true ),
			'time'           => array( 'datetime' => true ),
		);
		foreach ( $extra as $tag => $attrs ) {
			$allowed[ $tag ] = array_merge( isset( $allowed[ $tag ] ) ? $allowed[ $tag ] : array(), $attrs );
		}
		foreach ( $allowed as $tag => $attrs ) {
			$allowed[ $tag ] = array_merge( is_array( $attrs ) ? $attrs : array(), $common );
		}
		return $allowed;
	}
}
