<?php
/**
 * Knowledge Base class.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Class ECOMAI_Knowledge_Base
 *
 * Manages the AI's knowledge snippets and documents.
 */
class ECOMAI_Knowledge_Base {

	/** Option key for snippets storage. */
	const SNIPPETS_OPTION = 'ecomai_knowledge_snippets';

	/** Option key for base knowledge. */
	const BASE_OPTION = 'ecomai_base_knowledge';

	/** Option key for stored documents (PDFs, etc.). */
	const DOCUMENTS_OPTION = 'ecomai_knowledge_documents';

	/**
	 * v2.8.39 — Option key for site-page sync entries.
	 *
	 * Stores synced WordPress page/post/CPT content as a JSON array of
	 * page-entry objects (see `sync_single_page()` for the schema). One
	 * dedicated option key, like the other knowledge stores, which keeps the
	 * live-sync hooks (`save_post`, `before_delete_post`) simple: they only
	 * read and write this one option.
	 */
	const SITE_PAGES_OPTION = 'ecomai_knowledge_pages';

	/**
	 * v2.8.39 — Max site pages tracked.
	 *
	 * Generous default because a typical e-commerce site has 20-50 pages
	 * (homepage, shop, cart, checkout, account, about, contact, FAQ,
	 * shipping, returns, privacy, terms, blog posts). 200 covers content-
	 * heavy sites with extensive FAQ/blog libraries without letting the
	 * option balloon past WordPress's autoload soft cap. Admins on larger
	 * sites can either (a) limit by post-type via `ecomai_pages_sync_post_types`
	 * (e.g. exclude 'post' if they have hundreds of blog entries),
	 * (b) per-page exclude via the toggle in the admin table, or
	 * (c) bump this constant in a future release if the number of real-
	 * world hits warrants it.
	 */
	const MAX_SITE_PAGES = 200;

	/**
	 * Longest time, in seconds, one run of sync_site_pages() spends on reading pages.
	 */
	const SITE_PAGES_SYNC_SECONDS = 20;

	/**
	 * Entries of the last compiled knowledge that have a link, by source tag (P1, D1…): the
	 * assistant names the ones it used and they are shown under its answer.
	 *
	 * @var array<string,array{title:string,url:string}>
	 */
	private $source_map = array();

	/**
	 * v2.8.39 — Inline mode threshold (chars).
	 *
	 * Pages with <THIS chars get full inline content in the AI prompt
	 * (smart hybrid). Pages ≥THIS chars get title + URL + 200-char
	 * excerpt only — the AI decides whether to recommend the link. Keeps
	 * the system prompt size manageable on content-heavy sites while
	 * still giving the AI direct knowledge of short pages (FAQ, contact,
	 * shipping policy summaries, etc.).
	 */
	const SITE_PAGES_INLINE_MAX_CHARS = 1500;

	/**
	 * Most text kept for one synced page (a page the admin forced inline).
	 * About 5,000 tokens: beyond that a single page would dominate every
	 * prompt. Filter: `ecomai_pages_sync_store_max_chars`.
	 */
	const SITE_PAGES_STORE_MAX_CHARS = 20000;

	/**
	 * Most bytes one compressed part of an uploaded document may unpack to.
	 * A small file can be built to unpack to gigabytes; parts above this
	 * size are skipped.
	 */
	const MAX_INFLATED_BYTES = 20971520; // 20 MB

	/**
	 * Reads one entry of a zip-based document (DOCX), unless it would
	 * unpack to more than MAX_INFLATED_BYTES.
	 *
	 * @param ZipArchive $zip   Open archive.
	 * @param string|int $entry Entry name, or index.
	 * @return string|false Contents, or false when missing or too large.
	 */
	private static function zip_entry( $zip, $entry ) {
		$stat = is_int( $entry ) ? $zip->statIndex( $entry ) : $zip->statName( $entry );
		if ( ! is_array( $stat ) || ! isset( $stat['size'] ) || $stat['size'] > self::MAX_INFLATED_BYTES ) {
			return false;
		}
		return is_int( $entry ) ? $zip->getFromIndex( $entry ) : $zip->getFromName( $entry );
	}

	/**
	 * Returns all knowledge compiled into a single string for the AI prompt.
	 *
	 * Each entry passes through entry_included() first.
	 *
	 * @param array  $context Context of the message being answered.
	 * @return string
	 */
	public function get_compiled_knowledge( $context = array() ) {
		$parts            = array();
		$this->source_map = array();
		$tag_sources      = self::sources_enabled();

		// Base knowledge text — always included.
		$base = get_option( self::BASE_OPTION, '' );
		if ( ! empty( $base ) ) {
			$parts[] = trim( $base );
		}

		// Snippets sorted by weight descending.
		// v2.8.26 (H3) — also filter out snippets containing __REPLACE_ME_*__
		// placeholder markers. Starter snippets installed via ECOMAI_KB_Templates
		// ship with markers in fields the admin must customize before the
		// snippet is useful (shipping days, return windows, support emails,
		// etc.). Skipping at compile time means customers never see literal
		// placeholder text in chat — the snippet is invisible to the AI
		// until the admin replaces every marker. Belt-and-braces: the admin
		// table also surfaces a warning badge on placeholder-bearing rows
		// so the unfilled state is visible in the UI, not just absent from
		// the prompt.
		$snippets = $this->get_snippets();
		if ( ! empty( $snippets ) ) {
			usort( $snippets, fn( $a, $b ) => $b['weight'] - $a['weight'] );
			$has_placeholder_check = class_exists( 'ECOMAI_KB_Templates' );
			foreach ( $snippets as $snippet ) {
				if ( ! $this->entry_included( $snippet, $context ) ) {
					continue;
				}
				if ( ! empty( $snippet['title'] ) && ! empty( $snippet['content'] ) ) {
					if ( $has_placeholder_check && ECOMAI_KB_Templates::content_has_placeholder( $snippet['content'] ) ) {
						// Skip — admin still needs to fill in __REPLACE_ME_*__ markers.
						continue;
					}
					$parts[] = "### {$snippet['title']}\n{$snippet['content']}";
				}
			}
		}

		// v2.8.39 — Site pages (synced WordPress pages/posts/CPTs).
		//
		// Two emission modes per page based on `mode` field (smart hybrid):
		//   - 'inline': full content inlined as a snippet (page < 1500 chars).
		//     The AI reads it and answers from it directly, same as a snippet.
		//   - 'link':   title + URL + short excerpt only (page ≥ 1500 chars).
		//     The AI knows the page exists, what it covers, and where to send
		//     the customer — without ballooning the prompt with the full body.
		//
		// Pages flagged `excluded=true` (per-page admin toggle) are skipped
		// entirely — the admin opted them out of AI visibility (e.g. legal
		// boilerplate that's not customer-helpful, internal-use pages, etc.).
		//
		// Link-mode pages are grouped under a single "### Available Site Pages"
		// header so they read as one cohesive reference list rather than 50
		// individual sections. Inline-mode pages get their own `### Title`
		// header each, identical to snippets.
		$site_pages = $this->get_site_pages();
		if ( ! empty( $site_pages ) ) {
			$eligible_pages = array();
			foreach ( $site_pages as $page ) {
				if ( ! empty( $page['excluded'] ) ) {
					continue;
				}
				$eligible_pages[] = $page;
			}


			$inline_pages = array();
			$link_pages   = array();
			foreach ( $eligible_pages as $page ) {
				if ( ! $this->entry_included( $page, $context ) ) {
					continue;
				}
				$mode = ( $page['mode'] ?? 'inline' );
				if ( 'link' === $mode ) {
					$link_pages[] = $page;
				} else {
					$inline_pages[] = $page;
				}
			}
			// Inline pages: emit each as `### Title\nContent` (snippet-shaped).
			foreach ( $inline_pages as $page ) {
				$title = $page['title'] ?? '';
				$body  = $page['content'] ?? '';
				if ( '' !== $title && '' !== $body ) {
					$tag     = $tag_sources ? $this->source_tag( 'P', $title, (string) ( $page['permalink'] ?? '' ) ) : '';
					$parts[] = "### {$title}{$tag}\n{$body}";
				}
			}
			// Link pages: group under one "Available Site Pages" header.
			if ( ! empty( $link_pages ) ) {
				$lines = array( '### Available Site Pages',
					'The following pages exist on the site. When a customer asks about something covered by a page below, share the link with them.',
				);
				foreach ( $link_pages as $page ) {
					$title     = $page['title'] ?? '';
					$permalink = $page['permalink'] ?? '';
					$excerpt   = $page['excerpt'] ?? '';
					if ( '' === $title || '' === $permalink ) {
						continue;
					}
					$tag  = $tag_sources ? $this->source_tag( 'P', $title, $permalink ) : '';
					$line = "- **{$title}**{$tag}: {$permalink}";
					if ( '' !== $excerpt ) {
						$line .= "\n  Summary: {$excerpt}";
					}
					$lines[] = $line;
				}
				if ( count( $lines ) > 2 ) {
					$parts[] = implode( "\n", $lines );
				}
			}
		}

		// Stored documents (PDFs, manuals, etc.) — provide the AI with titles, summaries, and download links.
		$documents = $this->get_documents();
		if ( ! empty( $documents ) ) {
			$doc_lines = array();
			foreach ( $documents as $doc ) {
				if ( empty( $doc['file_url'] ) ) continue;
				if ( ! $this->entry_included( $doc, $context ) ) {
					continue;
				}

				$title   = $doc['title'] ?? 'Untitled Document';
				$url     = $doc['file_url'];
				$summary = $doc['summary'] ?? '';
				$tag     = $tag_sources ? $this->source_tag( 'D', $title, $url ) : '';
				$line    = "- **{$title}**{$tag}: {$url}";
				if ( ! empty( $summary ) ) {
					$line .= "\n  Summary: {$summary}";
				}
				$doc_lines[] = $line;
			}
			if ( ! empty( $doc_lines ) ) {
				$parts[] = "### Available Documents & Manuals\nThe following documents are available. When relevant, share the download link with the customer:\n" . implode( "\n", $doc_lines );
			}
		}

		/**
		 * Filters the blocks of text that make up the compiled knowledge.
		 *
		 * @param string[] $parts   Blocks of the compiled knowledge, in order.
		 * @param array    $context Context of the message being answered.
		 */
		$parts = (array) apply_filters( 'ecomai_compiled_knowledge', $parts, $context );

		return implode( "\n\n", $parts );
	}

	/**
	 * Whether answers show the pages and documents they came from.
	 *
	 * @return bool
	 */
	public static function sources_enabled() {
		return (bool) get_option( 'ecomai_show_sources', 1 );
	}

	/**
	 * Registers an entry with a link as a possible source and returns its tag for the prompt.
	 *
	 * @param string $kind  'P' (site page) or 'D' (document).
	 * @param string $title Title.
	 * @param string $url   Address.
	 * @return string " [source:P1]", or '' without a web address.
	 */
	private function source_tag( $kind, $title, $url ) {
		$url = esc_url_raw( (string) $url );
		if ( '' === $url || ! preg_match( '#^https?://#i', $url ) ) {
			return '';
		}
		$n = 1;
		foreach ( array_keys( $this->source_map ) as $key ) {
			if ( 0 === strpos( $key, $kind ) ) {
				++$n;
			}
		}
		$key                      = $kind . $n;
		$this->source_map[ $key ] = array( 'title' => (string) $title, 'url' => $url );
		return " [source:{$key}]";
	}

	/**
	 * What the assistant is told about sources and about questions the shop's content does not answer.
	 *
	 * @return string
	 */
	public function answer_rules() {
		$text  = "\n\n## Answering from the shop's information\n";
		$text .= "- Facts about the shop (delivery times and prices, returns, payment, opening hours, guarantees, policies) come ONLY from the Knowledge Base and the shop data in this prompt. When the answer is not there, say so plainly in one short sentence, for example \"I don't have that information.\", then offer what you can: a related page, or a person. Never guess a delay, a price, a policy or any other fact.\n";
		if ( $this->source_map ) {
			$text .= "- Some entries of the Knowledge Base are marked like [source:P1] or [source:D1]. When your answer uses one or two of them, add a last line in exactly this form: [[sources: P1, D1]]  (at most two, only those you really used; none for greetings or small talk). Never write a source tag anywhere else in your answer.\n";
		}
		return $text;
	}

