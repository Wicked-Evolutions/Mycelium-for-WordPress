/* global sessionStorage */
(function () {
	'use strict';
	function validState(value) { return value === 'allowed' || value === 'blocked'; }
	function validTransaction(value) { return typeof value === 'string' && /^[A-Za-z0-9_-]{16,128}$/.test(value); }
	function newTransaction() { return ('mcp' + Date.now().toString(36) + Math.random().toString(36).slice(2) + Math.random().toString(36).slice(2)).replace(/[^A-Za-z0-9_-]/g, '').slice(0, 64); }
	function entry(value, before, label) { if (validState(value)) return { state: value, before: validState(before) ? before : '', label: label || '' }; return value && typeof value === 'object' && validState(value.state) ? { state: value.state, before: validState(value.before) ? value.before : '', label: typeof value.label === 'string' ? value.label : '' } : null; }
	function init(form) {
		var scope = form.getAttribute('data-mcp-access-scope'); if (!scope) return;
		var key = 'mycelium:mcp-access:' + scope, hidden = form.querySelector('[name="mcp_adapter_access_changes"]'), transactionInput = form.querySelector('[name="mcp_adapter_access_transaction"]'), review = form.querySelector('[data-mcp-access-review]'), dialog = form.querySelector('[data-mcp-access-dialog]'), list = form.querySelector('[data-mcp-access-review-list]'), feedback = form.querySelector('[data-mcp-access-feedback]'), cancel = form.querySelector('[data-mcp-access-cancel]'), discard = form.querySelector('[data-mcp-access-discard]'), save = form.querySelector('[data-mcp-access-save]'), saving = false, reviewed = false, changes = {}, transaction = '', readOnly = form.hasAttribute('data-mcp-access-readonly'), durable = false;
		function controls() { return Array.prototype.slice.call(form.querySelectorAll('[data-mcp-access-ability]')); }
		function label(control) { return control.getAttribute('aria-label') || control.getAttribute('data-mcp-access-ability'); }
		function lockedControl(control) { return readOnly || control.hasAttribute('data-mcp-access-readonly') || control.hasAttribute('disabled'); }
		if (!readOnly) { try { var probe = key + ':probe'; sessionStorage.setItem(probe, '1'); sessionStorage.removeItem(probe); durable = true; } catch (e) {} if (durable) try { var stored = JSON.parse(sessionStorage.getItem(key) || '{}'), saved = stored && typeof stored === 'object' && !Array.isArray(stored) && stored.changes && typeof stored.changes === 'object' ? stored.changes : stored; if (saved && !Array.isArray(saved) && typeof saved === 'object') Object.keys(saved).forEach(function (name) { var item = entry(saved[name]); if (item) changes[name] = item; }); transaction = stored && validTransaction(stored.transaction) ? stored.transaction : (Object.keys(changes).length ? newTransaction() : ''); } catch (e) { durable = false; changes = {}; transaction = ''; } }
		function payload() { var out = {}; Object.keys(changes).forEach(function (name) { out[name] = changes[name].state; }); return out; }
		function persist() { if (!durable) return false; try { sessionStorage.setItem(key, JSON.stringify({ version: 2, transaction: transaction, changes: changes })); return true; } catch (e) { durable = false; return false; } }
		function statusText(count) { if (readOnly) return 'MCP access is read-only in this context. Recovered drafts cannot be reviewed or submitted.'; if (!durable) return count ? 'Browser session storage is unavailable. These edits exist only on this page; navigation and saving are disabled. You may review them; discard requires storage confirmation.' : 'Browser session storage is unavailable. Draft saving is disabled.'; return count ? count + ' pending change' + (count === 1 ? '' : 's') : ''; }
		function lock(locked) { controls().forEach(function (control) { control.disabled = locked || lockedControl(control); }); review.disabled = locked || readOnly || Object.keys(changes).length === 0; cancel.disabled = locked || readOnly; discard.disabled = locked || readOnly; save.disabled = locked || readOnly || !durable; }
		function sync(writeDraft) { controls().forEach(function (control) { var name = control.getAttribute('data-mcp-access-ability'), before = control.getAttribute('data-mcp-access-before'); if (changes[name]) control.value = changes[name].state; if (control.value === before) delete changes[name]; }); if (!Object.keys(changes).length) transaction = ''; hidden.value = JSON.stringify(payload()); if (transactionInput) transactionInput.value = transaction; var persisted = writeDraft === false ? true : persist(); var count = Object.keys(changes).length; feedback.textContent = statusText(count); lock(saving); return persisted; }
		if (!readOnly && durable) try { var ack = JSON.parse(form.getAttribute('data-mcp-access-ack') || 'null'); if (ack && validTransaction(ack.transaction) && ack.transaction === transaction && ack.changes && typeof ack.changes === 'object') { Object.keys(ack.changes).forEach(function (name) { if (changes[name] && changes[name].state === ack.changes[name]) delete changes[name]; }); if (!Object.keys(changes).length) transaction = ''; } } catch (e) {}
		controls().forEach(function (control) { control.addEventListener('change', function () { if (!saving && !lockedControl(control) && validState(control.value)) { var name = control.getAttribute('data-mcp-access-ability'); changes[name] = { state: control.value, before: control.getAttribute('data-mcp-access-before'), label: label(control) }; transaction = newTransaction(); reviewed = false; sync(); } }); });
		review.addEventListener('click', function () { if (saving || readOnly || !Object.keys(changes).length) return; list.textContent = ''; Object.keys(changes).sort().forEach(function (name) { var row = document.createElement('p'), change = changes[name]; row.textContent = (change.label || name) + ': ' + (change.before || 'Unknown prior state') + ' → ' + change.state; list.appendChild(row); }); reviewed = true; if (dialog && dialog.showModal) dialog.showModal(); });
		cancel.addEventListener('click', function () { if (!saving && !readOnly && dialog) dialog.close(); });
		discard.addEventListener('click', function () { if (saving || readOnly) return; try { sessionStorage.removeItem(key); if (sessionStorage.getItem(key) !== null) throw new Error('draft removal was not confirmed'); } catch (e) { durable = false; feedback.textContent = 'Discard failed because browser session storage could not be cleared. Your edits remain pending on this page; do not navigate.'; lock(false); return; } changes = {}; transaction = ''; reviewed = false; controls().forEach(function (control) { control.value = control.getAttribute('data-mcp-access-before'); }); sync(false); if (dialog) dialog.close(); });
		if (dialog) dialog.addEventListener('cancel', function (event) { if (saving) event.preventDefault(); });
		form.addEventListener('submit', function (event) { if (readOnly || !durable || saving || !reviewed || !Object.keys(changes).length) { event.preventDefault(); feedback.textContent = readOnly ? statusText(0) : !durable ? statusText(Object.keys(changes).length) : !reviewed ? 'Review pending changes before saving.' : 'No valid pending changes to save.'; return; } saving = true; if (!sync()) { saving = false; event.preventDefault(); feedback.textContent = statusText(Object.keys(changes).length); lock(false); } });
		document.addEventListener('submit', function (event) { if ((saving && event.target !== form) || (!durable && Object.keys(changes).length && event.target !== form)) { event.preventDefault(); feedback.textContent = statusText(Object.keys(changes).length); } });
		function departureBlocked() { return saving || (!durable && Object.keys(changes).length); }
		function anchorFor(target) { while (target && target !== document) { if (target.href) return target; target = target.parentNode; } return null; }
		document.addEventListener('click', function (event) { if (departureBlocked() && anchorFor(event.target)) { event.preventDefault(); feedback.textContent = statusText(Object.keys(changes).length); } });
		// The reviewed form must be allowed to navigate after a durable submit.
		// Click/submit guards still block competing actions while it is saving.
		if (typeof window !== 'undefined' && window.addEventListener) window.addEventListener('beforeunload', function (event) { if (!durable && Object.keys(changes).length) { event.preventDefault(); event.returnValue = ''; feedback.textContent = statusText(Object.keys(changes).length); } });
		sync();
	}
	function boot() { document.querySelectorAll('[data-mcp-access-form]').forEach(init); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot); else boot();
}());

