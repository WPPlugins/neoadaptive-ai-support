<?php
/**
 * Knowledge Base Template Registry.
 *
 * Loads the starter-snippet definitions from `includes/templates/kb-*.php`
 * and provides admin-side install / restore operations that surface as
 * the "📦 Install starter snippets" + "🗑 Restore default snippets"
 * buttons on the Snippets card header.
 *
 * Architecture:
 *
 *   - Single bundle file `kb-starter-snippets.php` returns an array of
 *     all 10 snippet definitions: KB snippets are atomic content
 *     units and 10 nearly-identical small files would be busywork.
 *
 *   - Each starter snippet ships with `__REPLACE_ME_*__` markers in
 *     fields the admin MUST customize before the snippet is useful.
 *     The runtime guard in `ECOMAI_Knowledge_Base::get_compiled_knowledge()`
 *     filters out snippets containing markers so the AI never sees
 *     placeholder text. The admin UI surfaces a warning badge on
 *     placeholder-bearing rows so admins know they need to customize.
 *     The admin
 *     can install the snippets, see them in the table, but they don't
 *     reach the AI prompt until cleaned.
 *
 *   - Snippet entries gain a `template_id` field on the JSON array
 *     stored in `ecomai_knowledge_snippets` option. Used for:
 *       (a) Smart-reinstall detection — admin who deleted all template
 *           snippets can re-install via "Install starter snippets" and
 *           get them back. Detection: scan the existing snippets array, build a set of
 *           current template_ids, only install templates whose id isn't
 *           in the set.
 *       (b) Restore semantic — `restore_defaults()` removes only
 *           snippets with non-empty `template_id` (preserving admin-
 *           authored custom snippets) before reinstalling fresh:
 *           snippets and admin custom content live side-by-side in
 *           the same option.
 *
 *   - Templates land at `weight=5` unless they declare another weight.
 *
 * @package ECOMAI
 * @since   2.8.26
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ECOMAI_KB_Templates {

	/**
	 * In-memory cache of loaded templates. null = not yet loaded;
	 * array = loaded once for the lifetime of the request.
	 *
	 * @var array|null
	 */
	private static $cache = null;

	/**
	 * Option key tracking which template IDs have been installed.
	 * Maintained for backward-compat / installation-history queries
	 * but NOT used for skip-detection (skip-detection reads actual snippet rows so admin who deleted
	 * everything can re-install).
	 */
	const INSTALLED_OPTION = 'ecomai_kb_templates_installed';

	/**
	 * Regex pattern matching the `__REPLACE_ME__` family of placeholder
	 * markers used in starter snippet content. Matches both:
	 *   - `__REPLACE_ME__`              (bare, generic)
	 *   - `__REPLACE_ME_DAYS__`         (named, single token)
	 *   - `__REPLACE_ME_RETURN_DAYS__`  (named, multiple tokens)
	 *
	 * Single source of truth — used by the runtime filter in
	 * `ECOMAI_Knowledge_Base::get_compiled_knowledge()` AND by the admin-
	 * side warning badge logic in `admin/views/knowledge-base.php`.
	 */
	const PLACEHOLDER_REGEX = '/__REPLACE_ME(_[A-Z0-9_]+)?__/';

	/**
	 * Returns the absolute path to the templates directory. KB templates
	 * use the `kb-*.php` naming prefix so glob() picks up only those.
	 *
	 * @return string
	 */
	public static function templates_dir() {
		return ECOMAI_PLUGIN_DIR . 'includes/templates/';
	}

	/**
	 * Returns all available starter snippet templates, indexed by id.
	 *
	 * Each template-definition array carries:
	 *   - id (string)          — unique slug, e.g. 'shipping_delivery'
	 *   - title (string)       — admin-facing snippet title
	 *   - content (string)     — snippet body with __REPLACE_ME_*__ markers
	 *   - weight (int)         — priority weight 1-10 (default 5)
	 *   - description (string) — optional admin-facing description shown in install confirm
	 *
	 * @return array
	 */
	public static function all() {
		if ( null !== self::$cache ) {
			return self::$cache;
		}

		$dir = self::templates_dir();
		$out = array();

		if ( ! is_dir( $dir ) ) {
			self::$cache = $out;
			return $out;
		}

		// Glob the kb-*.php files. The naming convention keeps the scan
		// filtered to KB templates only. Each file may
		// return either a single template (assoc array with 'id' key)
		// or an array of templates (numeric array of assoc arrays).
		$files = glob( $dir . 'kb-*.php' );
		if ( ! is_array( $files ) ) {
			self::$cache = $out;
			return $out;
		}

		foreach ( $files as $file ) {
			$loaded = self::load_one( $file );
			if ( ! is_array( $loaded ) ) {
				continue;
			}
			foreach ( $loaded as $template ) {
				if ( is_array( $template ) && ! empty( $template['id'] ) ) {
					$out[ $template['id'] ] = $template;
				}
			}
		}

		self::$cache = $out;
		return $out;
	}

	/**
	 * Loads a single template file with defensive error handling.
	 * Returns an array of template-definition arrays (one or more per
	 * file), or null on failure. Wrapped in try/catch (\Throwable): a typo
	 * or PHP fatal in a template file shouldn't crash the registry.
	 *
	 * @param string $file Absolute path to the template file.
	 * @return array|null
	 */
	private static function load_one( $file ) {
		try {
			$data = include $file;

			if ( ! is_array( $data ) ) {
				ecomai_log( sprintf( '[ECOMAI KB Templates] Skipping %s — file did not return an array.', basename( $file ) ) );
				return null;
			}

			// File can return EITHER a single template (assoc array with
			// a top-level 'id' key) OR an array of templates (numeric-
			// indexed array of assoc arrays). Normalize both shapes to
			// a numeric-indexed array of templates.
			if ( isset( $data['id'] ) ) {
				$templates = array( $data );
			} else {
				$templates = $data;
			}

			$out = array();
			foreach ( $templates as $template ) {
				if ( ! is_array( $template ) || empty( $template['id'] ) || empty( $template['title'] ) ) {
					ecomai_log( sprintf( '[ECOMAI KB Templates] Skipping a template in %s — missing required keys (id, title).', basename( $file ) ) );
					continue;
				}

				// Apply structural defaults so each template file can
				// stay focused on the content. id + title + content are
				// always required; everything else has a sensible default.
				$defaults = array(
					'description' => '',
					'weight'      => 5,
					'content'     => '',
				);
				$out[] = array_merge( $defaults, $template );
			}

			return $out;
		} catch ( \Throwable $e ) {
			ecomai_log( sprintf(
				'[ECOMAI KB Templates] Failed to load %s: %s in %s:%d',
				basename( $file ),
				$e->getMessage(),
				$e->getFile(),
				$e->getLine()
			) );
			return null;
		}
	}

	/**
	 * Reads the existing snippets array from the option and builds the
	 * set of template_ids currently present (filter for non-empty
	 * template_id field). The skip-detection in install_missing() uses
	 * this — admin who deleted every template snippet can re-install
	 * via "Install starter snippets" because the set is empty.
	 *
	 * @return array Set of template_ids as keys, all values true.
	 */
	private static function existing_template_ids() {
		if ( ! isset( ECOMAI()->knowledge ) || ! is_object( ECOMAI()->knowledge ) ) {
			return array();
		}
		$snippets = ECOMAI()->knowledge->get_snippets();
		$out      = array();
		if ( ! is_array( $snippets ) ) {
			return $out;
		}
		foreach ( $snippets as $snippet ) {
			if ( ! is_array( $snippet ) ) {
				continue;
			}
			$tid = isset( $snippet['template_id'] ) ? trim( (string) $snippet['template_id'] ) : '';
			if ( '' !== $tid ) {
				$out[ $tid ] = true;
			}
		}
		return $out;
	}

	/**
	 * Returns the set of template IDs that have been installed at any
	 * point in the past, per the persistent option flag. NOT used for
	 * skip-detection (which uses live snippet data via
	 * existing_template_ids()) — exposed for any future code path that
	 * wants installation-history visibility (e.g. an admin diagnostic).
	 *
	 * @return array
	 */
	public static function installed_ids() {
		$installed = get_option( self::INSTALLED_OPTION, array() );
		return is_array( $installed ) ? $installed : array();
	}

	/**
	 * Marks a template ID as installed. Defensive bookkeeping only —
	 * skip-detection uses existing_template_ids() (live snippet scan)
	 * so this option flag is not authoritative.
	 */
	private static function mark_installed( $template_id ) {
		$installed                  = self::installed_ids();
		$installed[ $template_id ] = true;
		update_option( self::INSTALLED_OPTION, $installed );
	}

	/**
	 * Installs every template that doesn't already exist as a snippet
	 * with the matching template_id. Returns counts and per-template
	 * detail so the admin UI can show "10 installed; 0 skipped" on a
	 * fresh install or "0 installed; 10 already installed" on a re-run.
	 *
	 * Templates land with their declared weight. The admin
	 * customizes per-snippet after install via the existing edit
	 * workflow. Per-snippet `__REPLACE_ME_*__` markers are NOT replaced
	 * at install time — they're placeholders the admin must fill in
	 * before the snippet contributes to the AI prompt (the runtime
	 * filter in `get_compiled_knowledge()` skips marker-bearing rows).
	 *
	 * @return array {
	 *     @type int   $installed Count of templates inserted.
	 *     @type int   $skipped   Count of templates already present (matched by template_id).
	 *     @type int   $failed    Count of templates whose save errored.
	 *     @type array $details   Per-template result keyed by template_id.
	 * }
	 */
	public static function install_missing() {
		// Written in the shop's language, whoever clicks the button (see ECOMAI_Core::in_site_language()).
		self::$cache = null;
		try {
			return ECOMAI_Core::in_site_language( array( __CLASS__, 'install_missing_now' ) );
		} finally {
			self::$cache = null;
		}
	}

	/**
	 * install_missing(), in the language currently loaded.
	 *
	 * @internal
	 * @return array See install_missing().
	 */
	public static function install_missing_now() {
		$result = array(
			'installed' => 0,
			'skipped'   => 0,
			'failed'    => 0,
			'details'   => array(),
		);

		if ( ! isset( ECOMAI()->knowledge ) || ! is_object( ECOMAI()->knowledge ) ) {
			return $result;
		}

		$templates = self::all();
		if ( empty( $templates ) ) {
			return $result;
		}

		$existing = self::existing_template_ids();

		foreach ( $templates as $template_id => $template ) {
			if ( isset( $existing[ $template_id ] ) ) {
				$result['skipped']++;
				$result['details'][ $template_id ] = array(
					'title'  => $template['title'],
					'status' => 'skipped',
					'reason' => 'already_installed',
				);
				continue;
			}

			$insert_result = ECOMAI()->knowledge->save_snippet(
				$template['title'],
				$template['content'],
				(int) $template['weight'],
				0, // new snippet, no existing ID
				(string) $template_id // v2.8.26 — stamp template_id for tracking
			);

			if ( is_wp_error( $insert_result ) ) {
				$result['failed']++;
				$result['details'][ $template_id ] = array(
					'title'  => $template['title'],
					'status' => 'failed',
					'reason' => $insert_result->get_error_message(),
				);
				ecomai_log( sprintf(
					'[ECOMAI KB Templates] Failed to install template "%s" (id=%s): %s',
					$template['title'],
					$template_id,
					$insert_result->get_error_message()
				) );
				continue;
			}

			self::mark_installed( $template_id );
			$result['installed']++;
			$result['details'][ $template_id ] = array(
				'title'      => $template['title'],
				'status'     => 'installed',
				'snippet_id' => (int) $insert_result,
			);

			ecomai_log( sprintf(
				'[ECOMAI KB Templates] Installed template "%s" (id=%s) as snippet #%d',
				$template['title'],
				$template_id,
				$insert_result
			) );
		}

		return $result;
	}

	/**
	 * Destructive: removes every snippet whose `template_id` is non-
	 * empty (i.e. originated from a starter template), clears the
	 * installed-templates option flag, and reinstalls every template
	 * from scratch. Admin-authored custom snippets (template_id empty
	 * or absent) are NOT touched.
	 *
	 * Use cases: admin customized a snippet and wants to start over;
	 * admin deleted some templates and wants the originals back; a
	 * future "Refresh templates to latest" feature could call this
	 * after a plugin update where the shipped snippet content has
	 * changed.
	 *
	 * @return array Same shape as install_missing() but with all
	 *               templates installed (no skipped).
	 */
	public static function restore_defaults() {
		if ( ! isset( ECOMAI()->knowledge ) || ! is_object( ECOMAI()->knowledge ) ) {
			return array(
				'installed' => 0,
				'skipped'   => 0,
				'failed'    => 0,
				'details'   => array(),
			);
		}

		// Walk the snippets array and remove every template-installed
		// entry. Admin custom snippets (no template_id) are preserved.
		$snippets       = ECOMAI()->knowledge->get_snippets();
		$kept           = array();
		$removed_count  = 0;
		if ( is_array( $snippets ) ) {
			foreach ( $snippets as $snippet ) {
				if ( ! is_array( $snippet ) ) {
					continue;
				}
				$tid = isset( $snippet['template_id'] ) ? trim( (string) $snippet['template_id'] ) : '';
				if ( '' === $tid ) {
					$kept[] = $snippet;
				} else {
					$removed_count++;
				}
			}
		}
		// Use the same option key the KB class writes to. We can't go
		// through save_snippet() here because that creates a new id and
		// touches updated_at; we want a wholesale array swap.
		update_option( ECOMAI_Knowledge_Base::SNIPPETS_OPTION, $kept );

		// Clear the installed-templates tracking option so install_missing
		// will re-install everything from scratch.
		delete_option( self::INSTALLED_OPTION );

		ecomai_log( sprintf(
			'[ECOMAI KB Templates] Restore defaults: removed %d template-installed snippets, kept %d admin-custom snippets, reinstalling templates fresh.',
			$removed_count,
			count( $kept )
		) );

		return self::install_missing();
	}

	/**
	 * Returns true when the given snippet content contains any
	 * `__REPLACE_ME_*__` placeholder marker. Used by:
	 *   - ECOMAI_Knowledge_Base::get_compiled_knowledge() runtime filter
	 *     (skip marker-bearing snippets so the AI never sees them).
	 *   - admin/views/knowledge-base.php to render the warning badge
	 *     on placeholder-bearing rows.
	 *
	 * Matches both bare `__REPLACE_ME__` and named `__REPLACE_ME_*__`
	 * forms. Single source of truth via PLACEHOLDER_REGEX.
	 *
	 * @param string $content
	 * @return bool
	 */
	public static function content_has_placeholder( $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return false;
		}
		return 1 === preg_match( self::PLACEHOLDER_REGEX, $content );
	}
}
