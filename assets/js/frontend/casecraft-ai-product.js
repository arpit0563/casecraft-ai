/**
 * CaseCraft AI — product page glue.
 *
 * Sits beside the designer (which owns its own overlay) and enforces the
 * one product-level rule: a customizable product cannot enter the cart
 * without a design.
 *
 *   - Intercepts the native add-to-cart click/submit on simple products
 *     (variable products are left to WooCommerce) and routes the shopper
 *     into the designer instead, with an inline explanation;
 *   - stands down automatically once the designer's own add-to-cart flow
 *     runs (it redirects away), and when the designer is disabled;
 *   - no-op everywhere the page isn't customizable — zero side effects.
 *
 * The designer deep-link re-open (?casecraft_design=…) is handled by the
 * designer core itself; this file never touches the overlay internals.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	var app = window.CaseCraftAI;

	if (!app || !app.config || !app.config.enabled) {
		return;
	}

	var body = document.body;

	if (!body.classList.contains('casecraft-ai-designer-page')) {
		return;
	}

	var NOTE_ID = 'casecraft-ai-atc-note';

	function showNote(message) {
		var existing = document.getElementById(NOTE_ID);
		if (existing) {
			existing.remove();
		}

		var note = document.createElement('div');
		note.id = NOTE_ID;
		note.className = 'casecraft-ai-shortcode-message';
		note.style.cssText = 'margin:10px 0;border-color:#ff6a00;';
		note.textContent = message;

		var forms = document.querySelectorAll('form.cart');
		if (forms.length) {
			forms[0].insertAdjacentElement('beforebegin', note);
		} else {
			body.appendChild(note);
		}

		window.setTimeout(function () {
			if (note.parentNode) {
				note.remove();
			}
		}, 6000);
	}

	function isVariableProductForm(form) {
		return !!(form && (form.querySelector('.variations') || form.querySelector('input[name="variation_id"]')));
	}

	function intercept(event) {
		var form = event.target.closest('form.cart');

		// Only simple-product carts; leave variable products to WooCommerce.
		if (isVariableProductForm(form)) {
			return;
		}

		// The designer's own flow redirects away after adding; if the
		// state says a design was attached this session, pass through.
		if (app.state && app.state.designKey && app.state.cartAdded) {
			return;
		}

		event.preventDefault();
		event.stopPropagation();

		var message = 'Please customize your case first — your design is printed exactly as you create it.';
		if (app.t) {
			message = app.t('addToCartRequiresDesign', message);
		}
		showNote(message);

		app.open();
	}

	// Click capture catches AJAX add-to-cart buttons before their handlers.
	document.addEventListener('click', function (e) {
		var button = e.target.closest('form.cart button[name="add-to-cart"], form.cart button[type="submit"], form.cart input[type="submit"]');
		if (button) {
			intercept(e);
		}
	}, true);

	// Submit capture covers themes that bypass the button event.
	document.addEventListener('submit', function (e) {
		if (e.target.matches && e.target.matches('form.cart')) {
			intercept(e);
		}
	}, true);
})();
