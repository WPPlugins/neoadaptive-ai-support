<?php
/**
 * WooCommerce integration class.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_WooCommerce
 *
 * Provides WooCommerce data to the AI pipeline.
 */
class ECOMAI_WooCommerce {

	/** Cache group. */
	const CACHE_GROUP = 'ecomai_wc';

	/** Product context cache TTL (1 hour). */
	const PRODUCT_TTL = HOUR_IN_SECONDS;

	/**
	 * Constructor — registers hooks.
	 */
	public function __construct() {
		add_action( 'save_post_product', array( $this, 'invalidate_product_cache' ) );
		add_action( 'woocommerce_update_product', array( $this, 'invalidate_product_cache' ) );
		add_action( 'deleted_post', array( $this, 'invalidate_product_cache' ), 10, 2 );
	}

	/**
	 * Default number of products described to the AI in each prompt.
	 *
	 * Every product costs roughly 70 to 100 prompt tokens (name, link, price,
	 * id, SKU, categories, stock and a 30-word summary), on EVERY message, so
	 * 20 products is about 1,500 to 2,000 tokens per message. The cap keeps
	 * that cost fixed whatever the size of the catalogue; what changes with
	 * the visitor's message is WHICH products fill it (see
	 * select_products_for_prompt()). Change it with the
	 * `ecomai_product_context_limit` filter.
	 *
	 * @var int
	 */
	const PRODUCT_CONTEXT_LIMIT = 20;

	/**
	 * How many of those places may go to products matching the visitor's
	 * message. Filter: `ecomai_product_context_match_limit`.
	 *
	 * @var int
	 */
	const PRODUCT_MATCH_LIMIT = 10;

	/**
	 * How many product cards may be shown under one reply.
	 * Filter: `ecomai_product_cards_limit`.
	 *
	 * @var int
	 */
	const PRODUCT_CARDS_LIMIT = 6;

	/**
	 * Ids of the products described to the AI for the current request, in
	 * prompt order. Used to find which of them the reply mentions.
	 *
	 * @var int[]
	 */
	private $prompt_product_ids = array();

	/**
	 * Returns a formatted string of products suitable for the AI prompt.
	 *
	 * @param array $context Page context (may contain product_id,
	 *                       category_slug, and user_message: the visitor's
	 *                       current message, used to pick relevant products).
	 * @return string
	 */
	public function get_product_context( $context = array() ) {
		$ids = $this->select_products_for_prompt( $context );
		$this->prompt_product_ids = $ids;

		if ( empty( $ids ) ) {
			return '';
		}

		$lines = array();
		foreach ( $ids as $id ) {
			// Per language and currency: a currency switcher's prices are never mixed between visitors.
			$cache_key = 'ecomai_product_context_line2_' . self::cache_version() . '_' . $id . ECOMAI_Multilingual::cache_suffix();
			$line      = get_transient( $cache_key );
			if ( false === $line ) {
				$product = wc_get_product( $id );
				if ( ! $product ) {
					continue;
				}
				$line = $this->format_product( $product );
				set_transient( $cache_key, $line, self::PRODUCT_TTL );
			}
			$lines[] = $line;
		}

		return implode( "\n", $lines );
	}

