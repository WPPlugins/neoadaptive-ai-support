<?php
/**
 * Product reviews for the AI: every product line carries its rating, and when a visitor asks what
 * customers think, a few real reviews of the product of the page or of the products in question
 * (recent ones, and a critical one when there is one) are added to the prompt. Reviewer names are
 * never given. No AI request: the AI sums the reviews up itself while answering. Switch:
 * Behavior → Features → "Use Product Reviews" (option ecomai_reviews_in_answers).
 *
 * @package NeoAdaptive_AI_Support
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Product reviews as text.
 */
class ECOMAI_Product_Reviews {

	/**
	 * Reviews quoted per product.
	 */
	const PER_PRODUCT = 3;

	/**
	 * Products whose reviews are quoted.
	 */
	const MAX_PRODUCTS = 3;

	/**
	 * Registers the hooks: a new, edited or removed review refreshes what the AI is told.
	 */
	public static function init() {
		foreach ( array( 'wp_insert_comment', 'edit_comment', 'deleted_comment', 'trashed_comment', 'untrashed_comment' ) as $hook ) {
			add_action( $hook, array( __CLASS__, 'review_changed' ) );
		}
		add_action( 'wp_set_comment_status', array( __CLASS__, 'review_changed' ) );
	}

	/**
	 * Whether reviews are used.
	 *
	 * @return bool
	 */
	public static function enabled() {
		return (bool) get_option( 'ecomai_reviews_in_answers', 1 ) && 'no' !== get_option( 'woocommerce_enable_reviews', 'yes' );
	}

	/**
	 * Refreshes the product lines when a review of a product changes.
	 *
	 * @param int $comment_id Comment id.
	 * @return void
	 */
	public static function review_changed( $comment_id ) {
		$comment = get_comment( $comment_id );
		if ( $comment && 'product' === get_post_type( (int) $comment->comment_post_ID ) ) {
			// Raising the version makes every product line and review summary stale at once.
			update_option( 'ecomai_product_cache_version', (int) get_option( 'ecomai_product_cache_version', 0 ) + 1, true );
		}
	}

	/**
	 * Rating of a product for its line in the product list.
	 *
	 * @param WC_Product $product Product.
	 * @return string "Rating: 4.6/5 (23 reviews)", or '' with no review.
	 */
	public static function rating_text( $product ) {
		if ( ! self::enabled() || ! $product || ! $product->get_reviews_allowed() ) {
			return '';
		}
		$count = (int) $product->get_review_count();
		if ( $count < 1 ) {
			return '';
		}
		return 'Rating: ' . self::number( (float) $product->get_average_rating() ) . '/5 (' . $count . ( 1 === $count ? ' review)' : ' reviews)' );
	}

	/**
	 * Whether a message asks what customers think.
	 *
	 * @param string $message Visitor's message.
	 * @return bool
	 */
	public static function asks_about_reviews( $message ) {
		$pattern = '/\b(reviews?|reviewed|ratings?|rated|stars?|testimonials?|feedback|opinions?|worth (it|the money)|what (do|did) (people|customers|buyers|others) (think|say)|avis|notes? (des )?clients|étoiles|etoiles|témoignages?|temoignages?|retours? (clients?|d\'expérience|d\'experience)|(qu\'en|que) pensent|les (gens|clients) (en )?(pensent|disent)|satisfaits?|reseñas?|opiniones|valoraci[oó]n(es)?|bewertung(en)?|rezension(en)?|erfahrungen|recensioni?|opinioni|beoordelingen|recensies)\b/iu';
		return 1 === preg_match( $pattern, (string) $message );
	}

