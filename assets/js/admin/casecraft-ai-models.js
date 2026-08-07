/**
 * CaseCraft AI — Models screen enhancements.
 *
 * Progressive enhancements only; the screen is fully functional without
 * this file:
 *
 *   1. Live slug preview — same rules as the brands screen.
 *   2. Print calculator — the mm inputs show the exact export pixel
 *      dimensions at 300 DPI (the identical formula the client designer
 *      and the server verifier use: round(mm / 25.4 × dpi)), plus a
 *      megapixel estimate and a warning while either dimension is 0
 *      (exports require a defined print size).
 *   3. Instant list filter — client-side row filtering by model name or
 *      brand, complementing the server-side brand filter.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	var screen = document.getElementById('casecraft-ai-admin-models');

	if (!screen) {
		return;
	}

	/* ================= Slug suggestion ================= */

	function slugify(text) {
		return String(text)
			.toLowerCase()
			.normalize('NFKD')
			.replace(/[\u0300-\u036f]/g, '')
			.replace(/[^a-z0-9]+/g, '-')
			.replace(/^-+|-+$/g, '')
			.slice(0, 190);
	}

	var nameInput = screen.querySelector('#model_name');
	var slugInput = screen.querySelector('#model_slug');

	if (nameInput && slugInput) {
		var slugTouched = slugInput.value.trim() !== '';

		var hint = document.createElement('p');
		hint.className = 'description casecraft-ai-slug-hint';
		hint.style.marginTop = '4px';
		hint.hidden = true;
		slugInput.parentNode.appendChild(hint);

		function refreshHint() {
			if (slugTouched) {
				hint.hidden = true;
				return;
			}
			var suggestion = slugify(nameInput.value);
			if (suggestion) {
				hint.textContent = '→ ' + suggestion;
				hint.hidden = false;
			} else {
				hint.hidden = true;
			}
		}

		nameInput.addEventListener('input', refreshHint);
		slugInput.addEventListener('input', function () {
			slugTouched = slugInput.value.trim() !== '';
			refreshHint();
		});
		nameInput.addEventListener('blur', function () {
			if (!slugTouched && slugInput.value.trim() === '') {
				slugInput.value = slugify(nameInput.value);
				slugTouched = slugInput.value.trim() !== '';
				refreshHint();
			}
		});
	}

	/* ================= Print calculator ================= */

	var widthMm = screen.querySelector('#print_width_mm');
	var heightMm = screen.querySelector('#print_height_mm');
	var DPI = 300;

	if (widthMm && heightMm) {
		var calc = document.createElement('p');
		calc.className = 'description casecraft-ai-print-calc';
		calc.style.cssText = 'margin-top:8px;padding:8px 12px;background:#f6f7f9;border:1px solid #e2e4ea;border-radius:8px;';
		heightMm.closest('td').appendChild(calc);

		function refreshCalc() {
			var w = parseFloat(widthMm.value);
			var h = parseFloat(heightMm.value);

			if (!(w > 0) || !(h > 0)) {
				calc.textContent = '⚠ Set both print dimensions — exports require a defined print size.';
				calc.style.color = '#b26200';
				return;
			}

			var pxW = Math.round((w / 25.4) * DPI);
			var pxH = Math.round((h / 25.4) * DPI);
			var mp = ((pxW * pxH) / 1000000).toFixed(1);

			calc.style.color = '';
			calc.textContent =
				'Print export at 300 DPI: ' + pxW + ' × ' + pxH + ' px (' + mp + ' MP)';
		}

		widthMm.addEventListener('input', refreshCalc);
		heightMm.addEventListener('input', refreshCalc);
		refreshCalc();
	}

	/* ================= Instant list filter ================= */

	var table = screen.querySelector('table.casecraft-ai-table');

	if (table) {
		var filterBar = screen.querySelector('.casecraft-ai-filter-bar');
		var filterInput = document.createElement('input');
		filterInput.type = 'search';
		filterInput.placeholder = 'Filter models…';
		filterInput.setAttribute('aria-label', 'Filter models');

		if (filterBar) {
			filterBar.appendChild(filterInput);
		} else {
			var wrap = document.createElement('div');
			wrap.className = 'casecraft-ai-filter-bar';
			wrap.appendChild(filterInput);
			table.parentNode.insertBefore(wrap, table);
		}

		filterInput.addEventListener('input', function () {
			var needle = filterInput.value.trim().toLowerCase();
			var rows = table.querySelectorAll('tbody tr');

			rows.forEach(function (row) {
				var haystack = row.textContent.toLowerCase();
				row.hidden = needle !== '' && haystack.indexOf(needle) === -1;
			});
		});
	}
})();
