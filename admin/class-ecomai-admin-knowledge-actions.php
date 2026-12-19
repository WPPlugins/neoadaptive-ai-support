<?php
/**
 * Admin AJAX handlers for the Knowledge Base: snippets, documents, starter templates, knowledge gaps, test question and site pages.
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
 * Admin AJAX handlers for the Knowledge Base: snippets, documents, starter templates, knowledge gaps, test question and site pages.
 */
class ECOMAI_Admin_Knowledge_Actions {

	/**
	 * Registers the AJAX actions handled here.
	 */
	public function __construct() {
		add_action( 'wp_ajax_ecomai_kb_test_question', array( $this, 'ajax_kb_test_question' ) );
		add_action( 'wp_ajax_ecomai_get_kb_health', array( $this, 'ajax_get_kb_health' ) );
		add_action( 'wp_ajax_ecomai_snippet_from_gap', array( $this, 'ajax_snippet_from_gap' ) );
		add_action( 'wp_ajax_ecomai_kb_dismiss_gap', array( $this, 'ajax_kb_dismiss_gap' ) );
		add_action( 'wp_ajax_ecomai_sync_site_pages_now', array( $this, 'ajax_sync_site_pages_now' ) );
		add_action( 'wp_ajax_ecomai_refresh_site_page', array( $this, 'ajax_refresh_site_page' ) );
		add_action( 'wp_ajax_ecomai_toggle_site_page_exclude', array( $this, 'ajax_toggle_site_page_exclude' ) );
		add_action( 'wp_ajax_ecomai_set_site_page_mode', array( $this, 'ajax_set_site_page_mode' ) );
		add_action( 'wp_ajax_ecomai_delete_site_page', array( $this, 'ajax_delete_site_page' ) );
		add_action( 'wp_ajax_ecomai_save_site_pages_settings', array( $this, 'ajax_save_site_pages_settings' ) );
		add_action( 'wp_ajax_ecomai_upload_document', array( $this, 'ajax_upload_document' ) );
		add_action( 'wp_ajax_ecomai_save_snippet', array( $this, 'ajax_save_snippet' ) );
		add_action( 'wp_ajax_ecomai_delete_snippet', array( $this, 'ajax_delete_snippet' ) );
		add_action( 'wp_ajax_ecomai_get_snippet', array( $this, 'ajax_get_snippet' ) );
		add_action( 'wp_ajax_ecomai_get_snippets', array( $this, 'ajax_get_snippets' ) );
		add_action( 'wp_ajax_ecomai_kb_install_missing_templates', array( $this, 'ajax_kb_install_missing_templates' ) );
		add_action( 'wp_ajax_ecomai_kb_restore_default_templates', array( $this, 'ajax_kb_restore_default_templates' ) );
		add_action( 'wp_ajax_ecomai_get_documents', array( $this, 'ajax_get_documents' ) );
		add_action( 'wp_ajax_ecomai_reread_document', array( $this, 'ajax_reread_document' ) );
		add_action( 'wp_ajax_ecomai_delete_document', array( $this, 'ajax_delete_document' ) );
	}

	/**
	 * Test My Knowledge: asks the AI one sample question with the instructions the chat would
	 * get (ECOMAI()->inspect_system_prompt()) and returns the raw reply, the model, the size of
	 * the instructions and the time taken. Nothing is saved and nothing in the reply is acted
	 * on. Each call costs one AI request. Admin only (manage_options + nonce).
	 */
	public function ajax_kb_test_question() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// Validate inputs.
		$question = isset( $_POST['question'] ) ? sanitize_textarea_field( wp_unslash( $_POST['question'] ) ) : '';
		if ( '' === trim( $question ) ) {
			wp_send_json_error( array( 'message' => __( 'Please enter a question.', 'neoadaptive-ai-support' ) ) );
		}

		$page_type = isset( $_POST['page_type'] ) ? sanitize_text_field( wp_unslash( $_POST['page_type'] ) ) : 'general';
		// Whitelist page types to the documented list; matches what the
		// Prompt Inspector accepts.
		$allowed_page_types = array( 'general', 'product', 'cart', 'checkout', 'account', 'category' );
		if ( ! in_array( $page_type, $allowed_page_types, true ) ) {
			$page_type = 'general';
		}

		// The context the instructions are built from. No session: the test is a first message
		// of a new visitor.
		$context = array(
			'session_id' => '',
			'type'       => $page_type,
		);
		/**
		 * Filters the context of a test question asked from the Knowledge Base screen.
		 *
		 * @param array $context Context.
		 */
		$context = (array) apply_filters( 'ecomai_kb_test_context', $context );