	/**
	 * Takes the "[[sources: …]]" line out of an answer and adds up to two links to the pages and
	 * documents named, in the customer's language. Tags the assistant copied into its text are removed.
	 *
	 * @param string $reply Answer.
	 * @return string
	 */
	public function apply_sources( $reply ) {
		$reply = (string) $reply;
		$keys  = array();
		if ( preg_match_all( '/\[\[\s*sources?\s*:\s*([^\]]*)\]\]/iu', $reply, $m ) ) {
			foreach ( $m[1] as $list ) {
				foreach ( preg_split( '/[\s,;]+/', strtoupper( $list ) ) as $key ) {
					if ( '' !== $key && isset( $this->source_map[ $key ] ) && ! in_array( $key, $keys, true ) ) {
						$keys[] = $key;
					}
				}
			}
		}
		$reply = preg_replace( '/\s*\[\[\s*sources?\s*:[^\]]*\]\]\s*/iu', "\n", $reply );
		$reply = preg_replace( '/\s*\[\[\s*sources?\s*:[^\]]*$/iu', '', $reply ); // A line cut off at the end.
		$reply = trim( preg_replace( '/\s?\[source:\s*[PD]\d+\]/i', '', $reply ) );
		if ( ! $keys || ! self::sources_enabled() ) {
			return $reply;
		}
		$links = array();
		foreach ( array_slice( $keys, 0, 2 ) as $key ) {
			$source = $this->source_map[ $key ];
			$url    = $source['url'];
			// A link the answer already gives is not repeated.
			if ( false !== strpos( $reply, untrailingslashit( $url ) ) ) {
				continue;
			}
			$label   = trim( preg_replace( '/[\[\]()*_`]+/', ' ', wp_strip_all_tags( $source['title'] ) ) );
			$label   = '' !== $label ? preg_replace( '/\s+/', ' ', $label ) : $url;
			$links[] = '[' . $label . '](' . $url . ')';
		}
		if ( ! $links ) {
			return $reply;
		}
		$count = count( $links );
		$name  = function () use ( $count ) {
			return _n( 'Source:', 'Sources:', $count, 'neoadaptive-ai-support' );
		};
		$name = function_exists( 'ECOMAI' ) && method_exists( ECOMAI(), 'in_customer_language' ) ? ECOMAI()->in_customer_language( $name ) : $name();
		return $reply . "\n\n" . $name . ' ' . implode( ' · ', $links );
	}

	/**
	 * Whether a knowledge entry is given to the assistant in a chat.
	 *
	 * @param array  $entry   Knowledge entry.
	 * @param array  $context Context of the message being answered.
	 * @return bool
	 */
	public function entry_included( $entry, $context = array() ) {
		/**
		 * Filters whether a knowledge entry is given to the assistant.
		 *
		 * @param bool   $included Default true.
		 * @param array  $entry    Knowledge entry.
		 * @param array  $context  Context of the message being answered.
		 */
		return (bool) apply_filters( 'ecomai_knowledge_entry_included', true, (array) $entry, (array) $context );
	}

	/**
	 * A knowledge entry as it is stored: the keys of the saved entry that this class does not set
	 * itself are kept, then the entry passes through a filter.
	 *
	 * @param array      $entry    Entry built by a save method.
	 * @param string     $kind     'snippet', 'page' or 'document'.
	 * @param array|null $existing Saved entry being replaced, null for a new one.
	 * @return array
	 */
	private static function entry_to_store( array $entry, $kind, $existing = null ) {
		if ( is_array( $existing ) ) {
			$entry += $existing;
		}
		/**
		 * Filters a knowledge entry before it is stored.
		 *
		 * @param array      $entry    Entry.
		 * @param string     $kind     'snippet', 'page' or 'document'.
		 * @param array|null $existing Saved entry being replaced, null for a new one.
		 */
		$filtered = apply_filters( 'ecomai_knowledge_entry_to_store', $entry, (string) $kind, $existing );
		if ( ! is_array( $filtered ) || ! isset( $filtered['id'] ) ) {
			return $entry;
		}
		$filtered['id'] = $entry['id'];
		return $filtered;
	}

	/**
	 * Returns all knowledge snippets as an array.
	 *
	 * @return array
	 */
	public function get_snippets() {
		$data = get_option( self::SNIPPETS_OPTION, array() );
		if ( ! is_array( $data ) ) {
			return array();
		}
		return $data;
	}

	/**
	 * Returns a single snippet by ID.
	 *
	 * @param int $id Snippet ID.
	 * @return array|null Snippet array or null if not found.
	 */
	public function get_snippet( $id ) {
		$snippets = $this->get_snippets();
		foreach ( $snippets as $snippet ) {
			if ( isset( $snippet['id'] ) && $snippet['id'] === $id ) {
				return $snippet;
			}
		}
		return null;
	}

	/**
	 * Saves a new or updated snippet.
	 *
	 * v2.8.26 (H3) — Added optional `$template_id` parameter so the
	 * `ECOMAI_KB_Templates` registry can stamp template-originated snippets
	 * with their source template id. Used by the registry's smart-
	 * reinstall detection (admin who deleted all template snippets can
	 * re-install via "Install starter snippets") and by `restore_defaults()`
	 * to differentiate template-originated from admin-authored snippets
	 * (only the former are removed on restore). Empty string = admin-
	 * authored snippet; any non-empty string = template origin slug.
	 *
	 * On update (id > 0), existing `template_id` is preserved unless the
	 * caller explicitly passes a non-empty new value — admins editing a
	 * template-installed snippet via the regular Edit form (which doesn't
	 * pass template_id) keep its origin tag intact.
	 *
	 * @param string $title       Snippet title.
	 * @param string $content     Snippet content.
	 * @param int    $weight      Priority weight (1-10).
	 * @param int    $id          Existing snippet ID (0 = new).
	 * @param string $template_id Optional. Origin template slug for installs from `ECOMAI_KB_Templates`.
	 *                            Empty string for admin-authored snippets. Default ''.
	 * @return int|WP_Error  Snippet ID or error.
	 */
	public function save_snippet( $title, $content, $weight = 5, $id = 0, $template_id = '' ) {
		$title   = sanitize_text_field( $title );
		$content = sanitize_textarea_field( $content );
		$weight  = max( 1, min( 10, absint( $weight ) ) );
		// v2.8.26 — template origin tag. Sanitized as a slug (the template
		// registry's IDs are alphanumeric + underscore; sanitize_key
		// enforces that shape so a malformed template_id can't pollute
		// the option).
		$template_id = sanitize_key( $template_id );

		if ( empty( $title ) || empty( $content ) ) {
			return new WP_Error( 'invalid_snippet', __( 'Title and content are required.', 'neoadaptive-ai-support' ) );
		}

		$snippets = $this->get_snippets();

		if ( $id > 0 ) {
			// Update existing.
			foreach ( $snippets as $key => $snippet ) {
				if ( $snippet['id'] === $id ) {
					// v2.8.26 — preserve existing template_id when the
					// caller didn't pass one. Admins editing a template-
					// installed snippet via the regular Edit form keep
					// their origin tag.
					$existing_template_id = isset( $snippet['template_id'] ) ? (string) $snippet['template_id'] : '';
					$snippets[ $key ] = self::entry_to_store(
						array(
							'id'          => $id,
							'title'       => $title,
							'content'     => $content,
							'weight'      => $weight,
							'template_id' => '' !== $template_id ? $template_id : $existing_template_id,
							'updated_at'  => current_time( 'mysql', true ),
							'created_at'  => $snippet['created_at'],
						),
						'snippet',
						$snippet
					);
					update_option( self::SNIPPETS_OPTION, $snippets );
					return $id;
				}
			}
			return new WP_Error( 'not_found', __( 'Snippet not found.', 'neoadaptive-ai-support' ) );
		}

		// Generate unique ID.
		$new_id = 1;
		if ( ! empty( $snippets ) ) {
			$ids    = array_column( $snippets, 'id' );
			$new_id = max( $ids ) + 1;
		}

		$snippets[] = self::entry_to_store(
			array(
				'id'          => $new_id,
				'title'       => $title,
				'content'     => $content,
				'weight'      => $weight,
				'template_id' => $template_id, // empty for admin-authored, non-empty for template installs
				'created_at'  => current_time( 'mysql', true ),
				'updated_at'  => current_time( 'mysql', true ),
			),
			'snippet',
			null
		);

		update_option( self::SNIPPETS_OPTION, $snippets );
		return $new_id;
	}

	/**
	 * Deletes a snippet by ID.
	 *
	 * @param int $id Snippet ID.
	 * @return bool|WP_Error True on success.
	 */
	public function delete_snippet( $id ) {
		$id       = absint( $id );
		$snippets = $this->get_snippets();
		$original = count( $snippets );

		$snippets = array_values( array_filter( $snippets, fn( $s ) => $s['id'] !== $id ) );

		if ( count( $snippets ) === $original ) {
			return new WP_Error( 'not_found', __( 'Snippet not found.', 'neoadaptive-ai-support' ) );
		}

		update_option( self::SNIPPETS_OPTION, $snippets );
		return true;
	}

	/**
	 * Updates the base knowledge text.
	 *
	 * @param string $text Knowledge text.
	 */
	public function save_base_knowledge( $text ) {
		update_option( self::BASE_OPTION, sanitize_textarea_field( $text ) );
	}

	// -------------------------------------------------------------------------
	// v2.8.39 — Site Pages (synced WordPress pages/posts/CPTs)
	//
	// Brings native site content into the AI's knowledge base automatically.
	// Most stores publish all customer-relevant content (FAQ, shipping policy,
	// returns, contact, product collections, blog articles) on regular pages,
	// and pre-v2.8.39 the AI was completely unaware of any of it. Snippets +
	// uploaded PDFs covered admin-curated content; Site Pages
	// fills the gap for "everything already published on the site".
	//
	// Architecture: option storage + per-row
	// schema) with three differences:
	//   1. Each row carries `post_id` linking back to the WP post — used by
	//      the live `save_post` / `before_delete_post` hooks to update or
	//      remove the synced row in lockstep with the source post.
	//   2. Each row carries `mode` ('inline' or 'link') chosen at sync time
	//      based on content length — see SITE_PAGES_INLINE_MAX_CHARS. Admin
	//      can override per-row via the toggle in the admin table.
	//   3. Each row carries `excluded` (admin opt-out flag). Admin can flip
	//      a single page off without deleting the row — useful for legal
	//      boilerplate, internal-use pages, etc.
	//
	// Configurable via three options (registered in ECOMAI_Core::set_default_options):
	//   - ecomai_pages_sync_enabled       (default 1, master switch)
	//   - ecomai_pages_sync_post_types    (default ['page'], JSON array of slugs)
	//   - ecomai_pages_sync_max_chars     (default SITE_PAGES_INLINE_MAX_CHARS,
	//                                   threshold for inline vs link mode)
	//
	// Storage option: SITE_PAGES_OPTION ('ecomai_knowledge_pages').
	// -------------------------------------------------------------------------

