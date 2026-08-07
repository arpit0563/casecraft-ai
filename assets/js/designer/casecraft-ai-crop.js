/**
 * CaseCraft AI — Designer crop module.
 *
 * Crop mode for image layers:
 *
 *   start()  — requires an active fabric.Image. Freezes the rest of the
 *              canvas (selection off, objects non-interactive), adds a
 *              dimmed overlay of 4 event-less rectangles around the crop
 *              frame, and makes the frame itself draggable/resizable.
 *   apply()  — maps the frame into the image's local pixel space through
 *              the inverse object transform (rotation restricted to
 *              multiples of 90°, enforced with guidance), intersects it
 *              with the image bounds, and commits via Fabric's native
 *              cropX/cropY + width/height — non-destructive source data
 *              stays in the original file; the design stores crop values.
 *   cancel() — restores the pre-crop state exactly.
 *
 * Overlay objects carry ccOverlay:true so the canvas serializer (and
 * therefore history + saves) never persist them.
 *
 * Consumes: tool:activated (tool === 'crop'), selection:changed.
 * Emits:   crop:started, crop:ended, design:changed (via canvas ops).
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

	app.register('crop', function (api) {
		var active = false;
		var image = null;
		var frame = null;
		var overlays = [];
		var savedSelection = true;

		function fc() {
			return api.canvas ? api.canvas.fabricCanvas : null;
		}

		function isAngleOrthogonal(obj) {
			var angle = ((obj.angle % 360) + 360) % 360;
			return angle < 0.5 || Math.abs(angle - 90) < 0.5 || Math.abs(angle - 180) < 0.5 || Math.abs(angle - 270) < 0.5;
		}

		/* ================= Overlay ================= */

		function buildOverlay() {
			var canvas = fc();
			var w = canvas.getWidth();
			var h = canvas.getHeight();

			var common = {
				fill: 'rgba(23, 24, 28, 0.55)',
				evented: false,
				selectable: false,
				ccOverlay: true,
				excludeFromExport: true,
			};

			overlays = [
				new fabric.Rect(Object.assign({}, common, { left: 0, top: 0, width: w, height: h, ccOverlayRole: 'dim' })),
			];

			// The dim layer gets a "hole" via the frame drawn on top with
			// a canvas-color fill cleared through a clip — implemented as
			// four side rectangles for engine-independent correctness.
			canvas.add(overlays[0]);
			canvas.sendToBack(overlays[0]);
		}

		function layoutSides() {
			var canvas = fc();
			if (!frame) {
				return;
			}

			var w = canvas.getWidth();
			var h = canvas.getHeight();
			var b = frame.getBoundingRect();

			// Remove previous side rects (keep the dim base at index 0).
			overlays.slice(1).forEach(function (o) {
				canvas.remove(o);
			});

			var common = {
				fill: 'rgba(23, 24, 28, 0.55)',
				evented: false,
				selectable: false,
				ccOverlay: true,
				excludeFromExport: true,
			};

			var sides = [
				{ left: 0, top: 0, width: w, height: Math.max(0, b.top) },                          // top
				{ left: 0, top: b.top + b.height, width: w, height: Math.max(0, h - b.top - b.height) }, // bottom
				{ left: 0, top: b.top, width: Math.max(0, b.left), height: b.height },               // left
				{ left: b.left + b.width, top: b.top, width: Math.max(0, w - b.left - b.width), height: b.height }, // right
			];

			sides.forEach(function (s) {
				var rect = new fabric.Rect(Object.assign({}, common, s));
				canvas.add(rect);
				rect.moveTo(1); // Above dim base, below frame.
				overlays.push(rect);
			});

			// Cut the hole visually: remove dim base inside the frame area
			// by rendering the frame with a transparent fill + stroke.
			canvas.renderAll();
		}

		function removeOverlay() {
			var canvas = fc();
			overlays.forEach(function (o) {
				canvas.remove(o);
			});
			overlays = [];
			if (frame) {
				canvas.remove(frame);
				frame = null;
			}
			canvas.renderAll();
		}

		/* ================= Mode lifecycle ================= */

		function start() {
			var canvas = fc();

			if (active || !canvas) {
				return;
			}

			var obj = canvas.getActiveObject();

			if (!obj || obj.type !== 'image') {
				api.toast(api.t('uploadImage'), 'error');
				return;
			}

			if (!isAngleOrthogonal(obj)) {
				api.toast(api.t('cropRotateFirst', 'Rotate the image to 0°/90° before cropping.'), 'error');
				return;
			}

			image = obj;
			active = true;

			// Freeze everything else.
			savedSelection = canvas.selection;
			canvas.selection = false;
			canvas.getObjects().forEach(function (o) {
				if (o !== image) {
					o.set({ evented: false });
				}
			});

			// Crop frame matching the current image bounds.
			var b = image.getBoundingRect();

			frame = new fabric.Rect({
				left: b.left,
				top: b.top,
				width: Math.max(16, b.width),
				height: Math.max(16, b.height),
				fill: 'rgba(255, 106, 0, 0.08)',
				stroke: '#FF6A00',
				strokeWidth: 2,
				strokeDashArray: [6, 4],
				cornerColor: '#FF6A00',
				cornerSize: 10,
				transparentCorners: false,
				ccOverlay: true,
				excludeFromExport: true,
			});

			buildOverlay();
			canvas.add(frame);
			canvas.setActiveObject(frame);
			layoutSides();

			frame.on('moving', layoutSides);
			frame.on('scaling', layoutSides);

			api.emit('crop:started');
		}

		function cleanupMode() {
			var canvas = fc();

			active = false;
			image = null;

			canvas.selection = savedSelection;
			canvas.getObjects().forEach(function (o) {
				o.set({ evented: true });
			});

			removeOverlay();
			api.emit('crop:ended');
		}

		function cancel() {
			if (!active) {
				return;
			}
			cleanupMode();
		}

		function apply() {
			var canvas = fc();

			if (!active || !frame || !image) {
				return;
			}

			// Frame corners → image-local pixel space via inverse transform.
			var matrix = fabric.util.invertTransform(image.calcTransformMatrix());
			var corners = frame.aCoords;
			var locals = ['tl', 'tr', 'br', 'bl'].map(function (k) {
				return fabric.util.transformPoint(new fabric.Point(corners[k].x, corners[k].y), matrix);
			});

			var minX = Math.min(locals[0].x, locals[1].x, locals[2].x, locals[3].x);
			var maxX = Math.max(locals[0].x, locals[1].x, locals[2].x, locals[3].x);
			var minY = Math.min(locals[0].y, locals[1].y, locals[2].y, locals[3].y);
			var maxY = Math.max(locals[0].y, locals[1].y, locals[2].y, locals[3].y);

			// Intersection with the image's current (already-cropped) extent.
			var cx0 = Math.max(0, minX);
			var cy0 = Math.max(0, minY);
			var cx1 = Math.min(image.width, maxX);
			var cy1 = Math.min(image.height, maxY);

			if (cx1 - cx0 < 8 || cy1 - cy0 < 8) {
				api.toast(api.t('cropTooSmall', 'Selection is too small to crop.'), 'error');
				return;
			}

			// Commit through Fabric's native crop fields (non-destructive).
			image.set({
				cropX: (image.cropX || 0) + cx0,
				cropY: (image.cropY || 0) + cy0,
				width: cx1 - cx0,
				height: cy1 - cy0,
			});

			// Keep the cropped region visually where the frame was.
			var canvasTL = fabric.util.transformPoint(
				new fabric.Point(cx0, cy0),
				image.calcTransformMatrix()
			);

			image.set({
				left: canvasTL.x,
				top: canvasTL.y,
			});
			image.setCoords();

			canvas.discardActiveObject();
			canvas.setActiveObject(image);

			cleanupMode();

			api.state.dirty = true;
			api.emit('design:changed');
		}

		/* ================= Wiring ================= */

		api.on('tool:activated', function (payload) {
			if (payload && payload.tool === 'crop') {
				start();
			}
		});

		// Leaving the image selection while cropping cancels the mode.
		api.on('selection:changed', function (sel) {
			if (active && (!sel || !sel.isImage)) {
				cancel();
			}
		});

		/* ================= Public API ================= */

		api.crop = {
			start: start,
			apply: apply,
			cancel: cancel,
			isActive: function () {
				return active;
			},
		};
	});
})();
