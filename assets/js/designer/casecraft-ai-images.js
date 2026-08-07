/**
 * CaseCraft AI — Designer images module.
 *
 * Customer upload pipeline + session image library:
 *
 *   1. Intake — hidden file input (shared with the toolbar), dropzone
 *      click, and drag & drop with visual feedback; `multiple` honored.
 *   2. Client-side validation mirroring the server settings exactly
 *      (allowed MIME, byte cap, pixel-dimension cap) so failures are
 *      instant and never waste a round-trip; the server re-validates
 *      everything regardless.
 *   3. Transport — CaseCraftAI.api.upload (REST /uploads); the returned
 *      storage-relative path + URL feed both the library and canvas.
 *   4. Session library — thumbnails in [data-casecraft-image-list];
 *      click inserts onto the canvas, ✕ removes from the session list
 *      (server files are cleaned by retention, never by the client).
 *
 * Consumes: canvas:ready. Emits: images:uploaded, images:changed.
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

	app.register('images', function (api) {
		var root = document.getElementById('casecraft-ai-designer');
		if (!root) {
			return;
		}

		var fileInput = root.querySelector('[data-casecraft-file-input]');
		var dropzone = root.querySelector('[data-casecraft-dropzone]');
		var statusEl = root.querySelector('[data-casecraft-upload-status]');
		var listEl = root.querySelector('[data-casecraft-image-list]');
		var emptyEl = root.querySelector('[data-casecraft-image-empty]');

		if (!fileInput) {
			return;
		}

		// Session library: [{ path, url, width, height }]
		var library = [];
		var uploading = 0;

		var settings = (config && config.settings) || {};
		var allowedTypes = settings.allowedUploadTypes || ['image/jpeg', 'image/png', 'image/webp'];
		var maxBytes = settings.maxUploadBytes || 10 * 1024 * 1024;
		var maxDimension = settings.maxImageDimension || 6000;

		/* ================= UI helpers ================= */

		function setStatus(text) {
			if (!statusEl) {
				return;
			}
			if (text) {
				statusEl.textContent = text;
				statusEl.hidden = false;
			} else {
				statusEl.hidden = true;
			}
		}

		function renderLibrary() {
			if (!listEl) {
				return;
			}

			listEl.innerHTML = '';

			library.forEach(function (item, index) {
				var card = document.createElement('div');
				card.className = 'casecraft-ai-image-item';
				card.setAttribute('role', 'listitem');

				var img = document.createElement('img');
				img.src = item.url;
				img.alt = '';
				img.loading = 'lazy';
				img.addEventListener('click', function () {
					insertImage(item);
				});

				var remove = document.createElement('button');
				remove.type = 'button';
				remove.className = 'casecraft-ai-image-item__remove';
				remove.setAttribute('aria-label', api.t('delete'));
				remove.textContent = '✕';
				remove.addEventListener('click', function (e) {
					e.stopPropagation();
					library.splice(index, 1);
					renderLibrary();
					api.emit('images:changed', { count: library.length });
				});

				card.appendChild(img);
				card.appendChild(remove);
				listEl.appendChild(card);
			});

			if (emptyEl) {
				emptyEl.hidden = library.length > 0;
			}
		}

		function insertImage(item) {
			if (!api.canvas || !api.canvas.isReady()) {
				api.toast(api.t('selectModel'), 'error');
				return;
			}
			api.canvas.addImageFromUrl(item.url, { source: item.path });
		}

		/* ================= Validation ================= */

		function validateFile(file) {
			if (allowedTypes.indexOf(file.type) === -1) {
				return api.t('uploadType');
			}
			if (file.size > maxBytes) {
				return api.t('uploadTooLarge');
			}
			return null;
		}

		function checkDimensions(file) {
			return new Promise(function (resolve) {
				var url = URL.createObjectURL(file);
				var img = new Image();

				img.onload = function () {
					URL.revokeObjectURL(url);
					if (img.naturalWidth > maxDimension || img.naturalHeight > maxDimension) {
						resolve(
							api.t('uploadTooLarge')
						);
					} else {
						resolve(null);
					}
				};
				img.onerror = function () {
					URL.revokeObjectURL(url);
					resolve(api.t('uploadFailed'));
				};
				img.src = url;
			});
		}

		/* ================= Upload pipeline ================= */

		function processFile(file) {
			var problem = validateFile(file);

			if (problem) {
				api.toast(problem, 'error');
				return Promise.resolve();
			}

			return checkDimensions(file).then(function (dimensionProblem) {
				if (dimensionProblem) {
					api.toast(dimensionProblem, 'error');
					return;
				}

				uploading += 1;
				setStatus(api.t('uploading'));

				return api.api
					.upload(file)
					.then(function (res) {
						var data = res || {};
						var item = {
							path: data.path || '',
							url: data.url || '',
							width: data.width || 0,
							height: data.height || 0,
						};

						if (!item.url) {
							throw new Error('no-url');
						}

						library.push(item);
						renderLibrary();
						api.emit('images:uploaded', item);
						api.emit('images:changed', { count: library.length });

						// Auto-place the first upload for instant feedback.
						if (library.length === 1 && api.canvas && api.canvas.isReady()) {
							insertImage(item);
						}
					})
					.catch(function (err) {
						var msg = err && err.message ? err.message : '';
						api.toast(msg && msg !== 'no-url' ? msg : api.t('uploadFailed'), 'error');
					})
					.then(function () {
						uploading -= 1;
						if (uploading <= 0) {
							uploading = 0;
							setStatus(null);
						}
					});
			});
		}

		function processFiles(fileList) {
			var files = Array.prototype.slice.call(fileList || []);

			if (files.length === 0) {
				return;
			}

			// Sequential uploads: predictable progress, no burst rate limits.
			var chain = Promise.resolve();
			files.forEach(function (file) {
				chain = chain.then(function () {
					return processFile(file);
				});
			});
		}

		/* ================= Intake bindings ================= */

		fileInput.addEventListener('change', function () {
			processFiles(fileInput.files);
			fileInput.value = ''; // Allow re-selecting the same file.
		});

		if (dropzone) {
			dropzone.addEventListener('click', function () {
				fileInput.click();
			});

			dropzone.addEventListener('keydown', function (e) {
				if (e.key === 'Enter' || e.key === ' ') {
					e.preventDefault();
					fileInput.click();
				}
			});

			['dragenter', 'dragover'].forEach(function (evt) {
				dropzone.addEventListener(evt, function (e) {
					e.preventDefault();
					dropzone.classList.add('is-dragover');
				});
			});

			['dragleave', 'drop'].forEach(function (evt) {
				dropzone.addEventListener(evt, function (e) {
					e.preventDefault();
					dropzone.classList.remove('is-dragover');
				});
			});

			dropzone.addEventListener('drop', function (e) {
				if (e.dataTransfer && e.dataTransfer.files) {
					processFiles(e.dataTransfer.files);
				}
			});
		}

		// The toolbar Upload button routes through the same input.
		var toolbarUpload = root.querySelector('[data-casecraft-tool="upload"]');
		if (toolbarUpload) {
			toolbarUpload.addEventListener('click', function () {
				fileInput.click();
			});
		}

		/* ================= Public API ================= */

		api.images = {
			getLibrary: function () {
				return library.slice();
			},
			insert: insertImage,
		};
	});
})();
