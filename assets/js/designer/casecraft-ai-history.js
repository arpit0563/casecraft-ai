/**
 * CaseCraft AI — Designer history module (undo / redo).
 *
 * JSON snapshot stack over the canvas serialization:
 *
 *   - every confirmed change pushes the PREVIOUS state onto the undo
 *     stack and clears the redo branch;
 *   - a 250 ms coalescing window merges rapid-fire edits (text typing,
 *     nudge storms) into one history step;
 *   - cap at 50 snapshots — plenty for real sessions, bounded memory;
 *   - applying a snapshot is guarded so restored states never re-enter
 *     the stack;
 *   - stacks reset on model changes and when a saved design loads.
 *
 * Consumes: design:changed, canvas:modelChanged, design:loaded, core:booted.
 * Emits:   history:changed { undoable, redoable }.
 * Binds:   [data-casecraft-undo], [data-casecraft-redo] header buttons.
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

	var MAX_SNAPSHOTS = 50;
	var COALESCE_MS = 250;

	app.register('history', function (api) {
		var undoStack = [];
		var redoStack = [];
		var current = null;
		var applying = false;
		var coalesceTimer = null;

		var root = document.getElementById('casecraft-ai-designer');
		var undoBtn = root ? root.querySelector('[data-casecraft-undo]') : null;
		var redoBtn = root ? root.querySelector('[data-casecraft-redo]') : null;

		function snapshot() {
			if (!api.canvas || !api.canvas.isReady()) {
				return '[]';
			}
			return JSON.stringify(api.canvas.serializeObjects());
		}

		function updateButtons() {
			if (undoBtn) {
				undoBtn.disabled = undoStack.length === 0;
			}
			if (redoBtn) {
				redoBtn.disabled = redoStack.length === 0;
			}
			api.emit('history:changed', {
				undoable: undoStack.length > 0,
				redoable: redoStack.length > 0,
			});
		}

		function reset() {
			undoStack = [];
			redoStack = [];
			window.clearTimeout(coalesceTimer);
			current = snapshot();
			updateButtons();
		}

		function applyState(json) {
			applying = true;
			api.canvas.restoreObjects(JSON.parse(json), function () {
				current = json;
				applying = false;
				api.state.dirty = true;
				updateButtons();
			});
		}

		function onChange() {
			if (applying || !api.canvas || !api.canvas.isReady()) {
				return;
			}

			window.clearTimeout(coalesceTimer);
			coalesceTimer = window.setTimeout(function () {
				var next = snapshot();

				if (current === null) {
					current = next;
					return;
				}

				if (next === current) {
					return;
				}

				undoStack.push(current);

				if (undoStack.length > MAX_SNAPSHOTS) {
					undoStack.shift();
				}

				current = next;
				redoStack = [];
				updateButtons();
			}, COALESCE_MS);
		}

		function undo() {
			if (undoStack.length === 0 || applying) {
				return;
			}
			redoStack.push(current);
			var prev = undoStack.pop();
			applyState(prev);
		}

		function redo() {
			if (redoStack.length === 0 || applying) {
				return;
			}
			undoStack.push(current);
			var next = redoStack.pop();
			applyState(next);
		}

		/* ================= Wiring ================= */

		api.on('canvas:modelChanged', reset);
		api.on('design:loaded', reset);
		api.on('design:changed', onChange);

		if (undoBtn) {
			undoBtn.addEventListener('click', undo);
		}
		if (redoBtn) {
			redoBtn.addEventListener('click', redo);
		}

		// Initial state once the canvas exists (empty canvas baseline).
		api.on('canvas:ready', function () {
			current = snapshot();
			updateButtons();
		});

		/* ================= Public API ================= */

		api.history = {
			undo: undo,
			redo: redo,
			reset: reset,
			canUndo: function () {
				return undoStack.length > 0;
			},
			canRedo: function () {
				return redoStack.length > 0;
			},
		};
	});
})();
