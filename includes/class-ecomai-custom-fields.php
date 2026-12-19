<?php
/**
 * Custom fields (Advanced Custom Fields) of pages and products, as plain text for the AI: sizes,
 * materials, opening hours and the like often live in fields, not in the page text. Switch:
 * Behavior → Features → "Use Custom Fields (ACF)" (option ecomai_custom_fields_in_answers).
 *
 * @package NeoAdaptive_AI_Support
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Custom fields as text.
 */
class ECOMAI_Custom_Fields {

	/**
	 * Field types that hold nothing a visitor could ask about (or must stay private).
	 */
	const SKIP_TYPES = array( 'password', 'image', 'gallery', 'file', 'oembed', 'message', 'tab', 'accordion', 'color_picker', 'icon_picker', 'user' );

	/**
	 * Whether custom fields are read.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) get_option( 'ecomai_custom_fields_in_answers', 1 );
	}

	/**
	 * The custom fields of a post as "Label: value" lines.
	 *
	 * @param int $post_id   Post id.
	 * @param int $max_chars Longest text returned (0 = 3,000 characters).
	 * @return string '' when there are none, the switch is off, or ACF is absent.
	 */
	public static function text( $post_id, $max_chars = 0 ) {
		$post_id = absint( $post_id );
		$lines   = array();
		if ( $post_id && self::enabled() && function_exists( 'get_field_objects' ) ) {
			$fields = get_field_objects( $post_id );
			foreach ( is_array( $fields ) ? $fields : array() as $name => $field ) {
				if ( ! is_array( $field ) || '_' === substr( (string) $name, 0, 1 ) || in_array( $field['type'] ?? '', self::SKIP_TYPES, true ) ) {
					continue;
				}
				$value = self::value_text( $field['value'] ?? null, $field );
				if ( '' !== $value ) {
					$label   = trim( wp_strip_all_tags( (string) ( $field['label'] ?? '' ) ) );
					$lines[] = ( '' !== $label ? $label : self::humanize( $name ) ) . ': ' . $value;
				}
			}
		}
		$text = implode( "\n", $lines );
		/**
		 * Custom fields of a post as text for the AI (other field plugins can add theirs here).
		 *
		 * @param string $text    "Label: value" lines.
		 * @param int    $post_id Post id.
		 */
		$text = trim( (string) apply_filters( 'ecomai_custom_fields_text', $text, $post_id ) );
		$max  = $max_chars > 0 ? (int) $max_chars : 3000;
		if ( mb_strlen( $text ) > $max ) {
			$text = rtrim( mb_substr( $text, 0, $max - 1 ) ) . '…';
		}
		return $text;
	}

	/**
	 * One field value as text.
	 *
	 * @param mixed $value Value (formatted by ACF).
	 * @param array $field Field settings (choices, type).
	 * @param int   $depth Nesting depth.
	 * @return string
	 */
	private static function value_text( $value, array $field = array(), $depth = 0 ) {
		if ( $depth > 3 || null === $value || false === $value && 'true_false' !== ( $field['type'] ?? '' ) ) {
			return '';
		}
		$type = $field['type'] ?? '';
		if ( 'true_false' === $type ) {
			return $value ? 'Yes' : 'No';
		}
		if ( $value instanceof WP_Post ) {
			return wp_strip_all_tags( get_the_title( $value ) );
		}
		if ( $value instanceof WP_Term ) {
			return wp_strip_all_tags( $value->name );
		}
		if ( is_scalar( $value ) ) {
			$text = (string) $value;
			if ( ! empty( $field['choices'] ) && is_array( $field['choices'] ) && isset( $field['choices'][ $text ] ) ) {
				$text = (string) $field['choices'][ $text ];
			}
			$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $text, true ) ) );
			return mb_strlen( $text ) > 500 ? rtrim( mb_substr( $text, 0, 499 ) ) . '…' : $text;
		}
		if ( ! is_array( $value ) ) {
			return '';
		}
		// A link, a map or a choice returned with both value and label.
		if ( isset( $value['label'] ) && is_scalar( $value['label'] ) && array_key_exists( 'value', $value ) ) {
			return self::value_text( $value['label'], array(), $depth + 1 );
		}
		if ( isset( $value['address'] ) && is_scalar( $value['address'] ) ) {
			return self::value_text( $value['address'], array(), $depth + 1 );
		}
		if ( isset( $value['url'] ) && is_scalar( $value['url'] ) ) {
			$title = isset( $value['title'] ) && is_scalar( $value['title'] ) ? trim( (string) $value['title'] ) : '';
			return '' !== $title ? $title . ' (' . esc_url_raw( (string) $value['url'] ) . ')' : esc_url_raw( (string) $value['url'] );
		}
		$parts = array();
		$list  = array_keys( $value ) === range( 0, count( $value ) - 1 );
		foreach ( $value as $key => $item ) {
			if ( 'acf_fc_layout' === $key ) {
				continue;
			}
			$sub = self::value_text( $item, $list ? $field : array(), $depth + 1 );
			if ( '' === $sub ) {
				continue;
			}
			$parts[] = $list ? $sub : self::humanize( $key ) . ': ' . $sub;
		}
		return implode( $list && ! is_array( reset( $value ) ) ? ', ' : '; ', $parts );
	}

	/**
	 * A field name made readable ("opening_hours" → "Opening hours").
	 *
	 * @param string $name Field name.
	 * @return string
	 */
	private static function humanize( $name ) {
		return ucfirst( trim( str_replace( array( '_', '-' ), ' ', (string) $name ) ) );
	}
}
