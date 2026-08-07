/**
 * CaseCraft AI — cart & checkout enhancement.
 *
 * Server-side rendering already surfaces the design summary in classic
 * AND block carts (the item-data filter feeds the Store API). This file
 * adds the one client-side affordance worth having:
 *
 *   Design preview lightbox — clicking the design thumbnail anywhere on
 *   cart/checkout (classic tables or block re-renders) opens an
 *   accessible full-size preview: backdrop, close button, Escape/
 *   backdrop-click dismissal, focus trap to the close control, and body
 *   scroll lock. Event DELEGATION on document keeps it working through
 *   block-cart DOM re-renders with no observers.
 *
 * Self-contained: its ~20 lines of styles are injected once, so the
 * feature has no CSS-file dependency.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	var STYLE_ID = 'casecraft-ai-cart-lightbox-style';

	if (document.getElementById(STYLE_ID)) {
		return; // Already initialized.
	}

	var style = document.createElement('style');
	style.id = STYLE_ID;
	style.textContent = [
		'.casecraft-ai-lightbox{position:fixed;inset:0;z-index:999995;display:flex;align-items:center;justify-content:center;padding:24px;}',
		'.casecraft-ai-lightbox__backdrop{position:absolute;inset:0;background:rgba(23,24,28,.6);backdrop-filter:blur(2px);}',
		'.casecraft-ai-lightbox__figure{position:relative;max-width:min(560px,92vw);max-height:86vh;background:#fff;border-radius:12px;padding:12px;box-shadow:0 24px 64px rgba(23,24,28,.25);}',
		'.casecraft-ai-lightbox__figure img{display:block;max-width:100%;max-height:calc(86vh - 24px);object-fit:contain;border-radius:8px;}',
		'.casecraft-ai-lightbox__close{position:absolute;top:-14px;right:-14px;width:34px;height:34px;border:none;border-radius:50%;background:#17181c;color:#fff;font-size:16px;line-height:1;cursor:pointer;display:flex;align-items:center;justify-content:center;}',
	].join('\n');
	document.head.appendChild(style);

	/* ================= Lightbox ================= */

	var overlay = null;
	var lastFocused = null;

	function close() {
		if (!overlay) {
			return;
		}
		document.removeEventListener('keydown', onKeydown, true);
		overlay.remove();
		overlay = null;
		document.body.style.overflow = '';
		if (lastFocused && lastFocused.focus) {
			lastFocused.focus();
		}
		lastFocused = null;
	}

	function onKeydown(e) {
		if (e.key === 'Escape') {
			e.preventDefault();
			close();
			return;
		}
		// Minimal focus trap: keep Tab on the close button.
		if (e.key === 'Tab' && overlay) {
			e.preventDefault();
			var btn = overlay.querySelector('.casecraft-ai-lightbox__close');
			if (btn) {
				btn.focus();
			}
		}
	}

	function open(src, alt) {
		if (overlay) {
			close();
		}

		lastFocused = document.activeElement;

		overlay = document.createElement('div');
		overlay.className = 'casecraft-ai-lightbox';
		overlay.setAttribute('role', 'dialog');
		overlay.setAttribute('aria-modal', 'true');
		overlay.setAttribute('aria-label', alt || 'Design preview');

		var backdrop = document.createElement('div');
		backdrop.className = 'casecraft-ai-lightbox__backdrop';
		backdrop.addEventListener('click', close);

		var figure = document.createElement('div');
		figure.className = 'casecraft-ai-lightbox__figure';

		var img = document.createElement('img');
		img.src = src;
		img.alt = alt || 'Design preview';

		var closeBtn = document.createElement('button');
		closeBtn.type = 'button';
		closeBtn.className = 'casecraft-ai-lightbox__close';
		closeBtn.setAttribute('aria-label', 'Close preview');
		closeBtn.textContent = '✕';
		closeBtn.addEventListener('click', close);

		figure.appendChild(img);
		figure.appendChild(closeBtn);
		overlay.appendChild(backdrop);
		overlay.appendChild(figure);
		document.body.appendChild(overlay);

		document.body.style.overflow = 'hidden';
		document.addEventListener('keydown', onKeydown, true);
		closeBtn.focus();
	}

	/* ================= Delegated triggers ================= */

	document.addEventListener('click', function (e) {
		var trigger = e.target.closest(
			'a.casecraft-ai-cart-design__thumb, a.casecraft-ai-order-design__thumb, a.casecraft-ai-saved-design__thumb'
		);

		if (!trigger) {
			return;
		}

		e.preventDefault();

		var imgEl = trigger.querySelector('img');
		var src = trigger.getAttribute('href') || (imgEl ? imgEl.src : '');

		if (src) {
			open(src, imgEl ? imgEl.alt : '');
		}
	});
})();
