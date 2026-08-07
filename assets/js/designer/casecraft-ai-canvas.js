/**
 * CaseCraft AI — Designer canvas module (Fabric.js wrapper).
 *
 * Owns the Fabric surface and every coordinate system in the designer:
 *
 *   natural mockup px   → the mockup file's own pixels (catalog data)
 *   canvas px           → displayed mockup size (what Fabric works in)
 *   print px            → physical print at target DPI (export target)
 *
 * The canvas is sized to the displayed mockup; artwork is clipped to the
 * printable rectangle (canvas.clipPath) so the WYSIWYG promise holds —
 * what the customer sees is exactly what exports. A DOM guide frame
 * tracks the viewport (zoom/pan) so it always overlays the true area.
 *
 * Public API (CaseCraftAI.canvas):
 *   fabricCanvas, isReady, setModel, getPrintRect, getNaturalPrint,
 *   addImageFromUrl, addTextObject, removeActive, duplicateActive,
 *   moveLayer, snapActiveToCenter, zoomBy, resetView, serializeObjects,
 *   restoreObjects, clearArtwork, refreshLayout
 *
 * Events consumed: model:selected, designer:opened, core:booted.
 * Events emitted: canvas:ready, canvas:modelChanged, selection:changed,
 *   design:changed, canvas:zoomed.
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	if (!window.CaseCraftAI || !window.fabric) {
		return;
	}

	var app = window.CaseCraftAI;
	var config = app.config;

	var MIN_ZOOM = 0.5;
	var MAX_ZOOM = 4;

	app.register('canvas', function (api) {
		var root = document.getElementById('casecraft-ai-designer');
		if (!root) {
			return;
		}

		var canvasEl = root.querySelector('[data-casecraft-canvas]');
		var stageEl = root.querySelector('[data-casecraft-stage]');
		var mockupEl = root.querySelector('[data-casecraft-mockup]');
		var guideEl = root.querySelector('[data-casecraft-print-area]');
		var emptyEl = root.querySelector('[data-casecraft-canvas-empty]');

		if (!canvasEl || !stageEl) {
			return;
		}

		var fc = null;
		var model = null;

		// Print rectangle in canvas (displayed) pixels.
		var printRect = { x: 0, y: 0, w: 0, h: 0 };

		/* ================= Initialization ================= */

		fc = new fabric.Canvas(canvasEl, {
			preserveObjectStacking: true,
			backgroundColor: 'transparent',
			selection: true,
			controlsAboveOverlay: true,
			stopContextMenu: true,
			fireRightClick: false,
		});

		fc.on('selection:created', emitSelection);
		fc.on('selection:updated', emitSelection);
		fc.on('selection:cleared', function () {
			api.emit('selection:changed', null);
		});
		fc.on('object:modified', function () {
			api.state.dirty = true;
			api.emit('design:changed');
		});
		fc.on('after:render', updateGuide);

		function emitSelection() {
			var target = fc.getActiveObject();
			if (!target) {
				api.emit('selection:changed', null);
				return;
			}
			api.emit('selection:changed', {
				type: target.type,
				isImage: target.type === 'image',
				isText: target.type === 'i-text' || target.type === 'textbox' || target.type === 'text',
				object: target,
			});
		}

		/* ================= Model & layout ================= */

		function fitDisplay(naturalW, naturalH) {
			var box = stageEl.getBoundingClientRect();
			var availW = Math.max(120, box.width - 8);
			var availH = Math.max(120, box.height - 8);
			var fit = Math.min(availW / naturalW, availH / naturalH);
			// Never upscale beyond natural size on huge screens.
			if (fit > 1) {
				fit = 1;
			}
			return { w: Math.round(naturalW * fit), h: Math.round(naturalH * fit), scale: fit };
		}

		function setModel(nextModel) {
			if (!nextModel || !nextModel.mockup || !nextModel.mockup.imageUrl) {
				return;
			}

			model = nextModel;

			var img = new Image();
			img.onload = function () {
				var naturalW = img.naturalWidth || img.width;
				var naturalH = img.naturalHeight || img.height;
				var display = fitDisplay(naturalW, naturalH);
				var scale = display.w / naturalW;

				// Mockup underlay.
				mockupEl.src = nextModel.mockup.imageUrl;
				mockupEl.style.width = display.w + 'px';
				mockupEl.style.height = display.h + 'px';
				mockupEl.hidden = false;

				// Canvas surface over the mockup.
				fc.setDimensions({ width: display.w, height: display.h });
				fc.setZoom(1);
				fc.setViewportTransform([1, 0, 0, 1, 0, 0]);

				// Printable rectangle: mockup px → canvas px.
				var mx = nextModel.mockup.printX || 0;
				var my = nextModel.mockup.printY || 0;
				var mw = nextModel.mockup.printWidth || naturalW;
				var mh = nextModel.mockup.printHeight || naturalH;

				printRect = {
					x: mx * scale,
					y: my * scale,
					w: mw * scale,
					h: mh * scale,
				};

				fc.clipPath = new fabric.Rect({
					left: printRect.x,
					top: printRect.y,
					width: printRect.w,
					height: printRect.h,
					absolutePositioned: true,
				});

				if (emptyEl) {
					emptyEl.hidden = true;
				}
				if (guideEl) {
					guideEl.hidden = false;
				}

				fc.renderAll();
				updateGuide();

				api.emit('canvas:modelChanged', { model: model, printRect: printRect });
			};
			img.onerror = function () {
				api.toast(api.t('uploadFailed'), 'error');
			};
			img.src = nextModel.mockup.imageUrl;
		}

		function updateGuide() {
			if (!guideEl || !model) {
				return;
			}
			var vt = fc.viewportTransform;
			var zoom = fc.getZoom();

			var x = vt[0] * printRect.x + vt[2] * printRect.y + vt[4];
			var y = vt[1] * printRect.x + vt[3] * printRect.y + vt[5];

			guideEl.style.left = x + 'px';
			guideEl.style.top = y + 'px';
			guideEl.style.width = printRect.w * zoom + 'px';
			guideEl.style.height = printRect.h * zoom + 'px';
		}

		var resizeTimer = null;
		window.addEventListener('resize', function () {
			if (!model) {
				return;
			}
			window.clearTimeout(resizeTimer);
			resizeTimer = window.setTimeout(function () {
				// Re-fit without losing artwork: rescale objects proportionally.
				var oldW = fc.getWidth();
				setModel(model);
				if (oldW > 0) {
					var ratio = fc.getWidth() / oldW;
					if (ratio !== 1 && Math.abs(ratio - 1) > 0.001) {
						fc.getObjects().forEach(function (obj) {
							obj.left = obj.left * ratio;
							obj.top = obj.top * ratio;
							obj.scaleX = obj.scaleX * ratio;
							obj.scaleY = obj.scaleY * ratio;
							obj.setCoords();
						});
						fc.renderAll();
					}
				}
			}, 160);
		});

		/* ================= Object operations ================= */

		function centerInPrint(obj) {
			obj.left = printRect.x + (printRect.w - obj.getScaledWidth()) / 2;
			obj.top = printRect.y + (printRect.h - obj.getScaledHeight()) / 2;
			obj.setCoords();
		}

		function addImageFromUrl(url, meta) {
			fabric.Image.fromURL(
				url,
				function (img) {
					if (!img || !img.width) {
						api.toast(api.t('uploadFailed'), 'error');
						return;
					}

					// Fit inside 80% of the print area on insert.
					var maxW = printRect.w * 0.8;
					var maxH = printRect.h * 0.8;
					var fit = Math.min(maxW / img.width, maxH / img.height, 1);

					img.scaleX = fit;
					img.scaleY = fit;
					img.set({
						crossOrigin: 'anonymous',
						ccSource: meta && meta.source ? meta.source : 'upload',
					});

					centerInPrint(img);
					fc.add(img);
					fc.setActiveObject(img);
					fc.renderAll();

					api.state.dirty = true;
					api.emit('design:changed');
					api.emit('object:added', { object: img });
				},
				{ crossOrigin: 'anonymous' }
			);
		}

		function addTextObject(options) {
			options = options || {};
			var text = new fabric.Textbox(options.text || api.t('addText'), {
				left: printRect.x + printRect.w * 0.1,
				top: printRect.y + printRect.h * 0.4,
				width: printRect.w * 0.8,
				fontFamily: options.fontFamily || 'Inter',
				fontSize: options.fontSize || Math.max(16, Math.round(printRect.h / 8)),
				fill: options.fill || '#000000',
				textAlign: options.textAlign || 'center',
				splitByGrapheme: true,
			});

			fc.add(text);
			fc.setActiveObject(text);
			fc.renderAll();

			api.state.dirty = true;
			api.emit('design:changed');
			api.emit('object:added', { object: text });

			return text;
		}

		function removeActive() {
			var obj = fc.getActiveObject();
			if (!obj) {
				return;
			}
			if (obj.type === 'activeSelection') {
				obj.getObjects().forEach(function (o) {
					fc.remove(o);
				});
				fc.discardActiveObject();
			} else {
				fc.remove(obj);
			}
			fc.renderAll();
			api.state.dirty = true;
			api.emit('design:changed');
		}

		function duplicateActive() {
			var obj = fc.getActiveObject();
			if (!obj) {
				return;
			}
			obj.clone(function (cloned) {
				cloned.set({
					left: cloned.left + 16,
					top: cloned.top + 16,
				});
				fc.add(cloned);
				fc.setActiveObject(cloned);
				fc.renderAll();
				api.state.dirty = true;
				api.emit('design:changed');
			}, ['cc', 'ccSource']);
		}

		function moveLayer(direction) {
			var obj = fc.getActiveObject();
			if (!obj) {
				return;
			}
			if (direction === 'up') {
				fc.bringForward(obj);
			} else {
				fc.sendBackwards(obj);
			}
			fc.renderAll();
			api.state.dirty = true;
			api.emit('design:changed');
			api.emit('layers:changed');
		}

		function snapActiveToCenter() {
			var obj = fc.getActiveObject();
			if (!obj) {
				return;
			}
			centerInPrint(obj);
			fc.renderAll();
			api.state.dirty = true;
			api.emit('design:changed');
		}

		/* ================= View ================= */

		function zoomBy(factor) {
			var center = new fabric.Point(fc.getWidth() / 2, fc.getHeight() / 2);
			var next = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, fc.getZoom() * factor));
			fc.zoomToPoint(center, next);
			updateGuide();
			api.emit('canvas:zoomed', { zoom: next });
		}

		function resetView() {
			fc.setZoom(1);
			fc.setViewportTransform([1, 0, 0, 1, 0, 0]);
			updateGuide();
			api.emit('canvas:zoomed', { zoom: 1 });
		}

		/* ================= Serialization ================= */

		var CUSTOM_PROPS = ['cc', 'ccSource'];

		function serializeObjects() {
			var json = fc.toJSON(CUSTOM_PROPS.concat(['ccOverlay']));
			return (json.objects || []).filter(function (obj) {
				// Transient UI objects (crop overlay etc.) never persist.
				return !obj.ccOverlay;
			});
		}

		function resolveSrc(src) {
			if (!src) {
				return src;
			}
			// Relative storage paths resolve against the storage root.
			if (src.indexOf('http') !== 0 && src.indexOf('data:') !== 0) {
				return config.storageUrl + src;
			}
			return src;
		}

		function restoreObjects(objects, onDone) {
			if (!Array.isArray(objects) || objects.length === 0) {
				if (onDone) {
					onDone();
				}
				return;
			}

			var prepared = objects.map(function (obj) {
				var copy = Object.assign({}, obj);
				if (copy.type === 'image' && copy.src) {
					copy.src = resolveSrc(copy.src);
					copy.crossOrigin = 'anonymous';
				}
				return copy;
			});

			fc.loadFromJSON({ objects: prepared }, function () {
				fc.renderAll();
				api.emit('layers:changed');
				if (onDone) {
					onDone();
				}
			});
		}

		function clearArtwork() {
			fc.getObjects().slice().forEach(function (obj) {
				fc.remove(obj);
			});
			fc.discardActiveObject();
			fc.renderAll();
			api.emit('layers:changed');
		}

		/* ================= Wiring ================= */

		api.on('model:selected', setModel);

		api.on('designer:opened', function () {
			// Re-measure once visible (the stage has layout now).
			if (model) {
				setModel(model);
			}
		});

		/* ================= Public API ================= */

		api.canvas = {
			fabricCanvas: fc,
			isReady: function () {
				return !!model;
			},
			getModel: function () {
				return model;
			},
			setModel: setModel,
			getPrintRect: function () {
				return Object.assign({}, printRect);
			},
			getNaturalPrint: function () {
				if (!model || !mockupEl.naturalWidth) {
					return null;
				}
				var scale = mockupEl.naturalWidth / Math.max(1, fc.getWidth());
				return {
					x: Math.round(printRect.x * scale),
					y: Math.round(printRect.y * scale),
					w: Math.round(printRect.w * scale),
					h: Math.round(printRect.h * scale),
					naturalWidth: mockupEl.naturalWidth,
					naturalHeight: mockupEl.naturalHeight,
				};
			},
			addImageFromUrl: addImageFromUrl,
			addTextObject: addTextObject,
			removeActive: removeActive,
			duplicateActive: duplicateActive,
			moveLayer: moveLayer,
			snapActiveToCenter: snapActiveToCenter,
			zoomBy: zoomBy,
			resetView: resetView,
			serializeObjects: serializeObjects,
			restoreObjects: restoreObjects,
			clearArtwork: clearArtwork,
			refreshLayout: function () {
				if (model) {
					setModel(model);
				}
			},
		};

		api.emit('canvas:ready');
	});
})();
