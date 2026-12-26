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

	document.addEventListener('click', function (ev) {
		var copyBtn = ev.target.closest('[data-copy-target]');
		if (copyBtn) {
			var target = document.getElementById(copyBtn.getAttribute('data-copy-target'));
			if (target && navigator.clipboard) {
				navigator.clipboard.writeText(target.textContent.trim()).then(function () {
					var orig = copyBtn.textContent;
					copyBtn.textContent = (window.feedmintAdmin && window.feedmintAdmin.strings.copied) || 'Copied';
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
			var rows = document.querySelectorAll('#feedmint-preflight-table tbody tr');
			rows.forEach(function (row) {
				row.style.display = (mode === 'all' || row.getAttribute('data-severity') === mode) ? '' : 'none';
			});
			document.querySelectorAll('[data-issue-filter]').forEach(function (btn) {
				var active = btn === filterBtn;
				btn.classList.toggle('button-primary', active);
				btn.classList.toggle('feedmint-btn-primary', active);
			});
		}
	});

	function renderDiffMarkup(f) {
		var code = String(f.code || '');
		var msg = String(f.message || '');
		var m;
		if (code === 'PRICE_MISMATCH') {
			m = msg.match(/^Feed:\s*(.+?)\s+vs\s+Live\s*\((.+?)\):\s*(.+?)\.?$/);
			if (m) {
				return '<div class="feedmint-diff-pair">' +
					'<span class="feedmint-diff-cell"><strong>Feed XML</strong> ' + escapeText(m[1]) + '</span>' +
					'<span class="feedmint-diff-cell feedmint-diff-live"><strong>' + escapeText(m[2]) + '</strong> ' + escapeText(m[3]) + '</span>' +
					'</div>';
			}
		}
		if (code === 'AVAILABILITY_MISMATCH') {
			m = msg.match(/^Feed says "(.+?)" but live page \((.+?)\) says "(.+?)"\.?$/);
			if (m) {
				return '<div class="feedmint-diff-pair">' +
					'<span class="feedmint-diff-cell"><strong>Feed XML</strong> ' + escapeText(m[1]) + '</span>' +
					'<span class="feedmint-diff-cell feedmint-diff-live"><strong>' + escapeText(m[2]) + '</strong> ' + escapeText(m[3]) + '</span>' +
					'</div>';
			}
		}
		return '<div class="feedmint-finding-msg">' + escapeText(msg) + '</div>';
	}

	function renderCloudResults(container, data) {
		if (!container || !data) {
			return;
		}
		var s = data.summary || {};
		var pc = data.partialCoverage || {};
		var score = s.score != null ? escapeText(s.score) + '/100' : '—';
		var checked = s.checked != null ? s.checked : (pc.checked || 0);

		var html = '<h3>Latest Live URL Check Results</h3>';
		html += '<div class="feedmint-metrics">' +
			'<div class="feedmint-metric feedmint-metric-score"><span class="feedmint-metric-label">Live Readiness Score</span><strong>' + score + '</strong></div>' +
			'<div class="feedmint-metric"><span class="feedmint-metric-label">SKUs Checked</span><strong>' + escapeText(checked) + '</strong></div>' +
			'<div class="feedmint-metric feedmint-metric-critical"><span class="feedmint-metric-label">Critical</span><strong>' + escapeText(s.critical || 0) + '</strong></div>' +
			'<div class="feedmint-metric feedmint-metric-warning"><span class="feedmint-metric-label">Warnings</span><strong>' + escapeText(s.warning || 0) + '</strong></div>' +
			'<div class="feedmint-metric feedmint-metric-info"><span class="feedmint-metric-label">Unverifiable</span><strong>' + escapeText(s.unverifiable || 0) + '</strong></div>' +
			'</div>';

		if (pc.capped) {
			html += '<div class="feedmint-inline-banner feedmint-warn-banner">' +
				'Partial Coverage: checked ' + escapeText(pc.checked) +
				' of ' + escapeText(pc.total) + ' SKUs (deterministic priority sample). Unchecked SKUs are not claimed clean.' +
				'</div>';
		}
		if (data.findingsTruncated) {
			html += '<div class="feedmint-inline-banner feedmint-warn-banner">' +
				'Stored findings table capped at 500 rows (showing first 100 below). Summary counts above reflect every checked SKU.' +
				'</div>';
		}

		var findings = Array.isArray(data.findings) ? data.findings : [];
		if (findings.length === 0) {
			html += '<p>Zero issues detected across checked items.</p>';
		} else {
			html += '<table class="widefat striped feedmint-table" id="feedmint-cloud-table"><thead><tr>' +
				'<th>Severity</th><th>SKU / Product</th><th>Code</th><th>Feed vs Live &amp; Fix Hint</th><th>URL</th></tr></thead><tbody>';
			findings.slice(0, 100).forEach(function (f) {
				var rawSev = String(f.severity || 'warning').toLowerCase();
				var sev = (rawSev === 'critical' || rawSev === 'warning' || rawSev === 'unverifiable') ? rawSev : 'warning';
				var url = safeHttpUrl(f.link);
				var skuCell = escapeText(f.itemId || '') + (f.title ? '<br /><small>' + escapeText(f.title) + '</small>' : '');
				var hintHtml = f.hint ? '<small class="feedmint-hint">' + escapeText(f.hint) + '</small>' : '';
				var urlCell = url ? '<a href="' + escapeText(url) + '" class="button button-small" target="_blank" rel="noopener noreferrer">Open URL</a>' : '—';
				html += '<tr><td><span class="feedmint-badge feedmint-badge-' + sev + '">' +
					escapeText(sev.toUpperCase()) + '</span></td>' +
					'<td>' + skuCell + '</td>' +
					'<td><code>' + escapeText(f.code || '') + '</code></td>' +
					'<td>' + renderDiffMarkup(f) + hintHtml + '</td>' +
					'<td>' + urlCell + '</td></tr>';
			});
			html += '</tbody></table>';
		}
		container.innerHTML = html;
	}

	function pollRun(runId, statusEl, resultsEl) {
		var body = new URLSearchParams();
		body.set('action', 'feedmint_poll_live_check');
		body.set('nonce', window.feedmintAdmin.nonce);
		body.set('runId', runId);

		fetch(window.feedmintAdmin.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
			body: body.toString()
		})
			.then(function (res) { return res.json(); })
			.then(function (json) {
				if (!json || !json.success) {
					statusEl.textContent = (json && json.data && json.data.message) || window.feedmintAdmin.strings.failed;
					return;
				}
				var d = json.data;
				if (d.status === 'completed') {
					statusEl.textContent = 'Completed.';
					renderCloudResults(resultsEl, d);
				} else if (d.status === 'failed') {
					statusEl.textContent = d.error || window.feedmintAdmin.strings.failed;
				} else {
					if (d.progress && d.progress.total) {
						statusEl.textContent = 'Checking SKUs · ' + d.progress.checked + ' of ' + d.progress.total;
					} else {
						statusEl.textContent = window.feedmintAdmin.strings.polling;
					}
					setTimeout(function () {
						pollRun(runId, statusEl, resultsEl);
					}, 2500);
				}
			})
			.catch(function () {
				statusEl.textContent = window.feedmintAdmin.strings.failed;
			});
	}

	var runBtn = document.getElementById('feedmint-run-live-check');
	if (runBtn && window.feedmintAdmin) {
		runBtn.addEventListener('click', function () {
			var statusEl = document.getElementById('feedmint-live-status');
			var resultsEl = document.getElementById('feedmint-cloud-results');
			runBtn.disabled = true;
			statusEl.textContent = window.feedmintAdmin.strings.running;

			var body = new URLSearchParams();
			body.set('action', 'feedmint_run_live_check');
			body.set('nonce', window.feedmintAdmin.nonce);

			fetch(window.feedmintAdmin.ajaxUrl, {
				method: 'POST',
				credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			})
				.then(function (res) { return res.json(); })
				.then(function (json) {
					runBtn.disabled = false;
					if (!json || !json.success) {
						statusEl.textContent = (json && json.data && json.data.message) || window.feedmintAdmin.strings.failed;
						return;
					}
					if (json.data.status === 202 && json.data.data && json.data.data.runId) {
						var initProg = json.data.data.progress;
						if (initProg && initProg.total) {
							statusEl.textContent = 'Checking SKUs · ' + initProg.checked + ' of ' + initProg.total;
						} else {
							statusEl.textContent = window.feedmintAdmin.strings.polling;
						}
						pollRun(json.data.data.runId, statusEl, resultsEl);
					} else {
						statusEl.textContent = 'Completed.';
						renderCloudResults(resultsEl, json.data.data);
					}
				})
				.catch(function () {
					runBtn.disabled = false;
					statusEl.textContent = window.feedmintAdmin.strings.failed;
				});
		});
	}
}());