	/**
	 * Chooses which products the AI is told about for this message.
	 *
	 * Order of priority, up to the cap:
	 *   1. the product the visitor is looking at;
	 *   2. products matching the words of the visitor's message (title,
	 *      content, SKU, category and tag names), best matches first;
	 *   3. featured products;
	 *   4. best sellers.
	 *
	 * The total never exceeds the cap, so the prompt does not grow: a
	 * question about something outside the best sellers now finds it instead
	 * of the AI answering "we do not have that".
	 *
	 * @param array $context Page context (see get_product_context()).
	 * @return int[] Product ids in prompt order.
	 */
	public function select_products_for_prompt( $context = array() ) {
		$limit       = max( 1, (int) apply_filters( 'ecomai_product_context_limit', self::PRODUCT_CONTEXT_LIMIT, $context ) );
		$match_limit = max( 0, min( $limit, (int) apply_filters( 'ecomai_product_context_match_limit', self::PRODUCT_MATCH_LIMIT, $context ) ) );

		// Category scope: the admin setting, or the category page being viewed.
		$categories = array();
		$cat_filter = get_option( 'ecomai_product_category', '' );
		if ( $cat_filter ) {
			$categories = array_filter( array_map( 'trim', explode( ',', $cat_filter ) ) );
		}
		if ( ! empty( $context['category_slug'] ) ) {
			$categories = array( sanitize_text_field( $context['category_slug'] ) );
		}

		$ids = array();

		// 1. The product being viewed.
		$viewed = ! empty( $context['product_id'] ) ? absint( $context['product_id'] ) : 0;
		if ( $viewed ) {
			$product = wc_get_product( $viewed );
			if ( $product && 'publish' === $product->get_status() ) {
				$ids[] = $viewed;
			}
		}

		// 2. Products matching the visitor's message.
		$message = isset( $context['user_message'] ) ? (string) $context['user_message'] : '';
		if ( $match_limit > 0 && '' !== trim( $message ) ) {
			foreach ( $this->find_products_matching( $message, $match_limit, $categories ) as $id ) {
				$id = ECOMAI_Multilingual::translated_id( $id ); // The visitor's language version.
				if ( count( $ids ) >= $limit ) {
					break;
				}
				if ( ! in_array( $id, $ids, true ) ) {
					$ids[] = $id;
				}
			}
		}

		// 3 + 4. Featured, then best sellers (cached: the same for everyone).
		if ( count( $ids ) < $limit ) {
			$cache_key = 'ecomai_product_context_base_' . self::cache_version() . '_' . md5( implode( ',', $categories ) . '|' . $limit );
			$base      = get_transient( $cache_key );
			if ( ! is_array( $base ) ) {
				// Best sellers by the total_sales figure. (wc_get_products() has
				// no "popularity" ordering: asking for it silently returned the
				// most recent products instead.)
				$query = array(
					'post_type'      => 'product',
					'post_status'    => 'publish',
					'posts_per_page' => $limit,
					'fields'         => 'ids',
					'no_found_rows'  => true,
					'meta_key'       => 'total_sales', // phpcs:ignore WordPress.DB.SlowDBQuery
					'orderby'        => array( 'meta_value_num' => 'DESC', 'ID' => 'DESC' ),
				);
				if ( $categories ) {
					$query['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery
						array(
							'taxonomy' => 'product_cat',
							'field'    => 'slug',
							'terms'    => $categories,
						),
					);
				}
				$popular  = get_posts( $query );
				$featured = function_exists( 'wc_get_featured_product_ids' ) ? array_intersect( (array) wc_get_featured_product_ids(), (array) get_posts( array_merge( $query, array( 'posts_per_page' => -1, 'post__in' => array_merge( array( 0 ), (array) wc_get_featured_product_ids() ) ) ) ) ) : array();
				$base     = array_slice( array_values( array_unique( array_map( 'intval', array_merge( array_values( $featured ), (array) $popular ) ) ) ), 0, $limit );
				set_transient( $cache_key, $base, self::PRODUCT_TTL );
			}
			foreach ( $base as $id ) {
				$id = ECOMAI_Multilingual::translated_id( $id ); // The visitor's language version.
				if ( count( $ids ) >= $limit ) {
					break;
				}
				if ( ! in_array( (int) $id, $ids, true ) ) {
					$ids[] = (int) $id;
				}
			}
		}

		return $ids;
	}

	/**
	 * Finds published products matching the words of a message.
	 *
	 * Language-neutral: no word list. Every word of 3 characters or more is
	 * looked up in product titles / content / SKU and in category and tag
	 * names; a product scores one point per word found, three when the word
	 * is in its title. Words that match more than a third of the catalogue
	 * ("the", "have", "pour"...) say nothing and are ignored.
	 *
	 * @param string   $message    Visitor message.
	 * @param int      $limit      Maximum number of ids returned.
	 * @param string[] $categories Category slugs to stay within (optional).
	 * @return int[] Product ids, best match first.
	 */
	public function find_products_matching( $message, $limit = 10, $categories = array() ) {
		global $wpdb;

		$text  = function_exists( 'mb_strtolower' ) ? mb_strtolower( wp_strip_all_tags( (string) $message ) ) : strtolower( wp_strip_all_tags( (string) $message ) );
		$words = preg_split( '/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		if ( ! is_array( $words ) ) {
			return array();
		}
		$words = array_values( array_unique( array_filter( $words, function ( $w ) {
			return ( function_exists( 'mb_strlen' ) ? mb_strlen( $w ) : strlen( $w ) ) >= 3;
		} ) ) );
		// Longest words carry the most meaning; a long message is not searched whole.
		usort( $words, function ( $a, $b ) {
			return strlen( $b ) - strlen( $a );
		} );
		$words = array_slice( $words, 0, 8 );
		if ( empty( $words ) ) {
			return array();
		}

		$total = (int) wp_count_posts( 'product' )->publish;
		if ( $total < 1 ) {
			return array();
		}
		$too_common = max( 3, (int) ceil( $total / 3 ) );

		$scores = array();
		foreach ( $words as $word ) {
			$like = '%' . $wpdb->esc_like( $word ) . '%';

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$in_title = $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'product' AND post_status = 'publish' AND post_title LIKE %s LIMIT 200", $like ) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$in_text = $wpdb->get_col( $wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 LEFT JOIN {$wpdb->postmeta} m ON m.post_id = p.ID AND m.meta_key = '_sku'
				 WHERE p.post_type = 'product' AND p.post_status = 'publish'
				   AND ( p.post_excerpt LIKE %s OR p.post_content LIKE %s OR m.meta_value LIKE %s ) LIMIT 200",
				$like,
				$like,
				$like
			) );
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$in_terms = $wpdb->get_col( $wpdb->prepare(
				"SELECT p.ID FROM {$wpdb->posts} p
				 INNER JOIN {$wpdb->term_relationships} tr ON tr.object_id = p.ID
				 INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy IN ( 'product_cat', 'product_tag' )
				 INNER JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
				 WHERE p.post_type = 'product' AND p.post_status = 'publish' AND t.name LIKE %s LIMIT 200",
				$like
			) );

