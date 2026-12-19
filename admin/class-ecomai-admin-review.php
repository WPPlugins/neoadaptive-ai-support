<?php
/**
 * A request for a review on WordPress.org, kept within the plugin directory's guidelines. The
 * card is shown only on this plugin's Dashboard, only to administrators, only once the assistant
 * has been in use for a while (two weeks and ten answered conversations), never with a reward, and
 * it goes away for good with one click ("Don't ask again", or once the review link is opened).
 * "Maybe later" hides it for a month.
 *
 * Besides the card there is one quiet, permanent text link, rate_link(): in the footer of the
 * plugin's own screens and in its row on the Plugins screen. It asks for nothing and cannot be
 * dismissed, because it is not a notice.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Review request card of the Dashboard.
 */
class ECOMAI_Admin_Review {

	/**
	 * Option: 'never' (asked not to see it again or opened the review page), or the time until which
	 * the card is hidden ("Maybe later").
	 */
	const OPTION = 'ecomai_review_request';

	/**
	 * Option: when the plugin was first seen in the admin.
	 */
	const FIRST_SEEN = 'ecomai_first_seen';

	/**
	 * Days of use before the card can show.
	 */
	const MIN_DAYS = 14;

	/**
	 * Answered conversations before the card can show.
	 */
	const MIN_CONVERSATIONS = 10;

	/**
	 * Registers the hooks.
	 */
	public function __construct() {
		add_action( 'admin_init', array( __CLASS__, 'note_first_seen' ) );
		add_action( 'wp_ajax_ecomai_review_request', array( $this, 'ajax_answer' ) );
	}

	/**
	 * Remembers when the plugin was first seen (once).
	 *
	 * @return void
	 */
	public static function note_first_seen() {
		if ( false === get_option( self::FIRST_SEEN, false ) ) {
			add_option( self::FIRST_SEEN, time(), '', false );
		}
	}

	/**
	 * Where the review is written.
	 *
	 * @return string
	 */
	public static function review_url() {
		/**
		 * Address of the review form.
		 *
		 * @param string $url Default: the plugin's reviews on WordPress.org.
		 */
		return (string) apply_filters( 'ecomai_review_url', 'https://wordpress.org/support/plugin/neoadaptive-ai-support/reviews/#new-post' );
	}

	/**
	 * A plain link to the review form, for the two quiet places where it is always there: the
	 * footer of the plugin's own screens and the plugin's row on the Plugins screen. No reward, no
	 * counter, no notice. Empty when review requests are switched off (filter below).
	 *
	 * @return string HTML link (escaped), or ''.
	 */
	public static function rate_link() {
		/** This filter is documented in ECOMAI_Admin_Review::due(). */
		if ( ! apply_filters( 'ecomai_show_review_request', true ) ) {
			return '';
		}
		return sprintf(
			'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',
			esc_url( self::review_url() ),
			esc_html__( 'Rate this plugin on WordPress.org', 'neoadaptive-ai-support' )
		);
	}

	/**
	 * Conversations the assistant took part in (test conversations left out).
	 *
	 * @return int
	 */
	private static function answered_conversations() {
		global $wpdb;
		$table = $wpdb->prefix . 'ecomai_conversations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table, fixed name.
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE message_count >= 2" );
	}

	/**
	 * Whether the card is shown now.
	 *
	 * @return bool
	 */
	public static function due() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}
		/**
		 * Whether the review request may be shown at all (false never shows it).
		 *
		 * @param bool $show Default true.
		 */
		if ( ! apply_filters( 'ecomai_show_review_request', true ) ) {
			return false;
		}
		$state = get_option( self::OPTION, '' );
		if ( 'never' === $state || ( is_numeric( $state ) && (int) $state > time() ) ) {
			return false;
		}
		$first = (int) get_option( self::FIRST_SEEN, 0 );
		if ( ! $first || time() - $first < self::MIN_DAYS * DAY_IN_SECONDS ) {
			return false;
		}
		return self::answered_conversations() >= self::MIN_CONVERSATIONS;
	}

	/**
	 * Prints the card on the Dashboard when it is due. Its buttons are handled by the Dashboard
	 * screen script (admin/assets/screens/dashboard.js).
	 *
	 * @return void
	 */
	public static function render_card() {
		if ( ! self::due() ) {
			return;
		}
		?>
		<div class="ecomai-card ecomai-review-card" id="ecomai-review-card" role="region" aria-label="<?php esc_attr_e( 'Review request', 'neoadaptive-ai-support' ); ?>" style="margin-bottom:20px;">
			<div class="ecomai-card-body" style="display:flex;flex-wrap:wrap;align-items:center;gap:12px 20px;">
				<p style="margin:0;flex:1 1 320px;">
					<strong><?php esc_html_e( 'Is the assistant helping your shop?', 'neoadaptive-ai-support' ); ?></strong>
					<?php esc_html_e( 'A short review on WordPress.org helps other shop owners find it. It only takes a minute.', 'neoadaptive-ai-support' ); ?>
				</p>
				<div style="display:flex;flex-wrap:wrap;gap:8px;">
					<a class="ecomai-btn ecomai-btn-primary" href="<?php echo esc_url( self::review_url() ); ?>" target="_blank" rel="noopener noreferrer" data-ecomai-review="never"><?php esc_html_e( 'Leave a review', 'neoadaptive-ai-support' ); ?></a>
					<button type="button" class="ecomai-btn ecomai-btn-secondary" data-ecomai-review="later"><?php esc_html_e( 'Maybe later', 'neoadaptive-ai-support' ); ?></button>
					<button type="button" class="ecomai-btn ecomai-btn-ghost" data-ecomai-review="never"><?php esc_html_e( "Don't ask again", 'neoadaptive-ai-support' ); ?></button>
				</div>
			</div>
		</div>
		<?php
	}

	/**
	 * Saves the answer: "never" or "later" (hidden for 30 days).
	 *
	 * @return void
	 */
	public function ajax_answer() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Not allowed.', 'neoadaptive-ai-support' ) ), 403 );
		}
		$answer = isset( $_POST['answer'] ) ? sanitize_key( wp_unslash( $_POST['answer'] ) ) : '';
		update_option( self::OPTION, 'never' === $answer ? 'never' : (string) ( time() + 30 * DAY_IN_SECONDS ), false );
		wp_send_json_success();
	}
}
