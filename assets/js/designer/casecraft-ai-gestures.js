/**
 * CaseCraft AI — Designer touch gestures module.
 *
 * Mobile-first interaction layer on top of Fabric's pointer handling:
 *
 *   - one finger          → native Fabric drag/select (untouched);
 *   - two fingers pinch   → viewport zoom-to-point with natural pan
 *                           (the zoom point follows the moving centroid);
 *   - two fingers twist   → rotates the selected object by the angle
 *                           delta between the pointers (committed with
 *                           design:changed on release);
 *   - page zoom/scroll is suppressed via touch-action:none so gestures
 *     never fight the browser.
 *
 * Pointer Events based (covers touch + pen + mouse uniformly), with a
 * guarded pointer map so rogue pointerup/pointercancel events can never
 * wedge the gesture state.
 *
 * Consumes: canvas:ready. Emits: design:changed, canvas:zoomed.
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

	var MIN_ZOOM = 0.5;
	var MAX_ZOOM = 4;

	app.register('gestures', function (api) {
		api.on('canvas:ready', function () {
			var fc = api.canvas ? api.canvas.fabricCanvas : null;
			if (!fc || !fc.upperCanvasEl) {
				return;
			}

			var el = fc.upperCanvasEl;
			el.style.touchAction = 'none';

			var pointers = {};        // pointerId -> {x, y}
			var gesturing = false;
			var startDist = 0;
			var startZoom = 1;
			var startAngle = 0;
			var startObjAngle = 0;
			var rotateTarget = null;
			var rotated = false;

			function distance(a, b) {
				var dx = a.x - b.x;
				var dy = a.y - b.y;
				return Math.sqrt(dx * dx + dy * dy);
			}

			function angleBetween(a, b) {
				return Math.atan2(b.y - a.y, b.x - a.x);
			}

			function midpoint(a, b) {
				return { x: (a.x + b.x) / 2, y: (a.y + b.y) / 2 };
			}

			function rectPoint(clientX, clientY) {
				var rect = el.getBoundingClientRect();
				return { x: clientX - rect.left, y: clientY - rect.top };
			}

			function pointerIds() {
				return Object.keys(pointers);
			}

			function beginGesture() {
				var ids = pointerIds();
				if (ids.length < 2) {
					return;
				}
				var a = pointers[ids[0]];
				var b = pointers[ids[1]];

				gesturing = true;
				startDist = Math.max(10, distance(a, b));
				startZoom = fc.getZoom();
				startAngle = angleBetween(a, b);

				var active = fc.getActiveObject();
				if (active && active.type !== 'activeSelection' && !active.ccOverlay) {
					rotateTarget = active;
					startObjAngle = active.angle || 0;
				} else {
					rotateTarget = null;
				}
				rotated = false;

				// Suspend Fabric's own hit-testing for the duration.
				fc.selection = false;
			}

			function endGesture() {
				if (!gesturing) {
					return;
				}
				gesturing = false;
				fc.selection = true;

				if (rotateTarget && rotated) {
					rotateTarget.setCoords();
					api.state.dirty = true;
					api.emit('design:changed');
				}
				rotateTarget = null;
				rotated = false;
			}

			el.addEventListener('pointerdown', function (e) {
				pointers[e.pointerId] = rectPoint(e.clientX, e.clientY);
				if (pointerIds().length === 2) {
					beginGesture();
				}
			});

			el.addEventListener('pointermove', function (e) {
				if (pointers[e.pointerId] === undefined) {
					return;
				}
				pointers[e.pointerId] = rectPoint(e.clientX, e.clientY);

				if (!gesturing || pointerIds().length < 2) {
					return;
				}

				e.preventDefault();

				var ids = pointerIds();
				var a = pointers[ids[0]];
				var b = pointers[ids[1]];

				// Pinch zoom (point follows centroid → natural pan).
				var dist = Math.max(10, distance(a, b));
				var nextZoom = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, startZoom * (dist / startDist)));
				var mid = midpoint(a, b);

				fc.zoomToPoint(new fabric.Point(mid.x, mid.y), nextZoom);
				if (typeof api.canvas === 'object' && api.canvas !== null) {
					// Guide frame must track the viewport.
					fc.fire('after:render');
				}

				// Twist rotation on the selected object.
				if (rotateTarget) {
					var current = angleBetween(a, b);
					var delta = ((current - startAngle) * 180) / Math.PI;
					if (Math.abs(delta) > 1) {
						rotated = true;
					}
					rotateTarget.set('angle', (startObjAngle + delta) % 360);
					fc.renderAll();
				}
			}, { passive: false });

			function dropPointer(e) {
				delete pointers[e.pointerId];
				if (pointerIds().length < 2) {
					endGesture();
				}
			}

			el.addEventListener('pointerup', dropPointer);
			el.addEventListener('pointercancel', dropPointer);
			el.addEventListener('pointerleave', function (e) {
				// Only drop when the pointer actually left the surface
				// during a gesture (avoids mouse-exit false positives).
				if (gesturing && pointers[e.pointerId] !== undefined && e.pointerType === 'touch') {
					dropPointer(e);
				}
			});

			// Safety net: a blur mid-gesture must never wedge state.
			window.addEventListener('blur', function () {
				pointers = {};
				endGesture();
			});

			api.emit('gestures:ready');
		});
	});
})();
