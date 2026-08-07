/**
 * CaseCraft AI — Designer keyboard shortcuts.
 *
 *   Ctrl/Cmd + Z          undo
 *   Ctrl/Cmd + Shift + Z  redo        (also Ctrl/Cmd + Y)
 *   Delete / Backspace    delete active layer
 *   Ctrl/Cmd + D          duplicate active layer
 *   Arrow keys            nudge 1px (Shift = 10px)
 *   Escape                cancel crop → else close the designer
 *   C                     crop the selected image
 *   S                     snap active layer to print-area center
 *   + / -                 zoom in / out
 *
 * Guards: shortcuts are inert while typing (inputs, textareas, selects,
 * contentEditable) and while a Fabric text object is in edit mode, so
 * Backspace never eats a customer's characters. All handled keys are
 * preventDefault'ed; everything else passes to the page.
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

	app.register('shortcuts', function (api) {
		function isTypingContext() {
			var el = document.activeElement;
			if (!el) {
				return false;
			}
			var tag = (el.tagName || '').toLowerCase();
			if (tag === 'input' || tag === 'textarea' || tag === 'select') {
				return true;
			}
			if (el.isContentEditable) {
				return true;
			}
			// Fabric text editing uses a hidden textarea + isEditing flag.
			var fc = api.canvas ? api.canvas.fabricCanvas : null;
			if (fc) {
				var active = fc.getActiveObject();
				if (active && active.isEditing) {
					return true;
				}
			}
			return false;
		}

		function nudge(dx, dy) {
			var fc = api.canvas ? api.canvas.fabricCanvas : null;
			if (!fc) {
				return;
			}
			var obj = fc.getActiveObject();
			if (!obj || obj.ccOverlay) {
				return;
			}
			obj.set({
				left: obj.left + dx,
				top: obj.top + dy,
			});
			obj.setCoords();
			fc.renderAll();
			api.state.dirty = true;
			api.emit('design:changed');
		}

		document.addEventListener('keydown', function (e) {
			if (!api.state.open) {
				return;
			}

			var mod = e.ctrlKey || e.metaKey;

			/* ---- Undo / redo (work even while typing is NOT true) ---- */
			if (mod && !e.altKey && (e.key === 'z' || e.key === 'Z')) {
				e.preventDefault();
				if (e.shiftKey) {
					api.history.redo();
				} else {
					api.history.undo();
				}
				return;
			}

			if (mod && (e.key === 'y' || e.key === 'Y')) {
				e.preventDefault();
				api.history.redo();
				return;
			}

			/* ---- Escape always works ---- */
			if (e.key === 'Escape') {
				e.preventDefault();
				if (api.crop && api.crop.isActive()) {
					api.crop.cancel();
				} else {
					api.close();
				}
				return;
			}

			/* ---- Everything below respects typing contexts ---- */
			if (isTypingContext()) {
				return;
			}

			if (mod && (e.key === 'd' || e.key === 'D')) {
				e.preventDefault();
				api.canvas.duplicateActive();
				return;
			}

			if (e.key === 'Delete' || e.key === 'Backspace') {
				e.preventDefault();
				api.canvas.removeActive();
				return;
			}

			var step = e.shiftKey ? 10 : 1;

			switch (e.key) {
				case 'ArrowLeft':
					e.preventDefault();
					nudge(-step, 0);
					break;
				case 'ArrowRight':
					e.preventDefault();
					nudge(step, 0);
					break;
				case 'ArrowUp':
					e.preventDefault();
					nudge(0, -step);
					break;
				case 'ArrowDown':
					e.preventDefault();
					nudge(0, step);
					break;
				case 'c':
				case 'C':
					if (!mod && !e.altKey) {
						e.preventDefault();
						api.emit('tool:activated', { tool: 'crop' });
					}
					break;
				case 's':
				case 'S':
					if (!mod && !e.altKey) {
						e.preventDefault();
						api.canvas.snapActiveToCenter();
					}
					break;
				case '+':
				case '=':
					e.preventDefault();
					api.canvas.zoomBy(1.2);
					break;
				case '-':
				case '_':
					e.preventDefault();
					api.canvas.zoomBy(1 / 1.2);
					break;
				default:
					break;
			}
		});

		api.emit('shortcuts:ready');
	});
})();
