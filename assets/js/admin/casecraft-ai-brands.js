/**
 * CaseCraft AI — Brands screen enhancements.
 *
 * Progressive enhancements only; the screen is fully functional without
 * this file (server-rendered forms + no-JS toggles):
 *
 *   1. Live slug preview — while the name is typed and the slug field is
 *      untouched, a client-side slug suggestion (same rules as
 *      sanitize_title for ASCII names) is shown under the slug input.
 *      Editing the slug manually takes the suggestion offline.
 *   2. Instant list filter — a search box injected above the brands table
 *      filters rows by name or slug without a round-trip.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	var screen = document.getElementById('casecraft-ai-admin-brands');

	if (!screen) {
		return;
	}

	/* ================= Slug suggestion ================= */

	function slugify(text) {
		return String(text)
			.toLowerCase()
			.normalize('NFKD')
			.replace(/[\u0300-\u036f]/g, '') // strip diacritics
			.replace(/[^a-z0-9]+/g, '-')
			.replace(/^-+|-+$/g, '')
			.slice(0, 190);
	}

	var nameInput = screen.querySelector('#brand_name');
	var slugInput = screen.querySelector('#brand_slug');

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

		// Autofill the slug on blur when it's still empty.
		nameInput.addEventListener('blur', function () {
			if (!slugTouched && slugInput.value.trim() === '') {
				slugInput.value = slugify(nameInput.value);
				slugTouched = slugInput.value.trim() !== '';
				refreshHint();
			}
		});
	}

	/* ================= Instant list filter ================= */

	var table = screen.querySelector('table.casecraft-ai-table');

	if (table) {
		var filterWrap = document.createElement('div');
		filterWrap.className = 'casecraft-ai-filter-bar';
		filterWrap.style.marginTop = '14px';

		var filterInput = document.createElement('input');
		filterInput.type = 'search';
		filterInput.placeholder = 'Filter brands…';
		filterInput.setAttribute('aria-label', 'Filter brands');
		filterWrap.appendChild(filterInput);

		table.parentNode.insertBefore(filterWrap, table);

		filterInput.addEventListener('input', function () {
			var needle = filterInput.value.trim().toLowerCase();
			var rows = table.querySelectorAll('tbody tr');

			rows.forEach(function (row) {
				var nameCell = row.querySelector('td:nth-child(2)');
				var slugCell = row.querySelector('td:nth-child(3)');
				var haystack =
					((nameCell ? nameCell.textContent : '') + ' ' + (slugCell ? slugCell.textContent : '')).toLowerCase();
				row.hidden = needle !== '' && haystack.indexOf(needle) === -1;
			});
		});
	}
})();
