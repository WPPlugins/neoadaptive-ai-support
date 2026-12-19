<?php
/**
 * Canned Responses Management Page
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}
?>


<div class="ecomai-ibx ecomai-ibx-canned" id="ecomai-ibx">
<div class="ecomai-view-header">
	<div>
		<h1><?php esc_html_e( 'Canned Responses', 'neoadaptive-ai-support' ); ?></h1>
		<p class="ecomai-subtitle"><?php esc_html_e( 'Pre-written response templates for agents to use during takeover.', 'neoadaptive-ai-support' ); ?></p>
	</div>
	<div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
		<button type="button" id="ecomai-btn-add-response" class="ecomai-btn ecomai-btn-primary">
			<?php esc_html_e( '+ Add Canned Response', 'neoadaptive-ai-support' ); ?>
		</button>
	</div>
</div>


<div class="ecomai-card ecomai-cr-templates-card">
	<div class="ecomai-card-body">
		<div class="ecomai-cr-templates-head">
			<div>
				<h2><?php esc_html_e( 'Starter response templates', 'neoadaptive-ai-support' ); ?></h2>
				<p><?php esc_html_e( 'Install three ready-to-use agent replies for takeover: welcome, thank-you, and a quick checking-the-details message.', 'neoadaptive-ai-support' ); ?></p>
			</div>
			<button type="button" id="ecomai-install-canned-templates" class="ecomai-btn ecomai-btn-secondary" title="<?php esc_attr_e( 'Install missing starter responses', 'neoadaptive-ai-support' ); ?>">
				<?php esc_html_e( 'Install starter responses', 'neoadaptive-ai-support' ); ?>
			</button>
		</div>
		<div class="ecomai-cr-template-chips" aria-label="<?php esc_attr_e( 'Included starter responses', 'neoadaptive-ai-support' ); ?>">
			<span><?php esc_html_e( 'Agent welcome', 'neoadaptive-ai-support' ); ?></span>
			<span><?php esc_html_e( 'Thank you and wrap-up', 'neoadaptive-ai-support' ); ?></span>
			<span><?php esc_html_e( 'Checking the details', 'neoadaptive-ai-support' ); ?></span>
		</div>
	</div>
</div>

<div class="ecomai-canned-filters" style="display:flex;gap:12px;margin-bottom:16px;">
	<select id="ecomai-filter-category" class="ecomai-select" style="min-width:180px;">
		<option value=""><?php esc_html_e( 'All Categories', 'neoadaptive-ai-support' ); ?></option>
		<?php foreach ( $categories as $cat ) : ?>
			<option value="<?php echo esc_attr( $cat ); ?>"><?php echo esc_html( $cat ); ?></option>
		<?php endforeach; ?>
	</select>
	<select id="ecomai-filter-active" class="ecomai-select" style="min-width:140px;">
		<option value=""><?php esc_html_e( 'All', 'neoadaptive-ai-support' ); ?></option>
		<option value="1"><?php esc_html_e( 'Active', 'neoadaptive-ai-support' ); ?></option>
		<option value="0"><?php esc_html_e( 'Inactive', 'neoadaptive-ai-support' ); ?></option>
	</select>
</div>

<div class="ecomai-card">
	<div class="ecomai-card-body" style="padding:0;">
	<table class="ecomai-table">
		<thead>
			<tr>
				<th style="width: 30px;"></th>
				<th style="width: 200px;"><?php esc_html_e( 'Title', 'neoadaptive-ai-support' ); ?></th>
				<th><?php esc_html_e( 'Content', 'neoadaptive-ai-support' ); ?></th>
				<th style="width: 100px;"><?php esc_html_e( 'Category', 'neoadaptive-ai-support' ); ?></th>
				<th style="width: 80px;"><?php esc_html_e( 'Usage', 'neoadaptive-ai-support' ); ?></th>
				<th style="width: 80px;"><?php esc_html_e( 'Status', 'neoadaptive-ai-support' ); ?></th>
				<th style="width: 150px;"><?php esc_html_e( 'Actions', 'neoadaptive-ai-support' ); ?></th>
			</tr>
		</thead>
		<tbody id="ecomai-canned-tbody">
			<?php if ( empty( $responses ) ) : ?>
				<tr>
					<td colspan="7" style="text-align: center; padding: 20px;">
						<?php esc_html_e( 'No canned responses yet. Click "Add Canned Response" to create one.', 'neoadaptive-ai-support' ); ?>
					</td>
				</tr>
			<?php else : ?>
				<?php foreach ( $responses as $response ) : ?>
					<tr class="ecomai-canned-row" data-id="<?php echo intval( $response->id ); ?>" data-category="<?php echo esc_attr( $response->category ); ?>" data-active="<?php echo intval( $response->active ); ?>">
						<td class="ecomai-canned-drag-handle" title="<?php esc_attr_e( 'Drag to reorder', 'neoadaptive-ai-support' ); ?>">
							<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="opacity:0.4;cursor:grab;"><line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line><line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line><line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line></svg>
						</td>
						<td class="ecomai-canned-title"><?php echo esc_html( $response->title ); ?></td>
						<td class="ecomai-canned-content"><?php echo esc_html( wp_trim_words( $response->content, 20 ) ); ?></td>
						<td class="ecomai-canned-category"><?php echo esc_html( $response->category ?: '—' ); ?></td>
						<td class="ecomai-canned-usage" style="text-align: center;"><?php echo intval( $response->usage_count ); ?></td>
						<td class="ecomai-canned-status">
							<div style="display:flex;align-items:center;gap:8px;">
								<label style="position:relative;display:inline-block;width:44px;height:24px;margin:0;">
									<input type="checkbox" class="ecomai-canned-status-toggle" data-id="<?php echo intval( $response->id ); ?>" <?php checked( $response->active ); ?> style="opacity:0;width:0;height:0;">
									<span style="position:absolute;cursor:pointer;top:0;left:0;right:0;bottom:0;background-color:#ccc;transition:0.3s;border-radius:24px;" class="ecomai-toggle-slider"></span>
									<span style="position:absolute;content:'';height:18px;width:18px;left:3px;bottom:3px;background-color:white;transition:0.3s;border-radius:50%;top:50%;transform:translateY(-50%);" class="ecomai-toggle-circle"></span>
								</label>
								<span class="ecomai-canned-status-text" style="font-size:12px;font-weight:500;min-width:80px;display:flex;align-items:center;gap:6px;">
									<?php if ( $response->active ) : ?>
										<span style="color:#10b981;font-size:16px;">🟢</span>
										<span style="color:#10b981;"><?php esc_html_e( 'On', 'neoadaptive-ai-support' ); ?></span>
									<?php else : ?>
										<span style="color:#ef4444;font-size:16px;">🔴</span>
										<span style="color:#ef4444;"><?php esc_html_e( 'Off', 'neoadaptive-ai-support' ); ?></span>
									<?php endif; ?>
								</span>
							</div>
						</td>
						<td class="ecomai-canned-actions">
							<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-btn-edit-response" data-id="<?php echo intval( $response->id ); ?>">
								<?php esc_html_e( 'Edit', 'neoadaptive-ai-support' ); ?>
							</button>
							<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-btn-delete-response" style="color:var(--ecomai-danger);" data-id="<?php echo intval( $response->id ); ?>">
								<?php esc_html_e( 'Delete', 'neoadaptive-ai-support' ); ?>
							</button>
						</td>
					</tr>
				<?php endforeach; ?>
			<?php endif; ?>
		</tbody>
	</table>
	</div>
</div>

<!-- Modal for Create/Edit -->
<div id="ecomai-modal-response" class="ecomai-modal-overlay ecomai-hidden" role="dialog" aria-modal="true">
	<div class="ecomai-modal ecomai-modal-large">
		<div class="ecomai-modal-header">
			<h3 id="ecomai-modal-title"><?php esc_html_e( 'Add Canned Response', 'neoadaptive-ai-support' ); ?></h3>
			<button type="button" class="ecomai-modal-close" aria-label="Close">
				<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><line x1="18" y1="6" x2="6" y2="18"></line><line x1="6" y1="6" x2="18" y2="18"></line></svg>
			</button>
		</div>
		<div class="ecomai-modal-body">
			<form id="ecomai-form-response">
				<input type="hidden" id="ecomai-response-id" value="">

				<div class="ecomai-form-group">
					<label for="ecomai-response-title"><?php esc_html_e( 'Title', 'neoadaptive-ai-support' ); ?> <span class="required">*</span></label>
					<input type="text" id="ecomai-response-title" placeholder="<?php esc_attr_e( 'e.g., Thank you message', 'neoadaptive-ai-support' ); ?>" required>
				</div>

				<div class="ecomai-form-group">
					<label for="ecomai-response-content"><?php esc_html_e( 'Content', 'neoadaptive-ai-support' ); ?> <span class="required">*</span></label>
					<textarea id="ecomai-response-content" rows="8" placeholder="<?php esc_attr_e( 'Enter the response text...', 'neoadaptive-ai-support' ); ?>" required></textarea>
					<p class="ecomai-form-help" style="font-size:12px;color:var(--ecomai-gray-500);margin-top:4px;"><?php esc_html_e( 'This text will be inserted when agents use this response.', 'neoadaptive-ai-support' ); ?></p>
					<div class="ecomai-canned-variables-hint">
						<strong><?php esc_html_e( 'Available variables:', 'neoadaptive-ai-support' ); ?></strong><br>
						<code>{user_name}</code> — <?php esc_html_e( 'Customer name from escalation form', 'neoadaptive-ai-support' ); ?><br>
						<code>{user_email}</code> — <?php esc_html_e( 'Customer email', 'neoadaptive-ai-support' ); ?><br>
						<code>{user_phone}</code> — <?php esc_html_e( 'Customer phone number', 'neoadaptive-ai-support' ); ?><br>
						<code>{agent_name}</code> — <?php esc_html_e( 'Name of the assigned support agent', 'neoadaptive-ai-support' ); ?>
					</div>
				</div>

				<div class="ecomai-form-group">
					<label for="ecomai-response-category-select"><?php esc_html_e( 'Category', 'neoadaptive-ai-support' ); ?></label>
					<div style="display:flex;gap:8px;align-items:center;">
						<select id="ecomai-response-category-select" style="flex:1;">
							<option value=""><?php esc_html_e( '— No category —', 'neoadaptive-ai-support' ); ?></option>
							<?php foreach ( $categories as $cat ) : ?>
								<option value="<?php echo esc_attr( $cat ); ?>"><?php echo esc_html( $cat ); ?></option>
							<?php endforeach; ?>
							<option value="__new__"><?php esc_html_e( '+ Create a new one…', 'neoadaptive-ai-support' ); ?></option>
						</select>
						<button type="button" id="ecomai-btn-delete-category" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost" style="color:var(--ecomai-danger);flex-shrink:0;display:none;" title="<?php esc_attr_e( 'Delete this category', 'neoadaptive-ai-support' ); ?>">
							<?php esc_html_e( 'Delete category', 'neoadaptive-ai-support' ); ?>
						</button>
					</div>
					<input type="text" id="ecomai-response-category" placeholder="<?php esc_attr_e( 'New category name', 'neoadaptive-ai-support' ); ?>" style="margin-top:8px;display:none;">
					<p class="ecomai-form-help" style="font-size:12px;color:var(--ecomai-gray-500);margin-top:4px;"><?php esc_html_e( 'Leave empty to not assign a category, or pick "Create a new one" to add one. Deleting a category clears it from all responses (the responses themselves are kept).', 'neoadaptive-ai-support' ); ?></p>
				</div>

				<div class="ecomai-modal-footer">
					<div style="display:flex;align-items:center;gap:10px;margin-bottom:20px;">
						<input type="checkbox" id="ecomai-response-active" checked style="width:auto;margin:0;cursor:pointer;">
						<label for="ecomai-response-active" style="margin-bottom:0;cursor:pointer;font-weight:500;color:var(--ecomai-gray-700);"><?php esc_html_e( 'Active', 'neoadaptive-ai-support' ); ?></label>
						<span style="font-size:12px;color:var(--ecomai-gray-500);"><?php esc_html_e( 'Inactive responses do not appear in the quick responses list.', 'neoadaptive-ai-support' ); ?></span>
					</div>
					<div style="display:flex;gap:10px;flex-wrap:wrap;">
						<button type="button" class="ecomai-btn ecomai-btn-primary" id="ecomai-btn-save-response"><?php esc_html_e( 'Save Response', 'neoadaptive-ai-support' ); ?></button>
						<button type="button" class="ecomai-btn ecomai-btn-ghost" id="ecomai-btn-close-modal"><?php esc_html_e( 'Cancel', 'neoadaptive-ai-support' ); ?></button>
					</div>
				</div>
			</form>
		</div>
	</div>
</div>
</div><!-- #ecomai-ibx -->

<?php ECOMAI_Assets::print_style_file( 'ecomai-canned-responses-style', 'admin/assets/views/canned-responses.css' ); ?>
<?php ECOMAI_Assets::print_style_file( 'ecomai-inbox-style-next', 'admin/assets/views/inbox-next.css' ); ?>

<?php ECOMAI_Assets::capture(); ?>
(function() {
	const modal = document.getElementById('ecomai-modal-response');
	const form = document.getElementById('ecomai-form-response');
	const nonce = '<?php echo esc_js( wp_create_nonce( 'ecomai_admin_nonce' ) ); ?>';
	const ajaxUrl = '<?php echo esc_js( admin_url( 'admin-ajax.php' ) ); ?>';

	const categorySelect = document.getElementById('ecomai-response-category-select');
	const categoryInput = document.getElementById('ecomai-response-category');
	const installTemplatesBtn = document.getElementById('ecomai-install-canned-templates');

	if (installTemplatesBtn) {
		installTemplatesBtn.addEventListener('click', async () => {
			const confirmFn = window.ecomaiConfirm || ((title, body) => Promise.resolve(window.confirm(body)));
			const ok = await confirmFn(
				'<?php echo esc_js( __( 'Install starter responses?', 'neoadaptive-ai-support' ) ); ?>',
				'<?php echo esc_js( __( 'This will install any missing canned-response starters: agent welcome, thank-you wrap-up, and checking-the-details. Existing responses are left untouched.', 'neoadaptive-ai-support' ) ); ?>',
				'<?php echo esc_js( __( 'Install', 'neoadaptive-ai-support' ) ); ?>'
			);
			if (!ok) return;

			const originalLabel = installTemplatesBtn.innerHTML;
			installTemplatesBtn.disabled = true;
			installTemplatesBtn.innerHTML = '<?php echo esc_js( __( 'Installing…', 'neoadaptive-ai-support' ) ); ?>';

			try {
				const fd = new FormData();
				fd.append('action', 'ecomai_install_canned_response_templates');
				fd.append('nonce', nonce);
				const res = await fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd });
				const data = await res.json();
				installTemplatesBtn.disabled = false;
				installTemplatesBtn.innerHTML = originalLabel;

				if (!data || !data.success) {
					const msg = data && data.data && data.data.message ? data.data.message : '<?php echo esc_js( __( 'Failed to install starter responses.', 'neoadaptive-ai-support' ) ); ?>';
					if (typeof ecomaiShowToast === 'function') ecomaiShowToast(msg, 'error');
					else alert(msg);
					return;
				}

				const summary = data.data && data.data.summary ? data.data.summary : '<?php echo esc_js( __( 'Starter responses installed.', 'neoadaptive-ai-support' ) ); ?>';
				if (typeof ecomaiShowToast === 'function') ecomaiShowToast(summary, data.data && data.data.installed > 0 ? 'success' : 'info');
				window.location.reload();
			} catch (error) {
				installTemplatesBtn.disabled = false;
				installTemplatesBtn.innerHTML = originalLabel;
				if (typeof ecomaiShowToast === 'function') ecomaiShowToast('<?php echo esc_js( __( 'Network error while installing starter responses.', 'neoadaptive-ai-support' ) ); ?>', 'error');
				else alert('<?php echo esc_js( __( 'Network error while installing starter responses.', 'neoadaptive-ai-support' ) ); ?>');
			}
		});
	}

	// Sync category dropdown <-> hidden text input.
	function setCategoryValue(catVal) {
		if (!catVal) {
			categorySelect.value = '';
			categoryInput.value = '';
			categoryInput.style.display = 'none';
			return;
		}
		// Try to find a matching option in the dropdown.
		let matched = false;
		for (let i = 0; i < categorySelect.options.length; i++) {
			if (categorySelect.options[i].value === catVal) {
				categorySelect.value = catVal;
				matched = true;
				break;
			}
		}
		if (matched) {
			categoryInput.value = '';
			categoryInput.style.display = 'none';
		} else {
			// Existing category that isn't in the dropdown options — fall back to "Create new".
			categorySelect.value = '__new__';
			categoryInput.value = catVal;
			categoryInput.style.display = '';
		}
		// Note: visibility sync runs after this in the calling code.
	}

	const deleteCatBtn = document.getElementById('ecomai-btn-delete-category');

	function syncDeleteCategoryVisibility() {
		// Only show the delete button when an existing real category is selected
		// (not "— No category —" and not "+ Create a new one…").
		const v = categorySelect.value;
		const showable = v && v !== '__new__';
		deleteCatBtn.style.display = showable ? '' : 'none';
	}

	categorySelect.addEventListener('change', () => {
		if (categorySelect.value === '__new__') {
			categoryInput.style.display = '';
			categoryInput.focus();
		} else {
			categoryInput.style.display = 'none';
			categoryInput.value = '';
		}
		syncDeleteCategoryVisibility();
	});

	deleteCatBtn.addEventListener('click', async () => {
		const catName = categorySelect.value;
		if (!catName || catName === '__new__') return;

		const confirmFn = window.ecomaiConfirm || ((title, body) => Promise.resolve(window.confirm(body)));
		const ok = await confirmFn(
			'<?php echo esc_js( __( 'Delete category', 'neoadaptive-ai-support' ) ); ?>',
			'<?php echo esc_js( __( 'Delete category', 'neoadaptive-ai-support' ) ); ?> "' + catName + '"? <?php echo esc_js( __( 'Responses using this category will keep their content but the category will be cleared.', 'neoadaptive-ai-support' ) ); ?>',
			'<?php echo esc_js( __( 'Delete', 'neoadaptive-ai-support' ) ); ?>',
			'danger'
		);
		if (!ok) return;

		try {
			const fd = new FormData();
			fd.append('action', 'ecomai_delete_canned_category');
			fd.append('nonce', nonce);
			fd.append('category', catName);
			const res = await fetch(ajaxUrl, { method: 'POST', credentials: 'same-origin', body: fd });
			const data = await res.json();
			if (!data || !data.success) throw new Error('failed');

			// Remove option from both the modal dropdown and the page filter dropdown.
			[categorySelect, document.getElementById('ecomai-filter-category')].forEach(sel => {
				if (!sel) return;
				for (let i = sel.options.length - 1; i >= 0; i--) {
					if (sel.options[i].value === catName) sel.remove(i);
				}
			});

			// Clear the category cell on every visible row that used it.
			document.querySelectorAll('.ecomai-canned-row[data-category="' + CSS.escape(catName) + '"]').forEach(row => {
				row.dataset.category = '';
				const cell = row.querySelector('.ecomai-canned-category');
				if (cell) cell.textContent = '—';
			});

			// Reset the modal dropdown to "— No category —".
			categorySelect.value = '';
			syncDeleteCategoryVisibility();

			if (typeof window.ecomaiShowToast === 'function') {
				window.ecomaiShowToast('<?php echo esc_js( __( 'Category deleted', 'neoadaptive-ai-support' ) ); ?>', 'success');
			}
		} catch (err) {
			if (typeof window.ecomaiShowToast === 'function') {
				window.ecomaiShowToast('<?php echo esc_js( __( 'Failed to delete category', 'neoadaptive-ai-support' ) ); ?>', 'error');
			}
		}
	});

	function openModal() { modal.classList.remove('ecomai-hidden'); }
	function closeModal() { modal.classList.add('ecomai-hidden'); }

	// Open modal for new response
	document.getElementById('ecomai-btn-add-response').addEventListener('click', () => {
		document.getElementById('ecomai-modal-title').textContent = '<?php echo esc_js( __( 'Add Canned Response', 'neoadaptive-ai-support' ) ); ?>';
		document.getElementById('ecomai-response-id').value = '';
		form.reset();
		setCategoryValue('');
		syncDeleteCategoryVisibility();
		document.getElementById('ecomai-response-active').checked = true;
		openModal();
	});

	// Open modal for edit
	document.addEventListener('click', (e) => {
		if (e.target.classList.contains('ecomai-btn-edit-response')) {
			const id = e.target.dataset.id;
			const row = document.querySelector(`[data-id="${id}"]`);

			document.getElementById('ecomai-modal-title').textContent = '<?php echo esc_js( __( 'Edit Canned Response', 'neoadaptive-ai-support' ) ); ?>';
			document.getElementById('ecomai-response-id').value = id;
			document.getElementById('ecomai-response-title').value = row.querySelector('.ecomai-canned-title').textContent;
			setCategoryValue(row.dataset.category || '');
			syncDeleteCategoryVisibility();
			document.getElementById('ecomai-response-active').checked = parseInt(row.dataset.active) === 1;

			// Load full content via AJAX
			fetch(ajaxUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({
					action: 'ecomai_get_canned_response',
					nonce: nonce,
					id: id
				})
			})
			.then(r => r.json())
			.then(data => {
				if (data.success) {
					document.getElementById('ecomai-response-content').value = data.data.content;
				}
			});

			openModal();
		}
	});

	// Close modal
	document.querySelector('#ecomai-modal-response .ecomai-modal-close').addEventListener('click', closeModal);
	document.getElementById('ecomai-btn-close-modal').addEventListener('click', closeModal);

	// Helpers: the DOM is updated in place after every AJAX change, without
	// reloading the page.
	function ecomaiEscapeHtml(s) {
		return String(s == null ? '' : s)
			.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}
	function ecomaiTrimWords(str, max) {
		const words = String(str || '').trim().split(/\s+/);
		if (words.length <= max) return words.join(' ');
		return words.slice(0, max).join(' ') + '…';
	}
	function ecomaiEnsureTableNotEmpty() {
		// If the empty-state row is present and we just added a real row,
		// remove it.
		const tbody = document.getElementById('ecomai-canned-tbody');
		if (!tbody) return;
		const realRows = tbody.querySelectorAll('tr.ecomai-canned-row').length;
		const emptyRow = tbody.querySelector('tr > td[colspan="7"]');
		if (realRows > 0 && emptyRow) {
			emptyRow.parentNode.remove();
		} else if (realRows === 0 && !emptyRow) {
			tbody.innerHTML = '<tr><td colspan="7" style="text-align: center; padding: 20px;">'
				+ '<?php echo esc_js( __( 'No canned responses yet. Click "Add Canned Response" to create one.', 'neoadaptive-ai-support' ) ); ?>'
				+ '</td></tr>';
		}
	}
	function ecomaiBuildCannedRow(id, title, content, category, active) {
		const tr = document.createElement('tr');
		tr.className = 'ecomai-canned-row';
		// Note: draggable is set dynamically by mousedown on the drag handle, not statically.
		tr.dataset.id = id;
		tr.dataset.category = category || '';
		tr.dataset.active = active ? '1' : '0';
		tr.innerHTML =
			'<td class="ecomai-canned-drag-handle" title="<?php echo esc_js( __( 'Drag to reorder', 'neoadaptive-ai-support' ) ); ?>">'
				+ '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" style="opacity:0.4;cursor:grab;">'
				+ '<line x1="8" y1="6" x2="21" y2="6"></line><line x1="8" y1="12" x2="21" y2="12"></line>'
				+ '<line x1="8" y1="18" x2="21" y2="18"></line><line x1="3" y1="6" x2="3.01" y2="6"></line>'
				+ '<line x1="3" y1="12" x2="3.01" y2="12"></line><line x1="3" y1="18" x2="3.01" y2="18"></line>'
				+ '</svg>'
			+ '</td>'
			+ '<td class="ecomai-canned-title">' + ecomaiEscapeHtml(title) + '</td>'
			+ '<td class="ecomai-canned-content">' + ecomaiEscapeHtml(ecomaiTrimWords(content, 20)) + '</td>'
			+ '<td class="ecomai-canned-category">' + ecomaiEscapeHtml(category || '—') + '</td>'
			+ '<td class="ecomai-canned-usage" style="text-align: center;">0</td>'
			+ '<td class="ecomai-canned-status">'
				+ '<div style="display:flex;align-items:center;gap:8px;">'
					+ '<label style="position:relative;display:inline-block;width:44px;height:24px;margin:0;">'
						+ '<input type="checkbox" class="ecomai-canned-status-toggle" data-id="' + id + '" ' + (active ? 'checked' : '') + ' style="opacity:0;width:0;height:0;">'
						+ '<span style="position:absolute;cursor:pointer;top:0;left:0;right:0;bottom:0;background-color:#ccc;transition:0.3s;border-radius:24px;" class="ecomai-toggle-slider"></span>'
						+ '<span style="position:absolute;content:\'\';height:18px;width:18px;left:3px;bottom:3px;background-color:white;transition:0.3s;border-radius:50%;top:50%;transform:translateY(-50%);" class="ecomai-toggle-circle"></span>'
					+ '</label>'
					+ '<span class="ecomai-canned-status-text" style="font-size:12px;font-weight:500;min-width:80px;display:flex;align-items:center;gap:6px;">'
						+ (active
							? '<span style="color:#10b981;font-size:16px;">🟢</span><span style="color:#10b981;"><?php echo esc_js( __( 'On', 'neoadaptive-ai-support' ) ); ?></span>'
							: '<span style="color:#ef4444;font-size:16px;">🔴</span><span style="color:#ef4444;"><?php echo esc_js( __( 'Off', 'neoadaptive-ai-support' ) ); ?></span>')
					+ '</span>'
				+ '</div>'
			+ '</td>'
			+ '<td class="ecomai-canned-actions">'
				+ '<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-btn-edit-response" data-id="' + id + '"><?php echo esc_js( __( 'Edit', 'neoadaptive-ai-support' ) ); ?></button> '
				+ '<button type="button" class="ecomai-btn ecomai-btn-xs ecomai-btn-ghost ecomai-btn-delete-response" style="color:var(--ecomai-danger);" data-id="' + id + '"><?php echo esc_js( __( 'Delete', 'neoadaptive-ai-support' ) ); ?></button>'
			+ '</td>';
		return tr;
	}
	function ecomaiUpdateCannedRow(id, title, content, category, active) {
		const row = document.querySelector('.ecomai-canned-row[data-id="' + id + '"]');
		if (!row) return false;
		row.dataset.category = category || '';
		row.dataset.active = active ? '1' : '0';
		row.querySelector('.ecomai-canned-title').textContent = title;
		row.querySelector('.ecomai-canned-content').textContent = ecomaiTrimWords(content, 20);
		row.querySelector('.ecomai-canned-category').textContent = category || '—';
		const toggle = row.querySelector('.ecomai-canned-status-toggle');
		if (toggle) toggle.checked = !!active;
		const txt = row.querySelector('.ecomai-canned-status-text');
		if (txt) {
			txt.innerHTML = active
				? '<span style="color:#10b981;font-size:16px;">🟢</span><span style="color:#10b981;"><?php echo esc_js( __( 'On', 'neoadaptive-ai-support' ) ); ?></span>'
				: '<span style="color:#ef4444;font-size:16px;">🔴</span><span style="color:#ef4444;"><?php echo esc_js( __( 'Off', 'neoadaptive-ai-support' ) ); ?></span>';
		}
		return true;
	}

	// Enter in the form saves, like the Save button.
	document.getElementById('ecomai-form-response').addEventListener('submit', (e) => {
		e.preventDefault();
		document.getElementById('ecomai-btn-save-response').click();
	});

	// Save response
	document.getElementById('ecomai-btn-save-response').addEventListener('click', async () => {
		const id = document.getElementById('ecomai-response-id').value;
		const title = document.getElementById('ecomai-response-title').value.trim();
		const content = document.getElementById('ecomai-response-content').value.trim();
		// Resolve category: if dropdown is "Create new" use the text input; else use the dropdown value.
		const selVal = categorySelect.value;
		const category = (selVal === '__new__')
			? categoryInput.value.trim()
			: selVal;
		const active = document.getElementById('ecomai-response-active').checked ? 1 : 0;

		if (!title || !content) {
			alert('<?php echo esc_js( __( 'Title and content are required', 'neoadaptive-ai-support' ) ); ?>');
			return;
		}

		const action = id ? 'ecomai_update_canned_response' : 'ecomai_create_canned_response';
		const body = new URLSearchParams({
			action: action,
			nonce: nonce,
			title: title,
			content: content,
			category: category,
			active: active
		});

		if (id) {
			body.append('id', id);
		}

		try {
			const response = await fetch(ajaxUrl, { method: 'POST', body });
			const data = await response.json();

			if (data.success) {
				if (id) {
					// Update existing row in place.
					ecomaiUpdateCannedRow(id, title, content, category, active);
				} else {
					// Insert new row at the top of the tbody.
					const newId = data.data && data.data.id ? data.data.id : 0;
					const tbody = document.getElementById('ecomai-canned-tbody');
					if (tbody && newId) {
						tbody.insertBefore(ecomaiBuildCannedRow(newId, title, content, category, active), tbody.firstChild);
						ecomaiEnsureTableNotEmpty();
						// Bind the drag-and-drop listeners to the new row. initDragDrop()
						// skips rows already marked dataset.dragBound.
						if (typeof initDragDrop === 'function') {
							initDragDrop();
						}
					}
				}
				closeModal();
			} else {
				alert(data.data?.message || '<?php echo esc_js( __( 'Error saving response', 'neoadaptive-ai-support' ) ); ?>');
			}
		} catch (error) {
			alert('<?php echo esc_js( __( 'Error saving response', 'neoadaptive-ai-support' ) ); ?>');
		}
	});

	// Delete response
	document.addEventListener('click', async (e) => {
		if (e.target.classList.contains('ecomai-btn-delete-response')) {
			const id = e.target.dataset.id;

			if ( ! await window.ecomaiConfirm( '<?php echo esc_js( __( 'Delete Response', 'neoadaptive-ai-support' ) ); ?>', '<?php echo esc_js( __( 'Are you sure you want to delete this response?', 'neoadaptive-ai-support' ) ); ?>', '<?php echo esc_js( __( 'Delete', 'neoadaptive-ai-support' ) ); ?>', 'danger' ) ) {
				return;
			}

			fetch(ajaxUrl, {
				method: 'POST',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({
					action: 'ecomai_delete_canned_response',
					nonce: nonce,
					id: id
				})
			})
			.then(r => r.json())
			.then(data => {
				if (data.success) {
					// Remove row from DOM instead of reloading the page.
					const row = document.querySelector('.ecomai-canned-row[data-id="' + id + '"]');
					if (row) row.remove();
					ecomaiEnsureTableNotEmpty();
				} else {
					alert(data.data?.message || '<?php echo esc_js( __( 'Error deleting response', 'neoadaptive-ai-support' ) ); ?>');
				}
			});
		}
	});

	// Filter responses
	const categoryFilter = document.getElementById('ecomai-filter-category');
	const activeFilter = document.getElementById('ecomai-filter-active');

	function applyFilters() {
		const category = categoryFilter.value;
		const active = activeFilter.value;

		document.querySelectorAll('.ecomai-canned-row').forEach(row => {
			let show = true;

			if (category && row.dataset.category !== category) {
				show = false;
			}

			if (active !== '' && parseInt(row.dataset.active) !== parseInt(active)) {
				show = false;
			}

			row.style.display = show ? '' : 'none';
		});
	}

	categoryFilter?.addEventListener('change', applyFilters);
	activeFilter?.addEventListener('change', applyFilters);

	// Per-row status toggle — flips active/inactive without reload.
	document.addEventListener('change', async (e) => {
		const toggle = e.target;
		if (!toggle.classList || !toggle.classList.contains('ecomai-canned-status-toggle')) return;
		const id = parseInt(toggle.dataset.id, 10);
		if (!id) return;
		const newActive = toggle.checked ? 1 : 0;
		const row = toggle.closest('.ecomai-canned-row');
		const txt = row?.querySelector('.ecomai-canned-status-text');
		const priorHtml = txt ? txt.innerHTML : '';

		const activeHtml = '<span style="color:#10b981;font-size:16px;">🟢</span><span style="color:#10b981;"><?php echo esc_js( __( 'On', 'neoadaptive-ai-support' ) ); ?></span>';
		const inactiveHtml = '<span style="color:#ef4444;font-size:16px;">🔴</span><span style="color:#ef4444;"><?php echo esc_js( __( 'Off', 'neoadaptive-ai-support' ) ); ?></span>';
		if (txt) txt.innerHTML = newActive ? activeHtml : inactiveHtml;
		if (row) row.dataset.active = String(newActive);

		try {
			const fd = new FormData();
			fd.append('action', 'ecomai_toggle_canned_response_active');
			fd.append('nonce', '<?php echo esc_js( wp_create_nonce( 'ecomai_admin_nonce' ) ); ?>');
			fd.append('id', id);
			fd.append('active', newActive);
			const res = await fetch(ajaxurl, { method: 'POST', credentials: 'same-origin', body: fd });
			const data = await res.json();
			if (!data || !data.success) throw new Error('failed');
			if (typeof window.ecomaiShowToast === 'function') {
				window.ecomaiShowToast(newActive ? '<?php echo esc_js( __( 'Activated', 'neoadaptive-ai-support' ) ); ?>' : '<?php echo esc_js( __( 'Deactivated', 'neoadaptive-ai-support' ) ); ?>', 'success');
			}
		} catch (err) {
			toggle.checked = !newActive;
			if (txt) txt.innerHTML = priorHtml;
			if (row) row.dataset.active = String(newActive ? 0 : 1);
			if (typeof window.ecomaiShowToast === 'function') {
				window.ecomaiShowToast('<?php echo esc_js( __( 'Failed to update status', 'neoadaptive-ai-support' ) ); ?>', 'error');
			}
		}
	});

	// ── Drag-and-Drop Reorder ──
	// Only the drag handle (.ecomai-canned-drag-handle) initiates a drag — clicking
	// anywhere else on the row remains free for selecting text and clicking
	// buttons. The row's `draggable` attribute is toggled on mousedown of the
	// handle and cleared on mouseup / dragend so the rest of the row stays
	// non-draggable. Drop position is tracked via a single placeholder
	// indicator (no live DOM swaps during dragover), and the actual move
	// happens once on `drop` so the visual feels stable instead of jittery.
	const tbody = document.getElementById('ecomai-canned-tbody');
	let draggedRow = null;
	let dropTarget = null;
	let dropPosition = 'above'; // 'above' | 'below'

	function clearDropIndicators() {
		tbody.querySelectorAll('.ecomai-canned-row').forEach(r => {
			r.classList.remove('ecomai-drop-above', 'ecomai-drop-below');
		});
	}

	// Delegate handle mousedown → set draggable on the parent row.
	tbody.addEventListener('mousedown', (e) => {
		const handle = e.target.closest('.ecomai-canned-drag-handle');
		if (!handle) return;
		const row = handle.closest('.ecomai-canned-row');
		if (!row) return;
		row.setAttribute('draggable', 'true');
		handle.classList.add('ecomai-grabbing');
	});

	// Clear draggable when the user releases without dragging.
	document.addEventListener('mouseup', () => {
		tbody.querySelectorAll('.ecomai-canned-row[draggable="true"]').forEach(r => {
			if (r !== draggedRow) r.removeAttribute('draggable');
		});
		tbody.querySelectorAll('.ecomai-canned-drag-handle.ecomai-grabbing').forEach(h => {
			h.classList.remove('ecomai-grabbing');
		});
	});

	function initDragDrop() {
		tbody.querySelectorAll('.ecomai-canned-row').forEach(row => {
			if (row.dataset.dragBound) return;
			row.dataset.dragBound = '1';

			row.addEventListener('dragstart', (e) => {
				if (row.getAttribute('draggable') !== 'true') {
					e.preventDefault();
					return;
				}
				draggedRow = row;
				row.classList.add('ecomai-dragging');
				e.dataTransfer.effectAllowed = 'move';
				try { e.dataTransfer.setData('text/plain', row.dataset.id); } catch (err) {}
			});

			row.addEventListener('dragend', () => {
				if (draggedRow) draggedRow.classList.remove('ecomai-dragging');
				draggedRow = null;
				dropTarget = null;
				clearDropIndicators();
				row.removeAttribute('draggable');
			});

			row.addEventListener('dragover', (e) => {
				if (!draggedRow || draggedRow === row) return;
				e.preventDefault();
				e.dataTransfer.dropEffect = 'move';

				const rect = row.getBoundingClientRect();
				const midY = rect.top + rect.height / 2;
				const newPos = e.clientY < midY ? 'above' : 'below';

				if (dropTarget !== row || dropPosition !== newPos) {
					clearDropIndicators();
					dropTarget = row;
					dropPosition = newPos;
					row.classList.add(newPos === 'above' ? 'ecomai-drop-above' : 'ecomai-drop-below');
				}
			});

			row.addEventListener('dragleave', (e) => {
				// Only clear if leaving the row entirely, not just moving between cells.
				if (!row.contains(e.relatedTarget)) {
					row.classList.remove('ecomai-drop-above', 'ecomai-drop-below');
				}
			});

			row.addEventListener('drop', (e) => {
				e.preventDefault();
				if (!draggedRow || !dropTarget || draggedRow === dropTarget) {
					clearDropIndicators();
					return;
				}
				if (dropPosition === 'above') {
					tbody.insertBefore(draggedRow, dropTarget);
				} else {
					tbody.insertBefore(draggedRow, dropTarget.nextSibling);
				}
				clearDropIndicators();
				saveOrder();
			});
		});
	}

	function saveOrder() {
		const rows = tbody.querySelectorAll('.ecomai-canned-row');
		const fd = new FormData();
		fd.append('action', 'ecomai_reorder_canned_responses');
		fd.append('nonce', nonce);
		rows.forEach((r, i) => {
			fd.append('order[' + i + ']', r.dataset.id);
		});

		fetch(ajaxUrl, {
			method: 'POST',
			body: fd
		})
		.then(r => r.json())
		.then(data => {
			if (data.success) {
				// Brief visual feedback
				tbody.style.outline = '2px solid #10b981';
				setTimeout(() => { tbody.style.outline = ''; }, 600);
			} else {
				console.error('Reorder failed:', data);
			}
		})
		.catch(err => console.error('Reorder error:', err));
	}

	initDragDrop();
})();
<?php ECOMAI_Assets::print_captured_script( 'ecomai-canned-responses-script' ); ?>