		// Compile the system prompt — same code path as a live AI request.
		$system_prompt = ECOMAI()->inspect_system_prompt( $context );

		// Build the messages array. Single user turn, no history.
		$messages = array(
			array(
				'role'    => 'user',
				'content' => $question,
			),
		);

		// Time the AI call for diagnostics.
		$start_ts = microtime( true );

		// Call ECOMAI_API_Handler::complete(). Returns the assistant string
		// or WP_Error on failure.
		if ( ! isset( ECOMAI()->api ) || ! method_exists( ECOMAI()->api, 'complete' ) ) {
			wp_send_json_error( array( 'message' => __( 'AI provider is not configured.', 'neoadaptive-ai-support' ) ) );
		}

		$reply = ECOMAI()->api->complete( $system_prompt, $messages );
		if ( is_string( $reply ) ) {
			// Same source links as in the chat.
			$reply = ECOMAI()->knowledge->apply_sources( $reply );
		}

		$elapsed_ms = round( ( microtime( true ) - $start_ts ) * 1000, 1 );

		if ( is_wp_error( $reply ) ) {
			wp_send_json_error( array(
				'message' => sprintf(
					/* translators: %s: error message from the AI provider */
					__( 'AI provider returned an error: %s', 'neoadaptive-ai-support' ),
					$reply->get_error_message()
				),
				'error_code' => $reply->get_error_code(),
				'elapsed_ms' => $elapsed_ms,
			) );
		}

		// Compute prompt stats for the result panel.
		$prompt_chars  = strlen( $system_prompt );
		$prompt_tokens = (int) ceil( $prompt_chars / 4 );

