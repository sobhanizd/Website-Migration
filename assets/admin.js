(function () {
	'use strict';

	var cfg = window.sitewemiAdmin || {};
	if (!cfg.ajaxUrl) {
		return;
	}

	var i18n = cfg.i18n || {};
	var ALARM_MS = 2500;
	var alarmTimer = null;
	var chunkSize = cfg.chunkSize || 512 * 1024;
	if (chunkSize > 1024 * 1024) {
		chunkSize = 512 * 1024;
	}
	if (chunkSize < 64 * 1024) {
		chunkSize = 64 * 1024;
	}
	var stepDelayMs = 0;

	function blobToBase64(blob) {
		return new Promise(function (resolve, reject) {
			var reader = new FileReader();
			reader.onload = function () {
				var result = String(reader.result || '');
				var comma = result.indexOf(',');
				resolve(comma >= 0 ? result.slice(comma + 1) : result);
			};
			reader.onerror = function () {
				reject(new Error('Could not read the backup chunk.'));
			};
			reader.readAsDataURL(blob);
		});
	}

	function $(sel, root) {
		return (root || document).querySelector(sel);
	}

	function setProgress(card, percent, message) {
		var wrap = $('.esm-progress', card);
		var bar = wrap && wrap.querySelector('.esm-progress-bar__fill');
		var label = wrap && wrap.querySelector('.esm-progress-label');
		var text = wrap && $('.esm-progress-text', wrap);
		if (!wrap) {
			return;
		}
		wrap.hidden = false;
		if (bar && typeof percent === 'number' && !isNaN(percent)) {
			var pct = Math.max(0, Math.min(100, percent));
			bar.style.width = pct + '%';
			if (label) {
				label.textContent = Math.round(pct) + '%';
			}
		}
		if (text) {
			text.textContent = message || '';
		}
	}

	function setStatus(el, message, kind) {
		if (!el) {
			return;
		}
		el.textContent = message || '';
		el.classList.remove('is-error', 'is-success', 'esm-completion-panel', 'esm-message-panel');
		if (kind) {
			el.classList.add('is-' + kind);
		}
	}

	function clearStatusPanel(el) {
		if (!el) {
			return;
		}
		el.textContent = '';
		el.className = 'esm-status';
	}

	function getAlarmEl() {
		return document.getElementById('esm-alarm');
	}

	function hideAlarm() {
		var alarm = getAlarmEl();
		if (alarmTimer) {
			clearTimeout(alarmTimer);
			alarmTimer = null;
		}
		if (!alarm) {
			return;
		}
		alarm.hidden = true;
		alarm.textContent = '';
		alarm.classList.remove('is-visible', 'is-info', 'is-success', 'is-error', 'is-warning');
	}

	function showAlarm(message, kind) {
		var alarm = getAlarmEl();
		if (!alarm || !message) {
			return;
		}
		if (alarmTimer) {
			clearTimeout(alarmTimer);
		}
		alarm.textContent = message;
		alarm.className = 'esm-alarm is-visible is-' + (kind || 'info');
		alarm.hidden = false;
		alarmTimer = setTimeout(hideAlarm, ALARM_MS);
	}

	function showPanelError(el, message) {
		if (!el) {
			return;
		}
		el.className = 'esm-status is-error esm-message-panel';
		el.innerHTML =
			'<div class="esm-message-panel__inner"><strong class="esm-message-panel__title">' +
			(i18n.errorTitle || 'Something went wrong') +
			'</strong><p class="esm-message-panel__text"></p></div>';
		var text = el.querySelector('.esm-message-panel__text');
		if (text) {
			text.textContent = message || '';
		}
	}

	function showCompletionPanel(el, opts) {
		if (!el) {
			return;
		}
		opts = opts || {};

		el.className = 'esm-status is-success esm-completion-panel';
		el.innerHTML =
			'<div class="esm-completion">' +
			'<strong class="esm-completion__title"></strong>' +
			'<p class="esm-completion__note"></p>' +
			'<p class="esm-completion__tip"></p>' +
			'<div class="esm-completion__actions"></div>' +
			'</div>';

		var titleEl = el.querySelector('.esm-completion__title');
		var noteEl = el.querySelector('.esm-completion__note');
		var tipEl = el.querySelector('.esm-completion__tip');
		var actions = el.querySelector('.esm-completion__actions');
		var tipText =
			opts.tip ||
			i18n.donePermalinkTip ||
			'Tip: Open Permalinks and click Save Changes — this often fixes broken links or 404s after a migration.';
		var permalinksUrl =
			opts.permalinksUrl ||
			(cfg.pages && cfg.pages.permalinks) ||
			'';

		if (titleEl) {
			titleEl.textContent = opts.title || '';
		}
		if (noteEl) {
			noteEl.textContent = opts.note || '';
		}
		if (tipEl) {
			tipEl.textContent = tipText;
		}

		if (actions) {
			if (opts.dashboardUrl) {
				var dashBtn = document.createElement('button');
				dashBtn.type = 'button';
				dashBtn.className = 'button button-primary esm-completion__btn';
				dashBtn.textContent = i18n.openDashboard || 'Log in';
				dashBtn.addEventListener('click', function () {
					window.location.href = opts.dashboardUrl;
				});
				actions.appendChild(dashBtn);
			}

			if (permalinksUrl) {
				var permalinksBtn = document.createElement('button');
				permalinksBtn.type = 'button';
				permalinksBtn.className = 'button esm-completion__btn esm-completion__btn--permalinks';
				permalinksBtn.textContent = i18n.openPermalinks || 'Open Permalinks';
				permalinksBtn.addEventListener('click', function () {
					window.location.href = permalinksUrl;
				});
				actions.appendChild(permalinksBtn);
			}

			var refreshBtn = document.createElement('button');
			refreshBtn.type = 'button';
			refreshBtn.className = 'button esm-completion__btn esm-completion__btn--refresh';
			refreshBtn.textContent = i18n.refreshPage || 'Refresh this page';
			refreshBtn.addEventListener('click', function () {
				window.location.reload();
			});
			actions.appendChild(refreshBtn);
		}

		el.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
	}

	function showAlarmThenError(el, message) {
		showAlarm(message, 'error');
		clearStatusPanel(el);
		setTimeout(function () {
			hideAlarm();
			showPanelError(el, message);
		}, ALARM_MS);
	}

	function showAlarmThenCompletion(el, alarmMessage, opts) {
		showAlarm(alarmMessage, 'success');
		setTimeout(function () {
			hideAlarm();
			showCompletionPanel(el, opts);
		}, ALARM_MS);
	}

	var modalResolve = null;

	function scrubModalExtras(modal) {
		if (!modal) {
			return;
		}
		var dialog = modal.querySelector('.esm-modal__dialog');
		Array.prototype.slice.call(modal.children).forEach(function (child) {
			if (
				!child.classList.contains('esm-modal__backdrop') &&
				!child.classList.contains('esm-modal__dialog')
			) {
				child.parentNode.removeChild(child);
			}
		});
		if (!dialog) {
			return;
		}
		Array.prototype.slice.call(dialog.children).forEach(function (child) {
			if (
				!child.classList.contains('esm-modal__header') &&
				!child.classList.contains('esm-modal__message') &&
				!child.classList.contains('esm-modal__actions')
			) {
				child.parentNode.removeChild(child);
			}
		});
	}

	function closeModal(result) {
		var modal = document.getElementById('esm-modal');
		if (modal) {
			if (modal._esmObserver) {
				modal._esmObserver.disconnect();
				modal._esmObserver = null;
			}
			var active = document.activeElement;
			if (active && modal.contains(active) && typeof active.blur === 'function') {
				active.blur();
			}
			// `hidden` already removes the modal from the accessibility tree. Setting aria-hidden
			// while a button inside still has focus triggers a browser warning.
			modal.hidden = true;
			modal.removeAttribute('aria-hidden');
		}
		document.body.classList.remove('esm-modal-open');
		if (modalResolve) {
			var resolve = modalResolve;
			modalResolve = null;
			resolve(!!result);
		}
	}

	function showConfirm(opts) {
		opts = opts || {};
		var modal = document.getElementById('esm-modal');
		if (!modal) {
			return Promise.resolve(window.confirm(opts.message || ''));
		}

		if (modal.parentNode !== document.body) {
			document.body.appendChild(modal);
		}

		var dialog = modal.querySelector('.esm-modal__dialog');
		var title = modal.querySelector('.esm-modal__title');
		var message = modal.querySelector('.esm-modal__message');
		var cancelBtn = modal.querySelector('.esm-modal__btn--cancel');
		var confirmBtn = modal.querySelector('.esm-modal__btn--confirm');

		if (title) {
			title.textContent = opts.title || i18n.confirmTitle || 'Please confirm';
		}
		if (message) {
			message.textContent = opts.message || '';
		}
		if (cancelBtn) {
			cancelBtn.textContent = opts.cancelText || i18n.cancel || 'Cancel';
			cancelBtn.hidden = !!opts.alertOnly;
		}
		if (confirmBtn) {
			confirmBtn.textContent = opts.confirmText || i18n.confirm || 'Continue';
		}
		if (dialog) {
			dialog.className =
				'esm-modal__dialog esm-modal__dialog--' + (opts.variant || 'default');
		}

		scrubModalExtras(modal);

		modal.hidden = false;
		modal.removeAttribute('aria-hidden');
		document.body.classList.add('esm-modal-open');

		if (window.MutationObserver) {
			if (modal._esmObserver) {
				modal._esmObserver.disconnect();
			}
			modal._esmObserver = new MutationObserver(function () {
				scrubModalExtras(modal);
			});
			modal._esmObserver.observe(modal, { childList: true, subtree: true });
		}

		if (confirmBtn) {
			confirmBtn.focus();
		}

		return new Promise(function (resolve) {
			modalResolve = resolve;
		});
	}

	function showAlertModal(message, title) {
		return showConfirm({
			title: title || i18n.errorTitle || 'Something went wrong',
			message: message,
			confirmText: i18n.ok || 'OK',
			alertOnly: true,
			variant: 'danger',
		});
	}

	function initModal() {
		var modal = document.getElementById('esm-modal');
		if (!modal || modal.dataset.esmBound === '1') {
			return;
		}
		modal.dataset.esmBound = '1';

		var cancelBtn = modal.querySelector('.esm-modal__btn--cancel');
		var confirmBtn = modal.querySelector('.esm-modal__btn--confirm');
		var backdrop = modal.querySelector('.esm-modal__backdrop');

		if (cancelBtn) {
			cancelBtn.addEventListener('click', function () {
				closeModal(false);
			});
		}
		if (confirmBtn) {
			confirmBtn.addEventListener('click', function () {
				closeModal(true);
			});
		}
		if (backdrop) {
			backdrop.addEventListener('click', function () {
				closeModal(false);
			});
		}
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape' && modal && !modal.hidden) {
				closeModal(false);
			}
		});
	}

	initModal();

	// Show backup times in the viewer's own time zone, not the site's.
	function localizeTimes() {
		var format = null;
		try {
			format = new Intl.DateTimeFormat(undefined, {
				year: 'numeric',
				month: 'short',
				day: 'numeric',
				hour: '2-digit',
				minute: '2-digit',
				timeZoneName: 'short',
			});
		} catch (e) {}
		document.querySelectorAll('time.esm-local-time[data-ts]').forEach(function (el) {
			var ts = parseInt(el.getAttribute('data-ts'), 10);
			if (!ts) {
				return;
			}
			var date = new Date(ts * 1000);
			el.textContent = format ? format.format(date) : date.toLocaleString();
		});
	}

	localizeTimes();

	function appendVisitSiteLink(el, url) {
		if (!el || !url) {
			return;
		}
		var link = document.createElement('a');
		link.href = url;
		link.className = 'esm-visit-site-btn';
		link.target = '_blank';
		link.rel = 'noopener noreferrer';
		var span = document.createElement('span');
		span.textContent = i18n.visitSite || 'View site';
		link.appendChild(span);
		el.appendChild(link);
	}

	function finishImportFlow(card, statusEl, data, alarmMsg, title, note) {
		setProgress(card, 100, alarmMsg || title || i18n.migrationFinished || 'Migration finished.');

		if (card) {
			var dropEl = card.querySelector('#esm-drop') || document.getElementById('esm-drop');
			if (dropEl) {
				dropEl.classList.remove('is-busy');
			}
		}
		document.querySelectorAll('.esm-restore, .esm-delete').forEach(function (btn) {
			btn.disabled = false;
		});

		var progressWrap = card && $('.esm-progress', card);
		if (progressWrap) {
			progressWrap.classList.add('is-complete');
		}

		showAlarmThenCompletion(statusEl, alarmMsg || title || i18n.migrationFinished || 'Migration finished.', {
			title: title || i18n.migrationFinished || 'Migration finished.',
			note:
				note ||
				i18n.doneImportNote ||
				'Migration finished successfully. Open the dashboard or refresh this page to continue.',
			dashboardUrl: data.auto_login_url || data.admin_url,
			permalinksUrl:
				data.permalinks_url ||
				(cfg.pages && cfg.pages.permalinks) ||
				'',
		});
	}

	function quietAdmin() {
		try {
			if (window.wp && wp.heartbeat && typeof wp.heartbeat.interval === 'function') {
				wp.heartbeat.interval(120);
			}
			if (window.wp && wp.heartbeat && typeof wp.heartbeat.stop === 'function') {
				wp.heartbeat.stop();
			}
			if (window.wp && wp.authCheck) {
				if (typeof jQuery !== 'undefined') {
					jQuery(document).off('heartbeat-tick.wp-auth-check');
					jQuery(document).off('heartbeat-send.wp-auth-check');
				}
			}
			var check = document.getElementById('wp-auth-check-wrap');
			if (check) {
				check.style.display = 'none';
				check.setAttribute('aria-hidden', 'true');
			}
		} catch (e) {}
	}

	function extractJson(text) {
		if (!text || typeof text !== 'string') {
			return null;
		}
		try {
			return JSON.parse(text);
		} catch (e) {}
		var match = text.match(/\{[\s\S]*\}/);
		if (!match) {
			return null;
		}
		try {
			return JSON.parse(match[0]);
		} catch (e2) {
			return null;
		}
	}

	function post(action, fields, chunkBlob, url) {
		var fd = new FormData();
		fd.append('action', action);
		fd.append('nonce', cfg.nonce);
		Object.keys(fields || {}).forEach(function (key) {
			if (fields[key] !== undefined && fields[key] !== null) {
				fd.append(key, fields[key]);
			}
		});
		if (chunkBlob) {
			fd.append('chunk', chunkBlob, 'chunk.bin');
		}

		var controller = null;
		var timedOut = false;
		var timer = null;
		// Only abort long export steps. Import must never client-abort — that creates
		// fake "Connection dropped" loops while PHP is still finishing a short batch.
		var isExportStep =
			action === 'sitewemi_export_step' || action === 'sitewemi_demo_export_step';
		if (typeof AbortController !== 'undefined' && isExportStep) {
			controller = new AbortController();
			timer = setTimeout(function () {
				timedOut = true;
				controller.abort();
			}, 40000);
		}

		return fetch(url || cfg.ajaxUrl, {
			method: 'POST',
			body: fd,
			credentials: 'same-origin',
			cache: 'no-store',
			signal: controller ? controller.signal : undefined,
		})
			.then(function (res) {
				if (timer) {
					clearTimeout(timer);
				}
				return res.text().then(function (text) {
					var json = extractJson(text);
					if (!json) {
						var trimmed = String(text || '').trim();
						if (trimmed === '0' || trimmed === '-1') {
							throw new Error(
								'Importer unloaded mid-restore (HTTP ' +
									(res.status || 0) +
									'). Retrying…'
							);
						}
						// WordPress printed its database error page instead of running the step.
						if (
							/database tables are unavailable|Error establishing a database connection|database may need to be repaired/i.test(
								trimmed
							)
						) {
							throw new Error(
								(i18n.dbUnavailable ||
									'Database unavailable during restore') +
									' (HTTP ' +
									(res.status || 0) +
									'). Retrying…'
							);
						}
						throw new Error(
							'Request failed (' + (res.status || 0) + ').'
						);
					}
					if (!json.success) {
						var msg =
							(json.data && json.data.message) ||
							json.data ||
							'Request failed (' + res.status + ').';
						throw new Error(typeof msg === 'string' ? msg : 'Request failed.');
					}
					var payload = json.data || {};
					if (payload.nonce) {
						cfg.nonce = payload.nonce;
					}
					return payload;
				});
			})
			.catch(function (err) {
				if (timer) {
					clearTimeout(timer);
				}
				if (timedOut || (err && err.name === 'AbortError')) {
					throw new Error('Request failed (timeout).');
				}
				throw err;
			});
	}

	function postUploadChunk(fields, blob) {
		var fd = new FormData();
		fd.append('action', 'sitewemi_upload_chunk');
		fd.append('nonce', cfg.nonce);
		Object.keys(fields || {}).forEach(function (key) {
			if (fields[key] !== undefined && fields[key] !== null) {
				fd.append(key, fields[key]);
			}
		});
		fd.append('upload-file', blob, 'chunk.bin');
		return fetch(cfg.ajaxUrl, {
			method: 'POST',
			body: fd,
			credentials: 'same-origin',
			cache: 'no-store',
		}).then(function (res) {
			return res.text().then(function (text) {
				var json = extractJson(text);
				if (res.status === 413) {
					var msg413 =
						(json && json.data && json.data.message) ||
						'The file is too large, retrying with smaller size.';
					var err413 = new Error(msg413);
					err413.status = 413;
					throw err413;
				}
				if (!json) {
					throw new Error('Request failed (' + (res.status || 0) + ').');
				}
				if (!json.success) {
					var msg =
						(json.data && json.data.message) ||
						json.data ||
						'Request failed (' + res.status + ').';
					throw new Error(typeof msg === 'string' ? msg : 'Request failed.');
				}
				return json.data || {};
			});
		});
	}

	function postImportStep(fields) {
		return post('sitewemi_import_step', fields);
	}

	function sleep(ms) {
		return new Promise(function (resolve) {
			setTimeout(resolve, ms);
		});
	}

	function isRetryableError(err) {
		var m = err && err.message ? String(err.message) : '';
		if (!m) {
			return true;
		}
		if (
			/This file is not a Siternet|not a \.zip|Permission denied|Multisite is not supported|database\.sql is missing|Invalid upload|Please upload|Backup not found|Import job not found|Could not write the migration job|cannot save migration files|no temporary upload folder|PHP extension blocked/i.test(
				m
			)
		) {
			return false;
		}
		return /Request failed \((\d+)\)|Importer unloaded|^0$|^-1$|logged out|Could not load WordPress|Importer is not available|Failed to fetch|NetworkError|network changed|timeout|Gateway|unavailable|Unexpected token|Unexpected end|Chunk was not received|smaller chunk|upload limit|post_max_size|interrupted|Previous step still running|Finalizing backup/i.test(
			m
		);
	}

	function withRetry(fn, attempts) {
		attempts = attempts || 6;
		var n = 0;
		function run() {
			return fn().catch(function (err) {
				n += 1;
				if (n >= attempts) {
					throw err;
				}
				if (!isRetryableError(err) && n >= 2) {
					throw err;
				}
				return sleep(Math.min(15000, 400 * Math.pow(2, Math.min(n, 6)))).then(run);
			});
		}
		return run();
	}

	function loopSteps(action, payload, card, onDone, attempts) {
		var onLeave = function (e) {
			e.preventDefault();
			e.returnValue = '';
		};
		window.addEventListener('beforeunload', onLeave);
		var consecutiveFails = 0;
		var isLongJob =
			action === 'sitewemi_export_step' ||
			action === 'sitewemi_import_step' ||
			action === 'sitewemi_demo_export_step' ||
			action === 'sitewemi_demo_import_step';
		// Large sites (multi‑GB) need thousands of short steps — almost never give up on network blips.
		var maxFails = isLongJob ? Math.max(500, attempts || 0) : attempts || 6;
		var lastMessage = '';
		var lastProgress = 0;
		var heartbeatTimer = null;
		var statusTimer = null;
		var finished = false;

		function stopHeartbeat() {
			if (heartbeatTimer) {
				clearInterval(heartbeatTimer);
				heartbeatTimer = null;
			}
			if (statusTimer) {
				clearInterval(statusTimer);
				statusTimer = null;
			}
		}

		function applyStatus(data) {
			if (!data || finished) {
				return false;
			}
			if (data.nonce) {
				cfg.nonce = data.nonce;
			}
			if (typeof data.progress === 'number' && data.progress >= lastProgress) {
				lastProgress = data.progress;
				setProgress(card, data.progress, data.message || '');
			} else if (data.message) {
				setProgress(card, undefined, data.message);
			}
			if (data.message && data.message !== lastMessage) {
				lastMessage = data.message;
				if (!/Previous step still running/i.test(String(data.message))) {
					showAlarm(data.message, data.type === 'error' ? 'error' : 'info');
				}
			}
			if (data.type === 'error' && data.message) {
				finished = true;
				stopHeartbeat();
				window.removeEventListener('beforeunload', onLeave);
				return { error: data.message };
			}
			if (data.done || data.type === 'done') {
				finished = true;
				stopHeartbeat();
				window.removeEventListener('beforeunload', onLeave);
				onDone(data);
				return true;
			}
			return false;
		}

		function startHeartbeat() {
			stopHeartbeat();
			if (!isLongJob || !payload || !payload.job_id) {
				return;
			}
			heartbeatTimer = setInterval(function () {
				post('sitewemi_heartbeat', {
					job_id: payload.job_id,
					job_secret: payload.job_secret,
				}).catch(function () {
					/* ignore — next export step also refreshes the session */
				});
			}, 45000);
			// Poll status every 3s so UI keeps updating if a step response drops.
			statusTimer = setInterval(function () {
				if (finished) {
					return;
				}
				post('sitewemi_status', {
					job_id: payload.job_id,
					job_secret: payload.job_secret,
				})
					.then(function (data) {
						var result = applyStatus(data);
						if (result && result.error) {
							finished = true;
							stopHeartbeat();
						}
					})
					.catch(function () {
						/* ignore — step loop retries */
					});
			}, 3000);
		}

		function nextDelay(data) {
			var ms = data && data.batch_ms ? Number(data.batch_ms) : 0;
			var waiting =
				data &&
				data.message &&
				/Previous step still running/i.test(String(data.message));
			if (waiting) {
				stepDelayMs = 400;
				return stepDelayMs;
			}
			var isImport =
				action === 'sitewemi_import_step' || action === 'sitewemi_demo_import_step';
			if (isImport) {
				// Slightly longer gap reduces overlap after gateway blips.
				stepDelayMs = ms >= 3500 ? 80 : 40;
				return stepDelayMs;
			}
			stepDelayMs = ms >= 6000 ? 60 : 20;
			return stepDelayMs;
		}

		startHeartbeat();

		function tick() {
			if (finished) {
				return Promise.resolve();
			}
			var send =
				action === 'sitewemi_import_step'
					? function () {
							return postImportStep(payload);
					  }
					: function () {
							return post(action, payload);
					  };
			return send()
				.then(function (data) {
					consecutiveFails = 0;
					var result = applyStatus(data);
					if (result && result.error) {
						throw new Error(result.error);
					}
					if (result) {
						return;
					}
					return sleep(nextDelay(data)).then(tick);
				})
				.catch(function (err) {
					if (finished) {
						return;
					}
					consecutiveFails += 1;
					var isImport =
						action === 'sitewemi_import_step' ||
						action === 'sitewemi_demo_import_step';
					stepDelayMs = Math.min(isImport ? 3500 : 2500, 200 * consecutiveFails);
					if (!isRetryableError(err) && consecutiveFails >= 3) {
						stopHeartbeat();
						throw err;
					}
					if (consecutiveFails >= maxFails) {
						stopHeartbeat();
						throw err;
					}
					var detail =
						err && err.message ? String(err.message) : '';
					var retryMsg =
						(i18n.retrying || 'Connection dropped, retrying…') +
						' (' +
						consecutiveFails +
						')';
					if (detail && !/Connection dropped/i.test(detail)) {
						retryMsg += ' — ' + detail;
					}
					// Prefer live status over a scary "connection dropped" if work continued server-side.
					return post('sitewemi_status', {
						job_id: payload.job_id,
						job_secret: payload.job_secret,
					})
						.then(function (status) {
							var result = applyStatus(status);
							if (result && result.error) {
								throw new Error(result.error);
							}
							if (result) {
								return;
							}
							if (status && status.progress && status.progress > lastProgress) {
								consecutiveFails = Math.max(0, consecutiveFails - 2);
								setProgress(
									card,
									status.progress,
									status.message || retryMsg
								);
							} else {
								setProgress(card, undefined, retryMsg);
								if (consecutiveFails >= 8) {
									showAlarm(retryMsg, 'warning');
								}
							}
							return sleep(
								Math.min(isImport ? 8000 : 6000, 300 * consecutiveFails)
							).then(tick);
						})
						.catch(function (statusErr) {
							if (finished) {
								return;
							}
							if (statusErr && statusErr.message && !isRetryableError(statusErr)) {
								throw statusErr;
							}
							setProgress(card, undefined, retryMsg);
							if (consecutiveFails >= 8) {
								showAlarm(retryMsg, 'warning');
							}
							return sleep(
								Math.min(isImport ? 8000 : 6000, 300 * consecutiveFails)
							).then(tick);
						});
				});
		}
		return tick().catch(function (err) {
			stopHeartbeat();
			window.removeEventListener('beforeunload', onLeave);
			throw err;
		});
	}

	function uuid() {
		if (window.crypto && crypto.randomUUID) {
			return crypto.randomUUID();
		}
		return 'sitewemi-' + Date.now() + '-' + Math.random().toString(16).slice(2);
	}

	var exportBtn = $('#esm-export-btn');
	var exportCard = $('#esm-export-card');
	var exportStatus = $('#esm-export-status');

	if (exportBtn) {
		exportBtn.addEventListener('click', function () {
			exportBtn.disabled = true;
			setStatus(exportStatus, i18n.exporting || 'Creating backup…');
			setProgress(exportCard, 1, i18n.exporting || 'Creating backup…');

			withRetry(function () {
				return post('sitewemi_export_start', {
					exclude_spam: $('#esm-exclude-spam') && $('#esm-exclude-spam').checked ? '1' : '',
					exclude_revisions:
						$('#esm-exclude-revisions') && $('#esm-exclude-revisions').checked ? '1' : '',
				});
			})
				.then(function (start) {
					return loopSteps(
						'sitewemi_export_step',
						{ job_id: start.job_id, job_secret: start.job_secret },
						exportCard,
						function (data) {
							setProgress(exportCard, 100, data.message || i18n.doneExport);
							setStatus(exportStatus, i18n.doneExport || 'Backup saved.', 'success');
							if (cfg.pages && cfg.pages.backups) {
								setTimeout(function () {
									window.location.href = cfg.pages.backups;
								}, 800);
							}
						},
						60
					);
				})
				.catch(function (err) {
					setStatus(exportStatus, err.message, 'error');
					showAlarm(err.message, 'error');
					exportBtn.disabled = false;
				});
		});
	}

	var drop = $('#esm-drop');
	var fileInput = $('#esm-file');
	var importCard = $('#esm-import-card');
	var importStatus = $('#esm-import-status');

	function validBackup(file) {
		if (!file || !file.name) {
			return false;
		}
		return /\.zip$/i.test(file.name);
	}

	function uploadFile(file, progressCard) {
		var size = chunkSize;
		var uploadId = uuid();
		var retries = 0;
		var card = progressCard || importCard;

		function uploadFrom(offset) {
			if (offset >= file.size) {
				return Promise.resolve({ upload_id: uploadId, done: true });
			}

			var currentSize = Math.min(size, file.size - offset);
			var currentIndex = Math.floor(offset / Math.max(1, size));
			var total = Math.max(1, Math.ceil(file.size / Math.max(1, size)));
			var blob = file.slice(offset, offset + currentSize, 'application/octet-binary');
			var fields = {
				upload_id: uploadId,
				chunk_index: currentIndex,
				total_chunks: total,
				file_name: file.name,
			};

			return postUploadChunk(fields, blob)
				.then(function (data) {
					retries = 0;
					var uploadedBytes = Math.min(file.size, offset + currentSize);
					var pct = Math.round((uploadedBytes / file.size) * 30);
					setProgress(
						card,
						pct,
						(i18n.uploading || 'Uploading backup…') +
							' (' +
							uploadedBytes +
							' / ' +
							file.size +
							' bytes)'
					);
					return uploadFrom(offset + currentSize).then(function (result) {
						return result || data;
					});
				})
				.catch(function (err) {
					var status = err && err.status ? Number(err.status) : 0;
					var msg = err && err.message ? String(err.message) : '';

					if ((status === 413 || /smaller size|upload limit|post_max_size/i.test(msg)) && size > 64 * 1024) {
						size = Math.max(64 * 1024, Math.floor(size / 2));
						return uploadFrom(offset);
					}

					if (/Chunk was not received/i.test(msg) && retries < 30) {
						retries += 1;
						return sleep(retries * 1000).then(function () {
							return uploadFrom(offset);
						});
					}

					throw err;
				});
		}

		return uploadFrom(0);
	}

	function runImport(file) {
		if (!validBackup(file)) {
			showAlarmThenError(importStatus, i18n.invalidFile || 'Invalid file.');
			return;
		}

		showConfirm({
			title: i18n.confirmImportTitle || 'Import backup',
			message: i18n.confirmImport,
			confirmText: i18n.confirm || 'Continue',
			variant: 'warning',
		}).then(function (ok) {
			if (!ok) {
				return;
			}

			quietAdmin();

			if (drop) {
				drop.classList.add('is-busy');
			}
			clearStatusPanel(importStatus);
			showAlarm(i18n.uploading || 'Uploading backup…', 'info');
			setProgress(importCard, 1, i18n.uploading || 'Uploading backup…');

			uploadFile(file)
				.then(function (up) {
					setProgress(importCard, 32, i18n.importing || 'Restoring site…');
					return withRetry(function () {
						return post('sitewemi_import_start', {
							upload_id: up.upload_id,
							file_name: file.name,
						});
					});
				})
				.then(function (start) {
					showAlarm(i18n.importing || 'Restoring site…', 'info');
					return loopSteps(
						'sitewemi_import_step',
						{ job_id: start.job_id, job_secret: start.job_secret },
						importCard,
						function (data) {
							finishImportFlow(
								importCard,
								importStatus,
								data,
								i18n.migrationFinished || 'Migration finished!',
								i18n.doneImportTitle || 'Migration finished!',
								i18n.doneImportNote ||
									'Your site was restored successfully. Log in with a username and password from the exported site, then open Permalinks and click Save Changes twice.'
							);
						},
						200
					);
				})
				.catch(function (err) {
					showAlarmThenError(importStatus, err.message);
					if (drop) {
						drop.classList.remove('is-busy');
					}
				});
		});
	}

	if (drop && fileInput) {
		drop.addEventListener('click', function () {
			fileInput.click();
		});
		drop.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' || e.key === ' ') {
				e.preventDefault();
				fileInput.click();
			}
		});
		fileInput.addEventListener('change', function () {
			if (fileInput.files && fileInput.files[0]) {
				runImport(fileInput.files[0]);
			}
		});
		['dragenter', 'dragover'].forEach(function (evt) {
			drop.addEventListener(evt, function (e) {
				e.preventDefault();
				drop.classList.add('is-dragover');
			});
		});
		['dragleave', 'drop'].forEach(function (evt) {
			drop.addEventListener(evt, function (e) {
				e.preventDefault();
				drop.classList.remove('is-dragover');
			});
		});
		drop.addEventListener('drop', function (e) {
			var files = e.dataTransfer && e.dataTransfer.files;
			if (files && files[0]) {
				runImport(files[0]);
			}
		});
	}

	document.querySelectorAll('.esm-restore').forEach(function (btn) {
		btn.addEventListener('click', function () {
			showConfirm({
				title: i18n.confirmRestoreTitle || 'Restore backup',
				message: i18n.confirmRestore,
				confirmText: i18n.restore || 'Restore',
				variant: 'warning',
			}).then(function (ok) {
				if (!ok) {
					return;
				}

				quietAdmin();
				var file = btn.getAttribute('data-file');
				var restoreCard = $('#esm-restore-card');
				var restoreStatus = $('#esm-restore-status');
				document.querySelectorAll('.esm-restore, .esm-delete').forEach(function (b) {
					b.disabled = true;
				});
				clearStatusPanel(restoreStatus);
				showAlarm(i18n.restoring || 'Restoring backup…', 'info');
				setProgress(restoreCard, 1, i18n.restoring || 'Restoring backup…');
				withRetry(function () {
					return post('sitewemi_restore_backup', { file: file });
				})
					.then(function (start) {
						return loopSteps(
							'sitewemi_import_step',
							{ job_id: start.job_id, job_secret: start.job_secret },
							restoreCard,
							function (data) {
								finishImportFlow(
									restoreCard,
									restoreStatus,
									data,
									i18n.migrationFinished || 'Migration finished!',
									i18n.doneRestoreTitle || 'Restore finished!',
									i18n.doneRestoreNote ||
										'Your site was restored successfully. Log in with a username and password from the exported site, then open Permalinks and click Save Changes twice.'
								);
							},
							200
						);
					})
					.catch(function (err) {
						showAlarmThenError(restoreStatus, err.message);
						document.querySelectorAll('.esm-restore, .esm-delete').forEach(function (b) {
							b.disabled = false;
						});
					});
			});
		});
	});

	document.querySelectorAll('.esm-delete').forEach(function (btn) {
		btn.addEventListener('click', function () {
			showConfirm({
				title: i18n.confirmDeleteTitle || 'Delete backup',
				message: i18n.confirmDelete,
				confirmText: i18n.delete || 'Delete',
				variant: 'danger',
			}).then(function (ok) {
				if (!ok) {
					return;
				}

				var file = btn.getAttribute('data-file');
				withRetry(function () {
					return post('sitewemi_delete_backup', { file: file });
				})
					.then(function () {
						var row = btn.closest('tr');
						if (row) {
							row.remove();
						}
					})
					.catch(function (err) {
						showAlertModal(err.message);
					});
			});
		});
	});

	/* ——— Demos tab ——— */
	function selectedDemoPackages() {
		var packs = [];
		document.querySelectorAll('#esm-demo-packages .esm-demo-pack__input:checked').forEach(function (el) {
			packs.push(el.value);
		});
		return packs;
	}

	var fullPack = document.getElementById('esm-demo-full');
	if (fullPack) {
		fullPack.addEventListener('change', function () {
			if (!fullPack.checked) {
				return;
			}
			document.querySelectorAll('#esm-demo-packages .esm-demo-pack__input').forEach(function (el) {
				if (el.value !== 'full') {
					el.checked = false;
				}
			});
		});
		document.querySelectorAll('#esm-demo-packages .esm-demo-pack__input').forEach(function (el) {
			if (el.value === 'full') {
				return;
			}
			el.addEventListener('change', function () {
				if (el.checked && fullPack.checked) {
					fullPack.checked = false;
				}
			});
		});
	}

	var demoExportBtn = $('#esm-demo-export-btn');
	var demosCard = $('#esm-demos-card');
	var demoExportStatus = $('#esm-demo-export-status');

	if (demoExportBtn) {
		demoExportBtn.addEventListener('click', function () {
			var packs = selectedDemoPackages();
			if (!packs.length) {
				showAlarm(i18n.selectDemoPack || 'Select at least one demo package.', 'warning');
				return;
			}
			demoExportBtn.disabled = true;
			setStatus(demoExportStatus, i18n.demoExporting || 'Creating demo pack…');
			setProgress(demosCard, 1, i18n.demoExporting || 'Creating demo pack…');

			withRetry(function () {
				return post('sitewemi_demo_export_start', { packages: packs.join(',') });
			})
				.then(function (start) {
					return loopSteps(
						'sitewemi_demo_export_step',
						{ job_id: start.job_id, job_secret: start.job_secret },
						demosCard,
						function () {
							setProgress(demosCard, 100, i18n.doneDemoExport);
							setStatus(demoExportStatus, i18n.doneDemoExport || 'Demo pack saved.', 'success');
							setTimeout(function () {
								window.location.reload();
							}, 700);
						},
						60
					);
				})
				.catch(function (err) {
					setStatus(demoExportStatus, err.message, 'error');
					showAlarm(err.message, 'error');
					demoExportBtn.disabled = false;
				});
		});
	}

	var demoDrop = $('#esm-demo-drop');
	var demoFileInput = $('#esm-demo-file');
	var demoImportStatus = $('#esm-demo-import-status');

	function runDemoImport(file) {
		if (!validBackup(file)) {
			showAlarmThenError(demoImportStatus, i18n.invalidDemoFile || 'Invalid demo file.');
			return;
		}

		showConfirm({
			title: i18n.confirmDemoImportTitle || 'Import demo',
			message: i18n.confirmDemoImport,
			confirmText: i18n.confirm || 'Continue',
			variant: 'warning',
		}).then(function (ok) {
			if (!ok) {
				return;
			}

			if (demoDrop) {
				demoDrop.classList.add('is-busy');
			}
			clearStatusPanel(demoImportStatus);
			showAlarm(i18n.uploading || 'Uploading…', 'info');
			setProgress(demosCard, 1, i18n.uploading || 'Uploading…');

			followDemoImport(
				uploadFile(file, demosCard).then(function (up) {
					setProgress(demosCard, 32, i18n.demoImporting || 'Importing demo…');
					return withRetry(function () {
						return post('sitewemi_demo_import_start', {
							upload_id: up.upload_id,
							file_name: file.name,
						});
					});
				}),
				demoImportStatus,
				function () {
					if (demoDrop) {
						demoDrop.classList.remove('is-busy');
					}
				}
			);
		});
	}

	// Run a started demo import job to the end and show the result in statusEl.
	function followDemoImport(startPromise, statusEl, onSettled) {
		return startPromise
			.then(function (start) {
				showAlarm(i18n.demoImporting || 'Importing demo…', 'info');
				return loopSteps(
					'sitewemi_demo_import_step',
					{ job_id: start.job_id, job_secret: start.job_secret },
					demosCard,
					function () {
						onSettled();
						setProgress(demosCard, 100, i18n.doneDemoImport);
						showAlarmThenCompletion(statusEl, i18n.doneDemoImport || 'Demo import complete.', {
							title: i18n.doneDemoImportTitle || 'Demo imported!',
							note: i18n.doneDemoImportNote || '',
							tip: ' ',
						});
					},
					120
				);
			})
			.catch(function (err) {
				onSettled();
				showAlarmThenError(statusEl, err.message);
			});
	}

	// Ready-made demos shipped by the active theme: import straight from the theme folder.
	var themeDemoStatus = $('#esm-theme-demo-status');
	document.querySelectorAll('.esm-theme-demo-import').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var demo = btn.getAttribute('data-demo');
			var title = btn.getAttribute('data-title') || '';
			showConfirm({
				title: (i18n.confirmDemoImportTitle || 'Import demo') + (title ? ': ' + title : ''),
				message: i18n.confirmDemoImport,
				confirmText: i18n.confirm || 'Continue',
				variant: 'warning',
			}).then(function (ok) {
				if (!ok) {
					return;
				}
				var buttons = document.querySelectorAll('.esm-theme-demo-import');
				buttons.forEach(function (b) {
					b.disabled = true;
				});
				clearStatusPanel(themeDemoStatus);
				setProgress(demosCard, 5, i18n.demoImporting || 'Importing demo…');
				followDemoImport(
					withRetry(function () {
						return post('sitewemi_theme_demo_import_start', { demo: demo });
					}),
					themeDemoStatus,
					function () {
						buttons.forEach(function (b) {
							b.disabled = false;
						});
					}
				);
			});
		});
	});

	if (demoDrop && demoFileInput) {
		demoDrop.addEventListener('click', function () {
			demoFileInput.click();
		});
		demoDrop.addEventListener('keydown', function (e) {
			if (e.key === 'Enter' || e.key === ' ') {
				e.preventDefault();
				demoFileInput.click();
			}
		});
		demoFileInput.addEventListener('change', function () {
			if (demoFileInput.files && demoFileInput.files[0]) {
				runDemoImport(demoFileInput.files[0]);
			}
		});
		['dragenter', 'dragover'].forEach(function (evt) {
			demoDrop.addEventListener(evt, function (e) {
				e.preventDefault();
				demoDrop.classList.add('is-dragover');
			});
		});
		['dragleave', 'drop'].forEach(function (evt) {
			demoDrop.addEventListener(evt, function (e) {
				e.preventDefault();
				demoDrop.classList.remove('is-dragover');
			});
		});
		demoDrop.addEventListener('drop', function (e) {
			var files = e.dataTransfer && e.dataTransfer.files;
			if (files && files[0]) {
				runDemoImport(files[0]);
			}
		});
	}

	document.querySelectorAll('.esm-demo-delete').forEach(function (btn) {
		btn.addEventListener('click', function () {
			var file = btn.getAttribute('data-file');
			showConfirm({
				title: i18n.confirmDemoDeleteTitle || 'Delete demo',
				message: i18n.confirmDemoDelete,
				confirmText: i18n.delete || 'Delete',
				variant: 'danger',
			}).then(function (ok) {
				if (!ok) {
					return;
				}
				withRetry(function () {
					return post('sitewemi_demo_delete', { file: file });
				})
					.then(function () {
						var row = btn.closest('tr');
						if (row) {
							row.remove();
						}
					})
					.catch(function (err) {
						showAlertModal(err.message);
					});
			});
		});
	});

	var reviewDismiss = document.getElementById('esm-review-dismiss');
	if (reviewDismiss) {
		reviewDismiss.addEventListener('click', function () {
			var banner = document.getElementById('esm-review-banner');
			post('sitewemi_dismiss_review', {})
				.then(function () {
					if (banner) {
						banner.remove();
					}
					showAlarm(i18n.reviewDismissed || 'Thanks! Review reminder hidden.', 'success');
				})
				.catch(function () {
					if (banner) {
						banner.remove();
					}
				});
		});
	}
})();
