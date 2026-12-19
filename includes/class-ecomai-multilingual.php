<?php
/**
 * Multilingual and multi-currency shops.
 *
 * With WPML or Polylang, the chat says which language version of the shop the visitor is on; the
 * answer is then prepared in that language (products swapped for their translation, links to that
 * version). Product lists and prices are cached per language and per currency, so a currency
 * switcher's prices are never mixed between visitors.
 *
 * @package NeoAdaptive_AI_Support
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Language and currency of the visitor.
 */
class ECOMAI_Multilingual {

	/**
	 * The multilingual plugin in use.
	 *
	 * @return string 'wpml', 'polylang' or ''.
	 */
	public static function plugin() {
		if ( function_exists( 'pll_current_language' ) && function_exists( 'pll_get_post' ) ) {
			return 'polylang';
		}
		if ( defined( 'ICL_SITEPRESS_VERSION' ) || has_filter( 'wpml_current_language' ) ) {
			return 'wpml';
		}
		return '';
	}

	/**
	 * Languages of the site (slugs such as "fr", "en").
	 *
	 * @return string[]
	 */
	public static function languages() {
		switch ( self::plugin() ) {
			case 'polylang':
				return function_exists( 'pll_languages_list' ) ? array_map( 'strval', (array) pll_languages_list( array( 'fields' => 'slug' ) ) ) : array();
			case 'wpml':
				$list = apply_filters( 'wpml_active_languages', null, array( 'skip_missing' => 0 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook.
				return is_array( $list ) ? array_map( 'strval', array_keys( $list ) ) : array();
		}
		return array();
	}

	/**
	 * Language of the current request.
	 *
	 * @return string Slug, or '' on a site in one language.
	 */
	public static function current_language() {
		switch ( self::plugin() ) {
			case 'polylang':
				$lang = pll_current_language( 'slug' );
				return is_string( $lang ) ? $lang : '';
			case 'wpml':
				$lang = apply_filters( 'wpml_current_language', null ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook.
				return is_string( $lang ) && 'all' !== $lang ? $lang : '';
		}
		return '';
	}

	/**
	 * Makes a language of the site the language of this request (the chat's background requests do
	 * not carry the page's language by themselves).
	 *
	 * @param string $lang Slug sent by the chat.
	 * @return bool Whether the language was set.
	 */
	public static function use_language( $lang ) {
		$lang = sanitize_key( (string) $lang );
		if ( '' === $lang || ! in_array( $lang, self::languages(), true ) ) {
			return false;
		}
		if ( $lang === self::current_language() ) {
			return true;
		}
		switch ( self::plugin() ) {
			case 'polylang':
				if ( function_exists( 'PLL' ) && isset( PLL()->model ) && is_callable( array( PLL()->model, 'get_language' ) ) ) { // A magic method of Polylang's model.
					$language = PLL()->model->get_language( $lang );
					if ( $language ) {
						PLL()->curlang = $language;
						return true;
					}
				}
				return false;
			case 'wpml':
				do_action( 'wpml_switch_language', $lang ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook.
				return $lang === self::current_language();
		}
		return false;
	}

	/**
	 * The version of a post in the current language (the post itself when it has none).
	 *
	 * @param int    $id   Post id.
	 * @param string $type Post type.
	 * @return int
	 */
	public static function translated_id( $id, $type = 'product' ) {
		$id   = absint( $id );
		$lang = self::current_language();
		if ( ! $id || '' === $lang ) {
			return $id;
		}
		switch ( self::plugin() ) {
			case 'polylang':
				$other = pll_get_post( $id, $lang );
				return $other ? (int) $other : $id;
			case 'wpml':
				$other = apply_filters( 'wpml_object_id', $id, $type, true, $lang ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's own hook.
				return $other ? (int) $other : $id;
		}
		return $id;
	}

	/**
	 * Part of a cache key that keeps languages and currencies apart.
	 *
	 * @return string '' on a site in one language and its base currency.
	 */
	public static function cache_suffix() {
		$lang     = self::current_language();
		$currency = function_exists( 'get_woocommerce_currency' ) ? (string) get_woocommerce_currency() : '';
		$base     = (string) get_option( 'woocommerce_currency', '' );
		if ( '' === $lang && ( '' === $currency || $currency === $base ) ) {
			return '';
		}
		return '_' . substr( md5( $lang . '|' . $currency ), 0, 10 );
	}

	/**
	 * Name of a language, for the AI ("French"), in English.
	 *
	 * @param string $lang Slug.
	 * @return string
	 */
	public static function language_name( $lang ) {
		$names = array(
			'fr' => 'French',
			'en' => 'English',
			'de' => 'German',
			'es' => 'Spanish',
			'it' => 'Italian',
			'nl' => 'Dutch',
			'pt' => 'Portuguese',
			'pl' => 'Polish',
			'ar' => 'Arabic',
		);
		$lang = strtolower( substr( (string) $lang, 0, 2 ) );
		return $names[ $lang ] ?? strtoupper( $lang );
	}
}
