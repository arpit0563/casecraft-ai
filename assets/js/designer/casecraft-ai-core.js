/**
 * CaseCraft AI — Designer core (bootstrap).
 *
 * First module in the dependency chain. Responsibilities:
 *   - owns the window.CaseCraftAI namespace + module registration;
 *   - validates and exposes the localized CaseCraftAIConfig;
 *   - event bus + state store;
 *   - guest identity: 64-hex token generated client-side (crypto
 *     RNG), persisted in localStorage; only its SHA-256 hash ever
 *     reaches the server (hashed there — raw token stays here);
 *   - transport: REST-first JSON client with wp_rest nonce +
 *     X-CaseCraft-Token header, admin-ajax fallback for saves and
 *     add-to-cart on hosts blocking /wp-json/;
 *   - overlay lifecycle (open/close, scroll lock, focus), tab switching,
 *     toasts, loading overlay, price formatting, i18n accessor.
 *
 * Later modules register via CaseCraftAI.register(name, factory) and run
 * in registration order at boot.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	if (window.CaseCraftAI) {
		return; // Guard against double inclusion.
	}

	var config = window.CaseCraftAIConfig || null;
	var root = document.getElementById('casecraft-ai-designer');

	/* ================= Event bus ================= */

	var listeners = {};

	function on(event, fn) {
		if (!listeners[event]) {
			listeners[event] = [];
		}
		listeners[event].push(fn);
		return function off() {
			var list = listeners[event] || [];
			var i = list.indexOf(fn);
			if (i > -1) {
				list.splice(i, 1);
			}
		};
	}

	function emit(event, payload) {
		var list = (listeners[event] || []).slice();
		for (var i = 0; i < list.length; i++) {
			try {
				list[i](payload);
			} catch (err) {
				if (window.console && console.error) {
					console.error('[CaseCraftAI] listener error on "' + event + '":', err);
				}
			}
		}
	}

	/* ================= State ================= */

	var state = {
		booted: false,
		open: false,
		brand: null,        // { id, name, slug, logoUrl }
		model: null,        // catalog entry incl. mockup data
		designKey: null,    // public key once saved
		designId: 0,        // never sent anywhere; kept for reference only
		cartItemKey: null,  // set when editing an existing cart line
		dirty: false,
		saving: false,
		selectedTool: 'select',
	};

	/* ================= Guest token ================= */

	var TOKEN_STORAGE_KEY = 'casecraft_ai_guest_token';
	var cachedToken = null;

	function randomHex(bytes) {
		var arr = new Uint8Array(bytes);
		if (window.crypto && crypto.getRandomValues) {
			crypto.getRandomValues(arr);
		} else {
			for (var i = 0; i < bytes; i++) {
				arr[i] = Math.floor(Math.random() * 256);
			}
		}
		var hex = '';
		for (var j = 0; j < arr.length; j++) {
			hex += ('0' + arr[j].toString(16)).slice(-2);
		}
		return hex;
	}

	function guestToken() {
		if (cachedToken) {
			return cachedToken;
		}

		try {
			var stored = window.localStorage.getItem(TOKEN_STORAGE_KEY);
			if (stored && /^[a-f0-9]{64}$/.test(stored)) {
				cachedToken = stored;
				return cachedToken;
			}
		} catch (e) { /* storage unavailable — session-only token */ }

		cachedToken = randomHex(32);

		try {
			window.localStorage.setItem(TOKEN_STORAGE_KEY, cachedToken);
		} catch (e) { /* ignore */ }

		return cachedToken;
	}

	/* ================= Transport ================= */

	function base64EncodeUnicode(str) {
		return btoa(
			encodeURIComponent(str).replace(/%([0-9A-F]{2})/g, function (_, p1) {
				return String.fromCharCode(parseInt(p1, 16));
			})
		);
	}

	function restRequest(path, options) {
		options = options || {};
		var method = (options.method || 'GET').toUpperCase();
		var headers = {
			'X-WP-Nonce': config ? config.restNonce : '',
			'X-CaseCraft-Token': guestToken(),
		};

		if (options.body !== undefined && !(options.body instanceof FormData)) {
			headers['Content-Type'] = 'application/json';
		}

		if (options.headers) {
			for (var k in options.headers) {
				if (Object.prototype.hasOwnProperty.call(options.headers, k)) {
					headers[k] = options.headers[k];
				}
			}
		}

		return fetch(config.restUrl + path, {
			method: method,
			headers: headers,
			credentials: 'same-origin',
			body: options.body !== undefined
				? (options.body instanceof FormData ? options.body : JSON.stringify(options.body))
				: undefined,
		}).then(function (res) {
			return res.text().then(function (text) {
				var data = null;
				try {
					data = text ? JSON.parse(text) : null;
				} catch (e) { /* non-JSON response */ }

				if (!res.ok) {
					var err = new Error((data && data.message) || 'Request failed');
					err.code = (data && data.code) || 'http_' + res.status;
					err.status = res.status;
					throw err;
				}
				return data;
			});
		});
	}

	function ajaxPost(params) {
		var body = new URLSearchParams();
		for (var key in params) {
			if (Object.prototype.hasOwnProperty.call(params, key) && params[key] !== undefined && params[key] !== null) {
				body.append(key, String(params[key]));
			}
		}

		return fetch(config.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString(),
		}).then(function (res) {
			return res.json().catch(function () { return null; }).then(function (data) {
				if (!res.ok || !data) {
					var err = new Error((data && data.data && data.data.message) || 'Request failed');
					err.code = (data && data.data && data.data.code) || 'ajax_error';
					err.status = res.status;
					throw err;
				}
				if (data.success === false) {
					var derr = new Error((data.data && data.data.message) || 'Request failed');
					derr.code = (data.data && data.data.code) || 'ajax_error';
					throw derr;
				}
				return data.data !== undefined ? data.data : data;
			});
		});
	}

	function isTransportFailure(err) {
		// Network failures or a missing REST route (hosts blocking /wp-json/).
		return !err.status || err.status === 404 || err.status >= 500;
	}

	var api = {
		/** Generic REST call. */
		rest: restRequest,

		/** Upload one image file (REST primary, no fallback: multipart). */
		upload: function (file) {
			var form = new FormData();
			form.append('image', file);
			form.append('guestToken', guestToken());
			return restRequest('/uploads', { method: 'POST', body: form });
		},

		/** Save (create or update) a design; REST first, AJAX fallback. */
		saveDesign: function (payload) {
			var restBody = {
				design: payload.envelope,
				productId: payload.productId || 0,
				previewPng: payload.previewPng || '',
				saveForLater: payload.saveForLater ? 1 : 0,
				guestToken: guestToken(),
			};

			var promise;
			if (payload.designKey) {
				promise = restRequest('/designs/' + encodeURIComponent(payload.designKey), {
					method: 'POST',
					body: restBody,
				});
			} else {
				promise = restRequest('/designs', { method: 'POST', body: restBody });
			}

			return promise.catch(function (err) {
				if (!isTransportFailure(err)) {
					throw err;
				}
				// AJAX fallback: base64-encoded JSON survives WAF rules.
				return ajaxPost({
					action: 'casecraft_ai_save_design',
					nonce: config.ajaxNonce,
					designData: base64EncodeUnicode(JSON.stringify(payload.envelope)),
					designKey: payload.designKey || '',
					productId: payload.productId || 0,
					previewPng: payload.previewPng || '',
					saveForLater: payload.saveForLater ? '1' : '',
					guestToken: guestToken(),
				});
			});
		},

		/** Fetch a saved design for re-editing (REST only). */
		getDesign: function (designKey) {
			return restRequest('/designs/' + encodeURIComponent(designKey));
		},

		/** Export the print-ready PNG (base64 payload). REST-only: the
		 *  export pipeline has no admin-ajax mirror by design. */
		exportPrint: function (designKey, printPngBase64) {
			return restRequest('/designs/' + encodeURIComponent(designKey) + '/export', {
				method: 'POST',
				body: { printPng: printPngBase64, guestToken: guestToken() },
			});
		},

		/** Add to cart (AJAX endpoint is the canonical path). */
		addToCart: function (designKey, productId, quantity) {
			return ajaxPost({
				action: 'casecraft_ai_add_to_cart',
				nonce: config.ajaxNonce,
				wc_nonce: config.product ? config.product.wcAddToCartNonce : '',
				designKey: designKey,
				product_id: productId,
				quantity: quantity || 1,
				guestToken: guestToken(),
			});
		},
	};

	/* ================= i18n ================= */

	function t(key, fallback) {
		var strings = (config && config.i18n) || {};
		return strings[key] !== undefined ? strings[key] : (fallback || key);
	}

	/* ================= Price formatting ================= */

	function formatPrice(amount) {
		var p = (config && config.product) || {};
		var decimals = p.currencyDecimals !== undefined ? p.currencyDecimals : 2;
		var thousand = p.thousandSeparator || ',';
		var decimal = p.decimalSeparator || '.';
		var symbol = p.currencySymbol || '';
		var format = p.priceFormat || '%1$s%2$s';

		var fixed = Number(amount || 0).toFixed(decimals);
		var parts = fixed.split('.');
		var intPart = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, thousand);
		var num = intPart + (parts[1] ? decimal + parts[1] : '');

		return format.replace('%1$s', symbol).replace('%2$s', num);
	}

	/* ================= Overlay UI ================= */

	var lastFocused = null;

	function openDesigner() {
		if (!root || state.open) {
			return;
		}
		state.open = true;
		lastFocused = document.activeElement;

		root.hidden = false;
		// Force reflow so the display switch registers before the class.
		void root.offsetHeight; // eslint-disable-line no-void
		root.classList.add('is-open');
		document.body.classList.add('casecraft-ai-designer-open');
		document.body.style.overflow = 'hidden';

		var focusTarget = root.querySelector('.casecraft-ai-designer__close');
		if (focusTarget) {
			focusTarget.focus();
		}

		emit('designer:opened');
	}

	function closeDesigner() {
		if (!root || !state.open) {
			return;
		}
		state.open = false;
		root.classList.remove('is-open');
		root.hidden = true;
		document.body.classList.remove('casecraft-ai-designer-open');
		document.body.style.overflow = '';

		if (lastFocused && lastFocused.focus) {
			lastFocused.focus();
		}

		emit('designer:closed');
	}

	function toast(message, variant) {
		var holder = root ? root.querySelector('[data-casecraft-toasts]') : null;
		if (!holder) {
			return;
		}

		var el = document.createElement('div');
		el.className = 'casecraft-ai-toast' + (variant ? ' casecraft-ai-toast--' + variant : '');
		el.textContent = message;
		holder.appendChild(el);

		requestAnimationFrame(function () {
			el.classList.add('is-visible');
		});

		window.setTimeout(function () {
			el.classList.remove('is-visible');
			window.setTimeout(function () {
				if (el.parentNode) {
					el.parentNode.removeChild(el);
				}
			}, 250);
		}, 3200);
	}

	function loading(show, text) {
		var overlay = root ? root.querySelector('[data-casecraft-loading]') : null;
		if (!overlay) {
			return;
		}
		overlay.hidden = !show;
		if (show && text) {
			var label = overlay.querySelector('.casecraft-ai-designer__loading-text');
			if (label) {
				label.textContent = text;
			}
		}
	}

	/* ================= Tabs ================= */

	function activateTab(name) {
		if (!root) {
			return;
		}

		var tabs = root.querySelectorAll('[data-casecraft-tab]');
		for (var i = 0; i < tabs.length; i++) {
			var active = tabs[i].getAttribute('data-casecraft-tab') === name;
			tabs[i].classList.toggle('is-active', active);
			tabs[i].setAttribute('aria-selected', active ? 'true' : 'false');
		}

		var panels = root.querySelectorAll('[data-casecraft-panel]');
		for (var j = 0; j < panels.length; j++) {
			var show = panels[j].getAttribute('data-casecraft-panel') === name;
			panels[j].classList.toggle('is-active', show);
			panels[j].hidden = !show;
		}

		emit('panel:changed', name);
	}

	/* ================= Module registry ================= */

	var modules = [];
	var bootedOnce = false;

	function register(name, factory) {
		if (state.booted) {
			try {
				factory(CaseCraftAI);
			} catch (err) {
				if (window.console && console.error) {
					console.error('[CaseCraftAI] module "' + name + '" failed:', err);
				}
			}
			return;
		}
		modules.push({ name: name, factory: factory });
	}

	function boot() {
		if (bootedOnce) {
			return;
		}

		if (!config) {
			return;
		}

		// Resolve the shell lazily: footer scripts can execute BEFORE the
		// shell markup is parsed, so the top-level lookup may be stale.
		root = document.getElementById('casecraft-ai-designer');

		if (!root) {
			return;
		}

		bootedOnce = true;

		// Overlay controls (backdrop + close buttons).
		root.addEventListener('click', function (e) {
			var target = e.target.closest('[data-casecraft-close]');
			if (target) {
				closeDesigner();
			}
		});

		// CTA buttons anywhere on the page (product page + shortcodes).
		document.addEventListener('click', function (e) {
			var opener = e.target.closest('[data-casecraft-open-designer]');
			if (opener) {
				e.preventDefault();
				openDesigner();
			}
		});

		// Tab switching.
		var tabStrip = root.querySelector('.casecraft-ai-designer__tabs');
		if (tabStrip) {
			tabStrip.addEventListener('click', function (e) {
				var btn = e.target.closest('[data-casecraft-tab]');
				if (btn) {
					activateTab(btn.getAttribute('data-casecraft-tab'));
				}
			});
		}

		// Boot registered modules in registration order.
		for (var i = 0; i < modules.length; i++) {
			try {
				modules[i].factory(CaseCraftAI);
			} catch (err) {
				if (window.console && console.error) {
					console.error('[CaseCraftAI] module "' + modules[i].name + '" failed:', err);
				}
			}
		}

		state.booted = true;
		emit('core:booted');

		// Deep link: reopen a saved design (cart "Edit design" links).
		var params = new URLSearchParams(window.location.search);
		var reeditKey = params.get('casecraft_design');
		if (reeditKey && /^[0-9a-f-]{36}$/i.test(reeditKey)) {
			state.cartItemKey = params.get('casecraft_cart_item') || null;
			openDesigner();
			emit('design:reedit', { designKey: reeditKey.toLowerCase(), cartItemKey: state.cartItemKey });
		}
	}

	/* ================= Public namespace ================= */

	var CaseCraftAI = {
		config: config,
		state: state,

		on: on,
		emit: emit,
		t: t,
		guestToken: guestToken,
		api: api,
		formatPrice: formatPrice,

		open: openDesigner,
		close: closeDesigner,
		toast: toast,
		loading: loading,
		activateTab: activateTab,

		register: register,

		isReady: function () {
			return !!(config && config.enabled && root);
		},
	};

	window.CaseCraftAI = CaseCraftAI;

	/* ================= Boot scheduling ================= */

	if (!config || !config.enabled || !root) {
		return; // Nothing to do on non-designer pages.
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', boot);
	} else {
		boot();
	}

	// Safety net for hosts/minifiers that relocate or defer scripts:
	// boot() is guarded by bootedOnce, so extra calls are harmless.
	window.addEventListener('load', function () {
		boot();
	});
})();
