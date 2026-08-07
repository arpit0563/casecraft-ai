/**
 * CaseCraft AI — Designer save & add-to-cart module.
 *
 * Closing the loop between canvas and commerce:
 *
 *   envelope      schema version + modelId + serialized objects (the
 *                 Design Schema on the server re-validates and stores
 *                 the canonical re-encoding).
 *   preview       mockup + artwork composited offscreen, downscaled to
 *                 ~480px PNG for cart/order thumbnails.
 *   print render  Fabric region export of the printable rectangle at
 *                 EXACTLY round(mm / 25.4 × dpi) pixels — the same
 *                 formula the server uses to verify dimensions.
 *   save flow     preview → api.saveDesign (REST → AJAX fallback) →
 *                 designKey stored in state.
 *   cart flow     ensure saved → print render → api.exportPrint →
 *                 api.addToCart → redirect to cart.
 *   re-edit       deep-link (?casecraft_design=…) restores model +
 *                 objects in the right order (model first, then layers).
 *   price         footer price tracks base + model surcharge live.
 *
 * Consumes: model:selected, canvas:modelChanged, design:reedit, core:booted.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	if (!window.CaseCraftAI) {
		return;
	}

	var app = window.CaseCraftAI;
	var config = app.config;

	app.register('save', function (api) {
		var root = document.getElementById('casecraft-ai-designer');
		if (!root) {
			return;
		}

		var addToCartBtn = root.querySelector('[data-casecraft-add-to-cart]');
		var saveBtn = root.querySelector('[data-casecraft-save-for-later]');
		var priceEl = root.querySelector('[data-casecraft-price]');

		var productId = (config.product && config.product.id) || 0;

		/* ================= Price ================= */

		function updatePrice(model) {
			if (!priceEl) {
				return;
			}
			var base = (config.product && config.product.basePrice) || 0;
			var surcharge = model && model.surcharge ? model.surcharge : 0;
			priceEl.textContent = api.formatPrice(base + surcharge);
		}

		api.on('model:selected', function (model) {
			updatePrice(model);
			if (addToCartBtn) {
				addToCartBtn.disabled = false;
			}
		});

		/* ================= Save-for-later visibility ================= */

		if (saveBtn) {
			var allowSave = !!(config.user && config.user.loggedIn && config.settings && config.settings.allowSaveForLater);
			saveBtn.hidden = !allowSave;
		}

		/* ================= Rendering helpers ================= */

		function buildEnvelope() {
			var fc = api.canvas.fabricCanvas;
			var model = api.canvas.getModel();

			return {
				version: config.schemaVersion || 1,
				modelId: model ? model.id : 0,
				canvas: {
					width: fc.getWidth(),
					height: fc.getHeight(),
					objects: api.canvas.serializeObjects(),
				},
				meta: { zoom: 1 },
			};
		}

		function renderPreview() {
			var fc = api.canvas.fabricCanvas;
			var mockupEl = root.querySelector('[data-casecraft-mockup]');
			var w = fc.getWidth();
			var h = fc.getHeight();

			if (w <= 0 || h <= 0) {
				return '';
			}

			var target = 480;
			var scale = Math.min(1, target / w);

			var off = document.createElement('canvas');
			off.width = Math.max(1, Math.round(w * scale));
			off.height = Math.max(1, Math.round(h * scale));

			var ctx = off.getContext('2d');
			ctx.imageSmoothingQuality = 'high';

			if (mockupEl && mockupEl.src && !mockupEl.hidden) {
				try {
					ctx.drawImage(mockupEl, 0, 0, off.width, off.height);
				} catch (e) { /* mockup not decodable — preview falls back to artwork only */ }
			}

			try {
				ctx.drawImage(fc.lowerCanvasEl, 0, 0, off.width, off.height);
			} catch (e) {
				return '';
			}

			return off.toDataURL('image/png');
		}

		function renderPrintPng() {
			var fc = api.canvas.fabricCanvas;
			var model = api.canvas.getModel();
			var rect = api.canvas.getPrintRect();
			var dpi = (config.settings && config.settings.outputDpi) || 300;

			if (!model || rect.w <= 0 || rect.h <= 0) {
				return Promise.reject(new Error(api.t('selectModel')));
			}

			// Exact server-verified dimensions: mm → px at DPI.
			var printW = Math.round((model.printWidthMm / 25.4) * dpi);
			var printH = Math.round((model.printHeightMm / 25.4) * dpi);

			if (printW <= 0 || printH <= 0) {
				return Promise.reject(new Error(api.t('selectModel')));
			}

			var multiplier = printW / rect.w;

			return new Promise(function (resolve, reject) {
				try {
					var dataUrl = fc.toDataURL({
						left: rect.x,
						top: rect.y,
						width: rect.w,
						height: rect.h,
						multiplier: multiplier,
						format: 'png',
						enableRetinaScaling: false,
					});
					resolve(dataUrl);
				} catch (err) {
					reject(err);
				}
			}).then(function (dataUrl) {
				// Sanity: the exported bitmap must match the contract.
				return new Promise(function (resolve, reject) {
					var img = new Image();
					img.onload = function () {
						var tolerance = Math.max(2, Math.ceil(printW * 0.005));
						if (Math.abs(img.width - printW) > tolerance || Math.abs(img.height - printH) > tolerance) {
							reject(new Error(api.t('saveFailed')));
							return;
						}
						resolve(dataUrl);
					};
					img.onerror = function () {
						reject(new Error(api.t('saveFailed')));
					};
					img.src = dataUrl;
				});
			});
		}

		/* ================= Save flows ================= */

		function ensureSaved(withPreview) {
			if (api.state.designKey) {
				return Promise.resolve(api.state.designKey);
			}

			var payload = {
				envelope: buildEnvelope(),
				productId: productId,
				previewPng: withPreview ? renderPreview() : '',
				saveForLater: false,
			};

			return api.api.saveDesign(payload).then(function (res) {
				api.state.designKey = res.designKey;
				return res.designKey;
			});
		}

		function handleSaveDesign() {
			if (!api.canvas || !api.canvas.isReady()) {
				api.toast(api.t('selectModel'), 'error');
				return;
			}

			api.loading(true, api.t('saving'));

			var payload = {
				envelope: buildEnvelope(),
				productId: productId,
				previewPng: renderPreview(),
				saveForLater: true,
			};

			api.api
				.saveDesign(payload)
				.then(function (res) {
					api.state.designKey = res.designKey;
					api.state.dirty = false;
					api.toast(api.t('saveDesign') + ' ✓', 'success');
				})
				.catch(function (err) {
					api.toast(err && err.message ? err.message : api.t('saveFailed'), 'error');
				})
				.then(function () {
					api.loading(false);
				});
		}

		function handleAddToCart() {
			if (!api.canvas || !api.canvas.isReady()) {
				api.toast(api.t('selectModel'), 'error');
				return;
			}
			if (api.state.saving) {
				return;
			}

			api.state.saving = true;
			api.loading(true, api.t('saving'));

			ensureSaved(true)
				.then(function (designKey) {
					api.loading(true, api.t('saving'));
					return renderPrintPng().then(function (printPng) {
						return api.api.exportPrint(designKey, printPng);
					}).then(function () {
						return designKey;
					});
				})
				.then(function (designKey) {
					return api.api.addToCart(designKey, productId, 1);
				})
				.then(function (res) {
					api.state.dirty = false;
					api.state.cartAdded = true;
					api.toast(api.t('addToCart') + ' ✓', 'success');
					var target = (res && (res.cartUrl || res.checkoutUrl)) || '';
					window.setTimeout(function () {
						if (target) {
							window.location.href = target;
						} else {
							api.close();
						}
					}, 600);
				})
				.catch(function (err) {
					api.toast(err && err.message ? err.message : api.t('cartFailed'), 'error');
				})
				.then(function () {
					api.state.saving = false;
					api.loading(false);
				});
		}

		if (addToCartBtn) {
			addToCartBtn.addEventListener('click', handleAddToCart);
		}
		if (saveBtn) {
			saveBtn.addEventListener('click', handleSaveDesign);
		}

		/* ================= Re-edit (deep link / cart edit) ================= */

		api.on('design:reedit', function (payload) {
			if (!payload || !payload.designKey) {
				return;
			}

			api.loading(true, api.t('saving'));

			api.api
				.getDesign(payload.designKey)
				.then(function (res) {
					var envelope = res.design || null;
					if (!envelope || !envelope.canvas || !envelope.model) {
						throw new Error(api.t('saveFailed'));
					}

					// Find the model in the inline catalog.
					var catalog = config.catalog || [];
					var model = null;
					for (var i = 0; i < catalog.length; i++) {
						if (catalog[i].id === envelope.model.id) {
							model = catalog[i];
							break;
						}
					}

					if (!model) {
						throw new Error(api.t('selectModel'));
					}

					api.state.designKey = payload.designKey;
					api.state.cartItemKey = payload.cartItemKey || null;

					// Model first (sizes the canvas), then restore layers.
					var offModelChanged = api.on('canvas:modelChanged', function () {
						offModelChanged();
						api.canvas.restoreObjects(envelope.canvas.objects || [], function () {
							api.loading(false);
							api.state.dirty = false;
							api.emit('design:loaded');
						});
					});

					api.emit('model:selected', model);
				})
				.catch(function (err) {
					api.loading(false);
					api.toast(err && err.message ? err.message : api.t('saveFailed'), 'error');
				});
		});

		api.emit('save:ready');
	});
})();
