/**
 * CaseCraft AI — Designer text module.
 *
 * Text layers + typography:
 *
 *   - "+ Add Text" creates a Textbox scaled to the print area;
 *   - font select filled from the config catalog; choosing a family
 *     lazy-loads its Google Fonts stylesheet (once per family) and waits
 *     for document.fonts before re-rendering, so canvas metrics are
 *     never measured against a fallback face;
 *   - size / color / alignment controls sync two-ways with the active
 *     text object;
 *   - curved text: rendered as a character group along a circle, with
 *     the source text preserved in the `cc` schema object — edits
 *     (content, size, color, radius) rebuild the arc; untoggling
 *     rebuilds a plain Textbox. Curve data persists through save/load
 *     inside the whitelisted `cc` schema fields;
 *   - emoji buttons append to the active text (native rendering).
 *
 * Consumes: selection:changed, core:booted.
 * Emits:   design:changed, layers:changed.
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

	app.register('text', function (api) {
		var root = document.getElementById('casecraft-ai-designer');
		if (!root) {
			return;
		}

		var addBtn = root.querySelector('[data-casecraft-add-text]');
		var fontSelect = root.querySelector('[data-casecraft-font-family]');
		var sizeSlider = root.querySelector('[data-casecraft-font-size]');
		var sizeOut = root.querySelector('[data-casecraft-font-size-out]');
		var colorInput = root.querySelector('[data-casecraft-font-color]');
		var swatches = Array.prototype.slice.call(root.querySelectorAll('[data-casecraft-color]'));
		var alignBtns = Array.prototype.slice.call(root.querySelectorAll('[data-casecraft-align]'));
		var curvedToggle = root.querySelector('[data-casecraft-curved-toggle]');
		var curveRow = root.querySelector('[data-casecraft-curve-row]');
		var curveSlider = root.querySelector('[data-casecraft-curve-radius]');
		var curveOut = root.querySelector('[data-casecraft-curve-radius-out]');
		var emojiRow = root.querySelector('[data-casecraft-emoji-row]');

		var fonts = (config && config.fonts && config.fonts.fonts) || [];
		var loadedFonts = {};
		var injectedLinks = {};

		/* ================= Font loading ================= */

		function fontWeights(family) {
			for (var i = 0; i < fonts.length; i++) {
				if (fonts[i].family === family) {
					return fonts[i].weights || [400];
				}
			}
			return [400, 700];
		}

		function ensureFont(family) {
			if (!family || loadedFonts[family]) {
				return Promise.resolve();
			}

			var weights = fontWeights(family);
			// Note: the merchant API key stays server-side (catalog fetch
			// only); client stylesheet loading works without it.
			var href =
				'https://fonts.googleapis.com/css2?family=' +
				encodeURIComponent(family) +
				':wght@' + weights.join(';') +
				'&display=swap';

			if (!injectedLinks[family]) {
				var link = document.createElement('link');
				link.rel = 'stylesheet';
				link.href = href;
				document.head.appendChild(link);
				injectedLinks[family] = link;
			}

			var spec = '16px "' + family + '"';
			var wait = document.fonts && document.fonts.load ? document.fonts.load(spec) : Promise.resolve();

			return wait
				.catch(function () { /* fallback face remains; non-fatal */ })
				.then(function () {
					loadedFonts[family] = true;
					var fc = api.canvas ? api.canvas.fabricCanvas : null;
					if (fc) {
						fc.renderAll();
					}
				});
		}

		function populateFontSelect() {
			if (!fontSelect) {
				return;
			}
			fontSelect.innerHTML = '';
			fonts.forEach(function (font) {
				var opt = document.createElement('option');
				opt.value = font.family;
				opt.textContent = font.family;
				fontSelect.appendChild(opt);
			});
		}

		/* ================= Active object helpers ================= */

		function activeText() {
			var fc = api.canvas ? api.canvas.fabricCanvas : null;
			if (!fc) {
				return null;
			}
			var obj = fc.getActiveObject();
			if (!obj) {
				return null;
			}
			if (obj.type === 'textbox' || obj.type === 'i-text' || obj.type === 'text') {
				return obj;
			}
			if (obj.type === 'group' && obj.cc && obj.cc.curved) {
				return obj;
			}
			return null;
		}

		function markChanged() {
			api.state.dirty = true;
			api.emit('design:changed');
		}

		/* ================= Curved text ================= */

		function buildCurvedGroup(text, opts) {
			var fc = api.canvas.fabricCanvas;
			var radius = opts.radius;
			var fontSize = opts.fontSize;
			var family = opts.fontFamily;
			var fill = opts.fill;

			var measure = document.createElement('canvas').getContext('2d');
			measure.font = fontSize + 'px "' + family + '"';

			var chars = Array.from(text);
			var widths = chars.map(function (ch) {
				return Math.max(2, measure.measureText(ch).width);
			});
			var totalWidth = widths.reduce(function (a, b) {
				return a + b;
			}, 0);

			var totalAngle = totalWidth / radius; // radians
			var theta = -totalAngle / 2;
			var pieces = [];

			for (var i = 0; i < chars.length; i++) {
				var charAngle = widths[i] / radius;
				var mid = theta + charAngle / 2;

				var t = new fabric.Text(chars[i], {
					fontFamily: family,
					fontSize: fontSize,
					fill: fill,
					left: radius * Math.sin(mid),
					top: -radius * Math.cos(mid) + radius,
					angle: (mid * 180) / Math.PI,
					originX: 'center',
					originY: 'center',
					selectable: false,
					evented: false,
				});

				pieces.push(t);
				theta += charAngle;
			}

			var group = new fabric.Group(pieces, {
				left: opts.left,
				top: opts.top,
				cc: {
					curved: true,
					text: text,
					radius: radius,
					fontSize: fontSize,
					fontFamily: family,
					fill: fill,
				},
			});

			return group;
		}

		function rebuildCurved(group, overrides) {
			var fc = api.canvas.fabricCanvas;
			var cc = Object.assign({}, group.cc, overrides || {});
			var replacement = buildCurvedGroup(cc.text, {
				radius: cc.radius,
				fontSize: cc.fontSize,
				fontFamily: cc.fontFamily,
				fill: cc.fill,
				left: group.left,
				top: group.top,
			});

			fc.remove(group);
			fc.add(replacement);
			fc.setActiveObject(replacement);
			fc.renderAll();
			api.emit('layers:changed');
			markChanged();
			return replacement;
		}

		function curvedToPlain(group) {
			var fc = api.canvas.fabricCanvas;
			var cc = group.cc || {};

			var box = new fabric.Textbox(cc.text || '', {
				left: group.left,
				top: group.top,
				fontFamily: cc.fontFamily || 'Inter',
				fontSize: cc.fontSize || 28,
				fill: cc.fill || '#000000',
				textAlign: 'center',
				width: 240,
				splitByGrapheme: true,
			});

			fc.remove(group);
			fc.add(box);
			fc.setActiveObject(box);
			fc.renderAll();
			api.emit('layers:changed');
			markChanged();
		}

		function applyCurved(textObj) {
			var fc = api.canvas.fabricCanvas;
			var group = buildCurvedGroup(textObj.text || ' ', {
				radius: curveSlider ? parseInt(curveSlider.value, 10) || 180 : 180,
				fontSize: textObj.fontSize || 28,
				fontFamily: textObj.fontFamily || 'Inter',
				fill: textObj.fill || '#000000',
				left: textObj.left,
				top: textObj.top,
			});

			fc.remove(textObj);
			fc.add(group);
			fc.setActiveObject(group);
			fc.renderAll();
			api.emit('layers:changed');
			markChanged();
		}

		/* ================= Control bindings ================= */

		if (addBtn) {
			addBtn.addEventListener('click', function () {
				if (!api.canvas || !api.canvas.isReady()) {
					api.toast(api.t('selectModel'), 'error');
					return;
				}
				var family = fontSelect ? fontSelect.value : 'Inter';
				ensureFont(family).then(function () {
					api.canvas.addTextObject({
						fontFamily: family,
						fontSize: sizeSlider ? parseInt(sizeSlider.value, 10) : 32,
					});
				});
			});
		}

		if (fontSelect) {
			fontSelect.addEventListener('change', function () {
				var family = fontSelect.value;
				ensureFont(family).then(function () {
					var obj = activeText();
					if (!obj) {
						return;
					}
					if (obj.type === 'group' && obj.cc && obj.cc.curved) {
						rebuildCurved(obj, { fontFamily: family });
					} else {
						obj.set('fontFamily', family);
						api.canvas.fabricCanvas.renderAll();
						markChanged();
					}
				});
			});
		}

		if (sizeSlider) {
			sizeSlider.addEventListener('input', function () {
				var size = parseInt(sizeSlider.value, 10);
				if (sizeOut) {
					sizeOut.textContent = String(size);
				}
				var obj = activeText();
				if (!obj) {
					return;
				}
				if (obj.type === 'group' && obj.cc && obj.cc.curved) {
					rebuildCurved(obj, { fontSize: size });
				} else {
					obj.set('fontSize', size);
					api.canvas.fabricCanvas.renderAll();
					markChanged();
				}
			});
		}

		function applyColor(color) {
			var obj = activeText();
			if (!obj) {
				return;
			}
			if (obj.type === 'group' && obj.cc && obj.cc.curved) {
				rebuildCurved(obj, { fill: color });
			} else {
				obj.set('fill', color);
				api.canvas.fabricCanvas.renderAll();
				markChanged();
			}
			swatches.forEach(function (s) {
				s.classList.toggle('is-active', s.getAttribute('data-casecraft-color') === color);
			});
		}

		swatches.forEach(function (swatch) {
			swatch.addEventListener('click', function () {
				applyColor(swatch.getAttribute('data-casecraft-color'));
			});
		});

		if (colorInput) {
			colorInput.addEventListener('input', function () {
				applyColor(colorInput.value);
			});
		}

		alignBtns.forEach(function (btn) {
			btn.addEventListener('click', function () {
				var obj = activeText();
				if (obj && obj.type !== 'group') {
					obj.set('textAlign', btn.getAttribute('data-casecraft-align'));
					api.canvas.fabricCanvas.renderAll();
					markChanged();
				}
				alignBtns.forEach(function (b) {
					b.classList.toggle('is-active', b === btn);
				});
			});
		});

		if (curvedToggle) {
			curvedToggle.addEventListener('change', function () {
				var obj = activeText();
				if (curveRow) {
					curveRow.hidden = !curvedToggle.checked;
				}
				if (!obj) {
					return;
				}
				if (curvedToggle.checked && obj.type !== 'group') {
					applyCurved(obj);
				} else if (!curvedToggle.checked && obj.type === 'group' && obj.cc && obj.cc.curved) {
					curvedToPlain(obj);
				}
			});
		}

		if (curveSlider) {
			curveSlider.addEventListener('input', function () {
				var radius = parseInt(curveSlider.value, 10);
				if (curveOut) {
					curveOut.textContent = String(radius);
				}
				var obj = activeText();
				if (obj && obj.type === 'group' && obj.cc && obj.cc.curved) {
					rebuildCurved(obj, { radius: radius });
				}
			});
		}

		if (emojiRow) {
			emojiRow.addEventListener('click', function (e) {
				var btn = e.target.closest('[data-casecraft-emoji]');
				if (!btn) {
					return;
				}
				var emoji = btn.getAttribute('data-casecraft-emoji');
				var obj = activeText();

				if (obj && obj.type !== 'group') {
					obj.set('text', (obj.text || '') + emoji);
					api.canvas.fabricCanvas.renderAll();
					markChanged();
				} else if (obj && obj.cc && obj.cc.curved) {
					rebuildCurved(obj, { text: (obj.cc.text || '') + emoji });
				} else if (api.canvas && api.canvas.isReady()) {
					api.canvas.addTextObject({ text: emoji });
				}
			});
		}

		/* ================= Selection sync ================= */

		api.on('selection:changed', function (sel) {
			var obj = sel && sel.object ? sel.object : null;
			var isCurvedGroup = !!(obj && obj.type === 'group' && obj.cc && obj.cc.curved);

			if (!obj || (!sel.isText && !isCurvedGroup)) {
				return;
			}

			if (isCurvedGroup) {
				var cc = obj.cc;
				if (fontSelect) {
					fontSelect.value = cc.fontFamily || '';
				}
				if (sizeSlider) {
					sizeSlider.value = String(cc.fontSize || 28);
				}
				if (sizeOut) {
					sizeOut.textContent = String(cc.fontSize || 28);
				}
				if (curvedToggle) {
					curvedToggle.checked = true;
				}
				if (curveRow) {
					curveRow.hidden = false;
				}
				if (curveSlider && cc.radius) {
					curveSlider.value = String(cc.radius);
				}
				if (curveOut && cc.radius) {
					curveOut.textContent = String(cc.radius);
				}
				swatches.forEach(function (s) {
					s.classList.toggle('is-active', s.getAttribute('data-casecraft-color') === cc.fill);
				});
				return;
			}

			if (fontSelect) {
				fontSelect.value = obj.fontFamily || '';
			}
			if (sizeSlider && obj.fontSize) {
				sizeSlider.value = String(Math.round(obj.fontSize));
			}
			if (sizeOut && obj.fontSize) {
				sizeOut.textContent = String(Math.round(obj.fontSize));
			}
			if (curvedToggle) {
				curvedToggle.checked = false;
			}
			if (curveRow) {
				curveRow.hidden = true;
			}
			swatches.forEach(function (s) {
				s.classList.toggle('is-active', s.getAttribute('data-casecraft-color') === obj.fill);
			});
			alignBtns.forEach(function (b) {
				b.classList.toggle('is-active', b.getAttribute('data-casecraft-align') === obj.textAlign);
			});
		});

		/* ================= Init ================= */

		populateFontSelect();

		api.text = {
			ensureFont: ensureFont,
		};
	});
})();
