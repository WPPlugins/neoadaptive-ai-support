<?php
/**
 * Conversations screen: the filters card. Search, status, tag,
 * sentiment, rating, orders, handler, date range and sort order, all answered by
 * ECOMAI_Conversation::get_all(). Included by admin/views/conversations.php
 * in its variable scope.
 *
 * The action `ecomai_conversations_filters_after` fires after the card.
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>
<!-- Filters card (full-width collapsible header bar). -->
<div class="ecomai-card ecomai-mb-12 ecomai-conv-filters-card<?php echo $_filters_expanded ? '' : ' ecomai-collapsed'; ?>" id="ecomai-conv-filters">
	<div class="ecomai-card-header ecomai-conv-filters-header">
		<h2 class="ecomai-conv-filters-title">
			<span class="ecomai-conv-filters-icon">⚙</span>
			<?php esc_html_e( 'Filters', 'neoadaptive-ai-support' ); ?>
			<?php if ( $_filters_active_count > 0 ) : ?>
				<span class="ecomai-conv-filters-badge" title="<?php echo esc_attr( sprintf( /* translators: %d: number */ _n( '%d filter active', '%d filters active', $_filters_active_count, 'neoadaptive-ai-support' ), $_filters_active_count ) ); ?>">
					<?php echo esc_html( sprintf( /* translators: %d: number */ _n( '%d active', '%d active', $_filters_active_count, 'neoadaptive-ai-support' ), $_filters_active_count ) ); ?>
				</span>
			<?php endif; ?>
		</h2>
		<svg class="ecomai-collapse-chevron" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><polyline points="6 9 12 15 18 9"></polyline></svg>
	</div>
	<div class="ecomai-card-body ecomai-conv-filters-body">
		<form method="GET" action="" id="ecomai-conv-filter-form" class="ecomai-conv-filters-form">
			<input type="hidden" name="page" value="ecomai-conversations">

			<!-- Search row — full-width on its own line at the top of the filters card. -->
			<div class="ecomai-conv-card-search">
				<input type="text" name="search" id="ecomai-conv-card-search-input" value="<?php echo esc_attr( $search ); ?>" class="ecomai-input" placeholder="<?php esc_attr_e( 'Search messages, name, email, session ID…', 'neoadaptive-ai-support' ); ?>">
			</div>

			<!-- STATUS section. -->
			<div class="ecomai-conv-card-section">
				<div class="ecomai-conv-card-section-label"><?php esc_html_e( 'Status', 'neoadaptive-ai-support' ); ?></div>
				<div class="ecomai-conv-card-section-fields">
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-status"><?php esc_html_e( 'Status', 'neoadaptive-ai-support' ); ?></label>
						<select name="status" id="ecomai-cf-status" class="ecomai-select ecomai-select-sm">
							<option value=""><?php esc_html_e( 'Any', 'neoadaptive-ai-support' ); ?></option>
							<option value="active" <?php selected( $status, 'active' ); ?>><?php esc_html_e( 'Active', 'neoadaptive-ai-support' ); ?></option>
							<option value="idle" <?php selected( $status, 'idle' ); ?>><?php esc_html_e( 'Idle', 'neoadaptive-ai-support' ); ?></option>
							<option value="escalated" <?php selected( $status, 'escalated' ); ?>><?php esc_html_e( 'Escalated', 'neoadaptive-ai-support' ); ?></option>
							<option value="with_agent" <?php selected( $status, 'with_agent' ); ?>><?php esc_html_e( 'With Agent', 'neoadaptive-ai-support' ); ?></option>
							<option value="closed" <?php selected( $status, 'closed' ); ?>><?php esc_html_e( 'Closed', 'neoadaptive-ai-support' ); ?></option>
							<option value="blocked" <?php selected( $status, 'blocked' ); ?>><?php esc_html_e( 'Blocked', 'neoadaptive-ai-support' ); ?></option>
						</select>
					</div>
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-escalated"><?php esc_html_e( 'Escalated ever', 'neoadaptive-ai-support' ); ?></label>
						<select name="escalated" id="ecomai-cf-escalated" class="ecomai-select ecomai-select-sm">
							<option value=""><?php esc_html_e( 'Any', 'neoadaptive-ai-support' ); ?></option>
							<option value="1" <?php selected( $escalated, '1' ); ?>><?php esc_html_e( 'Yes — has been escalated', 'neoadaptive-ai-support' ); ?></option>
							<option value="0" <?php selected( $escalated, '0' ); ?>><?php esc_html_e( 'No', 'neoadaptive-ai-support' ); ?></option>
						</select>
					</div>
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-archived"><?php esc_html_e( 'View', 'neoadaptive-ai-support' ); ?></label>
						<select name="archived" id="ecomai-cf-archived" class="ecomai-select ecomai-select-sm">
							<option value="" <?php selected( $archived, '' ); ?>><?php esc_html_e( 'Active conversations', 'neoadaptive-ai-support' ); ?></option>
							<option value="1" <?php selected( $archived, '1' ); ?>><?php esc_html_e( 'Archived', 'neoadaptive-ai-support' ); ?></option>
							<option value="all" <?php selected( $archived, 'all' ); ?>><?php esc_html_e( 'All', 'neoadaptive-ai-support' ); ?></option>
						</select>
					</div>
				</div>
			</div>

			<!-- QUALITY section. -->
			<div class="ecomai-conv-card-section">
				<div class="ecomai-conv-card-section-label"><?php esc_html_e( 'Quality', 'neoadaptive-ai-support' ); ?></div>
				<div class="ecomai-conv-card-section-fields">
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-rating"><?php esc_html_e( 'Rating', 'neoadaptive-ai-support' ); ?></label>
						<select name="rating" id="ecomai-cf-rating" class="ecomai-select ecomai-select-sm">
							<option value=""><?php esc_html_e( 'Any', 'neoadaptive-ai-support' ); ?></option>
							<option value="rated" <?php selected( $rating, 'rated' ); ?>><?php esc_html_e( 'Any rating', 'neoadaptive-ai-support' ); ?></option>
							<option value="low" <?php selected( $rating, 'low' ); ?>><?php esc_html_e( '1-2★ (low)', 'neoadaptive-ai-support' ); ?></option>
							<option value="5" <?php selected( $rating, '5' ); ?>><?php esc_html_e( '5★', 'neoadaptive-ai-support' ); ?></option>
							<option value="4" <?php selected( $rating, '4' ); ?>><?php esc_html_e( '4★', 'neoadaptive-ai-support' ); ?></option>
							<option value="3" <?php selected( $rating, '3' ); ?>><?php esc_html_e( '3★', 'neoadaptive-ai-support' ); ?></option>
							<option value="2" <?php selected( $rating, '2' ); ?>><?php esc_html_e( '2★', 'neoadaptive-ai-support' ); ?></option>
							<option value="1" <?php selected( $rating, '1' ); ?>><?php esc_html_e( '1★', 'neoadaptive-ai-support' ); ?></option>
						</select>
					</div>
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-sentiment"><?php esc_html_e( 'Sentiment', 'neoadaptive-ai-support' ); ?></label>
						<select name="sentiment" id="ecomai-cf-sentiment" class="ecomai-select ecomai-select-sm">
							<option value=""><?php esc_html_e( 'Any', 'neoadaptive-ai-support' ); ?></option>
							<?php foreach ( $sentiment_badges as $s_key => $s_info ) : ?>
								<option value="<?php echo esc_attr( $s_key ); ?>" <?php selected( $sentiment, $s_key ); ?>><?php echo esc_html( $s_info['icon'] . ' ' . $s_info['label'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<?php if ( class_exists( 'WooCommerce' ) ) : ?>
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-orders"><?php esc_html_e( 'Orders', 'neoadaptive-ai-support' ); ?></label>
						<select name="has_orders" id="ecomai-cf-orders" class="ecomai-select ecomai-select-sm">
							<option value=""><?php esc_html_e( 'Any', 'neoadaptive-ai-support' ); ?></option>
							<option value="1" <?php selected( $has_orders, '1' ); ?>><?php esc_html_e( 'With orders', 'neoadaptive-ai-support' ); ?></option>
							<option value="0" <?php selected( $has_orders, '0' ); ?>><?php esc_html_e( 'No orders', 'neoadaptive-ai-support' ); ?></option>
						</select>
					</div>
					<?php endif; ?>
				</div>
			</div>

			<!-- TAGS & SOURCE section. -->
			<div class="ecomai-conv-card-section">
				<div class="ecomai-conv-card-section-label"><?php esc_html_e( 'Tags & Source', 'neoadaptive-ai-support' ); ?></div>
				<div class="ecomai-conv-card-section-fields">
					<div class="ecomai-conv-card-field ecomai-filter-group--tag">
						<label class="ecomai-conv-card-field-label" for="ecomai-tag-select"><?php esc_html_e( 'Tag', 'neoadaptive-ai-support' ); ?></label>
						<select name="tag" id="ecomai-tag-select" class="ecomai-select ecomai-select-sm">
							<option value=""><?php esc_html_e( 'Any', 'neoadaptive-ai-support' ); ?></option>
							<?php foreach ( $tag_badges as $tag_key => $tag_info ) : ?>
								<option value="<?php echo esc_attr( $tag_key ); ?>" <?php selected( $tag, $tag_key ); ?>><?php echo esc_html( $tag_info['icon'] . ' ' . $tag_info['label'] ); ?></option>
							<?php endforeach; ?>
							<option value="untagged" <?php selected( $tag, 'untagged' ); ?>><?php esc_html_e( 'Untagged', 'neoadaptive-ai-support' ); ?></option>
							<option value="__custom__" <?php selected( $tag_is_custom, true ); ?>><?php esc_html_e( 'Custom…', 'neoadaptive-ai-support' ); ?></option>
						</select>
					</div>
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-tag-custom-input"><?php esc_html_e( 'Custom tag', 'neoadaptive-ai-support' ); ?></label>
						<input
							type="text"
							id="ecomai-tag-custom-input"
							class="ecomai-input ecomai-input-sm ecomai-tag-custom-input<?php echo $tag_is_custom ? '' : ' ecomai-hidden'; ?>"
							value="<?php echo $tag_is_custom ? esc_attr( $tag ) : ''; ?>"
							title="<?php esc_attr_e( 'Filter by any custom tag (matches as substring)', 'neoadaptive-ai-support' ); ?>"
							autocomplete="off"
						/><!-- no name attribute: client-side scratchpad only; value is copied into name="tag" on submit -->
					</div>
					<?php if ( current_user_can( 'manage_options' ) ) : ?>
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-handler"><?php esc_html_e( 'Handler', 'neoadaptive-ai-support' ); ?></label>
						<select name="handler" id="ecomai-cf-handler" class="ecomai-select ecomai-select-sm" title="<?php esc_attr_e( 'Filter by who handled the conversation', 'neoadaptive-ai-support' ); ?>">
							<option value=""><?php esc_html_e( 'Any', 'neoadaptive-ai-support' ); ?></option>
							<option value="ai" <?php selected( $handler, 'ai' ); ?>><?php esc_html_e( 'AI only', 'neoadaptive-ai-support' ); ?></option>
							<option value="unhandled" <?php selected( $handler, 'unhandled' ); ?>><?php esc_html_e( 'Unhandled (escalated)', 'neoadaptive-ai-support' ); ?></option>
							<?php foreach ( $filter_agents as $fa ) : ?>
								<option value="<?php echo esc_attr( (string) $fa['wp_user_id'] ); ?>" <?php selected( $handler, (string) $fa['wp_user_id'] ); ?>><?php echo esc_html( $fa['name'] ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
					<?php endif; ?>
				</div>
			</div>

			<!-- DATE RANGE section. -->
			<div class="ecomai-conv-card-section">
				<div class="ecomai-conv-card-section-label"><?php esc_html_e( 'Date range', 'neoadaptive-ai-support' ); ?></div>
				<div class="ecomai-conv-card-section-fields">
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-date-from"><?php esc_html_e( 'From', 'neoadaptive-ai-support' ); ?></label>
						<input type="date" name="date_from" id="ecomai-cf-date-from" value="<?php echo esc_attr( $date_from ); ?>" class="ecomai-input ecomai-input-sm">
					</div>
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-date-to"><?php esc_html_e( 'To', 'neoadaptive-ai-support' ); ?></label>
						<input type="date" name="date_to" id="ecomai-cf-date-to" value="<?php echo esc_attr( $date_to ); ?>" class="ecomai-input ecomai-input-sm">
					</div>
				</div>
			</div>

			<!-- SORT section. -->
			<div class="ecomai-conv-card-section">
				<div class="ecomai-conv-card-section-label"><?php esc_html_e( 'Sort by', 'neoadaptive-ai-support' ); ?></div>
				<div class="ecomai-conv-card-section-fields">
					<div class="ecomai-conv-card-field">
						<label class="ecomai-conv-card-field-label" for="ecomai-cf-sort"><?php esc_html_e( 'Sort by', 'neoadaptive-ai-support' ); ?></label>
						<select name="sort" id="ecomai-cf-sort" class="ecomai-select ecomai-select-sm">
							<option value=""><?php esc_html_e( 'Latest activity', 'neoadaptive-ai-support' ); ?></option>
							<option value="rating_low" <?php selected( $sort, 'rating_low' ); ?>><?php esc_html_e( 'Lowest rating first', 'neoadaptive-ai-support' ); ?></option>
							<option value="rating_high" <?php selected( $sort, 'rating_high' ); ?>><?php esc_html_e( 'Highest rating first', 'neoadaptive-ai-support' ); ?></option>
						</select>
					</div>
				</div>
			</div>

			<!-- Footer actions. -->
			<div class="ecomai-conv-card-actions">
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=ecomai-conversations' ) ); ?>" class="ecomai-btn ecomai-btn-ghost ecomai-btn-sm" title="<?php esc_attr_e( 'Reset every filter to its default', 'neoadaptive-ai-support' ); ?>">↻ <?php esc_html_e( 'Reset', 'neoadaptive-ai-support' ); ?></a>
				<span class="ecomai-conv-card-actions-spacer"></span>
				<button type="submit" class="ecomai-btn ecomai-btn-primary ecomai-btn-sm"><?php esc_html_e( 'Apply filters', 'neoadaptive-ai-support' ); ?> →</button>
			</div>
		</form>
	</div>
</div>

<?php ECOMAI_Assets::capture(); ?>
(function() {
	'use strict';

	var ajaxUrl  = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';
	var tagNonce = '<?php echo esc_js( wp_create_nonce( 'ecomai_admin_nonce' ) ); ?>';

	// --------------------------------------------------------------
	// Filters card collapsible toggle + custom-tag
	// shortcut chip + active-filter strip auto-hide-on-expand.
	//
	// Click on the header bar (anywhere) → flip .ecomai-collapsed class
	// on the card. Toggle the active-filter chip strip's visibility
	// in lockstep — strip only shows when the filters card is collapsed.
	// Persist the expand/collapse choice in user meta so admin's
	// preference survives across sessions.
	// --------------------------------------------------------------
	(function() {
		function initFiltersToggle() {
			var card   = document.getElementById( 'ecomai-conv-filters' );
			var strip  = document.getElementById( 'ecomai-conv-active-strip' );
			if ( ! card ) return;
			var header = card.querySelector( '.ecomai-conv-filters-header' );
			if ( ! header ) return;

			// Make header keyboard-accessible (it's a <div>, not a <button>).
			header.setAttribute( 'role', 'button' );
			header.setAttribute( 'tabindex', '0' );
			header.setAttribute( 'aria-expanded', card.classList.contains( 'ecomai-collapsed' ) ? 'false' : 'true' );

			function syncStrip() {
				if ( ! strip ) return;
				if ( card.classList.contains( 'ecomai-collapsed' ) ) {
					strip.removeAttribute( 'hidden' );
				} else {
					// When the filters card is expanded, the inputs themselves
					// show the active state — strip is redundant.
					strip.setAttribute( 'hidden', '' );
				}
			}

			function persistState() {
				// Best-effort save; failure isn't user-visible since
				// the in-page state is already toggled. Ignore errors.
				try {
					var fd = new FormData();
					fd.append( 'action', 'ecomai_conv_set_filters_state' );
					fd.append( 'nonce', tagNonce );
					fd.append( 'expanded', card.classList.contains( 'ecomai-collapsed' ) ? '0' : '1' );
					fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd } );
				} catch ( e ) {}
			}

			function toggle() {
				card.classList.toggle( 'ecomai-collapsed' );
				header.setAttribute( 'aria-expanded', card.classList.contains( 'ecomai-collapsed' ) ? 'false' : 'true' );
				syncStrip();
				persistState();
			}

			header.addEventListener( 'click', function( e ) {
				// Don't toggle when admin clicks an interactive child
				// (chevron is intentionally part of the click target,
				// but if we ever add a button inside the header it
				// shouldn't trigger toggle).
				var t = e.target;
				if ( t.closest && t.closest( 'button, a, input, select' ) ) return;
				toggle();
			} );
			header.addEventListener( 'keydown', function( e ) {
				if ( e.key === 'Enter' || e.key === ' ' ) {
					e.preventDefault();
					toggle();
				}
			} );

			// Initial sync — handles the case where the strip was
			// rendered with [hidden] but the persisted state was expanded.
			syncStrip();
		}

		// --------------------------------------------------------------
		// Custom-tag-shortcut chip — opens the filters card + focuses the
		// Custom tag input + selects the "Custom…" option in the tag
		// dropdown so the input becomes visible right away.
		// --------------------------------------------------------------
		function initCustomTagShortcut() {
			var btn = document.getElementById( 'ecomai-conv-custom-tag-shortcut' );
			if ( ! btn ) return;
			var card   = document.getElementById( 'ecomai-conv-filters' );
			var select = document.getElementById( 'ecomai-tag-select' );
			var input  = document.getElementById( 'ecomai-tag-custom-input' );
			btn.addEventListener( 'click', function() {
				if ( card && card.classList.contains( 'ecomai-collapsed' ) ) {
					// Expand the filters card (mirror what the toggle does so
					// the strip + persisted state stay in lockstep).
					card.classList.remove( 'ecomai-collapsed' );
					var hdr = card.querySelector( '.ecomai-conv-filters-header' );
					if ( hdr ) hdr.setAttribute( 'aria-expanded', 'true' );
					var strp = document.getElementById( 'ecomai-conv-active-strip' );
					if ( strp ) strp.setAttribute( 'hidden', '' );
					// Persist the new expanded state.
					try {
						var fd = new FormData();
						fd.append( 'action', 'ecomai_conv_set_filters_state' );
						fd.append( 'nonce', tagNonce );
						fd.append( 'expanded', '1' );
						fetch( ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd } );
					} catch ( e ) {}
				}
				if ( select ) {
					// Flip the dropdown to "Custom…" so the input
					// becomes visible (sync handler in the existing
					// IIFE above will reveal + focus the input).
					select.value = '__custom__';
					var ev = new Event( 'change', { bubbles: true } );
					select.dispatchEvent( ev );
				} else if ( input ) {
					// Defensive fallback — direct focus if the select
					// isn't reachable for some reason.
					input.classList.remove( 'ecomai-hidden' );
					setTimeout( function() { input.focus(); }, 50 );
				}
			} );
		}

		if ( document.readyState === 'loading' ) {
			document.addEventListener( 'DOMContentLoaded', function() {
				initFiltersToggle();
				initCustomTagShortcut();
			} );
		} else {
			initFiltersToggle();
			initCustomTagShortcut();
		}
	})();
})();
<?php ECOMAI_Assets::print_captured_script( 'ecomai-conversations-filters' ); ?>
<?php
/**
 * Fires after the Conversations filter card.
 */
do_action( 'ecomai_conversations_filters_after' );
