/**
 * CaseCraft AI — Designer layers module.
 *
 * Live layer panel bound to the canvas stack:
 *
 *   - rows rendered from fabric objects (topmost first) using the
 *     <template> blueprint — cloned nodes, never innerHTML from data;
 *   - click a row to select its object; canvas selection highlights the
 *     matching row (two-way sync);
 *   - per-row actions: bring forward / send backward, visibility, lock
 *     (selectable+evented toggle), delete;
 *   - count badge + empty-state sync.
 *
 * Re-renders on: layers:changed, design:changed, object:added,
 * selection:changed, canvas:modelChanged.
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

	var ICONS = {
		image: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="3" y="3" width="18" height="18" rx="2"></rect><circle cx="9" cy="9" r="2"></circle><path d="m21 15-4.5-4.5L7 20"></path></svg>',
		text: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"><path d="M5 5h14M12 5v14"></path></svg>',
		group: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round"><path d="m12 3 9 5-9 5-9-5 9-5Z"></path><path d="m3 13 9 5 9-5"></path></svg>',
		shape: '<svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="4" y="4" width="16" height="16" rx="2"></rect></svg>',
	};

	app.register('layers', function (api) {
		var root = document.getElementById('casecraft-ai-designer');
		if (!root) {
			return;
		}

		var listEl = root.querySelector('[data-casecraft-layer-list]');
		var emptyEl = root.querySelector('[data-casecraft-layer-empty]');
		var countEl = root.querySelector('[data-casecraft-layer-count]');
		var template = root.querySelector('[data-casecraft-layer-template]');

		if (!listEl || !template) {
			return;
		}

		function fc() {
			return api.canvas ? api.canvas.fabricCanvas : null;
		}

		function layerObjects() {
			var canvas = fc();
			if (!canvas) {
				return [];
			}
			return canvas.getObjects().filter(function (o) {
				return !o.ccOverlay;
			});
		}

		function layerName(obj, index) {
			if (obj.type === 'textbox' || obj.type === 'i-text' || obj.type === 'text') {
				var text = (obj.text || '').replace(/\s+/g, ' ').trim();
				if (text.length > 22) {
					text = text.slice(0, 22) + '…';
				}
				return text || api.t('addText');
			}
			if (obj.type === 'image' && obj.ccSource) {
				var base = String(obj.ccSource).split('/').pop();
				return base.length > 24 ? base.slice(0, 24) + '…' : base;
			}
			if (obj.type === 'group' && obj.cc && obj.cc.curved) {
				var curved = (obj.cc.text || '').replace(/\s+/g, ' ').trim();
				return curved ? '⌒ ' + curved.slice(0, 20) : api.t('curvedText');
			}
			return (obj.type || 'object').charAt(0).toUpperCase() + (obj.type || 'layer').slice(1) + ' ' + (index + 1);
		}

		function iconFor(obj) {
			if (obj.type === 'image') {
				return ICONS.image;
			}
			if (obj.type === 'textbox' || obj.type === 'i-text' || obj.type === 'text') {
				return ICONS.text;
			}
			if (obj.type === 'group') {
				return ICONS.group;
			}
			return ICONS.shape;
		}

		function afterMutation() {
			var canvas = fc();
			canvas.renderAll();
			api.state.dirty = true;
			api.emit('design:changed');
			render();
		}

		function render() {
			var canvas = fc();
			if (!canvas) {
				return;
			}

			var objects = layerObjects();
			listEl.innerHTML = '';

			if (countEl) {
				countEl.textContent = String(objects.length);
			}
			if (emptyEl) {
				emptyEl.hidden = objects.length > 0;
			}

			var active = canvas.getActiveObject();

			// Topmost first.
			for (var i = objects.length - 1; i >= 0; i--) {
				(function (index) {
					var obj = objects[index];
					var row = template.content.firstElementChild.cloneNode(true);

					row.setAttribute('data-casecraft-layer-id', String(index));
					row.querySelector('[data-casecraft-layer-icon]').innerHTML = iconFor(obj);
					row.querySelector('[data-casecraft-layer-name]').textContent = layerName(obj, index);

					if (obj === active) {
						row.classList.add('is-selected');
					}
					if (obj.visible === false) {
						row.querySelector('[data-casecraft-layer-visibility]').setAttribute('aria-pressed', 'false');
					}
					if (obj.__locked) {
						row.querySelector('[data-casecraft-layer-lock]').setAttribute('aria-pressed', 'true');
					}

					row.addEventListener('click', function (e) {
						if (e.target.closest('button')) {
							return;
						}
						canvas.setActiveObject(objects[index]);
						canvas.renderAll();
						api.emit('selection:changed', {
							type: obj.type,
							isImage: obj.type === 'image',
							isText: obj.type === 'textbox' || obj.type === 'i-text' || obj.type === 'text',
							object: obj,
						});
					});

					row.querySelector('[data-casecraft-layer-up]').addEventListener('click', function () {
						canvas.bringForward(objects[index]);
						afterMutation();
						api.emit('layers:changed');
					});

					row.querySelector('[data-casecraft-layer-down]').addEventListener('click', function () {
						canvas.sendBackwards(objects[index]);
						afterMutation();
						api.emit('layers:changed');
					});

					row.querySelector('[data-casecraft-layer-visibility]').addEventListener('click', function () {
						objects[index].set('visible', objects[index].visible === false);
						afterMutation();
					});

					row.querySelector('[data-casecraft-layer-lock]').addEventListener('click', function () {
						var locked = !objects[index].__locked;
						objects[index].__locked = locked;
						objects[index].set({
							selectable: !locked,
							evented: !locked,
						});
						afterMutation();
					});

					row.querySelector('[data-casecraft-layer-delete]').addEventListener('click', function () {
						canvas.remove(objects[index]);
						canvas.discardActiveObject();
						afterMutation();
						api.emit('layers:changed');
					});

					listEl.appendChild(row);
				})(i);
			}
		}

		/* ================= Wiring ================= */

		var rerenderTimer = null;
		function scheduleRender() {
			window.clearTimeout(rerenderTimer);
			rerenderTimer = window.setTimeout(render, 40);
		}

		api.on('layers:changed', scheduleRender);
		api.on('design:changed', scheduleRender);
		api.on('object:added', scheduleRender);
		api.on('selection:changed', scheduleRender);
		api.on('canvas:modelChanged', scheduleRender);
		api.on('design:loaded', scheduleRender);

		api.layers = {
			refresh: render,
		};
	});
})();