		wp_send_json_success( array(
			'reply'         => is_string( $reply ) ? $reply : '',
			'model'         => get_option( 'ecomai_model', '' ) ?: get_option( 'ecomai_provider', 'openai' ),
			'prompt_chars'  => $prompt_chars,
			'prompt_tokens' => $prompt_tokens,
			'elapsed_ms'    => $elapsed_ms,
			'context'       => array(
				'page_type' => $page_type,
			),
		) );
	}

	/**
	 * Returns KB health summary and detected knowledge gaps.
	 */
	public function ajax_get_kb_health() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$health = ECOMAI()->knowledge->get_health_summary();
		$gaps   = ECOMAI()->knowledge->detect_knowledge_gaps( 10 );

		wp_send_json_success( array(
			'health' => $health,
			'gaps'   => $gaps,
		) );
	}

	/**
	 * Creates a draft snippet from a detected knowledge gap.
	 * Pre-fills title from the gap; content is left for the admin to write.
	 */
	public function ajax_snippet_from_gap() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$title    = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$content  = sanitize_textarea_field( wp_unslash( $_POST['content'] ?? '' ) );
		$question = sanitize_textarea_field( wp_unslash( $_POST['question'] ?? '' ) );

		if ( empty( $title ) ) {
			wp_send_json_error( array( 'message' => __( 'A title is required.', 'neoadaptive-ai-support' ) ) );
		}

		// No answer, no entry: a placeholder saved here went straight into the assistant's knowledge.
		if ( '' === trim( $content ) ) {
			wp_send_json_error( array( 'message' => __( 'Write the answer before saving: the assistant would learn nothing from this entry.', 'neoadaptive-ai-support' ) ) );
		}
		$content = ( '' !== $question ? __( 'Customer question:', 'neoadaptive-ai-support' ) . ' ' . $question . "\n\n" . __( 'Answer:', 'neoadaptive-ai-support' ) . ' ' : '' ) . $content;
		delete_transient( 'ecomai_kb_gaps_count' );


		$result = ECOMAI()->knowledge->save_snippet( $title, $content, 7, 0 );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'id'      => $result,
			'message' => __( 'Draft snippet created. Edit it to fill in the answer.', 'neoadaptive-ai-support' ),
		) );
	}

	/**
	 * v2.8.35 — Dismiss a Knowledge Gap row. Stores the gap's bucket
	 * hash in the `ecomai_kb_dismissed_gaps` option; subsequent calls to
	 * `ECOMAI_Knowledge_Base::detect_knowledge_gaps()` filter dismissed
	 * hashes out of the result. Persistent — the gap stays dismissed
	 * even when the underlying question keeps recurring in new
	 * conversations. Admin's mental model: "I don't need to address
	 * this one right now." Future polish could add a "Show N dismissed"
	 * affordance to un-dismiss; for v1 the dismissed list is fire-and-
	 * forget (un-dismissal requires DB / WP-CLI access).
	 *
	 * @since 2.8.35
	 */
	public function ajax_kb_dismiss_gap() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}
		delete_transient( 'ecomai_kb_gaps_count' );

		$hash = sanitize_text_field( wp_unslash( $_POST['hash'] ?? '' ) );

		if ( empty( $hash ) || strlen( $hash ) !== 32 || ! ctype_xdigit( $hash ) ) {
			wp_send_json_error( array( 'message' => __( 'Invalid gap signature.', 'neoadaptive-ai-support' ) ) );
		}

		$added = ECOMAI()->knowledge->dismiss_gap( $hash );

		wp_send_json_success( array(
			'dismissed' => $hash,
			'added'     => (bool) $added,
			'message'   => __( 'Gap dismissed.', 'neoadaptive-ai-support' ),
		) );
	}

	/**
	 * v2.8.39 — Bulk-sync every published page in the configured post types.
	 *
	 * Triggered by the "🔄 Sync now" button in the admin Site Pages section.
	 * Returns a translatable summary string the client can drop into a toast.
	 */
	public function ajax_sync_site_pages_now() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! get_option( 'ecomai_pages_sync_enabled', 1 ) ) {
			wp_send_json_error( array( 'message' => __( 'Site Content Sync is disabled. Toggle it on first.', 'neoadaptive-ai-support' ) ) );
		}

		$summary = ECOMAI()->knowledge->sync_site_pages();

		$message = sprintf(
			/* translators: 1: pages synced, 2: inline pages, 3: link pages, 4: errors, 5: removed */
			__( 'Synced %1$d pages — %2$d inline, %3$d link, %4$d errors, %5$d removed.', 'neoadaptive-ai-support' ),
			(int) $summary['synced'],
			(int) $summary['inline'],
			(int) $summary['link'],
			(int) $summary['errors'],
			(int) $summary['removed']
		);
		if ( ! empty( $summary['partial'] ) ) {
			$message .= ' ' . __( 'Not every page was read this time, to keep your site responsive. Click “Sync now” again to continue.', 'neoadaptive-ai-support' );
		}

		wp_send_json_success( array(
			'message'      => $message,
			'summary'      => $summary,
			'last_run'     => get_option( 'ecomai_pages_sync_last_run', '' ),
			'last_run_str' => $this->format_gmt_for_display( get_option( 'ecomai_pages_sync_last_run', '' ) ),
		) );
	}

	/**
	 * v2.8.39 — Re-sync a single page (per-row Refresh button).
	 *
	 * Reads `post_id` from POST, fetches the live post, runs sync_single_page().
	 * Returns the updated row so the client can repaint the table cell without
	 * a full table reload.
	 */
	public function ajax_refresh_site_page() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$post_id = absint( $_POST['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid page ID.', 'neoadaptive-ai-support' ) ) );
		}

		$result = ECOMAI()->knowledge->sync_single_page( $post_id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'message' => sprintf(
				/* translators: 1: page title, 2: char count, 3: mode */
				__( '"%1$s" refreshed — %2$s chars (%3$s mode).', 'neoadaptive-ai-support' ),
				$result['title'],
				number_format_i18n( $result['chars'] ),
				$result['mode']
			),
			'item'    => $result,
		) );
	}

	/**
	 * v2.8.39 — Toggles a page's `excluded` flag (per-row exclude switch).
	 *
	 * Excluded pages stay in the synced table (so admin can flip them back
	 * on without re-syncing) but are skipped during get_compiled_knowledge.
	 */
	public function ajax_toggle_site_page_exclude() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$post_id  = absint( $_POST['post_id'] ?? 0 );
		$excluded = ! empty( $_POST['excluded'] );

		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid page ID.', 'neoadaptive-ai-support' ) ) );
		}

		$ok = ECOMAI()->knowledge->toggle_site_page_exclude( $post_id, $excluded );
		if ( is_wp_error( $ok ) ) {
			wp_send_json_error( array( 'message' => $ok->get_error_message() ) );
		}
		if ( ! $ok ) {
			wp_send_json_error( array( 'message' => __( 'Page not found.', 'neoadaptive-ai-support' ) ) );
		}

		wp_send_json_success( array(
			'excluded' => $excluded,
		) );
	}

	/**
	 * v2.8.39 — Sets the manual mode override for a single page row.
	 *
	 * Accepts '', 'inline', or 'link'. Empty string = clear the override
	 * and let length-based auto-mode decide.
	 */
	public function ajax_set_site_page_mode() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$post_id     = absint( $_POST['post_id'] ?? 0 );
		$manual_mode = sanitize_key( wp_unslash( $_POST['manual_mode'] ?? '' ) );

		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid page ID.', 'neoadaptive-ai-support' ) ) );
		}

		$ok = ECOMAI()->knowledge->set_site_page_manual_mode( $post_id, $manual_mode );
		if ( ! $ok ) {
			wp_send_json_error( array( 'message' => __( 'Could not set mode (page not found or invalid mode value).', 'neoadaptive-ai-support' ) ) );
		}

		// Return the fresh row so the client can repaint the mode chip.
		$row = ECOMAI()->knowledge->get_site_page_by_post_id( $post_id );
		wp_send_json_success( array(
			'item' => $row,
		) );
	}

	/**
	 * v2.8.39 — Removes a synced page row by post_id.
	 *
	 * Does NOT delete the WordPress post — only the synced row. Admin can
	 * always re-sync the page later via "Sync now" if it should reappear
	 * in the AI's knowledge.
	 */
	public function ajax_delete_site_page() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$post_id = absint( $_POST['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			wp_send_json_error( array( 'message' => __( 'Invalid page ID.', 'neoadaptive-ai-support' ) ) );
		}

		$removed = ECOMAI()->knowledge->delete_site_page( $post_id );
		wp_send_json_success( array(
			'removed' => $removed,
		) );
	}

	/**
	 * v2.8.39 — Save Site Content Sync settings.
	 *
	 * Persists three options: master switch, post-type checklist, and the
	 * inline-vs-link character threshold. Whitelist-validates every value
	 * before write.
	 */
	public function ajax_save_site_pages_settings() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		// Master switch.
		$enabled = ! empty( $_POST['enabled'] ) ? 1 : 0;
		update_option( 'ecomai_pages_sync_enabled', $enabled );

		// Post-type checklist. Comes in as comma-separated string OR JSON
		// array. Whitelist against `get_post_types( 'public' )` so admin
		// can't enable internal-only types. 'product' and 'attachment' are
		// also explicitly excluded.
		$raw_types = isset( $_POST['post_types'] ) ? map_deep( wp_unslash( $_POST['post_types'] ), 'sanitize_text_field' ) : ''; // a list or comma list; each is checked against the public post types below
		$types_in  = array();
		if ( is_array( $raw_types ) ) {
			$types_in = $raw_types;
		} elseif ( is_string( $raw_types ) && '' !== $raw_types ) {
			$types_in = array_filter( array_map( 'trim', explode( ',', $raw_types ) ) );
		}
		$public_types = array_keys( get_post_types( array( 'public' => true ), 'names' ) );
		$blocked      = array( 'product', 'attachment', 'product_variation' );
		$allowed      = array();
		foreach ( $types_in as $t ) {
			$t = sanitize_key( $t );
			if ( '' === $t || in_array( $t, $blocked, true ) ) {
				continue;
			}
			if ( in_array( $t, $public_types, true ) ) {
				$allowed[] = $t;
			}
		}
		$allowed = array_values( array_unique( $allowed ) );
		update_option( 'ecomai_pages_sync_post_types', wp_json_encode( $allowed ) );

		// Inline-vs-link threshold (chars).
		$threshold = isset( $_POST['max_chars'] ) ? absint( $_POST['max_chars'] ) : 1500;
		$threshold = max( 100, min( 50000, $threshold ) );
		update_option( 'ecomai_pages_sync_max_chars', $threshold );

		wp_send_json_success( array(
			'message'    => __( 'Site Content Sync settings saved.', 'neoadaptive-ai-support' ),
			'enabled'    => (bool) $enabled,
			'post_types' => $allowed,
			'max_chars'  => $threshold,
		) );
	}

	/**
	 * v2.8.39 — Helper: format a GMT timestamp for admin display.
	 *
	 * Mirrors the v2.8.36 KB Health "last refresh" pattern: parses the
	 * stored GMT string, renders it in the site's timezone via wp_date().
	 * Returns '—' for empty input.
	 *
	 * @param string $gmt_str  GMT-encoded MySQL datetime.
	 * @return string  Localized display string.
	 */
	private function format_gmt_for_display( $gmt_str ) {
		if ( empty( $gmt_str ) ) {
			return '—';
		}
		$ts = strtotime( $gmt_str . ' UTC' );
		if ( ! $ts ) {
			return '—';
		}
		return wp_date( 'd/m/Y H:i', $ts );
	}

	/**
	 * Handles document upload via AJAX.
	 *
	 * For PDF files: stores the actual file in WordPress uploads so it can be linked to,
	 * and also extracts text for snippet creation.
	 * For TXT/DOCX: extracts text only; the uploaded file is not kept.
	 */
	public function ajax_upload_document() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! isset( $_FILES['document'] ) || ! is_array( $_FILES['document'] ) || ! isset( $_FILES['document']['tmp_name'], $_FILES['document']['error'], $_FILES['document']['name'], $_FILES['document']['size'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No file uploaded.', 'neoadaptive-ai-support' ) ) );
		}

		// Documents read as text: PDF, Word, plain text. No images: the
		// plugin cannot read them.
		$allowed_types = array(
			'text/plain',
			'application/pdf',
			'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
		);
		$file          = $_FILES['document']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an upload array: name, type and size are checked below and the file goes through wp_handle_upload().

		if ( UPLOAD_ERR_OK !== (int) $file['error'] || ! is_string( $file['tmp_name'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
			wp_send_json_error( array( 'message' => __( 'No file uploaded.', 'neoadaptive-ai-support' ) ) );
		}

		if ( function_exists( 'mime_content_type' ) ) {
			$mime_type = (string) mime_content_type( $file['tmp_name'] );
		} else {
			$checked   = wp_check_filetype_and_ext( $file['tmp_name'], sanitize_file_name( (string) $file['name'] ) );
			$mime_type = ! empty( $checked['type'] ) ? (string) $checked['type'] : '';
		}

		if ( ! in_array( $mime_type, $allowed_types, true ) ) {
			wp_send_json_error( array( 'message' => __( 'This file type is not accepted. Allowed: PDF, DOCX, TXT.', 'neoadaptive-ai-support' ) ) );
		}

		if ( $file['size'] > 5 * MB_IN_BYTES ) {
			wp_send_json_error( array( 'message' => __( 'File too large. Maximum size is 5MB.', 'neoadaptive-ai-support' ) ) );
		}

		$response = array(
			'text'     => '',
			'preview'  => '',
			'length'   => 0,
			'file_url' => '',
		);

		// For PDF files, store the file FIRST (primary goal), then attempt text extraction.
		// This ensures PDFs are always saved even if text parsing fails.
		if ( $mime_type === 'application/pdf' ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';

			$upload_overrides = array( 'test_form' => false );

			// Copy the temp file before wp_handle_upload moves it: the copy is read for the text.
			$tmp_copy = $this->temp_copy_of_upload( $file['tmp_name'] );

			$uploaded = wp_handle_upload( $file, $upload_overrides );

			if ( ! $uploaded || isset( $uploaded['error'] ) ) {
				if ( '' !== $tmp_copy ) {
					wp_delete_file( $tmp_copy );
				}
				$upload_err = isset( $uploaded['error'] ) ? $uploaded['error'] : __( 'File upload failed.', 'neoadaptive-ai-support' );
				wp_send_json_error( array( 'message' => $upload_err ) );
			}

			$file_url = $uploaded['url'];

			// Attempt text extraction from the copy (best-effort — don't fail if it can't parse).
			$text    = '';
			$summary = '';
			$parse_path = ( '' !== $tmp_copy && file_exists( $tmp_copy ) ) ? $tmp_copy : $uploaded['file'];
			// The whole text is kept (in pieces) so the assistant can answer from inside the document.
			$read = ECOMAI()->knowledge->read_document_text( $parse_path, $mime_type );
			if ( '' !== $tmp_copy ) {
				wp_delete_file( $tmp_copy );
			}

			if ( '' !== $read['text'] ) {
				$text    = $read['text'];
				$summary = wp_trim_words( $text, 80, '...' );
			}

			// Save as a knowledge document — always, even if text extraction failed.
			$doc = ECOMAI()->knowledge->save_document( array(
				'title'     => sanitize_file_name( $file['name'] ),
				'file_url'  => $file_url,
				'file_path' => $uploaded['file'],
				'mime_type' => $mime_type,
				'size'      => filesize( $uploaded['file'] ),
				'summary'   => $summary,
			) );

			if ( is_wp_error( $doc ) ) {
				wp_delete_file( $uploaded['file'] );
				// The error's own data goes with the message.
				$err_data = $doc->get_error_data();
				$payload  = array(
					'message' => $doc->get_error_message(),
					'code'    => $doc->get_error_code(),
				);
				if ( is_array( $err_data ) ) {
					$payload = array_merge( $payload, $err_data );
				}
				wp_send_json_error( $payload );
			}

			$chars = ECOMAI()->knowledge->store_document_text( (int) $doc, $text, $read['method'] );
			$response['read_chars'] = $chars;
			$response['read_by']    = $chars > 0 ? $read['method'] : 'none';

			$response['file_url'] = $file_url;
			$response['doc_id']   = $doc;
			$response['text']     = $text;
			$response['preview']  = $text ? wp_trim_words( $text, 100 ) : '';
			$response['length']   = strlen( $text );

		} else {
			// Non-PDF files (TXT, DOCX): only the text is read, for the snippet
			// form. The file is not saved as a Stored Document and is not kept:
			// wp_handle_upload() checks and receives it, and it is deleted once
			// its text has been read.
			require_once ABSPATH . 'wp-admin/includes/file.php';

			$upload_overrides = array( 'test_form' => false );

			// Copy the temp file before wp_handle_upload moves it: the copy is read for the text.
			$tmp_copy = $this->temp_copy_of_upload( $file['tmp_name'] );

			$uploaded = wp_handle_upload( $file, $upload_overrides );

			if ( ! $uploaded || isset( $uploaded['error'] ) ) {
				if ( '' !== $tmp_copy ) {
					wp_delete_file( $tmp_copy );
				}
				$upload_err = isset( $uploaded['error'] ) ? $uploaded['error'] : __( 'File upload failed.', 'neoadaptive-ai-support' );
				wp_send_json_error( array( 'message' => $upload_err ) );
			}

			$parse_path = ( '' !== $tmp_copy && file_exists( $tmp_copy ) ) ? $tmp_copy : $uploaded['file'];
			$text       = ECOMAI()->knowledge->parse_document( $parse_path, $mime_type );
			if ( '' !== $tmp_copy ) {
				wp_delete_file( $tmp_copy );
			}
			// Nothing records this file: it is removed now that its text has been read.
			wp_delete_file( $uploaded['file'] );

			if ( is_wp_error( $text ) ) {
				wp_send_json_error( array( 'message' => $text->get_error_message() ) );
			}

			// No `doc_id` and no `file_url` in the response: nothing was stored.
			$response['text']     = $text;
			$response['preview']  = wp_trim_words( $text, 100 );
			$response['length']   = strlen( $text );
		}

		wp_send_json_success( $response );
	}

	/**
	 * A temporary copy of an uploaded file, made before wp_handle_upload() moves it.
	 * The caller deletes it.
	 *
	 * @param string $tmp_name Path of the uploaded file (PHP's tmp_name).
	 * @return string Path of the copy, '' when it could not be made.
	 */
	private function temp_copy_of_upload( $tmp_name ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';

		$tmp_copy = wp_tempnam( 'ecomai-upload' );
		if ( ! $tmp_copy ) {
			return '';
		}
		if ( ! copy( $tmp_name, $tmp_copy ) ) {
			wp_delete_file( $tmp_copy );
			return '';
		}
		return $tmp_copy;
	}

	/**
	 * Saves a knowledge snippet via AJAX.
	 */
	public function ajax_save_snippet() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$title   = isset( $_POST['title'] ) ? sanitize_text_field( wp_unslash( $_POST['title'] ) ) : '';
		$content = isset( $_POST['content'] ) ? sanitize_textarea_field( wp_unslash( $_POST['content'] ) ) : '';
		$weight  = isset( $_POST['weight'] ) ? absint( $_POST['weight'] ) : 5;
		$id      = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;

		// An entry started from a knowledge gap and saved without its answer would teach the assistant nothing
		// (or, with the older placeholder, a line of instructions). It is refused until the answer is written.
		if ( preg_match( '/\[(Write your answer here|Écrivez votre réponse ici)/iu', $content ) || preg_match( '/(^|\n)\s*(Answer|Réponse)\s*:\s*$/iu', $content ) ) {
			wp_send_json_error( array( 'message' => __( 'Write the answer before saving: the assistant would learn nothing from this entry.', 'neoadaptive-ai-support' ) ) );
		}
		delete_transient( 'ecomai_kb_gaps_count' );

		$result = ECOMAI()->knowledge->save_snippet( $title, $content, $weight, $id );

		if ( is_wp_error( $result ) ) {
			// Forward the WP_Error data array to the screen.
			$err_data = $result->get_error_data();
			$payload  = array(
				'message' => $result->get_error_message(),
				'code'    => $result->get_error_code(),
			);
			if ( is_array( $err_data ) ) {
				$payload = array_merge( $payload, $err_data );
			}
			wp_send_json_error( $payload );
		}

		wp_send_json_success( array(
			'id'      => $result,
			'message' => $id ? __( 'Snippet updated!', 'neoadaptive-ai-support' ) : __( 'Snippet added!', 'neoadaptive-ai-support' ),
			'snippets'=> ECOMAI()->knowledge->get_snippets(),
		) );
	}

	/**
	 * Deletes a knowledge snippet via AJAX.
	 */
	public function ajax_delete_snippet() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$result = ECOMAI()->knowledge->delete_snippet( $id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'message'  => __( 'Snippet deleted.', 'neoadaptive-ai-support' ),
			'snippets' => ECOMAI()->knowledge->get_snippets(),
		) );
	}

	/**
	 * Retrieves a single knowledge snippet via AJAX for editing.
	 */
	public function ajax_get_snippet() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$id = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		if ( ! $id ) {
			wp_send_json_error( array( 'message' => __( 'Invalid snippet ID.', 'neoadaptive-ai-support' ) ) );
		}

		$snippet = ECOMAI()->knowledge->get_snippet( $id );
		if ( ! $snippet ) {
			wp_send_json_error( array( 'message' => __( 'Snippet not found.', 'neoadaptive-ai-support' ) ) );
		}

		wp_send_json_success( array( 'snippet' => $snippet ) );
	}

	/**
	 * Retrieves all knowledge snippets via AJAX for table refresh.
	 */
	public function ajax_get_snippets() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$snippets = ECOMAI()->knowledge->get_snippets();
		wp_send_json_success( array( 'snippets' => $snippets ) );
	}

	/**
	 * v2.8.26 (H3) — Install any KB starter snippet templates that
	 * haven't been installed yet. Wraps ECOMAI_KB_Templates::install_missing().
	 *
	 * Templates land with their declared weight (typically 5-8). Each carries `__REPLACE_ME_*__` markers
	 * in fields the admin must customize before the snippet is useful;
	 * the runtime filter in ECOMAI_Knowledge_Base::get_compiled_knowledge()
	 * skips marker-bearing snippets so the AI never sees placeholder
	 * text. The admin UI surfaces a warning badge on placeholder rows.
	 */
	public function ajax_kb_install_missing_templates() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! class_exists( 'ECOMAI_KB_Templates' ) ) {
			wp_send_json_error( array( 'message' => __( 'KB templates registry unavailable.', 'neoadaptive-ai-support' ) ) );
		}

		$result = ECOMAI_KB_Templates::install_missing();

		// Build human-readable summary for the toast. _n() gives proper
		// plural handling per locale.
		if ( $result['installed'] > 0 && $result['skipped'] > 0 ) {
			$summary = sprintf(
				/* translators: 1: installed count, 2: skipped count */
				_n(
					'Installed %1$d snippet; skipped %2$d already installed. Customize each one to replace the __REPLACE_ME_*__ placeholders.',
					'Installed %1$d snippets; skipped %2$d already installed. Customize each one to replace the __REPLACE_ME_*__ placeholders.',
					$result['installed'],
					'neoadaptive-ai-support'
				),
				$result['installed'],
				$result['skipped']
			);
		} elseif ( $result['installed'] > 0 ) {
			$summary = sprintf(
				/* translators: %d: installed count */
				_n(
					'Installed %d starter snippet. Customize the placeholders before the snippet contributes to AI replies.',
					'Installed %d starter snippets. Customize the placeholders in each one before they contribute to AI replies.',
					$result['installed'],
					'neoadaptive-ai-support'
				),
				$result['installed']
			);
		} elseif ( $result['skipped'] > 0 ) {
			$summary = __( 'All starter snippets are already installed. Use "Restore default snippets" to reset.', 'neoadaptive-ai-support' );
		} else {
			$summary = __( 'No starter snippets available to install.', 'neoadaptive-ai-support' );
		}

		if ( $result['failed'] > 0 ) {
			$summary .= ' ' . sprintf(
				/* translators: %d: failed count */
				_n(
					'%d snippet failed to install — check debug.log.',
					'%d snippets failed to install — check debug.log.',
					$result['failed'],
					'neoadaptive-ai-support'
				),
				$result['failed']
			);
		}

		ecomai_log( sprintf(
			'[ECOMAI KB Templates] install_missing — installed=%d skipped=%d failed=%d',
			$result['installed'],
			$result['skipped'],
			$result['failed']
		) );

		wp_send_json_success( array_merge( $result, array(
			'message'  => $summary,
			'snippets' => ECOMAI()->knowledge->get_snippets(),
		) ) );
	}

	/**
	 * v2.8.26 (H3) — Destructive: removes every snippet whose
	 * `template_id` is non-empty (i.e. originated from a starter
	 * template), clears the installed-templates option, and reinstalls
	 * every template fresh. Admin-authored custom snippets (no
	 * template_id) are NOT touched. Wraps ECOMAI_KB_Templates::restore_defaults().
	 *
	 * Admin UI surfaces this behind a danger-variant ecomaiConfirm modal
	 * because the operation deletes admin's customizations of the
	 * shipped templates. The handler itself doesn't re-prompt — the JS
	 * confirm modal is the single guard.
	 */
	public function ajax_kb_restore_default_templates() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		if ( ! class_exists( 'ECOMAI_KB_Templates' ) ) {
			wp_send_json_error( array( 'message' => __( 'KB templates registry unavailable.', 'neoadaptive-ai-support' ) ) );
		}

		$result = ECOMAI_KB_Templates::restore_defaults();

		$summary = sprintf(
			/* translators: %d: installed count */
			_n(
				'Defaults restored: %d snippet. Customize the placeholders to make each one useful.',
				'Defaults restored: %d snippets. Customize the placeholders in each one to make them useful.',
				$result['installed'],
				'neoadaptive-ai-support'
			),
			$result['installed']
		);

		if ( $result['failed'] > 0 ) {
			$summary .= ' ' . sprintf(
				/* translators: %d: failed count */
				_n(
					'%d snippet failed to install — check debug.log.',
					'%d snippets failed to install — check debug.log.',
					$result['failed'],
					'neoadaptive-ai-support'
				),
				$result['failed']
			);
		}

		ecomai_log( sprintf(
			'[ECOMAI KB Templates] restore_defaults — installed=%d failed=%d',
			$result['installed'],
			$result['failed']
		) );

		wp_send_json_success( array_merge( $result, array(
			'message'  => $summary,
			'snippets' => ECOMAI()->knowledge->get_snippets(),
		) ) );
	}

	/**
	 * Returns all stored documents via AJAX.
	 */
	public function ajax_get_documents() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$documents = ECOMAI()->knowledge->get_documents();
		wp_send_json_success( array( 'documents' => $documents ) );
	}

	/**
	 * Reads one stored document again.
	 */
	public function ajax_reread_document() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}
		$id  = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$doc = ECOMAI()->knowledge->get_document( $id );
		if ( ! $doc || empty( $doc['file_path'] ) || ! file_exists( $doc['file_path'] ) ) {
			wp_send_json_error( array( 'message' => __( 'The file of this document is no longer on the server. Upload it again.', 'neoadaptive-ai-support' ) ) );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 120 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- reading a long document takes time.
		}
		$read  = ECOMAI()->knowledge->read_document_text( $doc['file_path'], (string) ( $doc['mime_type'] ?? '' ) );
		$chars = ECOMAI()->knowledge->store_document_text( $id, $read['text'], $read['method'] );
		wp_send_json_success( array(
			'chars'   => $chars,
			'method'  => $chars > 0 ? $read['method'] : 'none',
			'message' => $chars > 0
				/* translators: %s: number of characters. */
				? sprintf( __( 'Read: %s characters. Your assistant can now answer from this document.', 'neoadaptive-ai-support' ), number_format_i18n( $chars ) )
				: __( 'No text could be read from this document. Upload a version with selectable text, or paste the important parts as a knowledge entry.', 'neoadaptive-ai-support' ),
		) );
	}

	public function ajax_delete_document() {
		check_ajax_referer( 'ecomai_admin_nonce', 'nonce' );

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error( array( 'message' => __( 'Permission denied.', 'neoadaptive-ai-support' ) ) );
		}

		$id     = isset( $_POST['id'] ) ? absint( $_POST['id'] ) : 0;
		$result = ECOMAI()->knowledge->delete_document( $id );

		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}

		wp_send_json_success( array(
			'message'   => __( 'Document deleted.', 'neoadaptive-ai-support' ),
			'documents' => ECOMAI()->knowledge->get_documents(),
		) );
	}
}