	/**
	 * Prompt section with real reviews, when the visitor asks what customers think.
	 *
	 * @param array $context     Context: user_message, type, product_id.
	 * @param int[] $product_ids Products of the prompt, most relevant first.
	 * @return string
	 */
	public static function prompt_block( array $context, array $product_ids ) {
		if ( ! self::enabled() || ! self::asks_about_reviews( (string) ( $context['user_message'] ?? '' ) ) || ! function_exists( 'wc_get_product' ) ) {
			return '';
		}
		$ids = array();
		if ( ! empty( $context['product_id'] ) && 'product' === ( $context['type'] ?? '' ) ) {
			$ids[] = ECOMAI_Multilingual::translated_id( absint( $context['product_id'] ) );
		}
		$ids    = array_slice( array_values( array_unique( array_merge( $ids, array_map( 'intval', $product_ids ) ) ) ), 0, self::MAX_PRODUCTS );
		$blocks = array();
		foreach ( $ids as $id ) {
			$text = self::product_reviews( $id );
			if ( '' !== $text ) {
				$blocks[] = $text;
			}
		}
		$intro = "\n\n## Customer Reviews\nThese are real reviews left by customers on the product pages. When the visitor asks what customers think, sum them up honestly, criticism included, and say how many reviews there are. Quote only from these reviews; never invent a review, a rating or a number of reviews, and never name a reviewer.";
		if ( ! $blocks ) {
			return $intro . " None of the products in question has a review yet: say so.\n";
		}
		return $intro . "\n\n" . implode( "\n\n", $blocks ) . "\n";
	}

	/**
	 * A product's rating and a few of its reviews (cached until a review or the product changes).
	 *
	 * @param int $product_id Product id.
	 * @return string '' with no approved review.
	 */
	public static function product_reviews( $product_id ) {
		$product = wc_get_product( absint( $product_id ) );
		if ( ! $product || 'publish' !== $product->get_status() || ! $product->get_reviews_allowed() ) {
			return '';
		}
		$key  = 'ecomai_reviews_' . (int) get_option( 'ecomai_product_cache_version', 0 ) . '_' . $product->get_id();
		$text = get_transient( $key );
		if ( false !== $text ) {
			return (string) $text;
		}
		$reviews = get_comments(
			array(
				'post_id' => $product->get_id(),
				'status'  => 'approve',
				'type'    => 'review',
				'number'  => 50,
				'orderby' => 'comment_date_gmt',
				'order'   => 'DESC',
			)
		);
		$text = '';
		if ( $reviews ) {
			$rated = array();
			$stars = array_fill( 1, 5, 0 );
			foreach ( $reviews as $review ) {
				$r = (int) get_comment_meta( $review->comment_ID, 'rating', true );
				if ( $r >= 1 && $r <= 5 ) {
					++$stars[ $r ];
				}
				$rated[] = array( $review, $r );
			}
			// The most recent ones, and the most recent critical one (3 stars or fewer) if none of them is.
			$pick     = array_slice( $rated, 0, self::PER_PRODUCT );
			$critical = array_filter(
				$pick,
				function ( $row ) {
					return $row[1] > 0 && $row[1] <= 3;
				}
			);
			if ( ! $critical ) {
				foreach ( array_slice( $rated, self::PER_PRODUCT ) as $row ) {
					if ( $row[1] > 0 && $row[1] <= 3 ) {
						$pick[ count( $pick ) - 1 ] = $row;
						break;
					}
				}
			}
			$count = max( (int) $product->get_review_count(), count( $reviews ) );
			$split = array();
			foreach ( array( 5, 4, 3, 2, 1 ) as $n ) {
				if ( $stars[ $n ] ) {
					$split[] = $n . ' stars: ' . $stars[ $n ];
				}
			}
			$text = '"' . wp_strip_all_tags( $product->get_name() ) . '": ' . self::number( (float) $product->get_average_rating() ) . '/5 from ' . $count . ( 1 === $count ? ' review' : ' reviews' ) . ( $split ? ' (' . implode( ', ', $split ) . ')' : '' ) . '.';
			foreach ( $pick as $row ) {
				$body = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( $row[0]->comment_content ) ) );
				if ( '' === $body ) {
					continue;
				}
				$body     = wp_trim_words( $body, 45, '…' );
				$verified = 'yes' === get_option( 'woocommerce_review_rating_verification_label', 'yes' ) && function_exists( 'wc_review_is_from_verified_owner' ) && wc_review_is_from_verified_owner( $row[0]->comment_ID );
				$text    .= "\n- " . ( $row[1] ? $row[1] . '/5' : 'No rating' ) . ', ' . mysql2date( 'M Y', $row[0]->comment_date ) . ( $verified ? ', verified buyer' : '' ) . ': "' . $body . '"';
			}
		}
		set_transient( $key, $text, DAY_IN_SECONDS );
		return $text;
	}

	/**
	 * A rating as "4.6" or "5".
	 *
	 * @param float $n Rating.
	 * @return string
	 */
	private static function number( $n ) {
		return rtrim( rtrim( number_format( $n, 1, '.', '' ), '0' ), '.' );
	}
}
