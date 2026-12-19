<?php
/**
 * Knowledge Base Admin View.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$base_knowledge = get_option( 'ecomai_base_knowledge', '' );
$snippets       = ECOMAI()->knowledge->get_snippets();
$documents      = ECOMAI()->knowledge->get_documents();
$wc_sync        = get_option( 'ecomai_wc_sync_enabled', 1 );
$kb_health      = ECOMAI()->knowledge->get_health_summary();
$kb_gaps        = ECOMAI()->knowledge->detect_knowledge_gaps( 10 );

// Empty-install detection for the Quick-Start banner: the banner is drawn
// only while every knowledge store is empty.
$ecomai_kb_counts = $kb_health['counts'];
unset( $ecomai_kb_counts['pages'] );
$ecomai_kb_is_empty = 0 === array_sum( array_map( 'intval', $ecomai_kb_counts ) );

// Fill-ratio class of a section count badge, from count vs limit:
//   ≥100%  → 'ecomai-badge--danger' (red)
//   ≥80%   → 'ecomai-badge--warn'   (amber)
//   <80%   → ''                  (default badge style)
// Mirrored in the JS applyCount() for live updates.
if ( ! function_exists( 'ecomai_kb_badge_fill_class' ) ) {
	function ecomai_kb_badge_fill_class( $count, $limit ) {
		$count = (int) $count;
		$limit = (int) $limit;
		if ( $limit <= 0 ) return '';
		if ( $count >= $limit ) return 'ecomai-badge--danger';
		if ( $count >= ( 0.8 * $limit ) ) return 'ecomai-badge--warn';
		return '';
	}
}

// Knowledge sources registered through hooks, for the KB Health
// chips, the "Sources in this prompt" lists and the live counts.
$ecomai_kb_extra_sources = ECOMAI()->knowledge->get_extra_sources();

?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-knowledge-base-style-next', 'admin/assets/views/knowledge-base-next.css' ); ?>
<div class="ecomai-kbn" id="ecomai-kb">
<div class="ecomai-view-header">
	<div>
		<h1><?php esc_html_e( 'Knowledge Base', 'neoadaptive-ai-support' ); ?></h1>
		<p class="ecomai-subtitle"><?php esc_html_e( 'Teach the AI what it needs to know about your business.', 'neoadaptive-ai-support' ); ?></p>
	</div>
	<div class="ecomai-header-actions"><?php do_action( 'ecomai_kb_header_actions' ); ?></div>
</div>

<?php
// Knowledge the assistant cannot use as it stands: said at the top, not left to be discovered.
ECOMAI()->knowledge->repair_stored_documents(); // Text stored with the wrong encoding by 2.9.13.
ECOMAI()->knowledge->read_unread_documents( 5 ); // Documents uploaded before their text was kept.
$ecomai_unusable = ECOMAI()->knowledge->unusable_knowledge();
if ( $ecomai_unusable['unfinished'] > 0 || $ecomai_unusable['docs_no_summary'] > 0 ) :
	?>
	<div class="ecomai-kb-unusable" id="ecomai-kb-unusable" role="status">
		<?php if ( $ecomai_unusable['unfinished'] > 0 ) : ?>
			<p>
				<strong>
					<?php
					/* translators: 1: number of unfinished entries, 2: total number of entries. */
					echo esc_html( sprintf( _n( '%1$d of your %2$d knowledge entries is a template that was never filled in.', '%1$d of your %2$d knowledge entries are templates that were never filled in.', $ecomai_unusable['unfinished'], 'neoadaptive-ai-support' ), $ecomai_unusable['unfinished'], $ecomai_unusable['total_snippets'] ) );
					?>
				</strong>
				<?php esc_html_e( 'Your assistant ignores them until every __REPLACE_ME__ marker is replaced with your own information, so it has no answer on those subjects. They carry a warning in the list below: edit them, or delete the ones you do not need.', 'neoadaptive-ai-support' ); ?>
			</p>
		<?php endif; ?>
		<?php if ( $ecomai_unusable['docs_no_summary'] > 0 ) : ?>
			<p>
				<strong>
					<?php
					/* translators: 1: number of documents without a summary, 2: total number of documents. */
					echo esc_html( sprintf( _n( '%1$d of your %2$d documents could not be read.', '%1$d of your %2$d documents could not be read.', $ecomai_unusable['docs_no_summary'], 'neoadaptive-ai-support' ), $ecomai_unusable['docs_no_summary'], $ecomai_unusable['total_docs'] ) );
					?>
				</strong>
				<?php esc_html_e( 'No text came out of them (a scanned document, a protected PDF or an unusual format), so your assistant only knows their title and can only offer the link. Upload a version with selectable text, or paste the important parts as a knowledge entry.', 'neoadaptive-ai-support' ); ?>
			</p>
		<?php endif; ?>
	</div>
	<?php
endif;
?>

<?php if ( $ecomai_kb_is_empty ) : ?>
<!-- Quick-Start banner, drawn only while the whole knowledge base is empty.
     Each button scrolls to its target card and expands it; "Learn more" opens
     the Knowledge Base Guide. -->
<div class="ecomai-kb-quickstart-banner">
	<div class="ecomai-kb-quickstart-content">
		<span class="ecomai-kb-quickstart-icon" aria-hidden="true">🚀</span>
		<div class="ecomai-kb-quickstart-text">
			<h3><?php esc_html_e( 'Welcome — let\'s give the AI something to work with.', 'neoadaptive-ai-support' ); ?></h3>
			<p>
				<?php esc_html_e( 'Your Knowledge Base is empty. Pick the path that fits — you can always add more later.', 'neoadaptive-ai-support' ); ?>
				<a href="#" class="ecomai-kb-quickstart-learn-more" id="ecomai-kb-quickstart-learn-more">
					<?php esc_html_e( 'Or learn how each KB type works first', 'neoadaptive-ai-support' ); ?>
				</a>
			</p>
		</div>
	</div>
	<div class="ecomai-kb-quickstart-actions">
		<button type="button" class="ecomai-btn ecomai-btn-primary ecomai-kb-quickstart-btn" data-target-card="ecomai-kb-section-base" data-focus-input="ecomai-base-knowledge">
			<span class="ecomai-kb-quickstart-btn-icon" aria-hidden="true">📚</span>
			<span class="ecomai-kb-quickstart-btn-label">
				<strong><?php esc_html_e( 'Start with Base Knowledge', 'neoadaptive-ai-support' ); ?></strong>
				<small><?php esc_html_e( 'Your business identity, in 2-3 paragraphs', 'neoadaptive-ai-support' ); ?></small>
			</span>
		</button>
		<button type="button" class="ecomai-btn ecomai-btn-secondary ecomai-kb-quickstart-btn" data-target-card="ecomai-kb-section-upload">
			<span class="ecomai-kb-quickstart-btn-icon" aria-hidden="true">📁</span>
			<span class="ecomai-kb-quickstart-btn-label">
				<strong><?php esc_html_e( 'Or upload a PDF', 'neoadaptive-ai-support' ); ?></strong>
				<small><?php esc_html_e( 'A manual the AI can link to', 'neoadaptive-ai-support' ); ?></small>
			</span>
		</button>
		<?php do_action( 'ecomai_kb_part', 'quickstart', array() ); ?>
	</div>
</div>
<?php endif; ?>

<!-- Docs launcher card: opens the Knowledge Base Guide modal (markup at the
     bottom of the page). -->
<div class="ecomai-kb-docs-launcher">
	<span class="ecomai-kb-docs-launcher__icon" aria-hidden="true">📚</span>
	<div class="ecomai-kb-docs-launcher__body">
		<strong><?php esc_html_e( 'Knowledge Base Guide', 'neoadaptive-ai-support' ); ?></strong>
		<div class="ecomai-kb-docs-launcher__sub">
			<?php esc_html_e( 'How each knowledge type works, what the AI actually sees from each entry, and when to use what, plus a tour of the Compiled Knowledge preview at the bottom of this page.', 'neoadaptive-ai-support' ); ?>
		</div>
	</div>
	<button type="button" class="ecomai-btn ecomai-btn-secondary" id="ecomai-kb-docs-launch-btn">
		<?php esc_html_e( 'View Knowledge Base Guide', 'neoadaptive-ai-support' ); ?>
	</button>
</div>

<!-- KB Health + Knowledge Gaps row -->
<div class="ecomai-kb-top-grid ecomai-mb-24">

	<!-- KB Health Card -->
	<div class="ecomai-card ecomai-kb-health-card" id="ecomai-kb-health-card">
		<div class="ecomai-card-header">
			<h2 style="display:flex;align-items:center;gap:8px;">
				<span class="ecomai-kb-icon" style="background:rgba(16,185,129,0.1);color:#10b981;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"></path><polyline points="22 4 12 14.01 9 11.01"></polyline></svg>
				</span>
				<?php esc_html_e( 'KB Health', 'neoadaptive-ai-support' ); ?>
			</h2>
			<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost" id="ecomai-kb-health-refresh" title="<?php esc_attr_e( 'Recalculate KB Health stats — counts, coverage score and characters are read again from the server.', 'neoadaptive-ai-support' ); ?>">
				<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="margin-right:4px;"><polyline points="23 4 23 10 17 10"></polyline><polyline points="1 20 1 14 7 14"></polyline><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"></path></svg>
				<?php esc_html_e( 'Recalculate', 'neoadaptive-ai-support' ); ?>
			</button>
		</div>
		<div class="ecomai-card-body">

			<!-- Coverage score gauge -->
			<div class="ecomai-kb-score-row">
				<div class="ecomai-kb-gauge" data-score="<?php echo absint( $kb_health['coverage_score'] ); ?>">
					<svg viewBox="0 0 120 120" width="120" height="120">
						<circle class="ecomai-kb-gauge-track" cx="60" cy="60" r="52" fill="none" stroke-width="10"/>
						<circle class="ecomai-kb-gauge-fill" cx="60" cy="60" r="52" fill="none" stroke-width="10"
							stroke-dasharray="<?php echo esc_attr( round( ( $kb_health['coverage_score'] / 100 ) * 326.7, 2 ) ); ?> 326.7"
							transform="rotate(-90 60 60)"/>
						<text id="ecomai-kb-score-text" x="60" y="68" text-anchor="middle" font-size="28" font-weight="700"><?php echo absint( $kb_health['coverage_score'] ); ?></text>
					</svg>
					<div class="ecomai-kb-score-label">
						<strong>
							<?php esc_html_e( 'Coverage Score', 'neoadaptive-ai-support' ); ?>
							<?php
							// Formula tooltip: shows the scoring weights behind the number.
							$ecomai_kb_score_tooltip = ! empty( $kb_health['score_help'] )
								? (string) $kb_health['score_help']
								/* translators: explainer for the Coverage Score formula. */
								: __( "How the score is calculated (max 100):\n\n• Base Knowledge present: 20 points\n• Snippets: up to 25 (2.5 each)\n• Documents: up to 20 (3 each)\n• Site pages: up to 35 (7 each)\n\nA score of 80+ means the AI has rich context to answer customer questions accurately. Below 50, consider adding more snippets covering common topics (returns, shipping, warranty, etc.).", 'neoadaptive-ai-support' );
							?>
							<span class="ecomai-kb-score-info" title="<?php echo esc_attr( $ecomai_kb_score_tooltip ); ?>" tabindex="0" role="button" aria-label="<?php esc_attr_e( 'Coverage Score formula', 'neoadaptive-ai-support' ); ?>">ⓘ</span>
						</strong>
						<span id="ecomai-kb-score-desc">
							<?php
							if ( $kb_health['coverage_score'] >= 80 ) {
								esc_html_e( 'Excellent — the AI has rich context.', 'neoadaptive-ai-support' );
							} elseif ( $kb_health['coverage_score'] >= 50 ) {
								esc_html_e( 'Good — add more sources for better answers.', 'neoadaptive-ai-support' );
							} elseif ( $kb_health['coverage_score'] >= 25 ) {
								esc_html_e( 'Fair — consider adding snippets and documents.', 'neoadaptive-ai-support' );
							} else {
								esc_html_e( 'Thin — the AI has very little to work with.', 'neoadaptive-ai-support' );
							}
							?>
						</span>
					</div>
				</div>
			</div>

			<!-- Source breakdown chips -->
			<div class="ecomai-kb-source-chips" id="ecomai-kb-source-chips">
				<div class="ecomai-kb-source-chip" title="<?php esc_attr_e( 'Base knowledge', 'neoadaptive-ai-support' ); ?>">
					<span class="ecomai-kb-chip-count" data-kb-source="base"><?php echo absint( $kb_health['counts']['base'] ); ?></span>
					<span class="ecomai-kb-chip-label"><?php esc_html_e( 'Base', 'neoadaptive-ai-support' ); ?></span>
				</div>
				<div class="ecomai-kb-source-chip">
					<span class="ecomai-kb-chip-count" data-kb-source="snippets"><?php echo absint( $kb_health['counts']['snippets'] ); ?></span>
					<span class="ecomai-kb-chip-label"><?php esc_html_e( 'Snippets', 'neoadaptive-ai-support' ); ?></span>
				</div>
				<div class="ecomai-kb-source-chip" title="<?php esc_attr_e( 'PDF reference documents — admin-uploaded PDFs the AI can link customers to (full content not embedded in the prompt).', 'neoadaptive-ai-support' ); ?>">
					<span class="ecomai-kb-chip-count" data-kb-source="documents"><?php echo absint( $kb_health['counts']['documents'] ); ?></span>
					<span class="ecomai-kb-chip-label"><?php esc_html_e( 'PDF', 'neoadaptive-ai-support' ); ?></span>
				</div>
				<?php foreach ( $ecomai_kb_extra_sources as $ecomai_src_key => $ecomai_src ) : ?>
					<div class="ecomai-kb-source-chip">
						<span class="ecomai-kb-chip-count" data-kb-source="<?php echo esc_attr( $ecomai_src_key ); ?>"><?php echo absint( $kb_health['counts'][ $ecomai_src_key ] ?? 0 ); ?></span>
						<span class="ecomai-kb-chip-label"><?php echo esc_html( $ecomai_src['chip'] ); ?></span>
					</div>
				<?php endforeach; ?>
				<div class="ecomai-kb-source-chip" title="<?php esc_attr_e( 'Synced site pages currently visible to the AI (excluded pages are not counted).', 'neoadaptive-ai-support' ); ?>">
					<span class="ecomai-kb-chip-count" data-kb-source="pages"><?php echo absint( $kb_health['counts']['pages'] ?? 0 ); ?></span>
					<span class="ecomai-kb-chip-label"><?php esc_html_e( 'Pages', 'neoadaptive-ai-support' ); ?></span>
				</div>
			</div>

			<!-- Footer metrics -->
			<!-- Footer: characters in the prompt (hook ecomai_kb_part, part "health_footer"). -->
			<div class="ecomai-kb-health-footer">
				<div>
					<strong id="ecomai-kb-total-chars"><?php echo esc_html( number_format_i18n( $kb_health['total_chars'] ) ); ?></strong>
					<span class="ecomai-text-muted"><?php esc_html_e( 'chars in AI prompt', 'neoadaptive-ai-support' ); ?></span>
				</div>
				<?php do_action( 'ecomai_kb_part', 'health_footer', array( 'kb_health' => $kb_health ) ); ?>
			</div>

			<?php do_action( 'ecomai_kb_part', 'health', array( 'kb_health' => $kb_health ) ); ?>
		</div>
	</div>

	<!-- Knowledge Gaps Card -->
	<div class="ecomai-card ecomai-kb-gaps-card" id="ecomai-kb-gaps-card">
		<div class="ecomai-card-header">
			<h2 style="display:flex;align-items:center;gap:8px;">
				<span class="ecomai-kb-icon" style="background:rgba(245,158,11,0.1);color:#f59e0b;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"></circle><path d="M9.09 9a3 3 0 0 1 5.83 1c0 2-3 3-3 3"></path><line x1="12" y1="17" x2="12.01" y2="17"></line></svg>
				</span>
				<?php esc_html_e( 'Knowledge Gaps', 'neoadaptive-ai-support' ); ?>
				<span class="ecomai-badge ecomai-badge-gray" id="ecomai-kb-gaps-count"><?php echo absint( count( $kb_gaps ) ); ?></span>
			</h2>
			<span class="ecomai-help ecomai-text-sm"><?php esc_html_e( 'Questions that stumped the AI (last 60 days)', 'neoadaptive-ai-support' ); ?></span>
		</div>
		<div class="ecomai-card-body ecomai-p-0">
			<div id="ecomai-kb-gaps-list" class="ecomai-kb-gaps-list">
				<?php if ( empty( $kb_gaps ) ) : ?>
					<div class="ecomai-kb-gaps-empty">
						<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="opacity:0.35;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>
						<p><strong><?php esc_html_e( 'No gaps detected', 'neoadaptive-ai-support' ); ?></strong></p>
						<small class="ecomai-text-muted"><?php esc_html_e( 'Either your AI is answering well, or there isn\'t enough conversation data yet.', 'neoadaptive-ai-support' ); ?></small>
					</div>
				<?php else : ?>
					<?php foreach ( $kb_gaps as $gap ) : ?>
						<div class="ecomai-kb-gap-row" data-question="<?php echo esc_attr( $gap['question'] ); ?>" data-title="<?php echo esc_attr( $gap['suggested_title'] ); ?>" data-hash="<?php echo esc_attr( $gap['hash'] ?? '' ); ?>">
							<div class="ecomai-kb-gap-main">
								<div class="ecomai-kb-gap-question"><?php echo esc_html( $gap['question'] ); ?></div>
								<div class="ecomai-kb-gap-meta">
									<span class="ecomai-kb-gap-count-badge"><?php echo absint( $gap['count'] ); ?>&times;</span>
									<?php if ( $gap['signals']['escalated'] > 0 ) : ?>
										<span class="ecomai-kb-gap-signal ecomai-kb-gap-signal--escalated" title="<?php esc_attr_e( 'Triggered escalation', 'neoadaptive-ai-support' ); ?>">
											<?php echo absint( $gap['signals']['escalated'] ); ?> <?php esc_html_e( 'escalated', 'neoadaptive-ai-support' ); ?>
										</span>
									<?php endif; ?>
									<?php if ( ! empty( $gap['signals']['no_answer'] ) ) : ?>
										<span class="ecomai-kb-gap-signal ecomai-kb-gap-signal--low" title="<?php esc_attr_e( 'The assistant said it did not have the answer', 'neoadaptive-ai-support' ); ?>">
											<?php echo absint( $gap['signals']['no_answer'] ); ?> <?php esc_html_e( 'no answer', 'neoadaptive-ai-support' ); ?>
										</span>
									<?php endif; ?>
									<?php if ( $gap['signals']['low_rated'] > 0 ) : ?>
										<span class="ecomai-kb-gap-signal ecomai-kb-gap-signal--low" title="<?php esc_attr_e( 'Low satisfaction rating', 'neoadaptive-ai-support' ); ?>">
											<?php echo absint( $gap['signals']['low_rated'] ); ?>★ <?php esc_html_e( 'low', 'neoadaptive-ai-support' ); ?>
										</span>
									<?php endif; ?>
								</div>
							</div>
							<div class="ecomai-kb-gap-actions">
								<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-primary ecomai-kb-gap-create-snippet" title="<?php esc_attr_e( 'Create a snippet to answer this', 'neoadaptive-ai-support' ); ?>">
									<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:-1px;margin-right:4px;"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
									<?php esc_html_e( 'Answer', 'neoadaptive-ai-support' ); ?>
								</button>
								<?php // Dismiss button. Persistent: an md5 hash is stored in the `ecomai_kb_dismissed_gaps` option. ?>
								<button type="button" class="ecomai-kb-gap-dismiss" title="<?php esc_attr_e( 'Dismiss this gap — it will not show in this list again, even if the question keeps recurring.', 'neoadaptive-ai-support' ); ?>" aria-label="<?php esc_attr_e( 'Dismiss gap', 'neoadaptive-ai-support' ); ?>">×</button>
							</div>
						</div>
					<?php endforeach; ?>
				<?php endif; ?>
			</div>
		</div>
	</div>
</div>

<?php ECOMAI_Assets::print_style_file( 'ecomai-knowledge-base-style-2', 'admin/assets/views/knowledge-base-2.css' ); ?>

<?php do_action( 'ecomai_kb_modals' ); ?>

