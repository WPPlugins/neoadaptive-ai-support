<?php
/**
 * Admin AJAX handlers for canned responses.
 *
 * Moved out of ECOMAI_Admin (which creates this object) so each subject has its own file;
 * the handlers and their AJAX actions are unchanged.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Admin AJAX handlers for canned responses.
 */
class ECOMAI_Admin_Canned_Actions {

	/**
	 * Registers the AJAX actions handled here.
	 */
	public function __construct() {
		add_action( 'wp_ajax_ecomai_get_canned_responses', array( $this, 'ajax_get_canned_responses' ) );
		add_action( 'wp_ajax_ecomai_get_canned_response', array( $this, 'ajax_get_canned_response' ) );
		add_action( 'wp_ajax_ecomai_create_canned_response', array( $this, 'ajax_create_canned_response' ) );
		add_action( 'wp_ajax_ecomai_install_canned_response_templates', array( $this, 'ajax_install_canned_response_templates' ) );
		add_action( 'wp_ajax_ecomai_update_canned_response', array( $this, 'ajax_update_canned_response' ) );
		add_action( 'wp_ajax_ecomai_toggle_canned_response_active', array( $this, 'ajax_toggle_canned_response_active' ) );
		add_action( 'wp_ajax_ecomai_delete_canned_category', array( $this, 'ajax_delete_canned_category' ) );
		add_action( 'wp_ajax_ecomai_delete_canned_response', array( $this, 'ajax_delete_canned_response' ) );
		add_action( 'wp_ajax_ecomai_use_canned_response', array( $this, 'ajax_use_canned_response' ) );
		add_action( 'wp_ajax_ecomai_reorder_canned_responses', array( $this, 'ajax_reorder_canned_responses' ) );
	}

	/**
	 * Get all canned responses for the modal
	 */
	public function ajax_get_canned_responses() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		$responses = ECOMAI_Canned_Responses::get_all( true );
		$categories = ECOMAI_Canned_Responses::get_categories();

		// Add truncated preview to each response
		foreach ( $responses as $response ) {
			$response->preview = $this->truncate_text( $response->content, 70 );
		}