/* Selection is deliberately separate from the saved access draft. It is local
 * to the rendered page, so filtering never turns an unrendered ability into a
 * change. Drafted access mutations themselves remain durable in the first UI. */
(function () {
	'use strict';
	function boot(form) {
		var scope = form.getAttribute('data-mcp-access-scope');
		if (!scope || form.hasAttribute('data-mcp-access-readonly')) return;
		var selected = {};
		var boxes = Array.prototype.slice.call(form.querySelectorAll('[data-mcp-access-select]')).filter(function (box) { return box.getAttribute('data-mcp-access-select'); });
		var accessControls = Array.prototype.slice.call(form.querySelectorAll('[data-mcp-access-ability]')).filter(function (control) { return control.getAttribute('data-mcp-access-ability'); });
		if (!boxes.length) return;
		var selection = form.querySelector('[data-mcp-access-selection]'), count = form.querySelector('[data-mcp-access-selection-count]'), all = form.querySelector('[data-mcp-access-select-page]'), clear = form.querySelector('[data-mcp-access-clear-selection]');
		function persist() { /* Deliberately local; only reviewed access changes persist. */ }
		function sync() {
			boxes.forEach(function (box) { box.checked = !!selected[box.getAttribute('data-mcp-access-select')]; });
			var total = Object.keys(selected).length;
			if (selection) { selection.hidden = total === 0; }
			if (count) { count.textContent = total + ' selected'; }
			if (all) { all.checked = boxes.length > 0 && boxes.every(function (box) { return box.checked; }); all.indeterminate = !all.checked && boxes.some(function (box) { return box.checked; }); }
		}
		boxes.forEach(function (box) { box.addEventListener('change', function () { var name = box.getAttribute('data-mcp-access-select'); if (box.checked) selected[name] = true; else delete selected[name]; persist(); sync(); }); });
		if (all) all.addEventListener('change', function () { boxes.forEach(function (box) { var name = box.getAttribute('data-mcp-access-select'); if (all.checked) selected[name] = true; else delete selected[name]; }); persist(); sync(); });
		if (clear) clear.addEventListener('click', function () { selected = {}; persist(); sync(); });
		Array.prototype.slice.call(form.querySelectorAll('[data-mcp-access-bulk]')).forEach(function (button) { button.addEventListener('click', function () {
			var state = button.getAttribute('data-mcp-access-bulk');
			Object.keys(selected).forEach(function (name) { var control = accessControls.filter(function (item) { return item.getAttribute('data-mcp-access-ability') === name; })[0]; if (control && !control.disabled) { control.value = state; control.dispatchEvent(new Event('change', { bubbles: true })); } });
		}); });
		sync();
	}
	function run() { document.querySelectorAll('[data-mcp-access-form]').forEach(boot); }
	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run); else run();
}());
