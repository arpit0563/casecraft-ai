/**
 * CaseCraft AI — Mockups screen: printable-area editor.
 *
 * The flagship admin interaction. On #casecraft-ai-print-area-editor
 * (rendered with the mockup image URL + input field selectors):
 *
 *   - drag on empty mockup space  → draws the printable rectangle;
 *   - drag inside the rectangle   → moves it;
 *   - drag the corner handle      → resizes it;
 *   - all coordinates live in NATURAL mockup pixels (what the server
 *     stores), translated to/from display space automatically;
 *   - bidirectional sync with the four pixel inputs — typing exact
 *     values moves the rectangle, dragging updates the inputs. The
 *     screen remains fully usable with the inputs alone (no JS or
 *     pointer required).
 *
 * @package CaseCraft_AI
 * @since   1.0.0
 */
(function () {
	'use strict';

	var editor = document.getElementById('casecraft-ai-print-area-editor');

	if (!editor) {
		return;
	}

	var imageUrl = editor.getAttribute('data-image-url');

	if (!imageUrl) {
		return;
	}

	var inputX = document.querySelector(editor.getAttribute('data-x-field') || '#print_x');
	var inputY = document.querySelector(editor.getAttribute('data-y-field') || '#print_y');
	var inputW = document.querySelector(editor.getAttribute('data-width-field') || '#print_width');
	var inputH = document.querySelector(editor.getAttribute('data-height-field') || '#print_height');

	if (!inputX || !inputY || !inputW || !inputH) {
		return;
	}

	/* ================= DOM setup ================= */

	editor.style.position = 'relative';

	var img = document.createElement('img');
	img.alt = '';
	img.draggable = false;
	img.src = imageUrl;
	editor.appendChild(img);

	var rectEl = document.createElement('div');
	rectEl.className = 'casecraft-ai-print-area-editor__rect';
	rectEl.hidden = true;

	var handleEl = document.createElement('div');
	handleEl.className = 'casecraft-ai-print-area-editor__handle';
	rectEl.appendChild(handleEl);

	editor.appendChild(rectEl);

	/* ================= Coordinate state (natural px) ================= */

	var natural = { w: 0, h: 0 };
	var area = { x: 0, y: 0, w: 0, h: 0 };
	var scale = 1;
	var hasArea = false;

	var MIN_SIZE = 8; // natural px

	function clamp(v, min, max) {
		return Math.max(min, Math.min(max, v));
	}

	function computeScale() {
		if (!natural.w) {
			return;
		}
		scale = img.clientWidth / natural.w || 1;
	}

	function updateRectEl() {
		if (!hasArea) {
			rectEl.hidden = true;
			return;
		}
		rectEl.hidden = false;
		rectEl.style.left = img.offsetLeft + area.x * scale + 'px';
		rectEl.style.top = img.offsetTop + area.y * scale + 'px';
		rectEl.style.width = area.w * scale + 'px';
		rectEl.style.height = area.h * scale + 'px';
	}

	function syncInputs() {
		inputX.value = String(Math.round(area.x));
		inputY.value = String(Math.round(area.y));
		inputW.value = String(Math.round(area.w));
		inputH.value = String(Math.round(area.h));
	}

	function readInputs() {
		var x = parseFloat(inputX.value) || 0;
		var y = parseFloat(inputY.value) || 0;
		var w = parseFloat(inputW.value) || 0;
		var h = parseFloat(inputH.value) || 0;

		if (w <= 0 || h <= 0) {
			hasArea = false;
			updateRectEl();
			return;
		}

		area.x = clamp(x, 0, Math.max(0, natural.w - MIN_SIZE));
		area.y = clamp(y, 0, Math.max(0, natural.h - MIN_SIZE));
		area.w = clamp(w, MIN_SIZE, natural.w - area.x);
		area.h = clamp(h, MIN_SIZE, natural.h - area.y);
		hasArea = true;
		updateRectEl();
	}

	[inputX, inputY, inputW, inputH].forEach(function (input) {
		input.addEventListener('input', readInputs);
		input.addEventListener('change', readInputs);
	});

	/* ================= Pointer interactions ================= */

	var mode = null; // 'draw' | 'move' | 'resize'
	var anchor = { x: 0, y: 0 };
	var moveStart = { x: 0, y: 0, ax: 0, ay: 0 };

	function toNatural(clientX, clientY) {
		var box = img.getBoundingClientRect();
		return {
			x: clamp((clientX - box.left) / scale, 0, natural.w),
			y: clamp((clientY - box.top) / scale, 0, natural.h),
		};
	}

	function hitRect(clientX, clientY) {
		var box = rectEl.getBoundingClientRect();
		return (
			clientX >= box.left && clientX <= box.right &&
			clientY >= box.top && clientY <= box.bottom
		);
	}

	editor.addEventListener('pointerdown', function (e) {
		if (!natural.w) {
			return;
		}
		e.preventDefault();
		editor.setPointerCapture(e.pointerId);

		if (e.target === handleEl && hasArea) {
			mode = 'resize';
			return;
		}

		if (hasArea && hitRect(e.clientX, e.clientY) && e.target !== editor && e.target !== img) {
			mode = 'move';
			var p0 = toNatural(e.clientX, e.clientY);
			moveStart = { x: p0.x, y: p0.y, ax: area.x, ay: area.y };
			return;
		}

		mode = 'draw';
		anchor = toNatural(e.clientX, e.clientY);
		area = { x: anchor.x, y: anchor.y, w: 0, h: 0 };
		hasArea = true;
		updateRectEl();
	});

	editor.addEventListener('pointermove', function (e) {
		if (!mode) {
			return;
		}
		e.preventDefault();

		var p = toNatural(e.clientX, e.clientY);

		if (mode === 'draw') {
			var x = Math.min(anchor.x, p.x);
			var y = Math.min(anchor.y, p.y);
			area = {
				x: x,
				y: y,
				w: Math.abs(p.x - anchor.x),
				h: Math.abs(p.y - anchor.y),
			};
		} else if (mode === 'move') {
			var dx = p.x - moveStart.x;
			var dy = p.y - moveStart.y;
			area.x = clamp(moveStart.ax + dx, 0, natural.w - area.w);
			area.y = clamp(moveStart.ay + dy, 0, natural.h - area.h);
		} else if (mode === 'resize') {
			var newW = clamp(p.x - area.x, MIN_SIZE, natural.w - area.x);
			var newH = clamp(p.y - area.y, MIN_SIZE, natural.h - area.y);
			area.w = newW;
			area.h = newH;
		}

		updateRectEl();
		syncInputs();
	});

	function endPointer(e) {
		if (!mode) {
			return;
		}

		// A near-zero draw is treated as a click: keep any existing area.
		if (mode === 'draw' && (area.w < MIN_SIZE || area.h < MIN_SIZE)) {
			hasArea = parseFloat(inputW.value) > 0 && parseFloat(inputH.value) > 0;
			readInputs();
		} else {
			// Snap to whole natural pixels for clean stored values.
			area.x = Math.round(area.x);
			area.y = Math.round(area.y);
			area.w = Math.round(area.w);
			area.h = Math.round(area.h);
			syncInputs();
			updateRectEl();
		}

		mode = null;
	}

	editor.addEventListener('pointerup', endPointer);
	editor.addEventListener('pointercancel', endPointer);

	/* ================= Image load & resize ================= */

	img.addEventListener('load', function () {
		natural = { w: img.naturalWidth, h: img.naturalHeight };
		computeScale();
		readInputs(); // Position any saved rectangle.
	});

	window.addEventListener('resize', function () {
		computeScale();
		updateRectEl();
	});
})();
