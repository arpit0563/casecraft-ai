/**
 * CaseCraft AI — Designer device module (brand → model picker).
 *
 * Populates the Device panel from the inline catalog shipped in
 * CaseCraftAIConfig.catalog (only enabled models with usable mockups,
 * filtered by the product's whitelist — the server already did the
 * heavy lifting).
 *
 *   Step 1  brand buttons   → Step 2 model list (with live search)
 *   Model click → api.state.model set + 'model:selected' emitted, which
 *   the canvas module uses to swap the mockup/print area and the save
 *   module uses for pricing + enabling Add to Cart.
 *
 * Also reflects selections made elsewhere (re-edit deep links emit the
 * same event through the save module).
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

	app.register('device', function (api) {
		var root = document.getElementById('casecraft-ai-designer');
		if (!root || !config) {
			return;
		}

		var catalog = config.catalog || [];

		var brandList = root.querySelector('[data-casecraft-brand-list]');
		var brandEmpty = root.querySelector('[data-casecraft-brand-empty]');
		var modelsStep = root.querySelector('[data-casecraft-device-step-models]');
		var brandsStep = root.querySelector('[data-casecraft-device-step-brands]');
		var modelList = root.querySelector('[data-casecraft-model-list]');
		var modelEmpty = root.querySelector('[data-casecraft-model-empty]');
		var searchInput = root.querySelector('[data-casecraft-model-search]');
		var backBtn = root.querySelector('[data-casecraft-device-back]');
		var summary = root.querySelector('[data-casecraft-device-summary]');
		var summaryName = root.querySelector('[data-casecraft-device-name]');
		var changeBtn = root.querySelector('[data-casecraft-device-change]');

		if (!brandList || !modelList) {
			return;
		}

		var currentBrand = null;

		/* ================= Catalog derivations ================= */

		function uniqueBrands() {
			var seen = {};
			var brands = [];
			catalog.forEach(function (m) {
				if (!m.brandId || seen[m.brandId]) {
					return;
				}
				seen[m.brandId] = true;
				brands.push({ id: m.brandId, name: m.brandName || 'Brand' });
			});
			return brands;
		}

		function modelsFor(brandId, query) {
			var q = (query || '').toLowerCase();
			return catalog.filter(function (m) {
				if (m.brandId !== brandId) {
					return false;
				}
				return q === '' || (m.name || '').toLowerCase().indexOf(q) !== -1;
			});
		}

		/* ================= Rendering ================= */

		function renderBrands() {
			brandList.innerHTML = '';
			var brands = uniqueBrands();

			if (brandEmpty) {
				brandEmpty.hidden = brands.length > 0;
			}

			brands.forEach(function (brand) {
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'casecraft-ai-brand-btn';
				btn.setAttribute('role', 'option');
				if (currentBrand && currentBrand.id === brand.id) {
					btn.classList.add('is-selected');
				}

				var label = document.createElement('span');
				label.textContent = brand.name;
				btn.appendChild(label);

				btn.addEventListener('click', function () {
					selectBrand(brand);
				});

				brandList.appendChild(btn);
			});
		}

		function renderModels(query) {
			modelList.innerHTML = '';
			if (!currentBrand) {
				return;
			}

			var models = modelsFor(currentBrand.id, query);

			if (modelEmpty) {
				modelEmpty.hidden = models.length > 0;
			}

			models.forEach(function (model) {
				var btn = document.createElement('button');
				btn.type = 'button';
				btn.className = 'casecraft-ai-model-btn';
				btn.setAttribute('role', 'option');

				var name = document.createElement('span');
				name.textContent = model.name;
				btn.appendChild(name);

				if (model.surcharge && model.surcharge > 0) {
					var extra = document.createElement('span');
					extra.className = 'casecraft-ai-model-btn__surcharge';
					extra.textContent = '+ ' + api.formatPrice(model.surcharge);
					btn.appendChild(extra);
				}

				btn.addEventListener('click', function () {
					selectModel(model);
				});

				modelList.appendChild(btn);
			});
		}

		/* ================= Selection ================= */

		function selectBrand(brand) {
			currentBrand = brand;
			if (brandsStep) {
				brandsStep.hidden = true;
			}
			if (modelsStep) {
				modelsStep.hidden = false;
			}
			if (searchInput) {
				searchInput.value = '';
			}
			renderModels('');
		}

		function selectModel(model) {
			api.state.model = model;
			api.state.dirty = true;
			updateSummary(model);
			api.emit('model:selected', model);
		}

		function updateSummary(model) {
			if (!model) {
				return;
			}
			if (summary) {
				summary.hidden = false;
			}
			if (summaryName) {
				summaryName.textContent = (model.brandName ? model.brandName + ' ' : '') + model.name;
			}
			if (brandsStep) {
				brandsStep.hidden = true;
			}
			if (modelsStep) {
				modelsStep.hidden = true;
			}
		}

		/* ================= Navigation ================= */

		if (backBtn) {
			backBtn.addEventListener('click', function () {
				currentBrand = null;
				if (modelsStep) {
					modelsStep.hidden = true;
				}
				if (summary) {
					summary.hidden = true;
				}
				if (brandsStep) {
					brandsStep.hidden = false;
				}
				renderBrands();
			});
		}

		if (changeBtn) {
			changeBtn.addEventListener('click', function () {
				currentBrand = null;
				if (summary) {
					summary.hidden = true;
				}
				if (modelsStep) {
					modelsStep.hidden = true;
				}
				if (brandsStep) {
					brandsStep.hidden = false;
				}
				renderBrands();
			});
		}

		if (searchInput) {
			searchInput.addEventListener('input', function () {
				renderModels(searchInput.value);
			});
		}

		/* ================= External selection sync ================= */

		// Re-edit deep links (save module) emit model:selected too.
		api.on('model:selected', function (model) {
			if (!model) {
				return;
			}
			currentBrand = { id: model.brandId, name: model.brandName || 'Brand' };
			updateSummary(model);
		});

		/* ================= Init ================= */

		renderBrands();

		api.device = {
			refresh: renderBrands,
		};
	});
})();
