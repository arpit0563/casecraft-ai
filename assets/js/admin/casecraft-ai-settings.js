/**
 * CaseCraft AI — Settings screen enhancements.
 *
 * Progressive enhancements only; the Settings API form works fully
 * without this file:
 *
 *   1. Accent color readout — the hex <code> beside the color input
 *      tracks the picker live.
 *   2. Destructive-uninstall guard — submitting with "Remove data on
 *      uninstall" enabled requires an explicit confirmation.
 *   3. Retention hint — setting design retention to 0 shows a contextual
 *      note that automatic cleanup is disabled.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	var screen = document.getElementById('casecraft-ai-admin-settings');

	if (!screen) {
		return;
	}

	var form = screen.querySelector('form.casecraft-ai-settings-form') || screen.querySelector('form');

	/* ================= Accent color readout ================= */

	var colorInput = screen.querySelector('#casecraft-ai-setting-accent_color');

	if (colorInput) {
		var readout = colorInput.parentNode.querySelector('code');

		if (readout) {
			colorInput.addEventListener('input', function () {
				readout.textContent = colorInput.value;
			});
		}
	}

	/* ================= Retention hint ================= */

	var retentionInput = screen.querySelector('#casecraft-ai-setting-design_retention_days');

	if (retentionInput) {
		var hint = document.createElement('p');
		hint.className = 'description casecraft-ai-retention-hint';
		hint.style.cssText = 'margin-top:4px;color:#b26200;font-weight:600;';
		hint.textContent = 'Automatic cleanup is disabled — draft designs are kept forever.';
		hint.hidden = retentionInput.value !== '0';
		retentionInput.closest('td').appendChild(hint);

		retentionInput.addEventListener('input', function () {
			hint.hidden = retentionInput.value !== '0';
		});
	}

	/* ================= Destructive uninstall guard ================= */

	if (form) {
		var uninstallCheckbox = screen.querySelector('#casecraft-ai-setting-delete_data_on_uninstall');

		form.addEventListener('submit', function (e) {
			if (!uninstallCheckbox || !uninstallCheckbox.checked) {
				return;
			}

			var ok = window.confirm(
				'WARNING: "Remove data on uninstall" is enabled.\n\n' +
				'If the plugin is ever DELETED, all CaseCraft AI tables, settings, ' +
				'and every stored customer design will be permanently erased.\n\n' +
				'Save anyway?'
			);

			if (!ok) {
				e.preventDefault();
			}
		});
	}
})();
