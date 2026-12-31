(function () {
	'use strict';

	function escapeText(value) {
		var div = document.createElement('div');
		div.textContent = String(value == null ? '' : value);
		return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
	}

	function safeHttpUrl(url) {
		var s = String(url || '').trim();
		return /^https?:\/\//i.test(s) ? s : '';
	}

	function isValidGtin(raw) {
		var gtin = String(raw || '').replace(/[\s\-]+/g, '');
		if (!/^(?:\d{8}|\d{12}|\d{13}|\d{14})$/.test(gtin)) return false;
		if (/^0+$/.test(gtin)) return false;
		var payload = gtin.slice(0, -1);
		var check = Number(gtin.slice(-1));
		var sum = 0;
		var pos = 0;
		for (var i = payload.length - 1; i >= 0; i--) {
			sum += Number(payload[i]) * (pos % 2 === 0 ? 3 : 1);
			pos++;
		}
		var expected = (10 - (sum % 10)) % 10;
		return check === expected;
	}

	function updateGtinBadge(input) {
		var cell = input.closest('.feedvane-gtin-cell');
		if (!cell) return;
		var badge = cell.querySelector('.feedvane-gs1-badge');
		if (!badge) return;
		var val = String(input.value || '').trim();
		badge.classList.remove('feedvane-gs1-valid', 'feedvane-gs1-invalid', 'feedvane-gs1-empty');
		if (!val) {
			badge.classList.add('feedvane-gs1-empty');
			badge.textContent = '—';
		} else if (isValidGtin(val)) {
			badge.classList.add('feedvane-gs1-valid');
			badge.textContent = (window.feedvaneAdmin && window.feedvaneAdmin.strings.validGtin) || 'Valid';
		} else {
			badge.classList.add('feedvane-gs1-invalid');
			badge.textContent = (window.feedvaneAdmin && window.feedvaneAdmin.strings.invalidGtin) || 'Invalid';
		}
	}

	document.addEventListener('input', function (ev) {
		if (ev.target && ev.target.classList && ev.target.classList.contains('feedvane-gtin-input')) {
			updateGtinBadge(ev.target);
		}
	});

	// Shared AJAX 5,595 Google Product Taxonomy autocomplete dropdown
	var activeDropdown = null;
	var taxTimer = null;

	function closeTaxDropdown() {
		if (activeDropdown && activeDropdown.parentNode) {
			activeDropdown.parentNode.removeChild(activeDropdown);
		}
		activeDropdown = null;
	}

	function showTaxDropdown(input, items) {
		closeTaxDropdown();
		var rect = input.getBoundingClientRect();
		var list = document.createElement('ul');
		list.className = 'feedvane-tax-dropdown';
		list.style.left = Math.max(8, rect.left + window.scrollX) + 'px';
		list.style.top = (rect.bottom + window.scrollY + 2) + 'px';
		list.style.width = Math.max(280, rect.width) + 'px';

		if (!items || items.length === 0) {
			var empty = document.createElement('li');
			empty.className = 'feedvane-tax-empty';
			empty.textContent = (window.feedvaneAdmin && window.feedvaneAdmin.strings.noTaxMatches) || 'No matches found.';
			list.appendChild(empty);
		} else {
			items.forEach(function (item) {
				var li = document.createElement('li');
				li.textContent = item.label || item.path || '';
				li.setAttribute('data-value', item.label || item.path || '');
				li.addEventListener('mousedown', function (e) {
					e.preventDefault();
					input.value = item.label || item.path || '';
					input.dispatchEvent(new Event('change', { bubbles: true }));
					closeTaxDropdown();
				});
				list.appendChild(li);
			});
		}
		document.body.appendChild(list);
		activeDropdown = list;
	}

	document.addEventListener('input', function (ev) {
		var input = ev.target;
		if (!input || !input.getAttribute || input.getAttribute('data-feedvane-taxonomy-picker') !== '1' || !window.feedvaneAdmin) {
			return;
		}
		var q = String(input.value || '').trim();
		if (taxTimer) clearTimeout(taxTimer);
		if (q.length < 2) {
			closeTaxDropdown();
			return;
		}
		taxTimer = setTimeout(function () {
			var url = window.feedvaneAdmin.ajaxUrl + '?action=feedvane_search_taxonomy&nonce=' +
				encodeURIComponent(window.feedvaneAdmin.nonce) + '&q=' + encodeURIComponent(q) + '&limit=25';
			fetch(url, { credentials: 'same-origin' })
				.then(function (res) { return res.json(); })
				.then(function (json) {
					if (document.activeElement !== input) return;
					if (json && json.success && json.data && Array.isArray(json.data.items)) {
						showTaxDropdown(input, json.data.items);
					}
				})
				.catch(function () {
					closeTaxDropdown();
				});
		}, 180);
	});

	document.addEventListener('click', function (ev) {
		if (activeDropdown && !activeDropdown.contains(ev.target) && (!ev.target.getAttribute || ev.target.getAttribute('data-feedvane-taxonomy-picker') !== '1')) {
			closeTaxDropdown();
		}

		var copyBtn = ev.target.closest('[data-copy-target]');
		if (copyBtn) {
			var target = document.getElementById(copyBtn.getAttribute('data-copy-target'));
			if (target && navigator.clipboard) {
				navigator.clipboard.writeText(target.textContent.trim()).then(function () {
					var orig = copyBtn.textContent;
					copyBtn.textContent = (window.feedvaneAdmin && window.feedvaneAdmin.strings.copied) || 'Copied';
					setTimeout(function () {
						copyBtn.textContent = orig;
					}, 1400);
				});
			}
			return;
		}

		var filterBtn = ev.target.closest('[data-issue-filter]');
		if (filterBtn) {
			var mode = filterBtn.getAttribute('data-issue-filter');
			var rows = document.querySelectorAll('#feedvane-preflight-table tbody tr');
			rows.forEach(function (row) {
				row.style.display = (mode === 'all' || row.getAttribute('data-severity') === mode) ? '' : 'none';
			});
			document.querySelectorAll('[data-issue-filter]').forEach(function (btn) {
				var active = btn === filterBtn;
				btn.classList.toggle('button-primary', active);
				btn.classList.toggle('feedvane-btn-primary', active);
			});
			return;
		}

		var toggleBtn = ev.target.closest('[data-toggle-password]');
		if (toggleBtn) {
			var fieldId = toggleBtn.getAttribute('data-toggle-password');
			var field = fieldId ? document.getElementById(fieldId) : null;
			if (field) {
				var reveal = field.getAttribute('type') === 'password';
				var strings = (window.feedvaneAdmin && window.feedvaneAdmin.strings) || {};
				field.setAttribute('type', reveal ? 'text' : 'password');
				toggleBtn.setAttribute('aria-pressed', reveal ? 'true' : 'false');
				toggleBtn.textContent = reveal ? (strings.hideToken || 'Hide') : (strings.showToken || 'Show');
				toggleBtn.setAttribute('aria-label', reveal ? (strings.hideTokenAria || 'Hide store-scoped token') : (strings.showTokenAria || 'Show store-scoped token'));
			}
			return;
		}

		var purgeBtn = ev.target.closest('[data-feedvane-purge-cache]');
		if (purgeBtn && window.feedvaneAdmin) {
			var shouldRecheck = purgeBtn.getAttribute('data-feedvane-recheck') === '1';
			var strings = window.feedvaneAdmin.strings || {};
			var statusTarget = shouldRecheck
				? document.getElementById('feedvane-live-status')
				: (document.getElementById('feedvane-cache-status') || document.getElementById('feedvane-live-status'));
			var resultsEl = document.getElementById('feedvane-cloud-results');
			if (shouldRecheck) {
				setLiveCheckButtonsDisabled(true);
				if (statusTarget) statusTarget.textContent = strings.purgingCache || 'Step 1/2: Purging store page cache...';
			} else {
				purgeBtn.disabled = true;
			}
			var pb = new URLSearchParams();
			pb.set('action', 'feedvane_purge_cache');
			pb.set('nonce', window.feedvaneAdmin.nonce);
			fetch(window.feedvaneAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: pb.toString()
			})
				.then(function (r) {
					return r.json().then(function (json) {
						return { ok: r.ok, json: json };
					}).catch(function () {
						return { ok: false, json: null };
					});
				})
				.then(function (res) {
					var json = res.json;
					var purgeMsg = json && json.data && json.data.message ? String(json.data.message) : '';
					if (!res.ok || !json || !json.success) {
						if (shouldRecheck) {
							setLiveCheckButtonsDisabled(false);
							if (statusTarget) {
								statusTarget.textContent = purgeMsg || strings.purgeFailed || 'Cache purge failed. Live re-check was not started.';
							}
						} else {
							purgeBtn.disabled = false;
							if (statusTarget) statusTarget.textContent = purgeMsg || strings.failed || 'Request failed.';
						}
						return;
					}
					if (shouldRecheck) {
						if (statusTarget) {
							statusTarget.textContent = purgeMsg
								? 'Step 2/2: ' + purgeMsg + ' Starting live 20-SKU re-check...'
								: (strings.purgeStartingCheck || 'Step 2/2: Cache purge finished. Starting live 20-SKU re-check...');
						}
						runLiveCheck(statusTarget, resultsEl, {
							stepPrefix: 'Step 2/2: ',
							completedText: strings.recheckCompleted || 'Cache purged and live re-check completed.',
							failedPrefix: strings.recheckAfterPurgeFailed || 'Cache purged, but live re-check failed:',
							onDone: function () {
								setLiveCheckButtonsDisabled(false);
							}
						});
					} else {
						purgeBtn.disabled = false;
						if (statusTarget) {
							statusTarget.textContent = purgeMsg || 'Cache purge completed.';
						}
					}
				})
				.catch(function () {
					if (shouldRecheck) {
						setLiveCheckButtonsDisabled(false);
						if (statusTarget) statusTarget.textContent = strings.purgeFailed || 'Cache purge failed. Live re-check was not started.';
					} else {
						purgeBtn.disabled = false;
						if (statusTarget) statusTarget.textContent = strings.failed || 'Request failed.';
					}
				});
		}
	});

	// Bulk Fixer: Fill Blank Rows on Page
	var fillBtn = document.getElementById('fm-fill-blanks-btn');
	if (fillBtn) {
		fillBtn.addEventListener('click', function () {
			var brandVal = (document.getElementById('fm-fill-brand') || {}).value || '';
			var gcatVal = (document.getElementById('fm-fill-gcat') || {}).value || '';
			var genderVal = (document.getElementById('fm-fill-gender') || {}).value || '';
			var ageVal = (document.getElementById('fm-fill-age') || {}).value || '';

			document.querySelectorAll('#feedvane-bulk-table tbody tr').forEach(function (tr) {
				if (brandVal.trim()) {
					var b = tr.querySelector('.feedvane-bulk-brand');
					if (b && !String(b.value || '').trim()) b.value = brandVal.trim();
				}
				if (gcatVal.trim()) {
					var g = tr.querySelector('.feedvane-bulk-gcat');
					if (g && !String(g.value || '').trim()) g.value = gcatVal.trim();
				}
				if (genderVal) {
					var gen = tr.querySelector('.feedvane-bulk-gender');
					if (gen && !gen.value) gen.value = genderVal;
				}
				if (ageVal) {
					var age = tr.querySelector('.feedvane-bulk-age');
					if (age && !age.value) age.value = ageVal;
				}
			});
		});
	}

	// Tab 1: 3-Product Rules Preview AJAX
	var previewBtn = document.getElementById('feedvane-preview-rules-btn');
	var previewBox = document.getElementById('feedvane-rules-preview-box');
	if (previewBtn && previewBox && window.feedvaneAdmin) {
		previewBtn.addEventListener('click', function () {
			var form = document.getElementById('feedvane-profile-form');
			if (!form) return;
			var fd = new FormData(form);
			var body = new URLSearchParams();
			body.set('action', 'feedvane_preview_rules');
			body.set('nonce', window.feedvaneAdmin.nonce);
			fd.forEach(function (v, k) {
				if (k === 'action' || k === 'feedvane_nonce') return;
				if (k === 'rule_exclude_oos') body.set('exclude_out_of_stock', String(v));
				else if (k === 'rule_exclude_missing_image') body.set('exclude_missing_image', String(v));
				else body.set(k, String(v));
			});
			previewBtn.disabled = true;
			fetch(window.feedvaneAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			})
				.then(function (r) { return r.json(); })
				.then(function (json) {
					previewBtn.disabled = false;
					previewBox.hidden = false;
					if (!json || !json.success || !json.data || !Array.isArray(json.data.items) || json.data.items.length === 0) {
						previewBox.innerHTML = '<p>' + escapeText((window.feedvaneAdmin && window.feedvaneAdmin.strings.previewEmpty) || 'No products found.') + '</p>';
						return;
					}
					var html = '<table class="widefat striped feedvane-table"><thead><tr>' +
						'<th>SKU / ID</th><th>Before Title</th><th>After Title</th><th class="feedvane-col-price">Price</th><th>Auto Labels</th><th>Status</th></tr></thead><tbody>';
					json.data.items.forEach(function (row) {
						var labels = row.customLabels || {};
						var labelStr = Object.keys(labels).map(function (k) { return k + '=' + labels[k]; }).join(', ');
						var status = row.excluded
							? '<span class="feedvane-badge feedvane-badge-critical">' + escapeText(row.excludeReason || 'Excluded') + '</span>'
							: '<span class="feedvane-badge feedvane-trust-badge-pass">INCLUDED</span>';
						html += '<tr><td><code>' + escapeText(row.id) + '</code></td>' +
							'<td>' + escapeText(row.titleBefore) + '</td>' +
							'<td><strong>' + escapeText(row.titleAfter) + '</strong></td>' +
							'<td class="feedvane-col-price">' + escapeText(row.price) + '</td>' +
							'<td>' + (labelStr ? '<code>' + escapeText(labelStr) + '</code>' : '—') + '</td>' +
							'<td>' + status + '</td></tr>';
					});
					html += '</tbody></table>';
					previewBox.innerHTML = html;
				})
				.catch(function () {
					previewBtn.disabled = false;
					previewBox.hidden = false;
					previewBox.textContent = window.feedvaneAdmin.strings.failed;
				});
		});
	}

	// Tab 4: 1-click Enable Variation JSON-LD Fixer
	var quickFixBtn = document.getElementById('feedvane-quick-enable-fixer');
	if (quickFixBtn && window.feedvaneAdmin) {
		quickFixBtn.addEventListener('click', function () {
			var statusEl = document.getElementById('feedvane-live-status');
			quickFixBtn.disabled = true;
			var body = new URLSearchParams();
			body.set('action', 'feedvane_quick_enable_fixer');
			body.set('nonce', window.feedvaneAdmin.nonce);
			body.set('mode', quickFixBtn.getAttribute('data-mode') || 'both');
			fetch(window.feedvaneAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			})
				.then(function (r) { return r.json(); })
				.then(function (json) {
					quickFixBtn.disabled = false;
					if (statusEl) {
						statusEl.textContent = (json && json.data && json.data.message) || 'Updated.';
					}
				})
				.catch(function () {
					quickFixBtn.disabled = false;
					if (statusEl) statusEl.textContent = window.feedvaneAdmin.strings.failed;
				});
		});
	}

	function renderDiffMarkup(f) {
		var code = String(f.code || '');
		var msg = String(f.message || '');
		var m;
		if (code === 'PRICE_MISMATCH') {
			m = msg.match(/^Feed:\s*(.+?)\s+vs\s+Live\s*\((.+?)\):\s*(.+?)\.?$/);
			if (m) {
				return '<div class="feedvane-diff-pair">' +
					'<span class="feedvane-diff-cell"><strong>Feed XML</strong> ' + escapeText(m[1]) + '</span>' +
					'<span class="feedvane-diff-cell feedvane-diff-live"><strong>' + escapeText(m[2]) + '</strong> ' + escapeText(m[3]) + '</span>' +
					'</div>';
			}
		}
		if (code === 'AVAILABILITY_MISMATCH') {
			m = msg.match(/^Feed says "(.+?)" but live page \((.+?)\) says "(.+?)"\.?$/);
			if (m) {
				return '<div class="feedvane-diff-pair">' +
					'<span class="feedvane-diff-cell"><strong>Feed XML</strong> ' + escapeText(m[1]) + '</span>' +
					'<span class="feedvane-diff-cell feedvane-diff-live"><strong>' + escapeText(m[2]) + '</strong> ' + escapeText(m[3]) + '</span>' +
					'</div>';
			}
		}
		return '<div class="feedvane-finding-msg">' + escapeText(msg) + '</div>';
	}

	function renderStoreTrustHtml(trust) {
		if (!trust || !Array.isArray(trust.checks) || trust.checks.length === 0) {
			return '';
		}
		var gradeRaw = String(trust.grade || 'unverifiable');
		var grade = ['strong', 'needs-attention', 'high-risk', 'unverifiable'].indexOf(gradeRaw) !== -1 ? gradeRaw : 'unverifiable';
		var labels = { strong: 'Strong', 'needs-attention': 'Needs Attention', 'high-risk': 'High Risk', unverifiable: 'Unverifiable' };
		var html = '<div class="feedvane-card feedvane-trust-card" id="feedvane-store-trust">' +
			'<div class="feedvane-trust-head"><div><h3>Store Trust &amp; GMC Misrepresentation Policy Check</h3>' +
			'<p class="description">Passed ' + escapeText(trust.passed || 0) + ' of ' + escapeText(trust.total || trust.checks.length) +
			' policy checks for ' + escapeText(trust.origin || '') + '.</p></div>' +
			'<div class="feedvane-trust-score-box"><span class="feedvane-trust-score">' + escapeText(trust.score || 0) + '/100</span>' +
			'<span class="feedvane-badge feedvane-trust-grade-' + grade + '">' + escapeText(labels[grade]) + '</span></div></div>' +
			'<div class="feedvane-trust-grid">';
		trust.checks.forEach(function (chk) {
			var sRaw = String(chk.status || 'unverifiable');
			var st = ['pass', 'warn', 'fail', 'unverifiable'].indexOf(sRaw) !== -1 ? sRaw : 'unverifiable';
			var url = safeHttpUrl(chk.url);
			html += '<div class="feedvane-trust-item feedvane-trust-status-' + st + '">' +
				'<div class="feedvane-trust-item-head"><strong>' + escapeText(chk.label || '') + '</strong>' +
				'<span class="feedvane-badge feedvane-trust-badge-' + st + '">' + escapeText(st.toUpperCase()) + '</span></div>' +
				'<p class="feedvane-trust-msg">' + escapeText(chk.message || '') + '</p>' +
				(chk.hint ? '<small class="feedvane-hint">' + escapeText(chk.hint) + '</small>' : '') +
				(url ? '<div class="feedvane-trust-url"><a href="' + escapeText(url) + '" target="_blank" rel="noopener noreferrer">' + escapeText(url) + '</a></div>' : '') +
				'</div>';
		});
		html += '</div></div>';
		return html;
	}

	function renderCloudResults(container, data) {
		if (!container || !data) {
			return;
		}
		var s = data.summary || {};
		var pc = data.partialCoverage || {};
		var score = s.score != null ? escapeText(s.score) + '/100' : '—';
		var checked = s.checked != null ? s.checked : (pc.checked || 0);

		var html = renderStoreTrustHtml(data.storeTrust);
		html += '<div class="feedvane-card"><h3>Latest Live URL Check Results (SKU Feed vs Live)</h3>';
		html += '<div class="feedvane-metrics">' +
			'<div class="feedvane-metric feedvane-metric-score"><span class="feedvane-metric-label">Live Readiness Score</span><strong>' + score + '</strong></div>' +
			'<div class="feedvane-metric"><span class="feedvane-metric-label">SKUs Checked</span><strong>' + escapeText(checked) + '</strong></div>' +
			'<div class="feedvane-metric feedvane-metric-critical"><span class="feedvane-metric-label">Critical</span><strong>' + escapeText(s.critical || 0) + '</strong></div>' +
			'<div class="feedvane-metric feedvane-metric-warning"><span class="feedvane-metric-label">Warnings</span><strong>' + escapeText(s.warning || 0) + '</strong></div>' +
			'<div class="feedvane-metric feedvane-metric-info"><span class="feedvane-metric-label">Unverifiable</span><strong>' + escapeText(s.unverifiable || 0) + '</strong></div>' +
			'</div>';

		if (pc.capped) {
			html += '<div class="feedvane-inline-banner feedvane-warn-banner">' +
				'Partial Coverage: checked ' + escapeText(pc.checked) +
				' of ' + escapeText(pc.total) + ' SKUs (deterministic priority sample). Unchecked SKUs are not claimed clean.' +
				'</div>';
		}
		if (data.findingsTruncated) {
			html += '<div class="feedvane-inline-banner feedvane-warn-banner">' +
				'Stored findings table capped at 500 rows (showing first 100 below). Summary counts above reflect every checked SKU.' +
				'</div>';
		}

		var findings = Array.isArray(data.findings) ? data.findings : [];
		if (findings.length === 0) {
			html += '<p>Zero issues detected across checked items.</p>';
		} else {
			html += '<table class="widefat striped feedvane-table" id="feedvane-cloud-table"><thead><tr>' +
				'<th>Severity</th><th>SKU / Product</th><th>Code</th><th>Feed vs Live &amp; Fix Hint</th><th>URL</th></tr></thead><tbody>';
			findings.slice(0, 100).forEach(function (f) {
				var rawSev = String(f.severity || 'warning').toLowerCase();
				var sev = (rawSev === 'critical' || rawSev === 'warning' || rawSev === 'unverifiable') ? rawSev : 'warning';
				var url = safeHttpUrl(f.link);
				var skuCell = escapeText(f.itemId || '') + (f.title ? '<br /><small>' + escapeText(f.title) + '</small>' : '');
				var hintHtml = f.hint ? '<small class="feedvane-hint">' + escapeText(f.hint) + '</small>' : '';
				var urlCell = url ? '<a href="' + escapeText(url) + '" class="button button-small" target="_blank" rel="noopener noreferrer">Open URL</a>' : '—';
				html += '<tr><td><span class="feedvane-badge feedvane-badge-' + sev + '">' +
					escapeText(sev.toUpperCase()) + '</span></td>' +
					'<td>' + skuCell + '</td>' +
					'<td><code>' + escapeText(f.code || '') + '</code></td>' +
					'<td>' + renderDiffMarkup(f) + hintHtml + '</td>' +
					'<td>' + urlCell + '</td></tr>';
			});
			html += '</tbody></table>';
		}
		html += '</div>';
		container.innerHTML = html;
	}

	function setLiveCheckButtonsDisabled(disabled) {
		var runEl = document.getElementById('feedvane-run-live-check');
		var recheckEl = document.getElementById('feedvane-purge-and-recheck');
		if (runEl) runEl.disabled = disabled;
		if (recheckEl) recheckEl.disabled = disabled;
	}

	function pollRun(runId, statusEl, resultsEl, options) {
		var opts = options || {};
		var strings = (window.feedvaneAdmin && window.feedvaneAdmin.strings) || {};
		var prefix = opts.stepPrefix || '';
		var done = typeof opts.onDone === 'function' ? opts.onDone : function () {};

		var body = new URLSearchParams();
		body.set('action', 'feedvane_poll_live_check');
		body.set('nonce', window.feedvaneAdmin.nonce);
		body.set('runId', runId);

		fetch(window.feedvaneAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		})
			.then(function (res) {
				return res.json().then(function (json) {
					return { ok: res.ok, json: json };
				}).catch(function () {
					return { ok: false, json: null };
				});
			})
			.then(function (res) {
				var json = res.json;
				if (!res.ok || !json || !json.success) {
					var errMsg = (json && json.data && json.data.message) || strings.failed || 'Request failed.';
					if (statusEl) statusEl.textContent = (opts.failedPrefix ? opts.failedPrefix + ' ' : '') + errMsg;
					done();
					return;
				}
				var d = json.data;
				if (d.status === 'completed') {
					if (statusEl) statusEl.textContent = opts.completedText || strings.completed || 'Completed.';
					renderCloudResults(resultsEl, d);
					done();
				} else if (d.status === 'failed') {
					var failMsg = d.error || strings.failed || 'Request failed.';
					if (statusEl) statusEl.textContent = (opts.failedPrefix ? opts.failedPrefix + ' ' : '') + failMsg;
					done();
				} else {
					if (statusEl) {
						if (d.progress && d.progress.total) {
							statusEl.textContent = prefix + 'Checking SKUs · ' + d.progress.checked + ' of ' + d.progress.total;
						} else {
							statusEl.textContent = prefix + (strings.polling || 'Audit running in cloud batches. Checking status...');
						}
					}
					setTimeout(function () {
						pollRun(runId, statusEl, resultsEl, opts);
					}, 2500);
				}
			})
			.catch(function () {
				var errMsg = strings.failed || 'Request failed.';
				if (statusEl) statusEl.textContent = (opts.failedPrefix ? opts.failedPrefix + ' ' : '') + errMsg;
				done();
			});
	}

	function runLiveCheck(statusEl, resultsEl, options) {
		var opts = options || {};
		var strings = (window.feedvaneAdmin && window.feedvaneAdmin.strings) || {};
		var prefix = opts.stepPrefix || '';
		var done = typeof opts.onDone === 'function' ? opts.onDone : function () {};

		if (statusEl && !prefix) {
			statusEl.textContent = strings.running || 'Running live URL & store trust check against your public feed...';
		}

		var body = new URLSearchParams();
		body.set('action', 'feedvane_run_live_check');
		body.set('nonce', window.feedvaneAdmin.nonce);

		fetch(window.feedvaneAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		})
			.then(function (res) {
				return res.json().then(function (json) {
					return { ok: res.ok, json: json };
				}).catch(function () {
					return { ok: false, json: null };
				});
			})
			.then(function (res) {
				var json = res.json;
				if (!res.ok || !json || !json.success) {
					var errMsg = (json && json.data && json.data.message) || strings.failed || 'Request failed.';
					if (statusEl) statusEl.textContent = (opts.failedPrefix ? opts.failedPrefix + ' ' : '') + errMsg;
					done();
					return;
				}
				if (json.data.status === 202 && json.data.data && json.data.data.runId) {
					var initProg = json.data.data.progress;
					if (statusEl) {
						if (initProg && initProg.total) {
							statusEl.textContent = prefix + 'Checking SKUs · ' + initProg.checked + ' of ' + initProg.total;
						} else {
							statusEl.textContent = prefix + (strings.polling || 'Audit running in cloud batches. Checking status...');
						}
					}
					pollRun(json.data.data.runId, statusEl, resultsEl, opts);
				} else {
					if (statusEl) statusEl.textContent = opts.completedText || strings.completed || 'Completed.';
					renderCloudResults(resultsEl, json.data.data);
					done();
				}
			})
			.catch(function () {
				var errMsg = strings.failed || 'Request failed.';
				if (statusEl) statusEl.textContent = (opts.failedPrefix ? opts.failedPrefix + ' ' : '') + errMsg;
				done();
			});
	}

	var runBtn = document.getElementById('feedvane-run-live-check');
	if (runBtn && window.feedvaneAdmin) {
		runBtn.addEventListener('click', function () {
			var statusEl = document.getElementById('feedvane-live-status');
			var resultsEl = document.getElementById('feedvane-cloud-results');
			setLiveCheckButtonsDisabled(true);
			runLiveCheck(statusEl, resultsEl, {
				onDone: function () {
					setLiveCheckButtonsDisabled(false);
				}
			});
		});
	}
}());
