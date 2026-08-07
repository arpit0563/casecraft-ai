/**
 * CaseCraft AI — shared admin utilities.
 *
 * Loaded on every CaseCraft AI screen + product edit screens. Provides:
 *
 *   1. Media-library pickers for attachment-ID fields
 *      ([data-casecraft-media-select] / [data-casecraft-media-clear]
 *      with [data-casecraft-target] + [data-casecraft-preview]).
 *      Serves the brand logo, mockup image, printable mask, and the
 *      product tab fields.
 *   2. AJAX status toggles for brand/model rows
 *      ([data-casecraft-toggle]): the no-JS fallback form is kept in
 *      sync (hidden enable input + button label + badge), so behavior
 *      is identical with or without JS.
 *   3. Persistent-notice dismissal (.casecraft-ai-notice with
 *      data-casecraft-notice-id) through the nonced AJAX endpoint.
 *   4. A tiny admin ajax client with unified error surfacing.
 *
 * Localized object: CaseCraftAIAdmin { ajaxUrl, nonce, i18n }.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	var settings = window.CaseCraftAIAdmin;

	if (!settings || !settings.ajaxUrl) {
		return;
	}

	/* ================= AJAX client ================= */

	function adminAjax(params) {
		var body = new URLSearchParams();
		body.append('nonce', settings.nonce);
		Object.keys(params).forEach(function (key) {
			if (params[key] !== undefined && params[key] !== null) {
				body.append(key, String(params[key]));
			}
		});

		return fetch(settings.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		})
			.then(function (res) {
				return res.json().catch(function () {
					return null;
				});
			})
			.then(function (data) {
				if (!data || data.success === false) {
					var msg =
						(data && data.data && data.data.message) ||
						settings.i18n.genericError;
					throw new Error(msg);
				}
				return data.data || {};
			});
	}

	function alertError(message) {
		// Admin screens: visible, native, impossible to miss.
		window.alert(message || settings.i18n.genericError);
	}

	/* ================= Media pickers ================= */

	function openMediaPicker(targetSelector, previewSelector, title) {
		if (!window.wp || !wp.media) {
			return;
		}

		var frame = wp.media({
			title: title || 'CaseCraft AI',
			multiple: false,
			library: { type: 'image' },
			button: { text: title || 'Select' },
		});

		frame.on('select', function () {
			var attachment = frame.state().get('selection').first().toJSON();
			var target = document.querySelector(targetSelector);
			var preview = previewSelector ? document.querySelector(previewSelector) : null;

			if (target) {
				target.value = String(attachment.id);

				var changeEvent = document.createEvent('Event');
				changeEvent.initEvent('change', true, true);
				target.dispatchEvent(changeEvent);
			}

			if (preview) {
				var url = attachment.sizes && attachment.sizes.medium ? attachment.sizes.medium.url : attachment.url;
				if (preview.tagName === 'IMG') {
					preview.src = url;
					preview.hidden = false;
					preview.style.display = 'block';
				} else {
					var img = preview.querySelector('img') || document.createElement('img');
					img.src = url;
					preview.appendChild(img);
				}
			}
		});

		frame.open();
	}

	document.addEventListener('click', function (e) {
		var selectBtn = e.target.closest('[data-casecraft-media-select]');
		if (selectBtn) {
			e.preventDefault();
			openMediaPicker(
				selectBtn.getAttribute('data-casecraft-target'),
				selectBtn.getAttribute('data-casecraft-preview'),
				selectBtn.textContent.trim()
			);
			return;
		}

		var clearBtn = e.target.closest('[data-casecraft-media-clear]');
		if (clearBtn) {
			e.preventDefault();
			var target = document.querySelector(clearBtn.getAttribute('data-casecraft-target'));
			var preview = clearBtn.getAttribute('data-casecraft-preview')
				? document.querySelector(clearBtn.getAttribute('data-casecraft-preview'))
				: null;

			if (target) {
				target.value = '';
				var changeEvent = document.createEvent('Event');
				changeEvent.initEvent('change', true, true);
				target.dispatchEvent(changeEvent);
			}
			if (preview && preview.tagName === 'IMG') {
				preview.removeAttribute('src');
				preview.style.display = 'none';
			}
		}
	});

	/* ================= Row status toggles ================= */

	function detectToggleAction() {
		if (document.getElementById('casecraft-ai-admin-brands')) {
			return 'casecraft_ai_toggle_brand';
		}
		if (document.getElementById('casecraft-ai-admin-models')) {
			return 'casecraft_ai_toggle_model';
		}
		return null;
	}

	function rowState(row) {
		var badge = row.querySelector('.casecraft-ai-status');
		if (!badge) {
			return false;
		}
		return badge.classList.contains('casecraft-ai-status--enabled');
	}

	function applyRowState(row, enabled, label) {
		var badge = row.querySelector('.casecraft-ai-status');
		if (badge) {
			badge.classList.toggle('casecraft-ai-status--enabled', enabled);
			badge.classList.toggle('casecraft-ai-status--disabled', !enabled);
			badge.textContent = label;
		}

		// Keep the no-JS fallback form consistent.
		var fallback = row.querySelector('form [name="enable"]');
		if (fallback) {
			fallback.value = enabled ? '0' : '1';
		}
	}

	document.addEventListener('click', function (e) {
		var btn = e.target.closest('[data-casecraft-toggle]');
		if (!btn) {
			return;
		}

		var action = detectToggleAction();
		if (!action) {
			return; // Let the no-JS form submit normally.
		}

		e.preventDefault();

		var row = btn.closest('tr');
		if (!row) {
			return;
		}

		var id = btn.getAttribute('data-casecraft-toggle');
		var nonce = btn.getAttribute('data-casecraft-nonce') || settings.nonce;
		var currentlyEnabled = rowState(row);

		btn.disabled = true;

		adminAjax({
			action: action,
			nonce: nonce,
			brand_id: action === 'casecraft_ai_toggle_brand' ? id : undefined,
			model_id: action === 'casecraft_ai_toggle_model' ? id : undefined,
			enable: currentlyEnabled ? '' : '1',
		})
			.then(function (data) {
				applyRowState(row, !!data.enabled, data.label || (data.enabled ? 'Enabled' : 'Disabled'));
			})
			.catch(function (err) {
				alertError(err.message);
			})
			.then(function () {
				btn.disabled = false;
			});
	});

	/* ================= Persistent notice dismissal ================= */

	document.addEventListener('click', function (e) {
		var dismiss = e.target.closest('.casecraft-ai-notice .notice-dismiss');
		if (!dismiss) {
			return;
		}

		var notice = dismiss.closest('.casecraft-ai-notice');
		var noticeId = notice ? notice.getAttribute('data-casecraft-notice-id') : null;
		var nonce = notice ? notice.getAttribute('data-casecraft-nonce') : null;

		if (!noticeId) {
			return;
		}

		adminAjax({
			action: 'casecraft_ai_dismiss_notice',
			nonce: nonce || settings.nonce,
			notice_id: noticeId,
		}).catch(function () {
			// Visual dismissal already happened; persistence is best-effort.
		});
	});
})();
