(function () {
	'use strict';

	function escapeText(value) {
		var div = document.createElement('div');
		div.textContent = String(value == null ? '' : value);
		return div.innerHTML;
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
				btn.classList.toggle('button-primary', btn === filterBtn);
			});
		}
	});

	function renderCloudResults(container, data) {
		if (!container || !data) {
			return;
		}
		var html = '<h3>Latest Live URL Check Results</h3>';
		if (data.partialCoverage && data.partialCoverage.capped) {
			html += '<div class="feedmint-inline-banner feedmint-warn-banner">' +
				'Partial Coverage: checked ' + escapeText(data.partialCoverage.checked) +
				' of ' + escapeText(data.partialCoverage.total) + ' SKUs.' +
				'</div>';
		}
		var s = data.summary || {};
		html += '<p>Critical: <strong>' + escapeText(s.critical || 0) + '</strong> | ' +
			'Warnings: <strong>' + escapeText(s.warning || 0) + '</strong> | ' +
			'Unverifiable (WAF / robots.txt): <strong>' + escapeText(s.unverifiable || 0) + '</strong></p>';

		var findings = Array.isArray(data.findings) ? data.findings : [];
		if (findings.length === 0) {
			html += '<p>Zero issues detected across checked items.</p>';
		} else {
			html += '<table class="widefat striped feedmint-table"><thead><tr>' +
				'<th>Severity</th><th>SKU</th><th>Code</th><th>Message</th></tr></thead><tbody>';
			findings.slice(0, 100).forEach(function (f) {
				var sev = String(f.severity || 'warning').toLowerCase();
				html += '<tr><td><span class="feedmint-badge feedmint-badge-' + escapeText(sev) + '">' +
					escapeText(sev.toUpperCase()) + '</span></td>' +
					'<td>' + escapeText(f.itemId || '') + '</td>' +
					'<td><code>' + escapeText(f.code || '') + '</code></td>' +
					'<td>' + escapeText(f.message || '') + '</td></tr>';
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
					statusEl.textContent = window.feedmintAdmin.strings.polling;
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
						statusEl.textContent = window.feedmintAdmin.strings.polling;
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
