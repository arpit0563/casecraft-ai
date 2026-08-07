/**
 * CaseCraft AI — Designer toolbar module.
 *
 * Binds every [data-casecraft-tool] button to a canvas/crop/view command
 * and manages enable/disable state:
 *
 *   [data-casecraft-needs-selection]  live with any active object
 *   [data-casecraft-needs-image]      live only with an image selected
 *   crop                              enters crop mode; while cropping it
 *                                     becomes the APPLY button (accent
 *                                     active state); cancel is handled
 *                                     by Escape / selection loss
 *
 * Rotation = ±90° steps; flips toggle the Fabric flags; zoom routes
 * through the canvas module's clamped zoom-to-point.
 *
 * Consumes: selection:changed, crop:started, crop:ended.
 * Emits:   tool:activated.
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

	app.register('toolbar', function (api) {
		var root = document.getElementById('casecraft-ai-designer');
		if (!root) {
			return;
		}

		var buttons = Array.prototype.slice.call(root.querySelectorAll('[data-casecraft-tool]'));
		var byTool = {};

		buttons.forEach(function (btn) {
			byTool[btn.getAttribute('data-casecraft-tool')] = btn;
		});

		var cropActive = false;

		/* ================= State management ================= */

		function refreshStates(sel) {
			var hasSelection = !!sel;
			var isImage = !!(sel && sel.isImage);

			buttons.forEach(function (btn) {
				var tool = btn.getAttribute('data-casecraft-tool');

				// Tools that never depend on selection.
				if (['select', 'upload', 'zoom-in', 'zoom-out', 'view-reset'].indexOf(tool) !== -1) {
					btn.disabled = false;
					return;
				}

				if (tool === 'crop') {
					btn.disabled = !isImage && !cropActive;
					return;
				}

				if (btn.hasAttribute('data-casecraft-needs-image')) {
					btn.disabled = !isImage;
					return;
				}

				if (btn.hasAttribute('data-casecraft-needs-selection')) {
					btn.disabled = !hasSelection;
				}
			});
		}

		function activeObject() {
			var fc = api.canvas ? api.canvas.fabricCanvas : null;
			return fc ? fc.getActiveObject() : null;
		}

		function mutate(fn) {
			var obj = activeObject();
			if (!obj) {
				return;
			}
			fn(obj);
			var fc = api.canvas.fabricCanvas;
			obj.setCoords();
			fc.renderAll();
			api.state.dirty = true;
			api.emit('design:changed');
		}

		/* ================= Commands ================= */

		var commands = {
			select: function () {
				api.state.selectedTool = 'select';
				if (byTool.select) {
					Object.keys(byTool).forEach(function (k) {
						if (k === 'select') {
							byTool[k].classList.add('is-active');
						} else if (['crop'].indexOf(k) === -1) {
							byTool[k].classList.remove('is-active');
						}
					});
				}
			},

			upload: function () {
				var input = root.querySelector('[data-casecraft-file-input]');
				if (input) {
					input.click();
				}
			},

			duplicate: function () {
				api.canvas.duplicateActive();
			},

			delete: function () {
				api.canvas.removeActive();
			},

			'snap-center': function () {
				api.canvas.snapActiveToCenter();
			},

			'rotate-left': function () {
				mutate(function (obj) {
					obj.set('angle', (((obj.angle || 0) - 90) % 360 + 360) % 360);
				});
			},

			'rotate-right': function () {
				mutate(function (obj) {
					obj.set('angle', ((obj.angle || 0) + 90) % 360);
				});
			},

			'flip-h': function () {
				mutate(function (obj) {
					obj.set('flipX', !obj.flipX);
				});
			},

			'flip-v': function () {
				mutate(function (obj) {
					obj.set('flipY', !obj.flipY);
				});
			},

			crop: function () {
				if (cropActive) {
					api.crop.apply();
					return;
				}
				api.emit('tool:activated', { tool: 'crop' });
			},

			'zoom-in': function () {
				api.canvas.zoomBy(1.2);
			},

			'zoom-out': function () {
				api.canvas.zoomBy(1 / 1.2);
			},

			'view-reset': function () {
				api.canvas.resetView();
			},

			forward: function () {
				api.canvas.moveLayer('up');
			},

			backward: function () {
				api.canvas.moveLayer('down');
			},
		};

		/* ================= Binding ================= */

		buttons.forEach(function (btn) {
			btn.addEventListener('click', function () {
				var tool = btn.getAttribute('data-casecraft-tool');
				var cmd = commands[tool];
				if (cmd && !btn.disabled) {
					cmd();
				}
			});
		});

		/* ================= Event sync ================= */

		api.on('selection:changed', function (sel) {
			if (cropActive) {
				return; // Crop module owns interaction while active.
			}
			refreshStates(sel);
		});

		api.on('crop:started', function () {
			cropActive = true;
			if (byTool.crop) {
				byTool.crop.classList.add('is-active');
				byTool.crop.disabled = false;
				byTool.crop.setAttribute('title', api.t('applyCrop'));
				byTool.crop.setAttribute('aria-label', api.t('applyCrop'));
			}
			// Freeze other tool states while cropping.
			buttons.forEach(function (btn) {
				var tool = btn.getAttribute('data-casecraft-tool');
				if (tool !== 'crop') {
					btn.disabled = true;
				}
			});
		});

		api.on('crop:ended', function () {
			cropActive = false;
			if (byTool.crop) {
				byTool.crop.classList.remove('is-active');
				byTool.crop.setAttribute('title', api.t('crop'));
				byTool.crop.setAttribute('aria-label', api.t('crop'));
			}
			var fc = api.canvas ? api.canvas.fabricCanvas : null;
			var sel = null;
			if (fc) {
				var obj = fc.getActiveObject();
				if (obj) {
					sel = { type: obj.type, isImage: obj.type === 'image', isText: false, object: obj };
				}
			}
			refreshStates(sel);
		});

		// Initial state: everything selection-bound starts disabled.
		refreshStates(null);
	});
})();