			$found = array_unique( array_map( 'intval', array_merge( $in_title, $in_text, $in_terms ) ) );
			if ( empty( $found ) || count( $found ) > $too_common ) {
				continue;
			}
			$title_ids = array_map( 'intval', $in_title );
			foreach ( $found as $id ) {
				$scores[ $id ] = ( isset( $scores[ $id ] ) ? $scores[ $id ] : 0 ) + ( in_array( $id, $title_ids, true ) ? 3 : 1 );
			}
		}

		if ( empty( $scores ) ) {
			return array();
		}

		if ( $categories ) {
			$allowed = wc_get_products( array( 'status' => 'publish', 'limit' => -1, 'return' => 'ids', 'category' => $categories, 'include' => array_keys( $scores ) ) );
			$scores  = array_intersect_key( $scores, array_flip( array_map( 'intval', (array) $allowed ) ) );
		}

		arsort( $scores );

		return array_slice( array_keys( $scores ), 0, max( 0, (int) $limit ) );
	}

	/**
	 * Returns the products a reply actually mentions, as card data.
	 *
	 * A product counts as mentioned when the reply contains its permalink or
	 * its exact name. Candidates are the products the AI was told about for
	 * this request, the best sellers, and the catalogue products whose words
	 * appear in the reply. Longer names are looked for first
	 * and blanked once found, so "Mug" is not counted inside "Travel Mug".
	 * Works in any language: it follows the answer, not the question.
	 *
	 * @param string $reply Assistant reply (markdown).
	 * @return array[] Cards in order of appearance: id, name, url, price,
	 *                 regular_price, price_label, image_url.
	 */
	public function get_products_in_text( $reply ) {
		$reply = (string) $reply;
		if ( '' === trim( $reply ) ) {
			return array();
		}

		$candidates = $this->prompt_product_ids;
		foreach ( $this->get_product_link_map() as $item ) {
			if ( ! empty( $item['id'] ) ) {
				$candidates[] = (int) $item['id'];
			}
		}
		// The reply can also name a product from an earlier turn or from the
		// knowledge base: look its words up in the catalogue as well.
		$candidates = array_merge( $candidates, $this->find_products_matching( $reply, 20 ) );
		$candidates = array_values( array_unique( array_map( 'intval', $candidates ) ) );
		if ( empty( $candidates ) ) {
			return array();
		}

		$lower = function_exists( 'mb_strtolower' ) ? 'mb_strtolower' : 'strtolower';
		$text  = $lower( html_entity_decode( $reply, ENT_QUOTES, 'UTF-8' ) );

		$products = array();
		foreach ( $candidates as $id ) {
			$product = wc_get_product( $id );
			if ( $product && 'publish' === $product->get_status() && '' !== trim( $product->get_name() ) ) {
				$products[ $id ] = $product;
			}
		}
		uasort( $products, function ( $a, $b ) {
			return strlen( $b->get_name() ) - strlen( $a->get_name() );
		} );

		$found = array();
		foreach ( $products as $id => $product ) {
			$position = false;

			$url = $lower( untrailingslashit( $product->get_permalink() ) );
			if ( '' !== $url ) {
				$position = strpos( $text, $url );
			}

			$name = $lower( html_entity_decode( trim( $product->get_name() ), ENT_QUOTES, 'UTF-8' ) );
			if ( preg_match( '/(?<![\p{L}\p{N}])' . preg_quote( $name, '/' ) . '(?![\p{L}\p{N}])/u', $text, $m, PREG_OFFSET_CAPTURE ) ) {
				$name_at  = (int) $m[0][1];
				$position = ( false === $position ) ? $name_at : min( $position, $name_at );
				// Blank the name so a shorter product name inside it does not match.
				$text = substr( $text, 0, $name_at ) . str_repeat( ' ', strlen( $m[0][0] ) ) . substr( $text, $name_at + strlen( $m[0][0] ) );
			}

			if ( false !== $position ) {
				$found[ $id ] = (int) $position;
			}
		}

		asort( $found );
		$limit = max( 0, (int) apply_filters( 'ecomai_product_cards_limit', self::PRODUCT_CARDS_LIMIT ) );
		$cards = array();
		foreach ( array_slice( array_keys( $found ), 0, $limit ) as $id ) {
			$cards[] = $this->get_product_card( $products[ $id ] );
		}

		return $cards;
	}

	/**
	 * Card data for one product.
	 *
	 * @param WC_Product $product Product.
	 * @return array
	 */
	public function get_product_card( $product ) {
		$price     = $this->get_price_parts( $product );
		$image_id  = $product->get_image_id();
		$image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '';
		if ( ! $image_url && function_exists( 'wc_placeholder_img_src' ) ) {
			$image_url = wc_placeholder_img_src( 'woocommerce_thumbnail' );
		}

		return array(
			'id'            => (int) $product->get_id(),
			'name'          => trim( $product->get_name() ),
			'url'           => $product->get_permalink(),
			'price'         => $price['current'],
			'regular_price' => $price['regular'],
			'price_label'   => $price['label'],
			'image_url'     => $image_url ? $image_url : '',
		);
	}

	/**
	 * Formats an amount the way the shop shows prices, as plain text.
	 *
	 * @param float|string $amount Amount.
	 * @return string e.g. "250,00 €".
	 */
	private function price_text( $amount ) {
		return trim( html_entity_decode( wp_strip_all_tags( wc_price( (float) $amount ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * A product's price as clean text, without the hidden accessibility
	 * sentences WooCommerce puts inside get_price_html() ("Original price
	 * was: …", "Price range: … through …"), which read as garbage once the
	 * HTML is stripped.
	 *
	 * @param WC_Product $product Product.
	 * @return array {
	 *     @type string $current Price to pay now: "250,00 €", or a range
	 *                           "120,00 € – 180,00 €" for a variable product.
	 *     @type string $regular Regular price when the product is on sale
	 *                           ("340,00 €"), otherwise ''.
	 *     @type string $label   One readable sentence for screen readers and
	 *                           for the AI prompt.
	 * }
	 */
	public function get_price_parts( $product ) {
		$current = '';
		$regular = '';

		if ( '' === (string) $product->get_price() ) {
			return array( 'current' => '', 'regular' => '', 'label' => '' );
		}

		if ( $product->is_type( 'variable' ) ) {
			$min = wc_get_price_to_display( $product, array( 'price' => $product->get_variation_price( 'min' ) ) );
			$max = wc_get_price_to_display( $product, array( 'price' => $product->get_variation_price( 'max' ) ) );
			if ( (float) $min !== (float) $max ) {
				$current = $this->price_text( $min ) . ' – ' . $this->price_text( $max );
				/* translators: 1: lowest price, 2: highest price */
				$label = sprintf( __( 'From %1$s to %2$s depending on the option', 'neoadaptive-ai-support' ), $this->price_text( $min ), $this->price_text( $max ) );
				return array( 'current' => $current, 'regular' => '', 'label' => $label );
			}
			$current     = $this->price_text( $min );
			$regular_min = wc_get_price_to_display( $product, array( 'price' => $product->get_variation_regular_price( 'min' ) ) );
			if ( $product->is_on_sale() && (float) $regular_min > (float) $min ) {
				$regular = $this->price_text( $regular_min );
			}
		} else {
			$current = $this->price_text( wc_get_price_to_display( $product ) );
			if ( $product->is_on_sale() && '' !== (string) $product->get_regular_price() ) {
				$regular_amount = wc_get_price_to_display( $product, array( 'price' => $product->get_regular_price() ) );
				if ( (float) $regular_amount > (float) wc_get_price_to_display( $product ) ) {
					$regular = $this->price_text( $regular_amount );
				}
			}
		}

		if ( '' !== $regular ) {
			/* translators: 1: sale price, 2: regular price */
			$label = sprintf( __( '%1$s (on sale, regular price %2$s)', 'neoadaptive-ai-support' ), $current, $regular );
		} else {
			$label = $current;
		}

		return array( 'current' => $current, 'regular' => $regular, 'label' => $label );
	}

	/**
	 * Products the AI was told about for this message, most relevant first.
	 *
	 * @return int[]
	 */
	public function get_prompt_product_ids() {
		return array_map( 'intval', $this->prompt_product_ids );
	}

	/**
	 * Invalidates the product context transients when products change.
	 *
	 * @param int $post_id Post ID.
	 */
	public function invalidate_product_cache( $post_id, $post = null ) {
		// `deleted_post` fires for every post type (revisions included).
		if ( $post instanceof WP_Post && 'product' !== $post->post_type && 'product_variation' !== $post->post_type ) {
			return;
		}
		// Each product's own line and the shared lists carry a version number in
		// their cache key: raising it makes every one of them stale at once, with
		// or without a persistent object cache. Saving a product fires several
		// hooks; once per request is enough.
		static $bumped = false;
		if ( $bumped ) {
			return;
		}
		$bumped = true;
		update_option( 'ecomai_product_cache_version', self::cache_version() + 1, true );
	}

	/**
	 * Number included in the cache keys of the product lines and lists.
	 *
	 * @return int
	 */
	private static function cache_version() {
		return (int) get_option( 'ecomai_product_cache_version', 0 );
	}

	/**
	 * Returns a lookup map of all published products: name → { url, price }.
	 * Used for post-processing AI replies to inject correct links.
	 *
	 * @return array Associative array keyed by lowercase product name.
	 */
	public function get_product_link_map() {
		$cat_opt   = get_option( 'ecomai_product_category', '' );
		$cache_key = 'ecomai_product_link_map_' . self::cache_version() . '_' . md5( $cat_opt ) . ECOMAI_Multilingual::cache_suffix();
		$cached    = get_transient( $cache_key );

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI-PRODUCTS] get_product_link_map called. Category filter: "' . $cat_opt . '"' );
		}

		if ( false !== $cached && is_array( $cached ) ) {
			// Invalidate if cached data is missing the image_url or id field (old formats).
			// The `id` field resolves a product name back to its WooCommerce ID.
			$first = reset( $cached );
			if ( $first && ( ! array_key_exists( 'image_url', $first ) || ! array_key_exists( 'id', $first ) || ! array_key_exists( 'price_label', $first ) ) ) {
				delete_transient( $cache_key );
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					ecomai_log( '[ECOMAI-PRODUCTS] Cache invalidated (old format). Rebuilding...' );
				}
			} else {
				if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
					ecomai_log( '[ECOMAI-PRODUCTS] Returning cached products: ' . count( $cached ) . ' items' );
				}
				return $cached;
			}
		}

		// Same products as the AI's default list: featured and best sellers,
		// within the configured category, up to the cap.
		$products = array_filter( array_map( 'wc_get_product', $this->select_products_for_prompt( array() ) ) );
		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI-PRODUCTS] Found ' . count( $products ) . ' products' );
		}

		$map = array();
		foreach ( $products as $product ) {
			$name  = trim( $product->get_name() );
			$parts = $this->get_price_parts( $product );
			$price = $parts['current'];
			$url   = $product->get_permalink();

			if ( empty( $name ) || empty( $url ) ) {
				continue;
			}

			$numeric_price = (float) $product->get_price();

			$image_id  = $product->get_image_id();
			$image_url = $image_id ? wp_get_attachment_image_url( $image_id, 'woocommerce_thumbnail' ) : '';
			// Fallback to WooCommerce placeholder image.
			if ( ! $image_url && function_exists( 'wc_placeholder_img_src' ) ) {
				$image_url = wc_placeholder_img_src( 'woocommerce_thumbnail' );
			}

			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				ecomai_log( '[ECOMAI-PRODUCTS] Processing product: ' . $name . ' | Image: ' . ( $image_url ? 'YES' : 'NO' ) );
			}

			$map[ mb_strtolower( $name ) ] = array(
				'id'            => (int) $product->get_id(),
				'name'          => $name,
				'url'           => $url,
				'price'         => $price ?: '',
				'regular_price' => $parts['regular'],
				'price_label'   => $parts['label'],
				'numeric_price' => $numeric_price,
				'image_url'     => $image_url ?: '',
			);
		}

		if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			ecomai_log( '[ECOMAI-PRODUCTS] Built product map with ' . count( $map ) . ' items' );
		}

		set_transient( $cache_key, $map, self::PRODUCT_TTL );

		return $map;
	}

	// -------------------------------------------------------------------------
	// Revenue Attribution Stats
	// -------------------------------------------------------------------------

	/**
	 * Returns revenue stats for orders attributed to chat conversations.
	 *
	 * Queries WooCommerce orders with `_ecomai_session_id` meta to calculate
	 * total revenue, order counts and AOV.
	 *
	 * @return array Revenue stats.
	 */
	public function get_revenue_stats( $period = '7d' ) {
		global $wpdb;

		// Normalize period. '1d' is a closed window: it covers yesterday's
		// full day and excludes today.
		$period = in_array( $period, array( '1d', '7d', '30d', 'all' ), true ) ? $period : '7d';

		// Human-readable label.
		$period_labels = array(
			'1d'  => __( 'Yesterday', 'neoadaptive-ai-support' ),
			'7d'  => __( 'Last 7 Days', 'neoadaptive-ai-support' ),
			'30d' => __( 'Last 30 Days', 'neoadaptive-ai-support' ),
			'all' => __( 'All Time', 'neoadaptive-ai-support' ),
		);

		$defaults = array(
			'period'               => $period,
			'period_label'         => $period_labels[ $period ],
			// Period-scoped totals (primary values used by dashboard).
			'total_revenue'        => 0,
			'total_orders'         => 0,
			'avg_order_value'      => 0,
			'conversion_rate'      => 0,
			'top_products'         => array(),
			// Always intraday regardless of period.
			'revenue_today'        => 0,
			'orders_today'         => 0,
			// Kept for backward compatibility with existing consumers.
			'revenue_7d'           => 0,
			'orders_7d'            => 0,
			'revenue_30d'          => 0,
			'orders_30d'           => 0,
			// All-time site comparison baseline.
			'site_avg_order_value' => 0,
			// Daily buckets (always 7 days for the chart).
			'daily_revenue'        => array(),
		);

		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_orders' ) ) {
			return $defaults;
		}

		$result = $defaults;
		$today  = current_time( 'Y-m-d' );

		// Period cutoff (inclusive start date) and optional end (exclusive). '1d' is a closed
		// window covering yesterday only; the rolling windows have no end.
		if ( '1d' === $period ) {
			$period_cutoff     = gmdate( 'Y-m-d', strtotime( $today . ' -1 day' ) ); // yesterday
			$period_end_cutoff = $today; // today (exclusive)
		} elseif ( '7d' === $period ) {
			$period_cutoff     = gmdate( 'Y-m-d', strtotime( $today . ' -6 days' ) );
			$period_end_cutoff = null;
		} elseif ( '30d' === $period ) {
			$period_cutoff     = gmdate( 'Y-m-d', strtotime( $today . ' -29 days' ) );
			$period_end_cutoff = null;
		} else {
			$period_cutoff     = null; // All time.
			$period_end_cutoff = null;
		}

		// Use HPOS-compatible queries if available, fallback to postmeta.
		$using_hpos = $this->is_using_hpos();

		if ( $using_hpos ) {
			$orders_table = esc_sql( $wpdb->prefix . 'wc_orders' );
			$meta_table   = esc_sql( $wpdb->prefix . 'wc_orders_meta' );

			// All chat-attributed orders (completed or processing).
			// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names are fixed names; no request data is interpolated.
			$all_chat = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT o.id AS order_id, o.total_amount, o.date_created_gmt
					 FROM {$orders_table} o
					 INNER JOIN {$meta_table} sess ON sess.order_id = o.id AND sess.meta_key = %s
					 WHERE o.status IN (%s, %s)
					 ORDER BY o.date_created_gmt DESC",
					'_ecomai_session_id',
					'wc-completed',
					'wc-processing'
				),
				ARRAY_A
			);
			// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
		} else {
			$all_chat = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT p.ID AS order_id,
					        pm_total.meta_value AS total_amount,
					        p.post_date_gmt AS date_created_gmt
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm_sess ON pm_sess.post_id = p.ID AND pm_sess.meta_key = %s
					 LEFT JOIN {$wpdb->postmeta} pm_total ON pm_total.post_id = p.ID AND pm_total.meta_key = %s
					 WHERE p.post_type = %s
					   AND p.post_status IN (%s, %s)
					 ORDER BY p.post_date_gmt DESC",
					'_ecomai_session_id',
					'_order_total',
					'shop_order',
					'wc-completed',
					'wc-processing'
				),
				ARRAY_A
			);
		}

		if ( ! is_array( $all_chat ) ) {
			$all_chat = array();
		}

		$seven_days_ago  = gmdate( 'Y-m-d', strtotime( $today . ' -6 days' ) );
		$thirty_days_ago = gmdate( 'Y-m-d', strtotime( $today . ' -29 days' ) );

		// Initialize daily revenue for 7-day chart.
		$daily_revenue = array();
		for ( $i = 6; $i >= 0; $i-- ) {
			$d = gmdate( 'Y-m-d', strtotime( $today . " -{$i} days" ) );
			$daily_revenue[ $d ] = array( 'revenue' => 0, 'orders' => 0 );
		}

		// Period-scoped order list (used for top products).
		$period_orders = array();

		foreach ( $all_chat as $row ) {
			$total       = (float) ( $row['total_amount'] ?? 0 );
			// The day of the order in the site's time zone, like $today.
			$order_date  = wp_date( 'Y-m-d', strtotime( $row['date_created_gmt'] . ' UTC' ) );

			// Intraday totals (always today, independent of period).
			if ( $order_date === $today ) {
				$result['revenue_today'] += $total;
				$result['orders_today']++;
			}

			// 7d/30d buckets (used by JS getRevForPeriod as fallback).
			if ( $order_date >= $seven_days_ago ) {
				$result['revenue_7d'] += $total;
				$result['orders_7d']++;
			}
			if ( $order_date >= $thirty_days_ago ) {
				$result['revenue_30d'] += $total;
				$result['orders_30d']++;
			}

			// Daily revenue chart (always last 7 days for the chart render).
			if ( isset( $daily_revenue[ $order_date ] ) ) {
				$daily_revenue[ $order_date ]['revenue'] += $total;
				$daily_revenue[ $order_date ]['orders']++;
			}

			// Period filter: skip orders outside the selected window for period-scoped metrics
			// (the upper bound applies to closed windows like '1d').
			if ( null !== $period_cutoff && $order_date < $period_cutoff ) {
				continue;
			}
			if ( null !== $period_end_cutoff && $order_date >= $period_end_cutoff ) {
				continue;
			}

			$period_orders[] = $row;

			$result['total_revenue'] += $total;
			$result['total_orders']++;
		}

		$result['daily_revenue'] = $daily_revenue;

		// Period-scoped AOV.
		if ( $result['total_orders'] > 0 ) {
			$result['avg_order_value'] = round( $result['total_revenue'] / $result['total_orders'], 2 );
		}

		// Site-wide AOV for comparison (always all-time — it's a baseline reference).
		if ( $using_hpos ) {
			$site_orders = esc_sql( $wpdb->prefix . 'wc_orders' );
			// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- the table name is a fixed name; no request data is interpolated.
			$site_avg = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT AVG(total_amount) FROM {$site_orders} WHERE status IN (%s, %s)",
					'wc-completed',
					'wc-processing'
				)
			);
			// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
		} else {
			$site_avg = $wpdb->get_var(
				$wpdb->prepare(
					"SELECT AVG( CAST( pm.meta_value AS DECIMAL(10,2) ) )
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID AND pm.meta_key = %s
					 WHERE p.post_type = %s AND p.post_status IN (%s, %s)",
					'_order_total',
					'shop_order',
					'wc-completed',
					'wc-processing'
				)
			);
		}
		$result['site_avg_order_value'] = $site_avg ? round( (float) $site_avg, 2 ) : 0;

		// Conversion rate: chat orders in period / qualified conversations in period.
		// The start date applies only when the period has one ("%d = 0" switches the condition off for "all time").
		$conv_table       = esc_sql( $wpdb->prefix . 'ecomai_conversations' );
		$has_cutoff       = null !== $period_cutoff ? 1 : 0;
		$qualified_convos = (int) $wpdb->get_var(
			$wpdb->prepare(
				"SELECT COUNT(*) FROM {$conv_table}
				 WHERE message_count >= 2
				   AND session_id NOT LIKE %s
				   AND ( archived = 0 OR archived IS NULL )
				   AND ( %d = 0 OR started_at >= %s )",
				$wpdb->esc_like( 'internal_' ) . '%',
				$has_cutoff,
				$has_cutoff ? $period_cutoff . ' 00:00:00' : ''
			)
		);
		if ( $qualified_convos > 0 ) {
			$result['conversion_rate'] = round( ( $result['total_orders'] / $qualified_convos ) * 100, 2 );
		}

		// Top products from period-scoped chat orders (up to 5).
		$result['top_products'] = $this->get_top_chat_products( $period_orders );

		// Round monetary values.
		$result['total_revenue'] = round( $result['total_revenue'], 2 );
		$result['revenue_today'] = round( $result['revenue_today'], 2 );
		$result['revenue_7d']    = round( $result['revenue_7d'], 2 );
		$result['revenue_30d']   = round( $result['revenue_30d'], 2 );

		/**
		 * Filters the revenue figures of the orders attributed to chats.
		 *
		 * @param array  $result    Figures of the period.
		 * @param int[]  $order_ids Ids of the period's orders.
		 * @param string $period    1d, 7d, 30d or all.
		 */
		$result = (array) apply_filters( 'ecomai_revenue_stats', $result, array_map( 'intval', wp_list_pluck( $period_orders, 'order_id' ) ), $period );

		return $result;
	}

	/**
	 * Check if WooCommerce is using HPOS (High-Performance Order Storage).
	 *
	 * @return bool
	 */
	private function is_using_hpos() {
		if ( class_exists( '\Automattic\WooCommerce\Utilities\OrderUtil' ) ) {
			return \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
		}
		return false;
	}

	/**
	 * Returns WooCommerce orders attributed to a given chat session.
	 *
	 * Looks up orders via `_ecomai_session_id` order meta (set at checkout for a
	 * customer who had a conversation shortly before).
	 *
	 * @param string $session_id   Chat session ID.
	 * @param array  $args         Optional query args.
	 *                             - include_items (bool) If true, also returns a compact items summary. Default false.
	 * @return array Array of order data rows. Each row:
	 *               [ 'id', 'number', 'total', 'currency', 'status', 'status_label',
	 *                 'date_created', 'date_timestamp', 'edit_url', 'attribution',
	 *                 'items' (optional) ]
	 */
	public function get_orders_for_session( $session_id, $args = array() ) {
		$session_id = is_string( $session_id ) ? trim( $session_id ) : '';
		if ( '' === $session_id ) {
			return array();
		}

		if ( ! class_exists( 'WooCommerce' ) || ! function_exists( 'wc_get_order' ) ) {
			return array();
		}

		$defaults = array(
			'include_items'  => false,
		);
		$args = wp_parse_args( $args, $defaults );

		global $wpdb;

		$order_ids = array();

		if ( $this->is_using_hpos() ) {
			$orders_table = esc_sql( $wpdb->prefix . 'wc_orders' );
			$meta_table   = esc_sql( $wpdb->prefix . 'wc_orders_meta' );

			// phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter -- table names and clauses are fixed names or values already prepared by this class; no request data is interpolated.
			$order_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT o.id
					 FROM {$orders_table} o
					 INNER JOIN {$meta_table} m ON m.order_id = o.id
					 WHERE m.meta_key = '_ecomai_session_id'
					   AND m.meta_value = %s
					 ORDER BY o.date_created_gmt DESC
					 LIMIT 20",
					$session_id
				)
			);
			// phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter
		} else {
			$order_ids = $wpdb->get_col(
				$wpdb->prepare(
					"SELECT DISTINCT p.ID
					 FROM {$wpdb->posts} p
					 INNER JOIN {$wpdb->postmeta} pm ON pm.post_id = p.ID
					 WHERE p.post_type = 'shop_order'
					   AND pm.meta_key = '_ecomai_session_id'
					   AND pm.meta_value = %s
					 ORDER BY p.post_date_gmt DESC
					 LIMIT 20",
					$session_id
				)
			);
		}

		if ( empty( $order_ids ) ) {
			return array();
		}

		$rows = array();
		foreach ( $order_ids as $oid ) {
			$order = wc_get_order( (int) $oid );
			if ( ! $order ) {
				continue;
			}

			$status = $order->get_status();

			$date_created = $order->get_date_created();
			$date_ts      = $date_created ? $date_created->getTimestamp() : 0;
			// European-style date: "5 Jan 2026 18:58" (day first, not US month-first).
			$date_str     = $date_created ? $date_created->date_i18n( 'j M Y H:i' ) : '';

			$status_labels = function_exists( 'wc_get_order_status_name' ) ? wc_get_order_status_name( $status ) : ucfirst( $status );

			$row = array(
				'id'               => $order->get_id(),
				'number'           => $order->get_order_number(),
				'total'            => (float) $order->get_total(),
				'total_formatted'  => function_exists( 'wc_price' ) ? html_entity_decode( wp_strip_all_tags( wc_price( $order->get_total(), array( 'currency' => $order->get_currency() ) ) ) ) : ( $order->get_currency() . ' ' . number_format( (float) $order->get_total(), 2 ) ),
				'currency'         => $order->get_currency(),
				'status'           => $status,
				'status_label'     => $status_labels,
				'date_created'     => $date_str,
				'date_timestamp'   => $date_ts,
				'edit_url'         => $order->get_edit_order_url(),
				'attribution'      => $order->get_meta( '_ecomai_attribution' ) ?: 'assisted',
				'billing_email'    => $order->get_billing_email(),
			);

			/**
			 * Filters the row of an order attributed to a chat.
			 *
			 * @param array    $row        Order row.
			 * @param WC_Order $order      Order.
			 * @param string   $session_id Session id.
			 */
			$row = (array) apply_filters( 'ecomai_attributed_order_row', $row, $order, $session_id );

			if ( $args['include_items'] ) {
				$items = array();
				foreach ( $order->get_items() as $item ) {
					$items[] = array(
						'name'     => $item->get_name(),
						'quantity' => $item->get_quantity(),
					);
				}
				$row['items'] = $items;
			}

			$rows[] = $row;
		}

		return $rows;
	}

	/**
	 * Get top products from chat-attributed orders.
	 *
	 * @param array $chat_orders Array of order rows.
	 * @return array Top products with name, quantity, revenue.
	 */
	private function get_top_chat_products( $chat_orders ) {
		if ( empty( $chat_orders ) ) {
			return array();
		}

		$order_ids = wp_list_pluck( $chat_orders, 'order_id' );
		if ( empty( $order_ids ) ) {
			return array();
		}

		// Limit to last 100 orders for performance.
		$order_ids = array_slice( $order_ids, 0, 100 );

		$product_totals = array();
		foreach ( $order_ids as $oid ) {
			$order = wc_get_order( $oid );
			if ( ! $order ) {
				continue;
			}
			foreach ( $order->get_items() as $item ) {
				$pid  = $item->get_product_id();
				$name = $item->get_name();
				$qty  = $item->get_quantity();
				$rev  = (float) $item->get_total();

				if ( ! isset( $product_totals[ $pid ] ) ) {
					$product_totals[ $pid ] = array(
						'name'     => $name,
						'quantity' => 0,
						'revenue'  => 0,
					);
				}
				$product_totals[ $pid ]['quantity'] += $qty;
				$product_totals[ $pid ]['revenue']  += $rev;
			}
		}

		// Sort by revenue descending.
		uasort( $product_totals, function( $a, $b ) {
			return $b['revenue'] <=> $a['revenue'];
		} );

		// Return top 5.
		$top = array();
		$i   = 0;
		foreach ( $product_totals as $pid => $data ) {
			if ( $i >= 5 ) {
				break;
			}
			$top[] = array(
				'product_id' => $pid,
				'name'       => $data['name'],
				'quantity'   => $data['quantity'],
				'revenue'    => round( $data['revenue'], 2 ),
			);
			$i++;
		}

		return $top;
	}

	// -------------------------------------------------------------------------
	// Private helpers
	// -------------------------------------------------------------------------

	/**
	 * Formats a WC_Product into a text block.
	 *
	 * @param WC_Product $product Product object.
	 * @return string
	 */
	private function format_product( $product ) {
		// Clean price text: get_price_html() carries hidden accessibility
		// sentences that turn into noise once the tags are stripped.
		$price_parts   = $this->get_price_parts( $product );
		$price_plain   = '' !== $price_parts['label'] ? $price_parts['label'] : 'Price not set';
		$categories    = wp_get_post_terms( $product->get_id(), 'product_cat', array( 'fields' => 'names' ) );
		$category_list = is_array( $categories ) ? implode( ', ', $categories ) : '';
		$stock         = $product->get_stock_status() === 'instock' ? 'In Stock' : 'Out of Stock';
		$url           = $product->get_permalink();
		$name          = $product->get_name();

		if ( $product->managing_stock() ) {
			$qty   = $product->get_stock_quantity();
			$stock .= ' (' . $qty . ' available)';
		}

		// Pre-formatted markdown link for the AI to use directly.
		$line   = "- [{$name}]({$url}) — {$price_plain}\n";
		$rating = ECOMAI_Product_Reviews::rating_text( $product );
		$line  .= "  ID: {$product->get_id()} | SKU: {$product->get_sku()} | Categories: {$category_list} | Stock: {$stock}" . ( '' !== $rating ? " | {$rating}" : '' ) . "\n";

		$short_desc = wp_strip_all_tags( $product->get_short_description() );
		if ( $short_desc ) {
			$line .= "  Summary: " . wp_trim_words( $short_desc, 30 ) . "\n";
		}

		// Custom fields (ACF): sizes, materials and the like, kept short.
		$fields = ECOMAI_Custom_Fields::text( $product->get_id(), 400 );
		if ( '' !== $fields ) {
			$line .= '  Details: ' . str_replace( "\n", '; ', $fields ) . "\n";
		}

		// Variable product: the price range is already in the price above.
		if ( $product->is_type( 'variable' ) ) {
			$line .= "  Variants: " . count( $product->get_children() ) . " options\n";
		}

		return $line;
	}

}