<form id="ecomai-knowledge-settings-form" data-section="knowledge">
	<!-- Base Knowledge -->
	<div class="ecomai-card ecomai-mb-24 ecomai-card--collapsible ecomai-collapsed" id="ecomai-kb-section-base">
		<div class="ecomai-card-header">
			<h2>
				<span class="ecomai-kb-icon" style="background:rgba(99,102,241,0.1);color:#6366f1;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;vertical-align:middle;margin-right:8px;">
					<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"></path><path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"></path></svg>
				</span>
				<?php esc_html_e( 'Base Knowledge', 'neoadaptive-ai-support' ); ?>
			</h2>
			<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
		</div>
		<div class="ecomai-card-body">
			<p class="ecomai-help ecomai-mb-16"><?php esc_html_e( 'Enter free-form knowledge about your business: policies, FAQs, brand voice, shipping info, etc. This is injected into every AI prompt.', 'neoadaptive-ai-support' ); ?></p>
			<textarea name="settings[ecomai_base_knowledge]" id="ecomai-base-knowledge" class="ecomai-textarea ecomai-textarea-lg" rows="10" placeholder="<?php esc_attr_e( 'Our company was founded in 2020. We offer free shipping on orders over $50. Our return policy allows returns within 30 days…', 'neoadaptive-ai-support' ); ?>"><?php echo esc_textarea( $base_knowledge ); ?></textarea>
			<p class="ecomai-help" id="ecomai-base-knowledge-charcount"><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d characters used.', 'neoadaptive-ai-support' ), strlen( $base_knowledge ) ) ); ?></p>

			<!-- Action row of the Base Knowledge card. Auto-save fires on blur and on a
			     debounced input change; the Save button is the manual fallback. Status:
			     "Saving…" → "✓ Saved" → "⚠ Save failed — retry" (clickable). -->
			<div class="ecomai-kb-base-actions">
				<span id="ecomai-kb-base-status" class="ecomai-kb-base-status" aria-live="polite"></span>
				<button class="ecomai-btn ecomai-btn-primary ecomai-save-btn" id="ecomai-save-knowledge-settings" data-form="ecomai-knowledge-settings-form" data-label="<?php esc_attr_e( 'Save Base Knowledge', 'neoadaptive-ai-support' ); ?>"><?php esc_html_e( 'Save Base Knowledge', 'neoadaptive-ai-support' ); ?></button>
			</div>
		</div>
	</div>
</form>

<!-- Snippets card, followed by the Add Snippet form card. -->

<!-- Snippets Manager -->
<div class="ecomai-card ecomai-mb-24 ecomai-card--collapsible ecomai-collapsed" id="ecomai-kb-section-snippets">
	<div class="ecomai-card-header">
		<h2>
			<span class="ecomai-kb-icon" style="background:rgba(245,158,11,0.1);color:#f59e0b;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;vertical-align:middle;margin-right:8px;">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="16 18 22 12 16 6"></polyline><polyline points="8 6 2 12 8 18"></polyline></svg>
			</span>
			<?php esc_html_e( 'Knowledge Snippets', 'neoadaptive-ai-support' ); ?>
		</h2>
		<?php
		// Header buttons: "+ Add Snippet" scrolls to and expands the form card
		// below; "Install starter snippets" adds the starter templates; "Restore
		// default snippets" replaces them, after a confirmation.
		?>
		<div class="ecomai-snippets-header-actions" style="display:inline-flex;gap:6px;margin-right:8px;">
			<button type="button" class="ecomai-btn ecomai-btn-primary ecomai-btn-xs" id="ecomai-kb-add-snippet-btn" title="<?php esc_attr_e( 'Open the Add Snippet form below to create a custom snippet from scratch.', 'neoadaptive-ai-support' ); ?>"><?php esc_html_e( '+ Add Snippet', 'neoadaptive-ai-support' ); ?></button>
			<button type="button" class="ecomai-btn ecomai-btn-secondary ecomai-btn-xs" id="ecomai-kb-install-templates" title="<?php esc_attr_e( 'Install 10 pre-written starter snippets covering common e-commerce topics. Existing snippets are kept.', 'neoadaptive-ai-support' ); ?>"><?php esc_html_e( 'Install starter snippets', 'neoadaptive-ai-support' ); ?></button>
			<button type="button" class="ecomai-btn ecomai-btn-secondary ecomai-btn-xs" id="ecomai-kb-restore-templates" title="<?php esc_attr_e( 'Delete every starter snippet and reinstall the shipped templates from scratch. Your custom snippets are kept. Cannot be undone.', 'neoadaptive-ai-support' ); ?>"><?php esc_html_e( 'Restore default snippets', 'neoadaptive-ai-support' ); ?></button>
		</div>
		<span class="ecomai-badge" data-kb-section-count="snippets"><?php echo absint( count( $snippets ) ); ?></span>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body ecomai-p-0">
		<?php
		// Snippet table search, drawn when there are 5 snippets or more. Client-side:
		// compares the query with each row's title and preview text and hides the
		// rows that do not match.
		?>
		<?php if ( count( $snippets ) >= 5 ) : ?>
			<div class="ecomai-snippets-search-bar">
				<svg class="ecomai-snippets-search-icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
				<input type="search" id="ecomai-snippets-search" class="ecomai-snippets-search-input" placeholder="<?php esc_attr_e( 'Search snippets by title or content…', 'neoadaptive-ai-support' ); ?>" aria-label="<?php esc_attr_e( 'Search snippets', 'neoadaptive-ai-support' ); ?>" autocomplete="off">
				<button type="button" class="ecomai-snippets-search-clear" id="ecomai-snippets-search-clear" title="<?php esc_attr_e( 'Clear search', 'neoadaptive-ai-support' ); ?>" aria-label="<?php esc_attr_e( 'Clear search', 'neoadaptive-ai-support' ); ?>" hidden>×</button>
				<span class="ecomai-snippets-search-count" id="ecomai-snippets-search-count" hidden></span>
			</div>
		<?php endif; ?>
		<table class="ecomai-table" id="ecomai-snippets-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Title', 'neoadaptive-ai-support' ); ?></th>
					<th><?php esc_html_e( 'Preview', 'neoadaptive-ai-support' ); ?></th>
					<!-- Explicit widths on the right-side columns so the Preview column shrinks
					     first. The Actions cell does not wrap. -->
					<th style="width:60px;"><?php esc_html_e( 'Weight', 'neoadaptive-ai-support' ); ?></th>
					<?php do_action( 'ecomai_kb_part', 'snippet_head', array() ); ?>
					<th style="width:140px;"><?php esc_html_e( 'Actions', 'neoadaptive-ai-support' ); ?></th>
				</tr>
			</thead>
			<tbody id="ecomai-snippets-tbody">
				<?php // Empty-state row for "no search matches", hidden by default. ?>
				<tr id="ecomai-snippets-empty-search"><td colspan="4" class="ecomai-empty-row"><?php esc_html_e( 'No snippets match your search. Try a different query or click ✕ to clear.', 'neoadaptive-ai-support' ); ?></td></tr>
				<?php if ( empty( $snippets ) ) : ?>
					<tr id="ecomai-snippets-empty"><td colspan="4" class="ecomai-empty-row"><?php esc_html_e( 'No snippets yet. Add one below.', 'neoadaptive-ai-support' ); ?></td></tr>
				<?php else : ?>
					<?php foreach ( $snippets as $snippet ) : ?>
						<?php
						// Detect __REPLACE_ME_*__ placeholders. Snippets that still carry one are
						// skipped by ECOMAI_Knowledge_Base::get_compiled_knowledge(); the badge
						// tells the admin to fill them in. Regex:
						// ECOMAI_KB_Templates::content_has_placeholder().
						$ecomai_kb_has_placeholder = class_exists( 'ECOMAI_KB_Templates' ) && ECOMAI_KB_Templates::content_has_placeholder( $snippet['content'] ?? '' );
						?>
						<tr data-id="<?php echo esc_attr( $snippet['id'] ); ?>" data-template-id="<?php echo esc_attr( $snippet['template_id'] ?? '' ); ?>" data-has-placeholder="<?php echo $ecomai_kb_has_placeholder ? '1' : '0'; ?>" data-source-chars="<?php echo absint( strlen( $snippet['content'] ?? '' ) ); ?>">
							<td>
								<strong><?php echo esc_html( $snippet['title'] ); ?></strong>
								<?php if ( $ecomai_kb_has_placeholder ) : ?>
									<span class="ecomai-kb-placeholder-warn" title="<?php esc_attr_e( 'This snippet contains __REPLACE_ME_*__ placeholders. Edit it to fill in your store-specific values — placeholder-bearing snippets are skipped at runtime so customers never see literal placeholder text.', 'neoadaptive-ai-support' ); ?>" style="display:inline-flex;align-items:center;gap:4px;margin-left:6px;padding:2px 7px;border-radius:999px;font-size:10px;font-weight:600;background:#fef3c7;color:#92400e;white-space:nowrap;"><?php esc_html_e( 'Needs customization', 'neoadaptive-ai-support' ); ?></span>
								<?php endif; ?>
							</td>
							<td class="ecomai-text-muted"><?php echo esc_html( wp_trim_words( $snippet['content'], 12 ) ); ?></td>
							<td><span class="ecomai-badge"><?php echo absint( $snippet['weight'] ); ?>/10</span></td>
							<?php do_action( 'ecomai_kb_part', 'snippet_cells', array( 'entry' => $snippet ) ); ?>
							<td style="white-space:nowrap;">
								<button class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-edit-snippet" data-id="<?php echo esc_attr( $snippet['id'] ); ?>"><?php esc_html_e( 'Edit', 'neoadaptive-ai-support' ); ?></button>
								<button class="ecomai-btn ecomai-btn-xs ecomai-btn-danger ecomai-delete-snippet" data-id="<?php echo esc_attr( $snippet['id'] ); ?>"><?php esc_html_e( 'Delete', 'neoadaptive-ai-support' ); ?></button>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
	</div>
</div>

<!-- Add/Edit Snippet Form -->
<div class="ecomai-card ecomai-mb-24 ecomai-card--collapsible ecomai-collapsed" id="ecomai-kb-section-addsnippet">
	<div class="ecomai-card-header">
		<h2 id="ecomai-snippet-form-title">
			<span class="ecomai-kb-icon" style="background:rgba(34,197,94,0.1);color:#22c55e;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;vertical-align:middle;margin-right:8px;">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="12" y1="5" x2="12" y2="19"></line><line x1="5" y1="12" x2="19" y2="12"></line></svg>
			</span>
			<?php esc_html_e( 'Add Snippet', 'neoadaptive-ai-support' ); ?>
		</h2>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body">
		<input type="hidden" id="ecomai-snippet-id" value="0">
		<div class="ecomai-form-row">
			<label class="ecomai-label"><?php esc_html_e( 'Title', 'neoadaptive-ai-support' ); ?></label>
			<input type="text" id="ecomai-snippet-title" class="ecomai-input" placeholder="<?php esc_attr_e( 'Return Policy', 'neoadaptive-ai-support' ); ?>">
		</div>
		<div class="ecomai-form-row">
			<label class="ecomai-label"><?php esc_html_e( 'Content', 'neoadaptive-ai-support' ); ?></label>
			<textarea id="ecomai-snippet-content" class="ecomai-textarea" rows="6" placeholder="<?php esc_attr_e( 'We accept returns within 30 days of purchase…', 'neoadaptive-ai-support' ); ?>"></textarea>
		</div>
		<div class="ecomai-form-row">
			<label class="ecomai-label"><?php esc_html_e( 'Priority Weight', 'neoadaptive-ai-support' ); ?> <span class="ecomai-range-value" id="snippet-weight-value">5</span></label>
			<input type="range" id="ecomai-snippet-weight" min="1" max="10" step="1" value="5" class="ecomai-range" data-display="snippet-weight-value">
			<p class="ecomai-help"><?php esc_html_e( 'Higher weight = placed earlier in the AI context.', 'neoadaptive-ai-support' ); ?></p>
		</div>
		<?php do_action( 'ecomai_kb_part', 'snippet_form', array() ); ?>
		<div class="ecomai-form-actions">
			<button type="button" id="ecomai-save-snippet-btn" class="ecomai-btn ecomai-btn-primary"><?php esc_html_e( 'Save Snippet', 'neoadaptive-ai-support' ); ?></button>
			<button type="button" id="ecomai-cancel-snippet-btn" class="ecomai-btn ecomai-btn-ghost ecomai-hidden"><?php esc_html_e( 'Cancel', 'neoadaptive-ai-support' ); ?></button>
		</div>
	</div>
</div>

<!--
	Site Content Sync section.

	The card has three parts:
	  1. Settings strip: master switch, post-type checklist, character
	     threshold, "Sync now" button.
	  2. Synced pages table: one row per synced post, with title, post-type
	     chip, mode (inline/link/auto), character count, include toggle,
	     refresh and delete actions.
	  3. Empty state with a "Sync now" button.
-->
<?php
$ecomai_pages_sync_enabled    = (bool) get_option( 'ecomai_pages_sync_enabled', 1 );
$ecomai_pages_sync_post_types = ECOMAI()->knowledge->get_synced_post_types();
$ecomai_pages_sync_max_chars  = (int) get_option( 'ecomai_pages_sync_max_chars', ECOMAI_Knowledge_Base::SITE_PAGES_INLINE_MAX_CHARS );
$ecomai_site_pages            = ECOMAI()->knowledge->get_site_pages();
$ecomai_pages_last_run        = get_option( 'ecomai_pages_sync_last_run', '' );
$ecomai_pages_last_run_str    = '';
if ( ! empty( $ecomai_pages_last_run ) ) {
	$ecomai_pages_last_run_ts = strtotime( $ecomai_pages_last_run . ' UTC' );
	if ( $ecomai_pages_last_run_ts ) {
		$ecomai_pages_last_run_str = wp_date( 'd/m/Y H:i', $ecomai_pages_last_run_ts );
	}
}

// Pages switched on (excluded = 0): every one of them reaches the AI prompt.
$ecomai_active_page_ids = array();

// Pages switched on by the admin.
$ecomai_excluded_zero_pages = array();
if ( ! empty( $ecomai_site_pages ) ) {
	foreach ( $ecomai_site_pages as $p ) {
		if ( empty( $p['excluded'] ) && isset( $p['post_id'] ) ) {
			$ecomai_excluded_zero_pages[] = $p;
		}
	}
}
foreach ( $ecomai_excluded_zero_pages as $p ) {
	if ( isset( $p['post_id'] ) ) {
		$ecomai_active_page_ids[] = (int) $p['post_id'];
	}
}
$ecomai_pages_active_now = count( $ecomai_active_page_ids );


// Build the post-type list for the checklist. Filter to public types and
// exclude WC products (already covered) + attachments. Sort with `page` and
// `post` first so admins see the most likely candidates at the top.
$ecomai_pt_objects = get_post_types( array( 'public' => true ), 'objects' );
$ecomai_pt_blocked = array( 'product', 'attachment', 'product_variation' );
$ecomai_pt_options = array();
foreach ( $ecomai_pt_objects as $pt_slug => $pt_obj ) {
	if ( in_array( $pt_slug, $ecomai_pt_blocked, true ) ) {
		continue;
	}
	$ecomai_pt_options[ $pt_slug ] = $pt_obj->labels->name ?? $pt_slug;
}
// Sort: page first, post second, then alphabetic by label.
uksort( $ecomai_pt_options, function ( $a, $b ) {
	$priority = array( 'page' => 1, 'post' => 2 );
	$ap       = $priority[ $a ] ?? 99;
	$bp       = $priority[ $b ] ?? 99;
	if ( $ap !== $bp ) return $ap <=> $bp;
	return strcmp( $a, $b );
} );