	/**
	 * v2.8.39 — Returns all synced site-page entries.
	 *
	 * @return array Indexed array of page-entry arrays (see sync_single_page()
	 *               for the schema). Empty array if no pages synced yet.
	 */
	public function get_site_pages() {
		$data = get_option( self::SITE_PAGES_OPTION, array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * v2.8.39 — Returns a single synced page entry by its WP post_id.
	 *
	 * @param int $post_id WP post ID.
	 * @return array|null  Page-entry array or null if not synced.
	 */
	public function get_site_page_by_post_id( $post_id ) {
		$post_id = absint( $post_id );
		foreach ( $this->get_site_pages() as $page ) {
			if ( isset( $page['post_id'] ) && (int) $page['post_id'] === $post_id ) {
				return $page;
			}
		}
		return null;
	}

	/**
	 * v2.8.39 — Returns the list of post types the admin has enabled for sync.
	 *
	 * Defaults to ['page'] (configurable per post-type
	 * checklist; pages enabled by default; admin opts into posts + CPTs).
	 * Always strips 'product' even if admin somehow manages to enable it
	 * (WC products are already synced via the Product Catalog system —
	 * double-syncing would bloat the prompt with duplicate data and cost
	 * more tokens for zero benefit).
	 *
	 * @return string[] Sanitized list of post-type slugs.
	 */
	public function get_synced_post_types() {
		$raw = get_option( 'ecomai_pages_sync_post_types', '' );
		// Stored as JSON array; tolerate legacy comma-separated string.
		if ( is_array( $raw ) ) {
			$types = $raw;
		} elseif ( is_string( $raw ) && '' !== $raw ) {
			$decoded = json_decode( $raw, true );
			if ( is_array( $decoded ) ) {
				$types = $decoded;
			} else {
				// Legacy fallback: comma-separated.
				$types = array_filter( array_map( 'trim', explode( ',', $raw ) ) );
			}
		} else {
			$types = array( 'page' );
		}
		// Defensive sanitize + 'product' exclusion.
		$out = array();
		foreach ( $types as $type ) {
			$type = sanitize_key( $type );
			if ( '' === $type || 'product' === $type ) {
				continue;
			}
			$out[] = $type;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * v2.8.40 — Returns the set of WooCommerce system page IDs to auto-skip
	 * during sync.
	 *
	 * The cart, checkout, and my-account pages are dynamic transactional UI:
	 * their static post_content is essentially just `[woocommerce_cart]` /
	 * `[woocommerce_checkout]` / `[woocommerce_my_account]` shortcodes which
	 * render per-user state at runtime. Capturing snapshots of "Your cart is
	 * empty" or "Please log in" as AI knowledge is at best useless and at
	 * worst misleading — the AI might quote that copy back at customers in
	 * a confusing context.
	 *
	 * Pages we DO keep syncable (not in this list):
	 *   - Shop page → may have admin-authored intro text above the products grid.
	 *   - Terms / Privacy / Refund policy → legitimate informational content
	 *     the AI absolutely needs to be able to quote.
	 *
	 * The list is computed via `wc_get_page_id()` on each WC system page slug;
	 * returns -1 when the page isn't configured. We filter -1 out so admins
	 * who haven't set up cart/checkout/myaccount don't get their inputs
	 * shadowed by a stale "skip post_id=-1" rule.
	 *
	 * @return int[]  Post IDs to auto-skip, possibly empty.
	 */
	public function get_wc_system_page_ids_to_skip() {
		$ids = array();

		if ( function_exists( 'wc_get_page_id' ) ) {
			$slugs = array( 'cart', 'checkout', 'myaccount' );
			foreach ( $slugs as $slug ) {
				$pid = (int) wc_get_page_id( $slug );
				if ( $pid > 0 ) {
					$ids[] = $pid;
				}
			}
		}

		// Some local/demo themes create duplicate transactional pages that are
		// not registered in WooCommerce settings anymore. Catch those by slug
		// and title so they stay out of the Site Pages list.
		$system_names = array( 'cart', 'checkout', 'my-account', 'myaccount' );
		foreach ( $system_names as $name ) {
			$posts = get_posts( array(
				'name'                   => $name,
				'post_type'              => 'page',
				'post_status'            => 'publish',
				'posts_per_page'         => -1,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			) );
			if ( ! empty( $posts ) ) {
				$ids = array_merge( $ids, array_map( 'absint', $posts ) );
			}
		}

		$all_pages = get_posts( array(
			'post_type'              => 'page',
			'post_status'            => 'publish',
			'posts_per_page'         => -1,
			'fields'                 => 'ids',
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
		) );
		foreach ( $all_pages as $pid ) {
			$title_key = sanitize_title( get_the_title( $pid ) );
			if ( in_array( $title_key, $system_names, true ) ) {
				$ids[] = absint( $pid );
			}
		}

		// WordPress's own "Sample Page", as long as nobody has edited it: its placeholder text
		// ("I'm a bike messenger by day…") would otherwise be read to customers as shop facts.
		$sample = get_page_by_path( 'sample-page' );
		if ( $sample instanceof WP_Post && $sample->post_modified_gmt === $sample->post_date_gmt ) {
			$ids[] = (int) $sample->ID;
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * v2.8.39 — Extracts plain text content from a WP post.
	 *
	 * Runs the post's content through `the_content` filter (so shortcodes,
	 * embeds, blocks, etc. expand) then strips HTML and collapses whitespace.
	 * Returns the resulting plain text alongside the title and permalink so
	 * `sync_single_page()` can build a complete row in one call.
	 *
	 * @param WP_Post|int $post WP post object or ID.
	 * @return array|WP_Error  { title, permalink, content, excerpt } or error.
	 */
	public function extract_page_content( $post ) {
		if ( is_numeric( $post ) ) {
			$post = get_post( absint( $post ) );
		}
		if ( ! $post || ! is_a( $post, 'WP_Post' ) ) {
			return new WP_Error( 'not_found', __( 'Page not found.', 'neoadaptive-ai-support' ) );
		}
		if ( 'publish' !== $post->post_status ) {
			return new WP_Error( 'not_published', __( 'Only published pages can be synced.', 'neoadaptive-ai-support' ) );
		}
		// A page behind a password is not public: its text must not reach visitors through the assistant.
		if ( '' !== (string) $post->post_password ) {
			return new WP_Error( 'protected', __( 'Password-protected pages cannot be synced.', 'neoadaptive-ai-support' ) );
		}

		// Run the_content filter so shortcodes, blocks, embeds expand. Use
		// the Block Editor's render path via `apply_filters( 'the_content',
		// ... )` — same as front-end rendering — so dynamic blocks (latest
		// posts, query loop, etc.) emit their actual content rather than
		// raw block markup.
		$raw_content = $post->post_content;
		// Set up the global $post so the_content filter resolves correctly
		// for any plugin that depends on it. setup_postdata() is the
		// canonical way to do this; restore via wp_reset_postdata() after.
		$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
		setup_postdata( $post );
		// The assistant's own shortcode must not be rendered here: a page that
		// only embeds the chat would be "read" as the whole
		// widget interface (every button label and every support category),
		// tens of thousands of characters that say nothing about the shop.
		// The shortcode is swapped for an empty one while the page is rendered.
		global $shortcode_tags;
		$own_shortcode = isset( $shortcode_tags['ecomai_chatbot'] ) ? $shortcode_tags['ecomai_chatbot'] : null;
		add_shortcode( 'ecomai_chatbot', '__return_empty_string' );
		$rendered = apply_filters( 'the_content', $raw_content );
		$rendered = do_shortcode( $rendered );
		if ( null !== $own_shortcode ) {
			add_shortcode( 'ecomai_chatbot', $own_shortcode );
		} else {
			remove_shortcode( 'ecomai_chatbot' );
		}
		wp_reset_postdata();

		// Strip every HTML tag + collapse whitespace. Pages with image-only
		// content or pure layout blocks will produce empty text — that's
		// fine, the sync will skip them with a clear "empty content" error.
		$text = wp_strip_all_tags( $rendered, true );
		$text = preg_replace( '/[ \t]+/', ' ', $text );
		$text = preg_replace( '/\n{3,}/', "\n\n", $text );
		$text = trim( $text );

		$excerpt = '';
		if ( ! empty( $post->post_excerpt ) ) {
			$excerpt = wp_strip_all_tags( $post->post_excerpt );
		}
		// If no manual excerpt, derive a short summary from the body. 200
		// chars is enough for "what does this page cover" without bloating
		// the prompt's link section. wp_trim_words gives us a clean
		// sentence-aware truncation.
		if ( '' === $excerpt && '' !== $text ) {
			$excerpt = wp_trim_words( $text, 35, '…' );
		}

		// Custom fields (ACF) of the page: opening hours, addresses, sizes…
		$fields = ECOMAI_Custom_Fields::text( $post->ID );
		if ( '' !== $fields ) {
			$text = trim( $text . "\n\nDetails:\n" . $fields );
		}

		return array(
			'title'     => $post->post_title,
			'permalink' => get_permalink( $post ),
			'content'   => $text,
			'excerpt'   => $excerpt,
		);
	}

	/**
	 * v2.8.39 — Syncs a single page (insert or update its row).
	 *
	 * Reads the post via extract_page_content(), decides inline-vs-link mode
	 * by comparing content length against `ecomai_pages_sync_max_chars` (
	 * smart hybrid), and writes/updates the row in the SITE_PAGES_OPTION.
	 *
	 * Per-row schema:
	 *   - id                    Auto-increment within the option (mirrors
	 *                           snippet pattern).
	 *   - post_id               WP post ID (the link back to the source).
	 *   - post_type             'page', 'post', or any synced CPT slug.
	 *   - title                 Post title.
	 *   - permalink             get_permalink() result.
	 *   - content               Plain-text content (full body for inline,
	 *                           same value retained for link mode so admins
	 *                           can switch modes without re-extracting).
	 *   - excerpt               Short summary (200 chars or post_excerpt).
	 *   - mode                  'inline' (content < threshold) or 'link'.
	 *   - manual_mode           '' = auto by length, 'inline' or 'link' if
	 *                           admin overrode via the per-row toggle.
	 *   - weight                1-10 (default 5). Affects compile order.
	 *   - excluded              Admin opt-out flag (default false).
	 *   - chars                 Cached strlen( content ) for the admin UI.
	 *   - last_sync_error       '' on success, error message on failure.
	 *   - synced_at             GMT timestamp of last successful sync.
	 *   - created_at            First-sync GMT timestamp.
	 *   - updated_at            Most recent write (success or failure).
	 *
	 * @param int|WP_Post $post   Post to sync.
	 * @param array       $opts   Optional overrides:
	 *                            - 'manual_mode' (string): '' for auto,
	 *                              'inline' or 'link' to force mode.
	 * @return array|WP_Error    Updated page-entry array or error.
	 */
	public function sync_single_page( $post, $opts = array() ) {
		if ( is_numeric( $post ) ) {
			$post = get_post( absint( $post ) );
		}
		if ( ! $post || ! is_a( $post, 'WP_Post' ) ) {
			return new WP_Error( 'not_found', __( 'Page not found.', 'neoadaptive-ai-support' ) );
		}

		$post_id   = (int) $post->ID;
		$post_type = $post->post_type;

		// Refuse to sync 'product' even if admin somehow forces it. WC
		// products are already in the AI's knowledge via the Product Catalog
		// system — duplicate sync would bloat the prompt for zero benefit.
		if ( 'product' === $post_type ) {
			return new WP_Error( 'product_excluded', __( 'WooCommerce products are already synced via the Product Catalog and should not be synced here.', 'neoadaptive-ai-support' ) );
		}

		// v2.8.40 — Refuse cart / checkout / my-account WC system pages.
		// See get_wc_system_page_ids_to_skip() docblock for the rationale.
		// Hard-skip at the source so these pages never appear in the synced
		// table and never bloat the AI's knowledge with stale "Your cart is
		// empty" / "Please log in" copy.
		$wc_skip_ids = $this->get_wc_system_page_ids_to_skip();
		if ( in_array( $post_id, $wc_skip_ids, true ) ) {
			return new WP_Error( 'wc_system_page', __( 'Cart, checkout, and my-account pages show different content to each customer and aren\'t synced.', 'neoadaptive-ai-support' ) );
		}

		$pages    = $this->get_site_pages();
		$existing = null;
		$key      = null;
		foreach ( $pages as $k => $p ) {
			if ( isset( $p['post_id'] ) && (int) $p['post_id'] === $post_id ) {
				$existing = $p;
				$key      = $k;
				break;
			}
		}

		// Cap check (only on insert).
		$page_cap = self::MAX_SITE_PAGES;
		if ( null === $existing && count( $pages ) >= $page_cap ) {
			return new WP_Error( 'limit_reached', sprintf(
				/* translators: %d: max site pages */
				__( 'Maximum of %d site pages reached.', 'neoadaptive-ai-support' ),
				$page_cap
			) );
		}

		$now = current_time( 'mysql', true );

		// Extract content. On failure, persist the error on the row so the
		// admin sees what went wrong without losing prior content.
		$extracted = $this->extract_page_content( $post );
		if ( is_wp_error( $extracted ) ) {
			if ( null === $existing ) {
				// Nothing to persist; just bubble up.
				return $extracted;
			}
			// Update the error stamp on the existing row but keep its content.
			$pages[ $key ]['last_sync_error']      = $extracted->get_error_message();
			$pages[ $key ]['updated_at']           = $now;
			update_option( self::SITE_PAGES_OPTION, $pages );
			return $extracted;
		}

		// Decide mode (smart hybrid).
		$threshold     = (int) get_option( 'ecomai_pages_sync_max_chars', self::SITE_PAGES_INLINE_MAX_CHARS );
		$threshold     = max( 100, min( 50000, $threshold ) );
		$content_chars = strlen( $extracted['content'] );
		$auto_mode     = ( $content_chars < $threshold && $content_chars > 0 ) ? 'inline' : 'link';
		$manual_mode   = isset( $opts['manual_mode'] ) ? sanitize_key( (string) $opts['manual_mode'] ) : ( $existing['manual_mode'] ?? '' );
		if ( ! in_array( $manual_mode, array( '', 'inline', 'link' ), true ) ) {
			$manual_mode = '';
		}
		$effective_mode = '' !== $manual_mode ? $manual_mode : $auto_mode;

		// What is stored never exceeds what can be used. A page in link mode
		// only gives its title, address and summary to the AI, so its text is
		// kept up to the inline limit (enough for the admin preview); a page
		// forced inline by the admin is kept up to SITE_PAGES_STORE_MAX_CHARS.
		// `chars` keeps the real length of the page so the mode decision and
		// the admin screen stay truthful. Before this, the full text of any
		// page was stored whatever the limit (60,000+ characters for a page
		// with a large widget on it).
		$store_max = ( 'link' === $effective_mode )
			? $threshold
			: max( $threshold, (int) apply_filters( 'ecomai_pages_sync_store_max_chars', self::SITE_PAGES_STORE_MAX_CHARS ) );
		if ( $content_chars > $store_max ) {
			$extracted['content'] = function_exists( 'mb_strcut' )
				? mb_strcut( $extracted['content'], 0, $store_max, 'UTF-8' )
				: substr( $extracted['content'], 0, $store_max );
		}

		// Weight and exclusion of an existing row are kept.
		// A new row starts inactive: the admin chooses which pages feed the AI.
		$weight = isset( $existing['weight'] ) ? (int) $existing['weight'] : 5;
		if ( null !== $existing ) {
			$excluded = ! empty( $existing['excluded'] );
		} else {
			$excluded = false; // a newly synced page is used by the assistant
		}

		$row = array(
			'id'              => $existing['id'] ?? 0,
			'post_id'         => $post_id,
			'post_type'       => $post_type,
			'title'           => $extracted['title'],
			'permalink'       => $extracted['permalink'],
			'content'         => $extracted['content'],
			'excerpt'         => $extracted['excerpt'],
			'mode'            => $effective_mode,
			'manual_mode'     => $manual_mode,
			'weight'          => $weight,
			'excluded'        => $excluded,
			'chars'           => $content_chars,
			'last_sync_error' => '',
			'synced_at'       => $now,
			'updated_at'      => $now,
			'created_at'      => $existing['created_at'] ?? $now,
		);

		if ( null === $existing ) {
			// New row — assign next id.
			$next_id    = 1;
			if ( ! empty( $pages ) ) {
				$ids     = array_column( $pages, 'id' );
				$next_id = max( $ids ) + 1;
			}
			$row['id'] = $next_id;
			$row       = self::entry_to_store( $row, 'page', null );
			$pages[]   = $row;
		} else {
			$row           = self::entry_to_store( $row, 'page', $existing );
			$pages[ $key ] = $row;
		}

		update_option( self::SITE_PAGES_OPTION, $pages );
		return $row;
	}

	/**
	 * v2.8.39 — Removes a synced page row by its WP post_id.
	 *
	 * Called by the `before_delete_post` hook (WP-side delete) and by the
	 * admin's per-row delete button. Idempotent — returning success when
	 * the row doesn't exist is fine, since "the row is gone" is the
	 * desired post-condition either way.
	 *
	 * @param int $post_id WP post ID.
	 * @return bool  True if a row was removed, false if no matching row.
	 */
	public function delete_site_page( $post_id ) {
		$post_id = absint( $post_id );
		$pages   = $this->get_site_pages();
		$before  = count( $pages );
		$pages   = array_values( array_filter( $pages, function ( $p ) use ( $post_id ) {
			return ! ( isset( $p['post_id'] ) && (int) $p['post_id'] === $post_id );
		} ) );
		if ( count( $pages ) === $before ) {
			return false;
		}
		update_option( self::SITE_PAGES_OPTION, $pages );
		return true;
	}

	/**
	 * v2.8.39 — Bulk sync of every published post in the configured post types.
	 *
	 * Called by:
	 *   - The daily `ecomai_sync_site_pages_cron` cron (lightweight scan to
	 *     pick up changes the live save_post hook missed — e.g. content
	 *     edited via WP-CLI or direct DB write).
	 *   - The "🔄 Sync now" button in the admin UI.
	 *   - The plugin activation hook (initial sync of existing pages).
	 *
	 * Returns a summary of what happened so the admin sees actionable
	 * feedback ("Synced 12 pages — 8 inline, 4 link, 0 errors").
	 *
	 * @return array { total, synced, errors, inline, link, excluded }
	 */
	public function sync_site_pages() {
		$summary = array(
			'total'    => 0,
			'synced'   => 0,
			'errors'   => 0,
			'inline'   => 0,
			'link'     => 0,
			'excluded' => 0,
			'removed'  => 0,
			'partial'  => false,
		);

		if ( ! get_option( 'ecomai_pages_sync_enabled', 1 ) ) {
			return $summary;
		}

		$post_types = $this->get_synced_post_types();
		if ( empty( $post_types ) ) {
			return $summary;
		}

		// Collect every published post of every enabled type. WP_Query in
		// batches of 100 to keep memory bounded on sites with hundreds of
		// pages. We don't need the full post objects here — just IDs —
		// then sync_single_page() fetches and renders each as it goes.
		$paged   = 1;
		$all_ids = array();
		do {
			$query = new WP_Query( array(
				'post_type'              => $post_types,
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => 100,
				'paged'                  => $paged,
				'fields'                 => 'ids',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			) );
			$ids   = $query->posts;
			if ( empty( $ids ) ) {
				break;
			}
			$all_ids = array_merge( $all_ids, $ids );
			$paged++;
			// Safety belt: cap total work at MAX_SITE_PAGES * 2 so a
			// misconfigured CPT can't loop forever.
			if ( count( $all_ids ) >= ( self::MAX_SITE_PAGES * 2 ) ) {
				break;
			}
		} while ( true );

		// v2.8.40 — Filter out WC system pages (cart / checkout / myaccount)
		// BEFORE the loop, so they don't show up as "errors" in the summary
		// and admin doesn't see misleading "1 error" counts on every Sync now.
		// The per-page sync_single_page() call would correctly refuse them
		// either way, but pre-filtering keeps the summary clean and avoids
		// even attempting the extract_page_content() path.
		$wc_skip_ids = $this->get_wc_system_page_ids_to_skip();
		if ( ! empty( $wc_skip_ids ) ) {
			$wc_skip_set = array_flip( $wc_skip_ids );
			$all_ids     = array_values( array_filter( $all_ids, function ( $pid ) use ( $wc_skip_set ) {
				return ! isset( $wc_skip_set[ (int) $pid ] );
			} ) );
		}

		$summary['total'] = count( $all_ids );

		// Sync each. Track which post_ids we touched so we can prune rows
		// for pages that no longer exist (e.g. admin unpublished or
		// deleted via WP-CLI without the before_delete_post hook firing).
		//
		// One run works for at most SITE_PAGES_SYNC_SECONDS: rendering a page can be slow on a
		// site with a page builder, and the request must end before the server gives up on it.
		// Pages not in the list yet go first, so the next run carries on where this one stopped.
		// Among the pages already in the list, the ones read longest ago go first.
		$known_ids = array();
		foreach ( $this->get_site_pages() as $known_page ) {
			$known_ids[ (int) ( $known_page['post_id'] ?? 0 ) ] = (string) ( $known_page['updated_at'] ?? '' );
		}
		$new_ids = array();
		$old_ids = array();
		foreach ( $all_ids as $post_id ) {
			if ( isset( $known_ids[ (int) $post_id ] ) ) {
				$old_ids[] = (int) $post_id;
			} else {
				$new_ids[] = (int) $post_id;
			}
		}
		usort(
			$old_ids,
			static function ( $a, $b ) use ( $known_ids ) {
				return strcmp( $known_ids[ $a ], $known_ids[ $b ] );
			}
		);
		$all_ids = array_merge( $new_ids, $old_ids );
		$started = microtime( true );

		$touched_post_ids = array();
		foreach ( $all_ids as $post_id ) {
			if ( ( microtime( true ) - $started ) > self::SITE_PAGES_SYNC_SECONDS ) {
				$summary['partial'] = true;
				break;
			}
			$post_id = (int) $post_id;
			$result  = $this->sync_single_page( $post_id );
			if ( is_wp_error( $result ) ) {
				$summary['errors']++;
				continue;
			}
			$touched_post_ids[ $post_id ] = true;
			$summary['synced']++;
			if ( ! empty( $result['excluded'] ) ) {
				$summary['excluded']++;
			} elseif ( 'link' === ( $result['mode'] ?? '' ) ) {
				$summary['link']++;
			} else {
				$summary['inline']++;
			}
		}

		// A run that stopped early has not read every page: rows are then kept as long as their
		// page is still one of the published pages found above.
		if ( ! empty( $summary['partial'] ) ) {
			$touched_post_ids = array_fill_keys( array_map( 'intval', $all_ids ), true );
		}

		// Prune stale rows (post no longer in the published-and-enabled set).
		$pages    = $this->get_site_pages();
		$kept     = array();
		$pruned   = 0;
		foreach ( $pages as $page ) {
			$pid = (int) ( $page['post_id'] ?? 0 );
			if ( $pid > 0 && isset( $touched_post_ids[ $pid ] ) ) {
				$kept[] = $page;
			} else {
				// Row references a post that's no longer in the synced set
				// — either deleted, unpublished, post-type disabled, or
				// otherwise missing. Drop it cleanly.
				$pruned++;
			}
		}
		if ( $pruned > 0 ) {
			update_option( self::SITE_PAGES_OPTION, array_values( $kept ) );
			$summary['removed'] = $pruned;
		}

		update_option( 'ecomai_pages_sync_last_run', current_time( 'mysql', true ) );

		return $summary;
	}

	/**
	 * v2.8.39 — Toggles the `excluded` flag on a single page row.
	 *
	 * @param int  $post_id WP post ID.
	 * @param bool $excluded New value.
	 * @return bool  True on success, false if not found.
	 */
	public function toggle_site_page_exclude( $post_id, $excluded ) {
		$post_id  = absint( $post_id );
		$excluded = (bool) $excluded;
		$pages    = $this->get_site_pages();


		foreach ( $pages as $key => $page ) {
			if ( isset( $page['post_id'] ) && (int) $page['post_id'] === $post_id ) {
				$pages[ $key ]['excluded']   = $excluded;
				$pages[ $key ]['updated_at'] = current_time( 'mysql', true );
				update_option( self::SITE_PAGES_OPTION, $pages );
				return true;
			}
		}
		return false;
	}

	/**
	 * One-time, for installs from before 2.8.67: when more pages are switched on than the
	 * technical maximum (MAX_SITE_PAGES), the lowest-weighted ones are switched off, so the
	 * switch of a page says exactly whether the AI reads it.
	 */
	public function migrate_pages_cap_v2_8_67() {
		if ( get_option( 'ecomai_pages_cap_migrated_v2_8_67' ) ) {
			return;
		}
		$pages = $this->get_site_pages();
		if ( empty( $pages ) ) {
			update_option( 'ecomai_pages_cap_migrated_v2_8_67', 1 );
			return;
		}
		$cap_limit = self::MAX_SITE_PAGES;
		// Build the active pool, sort by weight desc + title asc, slice to cap.
		$active_pool = array();
		foreach ( $pages as $key => $page ) {
			if ( empty( $page['excluded'] ) ) {
				$active_pool[ $key ] = $page;
			}
		}
		if ( count( $active_pool ) <= $cap_limit ) {
			update_option( 'ecomai_pages_cap_migrated_v2_8_67', 1 );
			return;
		}
		uasort( $active_pool, function ( $a, $b ) {
			$wa = isset( $a['weight'] ) ? (int) $a['weight'] : 5;
			$wb = isset( $b['weight'] ) ? (int) $b['weight'] : 5;
			if ( $wa !== $wb ) {
				return $wb - $wa; // weight desc
			}
			$ta = isset( $a['title'] ) ? (string) $a['title'] : '';
			$tb = isset( $b['title'] ) ? (string) $b['title'] : '';
			return strcasecmp( $ta, $tb );
		} );
		// Top-cap keys are the survivors; anything past cap gets demoted.
		$keep_keys = array_slice( array_keys( $active_pool ), 0, $cap_limit );
		$keep_set  = array_flip( $keep_keys );
		foreach ( $pages as $key => $page ) {
			if ( ! empty( $page['excluded'] ) ) {
				continue; // already excluded, skip
			}
			if ( isset( $keep_set[ $key ] ) ) {
				continue; // one of the survivors
			}
			$pages[ $key ]['excluded']   = true;
			$pages[ $key ]['updated_at'] = current_time( 'mysql', true );
		}
		update_option( self::SITE_PAGES_OPTION, $pages );
		update_option( 'ecomai_pages_cap_migrated_v2_8_67', 1 );
	}

	/**
	 * One-time, for installs from before 2.8.129: WooCommerce's cart, checkout and account pages
	 * are taken out of the Site Pages list (their content is not static knowledge).
	 */
	public function migrate_site_pages_explicit_choice_v2_8_129() {
		if ( get_option( 'ecomai_pages_explicit_choice_migrated_v2_8_129' ) ) {
			return;
		}

		$pages = $this->get_site_pages();
		if ( empty( $pages ) ) {
			update_option( 'ecomai_pages_explicit_choice_migrated_v2_8_129', 1 );
			return;
		}

		$skip_ids = array_flip( $this->get_wc_system_page_ids_to_skip() );
		$changed  = false;
		$kept     = array();

		foreach ( $pages as $page ) {
			$post_id = isset( $page['post_id'] ) ? (int) $page['post_id'] : 0;
			if ( $post_id > 0 && isset( $skip_ids[ $post_id ] ) ) {
				$changed = true;
				continue;
			}


			$kept[] = $page;
		}

		if ( $changed ) {
			update_option( self::SITE_PAGES_OPTION, array_values( $kept ) );
		}

		update_option( 'ecomai_pages_explicit_choice_migrated_v2_8_129', 1 );
	}

	/**
	 * One-time, for installs from before 2.8.130 that already have a Site Pages list: one discovery
	 * pass, so eligible pages that were never in the list appear without a click on "Sync now".
	 *
	 * A new install has no list and gets no pass: pages are read when the administrator clicks
	 * "Sync now" or the setup guide's scan. The pass renders every published page, so it never
	 * runs on a visitor's request, and it is marked as done before it starts so that a slow or
	 * interrupted pass is not started again by the next request.
	 */
	public function migrate_site_pages_resync_v2_8_130() {
		if ( get_option( 'ecomai_pages_resynced_v2_8_130' ) ) {
			return;
		}

		if ( empty( $this->get_site_pages() ) ) {
			update_option( 'ecomai_pages_resynced_v2_8_130', 1 );
			return;
		}

		if ( ! is_admin() || wp_doing_ajax() || wp_doing_cron() ) {
			return;
		}

		if ( ! did_action( 'init' ) ) {
			add_action( 'init', array( $this, 'migrate_site_pages_resync_v2_8_130' ), 20 );
			return;
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		update_option( 'ecomai_pages_resynced_v2_8_130', 1 );

		if ( get_option( 'ecomai_pages_sync_enabled', 1 ) ) {
			$this->sync_site_pages();
		}
	}

	/**
	 * v2.8.39 — Sets the manual_mode override for a single page row.
	 *
	 * Admin can force a long page to render inline (e.g. a critical FAQ
	 * page that's 3000 chars but the AI MUST know all of it) or force a
	 * short page to render as a link (e.g. a "Sign up for our newsletter"
	 * page that's only 800 chars but admin doesn't want it cluttering the
	 * inline knowledge — better as a link the AI can suggest).
	 *
	 * @param int    $post_id     WP post ID.
	 * @param string $manual_mode '', 'inline', or 'link'.
	 * @return bool  True on success, false if not found.
	 */
	public function set_site_page_manual_mode( $post_id, $manual_mode ) {
		$post_id     = absint( $post_id );
		$manual_mode = sanitize_key( (string) $manual_mode );
		if ( ! in_array( $manual_mode, array( '', 'inline', 'link' ), true ) ) {
			return false;
		}
		$pages = $this->get_site_pages();
		foreach ( $pages as $key => $page ) {
			if ( isset( $page['post_id'] ) && (int) $page['post_id'] === $post_id ) {
				$pages[ $key ]['manual_mode'] = $manual_mode;
				// Recompute effective mode: manual override wins, else fall
				// back to length-based auto.
				$threshold = (int) get_option( 'ecomai_pages_sync_max_chars', self::SITE_PAGES_INLINE_MAX_CHARS );
				$threshold = max( 100, min( 50000, $threshold ) );
				$chars     = (int) ( $page['chars'] ?? strlen( $page['content'] ?? '' ) );
				$auto_mode = ( $chars < $threshold && $chars > 0 ) ? 'inline' : 'link';
				$pages[ $key ]['mode']       = '' !== $manual_mode ? $manual_mode : $auto_mode;
				$pages[ $key ]['updated_at'] = current_time( 'mysql', true );
				update_option( self::SITE_PAGES_OPTION, $pages );
				// A page stored in link mode only keeps the start of its text.
				// When it becomes inline, read the page again so the AI gets
				// all of it (up to the storage ceiling).
				if ( 'inline' === $pages[ $key ]['mode'] && strlen( (string) ( $page['content'] ?? '' ) ) < $chars ) {
					$this->sync_single_page( $post_id, array( 'manual_mode' => $manual_mode ) );
				}
				return true;
			}
		}
		return false;
	}

	/**
	 * v2.8.39 — Fired on `save_post` when a synced page is updated.
	 *
	 * Skips revisions, autosaves, and posts whose type isn't in the synced
	 * set. Re-syncs the post via sync_single_page() to pick up the new
	 * content. If the post was just unpublished (status changed away from
	 * 'publish'), removes the synced row so the AI no longer sees it.
	 *
	 * Hooked from ECOMAI_Core::init() with priority 20 so it runs after the
	 * normal save_post pipeline.
	 *
	 * @param int     $post_id WP post ID.
	 * @param WP_Post $post    Post object (passed by save_post hook).
	 * @return void
	 */
	public function on_save_post( $post_id, $post = null ) {
		// Skip autosaves, revisions, ajax updates that aren't real saves.
		if ( wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( ! get_option( 'ecomai_pages_sync_enabled', 1 ) ) {
			return;
		}
		if ( ! $post ) {
			$post = get_post( $post_id );
		}
		if ( ! $post ) {
			return;
		}
		// Only act on synced post types.
		$types = $this->get_synced_post_types();
		if ( ! in_array( $post->post_type, $types, true ) ) {
			// Type not in synced set — but if a row exists from a previous
			// sync (admin disabled the type after the row was created),
			// remove it so the AI doesn't see stale content.
			$existing = $this->get_site_page_by_post_id( $post_id );
			if ( $existing ) {
				$this->delete_site_page( $post_id );
			}
			return;
		}

		// v2.8.40 — Drop any stale row for WC system pages (cart / checkout
		// / myaccount). Belt-and-braces: sync_single_page() also refuses
		// these via its own guard, but if a row was created under v2.8.39
		// before this auto-skip existed, the on_save_post hook fires when
		// admin edits the page again — we should clean up the row instead
		// of leaving it stale.
		$wc_skip_ids = $this->get_wc_system_page_ids_to_skip();
		if ( in_array( (int) $post_id, $wc_skip_ids, true ) ) {
			$existing = $this->get_site_page_by_post_id( $post_id );
			if ( $existing ) {
				$this->delete_site_page( $post_id );
			}
			return;
		}
		// If the post was just unpublished or given a password, drop the row.
		if ( 'publish' !== $post->post_status || '' !== (string) $post->post_password ) {
			$this->delete_site_page( $post_id );
			return;
		}

		// Re-sync to pick up new content.
		$result = $this->sync_single_page( $post );
		if ( is_wp_error( $result ) ) {
			ecomai_log( sprintf(
				'[ECOMAI Site Pages] save_post sync failed for post #%d: %s',
				$post_id,
				$result->get_error_message()
			) );
		}
	}

	/**
	 * v2.8.39 — Fired on `before_delete_post` when a synced page is being deleted.
	 *
	 * Removes the synced row so the AI doesn't keep a reference to a
	 * deleted page. Hooked from ECOMAI_Core::init() with default priority.
	 *
	 * @param int $post_id WP post ID.
	 * @return void
	 */
	public function on_before_delete_post( $post_id ) {
		$this->delete_site_page( $post_id );
	}

	// -------------------------------------------------------------------------
	// Documents (stored files — PDFs, manuals, etc.)
	// -------------------------------------------------------------------------

	/**
	 * Knowledge the shop owner entered that the assistant cannot use as it stands, so that this is
	 * said out loud instead of leaving the assistant quietly without answers. On one live shop
	 * 10 of the 13 entries were starter templates never filled in: all ignored, nobody knew.
	 *
	 * @return array { unfinished: int, total_snippets: int, docs_no_summary: int, total_docs: int }
	 */
	public function unusable_knowledge() {
		$out      = array( 'unfinished' => 0, 'total_snippets' => 0, 'docs_no_summary' => 0, 'total_docs' => 0 );
		$snippets = (array) $this->get_snippets();
		$check    = class_exists( 'ECOMAI_KB_Templates' );
		foreach ( $snippets as $snippet ) {
			if ( empty( $snippet['title'] ) || empty( $snippet['content'] ) ) {
				continue;
			}
			$out['total_snippets']++;
			if ( $check && ECOMAI_KB_Templates::content_has_placeholder( $snippet['content'] ) ) {
				$out['unfinished']++;
			}
		}
		foreach ( (array) $this->get_documents() as $doc ) {
			if ( empty( $doc['file_url'] ) ) {
				continue;
			}
			$out['total_docs']++;
			// A document the assistant could not read is only a title and a link to it.
			if ( (int) ( $doc['chars'] ?? 0 ) <= 0 && ! $this->get_document_chunks( (int) ( $doc['id'] ?? 0 ) ) ) {
				$out['docs_no_summary']++;
			}
		}
		return $out;
	}

	/* ---------------------------------------------------------------------
	 * Reading inside documents
	 *
	 * A manual uploaded here used to reach the assistant as a title, a link and the first 80
	 * words. Its text is now kept in pieces, and the pieces that match the customer's question
	 * are given to the assistant with the document's name, so it can answer from the manual.
	 * ------------------------------------------------------------------ */

	/** Option prefix of a document's text pieces (one option per document, not autoloaded). */
	const DOC_TEXT_PREFIX = 'ecomai_doc_text_';

	/**
	 * The text of a file, readable or nothing.
	 *
	 * @param string $path      Absolute path.
	 * @param string $mime_type MIME type.
	 * @return array { text: string, method: 'text'|'none' }
	 */
	public function read_document_text( $path, $mime_type ) {
		$text   = '';
		$parsed = $this->parse_document( $path, $mime_type );
		if ( ! is_wp_error( $parsed ) && is_string( $parsed ) ) {
			$text = self::clean_document_text( $parsed );
		}
		// Mostly unprintable characters: the parser could not decode the fonts of this file.
		$printable = strlen( $text ) > 0 ? preg_match_all( '/[\x20-\x7E\xC2-\xF4\n\t]/', $text ) / strlen( $text ) : 0;
		if ( $printable < 0.5 ) {
			$text = '';
		}
		/**
		 * Filters the text read from a knowledge document.
		 *
		 * @param string $text      Text read from the file, '' when none could be read.
		 * @param string $path      Absolute path of the file.
		 * @param string $mime_type MIME type of the file.
		 */
		$filtered = apply_filters( 'ecomai_document_text', $text, $path, (string) $mime_type );
		if ( is_string( $filtered ) && $filtered !== $text ) {
			$text = self::clean_document_text( $filtered );
		}
		if ( strlen( $text ) >= 40 ) {
			return array( 'text' => $text, 'method' => 'text' );
		}
		return array( 'text' => '', 'method' => 'none' );
	}

	/**
	 * Document text as valid UTF-8 without control characters, spaces tidied.
	 *
	 * @param string $text Raw text.
	 * @return string
	 */
	public static function clean_document_text( $text ) {
		$text = self::to_utf8( (string) $text );
		$text = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string) $text );
		$text = preg_replace( '/[ \t]+/u', ' ', (string) $text );
		$text = preg_replace( '/\n{3,}/u', "\n\n", (string) $text );
		return trim( (string) $text );
	}

	/**
	 * Text from a file as UTF-8, whatever one-byte encoding it came in.
	 *
	 * PDF files write their accented letters either the Windows way or the old Mac way
	 * (MacRomanEncoding is in the PDF standard). Read the wrong way, "Réponses fréquentes"
	 * comes out as "RŽponses frŽquentes" and no French question matches it any more. The two
	 * are told apart by where the accented letters sit: Windows keeps them in the upper range
	 * (é = E9), the Mac encoding in the 80-9F range (é = 8E), which Windows hardly uses.
	 *
	 * @param string $text Raw text.
	 * @return string Valid UTF-8.
	 */
	public static function to_utf8( $text ) {
		$text = (string) $text;
		if ( '' === $text || preg_match( '//u', $text ) ) {
			return self::repair_mac_text( $text );
		}
		$low  = preg_match_all( '/[\x80-\x84\x86-\x90\x98-\x9F]/', $text );
		$high = preg_match_all( '/[\xE0-\xFC]/', $text );
		if ( $low > $high ) {
			static $mac = null;
			if ( null === $mac ) {
				$mac = array( 'Ä', 'Å', 'Ç', 'É', 'Ñ', 'Ö', 'Ü', 'á', 'à', 'â', 'ä', 'ã', 'å', 'ç', 'é', 'è', 'ê', 'ë', 'í', 'ì', 'î', 'ï', 'ñ', 'ó', 'ò', 'ô', 'ö', 'õ', 'ú', 'ù', 'û', 'ü', '†', '°', '¢', '£', '§', '•', '¶', 'ß', '®', '©', '™', '´', '¨', '≠', 'Æ', 'Ø', '∞', '±', '≤', '≥', '¥', 'µ', '∂', '∑', '∏', 'π', '∫', 'ª', 'º', 'Ω', 'æ', 'ø', '¿', '¡', '¬', '√', 'ƒ', '≈', '∆', '«', '»', '…', ' ', 'À', 'Ã', 'Õ', 'Œ', 'œ', '–', '—', '“', '”', '‘', '’', '÷', '◊', 'ÿ', 'Ÿ', '⁄', '€', '‹', '›', 'ﬁ', 'ﬂ', '‡', '·', '‚', '„', '‰', 'Â', 'Ê', 'Á', 'Ë', 'È', 'Í', 'Î', 'Ï', 'Ì', 'Ó', 'Ô', '', 'Ò', 'Ú', 'Û', 'Ù', 'ı', 'ˆ', '˜', '¯', '˘', '˙', '˚', '¸', '˝', '˛', 'ˇ' );
			}
			$out = '';
			$len = strlen( $text );
			for ( $i = 0; $i < $len; $i++ ) {
				$o    = ord( $text[ $i ] );
				$out .= $o < 0x80 ? $text[ $i ] : $mac[ $o - 0x80 ];
			}
			return $out;
		}
		$out = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $text, 'UTF-8', 'Windows-1252' ) : '';
		return preg_match( '//u', (string) $out ) && '' !== $out ? $out : wp_check_invalid_utf8( $text, true );
	}

	/**
	 * Repairs text that was already converted the wrong way (Mac bytes read as Windows ones):
	 * documents stored by an earlier version. Done only when the tell-tale letters are frequent.
	 *
	 * @param string $text UTF-8 text.
	 * @return string
	 */
	public static function repair_mac_text( $text ) {
		$bad = preg_match_all( '/[ŽˆÕƒ]|\x{008F}|\x{009D}/u', $text );
		if ( $bad < 5 || preg_match_all( '/[éèàêç]/u', $text ) > $bad ) {
			return $text;
		}
		$bytes = function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $text, 'Windows-1252', 'UTF-8' ) : '';
		if ( '' === (string) $bytes || preg_match( '//u', $bytes ) ) {
			return $text;
		}
		$fixed = self::to_utf8( $bytes );
		return preg_match_all( '/[éèàêç]/u', $fixed ) > $bad / 2 ? $fixed : $text;
	}

	/**
	 * Cuts a text into pieces of about 900 characters, on paragraph or sentence ends.
	 *
	 * @param string $text Text.
	 * @param int    $size Target size of a piece.
	 * @return string[]
	 */
	public static function chunk_document_text( $text, $size = 900 ) {
		$text = trim( (string) $text );
		if ( '' === $text ) {
			return array();
		}
		$len    = function_exists( 'mb_strlen' ) ? 'mb_strlen' : 'strlen';
		$sub    = function_exists( 'mb_substr' ) ? 'mb_substr' : 'substr';
		$parts  = preg_split( '/(?<=[.!?:;])\s+|\n+/u', $text, -1, PREG_SPLIT_NO_EMPTY );
		$chunks = array();
		$buf    = '';
		foreach ( (array) $parts as $part ) {
			$part = trim( $part );
			while ( $len( $part ) > $size ) { // One very long run without a sentence end.
				if ( '' !== $buf ) {
					$chunks[] = $buf;
					$buf      = '';
				}
				$chunks[] = $sub( $part, 0, $size );
				$part     = $sub( $part, $size );
			}
			if ( '' !== $buf && $len( $buf ) + $len( $part ) + 1 > $size ) {
				$chunks[] = $buf;
				$buf      = '';
			}
			$buf = '' === $buf ? $part : $buf . ' ' . $part;
		}
		if ( '' !== trim( $buf ) ) {
			$chunks[] = $buf;
		}
		// A very large manual is kept to its first 600 pieces (about 540,000 characters).
		return array_slice( $chunks, 0, (int) apply_filters( 'ecomai_document_max_chunks', 600 ) );
	}

	/**
	 * Stores the text of one document and notes how it was read.
	 *
	 * @param int    $id     Document id.
	 * @param string $text   Its text ('' when it could not be read).
	 * @param string $method 'text', 'filter' or 'none'.
	 * @return int Characters kept.
	 */
	public function store_document_text( $id, $text, $method ) {
		$id     = absint( $id );
		$chunks = self::chunk_document_text( $text );
		if ( $chunks ) {
			update_option( self::DOC_TEXT_PREFIX . $id, $chunks, false );
		} else {
			delete_option( self::DOC_TEXT_PREFIX . $id );
		}
		$chars = array_sum( array_map( 'strlen', $chunks ) );
		$docs  = $this->get_documents();
		foreach ( $docs as &$doc ) {
			if ( isset( $doc['id'] ) && (int) $doc['id'] === $id ) {
				$doc['chars']   = $chars;
				$doc['read_by'] = $chunks ? $method : 'none';
				$doc['read_at'] = current_time( 'mysql', true );
			}
		}
		unset( $doc );
		update_option( self::DOCUMENTS_OPTION, $docs );
		return $chars;
	}

	/**
	 * The stored text pieces of a document.
	 *
	 * @param int $id Document id.
	 * @return string[]
	 */
	public function get_document_chunks( $id ) {
		$chunks = $id > 0 ? get_option( self::DOC_TEXT_PREFIX . absint( $id ), array() ) : array();
		return is_array( $chunks ) ? $chunks : array();
	}

	/**
	 * Reads documents uploaded before their text was kept.
	 *
	 * @param int $max Documents to read in one go.
	 * @return int Documents read.
	 */
	public function read_unread_documents( $max = 5 ) {
		$done = 0;
		foreach ( $this->get_documents() as $doc ) {
			if ( $done >= $max ) {
				break;
			}
			if ( isset( $doc['read_at'] ) || empty( $doc['file_path'] ) || ! file_exists( $doc['file_path'] ) ) {
				continue;
			}
			$read = $this->read_document_text( $doc['file_path'], (string) ( $doc['mime_type'] ?? '' ) );
			$this->store_document_text( (int) $doc['id'], $read['text'], $read['method'] );
			$done++;
		}
		return $done;
	}

	/**
	 * Once: repairs document text that 2.9.13 stored with old-Mac letters read the Windows way.
	 *
	 * @return int Documents repaired.
	 */
	public function repair_stored_documents() {
		if ( get_option( 'ecomai_doc_text_repaired' ) ) {
			return 0;
		}
		$n = 0;
		foreach ( $this->get_documents() as $doc ) {
			$chunks = $this->get_document_chunks( (int) ( $doc['id'] ?? 0 ) );
			if ( ! $chunks ) {
				continue;
			}
			$whole = implode( "\n", $chunks );
			$fixed = self::repair_mac_text( $whole );
			if ( $fixed !== $whole ) {
				$this->store_document_text( (int) $doc['id'], $fixed, (string) ( $doc['read_by'] ?? 'text' ) );
				$n++;
			}
		}
		update_option( 'ecomai_doc_text_repaired', 1, false );
		return $n;
	}

	/**
	 * Words of a question worth looking for in a document: lower case, no accents, no filler.
	 *
	 * @param string $text Text.
	 * @return string[] Distinct words.
	 */
	public static function search_words( $text ) {
		$text  = remove_accents( function_exists( 'mb_strtolower' ) ? mb_strtolower( (string) $text, 'UTF-8' ) : strtolower( (string) $text ) );
		$words = preg_split( '/[^a-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY );
		$stop  = array_flip( array( 'avec', 'pour', 'dans', 'mais', 'vous', 'nous', 'votre', 'notre', 'mon', 'mes', 'son', 'ses', 'les', 'des', 'une', 'est', 'sont', 'que', 'qui', 'quoi', 'comment', 'pourquoi', 'quel', 'quelle', 'cette', 'cela', 'faire', 'fait', 'peut', 'puis', 'plus', 'tres', 'bien', 'bonjour', 'merci', 'svp', 'aussi', 'elle', 'ils', 'sur', 'pas', 'par', 'the', 'and', 'for', 'with', 'this', 'that', 'what', 'how', 'why', 'does', 'have', 'has', 'your', 'you', 'can', 'not', 'are', 'was', 'from', 'please', 'hello', 'thanks', 'need', 'want', 'would', 'like', 'veux', 'voudrais', 'besoin', 'avoir', 'etre', 'ete' ) );
		$out   = array();
		foreach ( (array) $words as $w ) {
			if ( strlen( $w ) >= 3 && ! isset( $stop[ $w ] ) ) {
				$out[ $w ] = true;
			}
		}
		return array_keys( $out );
	}

	/**
	 * The pieces of the shop's documents that best match a question.
	 *
	 * Each piece is scored on the question's words it contains, rarer words counting more and a
	 * word of the document's title counting too. No AI request is made.
	 *
	 * @param string $query   The customer's question (and what came just before it).
	 * @param array  $context Context of the message being answered.
	 * @param int    $limit   Pieces to return.
	 * @return array[] Each: title, url, text, score.
	 */
	public function find_document_excerpts( $query, $context = array(), $limit = 3 ) {
		$words = self::search_words( $query );
		if ( ! $words ) {
			return array();
		}
		$documents = $this->get_documents();
		$pieces = array();
		$seen   = array_fill_keys( $words, 0 );
		foreach ( $documents as $doc ) {
			if ( empty( $doc['id'] ) || ! $this->entry_included( $doc, $context ) ) {
				continue;
			}
			$title_words = array_flip( self::search_words( (string) ( $doc['title'] ?? '' ) ) );
			foreach ( $this->get_document_chunks( (int) $doc['id'] ) as $chunk ) {
				$flat = ' ' . implode( ' ', preg_split( '/[^a-z0-9]+/', remove_accents( function_exists( 'mb_strtolower' ) ? mb_strtolower( $chunk, 'UTF-8' ) : strtolower( $chunk ) ), -1, PREG_SPLIT_NO_EMPTY ) ) . ' ';
				$hits = array();
				foreach ( $words as $w ) {
					// The word itself or the start of a longer one ("filtre" finds "filtres").
					if ( false !== strpos( $flat, ' ' . $w ) ) {
						$hits[] = $w;
						$seen[ $w ]++;
					}
				}
				if ( $hits ) {
					$pieces[] = array( 'title' => (string) ( $doc['title'] ?? '' ), 'url' => (string) ( $doc['file_url'] ?? '' ), 'text' => $chunk, 'hits' => $hits, 'title_words' => $title_words );
				}
			}
		}
		if ( ! $pieces ) {
			return array();
		}
		$total = count( $pieces );
		foreach ( $pieces as &$piece ) {
			$score = 0.0;
			foreach ( $piece['hits'] as $w ) {
				$score += 1 + log( 1 + $total / max( 1, $seen[ $w ] ) ); // Rarer words say more.
			}
			foreach ( $words as $w ) {
				if ( isset( $piece['title_words'][ $w ] ) ) {
					$score += 1.5;
				}
			}
			$piece['score'] = $score;
			unset( $piece['hits'], $piece['title_words'] );
		}
		unset( $piece );
		usort( $pieces, function ( $a, $b ) {
			return $b['score'] <=> $a['score'];
		} );
		// One matching word out of several is usually chance: at least two, or the only one asked.
		$need = count( $words ) >= 3 ? 2 : 1;
		$out  = array();
		foreach ( $pieces as $piece ) {
			if ( count( $out ) >= $limit ) {
				break;
			}
			$matched = 0;
			// The document's title counts too: "filter of my vacuum" matches the filter passage of the vacuum's manual.
			$flat    = remove_accents( function_exists( 'mb_strtolower' ) ? mb_strtolower( $piece['title'] . ' ' . $piece['text'], 'UTF-8' ) : strtolower( $piece['title'] . ' ' . $piece['text'] ) );
			foreach ( $words as $w ) {
				if ( false !== strpos( $flat, $w ) ) {
					$matched++;
				}
			}
			if ( $matched >= $need ) {
				$out[] = $piece;
			}
		}
		return $out;
	}

	/**
	 * The matching pieces, written for the assistant's instructions.
	 *
	 * @param string $query   Question.
	 * @param array  $context Context of the message being answered.
	 * @return string '' when nothing matches.
	 */
	public function document_excerpts_for_prompt( $query, $context = array() ) {
		if ( ! apply_filters( 'ecomai_read_inside_documents', true ) ) {
			return '';
		}
		$found = $this->find_document_excerpts( $query, $context, 3 );
		if ( ! $found ) {
			return '';
		}
		$text  = "\n\n## Passages from the shop's documents that match this question\n";
		$text .= "These are extracts of documents the shop uploaded (manuals, guides, conditions). Answer from them when they cover the question, in your own words and briefly, and name the document. If they do not answer it, say you do not have that information; do not guess. You may give the document's link when the customer wants to read more.\n";
		foreach ( $found as $piece ) {
			$text .= "\n### From \"" . $piece['title'] . '"' . ( '' !== $piece['url'] ? ' (' . $piece['url'] . ')' : '' ) . "\n" . $piece['text'] . "\n";
		}
		return $text;
	}

	/**
	 * Returns all stored documents.
	 *
	 * @return array
	 */
	public function get_documents() {
		$data = get_option( self::DOCUMENTS_OPTION, array() );
		return is_array( $data ) ? $data : array();
	}

	/**
	 * Returns a single document by ID.
	 *
	 * @param int $id Document ID.
	 * @return array|null
	 */
	public function get_document( $id ) {
		foreach ( $this->get_documents() as $doc ) {
			if ( isset( $doc['id'] ) && $doc['id'] === $id ) {
				return $doc;
			}
		}
		return null;
	}

	/**
	 * Saves a new knowledge document (uploaded file).
	 *
	 * @param array $data {
	 *     @type string $title     Display title.
	 *     @type string $file_url  Public URL to the file.
	 *     @type string $file_path Server path to the file.
	 *     @type string $mime_type MIME type.
	 *     @type int    $size      File size in bytes.
	 *     @type string $summary   Brief text summary of the file contents.
	 * }
	 * @return int|WP_Error Document ID or error.
	 */
	public function save_document( $data ) {
		$docs = $this->get_documents();

		$new_id = 1;
		if ( ! empty( $docs ) ) {
			$ids    = array_column( $docs, 'id' );
			$new_id = max( $ids ) + 1;
		}

		$docs[] = self::entry_to_store( array(
			'id'         => $new_id,
			'title'      => sanitize_text_field( $data['title'] ?? '' ),
			'file_url'   => esc_url_raw( $data['file_url'] ?? '' ),
			'file_path'  => $data['file_path'] ?? '',
			'mime_type'  => sanitize_text_field( $data['mime_type'] ?? '' ),
			'size'       => absint( $data['size'] ?? 0 ),
			'summary'    => sanitize_textarea_field( $data['summary'] ?? '' ),
			'created_at' => current_time( 'mysql', true ),
		), 'document', null );

		update_option( self::DOCUMENTS_OPTION, $docs );
		return $new_id;
	}

	/**
	 * Deletes a stored document by ID and removes the file from disk.
	 *
	 * @param int $id Document ID.
	 * @return bool|WP_Error
	 */
	public function delete_document( $id ) {
		$id   = absint( $id );
		$docs = $this->get_documents();
		$original = count( $docs );

		$file_path = '';
		foreach ( $docs as $doc ) {
			if ( isset( $doc['id'] ) && $doc['id'] === $id ) {
				$file_path = $doc['file_path'] ?? '';
				break;
			}
		}

		$docs = array_values( array_filter( $docs, fn( $d ) => $d['id'] !== $id ) );

		if ( count( $docs ) === $original ) {
			return new WP_Error( 'not_found', __( 'Document not found.', 'neoadaptive-ai-support' ) );
		}

		// Remove the physical file.
		if ( $file_path && file_exists( $file_path ) ) {
			wp_delete_file( $file_path );
		}

		delete_option( self::DOC_TEXT_PREFIX . $id );
		update_option( self::DOCUMENTS_OPTION, $docs );
		return true;
	}

	/**
	 * Parses a document file (PDF, DOCX, TXT) and returns plain text.
	 *
	 * @param string $file_path Absolute path to the file.
	 * @param string $mime_type MIME type of the file.
	 * @return string|WP_Error
	 */
	public function parse_document( $file_path, $mime_type ) {
		if ( ! file_exists( $file_path ) ) {
			return new WP_Error( 'file_not_found', __( 'File not found.', 'neoadaptive-ai-support' ) );
		}

		switch ( $mime_type ) {
			case 'text/plain':
			case 'text/csv':
				return $this->parse_txt( $file_path );

			case 'application/pdf':
				return $this->parse_pdf( $file_path );

			case 'application/vnd.openxmlformats-officedocument.wordprocessingml.document':
				return $this->parse_docx( $file_path );

			case 'text/html':
				return wp_strip_all_tags( file_get_contents( $file_path ) );

			default:
				return new WP_Error( 'unsupported_type', sprintf(
					/* translators: %s: MIME type */
					__( 'Unsupported file type: %s', 'neoadaptive-ai-support' ),
					$mime_type
				) );
		}
	}

	// -------------------------------------------------------------------------
	// Private parsers
	// -------------------------------------------------------------------------

	/**
	 * Parses a plain-text file.
	 *
	 * @param string $path File path.
	 * @return string
	 */
	private function parse_txt( $path ) {
		$content = file_get_contents( $path );
		return false !== $content ? sanitize_textarea_field( $content ) : '';
	}

	/**
	 * Parses a PDF file using basic text extraction.
	 * Requires no external libraries — parses raw PDF stream objects.
	 *
	 * Public: a pure utility (file path in, text out).
	 *
	 * @param string $path File path.
	 * @return string|WP_Error
	 */
	public function parse_pdf( $path ) {
		$data = file_get_contents( $path );
		if ( false === $data ) {
			return new WP_Error( 'read_error', __( 'Could not read PDF file.', 'neoadaptive-ai-support' ) );
		}

		$text = '';

		// Extract text from stream objects.
		if ( preg_match_all( '/stream\r?\n(.*?)\r?\nendstream/s', $data, $matches ) ) {
			foreach ( $matches[1] as $stream ) {
				// Attempt decompression with multiple methods.
				// Most PDFs use FlateDecode (raw deflate), some use zlib.
				$decompressed = function_exists( 'gzuncompress' ) ? @gzuncompress( $stream, self::MAX_INFLATED_BYTES ) : false;
				if ( $decompressed === false ) {
					$decompressed = ! function_exists( 'gzinflate' ) ? false : @gzinflate( $stream, self::MAX_INFLATED_BYTES );
				}
				if ( $decompressed === false ) {
					// Try skipping a 2-byte zlib header.
					$decompressed = ! function_exists( 'gzinflate' ) ? false : @gzinflate( substr( $stream, 2 ), self::MAX_INFLATED_BYTES );
				}
				if ( $decompressed !== false ) {
					$stream = $decompressed;
				}

				// Extract BT (Begin Text) ... ET (End Text) blocks.
				if ( preg_match_all( '/BT(.*?)ET/s', $stream, $bt_matches ) ) {
					foreach ( $bt_matches[1] as $bt ) {
						// Extract text from Tj and TJ operators.
						preg_match_all( '/\(([^)]*)\)\s*Tj/', $bt, $tj_matches );
						foreach ( $tj_matches[1] as $t ) {
							$text .= $this->pdf_decode_string( $t ) . ' ';
						}
						preg_match_all( '/\[([^\]]*)\]\s*TJ/', $bt, $tj_arr_matches );
						foreach ( $tj_arr_matches[1] as $ta ) {
							preg_match_all( '/\(([^)]*)\)/', $ta, $parts );
							foreach ( $parts[1] as $t ) {
								$text .= $this->pdf_decode_string( $t );
							}
							$text .= ' ';
						}
					}
				}
			}
		}

		$text = preg_replace( '/\s+/', ' ', $text );
		$text = trim( $text );

		if ( empty( $text ) ) {
			// Return empty string instead of WP_Error — caller decides whether to fail.
			return '';
		}

		return $text;
	}

	/**
	 * Decodes a PDF string (handles basic escape sequences).
	 *
	 * @param string $str PDF string.
	 * @return string
	 */
	private function pdf_decode_string( $str ) {
		$str = str_replace( '\\n', "\n", $str );
		$str = str_replace( '\\r', "\r", $str );
		$str = str_replace( '\\t', "\t", $str );
		$str = str_replace( '\\(', '(', $str );
		$str = str_replace( '\\)', ')', $str );
		$str = str_replace( '\\\\', '\\', $str );
		return $str;
	}

	/**
	 * Parses a DOCX file (ZIP containing XML).
	 *
	 * @param string $path File path.
	 * @return string|WP_Error
	 */
	private function parse_docx( $path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'no_zip', __( 'ZipArchive extension is required to parse DOCX files.', 'neoadaptive-ai-support' ) );
		}

		$zip = new ZipArchive();
		$result = $zip->open( $path );

		if ( $result !== true ) {
			return new WP_Error( 'zip_error', __( 'Could not open DOCX file.', 'neoadaptive-ai-support' ) );
		}

		$xml_index = $zip->locateName( 'word/document.xml' );
		if ( $xml_index === false ) {
			$zip->close();
			return new WP_Error( 'invalid_docx', __( 'Invalid DOCX file structure.', 'neoadaptive-ai-support' ) );
		}

		$xml_data = self::zip_entry( $zip, $xml_index );
		$zip->close();

		if ( $xml_data === false ) {
			return new WP_Error( 'read_error', __( 'Could not read DOCX content.', 'neoadaptive-ai-support' ) );
		}

		// Remove XML namespaces for simpler parsing.
		$xml_data = preg_replace( '/<w:br[^>]*\/>/', "\n", $xml_data );
		$xml_data = preg_replace( '/<\/w:p>/', "\n", $xml_data );
		$text     = wp_strip_all_tags( $xml_data );
		$text     = preg_replace( '/\s+/', ' ', $text );
		$text     = preg_replace( '/\n +/', "\n", $text );
		$text     = trim( $text );

		return $text;
	}

	// -------------------------------------------------------------------------
	// Health & Gap Analysis
	// -------------------------------------------------------------------------

	/**
	 * Other knowledge sources, added through the `ecomai_kb_sources` filter and keyed by a short
	 * name. Each one is an array with:
	 *   - label  (string) name shown in lists;
	 *   - chip   (string) short name;
	 *   - icon   (string) one emoji;
	 *   - items  (array)  its entries, each with at least `title`, and `content` when it has it;
	 *   - tbody  (string) id of the element that lists its entries on the Knowledge Base
	 *                     screen, or ''.
	 *
	 * @return array
	 */
	public function get_extra_sources() {
		$sources = apply_filters( 'ecomai_kb_sources', array() );
		$clean   = array();
		foreach ( (array) $sources as $key => $source ) {
			$key = sanitize_key( $key );
			if ( '' === $key || ! is_array( $source ) || in_array( $key, array( 'base', 'snippets', 'documents', 'pages' ), true ) ) {
				continue;
			}
			$clean[ $key ] = array(
				'label' => isset( $source['label'] ) ? (string) $source['label'] : $key,
				'chip'  => isset( $source['chip'] ) ? (string) $source['chip'] : ( isset( $source['label'] ) ? (string) $source['label'] : $key ),
				'icon'  => isset( $source['icon'] ) ? (string) $source['icon'] : '',
				'items' => isset( $source['items'] ) && is_array( $source['items'] ) ? array_values( $source['items'] ) : array(),
				'tbody' => isset( $source['tbody'] ) ? (string) $source['tbody'] : '',
			);
		}
		return $clean;
	}

	/**
	 * Number of entries of each knowledge source: base (0 or 1), snippets,
	 * documents, site pages the AI sees, then the sources of get_extra_sources().
	 *
	 * @return array<string,int>
	 */
	public function get_source_counts() {
		$base = (string) get_option( self::BASE_OPTION, '' );

		// Only the site pages that reach the AI prompt (not excluded).
		$site_pages_count = 0;
		foreach ( $this->get_site_pages() as $page ) {
			if ( empty( $page['excluded'] ) ) {
				$site_pages_count++;
			}
		}

		$counts = array(
			'base'      => '' !== trim( $base ) ? 1 : 0,
			'snippets'  => count( $this->get_snippets() ),
			'documents' => count( $this->get_documents() ),
			'pages'     => $site_pages_count,
		);
		foreach ( $this->get_extra_sources() as $key => $source ) {
			$counts[ $key ] = count( $source['items'] );
		}
		return $counts;
	}

	/**
	 * Returns a health summary of the knowledge base.
	 *
	 * Counts sources by type, measures total compiled size and computes a
	 * 0-100 coverage score.
	 *
	 * @return array {
	 *   counts: { base, snippets, documents, pages, ... },
	 *   total_sources: int,
	 *   total_chars: int,
	 *   coverage_score: int (0-100),
	 * }
	 */
	public function get_health_summary() {
		$counts = $this->get_source_counts();

		// Coverage score (max 100): base knowledge 20, snippets up to 25
		// (2.5 each), documents up to 20 (3 each), site pages up to 35 (7 each).
		$score  = 0;
		$score += $counts['base'] > 0 ? 20 : 0;
		$score += min( 25, $counts['snippets'] * 2.5 );
		$score += min( 20, $counts['documents'] * 3 );
		$score += min( 35, $counts['pages'] * 7 );
		$score  = min( 100, (int) round( $score ) );

		$summary = array(
			'counts'         => $counts,
			'total_sources'  => array_sum( $counts ),
			'total_chars'    => strlen( $this->get_compiled_knowledge() ),
			'coverage_score' => $score,
		);

		/**
		 * Filters the health summary of the knowledge base, as shown on the KB Health card.
		 *
		 * @param array $summary Summary (see above).
		 */
		$summary = (array) apply_filters( 'ecomai_kb_health_summary', $summary );
		$summary['coverage_score'] = max( 0, min( 100, (int) ( $summary['coverage_score'] ?? 0 ) ) );
		return $summary;
	}

	/**
	 * Detects knowledge gaps from conversation data.
	 *
	 * Identifies user questions that the AI struggled to answer:
	 * - Messages from escalated conversations (AI couldn't resolve)
	 * - Questions in low-rated (1-2 star) conversations
	 * - Patterns of similar questions that keep appearing
	 *
	 * @param int $limit Max number of gap examples to return (default 10).
	 * @return array Each gap: { question, count, example_session_ids, signals, suggested_title }
	 */
	public function detect_knowledge_gaps( $limit = 10 ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_conversations' );

		// Pull the last 60 days of conversations that signal confusion: escalated OR low-rated.
		$cutoff = ECOMAI_Conversation::site_time_ago( 60 * DAY_IN_SECONDS );
		$rows   = $wpdb->get_results( $wpdb->prepare(
			"SELECT session_id, messages, escalated, satisfaction_rating, started_at
			 FROM {$table}
			 WHERE started_at >= %s
			   AND ( escalated = 1 OR ( satisfaction_rating BETWEEN 1 AND 2 ) )
			 ORDER BY started_at DESC
			 LIMIT 300",
			$cutoff
		) );

		$rows = is_array( $rows ) ? $rows : array();

		// Extract user questions from each flagged conversation.
		$question_buckets = array(); // hash => [ question, count, sessions, signals ]
		foreach ( $rows as $row ) {
			$messages = json_decode( $row->messages, true );
			if ( ! is_array( $messages ) ) {
				continue;
			}

			// Take the first 3 user messages — that's usually where the real question lives.
			$user_msgs = array();
			foreach ( $messages as $msg ) {
				if ( isset( $msg['role'] ) && $msg['role'] === 'user' ) {
					$user_msgs[] = $msg['content'] ?? '';
					if ( count( $user_msgs ) >= 3 ) {
						break;
					}
				}
			}

			foreach ( $user_msgs as $question ) {
				$question = trim( (string) $question );
				if ( strlen( $question ) < 10 || strlen( $question ) > 250 ) {
					continue;
				}

				// Skip pure greetings / acknowledgements.
				$lc = mb_strtolower( $question );
				if ( preg_match( '/^(hi|hello|hey|bonjour|salut|merci|thanks|thank you|yes|no|oui|non|ok|okay)[\s\.!,\?]*$/iu', $lc ) ) {
					continue;
				}

				// Normalize for dedup: lowercase + collapse whitespace.
				$normalized = preg_replace( '/\s+/u', ' ', $lc );
				$hash       = md5( mb_substr( $normalized, 0, 120 ) );

				if ( ! isset( $question_buckets[ $hash ] ) ) {
					$question_buckets[ $hash ] = array(
						'question'            => $question,
						'count'               => 0,
						'example_session_ids' => array(),
						'signals'             => array( 'escalated' => 0, 'low_rated' => 0, 'no_answer' => 0 ),
					);
				}

				$question_buckets[ $hash ]['count']++;
				if ( count( $question_buckets[ $hash ]['example_session_ids'] ) < 3 ) {
					$question_buckets[ $hash ]['example_session_ids'][] = $row->session_id;
				}
				if ( (int) $row->escalated === 1 ) {
					$question_buckets[ $hash ]['signals']['escalated']++;
				}
				if ( (int) $row->satisfaction_rating >= 1 && (int) $row->satisfaction_rating <= 2 ) {
					$question_buckets[ $hash ]['signals']['low_rated']++;
				}
			}
		}

		// Third signal: the assistant itself said it did not know, in a conversation that was
		// neither handed over nor rated low. The question is the customer message just before.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- plugin table.
		$plain = $wpdb->get_results( $wpdb->prepare(
			"SELECT session_id, messages
			 FROM {$table}
			 WHERE started_at >= %s
			   AND escalated = 0
			   AND ( satisfaction_rating = 0 OR satisfaction_rating > 2 )
			 ORDER BY started_at DESC
			 LIMIT 300",
			$cutoff
		) );
		foreach ( is_array( $plain ) ? $plain : array() as $row ) {
			$messages = json_decode( $row->messages, true );
			if ( ! is_array( $messages ) ) {
				continue;
			}
			$previous = '';
			foreach ( $messages as $msg ) {
				$role = isset( $msg['role'] ) ? $msg['role'] : '';
				$text = isset( $msg['content'] ) && is_string( $msg['content'] ) ? $msg['content'] : '';
				if ( 'user' === $role ) {
					$previous = trim( $text );
					continue;
				}
				if ( 'assistant' !== $role || '' === $previous || ! self::reply_admits_no_answer( $text ) ) {
					continue;
				}
				$question = $previous;
				$previous = '';
				if ( strlen( $question ) < 10 || strlen( $question ) > 250 ) {
					continue;
				}
				$normalized = preg_replace( '/\s+/u', ' ', mb_strtolower( $question ) );
				$hash       = md5( mb_substr( $normalized, 0, 120 ) );
				if ( ! isset( $question_buckets[ $hash ] ) ) {
					$question_buckets[ $hash ] = array(
						'question'            => $question,
						'count'               => 0,
						'example_session_ids' => array(),
						'signals'             => array( 'escalated' => 0, 'low_rated' => 0, 'no_answer' => 0 ),
					);
				}
				$question_buckets[ $hash ]['count']++;
				$question_buckets[ $hash ]['signals']['no_answer']++;
				if ( count( $question_buckets[ $hash ]['example_session_ids'] ) < 3 ) {
					$question_buckets[ $hash ]['example_session_ids'][] = $row->session_id;
				}
			}
		}

		// v2.8.35 — Filter out admin-dismissed gaps. Stored as an array
		// of md5 hashes (same hashing as the bucket key above) in the
		// `ecomai_kb_dismissed_gaps` option. Admin clicks ✕ on a gap row →
		// AJAX `ecomai_kb_dismiss_gap` adds the hash to the option →
		// detect_knowledge_gaps() filters it out on the next call. Once
		// dismissed, a gap stays dismissed even if it keeps recurring in
		// new conversations — admin's mental model is "I don't need to
		// address this one right now". To un-dismiss admins can clear
		// the option directly via WP-CLI / DB; future polish could add
		// a "Show N dismissed" link.
		$dismissed_hashes = $this->get_dismissed_gap_hashes();
		if ( ! empty( $dismissed_hashes ) ) {
			$dismissed_set = array_flip( $dismissed_hashes );
			$question_buckets = array_filter( $question_buckets, function( $v, $hash ) use ( $dismissed_set ) {
				return ! isset( $dismissed_set[ $hash ] );
			}, ARRAY_FILTER_USE_BOTH );
		}

		// Rank by (count * 2) + escalated_signals + low_rated_signals.
		uasort( $question_buckets, function( $a, $b ) {
			$score_a = ( $a['count'] * 2 ) + $a['signals']['escalated'] + $a['signals']['low_rated'] + $a['signals']['no_answer'];
			$score_b = ( $b['count'] * 2 ) + $b['signals']['escalated'] + $b['signals']['low_rated'] + $b['signals']['no_answer'];
			return $score_b <=> $score_a;
		} );

		// v2.8.35 — Carry the bucket hash onto each gap so the admin UI
		// has a stable signature to send back to the dismiss endpoint
		// without re-computing it client-side. Walking $question_buckets
		// preserves the keys (the hashes); array_slice with preserve_keys
		// + array_values rebuild loses the keys, so we explicitly stamp.
		$ranked = array_slice( $question_buckets, 0, $limit, true );
		$gaps   = array();
		foreach ( $ranked as $hash => $bucket ) {
			$bucket['hash']            = $hash;
			$bucket['suggested_title'] = $this->suggest_snippet_title( $bucket['question'] );
			$gaps[] = $bucket;
		}

		return $gaps;
	}

	/**
	 * True when an assistant reply says it does not have the answer (English and French).
	 *
	 * @param string $text Reply.
	 * @return bool
	 */
	public static function reply_admits_no_answer( $text ) {
		$text = (string) $text;
		if ( '' === $text ) {
			return false;
		}
		$patterns = array(
			"/\\bi (do not|don['’]?t) have (that|this|any|the|enough|specific|access to)\\b[^.?!]{0,40}(information|info|details|data)/iu",
			"/\\bi (do not|don['’]?t) know\\b/iu",
			"/\\bi(['’]m| am) not sure\\b/iu",
			"/\\bi (could not|couldn['’]?t|cannot|can['’]?t) find\\b/iu",
			"/\\bi(['’]m| am) unable to (find|answer|confirm)\\b/iu",
			"/\\bje n['’]ai pas (cette|ces|d['’]|l['’]|les|assez d['’]|accès)[^.?!]{0,40}(information|info|détail|precision|précision|donnée)/iu",
			"/\\bje ne (dispose|connais|sais) pas\\b/iu",
			"/\\bje n['’]ai pas trouvé\\b/iu",
			"/\\bje ne (peux|suis) pas (en mesure de )?(répondre|vous renseigner|confirmer)/iu",
		);
		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $text ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Number of open knowledge gaps, for the Dashboard (computed at most once an hour).
	 *
	 * @return int
	 */
	public function count_knowledge_gaps() {
		$count = get_transient( 'ecomai_kb_gaps_count' );
		if ( false === $count ) {
			$count = count( $this->detect_knowledge_gaps( 10 ) );
			set_transient( 'ecomai_kb_gaps_count', $count, HOUR_IN_SECONDS );
		}
		return (int) $count;
	}

	/**
	 * Returns the array of admin-dismissed gap hashes (md5 strings).
	 *
	 * @since 2.8.35
	 * @return array
	 */
	public function get_dismissed_gap_hashes() {
		$raw = get_option( 'ecomai_kb_dismissed_gaps', array() );
		return is_array( $raw ) ? $raw : array();
	}

	/**
	 * Adds a gap hash to the dismissed list. Idempotent — adding the
	 * same hash twice has no effect. Returns true if the option was
	 * actually updated, false if the hash was already present.
	 *
	 * @since 2.8.35
	 * @param string $hash 32-char md5 hash matching the bucket key in
	 *                     detect_knowledge_gaps().
	 * @return bool
	 */
	public function dismiss_gap( $hash ) {
		$hash = trim( (string) $hash );
		if ( strlen( $hash ) !== 32 || ! ctype_xdigit( $hash ) ) {
			return false;
		}
		$dismissed = $this->get_dismissed_gap_hashes();
		if ( in_array( $hash, $dismissed, true ) ) {
			return false;
		}
		$dismissed[] = $hash;
		// Cap at 500 to defend against runaway growth on a noisy site —
		// older entries fall off the front. This is a soft cap; the
		// option is still under WP's 1MB serialization limit at way
		// higher counts.
		if ( count( $dismissed ) > 500 ) {
			$dismissed = array_slice( $dismissed, -500 );
		}
		update_option( 'ecomai_kb_dismissed_gaps', $dismissed, false );
		return true;
	}

	/**
	 * Generates a short title from a question string by taking the first
	 * few meaningful words. Used as a draft snippet title.
	 *
	 * @param string $question
	 * @return string
	 */
	protected function suggest_snippet_title( $question ) {
		$clean = preg_replace( '/[^\p{L}\p{N}\s\-]/u', ' ', $question );
		$clean = preg_replace( '/\s+/u', ' ', trim( $clean ) );
		$words = explode( ' ', $clean );
		$words = array_slice( $words, 0, 8 );
		$title = implode( ' ', $words );
		$title = ucfirst( mb_strtolower( $title ) );
		return $title !== '' ? $title : __( 'Untitled topic', 'neoadaptive-ai-support' );
	}
}
