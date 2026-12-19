<?php
/**
 * Block editor: the block "AI Assistant" (ecomai/chat), so a page can hold the
 * chat without typing a shortcode. The block is drawn on the server by the same
 * shortcodes, so both stay identical.
 *
 * What the block can show is a filterable list (`ecomai_block_types`); by default it is the
 * chat inside the page.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Block registration.
 */
class ECOMAI_Blocks {

	/**
	 * Hooks.
	 */
	public function __construct() {
		add_action( 'init', array( $this, 'register' ) );
	}

	/**
	 * What the block can show: key => array( label, help, shortcode ).
	 *
	 * @return array
	 */
	public static function types() {
		$types = array(
			'inline' => array(
				'label'     => __( 'Chat inside the page', 'neoadaptive-ai-support' ),
				'help'      => __( 'The conversation sits in the page, where you put the block.', 'neoadaptive-ai-support' ),
				'shortcode' => '[ecomai_chatbot mode="inline"]',
			),
		);
		/**
		 * Filters the displays offered by the block "AI Assistant".
		 *
		 * @param array $types key => array( 'label', 'help', 'shortcode' ).
		 */
		$types = apply_filters( 'ecomai_block_types', $types );
		return is_array( $types ) ? $types : array();
	}

	/**
	 * Registers the block and its editor script.
	 */
	public function register() {
		if ( ! function_exists( 'register_block_type' ) ) {
			return;
		}
		$file = ECOMAI_PLUGIN_DIR . 'public/assets/block-chat.js';
		wp_register_script( 'ecomai-block-chat', ECOMAI_PLUGIN_URL . 'public/assets/block-chat.js', array( 'wp-blocks', 'wp-element', 'wp-components', 'wp-block-editor' ), ECOMAI_VERSION . ( file_exists( $file ) ? '.' . filemtime( $file ) : '' ), true );

		$options = array();
		foreach ( self::types() as $key => $type ) {
			$options[] = array(
				'value' => (string) $key,
				'label' => isset( $type['label'] ) ? (string) $type['label'] : (string) $key,
				'help'  => isset( $type['help'] ) ? (string) $type['help'] : '',
			);
		}
		wp_localize_script(
			'ecomai-block-chat',
			'ecomaiBlock',
			array(
				'types' => $options,
				'i18n'  => array(
					'title'       => __( 'AI Assistant', 'neoadaptive-ai-support' ),
					'description' => __( 'The chat of NeoAdaptive AI Support, inside this page.', 'neoadaptive-ai-support' ),
					'preview'     => __( 'Shown on the published page. Use Preview to see it.', 'neoadaptive-ai-support' ),
				),
			)
		);

		register_block_type(
			'ecomai/chat',
			array(
				'api_version'     => 2,
				'editor_script'   => 'ecomai-block-chat',
				'attributes'      => array(
					'display' => array(
						'type'    => 'string',
						'default' => 'inline',
					),
				),
				'render_callback' => array( __CLASS__, 'render' ),
			)
		);
	}

	/**
	 * Front end: the matching shortcode.
	 *
	 * @param array $attributes Block attributes.
	 * @return string
	 */
	public static function render( $attributes ) {
		$types = self::types();
		$key   = isset( $attributes['display'] ) ? (string) $attributes['display'] : 'inline';
		if ( ! isset( $types[ $key ]['shortcode'] ) ) {
			// A display that is not registered (any more): nothing, rather than a broken page.
			return '';
		}
		return do_shortcode( $types[ $key ]['shortcode'] );
	}
}
