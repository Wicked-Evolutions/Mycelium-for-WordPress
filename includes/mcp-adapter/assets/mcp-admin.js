/* global document */
(function () {
	'use strict';
	var openerKey = 'mycelium:mcp-client-inspector-opener';
	function rememberOpeners() {
		document.querySelectorAll('[data-mcp-inspect-client]').forEach(function (opener) {
			opener.addEventListener('click', function () { try { sessionStorage.setItem(openerKey, opener.getAttribute('data-mcp-inspect-client') || ''); } catch (e) {} });
		});
	}
	function boot() {
		var inspector = document.querySelector('[data-mcp-client-inspector]');
		if (!inspector) {
			try { var prior = sessionStorage.getItem(openerKey); if (prior) { Array.prototype.slice.call(document.querySelectorAll('[data-mcp-inspect-client]')).filter(function (opener) { return opener.getAttribute('data-mcp-inspect-client') === prior; })[0].focus(); sessionStorage.removeItem(openerKey); } } catch (e) {}
			return;
		}
		inspector.focus({ preventScroll: true });
		if (window.matchMedia('(max-width: 900px)').matches) inspector.scrollIntoView({ block: 'start' });
		var close = inspector.querySelector('[data-mcp-inspector-close]');
		document.addEventListener('keydown', function (event) {
			if (event.key === 'Escape' && close) { event.preventDefault(); close.click(); }
		});
	}
	function networkForm() {
		var form = document.querySelector('[data-mcp-network-form]');
		if (!form) return;
		var enabled = form.querySelector('[name="mcp_proxy_enabled"]');
		var mode = form.querySelector('[name="mcp_proxy_mode"]');
		var allowlist = form.querySelector('[name="mcp_proxy_allowlist"]');
		var state = form.querySelector('[data-mcp-network-state]');
		var dialog = form.querySelector('[data-mcp-network-dialog]');
		var review = form.querySelector('[data-mcp-network-review]');
		var save = form.querySelector('[data-mcp-network-save]');
		var submitting = false;
		function sync() {
			state.textContent = state.getAttribute(enabled.checked ? 'data-on' : 'data-off');
			form.querySelector('[data-mcp-custom-proxy]').hidden = mode.value !== 'custom';
			form.querySelector('[data-mcp-cloudflare-hint]').hidden = mode.value !== 'cloudflare';
		}
		form.addEventListener('change', sync);
		form.addEventListener('reset', function () { setTimeout(sync, 0); });
		sync();
		if (typeof dialog.showModal !== 'function') return;
		review.textContent = form.getAttribute('data-review-label');
		form.addEventListener('submit', function (event) {
			if (submitting) { event.preventDefault(); return; }
			if (dialog.open && event.submitter === save) { submitting = true; return; }
			event.preventDefault();
			form.querySelector('[data-mcp-review-enabled]').textContent = state.textContent;
			form.querySelector('[data-mcp-review-mode]').textContent = mode.options[mode.selectedIndex].textContent;
			var preview = form.querySelector('[data-mcp-review-allowlist]');
			preview.hidden = mode.value !== 'custom';
			preview.textContent = mode.value === 'custom' ? allowlist.value : '';
			dialog.showModal();
		});
		form.querySelector('[data-mcp-network-cancel]').addEventListener('click', function () { if (!submitting) dialog.close(); });
		dialog.addEventListener('cancel', function (event) { if (submitting) event.preventDefault(); });
		dialog.addEventListener('close', function () { review.focus(); });
	}
	function run() { rememberOpeners(); boot(); networkForm(); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run); else run();
}());