// Build a label map for rendering post-type chips on rows.
$ecomai_pt_labels = array();
foreach ( $ecomai_pt_options as $slug => $label ) {
	$ecomai_pt_labels[ $slug ] = $label;
}
?>
<div class="ecomai-card ecomai-mb-24 ecomai-card--collapsible ecomai-collapsed" id="ecomai-kb-section-pages">
	<div class="ecomai-card-header">
		<h2>
			<span class="ecomai-kb-icon" style="background:rgba(34,197,94,0.1);color:#16a34a;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;vertical-align:middle;margin-right:8px;">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="9" y1="13" x2="15" y2="13"/><line x1="9" y1="17" x2="15" y2="17"/></svg>
			</span>
			<?php esc_html_e( 'Site Pages', 'neoadaptive-ai-support' ); ?>
		</h2>
		<?php
		$ecomai_pages_limit = ECOMAI_Knowledge_Base::MAX_SITE_PAGES;
		?>
		<span class="ecomai-badge <?php echo esc_attr( ecomai_kb_badge_fill_class( $ecomai_pages_active_now, $ecomai_pages_limit ) ); ?>" data-kb-section-count="site_pages" data-kb-section-limit="<?php echo absint( $ecomai_pages_limit ); ?>"><?php echo absint( $ecomai_pages_active_now ); ?>/<?php echo absint( $ecomai_pages_limit ); ?></span>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body">
			<p class="ecomai-help ecomai-mb-16"><?php esc_html_e( 'Discovers your published WordPress pages, posts, and custom post types so you can choose which content the AI should use. Switch a page on to include it.', 'neoadaptive-ai-support' ); ?></p>
		<p class="ecomai-help ecomai-mb-16" style="font-size:12px;"><?php esc_html_e( '⓵ Auto-excluded: WooCommerce Cart, Checkout, and My Account pages (they show different content to each customer, no static knowledge needed). WooCommerce products are also excluded (already synced via Product Catalog). See the Knowledge Base Guide → "Site Pages" section for full details.', 'neoadaptive-ai-support' ); ?></p>
		<div class="ecomai-help ecomai-mb-16" style="font-size:12px;color:#374151;">
			<strong><?php esc_html_e( 'AI prompt status:', 'neoadaptive-ai-support' ); ?></strong>
			<?php
			$_total_pages = count( $ecomai_site_pages );
			printf(
				/* translators: 1: active pages count, 2: total synced pages */
					esc_html__( '%1$d of %2$d discovered page(s) reach the AI prompt (rest are excluded via the toggle).', 'neoadaptive-ai-support' ),
				(int) $ecomai_pages_active_now,
				(int) $_total_pages
			);
			?>
		</div>

		<!-- Settings strip -->
		<div class="ecomai-card ecomai-card-inset ecomai-mb-16" id="ecomai-pages-settings-card">
			<div class="ecomai-card-body">
				<!-- Master switch row -->
				<div class="ecomai-form-row ecomai-mb-16" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
					<label class="ecomai-toggle" style="flex-shrink:0;">
						<input type="checkbox" id="ecomai-pages-sync-enabled" <?php checked( $ecomai_pages_sync_enabled ); ?>>
						<span class="ecomai-toggle-slider"></span>
					</label>
					<span style="font-weight:500;"><?php esc_html_e( 'Enable Site Content Sync', 'neoadaptive-ai-support' ); ?></span>
					<span class="ecomai-pages-sync-status-text" style="font-size:12px;font-weight:500;display:flex;align-items:center;gap:6px;">
						<?php if ( $ecomai_pages_sync_enabled ) : ?>
							<span style="color:#10b981;font-size:16px;">🟢</span>
							<span style="color:#10b981;"><?php esc_html_e( 'On', 'neoadaptive-ai-support' ); ?></span>
						<?php else : ?>
							<span style="color:#ef4444;font-size:16px;">🔴</span>
							<span style="color:#ef4444;"><?php esc_html_e( 'Off', 'neoadaptive-ai-support' ); ?></span>
						<?php endif; ?>
					</span>
				</div>

				<!-- Post-type checklist -->
				<div class="ecomai-form-row ecomai-mb-16">
					<label class="ecomai-label"><?php esc_html_e( 'Post types to sync', 'neoadaptive-ai-support' ); ?></label>
						<p class="ecomai-help ecomai-mb-8"><?php esc_html_e( 'Choose which content types to discover. Pages are recommended (FAQ, shipping, contact). Posts add your blog content. WooCommerce products are excluded — they\'re already synced separately via the Product Catalog.', 'neoadaptive-ai-support' ); ?></p>
					<div id="ecomai-pages-post-type-list" style="display:flex;flex-wrap:wrap;gap:12px;">
						<?php foreach ( $ecomai_pt_options as $pt_slug => $pt_label ) : ?>
							<label class="ecomai-checkbox-pill" style="display:inline-flex;align-items:center;gap:6px;padding:6px 12px;border:1px solid var(--ecomai-gray-300);border-radius:8px;cursor:pointer;background:var(--ecomai-bg);">
								<input type="checkbox" class="ecomai-pages-pt-check" value="<?php echo esc_attr( $pt_slug ); ?>" <?php checked( in_array( $pt_slug, $ecomai_pages_sync_post_types, true ) ); ?>>
								<span><?php echo esc_html( $pt_label ); ?> <span class="ecomai-text-muted" style="font-size:11px;">(<?php echo esc_html( $pt_slug ); ?>)</span></span>
							</label>
						<?php endforeach; ?>
					</div>
				</div>

				<!-- Inline threshold -->
				<div class="ecomai-form-row ecomai-mb-16">
					<label class="ecomai-label" for="ecomai-pages-max-chars"><?php esc_html_e( 'Inline content limit (chars)', 'neoadaptive-ai-support' ); ?></label>
					<input type="number" id="ecomai-pages-max-chars" class="ecomai-input" min="100" max="50000" step="100" value="<?php echo absint( $ecomai_pages_sync_max_chars ); ?>" style="max-width:160px;">
					<p class="ecomai-help"><?php esc_html_e( 'Pages shorter than this get their full content embedded in the AI\'s knowledge. Longer pages render as a title + URL + short summary so the AI can recommend the link without bloating the prompt. Default 1500 fits typical FAQ / contact pages inline.', 'neoadaptive-ai-support' ); ?></p>
				</div>

				<!-- Action buttons -->
				<div class="ecomai-form-actions" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;">
					<button type="button" id="ecomai-pages-save-settings-btn" class="ecomai-btn ecomai-btn-primary"><?php esc_html_e( 'Save Settings', 'neoadaptive-ai-support' ); ?></button>
					<button type="button" id="ecomai-pages-sync-now-btn" class="ecomai-btn ecomai-btn-secondary">
						<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="vertical-align:-2px;margin-right:4px;"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
						<?php esc_html_e( 'Sync now', 'neoadaptive-ai-support' ); ?>
					</button>
					<span id="ecomai-pages-last-run" class="ecomai-text-muted" style="font-size:12px;">
						<?php if ( '' !== $ecomai_pages_last_run_str ) : ?>
							<?php
							/* translators: %s: localized datetime */
							printf( esc_html__( 'Last synced: %s', 'neoadaptive-ai-support' ), esc_html( $ecomai_pages_last_run_str ) );
							?>
						<?php else : ?>
							<?php esc_html_e( 'Never synced yet — click "Sync now" to discover your site content.', 'neoadaptive-ai-support' ); ?>
						<?php endif; ?>
					</span>
				</div>
			</div>
		</div>

		<!-- Synced pages table -->
		<table class="ecomai-table" id="ecomai-pages-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Title', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:90px;"><?php esc_html_e( 'Type', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:90px;"><?php esc_html_e( 'Mode', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:90px;"><?php esc_html_e( 'Length', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:130px;"><?php esc_html_e( 'Last Synced', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:110px;"><?php esc_html_e( 'Included', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:140px;"><?php esc_html_e( 'Actions', 'neoadaptive-ai-support' ); ?></th>
				</tr>
			</thead>
			<tbody id="ecomai-pages-tbody">
				<?php if ( empty( $ecomai_site_pages ) ) : ?>
					<tr id="ecomai-pages-empty">
						<td colspan="7" class="ecomai-empty-row" style="padding:32px 16px;text-align:center;">
							<p style="margin:0 0 12px 0;"><?php esc_html_e( 'No pages synced yet.', 'neoadaptive-ai-support' ); ?></p>
							<p class="ecomai-help" style="margin:0;font-size:12px;"><?php esc_html_e( 'Click "Sync now" above to discover your published pages, then choose which ones the AI can use.', 'neoadaptive-ai-support' ); ?></p>
						</td>
					</tr>
				<?php else : ?>
					<?php foreach ( $ecomai_site_pages as $page ) :
						$page_post_id   = (int) ( $page['post_id'] ?? 0 );
						$page_title     = $page['title'] ?? '';
						$page_url       = $page['permalink'] ?? '';
						$page_type      = $page['post_type'] ?? 'page';
						$page_type_lbl  = $ecomai_pt_labels[ $page_type ] ?? $page_type;
						$page_mode      = $page['mode'] ?? 'inline';
						$page_man_mode  = $page['manual_mode'] ?? '';
						$page_chars     = (int) ( $page['chars'] ?? 0 );
						$page_synced_at = $page['synced_at'] ?? '';
						$page_synced_str = '';
						if ( ! empty( $page_synced_at ) ) {
							$page_synced_ts = strtotime( $page_synced_at . ' UTC' );
							if ( $page_synced_ts ) {
								$page_synced_str = wp_date( 'd/m/Y H:i', $page_synced_ts );
							}
						}
						$page_excluded  = ! empty( $page['excluded'] );
						$page_err       = $page['last_sync_error'] ?? '';
						?>
						<tr data-post-id="<?php echo esc_attr( $page_post_id ); ?>">
							<td>
								<strong><?php echo esc_html( $page_title ); ?></strong>
								<?php if ( ! empty( $page_url ) ) : ?>
									<br><a href="<?php echo esc_url( $page_url ); ?>" target="_blank" rel="noopener" class="ecomai-text-muted" style="font-size:11px;">
										<?php echo esc_html( wp_parse_url( $page_url, PHP_URL_PATH ) ?: $page_url ); ?>
									</a>
								<?php endif; ?>
								<?php if ( ! empty( $page_err ) ) : ?>
									<br><span class="ecomai-badge ecomai-badge-danger" style="margin-top:4px;font-size:10px;" title="<?php echo esc_attr( $page_err ); ?>"><?php esc_html_e( 'Last sync failed', 'neoadaptive-ai-support' ); ?></span>
								<?php endif; ?>
								<?php
								// Active / Inactive pill under the URL: Active for pages included in the
								// AI's knowledge (excluded = 0), Inactive for the others.
								if ( $page_excluded ) : ?>
									<br><span class="ecomai-page-state-pill ecomai-page-state-pill--inactive" style="display:inline-block;margin-top:4px;font-size:10px;padding:3px 8px;border-radius:999px;background:#fef3c7;color:#92400e;font-weight:600;"><?php esc_html_e( 'Inactive', 'neoadaptive-ai-support' ); ?></span>
								<?php else : ?>
									<br><span class="ecomai-page-state-pill ecomai-page-state-pill--active" style="display:inline-block;margin-top:4px;font-size:10px;padding:3px 8px;border-radius:999px;background:#d1fae5;color:#065f46;font-weight:600;"><?php esc_html_e( 'Active', 'neoadaptive-ai-support' ); ?></span>
								<?php endif; ?>
							</td>
							<td><span class="ecomai-badge ecomai-badge-gray" style="font-size:10px;"><?php echo esc_html( $page_type_lbl ); ?></span></td>
							<td>
								<select class="ecomai-select ecomai-page-mode-select" data-post-id="<?php echo esc_attr( $page_post_id ); ?>" style="font-size:11px;padding:2px 6px;">
									<option value="" <?php selected( '', $page_man_mode ); ?>><?php
									/* translators: 1: auto-detected mode (inline or link) */
									printf( esc_html__( 'Auto (%s)', 'neoadaptive-ai-support' ), esc_html( $page_mode ) );
									?></option>
									<option value="inline" <?php selected( 'inline', $page_man_mode ); ?>><?php esc_html_e( 'Inline', 'neoadaptive-ai-support' ); ?></option>
									<option value="link" <?php selected( 'link', $page_man_mode ); ?>><?php esc_html_e( 'Link', 'neoadaptive-ai-support' ); ?></option>
								</select>
							</td>
							<td class="ecomai-text-muted"><?php echo esc_html( number_format_i18n( $page_chars ) ); ?></td>
							<td class="ecomai-text-muted" style="font-size:11px;"><?php echo esc_html( '' !== $page_synced_str ? $page_synced_str : '—' ); ?></td>
							<td>
								<?php
								// Toggle checked = the page is included in the AI's knowledge
								// (stored as `excluded` = 0). Two states: active, inactive.
								$_page_state         = $page_excluded ? 'inactive' : 'active';
								$_toggle_visually_on = ( 'active' === $_page_state );
								?>
								<div class="ecomai-page-toggle-cell ecomai-page-toggle-cell--<?php echo esc_attr( $_page_state ); ?>">
									<label class="ecomai-toggle ecomai-page-toggle ecomai-page-toggle--<?php echo esc_attr( $_page_state ); ?>" style="width:36px;height:20px;">
										<input type="checkbox" class="ecomai-page-exclude-toggle" data-post-id="<?php echo esc_attr( $page_post_id ); ?>" data-page-state="<?php echo esc_attr( $_page_state ); ?>" <?php checked( $_toggle_visually_on ); ?>>
										<span class="ecomai-toggle-slider"></span>
									</label>
									<?php if ( 'active' === $_page_state ) : ?>
										<span class="ecomai-page-toggle-label" style="color:#10b981;font-size:11px;font-weight:600;margin-top:4px;display:block;"><?php esc_html_e( 'On', 'neoadaptive-ai-support' ); ?></span>
									<?php else : ?>
											<span class="ecomai-page-toggle-label" style="color:#ef4444;font-size:11px;font-weight:600;margin-top:4px;display:block;"><?php esc_html_e( 'Off', 'neoadaptive-ai-support' ); ?></span>
									<?php endif; ?>
								</div>
							</td>
							<td style="white-space:nowrap;">
								<button class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-page-refresh-btn" data-post-id="<?php echo esc_attr( $page_post_id ); ?>" title="<?php esc_attr_e( 'Re-sync from current post content', 'neoadaptive-ai-support' ); ?>">
									<svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="23 4 23 10 17 10"/><polyline points="1 20 1 14 7 14"/><path d="M3.51 9a9 9 0 0 1 14.85-3.36L23 10M1 14l4.64 4.36A9 9 0 0 0 20.49 15"/></svg>
									<?php esc_html_e( 'Refresh', 'neoadaptive-ai-support' ); ?>
								</button>
								<button class="ecomai-btn ecomai-btn-xs ecomai-btn-danger ecomai-page-delete-btn" data-post-id="<?php echo esc_attr( $page_post_id ); ?>" title="<?php esc_attr_e( 'Remove this page from the AI\'s knowledge (the WordPress page itself is not deleted)', 'neoadaptive-ai-support' ); ?>">
									<?php esc_html_e( 'Remove', 'neoadaptive-ai-support' ); ?>
								</button>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
	</div>
</div>

<!-- Document Upload -->
<div class="ecomai-card ecomai-mb-24 ecomai-card--collapsible ecomai-collapsed" id="ecomai-kb-section-upload">
	<div class="ecomai-card-header">
		<h2>
			<span class="ecomai-kb-icon" style="background:rgba(20,184,166,0.1);color:#14b8a6;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;vertical-align:middle;margin-right:8px;">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
			</span>
			<?php esc_html_e( 'Import from Document', 'neoadaptive-ai-support' ); ?>
		</h2>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body">
		<p class="ecomai-help ecomai-mb-16"><?php esc_html_e( 'Upload a PDF, DOCX, or TXT file. PDFs are stored as downloadable files the AI can link to. Text is extracted from DOCX/TXT for snippet creation.', 'neoadaptive-ai-support' ); ?></p>

		<?php do_action( 'ecomai_kb_part', 'document_form', array() ); ?>

		<div id="ecomai-upload-zone" class="ecomai-upload-zone" role="button" tabindex="0" aria-label="<?php esc_attr_e( 'Drop files here or click to browse', 'neoadaptive-ai-support' ); ?>">
			<svg width="48" height="48" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path><polyline points="17 8 12 3 7 8"></polyline><line x1="12" y1="3" x2="12" y2="15"></line></svg>
			<p><strong><?php esc_html_e( 'Drop files here', 'neoadaptive-ai-support' ); ?></strong> <?php esc_html_e( 'or click to browse', 'neoadaptive-ai-support' ); ?></p>
			<small><?php esc_html_e( 'PDF, DOCX, TXT — max 5MB', 'neoadaptive-ai-support' ); ?></small>
			<input type="file" id="ecomai-doc-file-input" accept=".pdf,.docx,.txt" style="display:none">
		</div>
		<div id="ecomai-upload-progress-wrap" class="ecomai-hidden ecomai-mt-12">
			<div class="ecomai-progress-bar">
				<div id="ecomai-upload-progress" class="ecomai-progress-fill" style="width:0%"></div>
			</div>
			<span id="ecomai-upload-status" class="ecomai-text-sm"><?php esc_html_e( 'Uploading…', 'neoadaptive-ai-support' ); ?></span>
		</div>
		<div id="ecomai-doc-preview" class="ecomai-hidden ecomai-mt-16">
			<div class="ecomai-card ecomai-card-inset">
				<div class="ecomai-card-header">
					<h4><?php esc_html_e( 'Parsed Content Preview', 'neoadaptive-ai-support' ); ?></h4>
					<span id="ecomai-doc-char-count" class="ecomai-badge"></span>
				</div>
				<div class="ecomai-card-body">
					<pre id="ecomai-doc-preview-text" class="ecomai-code-preview"></pre>
					<div class="ecomai-mt-12">
						<label class="ecomai-label"><?php esc_html_e( 'Snippet Title', 'neoadaptive-ai-support' ); ?></label>
						<input type="text" id="ecomai-doc-snippet-title" class="ecomai-input" placeholder="<?php esc_attr_e( 'Imported: filename.pdf', 'neoadaptive-ai-support' ); ?>">
					</div>
					<button type="button" id="ecomai-import-doc-btn" class="ecomai-btn ecomai-btn-primary ecomai-mt-8"><?php esc_html_e( 'Import Content', 'neoadaptive-ai-support' ); ?></button>
				</div>
			</div>
		</div>
	</div>
</div>

<?php
// Hooked-in sections.
do_action( 'ecomai_kb_part', 'sections', array( 'kb_health' => $kb_health ) );
?>



<!-- PDF Reference Documents (sent as links in the chat). -->
<div class="ecomai-card ecomai-mb-24 ecomai-card--collapsible ecomai-collapsed" id="ecomai-kb-section-docs">
	<div class="ecomai-card-header">
		<h2>
			<span class="ecomai-kb-icon" style="background:rgba(99,102,241,0.1);color:#6366f1;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;vertical-align:middle;margin-right:8px;">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"></path><polyline points="14 2 14 8 20 8"></polyline></svg>
			</span>
			<?php esc_html_e( 'PDF Reference Documents (sent as links in the chat)', 'neoadaptive-ai-support' ); ?>
		</h2>
		<span class="ecomai-badge" data-kb-section-count="documents"><?php echo absint( count( $documents ) ); ?></span>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body ecomai-p-0">
		<p class="ecomai-help ecomai-mb-12 ecomai-px-16 ecomai-pt-12"><?php esc_html_e( 'PDFs uploaded here are stored on the server. The AI receives only each file\'s title + URL + a short 80-word summary — NOT the full content — so the assistant can send customers a link to the file rather than pasting its contents into a reply. Maximum 20 PDFs.', 'neoadaptive-ai-support' ); ?></p>
		<table class="ecomai-table" id="ecomai-documents-table">
			<thead>
				<tr>
					<th><?php esc_html_e( 'Title', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:80px;"><?php esc_html_e( 'Type', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:100px;"><?php esc_html_e( 'Size', 'neoadaptive-ai-support' ); ?></th>
					<th style="width:80px;"><?php esc_html_e( 'File', 'neoadaptive-ai-support' ); ?></th>
					<?php do_action( 'ecomai_kb_part', 'document_head', array() ); ?>
					<th style="width:160px;white-space:nowrap;"><?php esc_html_e( 'Actions', 'neoadaptive-ai-support' ); ?></th>
				</tr>
			</thead>
			<tbody id="ecomai-documents-tbody">
				<?php if ( empty( $documents ) ) : ?>
					<tr id="ecomai-documents-empty">
						<td colspan="5" class="ecomai-empty-row"><?php esc_html_e( 'No PDFs uploaded yet. Use the "Import from Document" section above to store one.', 'neoadaptive-ai-support' ); ?></td>
					</tr>
				<?php else : ?>
					<?php foreach ( $documents as $doc ) : ?>
						<?php
						$ext = strtoupper( pathinfo( $doc['title'] ?? '', PATHINFO_EXTENSION ) );
						if ( '' === $ext ) {
							$ext = 'PDF';
						}
						$size = ! empty( $doc['size'] ) ? round( $doc['size'] / 1024, 1 ) . ' KB' : '—';
						?>
						<tr data-id="<?php echo absint( $doc['id'] ); ?>" data-source-size-kb="<?php echo esc_attr( ! empty( $doc['size'] ) ? round( $doc['size'] / 1024, 1 ) : 0 ); ?>">
							<td>
								<strong><?php echo esc_html( $doc['title'] ?? '' ); ?></strong>
								<?php
								// Whether the assistant can answer from inside this document.
								$ecomai_doc_chars = array_sum( array_map( 'strlen', ECOMAI()->knowledge->get_document_chunks( absint( $doc['id'] ) ) ) );
								if ( $ecomai_doc_chars > 0 ) {
									/* translators: %s: number of characters. */
									echo '<br><small class="ecomai-text-muted">' . esc_html( sprintf( __( 'Read by your assistant: %s characters', 'neoadaptive-ai-support' ), number_format_i18n( $ecomai_doc_chars ) ) ) . '</small>';
								} else {
									echo '<br><small style="color:#b45309;">' . esc_html__( 'Could not be read: title and link only', 'neoadaptive-ai-support' ) . '</small>';
								}
								?>
							</td>
							<td><span class="ecomai-badge"><?php echo esc_html( $ext ); ?></span></td>
							<td class="ecomai-text-muted"><?php echo esc_html( $size ); ?></td>
							<td><?php if ( ! empty( $doc['file_url'] ) ) : ?><a href="<?php echo esc_url( $doc['file_url'] ); ?>" target="_blank" rel="noopener" class="ecomai-text-sm"><?php esc_html_e( 'View →', 'neoadaptive-ai-support' ); ?></a><?php else : ?>—<?php endif; ?></td>
							<?php do_action( 'ecomai_kb_part', 'document_cells', array( 'entry' => $doc ) ); ?>
							<td style="white-space:nowrap;">
								<button class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-copy-doc-url" data-url="<?php echo esc_attr( $doc['file_url'] ?? '' ); ?>"><?php esc_html_e( 'Copy URL', 'neoadaptive-ai-support' ); ?></button>
								<button class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-reread-document" data-id="<?php echo absint( $doc['id'] ); ?>"><?php esc_html_e( 'Read again', 'neoadaptive-ai-support' ); ?></button>
								<button class="ecomai-btn ecomai-btn-xs ecomai-btn-danger ecomai-delete-document" data-id="<?php echo absint( $doc['id'] ); ?>"><?php esc_html_e( 'Delete', 'neoadaptive-ai-support' ); ?></button>
							</td>
						</tr>
					<?php endforeach; ?>
				<?php endif; ?>
			</tbody>
		</table>
	</div>
</div>

<!-- WooCommerce Sync -->
<?php if ( class_exists( 'WooCommerce' ) ) : ?>
<div class="ecomai-card ecomai-mb-24 ecomai-card--collapsible ecomai-collapsed" id="ecomai-kb-section-wcsync">
	<div class="ecomai-card-header">
		<h2>
			<span class="ecomai-kb-icon" style="background:rgba(168,85,247,0.1);color:#a855f7;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;vertical-align:middle;margin-right:8px;">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="9" cy="21" r="1"></circle><circle cx="20" cy="21" r="1"></circle><path d="M1 1h4l2.68 13.39a2 2 0 0 0 2 1.61h9.72a2 2 0 0 0 2-1.61L23 6H6"></path></svg>
			</span>
			<?php esc_html_e( 'WooCommerce Product Sync', 'neoadaptive-ai-support' ); ?>
		</h2>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body">
		<div class="ecomai-toggle-item ecomai-mb-16">
			<div class="ecomai-toggle-info">
				<strong><?php esc_html_e( 'Include products in AI context', 'neoadaptive-ai-support' ); ?></strong>
				<span><?php esc_html_e( 'The AI will know your product names, prices, stock, and descriptions.', 'neoadaptive-ai-support' ); ?></span>
			</div>
			<!-- Auto-save toggle. -->
			<div style="display:flex;align-items:center;gap:12px;">
				<label class="ecomai-toggle">
					<input type="checkbox" id="ecomai-kb-wc-sync-enabled" class="ecomai-auto-toggle" name="settings[ecomai_wc_sync_enabled]" form="ecomai-knowledge-settings-form" value="1" <?php checked( $wc_sync, 1 ); ?>>
					<span class="ecomai-toggle-slider"></span>
				</label>
				<span class="ecomai-kb-wc-sync-enabled-status-text" style="font-size:12px;font-weight:500;min-width:80px;display:flex;align-items:center;gap:6px;">
					<?php if ( $wc_sync ) : ?>
						<span style="color:#10b981;font-size:16px;">🟢</span><span style="color:#10b981;"><?php esc_html_e( 'On', 'neoadaptive-ai-support' ); ?></span>
					<?php else : ?>
						<span style="color:#ef4444;font-size:16px;">🔴</span><span style="color:#ef4444;"><?php esc_html_e( 'Off', 'neoadaptive-ai-support' ); ?></span>
					<?php endif; ?>
				</span>
			</div>
		</div>
		<?php
		$product_count = wp_count_posts( 'product' );
		$published     = $product_count->publish ?? 0;
		?>
		<p class="ecomai-text-muted"><?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d published products will be included (up to 20 are injected per request).', 'neoadaptive-ai-support' ), $published ) ); ?></p>
	</div>
</div>
<?php endif; ?>


<!-- Knowledge Preview -->
<!-- What the AI is given, with the list of the sources it comes from. -->
<?php
	// Compiled knowledge; the preview shows its first 1,500 characters (the sources list below it
	// is the full picture).
	$ecomai_kb_compiled_main = ECOMAI()->knowledge->get_compiled_knowledge();

	// The entries the assistant is given (same check as at runtime).
	$ecomai_kb_sources_for = function() use ( $base_knowledge, $snippets, $documents, $ecomai_kb_extra_sources ) {
		$kb   = ECOMAI()->knowledge;
		$keep = function( $items ) use ( $kb ) {
			return array_values( array_filter( (array) $items, function( $item ) use ( $kb ) {
				return $kb->entry_included( $item );
			} ) );
		};
		$bundle = array(
			'base'      => array(
				'has'   => '' !== trim( (string) $base_knowledge ),
				'chars' => strlen( (string) $base_knowledge ),
			),
			'snippets'  => $keep( $snippets ),
			'documents' => $keep( $documents ),
		);
		foreach ( $ecomai_kb_extra_sources as $ecomai_src_key => $ecomai_src ) {
			$bundle[ $ecomai_src_key ] = $keep( $ecomai_src['items'] );
		}
		return $bundle;
	};

	// Render helper: given a source bundle, produce the
	// structured "Sources in this prompt" list. Categories with zero
	// entries collapse to muted "—" lines so admins can confirm the
	// category is empty rather than wondering if it's missing.
	$ecomai_kb_render_sources = function( $bundle ) use ( $ecomai_kb_extra_sources ) {
		$cat_groups = array(
			'base'      => array( 'icon' => '📚', 'label' => __( 'Base Knowledge',          'neoadaptive-ai-support' ) ),
			'snippets'  => array( 'icon' => '✂️', 'label' => __( 'Knowledge Snippets',      'neoadaptive-ai-support' ) ),
			'documents' => array( 'icon' => '📁', 'label' => __( 'PDF Reference Documents', 'neoadaptive-ai-support' ) ),
		);
		foreach ( $ecomai_kb_extra_sources as $ecomai_src_key => $ecomai_src ) {
			$cat_groups[ $ecomai_src_key ] = array( 'icon' => $ecomai_src['icon'], 'label' => $ecomai_src['label'] );
		}

		$total_entries = $bundle['base']['has'] ? 1 : 0;
		foreach ( array_keys( $cat_groups ) as $ecomai_cat_key ) {
			if ( 'base' !== $ecomai_cat_key ) {
				$total_entries += count( $bundle[ $ecomai_cat_key ] ?? array() );
			}
		}

		ob_start();
		?>
		<div class="ecomai-kb-sources-block">
			<div class="ecomai-kb-sources-header">
				<strong><?php esc_html_e( 'Sources in this prompt', 'neoadaptive-ai-support' ); ?></strong>
				<span class="ecomai-kb-sources-total">
					<?php
					/* translators: %d: number of source entries */
					echo esc_html( sprintf( _n( '%d source', '%d sources', $total_entries, 'neoadaptive-ai-support' ), $total_entries ) );
					?>
				</span>
			</div>
			<ul class="ecomai-kb-sources-categories">
				<?php foreach ( $cat_groups as $key => $cat ) : ?>
					<li class="ecomai-kb-sources-category">
						<div class="ecomai-kb-sources-cat-row">
							<span class="ecomai-kb-sources-cat-icon"><?php echo esc_html( $cat['icon'] ); ?></span>
							<span class="ecomai-kb-sources-cat-label"><?php echo esc_html( $cat['label'] ); ?></span>
							<?php if ( 'base' === $key ) : ?>
								<?php if ( $bundle['base']['has'] ) : ?>
									<span class="ecomai-kb-sources-cat-count">
										<?php echo esc_html( sprintf( /* translators: %d: number */ __( '%d chars', 'neoadaptive-ai-support' ), $bundle['base']['chars'] ) ); ?>
									</span>
								<?php else : ?>
									<span class="ecomai-kb-sources-cat-count ecomai-kb-sources-empty">—</span>
								<?php endif; ?>
							<?php else : ?>
								<?php $count_for_cat = count( $bundle[ $key ] ?? array() ); ?>
								<?php if ( $count_for_cat > 0 ) : ?>
									<span class="ecomai-kb-sources-cat-count"><?php echo esc_html( (string) $count_for_cat ); ?></span>
								<?php else : ?>
									<span class="ecomai-kb-sources-cat-count ecomai-kb-sources-empty">—</span>
								<?php endif; ?>
							<?php endif; ?>
						</div>
						<?php if ( 'base' !== $key && ! empty( $bundle[ $key ] ) ) : ?>
							<ul class="ecomai-kb-sources-titles">
								<?php foreach ( $bundle[ $key ] as $item ) : ?>
									<?php
									// Pick the title field (every entry has one).
									// Defensive fallback to '(untitled)' so a
									// malformed entry doesn't render a blank bullet.
									$title = isset( $item['title'] ) && '' !== trim( (string) $item['title'] )
										? $item['title']
										: __( '(untitled)', 'neoadaptive-ai-support' );

									// Per-item metadata suffix.
									// Entries with text: character count of `content`
									//   — same measure as Base Knowledge above.
									// Stored Documents: file size in KB (as in the Documents table).
									// Entries without text: no meta.
									$meta = '';
									if ( 'documents' === $key ) {
										$bytes = isset( $item['size'] ) ? (int) $item['size'] : 0;
										if ( $bytes > 0 ) {
											$meta = sprintf( /* translators: %s: text */ __( '%s KB', 'neoadaptive-ai-support' ), number_format_i18n( $bytes / 1024, 1 ) );
										}
									} else {
										$content = isset( $item['content'] ) ? (string) $item['content'] : '';
										if ( '' !== $content ) {
											$meta = sprintf( /* translators: %s: text */ __( '%s chars', 'neoadaptive-ai-support' ), number_format_i18n( strlen( $content ) ) );
										}
									}
									?>
									<li>
										<span class="ecomai-kb-sources-item-title"><?php echo esc_html( $title ); ?></span>
										<?php if ( '' !== $meta ) : ?>
											<span class="ecomai-kb-sources-item-meta"><?php echo esc_html( $meta ); ?></span>
										<?php endif; ?>
									</li>
								<?php endforeach; ?>
							</ul>
						<?php endif; ?>
					</li>
				<?php endforeach; ?>
			</ul>
		</div>
		<?php
		return ob_get_clean();
	};

?>
<div class="ecomai-card ecomai-mb-24">
	<button type="button" class="ecomai-accordion-header" data-accordion="ecomai-knowledge-preview">
		<span><?php esc_html_e( 'What does the AI currently know?', 'neoadaptive-ai-support' ); ?></span>
		<svg class="ecomai-accordion-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</button>
	<div id="ecomai-knowledge-preview" class="ecomai-accordion-body">
		<div class="ecomai-card-body">
			<?php if ( '' !== $ecomai_kb_compiled_main ) : ?>
				<?php do_action( 'ecomai_kb_part', 'preview_top', array() ); ?>
				<div class="ecomai-kb-preview-pane">
					<pre class="ecomai-code-preview"><?php echo esc_html( substr( $ecomai_kb_compiled_main, 0, 1500 ) . ( strlen( $ecomai_kb_compiled_main ) > 1500 ? "\n\n…" : '' ) ); ?></pre>
					<p class="ecomai-text-muted">
						<?php echo esc_html( sprintf( /* translators: %d: number */ __( 'Total: %d characters', 'neoadaptive-ai-support' ), strlen( $ecomai_kb_compiled_main ) ) ); ?>
					</p>
					<?php echo wp_kses( $ecomai_kb_render_sources( $ecomai_kb_sources_for() ), ECOMAI_Assets::allowed_html() ); ?>
				</div>
				<?php do_action( 'ecomai_kb_part', 'preview_bottom', array() ); ?>
			<?php else : ?>
				<p class="ecomai-text-muted"><?php esc_html_e( 'No knowledge configured yet.', 'neoadaptive-ai-support' ); ?></p>
			<?php endif; ?>
		</div>
	</div>
</div>

<!-- Test My Knowledge: asks the AI a sample question with the current knowledge. Nothing is saved. -->
<div class="ecomai-card ecomai-mb-24 ecomai-card--collapsible ecomai-collapsed" id="ecomai-kb-section-test">
	<div class="ecomai-card-header">
		<h2>
			<span class="ecomai-kb-icon" style="background:rgba(168,85,247,0.1);color:#a855f7;display:inline-flex;width:28px;height:28px;border-radius:6px;align-items:center;justify-content:center;vertical-align:middle;margin-right:8px;">
				<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
			</span>
			<?php esc_html_e( 'Test My Knowledge', 'neoadaptive-ai-support' ); ?>
			<span class="ecomai-badge ecomai-badge-purple" style="font-size:10px;font-weight:600;text-transform:uppercase;letter-spacing:0.4px;margin-left:8px;background:rgba(168,85,247,0.12);color:#7c3aed;padding:2px 8px;border-radius:10px;">
				<?php esc_html_e( 'Simulator', 'neoadaptive-ai-support' ); ?>
			</span>
		</h2>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body">
		<p class="ecomai-help ecomai-mb-16">
			<?php esc_html_e( 'Type a sample customer question and see what the AI would actually answer based on your current Knowledge Base + system prompt. No real conversation is saved — this is a pure diagnostic. Useful for verifying coverage before going live and debugging "why didn\'t the AI find that?".', 'neoadaptive-ai-support' ); ?>
		</p>

		<div class="ecomai-kb-test-form">
			<label class="ecomai-label" for="ecomai-kb-test-question"><?php esc_html_e( 'Customer question', 'neoadaptive-ai-support' ); ?></label>
			<textarea
				id="ecomai-kb-test-question"
				class="ecomai-textarea ecomai-kb-test-question"
				rows="3"
				placeholder="<?php esc_attr_e( 'e.g. What\'s your return policy? / How long does shipping take? / Do you have this in red?', 'neoadaptive-ai-support' ); ?>"></textarea>

			<div class="ecomai-kb-test-options">
				<?php do_action( 'ecomai_kb_part', 'test_options', array() ); ?>

				<details class="ecomai-kb-test-advanced">
					<summary><?php esc_html_e( 'Advanced context (optional)', 'neoadaptive-ai-support' ); ?></summary>
					<div class="ecomai-kb-test-advanced-grid">
						<?php
						/**
						 * More fields of the test's context. A script sends their values with
						 * the test through the browser event ecomai:kb-test-request.
						 */
						do_action( 'ecomai_kb_test_advanced_fields' );
						?>
						<div class="ecomai-kb-test-advanced-field">
							<label class="ecomai-label" for="ecomai-kb-test-page-type"><?php esc_html_e( 'Page context', 'neoadaptive-ai-support' ); ?></label>
							<select id="ecomai-kb-test-page-type" class="ecomai-select">
								<option value="general"><?php esc_html_e( 'General page', 'neoadaptive-ai-support' ); ?></option>
								<option value="product"><?php esc_html_e( 'Product page', 'neoadaptive-ai-support' ); ?></option>
								<option value="cart"><?php esc_html_e( 'Cart page', 'neoadaptive-ai-support' ); ?></option>
								<option value="checkout"><?php esc_html_e( 'Checkout page', 'neoadaptive-ai-support' ); ?></option>
								<option value="account"><?php esc_html_e( 'Account page', 'neoadaptive-ai-support' ); ?></option>
								<option value="category"><?php esc_html_e( 'Category page', 'neoadaptive-ai-support' ); ?></option>
							</select>
							<p class="ecomai-help"><?php esc_html_e( 'What page the simulated customer is on. Affects page-aware sections of the system prompt.', 'neoadaptive-ai-support' ); ?></p>
						</div>
					</div>
				</details>
			</div>

			<div class="ecomai-kb-test-actions">
				<button type="button" class="ecomai-btn ecomai-btn-primary" id="ecomai-kb-test-run-btn">
					<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
					<?php esc_html_e( 'Run test', 'neoadaptive-ai-support' ); ?>
				</button>
				<span class="ecomai-kb-test-status" id="ecomai-kb-test-status" aria-live="polite"></span>
			</div>
		</div>

		<!-- Result panel (hidden until first run). Populated by JS. -->
		<div class="ecomai-kb-test-result" id="ecomai-kb-test-result" hidden>
			<div class="ecomai-kb-test-result-header">
				<span class="ecomai-kb-test-result-title"><?php esc_html_e( 'AI response', 'neoadaptive-ai-support' ); ?></span>
				<span class="ecomai-kb-test-result-meta" id="ecomai-kb-test-result-meta"></span>
			</div>
			<div class="ecomai-kb-test-result-bubble" id="ecomai-kb-test-result-bubble"></div>
			<div class="ecomai-kb-test-result-stats" id="ecomai-kb-test-result-stats"></div>
			<div class="ecomai-kb-test-result-disclaimer">
				<?php esc_html_e( 'ℹ This is a simulator — no conversation was saved.', 'neoadaptive-ai-support' ); ?>
			</div>
		</div>

		<!-- Empty state (shown when no test has run yet). -->
		<div class="ecomai-kb-test-empty" id="ecomai-kb-test-empty">
			<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" opacity="0.4"><circle cx="11" cy="11" r="8"></circle><line x1="21" y1="21" x2="16.65" y2="16.65"></line></svg>
			<p><?php esc_html_e( 'Type a question above and click "Run test" to see what the AI would say.', 'neoadaptive-ai-support' ); ?></p>
		</div>
	</div>
</div>

<!-- Knowledge Base Guide modal: static markup with a sticky table of contents,
     hidden by default. Closed by the X button, the "Got it" button, a click
     outside the box or the Esc key. -->
<div class="ecomai-modal-overlay ecomai-kb-docs-modal" id="ecomai-kb-docs-modal" style="display: none;">
	<div class="ecomai-modal">
		<div class="ecomai-modal-header">
			<h3><?php esc_html_e( 'Knowledge Base Guide', 'neoadaptive-ai-support' ); ?></h3>
			<button type="button" class="ecomai-modal-close" id="ecomai-kb-docs-modal-close">&times;</button>
		</div>
		<div class="ecomai-modal-body">

			<!-- Sticky TOC — clickable anchors. Smooth-scroll handled
			     in the JS open/close block below; CSS scroll-margin-top
			     on each section accounts for the TOC's pinned height. -->
			<nav class="ecomai-kb-docs-toc" aria-label="<?php esc_attr_e( 'Knowledge Base Guide table of contents', 'neoadaptive-ai-support' ); ?>">
				<div class="ecomai-kb-docs-toc__title"><?php esc_html_e( 'Jump to', 'neoadaptive-ai-support' ); ?></div>
				<ul class="ecomai-kb-docs-toc__list">
					<li><a href="#ecomai-kb-docs-intro"><?php esc_html_e( 'How AI uses your KB', 'neoadaptive-ai-support' ); ?></a></li>
					<li><a href="#ecomai-kb-docs-base"><?php esc_html_e( 'Base Knowledge', 'neoadaptive-ai-support' ); ?></a></li>
					<li><a href="#ecomai-kb-docs-snippets"><?php esc_html_e( 'Snippets', 'neoadaptive-ai-support' ); ?></a></li>
					<li><a href="#ecomai-kb-docs-pages"><?php esc_html_e( 'Site Pages (auto-sync)', 'neoadaptive-ai-support' ); ?></a></li>
					<?php do_action( 'ecomai_kb_part', 'guide_toc', array() ); ?>
					<li><a href="#ecomai-kb-docs-pdf"><?php esc_html_e( 'PDF References', 'neoadaptive-ai-support' ); ?></a></li>
					<li><a href="#ecomai-kb-docs-preview"><?php esc_html_e( 'Compiled preview', 'neoadaptive-ai-support' ); ?></a></li>
					<li><a href="#ecomai-kb-docs-test"><?php esc_html_e( 'Test My Knowledge', 'neoadaptive-ai-support' ); ?></a></li>
				</ul>
			</nav>

			<div class="ecomai-kb-docs-modal-body-inner">

				<!-- Section 1 — Intro / How AI uses your knowledge -->
				<div class="ecomai-kb-docs-modal-section" id="ecomai-kb-docs-intro">
					<h3><?php esc_html_e( 'How the AI uses your knowledge', 'neoadaptive-ai-support' ); ?></h3>
					<p><?php esc_html_e( 'Every entry on this page is compiled into a single block of text — the "system prompt" — that the AI receives BEFORE every customer message. The AI can quote, summarize, or paraphrase anything in there. Whatever isn\'t here, the AI doesn\'t know.', 'neoadaptive-ai-support' ); ?></p>
					<h4><?php esc_html_e( 'What gets included', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'Base Knowledge — full text, always.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Snippets — full text, sorted by Priority Weight.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Site Pages (auto-synced) — full content for short pages, title + URL + summary for long ones.', 'neoadaptive-ai-support' ); ?></li>
						<?php do_action( 'ecomai_kb_part', 'guide_includes', array() ); ?>
						<li><?php esc_html_e( 'PDF Reference Documents — title + URL + an 80-word summary (NOT the full content; the AI sends a link).', 'neoadaptive-ai-support' ); ?></li>
					</ul>
					<div class="ecomai-kb-docs-modal-callout">
						<strong><?php esc_html_e( 'Token budget matters', 'neoadaptive-ai-support' ); ?></strong><br>
						<?php esc_html_e( 'Every character in the system prompt costs tokens (and money) on every customer message. Use the "What does the AI currently know?" preview at the bottom of this page to see your current size; the per-source character counts in the Sources list tell you which entries are heaviest. Aim for under ~12,000 chars total for cost-effective performance.', 'neoadaptive-ai-support' ); ?>
					</div>
				</div>

				<!-- Section 2 — Base Knowledge -->
				<div class="ecomai-kb-docs-modal-section" id="ecomai-kb-docs-base">
					<h3><?php esc_html_e( 'Base Knowledge', 'neoadaptive-ai-support' ); ?></h3>
					<p><?php esc_html_e( 'A single free-form text field. Always visible to the AI on every customer message, in every chat.', 'neoadaptive-ai-support' ); ?></p>
					<h4><?php esc_html_e( 'Best for', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'Identity facts the AI must always know — your business name, what you sell, who you serve, your tone of voice.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Universal policies — return window, shipping zones, warranty terms, business hours.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Brand-voice instructions — "Always sign off with our slogan" / "Don\'t mention competitor names".', 'neoadaptive-ai-support' ); ?></li>
					</ul>
					<h4><?php esc_html_e( 'Not ideal for', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'Long reference documents — they bloat every prompt and crowd out other knowledge. Use Snippets or PDF references instead.', 'neoadaptive-ai-support' ); ?></li>
						<?php do_action( 'ecomai_kb_part', 'guide_base_limits', array() ); ?>
					</ul>
					<div class="ecomai-kb-docs-modal-callout">
						<?php esc_html_e( 'The Base Knowledge textarea auto-saves on blur and 700ms after each keystroke. The character counter under the textarea shows the live length.', 'neoadaptive-ai-support' ); ?>
					</div>
				</div>

				<!-- Section 3 — Snippets -->
				<div class="ecomai-kb-docs-modal-section" id="ecomai-kb-docs-snippets">
					<h3><?php esc_html_e( 'Knowledge Snippets', 'neoadaptive-ai-support' ); ?></h3>
					<p><?php esc_html_e( 'Short titled entries — typically 1–10 sentences each. Sorted by Priority Weight (1–10) so the most important entries appear earliest in the AI\'s prompt.', 'neoadaptive-ai-support' ); ?></p>
					<h4><?php esc_html_e( 'Best for', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'FAQ-style answers — "How do I cancel my subscription?" / "Do you ship to Canada?"', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Per-product talking points that don\'t fit in the WooCommerce description — "The X-Power V2 fixes the cooling issue from V1".', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Edge-case policies — "We accept returns past 30 days for orders flagged in our system as gift purchases".', 'neoadaptive-ai-support' ); ?></li>
					</ul>
					<h4><?php esc_html_e( 'Priority Weight', 'neoadaptive-ai-support' ); ?></h4>
					<p><?php esc_html_e( 'Higher weight = appears earlier in the system prompt. AIs read top-to-bottom and weight earlier content more heavily, so urgent / common / brand-voice entries should sit at 8–10. Edge cases and rare answers can sit at 1–3.', 'neoadaptive-ai-support' ); ?></p>
				</div>

				<!-- Section: Site Pages (auto-sync of WP pages/posts/CPTs) -->
				<div class="ecomai-kb-docs-modal-section" id="ecomai-kb-docs-pages">
					<h3><?php esc_html_e( 'Site Pages (automatic content sync)', 'neoadaptive-ai-support' ); ?></h3>
						<p><?php esc_html_e( 'Discovers your published WordPress pages, posts, and any custom post types you opt into. Every page you switch on is included in the AI prompt.', 'neoadaptive-ai-support' ); ?></p>

					<h4><?php esc_html_e( 'Smart hybrid mode', 'neoadaptive-ai-support' ); ?></h4>
					<p><?php esc_html_e( 'Each page is automatically classified by length:', 'neoadaptive-ai-support' ); ?></p>
					<ul>
						<li><strong><?php esc_html_e( 'Short pages (under 1,500 chars)', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'full content embedded inline. The AI reads it and answers from it directly. Typical fit: FAQ, shipping policy, contact page, "About us" intro.', 'neoadaptive-ai-support' ); ?></li>
						<li><strong><?php esc_html_e( 'Long pages (1,500 chars or more)', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'rendered as a title + URL + 200-char summary only. The AI knows the page exists and what it covers, and recommends the link to the customer instead of pasting the whole page. Typical fit: detailed buying guides, long blog posts, terms of service.', 'neoadaptive-ai-support' ); ?></li>
					</ul>

					<h4><?php esc_html_e( 'The Mode column — what each value means', 'neoadaptive-ai-support' ); ?></h4>
					<p><?php esc_html_e( 'The Mode dropdown on each row in the Site Pages table controls how that page is sent to the AI in the system prompt. Three values:', 'neoadaptive-ai-support' ); ?></p>
					<ul>
						<li><strong><?php esc_html_e( 'Auto (inline) / Auto (link)', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'the default. The plugin decides automatically based on the page\'s character length, compared against the "Inline content limit" you set in the section\'s settings (default 1,500 chars). If the page is shorter than the limit it shows "Auto (inline)" — full content gets embedded inline. If the page is longer it shows "Auto (link)" — only title + URL + summary gets included. The mode in parentheses is what auto-detection chose for THIS page based on its current length.', 'neoadaptive-ai-support' ); ?></li>
						<li><strong><?php esc_html_e( 'Inline (manual override)', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'forces full content into the AI\'s knowledge regardless of length. Use this for a critical page (e.g. an FAQ that\'s 3,000 chars) where you want the AI to be able to quote every line directly, even though it\'s above the auto threshold.', 'neoadaptive-ai-support' ); ?></li>
						<li><strong><?php esc_html_e( 'Link (manual override)', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'forces title + URL + summary only, regardless of length. Use this for a short page (e.g. a 500-char "Sign up for our newsletter" page) where you don\'t want the full content cluttering the prompt — the AI just knows the page exists and can recommend the link.', 'neoadaptive-ai-support' ); ?></li>
					</ul>
					<p><strong><?php esc_html_e( 'Effect on the AI\'s behavior:', 'neoadaptive-ai-support' ); ?></strong></p>
					<ul>
						<li><strong><?php esc_html_e( 'Inline pages', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'the AI reads the full content and can quote/paraphrase any part of it. Best for FAQ, shipping policy, contact info, anything the AI must answer DIRECTLY from.', 'neoadaptive-ai-support' ); ?></li>
						<li><strong><?php esc_html_e( 'Link pages', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'the AI knows the page exists, what it covers (from the summary), and where to send the customer. It recommends the link rather than pasting content. Best for long blog posts, detailed buying guides, terms of service.', 'neoadaptive-ai-support' ); ?></li>
					</ul>
					<div class="ecomai-kb-docs-modal-callout">
						<strong><?php esc_html_e( 'Token cost trade-off', 'neoadaptive-ai-support' ); ?></strong><br>
						<?php esc_html_e( 'Inline pages bloat every customer message\'s prompt by their full character count. Link pages cost ~50 tokens regardless of the actual page length. If you have a 10,000-char policy page, leaving it as Link saves ~2,500 tokens on every chat — and the AI still recommends the link when the topic comes up.', 'neoadaptive-ai-support' ); ?>
					</div>

					<h4><?php esc_html_e( 'Live updates', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'Edit a page in WordPress → save → the AI picks up the new content automatically (via the save_post hook).', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Unpublish a page → the row is removed from the AI\'s knowledge automatically.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Delete a page in WordPress → the row is removed automatically.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'A daily cron also runs as a catch-all to pick up changes any hook missed (direct DB writes, plugin imports, WP-CLI updates).', 'neoadaptive-ai-support' ); ?></li>
					</ul>

					<h4><?php esc_html_e( 'What\'s automatically excluded', 'neoadaptive-ai-support' ); ?></h4>
					<p><?php esc_html_e( 'Three types of content are auto-skipped because the AI doesn\'t need to (and shouldn\'t) read them:', 'neoadaptive-ai-support' ); ?></p>
					<ul>
						<li><strong><?php esc_html_e( 'WooCommerce Cart, Checkout, and My Account pages', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'these are dynamic transactional UI. Their static content is just shortcodes (e.g. [woocommerce_cart]) that render different content per user (empty cart, login prompt, etc.). No static knowledge needed.', 'neoadaptive-ai-support' ); ?></li>
						<li><strong><?php esc_html_e( 'WooCommerce products', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'already synced separately via the Product Catalog system. Syncing them here would duplicate the data and cost more tokens.', 'neoadaptive-ai-support' ); ?></li>
							<li><strong><?php esc_html_e( 'Pages you leave inactive', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'switch off the per-row Included toggle for legal boilerplate, internal-use pages, or anything else you want to keep out of the AI\'s knowledge without deleting from your site.', 'neoadaptive-ai-support' ); ?></li>
					</ul>

					<h4><?php esc_html_e( 'Pages worth syncing', 'neoadaptive-ai-support' ); ?></h4>
					<p><?php esc_html_e( 'These WC system pages are NOT auto-skipped — they typically have legitimate informational content the AI should be able to quote:', 'neoadaptive-ai-support' ); ?></p>
					<ul>
						<li><?php esc_html_e( 'Shop page (admin-authored intro text, if any).', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Terms & Conditions / Privacy Policy / Refund Policy — often required by law and frequently asked about.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'About / Contact / FAQ — universal "AI must know this" content.', 'neoadaptive-ai-support' ); ?></li>
					</ul>

					<div class="ecomai-kb-docs-modal-callout">
						<strong><?php esc_html_e( 'How to set it up', 'neoadaptive-ai-support' ); ?></strong><br>
							<?php esc_html_e( '1. Open the Site Pages section. 2. Toggle "Enable Site Content Sync" ON (default). 3. Pick which post types to discover (Page is on by default; tick "Post" if you also want blog content). 4. Click "Sync now" — the table populates with eligible published pages. 5. Switch on the pages the AI should use. 6. From now on, edits in WordPress propagate automatically.', 'neoadaptive-ai-support' ); ?>
					</div>
				</div>

				<?php do_action( 'ecomai_kb_part', 'guide', array() ); ?>

				<!-- Section 6 — PDF Reference Documents -->
				<div class="ecomai-kb-docs-modal-section" id="ecomai-kb-docs-pdf">
					<h3><?php esc_html_e( 'PDF Reference Documents', 'neoadaptive-ai-support' ); ?></h3>
					<p><?php esc_html_e( 'Different model from every other section: instead of putting the parsed content into the system prompt, the AI receives only the file\'s title + URL + an 80-word summary. When relevant, the AI sends the customer a link to the file rather than pasting its contents.', 'neoadaptive-ai-support' ); ?></p>
					<h4><?php esc_html_e( 'Best for', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'User manuals, datasheets, warranty certificates, terms of service — long documents the customer should read in their original layout, not summarized in a chat reply.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Files with images, diagrams, or formatting that don\'t survive being pasted as plain text.', 'neoadaptive-ai-support' ); ?></li>
					</ul>
					<h4><?php esc_html_e( 'Why not just paste the content?', 'neoadaptive-ai-support' ); ?></h4>
					<p><?php esc_html_e( 'A 50-page PDF would dominate the system prompt — every customer message would cost a fortune in tokens, and other knowledge would get crowded out. The link-only model lets the AI surface the file when relevant without bloating every conversation.', 'neoadaptive-ai-support' ); ?></p>
				</div>


				<!-- Section 8 — Compiled Knowledge preview -->
				<div class="ecomai-kb-docs-modal-section" id="ecomai-kb-docs-preview">
					<h3><?php esc_html_e( 'Compiled Knowledge preview', 'neoadaptive-ai-support' ); ?></h3>
					<p><?php esc_html_e( 'The collapsible "What does the AI currently know?" panel at the very bottom of this page shows you exactly what the AI is given.', 'neoadaptive-ai-support' ); ?></p>
					<h4><?php esc_html_e( 'Two parts of the preview', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'A monospace text excerpt — the first 1,500 characters of the actual compiled prompt. Useful for verifying instruction phrasing.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'A "Sources in this prompt" list — every entry the AI has access to, grouped by category, with character counts (or file size for PDFs). The canonical reference for "what\'s actually in here".', 'neoadaptive-ai-support' ); ?></li>
					</ul>
				</div>

				<!-- Section: Test My Knowledge simulator -->
				<div class="ecomai-kb-docs-modal-section" id="ecomai-kb-docs-test">
					<h3><?php esc_html_e( 'Test My Knowledge (simulator)', 'neoadaptive-ai-support' ); ?></h3>
					<p><?php esc_html_e( 'A safe sandbox at the bottom of the page that lets you ask the AI a question — exactly as a customer would — and see what it would answer based on your CURRENT knowledge base. Lets you verify coverage before customers test it for you.', 'neoadaptive-ai-support' ); ?></p>

					<h4><?php esc_html_e( 'What you can configure per test', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><strong><?php esc_html_e( 'The question', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'free-form textarea. Type whatever a customer might ask (Cmd/Ctrl+Enter to run).', 'neoadaptive-ai-support' ); ?></li>
						<?php do_action( 'ecomai_kb_part', 'guide_test_options', array() ); ?>
						<li><strong><?php esc_html_e( 'Page Context', 'neoadaptive-ai-support' ); ?></strong> — <?php esc_html_e( 'general / product / cart / checkout / account / category. Some prompt sections are page-context-aware.', 'neoadaptive-ai-support' ); ?></li>
					</ul>

					<h4><?php esc_html_e( 'What you see in the result', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'The AI\'s reply, rendered with markdown (bold, links, code).', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Diagnostic stats — model used, prompt size in chars + tokens, response time in ms. Useful for spotting bloated prompts or slow models.', 'neoadaptive-ai-support' ); ?></li>
					</ul>

					<div class="ecomai-kb-docs-modal-callout">
						<strong>ℹ <?php esc_html_e( 'This is a simulator — nothing real happens', 'neoadaptive-ai-support' ); ?></strong><br>
						<?php esc_html_e( 'No conversation is saved and nobody is alerted. The simulator just runs the prompt-build → AI-call → render pipeline so you see the AI\'s answer without any side effects. Each call costs one AI API request at your provider\'s rate (see Cost Estimator on the AI Provider page for the math).', 'neoadaptive-ai-support' ); ?>
					</div>

					<h4><?php esc_html_e( 'When to use it', 'neoadaptive-ai-support' ); ?></h4>
					<ul>
						<li><?php esc_html_e( 'After adding new snippets / site pages — verify the AI uses them correctly.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'Before going live — run 5-10 common customer questions to stress-test coverage.', 'neoadaptive-ai-support' ); ?></li>
						<li><?php esc_html_e( 'When a customer reports an unexpected answer — feed their question into the simulator to reproduce and diagnose.', 'neoadaptive-ai-support' ); ?></li>
					</ul>
				</div>

			</div>
		</div>
		<div class="ecomai-modal-footer">
			<button type="button" class="ecomai-btn ecomai-btn-primary" id="ecomai-kb-docs-modal-done"><?php esc_html_e( 'Got it', 'neoadaptive-ai-support' ); ?></button>
		</div>
	</div>
</div>

</div><!-- #ecomai-kb -->
<?php ECOMAI_Assets::capture(); ?>
( function() {
	'use strict';

	// The nonce and the AJAX URL are read at call time through getters: the
	// ECOMAI_Admin object is printed in the footer, after this script is parsed.
	function getNonce()   { return ( window.ECOMAI_Admin && ECOMAI_Admin.nonce ) || ''; }
	function getAjaxUrl() { return ( window.ECOMAI_Admin && ECOMAI_Admin.ajax_url ) || window.ajaxurl || <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>; }

	// Knowledge sources registered through hooks: key, label, icon and the table
	// that lists their entries (live counts and the Sources lists).
	var KB_EXTRA_SOURCES = <?php
	$ecomai_kb_extra_js = array();
	foreach ( $ecomai_kb_extra_sources as $ecomai_src_key => $ecomai_src ) {
		$ecomai_kb_extra_js[] = array(
			'key'   => $ecomai_src_key,
			'label' => $ecomai_src['label'],
			'icon'  => $ecomai_src['icon'],
			'tbody' => $ecomai_src['tbody'],
		);
	}
	echo wp_json_encode( $ecomai_kb_extra_js );
	?>;

	function toast( message, type ) {
		if ( window.ecomaiShowToast ) {
			window.ecomaiShowToast( message, type || 'success' );
			return;
		}
		// Fallback: lightweight inline toast.
		var t = document.createElement( 'div' );
		t.className = 'ecomai-toast ecomai-toast--' + ( type || 'success' );
		t.textContent = message;
		t.style.cssText = 'position:fixed;top:40px;right:20px;padding:12px 18px;background:#10b981;color:#fff;border-radius:8px;z-index:99999;box-shadow:0 4px 12px rgba(0,0,0,0.15);font-size:13px;';
		if ( type === 'error' ) t.style.background = '#ef4444';
		document.body.appendChild( t );
		setTimeout( function() { t.style.transition = 'opacity 0.4s'; t.style.opacity = '0'; }, 3000 );
		setTimeout( function() { t.remove(); }, 3600 );
	}

	// ---------------------------------------------------------------------
	// Knowledge Gap → Snippet creation
	// ---------------------------------------------------------------------
	document.addEventListener( 'click', function( e ) {
		var btn = e.target.closest( '.ecomai-kb-gap-create-snippet' );
		if ( ! btn ) return;
		e.preventDefault();

		var row = btn.closest( '.ecomai-kb-gap-row' );
		if ( ! row ) return;
		var question = row.dataset.question || '';
		var title    = row.dataset.title || '';

		// Expand the Add/Edit Snippet form and pre-fill.
		var form       = document.getElementById( 'ecomai-kb-section-addsnippet' );
		var titleInput = document.getElementById( 'ecomai-snippet-title' );
		var contentEl  = document.getElementById( 'ecomai-snippet-content' );
		var idInput    = document.getElementById( 'ecomai-snippet-id' );
		var weightEl   = document.getElementById( 'ecomai-snippet-weight' );
		var weightDisp = document.getElementById( 'snippet-weight-value' );

		if ( form && titleInput && contentEl ) {
			form.classList.remove( 'ecomai-collapsed' );
			if ( idInput ) idInput.value = '0';
			titleInput.value = title;
			contentEl.value = <?php echo wp_json_encode( __( 'Customer question:', 'neoadaptive-ai-support' ) ); ?> + ' ' + question + '\n\n' + <?php echo wp_json_encode( __( 'Answer:', 'neoadaptive-ai-support' ) ); ?> + ' ';
			if ( weightEl ) { weightEl.value = 7; }
			if ( weightDisp ) { weightDisp.textContent = '7'; }
			form.scrollIntoView( { behavior: 'smooth', block: 'center' } );
			setTimeout( function() {
				contentEl.focus();
				contentEl.setSelectionRange( contentEl.value.length, contentEl.value.length );
			}, 400 );
			toast( <?php echo wp_json_encode( __( 'Write the answer after "Answer:" and save. The assistant will use it from then on.', 'neoadaptive-ai-support' ) ); ?>, 'success' );
			return;
		}

		// Fallback: save a draft snippet directly.
		var fd = new FormData();
		fd.append( 'action', 'ecomai_snippet_from_gap' );
		fd.append( 'nonce', getNonce() );
		fd.append( 'title', title );
		fd.append( 'question', question );

		fetch( getAjaxUrl(), { method: 'POST', body: fd, credentials: 'same-origin' } )
			.then( function( r ) { return r.json(); } )
			.then( function( res ) {
				if ( res && res.success ) {
					toast( res.data.message, 'success' );
				} else {
					toast( ( res && res.data && res.data.message ) || 'Failed to create snippet.', 'error' );
				}
			} );
	} );

	// ---------------------------------------------------------------------
	// Knowledge Gap dismiss button. The dismissal is stored in the
	// `ecomai_kb_dismissed_gaps` option (md5 hash list): the row animates out
	// and the server leaves that hash out of later detect_knowledge_gaps() calls.
	// ---------------------------------------------------------------------
	document.addEventListener( 'click', function( e ) {
		var btn = e.target.closest( '.ecomai-kb-gap-dismiss' );
		if ( ! btn ) return;
		e.preventDefault();
		e.stopPropagation();

		var row = btn.closest( '.ecomai-kb-gap-row' );
		if ( ! row ) return;

		var hash = row.dataset.hash || '';
		if ( ! hash ) {
			// A row without the hash attribute is only removed from the screen;
			// nothing is stored, so a reload brings it back.
			row.classList.add( 'is-dismissing' );
			setTimeout( function() { row.remove(); decrementGapCount(); }, 250 );
			return;
		}

		// Optimistic UI — animate the row out immediately, then fire
		// the AJAX. On failure we bring the row back + toast the error.
		row.classList.add( 'is-dismissing' );
		var fd = new FormData();
		fd.append( 'action', 'ecomai_kb_dismiss_gap' );
		fd.append( 'nonce', getNonce() );
		fd.append( 'hash', hash );

		fetch( getAjaxUrl(), { method: 'POST', body: fd, credentials: 'same-origin' } )
			.then( function( r ) { return r.json(); } )
			.then( function( res ) {
				if ( res && res.success ) {
					setTimeout( function() {
						row.remove();
						decrementGapCount();
					}, 250 );
				} else {
					// Restore row.
					row.classList.remove( 'is-dismissing' );
					toast( ( res && res.data && res.data.message ) || <?php echo wp_json_encode( __( 'Failed to dismiss gap.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
				}
			} )
			.catch( function() {
				row.classList.remove( 'is-dismissing' );
				toast( <?php echo wp_json_encode( __( 'Network error — please try again.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
			} );
	} );

	function decrementGapCount() {
		var countEl = document.getElementById( 'ecomai-kb-gaps-count' );
		if ( ! countEl ) return;
		var current = parseInt( countEl.textContent, 10 );
		if ( isNaN( current ) ) return;
		var next = Math.max( 0, current - 1 );
		countEl.textContent = next;

		// Show the empty state when the last gap is dismissed.
		// Same class and structure as the PHP-rendered empty state
		// (`.ecomai-kb-gaps-empty`), so both look the same.
		if ( next === 0 ) {
			var list = document.querySelector( '.ecomai-kb-gaps-list' );
			if ( list && ! list.querySelector( '.ecomai-kb-gap-row' ) ) {
				list.innerHTML =
					'<div class="ecomai-kb-gaps-empty">' +
						'<svg width="32" height="32" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5" style="opacity:0.35;"><path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><polyline points="22 4 12 14.01 9 11.01"/></svg>' +
						'<p><strong>' + <?php echo wp_json_encode( __( 'No gaps detected', 'neoadaptive-ai-support' ) ); ?> + '</strong></p>' +
						'<small class="ecomai-text-muted">' + <?php echo wp_json_encode( __( 'Either your AI is answering well, or there isn\'t enough conversation data yet.', 'neoadaptive-ai-support' ) ); ?> + '</small>' +
					'</div>';
			}
		}
	}

	// ---------------------------------------------------------------------
	// Health card refresh — exposed globally so other code paths (upload,
	// save snippet, hooked-in sections) can trigger a refresh.
	// ---------------------------------------------------------------------
	function flashChip( el ) {
		if ( ! el ) return;
		el.classList.remove( 'ecomai-kb-chip-flash' );
		// Force reflow so the animation restarts.
		void el.offsetWidth;
		el.classList.add( 'ecomai-kb-chip-flash' );
		setTimeout( function() { el.classList.remove( 'ecomai-kb-chip-flash' ); }, 1200 );
	}

	// Count actual visible rows in a table tbody, ignoring the "empty" row.
	// Default selector `tr[data-id]` matches snippets / documents and the
	// hooked-in tables (all use `data-id` for their PK). Pass a custom `rowSel` for
	// tables that use a different row attribute (e.g. site pages use
	// `data-post-id` because their PK is the WP post ID).
	function countDomRows( tbodyId, rowSel ) {
		var tbody = document.getElementById( tbodyId );
		if ( ! tbody ) return null;
		var rows = tbody.querySelectorAll( rowSel || 'tr[data-id]' );
		// Filter out non-excluded rows for tables where the exclusion is a
		// data attribute on the row. Site pages mark excluded rows visually
		// but the DOM row stays — count only non-excluded so the chip
		// matches the server-side count (which excludes the same rows).
		return rows.length;
	}

	// Returns DOM-derived counts as a fallback to server counts (covers stale-cache scenarios).
	function getDomCounts() {
		// `pages` count for the KB Health Pages chip. The site pages tbody uses
		// `data-post-id` rows. A row counts when its include toggle is checked (or
		// absent); the count is then confirmed by the `ecomai_get_kb_health` call.
		var pagesTbody = document.getElementById( 'ecomai-pages-tbody' );
		var pagesRows  = null;
		if ( pagesTbody ) {
			var allPageRows = pagesTbody.querySelectorAll( 'tr[data-post-id]' );
			var nonExcluded = 0;
			for ( var i = 0; i < allPageRows.length; i++ ) {
				var toggle = allPageRows[ i ].querySelector( '.ecomai-page-exclude-toggle' );
				// No toggle (defensive) or toggle CHECKED (= included) → counts.
				// Toggle UNCHECKED → excluded → skip.
				if ( toggle && ! toggle.checked ) {
					continue;
				}
				nonExcluded++;
			}
			pagesRows = nonExcluded;
		}

		var counts = {
			snippets:  countDomRows( 'ecomai-snippets-tbody' ),
			documents: countDomRows( 'ecomai-documents-tbody' ),
			pages:     pagesRows,
		};
		// Hooked-in sources: counted from their own tables.
		KB_EXTRA_SOURCES.forEach( function( src ) {
			counts[ src.key ] = src.tbody ? countDomRows( src.tbody ) : null;
		} );
		return counts;
	}

	// Apply a single count to both the section badge and the health chip, flashing on change.
	function applyCount( key, value, flash ) {
		if ( value === null || value === undefined ) return;
		// Source chip in the Health card.
		var chip = document.querySelector( '[data-kb-source="' + key + '"]' );
		if ( chip ) {
			var prev = parseInt( chip.textContent, 10 );
			chip.textContent = value;
			if ( flash && prev !== value ) { flashChip( chip.parentNode ); }
		}
		// Section "X/Y" badge.
		var badge = document.querySelector( '[data-kb-section-count="' + key + '"]' );
		if ( badge ) {
			var limit = parseInt( badge.dataset.kbSectionLimit, 10 ) || 0;
			badge.textContent = limit > 0 ? value + '/' + limit : String( value );
			// Recolor from the fill ratio, as ecomai_kb_badge_fill_class() does:
			// ≥100% red, ≥80% amber, <80% neutral. Both modifier classes are removed
			// before one is added again.
			badge.classList.remove( 'ecomai-badge--warn', 'ecomai-badge--danger' );
			if ( limit > 0 ) {
				if ( value >= limit ) {
					badge.classList.add( 'ecomai-badge--danger' );
				} else if ( value >= 0.8 * limit ) {
					badge.classList.add( 'ecomai-badge--warn' );
				}
			}
		}
	}

	function refreshKbHealth( opts ) {
		opts = opts || {};
		var healthBtn = document.getElementById( 'ecomai-kb-health-refresh' );
		var icon = healthBtn ? healthBtn.querySelector( 'svg' ) : null;
		if ( icon ) { icon.style.animation = 'ecomai-spin 0.8s linear infinite'; }

		// Step 1 — Immediate DOM-based update so counts ALWAYS reflect what's on screen.
		// This guarantees the UI updates even if the AJAX below fails or returns stale data.
		var domCounts = getDomCounts();
		Object.keys( domCounts ).forEach( function( key ) {
			applyCount( key, domCounts[ key ], true );
		} );

		// Step 2 — AJAX call to reconcile (and populate server-only data like score, chars, gaps).
		var fd = new FormData();
		fd.append( 'action', 'ecomai_get_kb_health' );
		fd.append( 'nonce', getNonce() );

		return fetch( getAjaxUrl(), { method: 'POST', body: fd, credentials: 'same-origin' } )
			.then( function( r ) { return r.json(); } )
			.then( function( res ) {
				if ( icon ) { icon.style.animation = ''; }
				if ( ! res || ! res.success ) {
					if ( window.console ) { console.warn( '[ECOMAI] KB health AJAX returned failure:', res ); }
					if ( opts.toast ) toast( 'Counts updated from page (server refresh failed).', 'success' );
					return;
				}
				var h = res.data.health;
				var gaps = res.data.gaps || [];

				// Update score gauge.
				var gauge = document.querySelector( '.ecomai-kb-gauge' );
				var scoreText = document.getElementById( 'ecomai-kb-score-text' );
				if ( gauge ) gauge.dataset.score = h.coverage_score;
				if ( scoreText ) scoreText.textContent = h.coverage_score;
				var fill = document.querySelector( '.ecomai-kb-gauge-fill' );
				if ( fill ) fill.setAttribute( 'stroke-dasharray', ( ( h.coverage_score / 100 ) * 326.7 ).toFixed( 2 ) + ' 326.7' );

				// Update score description.
				var scoreDesc = document.getElementById( 'ecomai-kb-score-desc' );
				if ( scoreDesc ) {
					var s = parseInt( h.coverage_score, 10 ) || 0;
					if ( s >= 80 )      scoreDesc.textContent = 'Excellent — the AI has rich context.';
					else if ( s >= 50 ) scoreDesc.textContent = 'Good — add more sources for better answers.';
					else if ( s >= 25 ) scoreDesc.textContent = 'Fair — consider adding snippets and documents.';
					else                scoreDesc.textContent = 'Thin — the AI has very little to work with.';
				}

				// Reconcile counts. Prefer server counts but NEVER let the UI show less than what's
				// visibly on the page (protects against object-cache staleness on the live host).
				Object.keys( h.counts ).forEach( function( key ) {
					var serverCount = parseInt( h.counts[ key ], 10 );
					var domCount    = ( domCounts[ key ] !== null && domCounts[ key ] !== undefined ) ? domCounts[ key ] : serverCount;
					var finalCount  = Math.max( serverCount, domCount );
					applyCount( key, finalCount, false );
				} );

				// Base is DOM-independent — take server value.
				applyCount( 'base', h.counts.base, false );

				// Update footer.
				var totalChars = document.getElementById( 'ecomai-kb-total-chars' );
				if ( totalChars ) totalChars.textContent = ( h.total_chars || 0 ).toLocaleString();
				// Hooked-in parts update themselves.
				document.dispatchEvent( new CustomEvent( 'ecomai:kb-health', { detail: h } ) );

				// Update gaps count badge.
				var gapsCountEl = document.getElementById( 'ecomai-kb-gaps-count' );
				if ( gapsCountEl ) gapsCountEl.textContent = gaps.length;

				if ( opts.toast ) {
					toast( 'KB health refreshed (score: ' + h.coverage_score + ').', 'success' );
				}
			} )
			.catch( function( err ) {
				if ( icon ) { icon.style.animation = ''; }
				if ( window.console ) { console.error( '[ECOMAI] KB health refresh failed:', err ); }
				if ( opts.toast ) toast( 'Counts updated from page (network error).', 'success' );
			} );
	}

	// Expose globally so other scripts (admin.js upload handler, etc.) can trigger it.
	window.ecomaiRefreshKbHealth = refreshKbHealth;

	// Refresh button click.
	var healthRefreshBtn = document.getElementById( 'ecomai-kb-health-refresh' );
	if ( healthRefreshBtn ) {
		healthRefreshBtn.addEventListener( 'click', function( e ) {
			e.preventDefault();
			refreshKbHealth( { toast: true } );
		} );
	}

	// Listen for KB-changed events from other code paths (document uploads etc.).
	document.addEventListener( 'ecomai:kb-changed', function() {
		refreshKbHealth();
	} );

	// Auto-save toggle. The admin script is loaded in the footer, so the wiring
	// waits for DOMContentLoaded (or runs at once when the document is ready).
	function initKbAutoSave() {
		if ( typeof window.ecomaiToggleAutoSave === 'function' ) {
			window.ecomaiToggleAutoSave( 'ecomai-kb-wc-sync-enabled', 'ecomai_wc_sync_enabled' );
		}
	}
	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initKbAutoSave );
	} else {
		initKbAutoSave();
	}

	/* =========================================================
	   Base Knowledge auto-save.

	   - A debounced input change (700ms) saves.
	   - blur saves at once and cancels a pending debounce.
	   - The "Save Base Knowledge" button is the manual fallback.
	   - Status indicator: "Saving…" → "✓ Saved" → "⚠ Save failed — retry"
	     (clickable to retry).
	   - Nothing is saved when the value has not changed since the last save.

	   The save itself goes through the button's handler in the admin script
	   (ecomai_save_settings), clicked by script.
	========================================================= */
	function initBaseKnowledgeAutoSave() {
		var textarea = document.getElementById( 'ecomai-base-knowledge' );
		var status   = document.getElementById( 'ecomai-kb-base-status' );
		var saveBtn  = document.getElementById( 'ecomai-save-knowledge-settings' );
		var charEl   = document.getElementById( 'ecomai-base-knowledge-charcount' );
		if ( ! textarea || ! status || ! saveBtn ) return;

		var debounceMs    = 700;
		var debounceTimer = null;
		var inflightSave  = false;
		var lastSavedVal  = textarea.value;
		var pendingSave   = false;

		function setStatus( state, message ) {
			status.classList.remove( 'ecomai-kb-base-status--saving', 'ecomai-kb-base-status--saved', 'ecomai-kb-base-status--failed' );
			if ( state ) status.classList.add( 'ecomai-kb-base-status--' + state );
			status.textContent = message || '';
		}

		function clearStatusSoon( ms ) {
			setTimeout( function() {
				if ( status.classList.contains( 'ecomai-kb-base-status--saved' ) ) {
					setStatus( '', '' );
				}
			}, ms );
		}

		function updateCharCount() {
			if ( ! charEl ) return;
			charEl.textContent = textarea.value.length + ' characters used.';
		}

		function triggerSave() {
			// Skip when nothing has changed since the last successful save —
			// avoids round-trips on blur for a textarea the admin only
			// glanced at.
			if ( textarea.value === lastSavedVal ) {
				if ( debounceTimer ) { clearTimeout( debounceTimer ); debounceTimer = null; }
				return;
			}

			// If a save is already in flight, queue this attempt — when the
			// in-flight save finishes it'll re-check the value and fire again
			// if needed. Prevents two parallel saves stomping each other when
			// admin types fast.
			if ( inflightSave ) {
				pendingSave = true;
				return;
			}

			if ( debounceTimer ) { clearTimeout( debounceTimer ); debounceTimer = null; }

			inflightSave = true;
			setStatus( 'saving', 'Saving…' );

			// Snapshot the value at click time so a save firing during
			// continued typing reflects what the admin had when we clicked.
			var snapshot = textarea.value;

			// Programmatic click on the existing manual save button — this
			// reuses the entire admin.js .ecomai-save-btn flow (FormData build,
			// nonce, action wiring, refreshPreview + ecomai:settings-saved
			// event broadcast). The button label transitions to "Saving…"
			// and back automatically inside that handler.
			saveBtn.click();

			// Listen for the ecomai:settings-saved event to know when the save
			// actually completed. The handler dispatches it on success only,
			// so we set a short fallback timeout to detect failure too.
			var settled  = false;
			var listener = function( ev ) {
				if ( settled ) return;
				settled = true;
				document.removeEventListener( 'ecomai:settings-saved', listener );

				inflightSave = false;
				lastSavedVal = snapshot;
				updateCharCount();
				setStatus( 'saved', '✓ Saved' );
				clearStatusSoon( 1500 );

				// If admin kept typing while save was in flight, fire again
				// for the latest value.
				if ( pendingSave ) {
					pendingSave = false;
					if ( textarea.value !== lastSavedVal ) {
						setTimeout( triggerSave, 50 );
					}
				}
			};

			document.addEventListener( 'ecomai:settings-saved', listener );

			// Fallback: if the event never fires within 8s, treat as failure.
			// Common causes: server returned non-200, network hung, host
			// returned an HTML error page that broke JSON parsing inside
			// initSaveForms's success branch.
			setTimeout( function() {
				if ( settled ) return;
				settled = true;
				document.removeEventListener( 'ecomai:settings-saved', listener );
				inflightSave = false;
				pendingSave  = false;
				setStatus( 'failed', '⚠ Save failed — retry' );
			}, 8000 );
		}

		// Debounced input handler — fires 700ms after admin stops typing.
		textarea.addEventListener( 'input', function() {
			updateCharCount();
			if ( debounceTimer ) clearTimeout( debounceTimer );
			debounceTimer = setTimeout( triggerSave, debounceMs );
			// Show a soft "pending" indicator while typing so admin knows
			// auto-save is armed (clears once the actual save fires).
			if ( ! inflightSave && textarea.value !== lastSavedVal ) {
				setStatus( '', '' );
			}
		} );

		// Blur handler — flush any pending debounced save immediately.
		// Admin tabbing or clicking away signals "I'm done editing for now",
		// so don't make them wait the full 700ms debounce window.
		textarea.addEventListener( 'blur', function() {
			if ( debounceTimer ) {
				clearTimeout( debounceTimer );
				debounceTimer = null;
			}
			triggerSave();
		} );

		// Failed status is clickable to retry.
		status.addEventListener( 'click', function() {
			if ( status.classList.contains( 'ecomai-kb-base-status--failed' ) ) {
				triggerSave();
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initBaseKnowledgeAutoSave );
	} else {
		initBaseKnowledgeAutoSave();
	}

	/* =========================================================
	   Live rebuild of the "Sources in this prompt" lists.

	   The lists are rebuilt from the tables of the page on every
	   `ecomai:kb-changed` event (sent by every add/edit/delete handler through
	   notifyKbChanged()) and on `ecomai:settings-saved`. Base Knowledge presence
	   is read from the textarea's current value. No request is made.
	========================================================= */
	var KB_SOURCE_CATS = [
		{ key: 'base',      icon: '\u{1F4DA}', label: <?php echo wp_json_encode( __( 'Base Knowledge',     'neoadaptive-ai-support' ) ); ?> },
		{ key: 'snippets',  icon: '\u{2702}\u{FE0F}',  label: <?php echo wp_json_encode( __( 'Knowledge Snippets', 'neoadaptive-ai-support' ) ); ?> },
		{ key: 'documents', icon: '\u{1F4C1}', label: <?php echo wp_json_encode( __( 'PDF Reference Documents', 'neoadaptive-ai-support' ) ); ?> }
	];
	KB_EXTRA_SOURCES.forEach( function( src ) {
		KB_SOURCE_CATS.push( { key: src.key, icon: escHtml( src.icon ), label: src.label } );
	} );
	var KB_I18N = {
		header:   <?php echo wp_json_encode( __( 'Sources in this prompt', 'neoadaptive-ai-support' ) ); ?>,
		untitled: <?php echo wp_json_encode( __( '(untitled)',                'neoadaptive-ai-support' ) ); ?>,
		sourceSingular: <?php echo wp_json_encode( /* translators: %d: number */ __( '%d source',  'neoadaptive-ai-support' ) ); ?>,
		sourcePlural:   <?php echo wp_json_encode( /* translators: %d: number */ __( '%d sources', 'neoadaptive-ai-support' ) ); ?>,
		charsLabel:     <?php echo wp_json_encode( /* translators: %d: number */ __( '%d chars',   'neoadaptive-ai-support' ) ); ?>,
		sizeKbLabel:    <?php echo wp_json_encode( /* translators: %s: text */ __( '%s KB',      'neoadaptive-ai-support' ) ); ?>
	};

	function escHtml( s ) {
		var d = document.createElement( 'div' );
		d.textContent = ( s == null ) ? '' : String( s );
		return d.innerHTML.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
	}

	/**
	 * Walk a tbody, return list of { title, meta, row } for every entry
	 * row (rows with a [data-id] attribute). Title is read from the first
	 * <strong> inside the row (every KB table renders title that way)
	 * with a fallback to the first <td>'s text content.
	 *
	  * Per-item meta: character count for items with content
	  * (data-source-chars), file size in KB for stored documents
	  * (data-source-size-kb). A row without either attribute gets no suffix.
	 */
	function readKbRows( tbodyId ) {
		var tbody = document.getElementById( tbodyId );
		if ( ! tbody ) return [];
		var rows = tbody.querySelectorAll( 'tr[data-id]' );
		var out = [];
		rows.forEach( function( tr ) {
			var titleEl = tr.querySelector( 'td strong' );
			var title = titleEl ? titleEl.textContent : ( tr.cells[ 0 ] ? tr.cells[ 0 ].textContent : '' );

			var meta = '';
			if ( tr.dataset.sourceSizeKb !== undefined && parseFloat( tr.dataset.sourceSizeKb ) > 0 ) {
				// Documents — format with one decimal place for sub-1000-KB
				// files (matches the table column "131.2 KB").
				var kb = parseFloat( tr.dataset.sourceSizeKb );
				meta = KB_I18N.sizeKbLabel.replace( '%s', kb.toFixed( 1 ) );
			} else if ( tr.dataset.sourceChars !== undefined ) {
				var chars = parseInt( tr.dataset.sourceChars, 10 );
				if ( chars > 0 ) {
					// Use locale formatting on the number for thousands
					// separators (matches PHP's number_format_i18n).
					meta = KB_I18N.charsLabel.replace( '%d', chars.toLocaleString() );
				}
			}

			out.push( {
				title: ( title || '' ).trim() || KB_I18N.untitled,
				meta:  meta,
				row:   tr
			} );
		} );
		return out;
	}

	// Another script can leave a row out of one pane (preventDefault on the event).
	function rowIncluded( tr, pane ) {
		return document.dispatchEvent( new CustomEvent( 'ecomai:kb-source-row', { cancelable: true, detail: { row: tr, pane: pane } } ) );
	}

	function buildSourcesBundle( pane ) {
		var baseTextarea = document.getElementById( 'ecomai-base-knowledge' );
		var baseText = baseTextarea ? baseTextarea.value : '';
		var bundle = {
			base: {
				has:   baseText.trim().length > 0,
				chars: baseText.length
			},
			snippets:  [],
			documents: []
		};
		var tables = {
			snippets:  'ecomai-snippets-tbody',
			documents: 'ecomai-documents-tbody'
		};
		KB_EXTRA_SOURCES.forEach( function( src ) {
			bundle[ src.key ] = [];
			if ( src.tbody ) tables[ src.key ] = src.tbody;
		} );
		Object.keys( tables ).forEach( function( cat ) {
			readKbRows( tables[ cat ] ).forEach( function( row ) {
				if ( rowIncluded( row.row, pane ) ) {
					bundle[ cat ].push( { title: row.title, meta: row.meta } );
				}
			} );
		} );
		return bundle;
	}

	function renderSourcesHtml( bundle ) {
		var totalEntries = bundle.base.has ? 1 : 0;
		KB_SOURCE_CATS.forEach( function( cat ) {
			if ( cat.key !== 'base' ) totalEntries += ( bundle[ cat.key ] || [] ).length;
		} );
		var totalLabel = ( totalEntries === 1 ? KB_I18N.sourceSingular : KB_I18N.sourcePlural ).replace( '%d', totalEntries );

		var rowsHtml = KB_SOURCE_CATS.map( function( cat ) {
			var countHtml;
			if ( cat.key === 'base' ) {
				if ( bundle.base.has ) {
					countHtml = '<span class="ecomai-kb-sources-cat-count">' + escHtml( KB_I18N.charsLabel.replace( '%d', bundle.base.chars ) ) + '</span>';
				} else {
					countHtml = '<span class="ecomai-kb-sources-cat-count ecomai-kb-sources-empty">—</span>';
				}
			} else {
				var n = ( bundle[ cat.key ] || [] ).length;
				if ( n > 0 ) {
					countHtml = '<span class="ecomai-kb-sources-cat-count">' + n + '</span>';
				} else {
					countHtml = '<span class="ecomai-kb-sources-cat-count ecomai-kb-sources-empty">—</span>';
				}
			}

			var titlesHtml = '';
			if ( cat.key !== 'base' && ( bundle[ cat.key ] || [] ).length ) {
				// Each item is { title, meta }. The title is drawn with an optional meta
				// suffix, in the same format as the server render.
				titlesHtml = '<ul class="ecomai-kb-sources-titles">'
					+ bundle[ cat.key ].map( function( item ) {
						var titleHtml = '<span class="ecomai-kb-sources-item-title">' + escHtml( item.title ) + '</span>';
						var metaHtml = item.meta
							? '<span class="ecomai-kb-sources-item-meta">' + escHtml( item.meta ) + '</span>'
							: '';
						return '<li>' + titleHtml + metaHtml + '</li>';
					} ).join( '' )
					+ '</ul>';
			}

			return '<li class="ecomai-kb-sources-category">'
				+ '<div class="ecomai-kb-sources-cat-row">'
				+ '<span class="ecomai-kb-sources-cat-icon">' + cat.icon + '</span>'
				+ '<span class="ecomai-kb-sources-cat-label">' + escHtml( cat.label ) + '</span>'
				+ countHtml
				+ '</div>'
				+ titlesHtml
				+ '</li>';
		} ).join( '' );

		return '<div class="ecomai-kb-sources-block">'
			+ '<div class="ecomai-kb-sources-header">'
			+ '<strong>' + escHtml( KB_I18N.header ) + '</strong>'
			+ '<span class="ecomai-kb-sources-total">' + escHtml( totalLabel ) + '</span>'
			+ '</div>'
			+ '<ul class="ecomai-kb-sources-categories">' + rowsHtml + '</ul>'
			+ '</div>';
	}

	function rebuildKbSourcesLists() {
		var panes = document.querySelectorAll( '.ecomai-kb-preview-pane' );
		if ( ! panes.length ) return;
		panes.forEach( function( pane ) {
			var existing = pane.querySelector( '.ecomai-kb-sources-block' );
			if ( ! existing ) return;
			var bundle = buildSourcesBundle( pane );
			existing.outerHTML = renderSourcesHtml( bundle );
		} );
	}

	// Hook onto the existing notifyKbChanged event (every add/edit/
	// delete handler dispatches it). Also rebuild on settings-saved
	// (covers the Base Knowledge auto-save / manual save path —
	// changes to the textarea content count as a KB change too).
	document.addEventListener( 'ecomai:kb-changed',     rebuildKbSourcesLists );
	document.addEventListener( 'ecomai:settings-saved', rebuildKbSourcesLists );

	/* =========================================================
	   Knowledge Base Guide modal.

	   Static markup. The launch button opens it; the X button, the
	   "Got it" button, a click outside the box and the Esc key close
	   it. A click on a link of the sticky table of contents scrolls
	   to the target section.
	========================================================= */
	function initKbDocsModal() {
		var launchBtn = document.getElementById( 'ecomai-kb-docs-launch-btn' );
		var modal     = document.getElementById( 'ecomai-kb-docs-modal' );
		if ( ! launchBtn || ! modal ) return;

		var closeBtn = document.getElementById( 'ecomai-kb-docs-modal-close' );
		var doneBtn  = document.getElementById( 'ecomai-kb-docs-modal-done' );
		var body     = modal.querySelector( '.ecomai-modal-body' );

		function openModal() {
			modal.style.display = 'flex';
			// Reset scroll position to the top so the TOC is the
			// first thing the admin sees on every open.
			if ( body ) body.scrollTop = 0;
		}
		function closeModal() {
			modal.style.display = 'none';
		}

		launchBtn.addEventListener( 'click', openModal );
		if ( closeBtn ) closeBtn.addEventListener( 'click', closeModal );
		if ( doneBtn )  doneBtn.addEventListener( 'click', closeModal );

		// Click outside the inner .ecomai-modal box dismisses.
		modal.addEventListener( 'click', function( e ) {
			if ( e.target === modal ) closeModal();
		} );

		// Esc dismisses.
		document.addEventListener( 'keydown', function( e ) {
			if ( e.key === 'Escape' && modal.style.display === 'flex' ) {
				closeModal();
			}
		} );

		// Smooth-scroll TOC anchors. Native anchor jump would work but
		// would skip past the section header due to the sticky TOC's
		// height; CSS `scroll-margin-top: 80px` on each section
		// accounts for that during smooth-scroll. Intercepting the
		// click also lets us scroll the modal body specifically
		// rather than the whole page.
		var tocLinks = modal.querySelectorAll( '.ecomai-kb-docs-toc__list a' );
		tocLinks.forEach( function( link ) {
			link.addEventListener( 'click', function( e ) {
				e.preventDefault();
				var targetId = link.getAttribute( 'href' );
				if ( ! targetId ) return;
				var target = modal.querySelector( targetId );
				if ( ! target || ! body ) return;
				// Compute target's offset relative to body's scroll
				// container, accounting for the sticky TOC height.
				var toc = modal.querySelector( '.ecomai-kb-docs-toc' );
				var tocHeight = toc ? toc.offsetHeight : 0;
				var targetTop = target.offsetTop - body.offsetTop - tocHeight - 12;
				body.scrollTo( { top: Math.max( 0, targetTop ), behavior: 'smooth' } );
			} );
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initKbDocsModal );
	} else {
		initKbDocsModal();
	}

	/* =========================================================
	   Starter snippet templates buttons.

	   "Install starter snippets" and "Restore default snippets" in the
	   Snippets card header: confirmation, loading state, request, toast,
	   then the snippet table and the KB Health counts are refreshed.

	   Install adds the templates that are not installed yet. Restore removes
	   every snippet that has a template_id (the admin's own snippets are kept)
	   and installs the templates again.

	   On success `ecomai:kb-changed` is sent and window.ecomaiKbReloadSnippets
	   refreshes the table.
	========================================================= */
	function initKbTemplatesButtons() {
		var installBtn = document.getElementById( 'ecomai-kb-install-templates' );
		var restoreBtn = document.getElementById( 'ecomai-kb-restore-templates' );
		// "+ Add Snippet" button of the Snippets card header: scrolls to the Add
		// Snippet form card below, expands it, stores the expanded state in
		// localStorage and focuses the title input.
		var addSnippetBtn = document.getElementById( 'ecomai-kb-add-snippet-btn' );
		if ( ! installBtn && ! restoreBtn && ! addSnippetBtn ) return;

		// AJAX nonce + URL — read once. ECOMAI_Admin is the canonical localized
		// JS object for admin AJAX (set in admin.js's wp_localize_script).
		function getNonce() { return ( window.ECOMAI_Admin && ECOMAI_Admin.nonce ) || ''; }
		function getAjaxUrl() { return ( window.ECOMAI_Admin && ECOMAI_Admin.ajax_url ) || ( window.ajaxurl || '' ); }

		// Helpers, with defensive fallbacks.
		function showToast( msg, type ) {
			if ( typeof window.ecomaiShowToast === 'function' ) {
				window.ecomaiShowToast( msg, type || 'info' );
			} else {
				/* eslint-disable no-alert */
				alert( msg );
			}
		}
		function ajaxPost( body ) {
			var fd = new FormData();
			Object.keys( body ).forEach( function( k ) { fd.append( k, body[ k ] ); } );
			return fetch( getAjaxUrl(), { method: 'POST', body: fd, credentials: 'same-origin' } )
				.then( function( r ) { return r.json(); } );
		}
		// The table reload is awaited before `ecomai:kb-changed` is sent, so
		// refreshKbHealth() reads the new rows. The Snippets section is then
		// expanded (state stored in `ecomai_collapse_state`) and scrolled to.
		async function refreshUI() {
			// 1. Refresh the snippet table from the server. AWAIT the
			//    Promise so the DOM is in its post-install state before
			//    the count refresh below. Falls back to a page reload if
			//    the helper isn't loaded (admin.js race).
			if ( typeof window.ecomaiKbReloadSnippets === 'function' ) {
				try {
					await window.ecomaiKbReloadSnippets();
				} catch ( e ) {
					/* If the reload AJAX fails, fall through — the rest
					   of the refresh still does what it can client-side. */
				}
			} else {
				window.location.reload();
				return;
			}

			// 2. Expand the Snippets section and store that state
			//    (`ecomai_collapse_state` in localStorage).
			var section = document.getElementById( 'ecomai-kb-section-snippets' );
			if ( section && section.classList.contains( 'ecomai-collapsed' ) ) {
				section.classList.remove( 'ecomai-collapsed' );
				try {
					var lsState = JSON.parse( localStorage.getItem( 'ecomai_collapse_state' ) || '{}' );
					lsState[ 'ecomai-kb-section-snippets' ] = false;
					localStorage.setItem( 'ecomai_collapse_state', JSON.stringify( lsState ) );
				} catch ( e ) { /* localStorage unavailable — class change still works for live page */ }
			}

			// 3. Smooth-scroll the section into view so the freshly-
			//    installed table is visible without admin needing to
			//    hunt for it. block:'start' lands the card header near
			//    the viewport top.
			if ( section ) {
				section.scrollIntoView( { behavior: 'smooth', block: 'start' } );
			}

			// 4. Notify the KB Health and Sources list rebuild paths. Sent last,
			//    after the await, so refreshKbHealth() reads the new rows.
			document.dispatchEvent( new CustomEvent( 'ecomai:kb-changed' ) );
		}

		function fireInstallAjax( btn, restoreLabel ) {
			btn.disabled = true;
			ajaxPost({ action: 'ecomai_kb_install_missing_templates', nonce: getNonce() }).then( function( res ) {
				btn.disabled = false;
				if ( typeof restoreLabel === 'function' ) restoreLabel();
				if ( res && res.success ) {
					refreshUI();
					showToast( ( res.data && res.data.message ) || <?php echo wp_json_encode( __( 'Starter snippets installed.', 'neoadaptive-ai-support' ) ); ?>, 'success' );
				} else {
					showToast( ( res && res.data && res.data.message ) || <?php echo wp_json_encode( __( 'Failed to install starter snippets.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
				}
			}).catch( function() {
				btn.disabled = false;
				if ( typeof restoreLabel === 'function' ) restoreLabel();
				showToast( <?php echo wp_json_encode( __( 'Network error.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
			});
		}

		function fireRestoreAjax( btn, restoreLabel ) {
			btn.disabled = true;
			ajaxPost({ action: 'ecomai_kb_restore_default_templates', nonce: getNonce() }).then( function( res ) {
				btn.disabled = false;
				if ( typeof restoreLabel === 'function' ) restoreLabel();
				if ( res && res.success ) {
					refreshUI();
					showToast( ( res.data && res.data.message ) || <?php echo wp_json_encode( __( 'Default snippets restored.', 'neoadaptive-ai-support' ) ); ?>, 'success' );
				} else {
					showToast( ( res && res.data && res.data.message ) || <?php echo wp_json_encode( __( 'Failed to restore default snippets.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
				}
			}).catch( function() {
				btn.disabled = false;
				if ( typeof restoreLabel === 'function' ) restoreLabel();
				showToast( <?php echo wp_json_encode( __( 'Network error.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
			});
		}

		if ( installBtn ) {
			installBtn.addEventListener( 'click', async function() {
				// Defensive fallback to native confirm if the v2.5.x
				// branded ecomaiConfirm helper hasn't loaded.
				var confirmFn = ( typeof window.ecomaiConfirm === 'function' )
					? window.ecomaiConfirm
					: function( title, body ) { return Promise.resolve( window.confirm( title + '\n\n' + body ) ); };
				var ok = await confirmFn(
					<?php echo wp_json_encode( __( 'Install Starter Snippets', 'neoadaptive-ai-support' ) ); ?>,
					<?php echo wp_json_encode( __( 'This will install pre-written starter snippets covering common e-commerce topics (shipping, returns, warranty, payment, etc.). Each snippet contains __REPLACE_ME_*__ placeholders that you must replace before the snippet is used in AI replies — snippets that still contain placeholders are ignored, so customers never see placeholder text. Already-installed snippets are skipped. Your own snippets are not touched. Continue?', 'neoadaptive-ai-support' ) ); ?>,
					<?php echo wp_json_encode( __( 'Install Snippets', 'neoadaptive-ai-support' ) ); ?>,
					'info'
				);
				if ( ! ok ) return;
				var origText = installBtn.textContent;
				installBtn.textContent = <?php echo wp_json_encode( __( 'Installing…', 'neoadaptive-ai-support' ) ); ?>;
				fireInstallAjax( installBtn, function() {
					installBtn.textContent = origText;
				});
			});
		}

		if ( restoreBtn ) {
			restoreBtn.addEventListener( 'click', async function() {
				var confirmFn = ( typeof window.ecomaiConfirm === 'function' )
					? window.ecomaiConfirm
					: function( title, body ) { return Promise.resolve( window.confirm( title + '\n\n' + body ) ); };
				var ok = await confirmFn(
					<?php echo wp_json_encode( __( 'Restore Default Snippets', 'neoadaptive-ai-support' ) ); ?>,
					<?php echo wp_json_encode( __( 'This will DELETE every starter snippet currently in your knowledge base — including any you have customized — and reinstall the 10 shipped templates fresh. Your custom snippets (ones you authored from scratch, not from a template) are NOT touched. Each reinstalled snippet will need to be customized again to replace the __REPLACE_ME_*__ placeholders. This action cannot be undone. Continue?', 'neoadaptive-ai-support' ) ); ?>,
					<?php echo wp_json_encode( __( 'Delete & Restore Defaults', 'neoadaptive-ai-support' ) ); ?>,
					'danger'
				);
				if ( ! ok ) return;
				var origText = restoreBtn.textContent;
				restoreBtn.textContent = <?php echo wp_json_encode( __( 'Restoring…', 'neoadaptive-ai-support' ) ); ?>;
				fireRestoreAjax( restoreBtn, function() {
					restoreBtn.textContent = origText;
				});
			});
		}

		// "+ Add Snippet" click handler: scrolls to and expands the Add Snippet form
		// card below this card (state stored in `ecomai_collapse_state`), then
		// focuses the title input.
		if ( addSnippetBtn ) {
			addSnippetBtn.addEventListener( 'click', function() {
				var formCard = document.getElementById( 'ecomai-kb-section-addsnippet' );
				if ( ! formCard ) return;

				// Auto-expand if currently collapsed.
				if ( formCard.classList.contains( 'ecomai-collapsed' ) ) {
					formCard.classList.remove( 'ecomai-collapsed' );
					try {
						var lsState = JSON.parse( localStorage.getItem( 'ecomai_collapse_state' ) || '{}' );
						lsState[ 'ecomai-kb-section-addsnippet' ] = false;
						localStorage.setItem( 'ecomai_collapse_state', JSON.stringify( lsState ) );
					} catch ( e ) { /* localStorage unavailable — class change still works for live page */ }
				}

				// Smooth-scroll the form card into view.
				formCard.scrollIntoView( { behavior: 'smooth', block: 'start' } );

				// Focus the title input AFTER the scroll lands. 400ms matches
				// the smooth-scroll duration on most browsers — focusing
				// earlier triggers an unwanted second scroll (the focus
				// call itself scrolls to bring the input into view, which
				// fights the in-progress smooth-scroll). preventScroll:true
				// belt-and-braces.
				setTimeout( function() {
					var titleInput = document.getElementById( 'ecomai-snippet-title' );
					if ( titleInput ) {
						titleInput.focus( { preventScroll: true } );
					}
				}, 400 );
			});
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initKbTemplatesButtons );
	} else {
		initKbTemplatesButtons();
	}

	/* =========================================================
	   Quick-Start banner click wiring.

	   The banner is drawn only while the knowledge base is empty. Each
	   action button:
	     1. scrolls to its target card (data-target-card="…");
	     2. removes `ecomai-collapsed` from that card;
	     3. stores the expanded state in `ecomai_collapse_state`
	        (localStorage);
	     4. focuses the field named in data-focus-input, when set.
	   The "Learn more" link clicks the launch button of the Knowledge
	   Base Guide.
	========================================================= */
	function initKbQuickStartBanner() {
		var banner = document.querySelector( '.ecomai-kb-quickstart-banner' );
		if ( ! banner ) return; // not rendered (KB is non-empty)

		// Helper: persist a card's collapse state to localStorage so
		// the v2.8.x restoreCollapseStates path on the next page load
		// keeps it expanded. Uses the same `ecomai_collapse_state` key +
		// shape that admin.js writes/reads.
		function setCardCollapsed( cardId, collapsed ) {
			try {
				var state = JSON.parse( localStorage.getItem( 'ecomai_collapse_state' ) || '{}' );
				state[ cardId ] = !! collapsed;
				localStorage.setItem( 'ecomai_collapse_state', JSON.stringify( state ) );
			} catch ( e ) { /* localStorage unavailable — class change still works for the live page */ }
		}

		var buttons = banner.querySelectorAll( '.ecomai-kb-quickstart-btn' );
		buttons.forEach( function( btn ) {
			btn.addEventListener( 'click', function() {
				var cardId    = btn.dataset.targetCard || '';
				var focusId   = btn.dataset.focusInput || '';
				if ( ! cardId ) return;

				var card = document.getElementById( cardId );
				if ( ! card ) return;

				// Expand the card (KB cards default to collapsed).
				if ( card.classList.contains( 'ecomai-collapsed' ) ) {
					card.classList.remove( 'ecomai-collapsed' );
					setCardCollapsed( cardId, false );
				}

				// Smooth-scroll to the card. `block: 'start'` lands the
				// card header near the viewport top; the WP admin bar
				// occupies ~32px so we don't need extra offset math.
				card.scrollIntoView( { behavior: 'smooth', block: 'start' } );

				// Focus the target input AFTER the scroll lands. 400ms
				// matches the smooth-scroll duration on most browsers
				// — focusing earlier triggers an unwanted second scroll
				// (the focus call itself scrolls to bring the input
				// into view, which fights the in-progress smooth-scroll).
				if ( focusId ) {
					setTimeout( function() {
						var input = document.getElementById( focusId );
						if ( input ) {
							input.focus( { preventScroll: true } );
						}
					}, 400 );
				}
			} );
		} );

		// "Learn more" link → open the H1 KB Guide modal.
		var learnMore = document.getElementById( 'ecomai-kb-quickstart-learn-more' );
		if ( learnMore ) {
			learnMore.addEventListener( 'click', function( e ) {
				e.preventDefault();
				var docsLaunchBtn = document.getElementById( 'ecomai-kb-docs-launch-btn' );
				if ( docsLaunchBtn ) docsLaunchBtn.click();
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initKbQuickStartBanner );
	} else {
		initKbQuickStartBanner();
	}

	// =========================================================================
	// Snippet table search/filter
	// =========================================================================
	// Client-side filter on the snippets <tbody>: a row is hidden when neither
	// its title nor its preview text contains the query (case-insensitive).
	// The filter is applied again after `ecomai:kb-changed`, through
	// applyCurrentFilter(). The search bar is drawn only when there are 5
	// snippets or more, so the init function checks that the input exists.
	function initSnippetSearch() {
		var input    = document.getElementById( 'ecomai-snippets-search' );
		var clearBtn = document.getElementById( 'ecomai-snippets-search-clear' );
		var countEl  = document.getElementById( 'ecomai-snippets-search-count' );
		if ( ! input ) return; // Search bar not rendered (count < 5).

		var emptySearchRow = document.getElementById( 'ecomai-snippets-empty-search' );
		var emptyRow       = document.getElementById( 'ecomai-snippets-empty' );
		var tbody          = document.getElementById( 'ecomai-snippets-tbody' );
		if ( ! tbody ) return;

		function applyCurrentFilter() {
			var q = ( input.value || '' ).trim().toLowerCase();
			var rows = tbody.querySelectorAll( 'tr[data-id]' );
			var matched = 0, total = rows.length;

			rows.forEach( function( row ) {
				if ( q === '' ) {
					row.style.display = '';
					matched++;
					return;
				}
				var titleEl   = row.querySelector( 'td:first-child strong' );
				var previewEl = row.querySelector( 'td.ecomai-text-muted' );
				var title     = titleEl   ? titleEl.textContent.toLowerCase()   : '';
				var preview   = previewEl ? previewEl.textContent.toLowerCase() : '';
				var hit = ( title.indexOf( q ) !== -1 ) || ( preview.indexOf( q ) !== -1 );
				if ( hit ) {
					row.style.display = '';
					matched++;
				} else {
					row.style.display = 'none';
				}
			} );

			// Toggle Clear (✕) button visibility.
			if ( clearBtn ) {
				if ( q === '' ) clearBtn.setAttribute( 'hidden', '' );
				else            clearBtn.removeAttribute( 'hidden' );
			}

			// Toggle "no matches" empty row.
			if ( emptySearchRow ) {
				if ( q !== '' && matched === 0 && total > 0 ) {
					emptySearchRow.classList.add( 'is-visible' );
				} else {
					emptySearchRow.classList.remove( 'is-visible' );
				}
			}

			// Hide the "no snippets yet" row when filtering an empty
			// table, otherwise it'd show alongside the no-matches row.
			if ( emptyRow ) {
				emptyRow.style.display = ( q === '' ) ? '' : 'none';
			}

			// Update match count chip.
			if ( countEl ) {
				if ( q === '' ) {
					countEl.setAttribute( 'hidden', '' );
					countEl.textContent = '';
				} else {
					countEl.removeAttribute( 'hidden' );
					countEl.textContent = matched + ' / ' + total;
				}
			}
		}

		// Live filter on every keystroke. `input` event covers paste,
		// autofill, voice-input, etc. — broader than `keyup`.
		input.addEventListener( 'input', applyCurrentFilter );

		// Clear button.
		if ( clearBtn ) {
			clearBtn.addEventListener( 'click', function() {
				input.value = '';
				applyCurrentFilter();
				input.focus();
			} );
		}

		// Re-apply after KB-changed events (snippet save/delete/install
		// rebuilds the tbody via admin.js reloadSnippets() — the new rows
		// won't have display:none until we re-filter against them).
		document.addEventListener( 'ecomai:kb-changed', applyCurrentFilter );

		// Initial pass — handles the case where the browser auto-restored
		// a previous search value on page reload (some browsers persist
		// type=search input contents).
		applyCurrentFilter();
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initSnippetSearch );
	} else {
		initSnippetSearch();
	}

	/* =========================================================
	   Test My Knowledge: Run test → AJAX ecomai_kb_test_question → reply, stats.
	   Nothing is saved on the server.
	  ========================================================= */
	function initKbTestSimulator() {
		var card = document.getElementById( 'ecomai-kb-section-test' );
		if ( ! card ) return;

		var questionEl = document.getElementById( 'ecomai-kb-test-question' );
		var runBtn     = document.getElementById( 'ecomai-kb-test-run-btn' );
		var statusEl   = document.getElementById( 'ecomai-kb-test-status' );
		var resultEl   = document.getElementById( 'ecomai-kb-test-result' );
		var bubbleEl   = document.getElementById( 'ecomai-kb-test-result-bubble' );
		var metaEl     = document.getElementById( 'ecomai-kb-test-result-meta' );
		var statsEl    = document.getElementById( 'ecomai-kb-test-result-stats' );
		var emptyEl    = document.getElementById( 'ecomai-kb-test-empty' );
		var pageEl     = document.getElementById( 'ecomai-kb-test-page-type' );

		if ( ! runBtn || ! questionEl ) return;

		// Local escape helpers.
		var _esc = function( s ) {
			var d = document.createElement( 'div' );
			d.textContent = ( s == null ) ? '' : String( s );
			return d.innerHTML.replace( /"/g, '&quot;' ).replace( /'/g, '&#39;' );
		};
		var _escA = function( s ) {
			return ( s == null ? '' : String( s ) )
				.replace( /&/g, '&amp;' )
				.replace( /"/g, '&quot;' )
				.replace( /'/g, '&#39;' )
				.replace( /</g, '&lt;' )
				.replace( />/g, '&gt;' );
		};

		// Tiny markdown renderer for the AI reply — handles **bold**,
		// *italic*, `code`, and [text](url) links. Leaves the rest as
		// plain text. The `<pre style="white-space:pre-wrap">` parent
		// preserves line breaks so we don't need explicit `<br>` either.
		function renderMarkdown( text ) {
			if ( ! text ) return '';
			var html = _esc( text );
			// Code spans first (so other patterns don't eat them).
			html = html.replace( /`([^`]+)`/g, '<code>$1</code>' );
			// Bold (must come before italic so **a** doesn't match as italic).
			html = html.replace( /\*\*([^*]+)\*\*/g, '<strong>$1</strong>' );
			// Italic (single asterisks).
			html = html.replace( /\*([^*]+)\*/g, '<em>$1</em>' );
			// Links [text](url) — only http/https schemes for safety.
			html = html.replace( /\[([^\]]+)\]\((https?:\/\/[^\s)]+)\)/g, function( _m, txt, url ) {
				return '<a href="' + _escA( url ) + '" target="_blank" rel="noopener noreferrer">' + txt + '</a>';
			} );
			return html;
		}

		function setStatus( text, variant ) {
			if ( ! statusEl ) return;
			statusEl.textContent = text || '';
			statusEl.classList.remove( 'ecomai-kb-test-status--running', 'ecomai-kb-test-status--success', 'ecomai-kb-test-status--error' );
			if ( variant ) statusEl.classList.add( 'ecomai-kb-test-status--' + variant );
		}

		function getNonce() {
			return ( window.ECOMAI_Admin && window.ECOMAI_Admin.nonce ) || '';
		}
		function getAjaxUrl() {
			return ( window.ECOMAI_Admin && window.ECOMAI_Admin.ajax_url ) || ( window.ajaxurl || '' );
		}

		runBtn.addEventListener( 'click', function() {
			var question = ( questionEl.value || '' ).trim();
			if ( ! question ) {
				setStatus( <?php echo wp_json_encode( __( 'Please enter a question first.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
				questionEl.focus();
				return;
			}

			var pageType = ( pageEl && pageEl.value ) || 'general';

			runBtn.disabled = true;
			setStatus( <?php echo wp_json_encode( __( 'Asking the AI…', 'neoadaptive-ai-support' ) ); ?>, 'running' );

			var body = new FormData();
			body.append( 'action', 'ecomai_kb_test_question' );
			body.append( 'nonce', getNonce() );
			body.append( 'question', question );
			body.append( 'page_type', pageType );
			// Another script can add fields to the request (event detail.body).
			document.dispatchEvent( new CustomEvent( 'ecomai:kb-test-request', { detail: { body: body } } ) );

			fetch( getAjaxUrl(), {
				method: 'POST',
				credentials: 'same-origin',
				body: body
			} )
				.then( function( r ) {
					return r.text().then( function( text ) {
						return { status: r.status, text: text };
					} );
				} )
				.then( function( payload ) {
					runBtn.disabled = false;
					// Detect WP nonce-failure shape (status 403 + body "-1").
					if ( payload.status === 403 || ( payload.text || '' ).trim() === '-1' ) {
						setStatus( <?php echo wp_json_encode( __( 'Your session may have expired. Please reload the page (F5) and try again.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
						return;
					}
					var res;
					try {
						res = JSON.parse( payload.text );
					} catch ( parseErr ) {
						setStatus( <?php echo wp_json_encode( __( 'Server returned an unexpected response.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
						return;
					}
					if ( ! res || ! res.success ) {
						var msg = ( res && res.data && res.data.message )
							? res.data.message
							: <?php echo wp_json_encode( __( 'Test failed.', 'neoadaptive-ai-support' ) ); ?>;
						setStatus( msg, 'error' );
						return;
					}

					var d = res.data || {};
					var reply = d.reply || '';

					// Render the reply with markdown.
					if ( bubbleEl ) {
						bubbleEl.innerHTML = renderMarkdown( reply );
					}

					// Stats line.
					if ( statsEl ) {
						var statsHtml = '';
						if ( d.model )         statsHtml += '<span><strong><?php echo esc_js( __( 'Model:', 'neoadaptive-ai-support' ) ); ?></strong> ' + _esc( d.model ) + '</span>';
						if ( d.prompt_chars )  statsHtml += '<span><strong><?php echo esc_js( __( 'Prompt:', 'neoadaptive-ai-support' ) ); ?></strong> ' + Number( d.prompt_chars ).toLocaleString() + ' chars (~' + Number( d.prompt_tokens || 0 ).toLocaleString() + ' tokens)</span>';
						if ( d.elapsed_ms )    statsHtml += '<span><strong><?php echo esc_js( __( 'Time:', 'neoadaptive-ai-support' ) ); ?></strong> ' + d.elapsed_ms + ' ms</span>';
						statsEl.innerHTML = statsHtml;
					}

					// Reveal result, hide empty state.
					if ( resultEl ) resultEl.removeAttribute( 'hidden' );
					if ( emptyEl )  emptyEl.style.display = 'none';

					setStatus( <?php echo wp_json_encode( __( 'Done.', 'neoadaptive-ai-support' ) ); ?>, 'success' );
					document.dispatchEvent( new CustomEvent( 'ecomai:kb-test-result', { detail: { data: d, stats: statsEl, bubble: bubbleEl, status: statusEl } } ) );

					// Auto-clear status after 4 seconds.
					setTimeout( function() {
						if ( statusEl && statusEl.classList.contains( 'ecomai-kb-test-status--success' ) ) {
							setStatus( '', '' );
						}
					}, 4000 );
				} )
				.catch( function( err ) {
					runBtn.disabled = false;
					setStatus( <?php echo wp_json_encode( __( 'Network error — please try again.', 'neoadaptive-ai-support' ) ); ?>, 'error' );
					if ( window.console && console.error ) {
						console.error( '[ECOMAI KB Test] Network/parse error:', err );
					}
				} );
		} );

		// Submit on Cmd/Ctrl+Enter inside the question textarea.
		questionEl.addEventListener( 'keydown', function( e ) {
			if ( ( e.metaKey || e.ctrlKey ) && e.key === 'Enter' ) {
				e.preventDefault();
				runBtn.click();
			}
		} );
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initKbTestSimulator );
	} else {
		initKbTestSimulator();
	}
} )();

/**
  * Site Content Sync handlers.
  *
  * Wires the settings card (master toggle, post-type checklist, threshold,
  * Save / Sync now buttons) and the per-row table actions (mode dropdown,
  * include toggle, refresh, remove). Row actions update the screen first and
  * revert on failure.
 */
( function () {
	'use strict';

	function getNonce() {
		return ( window.ECOMAI_Admin && window.ECOMAI_Admin.nonce ) ? window.ECOMAI_Admin.nonce : '';
	}
	function getAjaxUrl() {
		// The localized property is ajax_url (it was read as ajaxUrl, so the static fallback was always used).
		return ( window.ECOMAI_Admin && window.ECOMAI_Admin.ajax_url ) || window.ajaxurl || <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>;
	}
	function toast( msg, type ) {
		if ( typeof window.ecomaiShowToast === 'function' ) {
			window.ecomaiShowToast( msg, type || 'success' );
			return;
		}
		alert( msg );
	}

	function initSitePagesSync() {
		var section = document.getElementById( 'ecomai-kb-section-pages' );
		if ( ! section ) return;

		var enabledToggle = document.getElementById( 'ecomai-pages-sync-enabled' );
		var statusText    = section.querySelector( '.ecomai-pages-sync-status-text' );
		var saveBtn       = document.getElementById( 'ecomai-pages-save-settings-btn' );
		var syncNowBtn    = document.getElementById( 'ecomai-pages-sync-now-btn' );
		var maxCharsInput = document.getElementById( 'ecomai-pages-max-chars' );
		var lastRunEl     = document.getElementById( 'ecomai-pages-last-run' );
		var tbody         = document.getElementById( 'ecomai-pages-tbody' );

		var activeLabel   = '<span style="color:#10b981;font-size:16px;">🟢</span> <span style="color:#10b981;"><?php echo esc_js( __( 'On', 'neoadaptive-ai-support' ) ); ?></span>';
		var inactiveLabel = '<span style="color:#ef4444;font-size:16px;">🔴</span> <span style="color:#ef4444;"><?php echo esc_js( __( 'Off', 'neoadaptive-ai-support' ) ); ?></span>';

		// Master toggle — flip status label on change. The actual save
		// happens via the explicit Save Settings button so the admin can
		// review the post-type checklist at the same time without an
		// auto-save firing mid-edit.
		if ( enabledToggle && statusText ) {
			enabledToggle.addEventListener( 'change', function () {
				statusText.innerHTML = enabledToggle.checked ? activeLabel : inactiveLabel;
			} );
		}

		// Save Settings — POSTs master switch + post-type list + threshold.
		if ( saveBtn ) {
			saveBtn.addEventListener( 'click', function () {
				var checked    = section.querySelectorAll( '.ecomai-pages-pt-check:checked' );
				var postTypes  = Array.prototype.map.call( checked, function ( el ) { return el.value; } );

				saveBtn.disabled    = true;
				saveBtn.textContent = '<?php echo esc_js( __( 'Saving…', 'neoadaptive-ai-support' ) ); ?>';

				var body = new URLSearchParams();
				body.append( 'action', 'ecomai_save_site_pages_settings' );
				body.append( 'nonce', getNonce() );
				body.append( 'enabled', enabledToggle && enabledToggle.checked ? '1' : '0' );
				body.append( 'post_types', postTypes.join( ',' ) );
				body.append( 'max_chars', maxCharsInput ? maxCharsInput.value : '1500' );

				fetch( getAjaxUrl(), {
					method: 'POST',
					credentials: 'same-origin',
					body: body
				} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
					saveBtn.disabled    = false;
					saveBtn.textContent = '<?php echo esc_js( __( 'Save Settings', 'neoadaptive-ai-support' ) ); ?>';
					if ( res && res.success ) {
						toast( ( res.data && res.data.message ) || '<?php echo esc_js( __( 'Settings saved.', 'neoadaptive-ai-support' ) ); ?>', 'success' );
					} else {
						toast( ( res && res.data && res.data.message ) || '<?php echo esc_js( __( 'Save failed.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
					}
				} ).catch( function () {
					saveBtn.disabled    = false;
					saveBtn.textContent = '<?php echo esc_js( __( 'Save Settings', 'neoadaptive-ai-support' ) ); ?>';
					toast( '<?php echo esc_js( __( 'Network error — try again.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
				} );
			} );
		}

		// Sync now — kicks off a full bulk sync.
		if ( syncNowBtn ) {
			syncNowBtn.addEventListener( 'click', function () {
				syncNowBtn.disabled = true;
				var origHtml = syncNowBtn.innerHTML;
				syncNowBtn.innerHTML = '<?php echo esc_js( __( 'Syncing…', 'neoadaptive-ai-support' ) ); ?>';

				var body = new URLSearchParams();
				body.append( 'action', 'ecomai_sync_site_pages_now' );
				body.append( 'nonce', getNonce() );

				fetch( getAjaxUrl(), {
					method: 'POST',
					credentials: 'same-origin',
					body: body
				} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
					syncNowBtn.disabled = false;
					syncNowBtn.innerHTML = origHtml;
					if ( res && res.success ) {
						toast( ( res.data && res.data.message ) || '<?php echo esc_js( __( 'Sync complete.', 'neoadaptive-ai-support' ) ); ?>', 'success' );
						// Update "Last synced:" line.
						if ( lastRunEl && res.data && res.data.last_run_str ) {
							lastRunEl.textContent = '<?php echo esc_js( __( 'Last synced:', 'neoadaptive-ai-support' ) ); ?> ' + res.data.last_run_str;
						}
						// Reload the page to refresh the table — simpler and
						// more reliable than rebuilding rows in JS, since
						// sync_site_pages() can both insert and prune rows
						// in the same call.
						setTimeout( function () { window.location.reload(); }, ( res.data && res.data.summary && res.data.summary.partial ) ? 6000 : 800 );
					} else {
						toast( ( res && res.data && res.data.message ) || '<?php echo esc_js( __( 'Sync failed.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
					}
				} ).catch( function () {
					syncNowBtn.disabled = false;
					syncNowBtn.innerHTML = origHtml;
					toast( '<?php echo esc_js( __( 'Network error — try again.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
				} );
			} );
		}

		// Per-row actions — event delegation on the tbody so dynamically-
		// added rows (after a Sync now reload) work without re-binding.
		if ( tbody ) {
			tbody.addEventListener( 'click', function ( e ) {
				var refreshBtn = e.target.closest( '.ecomai-page-refresh-btn' );
				var deleteBtn  = e.target.closest( '.ecomai-page-delete-btn' );

				if ( refreshBtn ) {
					var postId = refreshBtn.dataset.postId;
					if ( ! postId ) return;
					refreshBtn.disabled = true;

					var body = new URLSearchParams();
					body.append( 'action', 'ecomai_refresh_site_page' );
					body.append( 'nonce', getNonce() );
					body.append( 'post_id', postId );

					fetch( getAjaxUrl(), {
						method: 'POST',
						credentials: 'same-origin',
						body: body
					} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
						refreshBtn.disabled = false;
						if ( res && res.success ) {
							toast( ( res.data && res.data.message ) || '<?php echo esc_js( __( 'Page refreshed.', 'neoadaptive-ai-support' ) ); ?>', 'success' );
							// Soft refresh: reload the page so the row's
							// length / mode / synced-at cells reflect the
							// new content.
							setTimeout( function () { window.location.reload(); }, 600 );
						} else {
							toast( ( res && res.data && res.data.message ) || '<?php echo esc_js( __( 'Refresh failed.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
						}
					} ).catch( function () {
						refreshBtn.disabled = false;
						toast( '<?php echo esc_js( __( 'Network error — try again.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
					} );
					return;
				}

				if ( deleteBtn ) {
					var dPostId = deleteBtn.dataset.postId;
					if ( ! dPostId ) return;
					var doRemove = function () {
						deleteBtn.disabled = true;
						var dBody = new URLSearchParams();
						dBody.append( 'action', 'ecomai_delete_site_page' );
						dBody.append( 'nonce', getNonce() );
						dBody.append( 'post_id', dPostId );
						fetch( getAjaxUrl(), {
							method: 'POST',
							credentials: 'same-origin',
							body: dBody
						} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
							deleteBtn.disabled = false;
							if ( res && res.success ) {
								toast( '<?php echo esc_js( __( 'Page removed from AI knowledge.', 'neoadaptive-ai-support' ) ); ?>', 'success' );
								// Remove the row.
								var row = deleteBtn.closest( 'tr' );
								if ( row ) row.parentNode.removeChild( row );
							} else {
								toast( ( res && res.data && res.data.message ) || '<?php echo esc_js( __( 'Remove failed.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
							}
						} ).catch( function () {
							deleteBtn.disabled = false;
							toast( '<?php echo esc_js( __( 'Network error — try again.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
						} );
					};
					if ( typeof window.ecomaiConfirm === 'function' ) {
						window.ecomaiConfirm(
							'<?php echo esc_js( __( 'Remove from AI knowledge?', 'neoadaptive-ai-support' ) ); ?>',
							'<?php echo esc_js( __( 'This only removes the page from the AI\'s knowledge. The WordPress page itself is not deleted. You can re-sync it later via "Sync now".', 'neoadaptive-ai-support' ) ); ?>',
							'<?php echo esc_js( __( 'Remove', 'neoadaptive-ai-support' ) ); ?>',
							'danger'
						).then( function ( ok ) { if ( ok ) doRemove(); } );
					} else if ( window.confirm( '<?php echo esc_js( __( 'Remove this page from the AI knowledge?', 'neoadaptive-ai-support' ) ); ?>' ) ) {
						doRemove();
					}
					return;
				}
			} );

			// Include toggle. Checked = included; the `excluded` field sent to the
			// server is the inverse. On failure the toggle goes back to its state
			// before the click. After a successful change the page reloads so the
			// counts and labels are recomputed.
			tbody.addEventListener( 'change', function ( e ) {
				var excludeToggle = e.target.closest( '.ecomai-page-exclude-toggle' );
				if ( excludeToggle ) {
					var postId = excludeToggle.dataset.postId;
					if ( ! postId ) return;
					// checked = INCLUDED (visible to the AI); `excluded` sent to the
					// server is the inverse.
					var nowIncluded = excludeToggle.checked;
					var nowExcluded = ! nowIncluded;

					var body = new URLSearchParams();
					body.append( 'action', 'ecomai_toggle_site_page_exclude' );
					body.append( 'nonce', getNonce() );
					body.append( 'post_id', postId );
					if ( nowExcluded ) body.append( 'excluded', '1' );

					fetch( getAjaxUrl(), {
						method: 'POST',
						credentials: 'same-origin',
						body: body
					} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
						if ( ! res || ! res.success ) {
							// Revert: flip back to the pre-click state.
							excludeToggle.checked = ! nowIncluded;
							// Show the server's message when it sent one.
							var msg = ( res && res.data && res.data.message )
								? res.data.message
								: '<?php echo esc_js( __( 'Could not save include state.', 'neoadaptive-ai-support' ) ); ?>';
							toast( msg, 'error' );
							return;
						}
						// Reload to recompute the counts and labels, after a short delay
						// so the toggle is seen to flip first.
						setTimeout( function () { window.location.reload(); }, 350 );
					} ).catch( function () {
						excludeToggle.checked = ! nowIncluded;
						toast( '<?php echo esc_js( __( 'Network error.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
					} );
					return;
				}

				var modeSelect = e.target.closest( '.ecomai-page-mode-select' );
				if ( modeSelect ) {
					var modePostId = modeSelect.dataset.postId;
					if ( ! modePostId ) return;
					var newMode = modeSelect.value; // '', 'inline', or 'link'
					var prevMode = modeSelect.dataset.prevValue || '';

					var mBody = new URLSearchParams();
					mBody.append( 'action', 'ecomai_set_site_page_mode' );
					mBody.append( 'nonce', getNonce() );
					mBody.append( 'post_id', modePostId );
					mBody.append( 'manual_mode', newMode );

					fetch( getAjaxUrl(), {
						method: 'POST',
						credentials: 'same-origin',
						body: mBody
					} ).then( function ( r ) { return r.json(); } ).then( function ( res ) {
						if ( res && res.success ) {
							modeSelect.dataset.prevValue = newMode;
							toast( '<?php echo esc_js( __( 'Mode updated.', 'neoadaptive-ai-support' ) ); ?>', 'success' );
						} else {
							modeSelect.value = prevMode;
							toast( ( res && res.data && res.data.message ) || '<?php echo esc_js( __( 'Mode update failed.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
						}
					} ).catch( function () {
						modeSelect.value = prevMode;
						toast( '<?php echo esc_js( __( 'Network error.', 'neoadaptive-ai-support' ) ); ?>', 'error' );
					} );
				}
			} );
		}
	}

	if ( document.readyState === 'loading' ) {
		document.addEventListener( 'DOMContentLoaded', initSitePagesSync );
	} else {
		initSitePagesSync();
	}
} )();
<?php ECOMAI_Assets::print_captured_script( 'ecomai-knowledge-base-script-2' ); ?>


