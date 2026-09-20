import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import vm from 'node:vm'

const source = await readFile(new URL('../../includes/mcp-adapter/assets/mcp-admin.js', import.meta.url), 'utf8')
const control = (props = {}) => ({ listeners: {}, textContent: '', addEventListener(type, callback) { this.listeners[type] = callback }, ...props })
const event = (submitter) => ({ submitter, defaultPrevented: false, preventDefault() { this.defaultPrevented = true } })
function networkPage() {
  const enabled = control({ checked: false }), mode = control({ value: 'cloudflare', options: [{ textContent: 'Cloudflare preset' }, { textContent: 'Custom IP / CIDR allowlist' }], selectedIndex: 0 }), allowlist = control({ value: '' })
  const state = control({ getAttribute: name => name === 'data-on' ? 'On' : 'Off' }), dialog = control({ open: false, showModal() { this.open = true }, close() { this.open = false; this.listeners.close?.() } }), review = control({ focus() { this.focused = true } }), save = control(), cancel = control(), custom = control(), hint = control(), preview = control(), previewEnabled = control(), previewMode = control()
  const selectors = { '[name="mcp_proxy_enabled"]': enabled, '[name="mcp_proxy_mode"]': mode, '[name="mcp_proxy_allowlist"]': allowlist, '[data-mcp-network-state]': state, '[data-mcp-network-dialog]': dialog, '[data-mcp-network-review]': review, '[data-mcp-network-save]': save, '[data-mcp-custom-proxy]': custom, '[data-mcp-cloudflare-hint]': hint, '[data-mcp-review-enabled]': previewEnabled, '[data-mcp-review-mode]': previewMode, '[data-mcp-review-allowlist]': preview, '[data-mcp-network-cancel]': cancel }
  const form = control({ querySelector: selector => selectors[selector], getAttribute: () => 'Review changes' })
  const document = { readyState: 'complete', querySelectorAll: () => [], querySelector: selector => selector === '[data-mcp-network-form]' ? form : null }
  vm.runInNewContext(source, { document, setTimeout: fn => fn() })
  return { form, enabled, mode, allowlist, state, dialog, review, save, cancel, custom, hint, preview, previewEnabled, previewMode }
}

test('Network review intercepts submission, previews text safely, returns focus, and only submits the reviewed form once', () => {
  const page = networkPage()
  assert.equal(page.custom.hidden, true)
  assert.equal(page.review.textContent, 'Review changes')
  page.enabled.checked = true; page.mode.value = 'custom'; page.mode.selectedIndex = 1; page.allowlist.value = '10.0.0.0/8\n<script>not markup</script>'
  page.form.listeners.change()
  assert.equal(page.custom.hidden, false)
  const direct = event(page.save); page.form.listeners.submit(direct)
  assert.equal(direct.defaultPrevented, true)
  assert.equal(page.dialog.open, true)
  assert.equal(page.preview.textContent, page.allowlist.value)
  assert.equal(page.previewEnabled.textContent, 'On')
  page.cancel.listeners.click(); assert.equal(page.dialog.open, false); assert.equal(page.review.focused, true)
  const review = event(page.review); page.form.listeners.submit(review)
  assert.equal(review.defaultPrevented, true)
  const save = event(page.save); page.form.listeners.submit(save); assert.equal(save.defaultPrevented, false)
  const duplicate = event(page.save); page.form.listeners.submit(duplicate); assert.equal(duplicate.defaultPrevented, true)
  const escape = event(); page.dialog.listeners.cancel(escape); assert.equal(escape.defaultPrevented, true)
})

test('Network discard re-syncs the selected source and does not submit a form', () => {
  const page = networkPage()
  page.mode.value = 'custom'; page.form.listeners.change(); assert.equal(page.custom.hidden, false)
  page.mode.value = 'cloudflare'; page.enabled.checked = false; page.form.listeners.reset()
  assert.equal(page.custom.hidden, true)
  assert.equal(page.state.textContent, 'Off')
  assert.equal(page.dialog.open, false)
})