		wp_send_json_success( array(
			'responses'  => $responses,
			'categories' => $categories,
			'total'      => count( $responses ),
		) );
	}

	/**
	 * Truncate text to a maximum length, breaking at word boundaries
	 *
	 * @param string $text      Text to truncate
	 * @param int    $max_chars Maximum characters (default: 80)
	 * @return string Truncated text with ellipsis if needed
	 */
	private function truncate_text( $text, $max_chars = 80 ) {
		if ( empty( $text ) ) {
			return '';
		}

		$text = trim( $text );

		if ( strlen( $text ) <= $max_chars ) {
			return $text;
		}

		// Truncate and find last space to avoid cutting words
		$truncated = substr( $text, 0, $max_chars );
		$last_space = strrpos( $truncated, ' ' );

		if ( $last_space > 0 ) {
			$truncated = substr( $truncated, 0, $last_space );
		}

		return rtrim( $truncated ) . '...';
	}

	/**
	 * Get single canned response for editing
	 */
	public function ajax_get_canned_response() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$id = intval( $_POST['id'] ?? 0 );

		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid ID', 'neoadaptive-ai-support' ) ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		$response = ECOMAI_Canned_Responses::get( $id );

		if ( ! $response ) {
			wp_send_json_error( array( 'message' => __( 'Response not found', 'neoadaptive-ai-support' ) ) );
		}

		wp_send_json_success( array(
			'id' => $response->id,
			'title' => $response->title,
			'content' => $response->content,
			'category' => $response->category,
			'active' => (bool) $response->active,
			'usage_count' => $response->usage_count,
		) );
	}

	/**
	 * Create new canned response
	 */
	public function ajax_create_canned_response() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$title   = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$content = wp_kses_post( wp_unslash( $_POST['content'] ?? '' ) );
		$category = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
		$active = intval( $_POST['active'] ?? 1 );

		if ( ! $title || ! $content ) {
			wp_send_json_error( array( 'message' => __( 'Title and content are required', 'neoadaptive-ai-support' ) ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		$id = ECOMAI_Canned_Responses::create( array(
			'title'    => $title,
			'content'  => $content,
			'category' => $category,
			'active'   => $active,
		) );

		if ( $id ) {
			wp_send_json_success( array(
				'message' => __( 'Canned response created', 'neoadaptive-ai-support' ),
				'id' => $id,
			) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to create canned response', 'neoadaptive-ai-support' ) ) );
		}
	}

	/**
	 * Starter canned-response templates for agent takeover.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	public function get_canned_response_templates() {
		return array(
			array(
				'id'       => 'agent-welcome',
				'title'    => __( 'Agent welcome', 'neoadaptive-ai-support' ),
				'category' => __( 'Agent Essentials', 'neoadaptive-ai-support' ),
				'content'  => __( 'Hi {user_name}, thanks for reaching out. I\'m {agent_name}, and I\'ll be helping you from here. I\'ve got your conversation open, so give me a moment to review the details.', 'neoadaptive-ai-support' ),
			),
			array(
				'id'       => 'thank-you-close',
				'title'    => __( 'Thank you and wrap-up', 'neoadaptive-ai-support' ),
				'category' => __( 'Agent Essentials', 'neoadaptive-ai-support' ),
				'content'  => __( 'Thanks for chatting with us, {user_name}. I\'m glad I could help today. If anything else comes up, just reply here or start a new chat and we\'ll pick it up from there.', 'neoadaptive-ai-support' ),
			),
			array(
				'id'       => 'checking-details',
				'title'    => __( 'Checking the details', 'neoadaptive-ai-support' ),
				'category' => __( 'Agent Essentials', 'neoadaptive-ai-support' ),
				'content'  => __( 'I\'m checking that for you now, {user_name}. I\'d rather verify the details than guess, so please give me a minute and I\'ll come back with the clearest answer.', 'neoadaptive-ai-support' ),
			),
		);
	}

	/**
	 * AJAX: install starter canned responses.
	 */
	public function ajax_install_canned_response_templates() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		// The answers go to customers: written in the shop's language, whoever clicks the button.
		// Their titles in the language of this request still count as installed.
		$request_templates = $this->get_canned_response_templates();
		$templates         = ECOMAI_Core::in_site_language( array( $this, 'get_canned_response_templates' ) );
		$existing  = ECOMAI_Canned_Responses::get_all( false );
		$existing_titles = array();
		foreach ( $existing as $response ) {
			$existing_titles[ strtolower( trim( (string) $response->title ) ) ] = true;
		}

		$installed = 0;
		$skipped   = 0;
		$failed    = 0;
		$count     = count( $existing );

		foreach ( $templates as $index => $template ) {
			$title_key = strtolower( trim( (string) $template['title'] ) );
			$other_key = isset( $request_templates[ $index ]['title'] ) ? strtolower( trim( (string) $request_templates[ $index ]['title'] ) ) : $title_key;
			if ( isset( $existing_titles[ $title_key ] ) || isset( $existing_titles[ $other_key ] ) ) {
				$skipped++;
				continue;
			}

			$id = ECOMAI_Canned_Responses::create( array(
				'title'      => $template['title'],
				'content'    => $template['content'],
				'category'   => $template['category'],
				'active'     => 1,
				'sort_order' => $count + $index + 1,
			) );

			if ( $id ) {
				$installed++;
				$count++;
				$existing_titles[ $title_key ] = true;
			} else {
				$failed++;
			}
		}

		if ( $installed > 0 ) {
			$summary = sprintf(
				/* translators: %d: installed canned response count */
				_n( 'Installed %d starter response.', 'Installed %d starter responses.', $installed, 'neoadaptive-ai-support' ),
				$installed
			);
		} else {
			$summary = __( 'Starter responses are already installed.', 'neoadaptive-ai-support' );
		}

		wp_send_json_success( array(
			'installed' => $installed,
			'skipped'   => $skipped,
			'failed'    => $failed,
			'summary'   => $summary,
		) );
	}

	/**
	 * Update canned response
	 */
	public function ajax_update_canned_response() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$id      = intval( $_POST['id'] ?? 0 );
		$title   = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$content = wp_kses_post( wp_unslash( $_POST['content'] ?? '' ) );
		$category = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
		$active = intval( $_POST['active'] ?? 1 );

		if ( ! $id || ! $title || ! $content ) {
			wp_send_json_error( array( 'message' => __( 'ID, title and content are required', 'neoadaptive-ai-support' ) ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		$updated = ECOMAI_Canned_Responses::update( $id, array(
			'title'    => $title,
			'content'  => $content,
			'category' => $category,
			'active'   => $active,
		) );

		if ( $updated ) {
			wp_send_json_success( array( 'message' => __( 'Canned response updated', 'neoadaptive-ai-support' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to update canned response', 'neoadaptive-ai-support' ) ) );
		}
	}

	/**
	 * Toggle a canned response's active flag (lightweight endpoint — only needs id + active).
	 *
	 * Used by the canned-responses list view's per-row toggle.
	 */
	public function ajax_toggle_canned_response_active() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$id     = intval( $_POST['id'] ?? 0 );
		$active = intval( $_POST['active'] ?? 0 ) ? 1 : 0;

		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid ID', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$table   = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );
		$updated = $wpdb->update(
			$table,
			array( 'active' => $active, 'updated_at' => current_time( 'mysql' ) ),
			array( 'id' => $id ),
			array( '%d', '%s' ),
			array( '%d' )
		);

		if ( $updated !== false ) {
			wp_send_json_success( array( 'active' => $active ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to update', 'neoadaptive-ai-support' ) ) );
		}
	}

	/**
	 * Delete a canned-response category by clearing it from every row that uses
	 * it. Categories aren't a separate table — they're a free-text field on each
	 * canned response — so "deleting" means setting category='' on all matching
	 * rows. The responses themselves are kept intact.
	 */
	public function ajax_delete_canned_category() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$category = sanitize_text_field( wp_unslash( $_POST['category'] ?? '' ) );
		if ( '' === $category ) {
			wp_send_json_error( array( 'message' => __( 'Category required', 'neoadaptive-ai-support' ) ) );
		}

		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );
		$updated = $wpdb->update(
			$table,
			array( 'category' => '', 'updated_at' => current_time( 'mysql' ) ),
			array( 'category' => $category ),
			array( '%s', '%s' ),
			array( '%s' )
		);

		if ( $updated === false ) {
			wp_send_json_error( array( 'message' => __( 'Failed to delete category', 'neoadaptive-ai-support' ) ) );
		}

		wp_send_json_success( array( 'cleared' => (int) $updated ) );
	}

	/**
	 * Delete canned response
	 */
	public function ajax_delete_canned_response() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$id = intval( $_POST['id'] ?? 0 );

		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid ID', 'neoadaptive-ai-support' ) ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		$deleted = ECOMAI_Canned_Responses::delete( $id );

		if ( $deleted ) {
			wp_send_json_success( array( 'message' => __( 'Canned response deleted', 'neoadaptive-ai-support' ) ) );
		} else {
			wp_send_json_error( array( 'message' => __( 'Failed to delete canned response', 'neoadaptive-ai-support' ) ) );
		}
	}

	/**
	 * Log usage of canned response
	 */
	public function ajax_use_canned_response() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! ECOMAI_Admin::can_handle_conversations() ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$id = intval( $_POST['id'] ?? 0 );

		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid ID', 'neoadaptive-ai-support' ) ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		ECOMAI_Canned_Responses::increment_usage( $id );

		wp_send_json_success( array( 'message' => 'Usage recorded' ) );
	}

	/**
	 * Reorder canned responses via drag-and-drop.
	 */
	public function ajax_reorder_canned_responses() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Insufficient permissions', 'neoadaptive-ai-support' ) ) );
		}

		$order = isset( $_POST['order'] ) ? array_map( 'absint', (array) wp_unslash( $_POST['order'] ) ) : array();

		if ( empty( $order ) ) {
			wp_send_json_error( array( 'message' => __( 'No order data provided', 'neoadaptive-ai-support' ) ) );
		}

		require_once plugin_dir_path( __FILE__ ) . '../includes/class-ecomai-canned-responses.php';

		$order_map = array();
		foreach ( $order as $index => $id ) {
			$order_map[ intval( $id ) ] = intval( $index );
		}

		ECOMAI_Canned_Responses::reorder( $order_map );

		wp_send_json_success( array( 'message' => __( 'Order saved', 'neoadaptive-ai-support' ) ) );
	}
}
