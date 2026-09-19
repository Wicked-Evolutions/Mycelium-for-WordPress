import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import vm from 'node:vm'

const source = await readFile(new URL('../../includes/mcp-adapter/assets/mcp-access.js', import.meta.url), 'utf8')
const event = () => ({ defaultPrevented: false, preventDefault() { this.defaultPrevented = true } })

function control(attrs = {}) {
  return { value: attrs.before || 'allowed', disabled: !!attrs.disabled, attrs, listeners: {}, textContent: '', addEventListener(type, callback) { this.listeners[type] = callback }, getAttribute(name) { return this.attrs[name] ?? null }, hasAttribute(name) { return Object.hasOwn(this.attrs, name) } }
}
function page({ storage = new Map(), storageApi = null, scope = 'site-7', ack = null, disabled = false, readOnly = false, before = 'allowed' } = {}) {
  const ability = control({ 'data-mcp-access-ability': 'demo/read', 'data-mcp-access-before': before, 'aria-label': 'MCP access for Demo', ...(disabled ? { disabled: '' } : {}) })
  const hidden = control(), transaction = control(), review = control(), dialog = control(), list = control(), feedback = control(), cancel = control(), discard = control(), save = control()
  dialog.showModal = () => { dialog.open = true }; dialog.close = () => { dialog.open = false }; list.children = []; list.appendChild = item => list.children.push(item)
  const attrs = { 'data-mcp-access-scope': scope, ...(ack ? { 'data-mcp-access-ack': ack } : {}), ...(readOnly ? { 'data-mcp-access-readonly': 'true' } : {}) }
  const form = { listeners: {}, getAttribute(name) { return attrs[name] ?? null }, hasAttribute(name) { return Object.hasOwn(attrs, name) }, addEventListener(type, callback) { this.listeners[type] = callback }, querySelector(selector) { return ({ '[name="mcp_adapter_access_changes"]': hidden, '[name="mcp_adapter_access_transaction"]': transaction, '[data-mcp-access-review]': review, '[data-mcp-access-dialog]': dialog, '[data-mcp-access-review-list]': list, '[data-mcp-access-feedback]': feedback, '[data-mcp-access-cancel]': cancel, '[data-mcp-access-discard]': discard, '[data-mcp-access-save]': save })[selector] }, querySelectorAll() { return [ability] } }
  const document = { readyState: 'complete', listeners: {}, addEventListener(type, callback) { this.listeners[type] = callback }, querySelectorAll: () => [form], createElement: () => ({ textContent: '' }) }
  const window = { listeners: {}, addEventListener(type, callback) { this.listeners[type] = callback } }
  const sessionStorage = storageApi || { getItem: key => storage.get(key) || null, setItem: (key, value) => storage.set(key, value), removeItem: key => storage.delete(key) }
  vm.runInNewContext(source, { document, window, sessionStorage })
  return { ability, hidden, transaction, review, dialog, list, feedback, cancel, discard, save, form, document, window, storage, change(value) { ability.value = value; ability.listeners.change(event()) } }
}

test('drafts retain before-state and only consume the submitted transaction receipt', () => {
  const storage = new Map(), first = page({ storage }); first.change('blocked')
  assert.match(first.hidden.value, /"demo\/read":"blocked"/)
  const firstTransaction = first.transaction.value
  const second = page({ storage }); second.review.listeners.click(event())
  assert.equal(second.list.children[0].textContent, 'MCP access for Demo: allowed → blocked')
  const arbitrarySaved = page({ storage })
  assert.match(arbitrarySaved.hidden.value, /blocked/)
  const acknowledged = page({ storage, ack: JSON.stringify({ transaction: firstTransaction, changes: { 'demo/read': 'blocked' } }) })
  assert.equal(acknowledged.hidden.value, '{}')

  const newer = page({ storage, before: 'blocked' }); newer.change('allowed')
  const newerTransaction = newer.transaction.value
  const replayed = page({ storage, before: 'blocked', ack: JSON.stringify({ transaction: firstTransaction, changes: { 'demo/read': 'blocked' } }) })
  assert.equal(replayed.transaction.value, newerTransaction)
  assert.match(replayed.hidden.value, /"demo\/read":"allowed"/)
})

test('read-only contexts do not recover, review, or submit drafts; in-flight save locks navigation and Escape', () => {
  const storage = new Map(), staged = page({ storage }); staged.change('blocked')
  const readonly = page({ storage, disabled: true, readOnly: true }); assert.equal(readonly.ability.disabled, true); assert.equal(readonly.hidden.value, '{}'); assert.equal(readonly.review.disabled, true); assert.equal(readonly.save.disabled, true)
  const rejected = event(); readonly.form.listeners.submit(rejected); assert.equal(rejected.defaultPrevented, true)
  const active = page(); active.change('blocked'); active.review.listeners.click(event()); active.form.listeners.submit(event())
  const escape = event(); active.dialog.listeners.cancel(escape); assert.equal(escape.defaultPrevented, true)
  const navigation = event(); navigation.target = { href: '?ability_page=2' }; active.document.listeners.click(navigation); assert.equal(navigation.defaultPrevented, true)
  const filter = event(); filter.target = {}; active.document.listeners.submit(filter); assert.equal(filter.defaultPrevented, true)
})

test('discard clears every persisted pending edit without submitting it', () => {
  const pageOne = page(); pageOne.change('blocked'); pageOne.review.listeners.click(event()); pageOne.discard.listeners.click(event())
  assert.equal(pageOne.hidden.value, '{}'); assert.equal(pageOne.ability.value, 'allowed')
})

test('storage that fails after startup blocks child-anchor navigation, reload/back, and final submission', () => {
  let writes = 0
  const storage = new Map()
  const becomesUnavailable = { getItem: key => storage.get(key) || null, setItem(key, value) { writes += 1; if (writes > 2) throw new Error('blocked'); storage.set(key, value) }, removeItem: key => storage.delete(key) }
  const broken = page({ storageApi: becomesUnavailable }); broken.change('blocked')
  assert.equal(broken.save.disabled, true)
  assert.match(broken.feedback.textContent, /session storage is unavailable/)
  broken.review.listeners.click(event()); assert.equal(broken.dialog.open, true)
  const navigation = event(); navigation.target = { tagName: 'SPAN', parentNode: { tagName: 'A', href: '?ability_page=2', parentNode: broken.document } }; broken.document.listeners.click(navigation); assert.equal(navigation.defaultPrevented, true)
  const unload = event(); broken.window.listeners.beforeunload(unload); assert.equal(unload.defaultPrevented, true); assert.equal(unload.returnValue, '')
  const filter = event(); filter.target = {}; broken.document.listeners.submit(filter); assert.equal(filter.defaultPrevented, true)
  const submit = event(); broken.form.listeners.submit(submit); assert.equal(submit.defaultPrevented, true)
})

test('final persistence failure cancels a reviewed submission', () => {
  let writes = 0
  let failWrites = false
  const storage = new Map()
  const failsOnSubmit = { getItem: key => storage.get(key) || null, setItem(key, value) { writes += 1; if (failWrites) throw new Error('blocked'); storage.set(key, value) }, removeItem: key => storage.delete(key) }
  const pending = page({ storageApi: failsOnSubmit }); pending.change('blocked'); pending.review.listeners.click(event())
  assert.equal(pending.save.disabled, false)
  assert.equal(pending.dialog.open, true)
  const beforeSubmit = writes
  failWrites = true
  const submit = event(); pending.form.listeners.submit(submit)
  assert.equal(writes, beforeSubmit + 1)
  assert.equal(submit.defaultPrevented, true)
  assert.equal(pending.save.disabled, true)
  assert.match(pending.feedback.textContent, /session storage is unavailable/)
  assert.match(pending.hidden.value, /"demo\/read":"blocked"/)
})

test('a reviewed durable save departs without an unload prompt while competing actions stay blocked', () => {
  const pending = page(); pending.change('blocked'); pending.review.listeners.click(event())
  const submit = event(); pending.form.listeners.submit(submit)
  assert.equal(submit.defaultPrevented, false)
  const unload = event(); pending.window.listeners.beforeunload(unload)
  assert.equal(unload.defaultPrevented, false)
  assert.equal(unload.returnValue, undefined)
  const competing = event(); competing.target = { tagName: 'A', href: '?ability_page=2', parentNode: pending.document }
  pending.document.listeners.click(competing)
  assert.equal(competing.defaultPrevented, true)
  const duplicate = event(); pending.form.listeners.submit(duplicate)
  assert.equal(duplicate.defaultPrevented, true)
})

test('throwing session storage visibly disables durable save and blocks draft-losing navigation', () => {
  const unavailable = { getItem() { throw new Error('blocked') }, setItem() { throw new Error('blocked') }, removeItem() { throw new Error('blocked') } }
  const broken = page({ storageApi: unavailable }); broken.change('blocked')
  assert.equal(broken.save.disabled, true)
  assert.match(broken.feedback.textContent, /session storage is unavailable/)
  broken.review.listeners.click(event()); assert.equal(broken.dialog.open, true)
  const navigation = event(); navigation.target = { tagName: 'A', href: '?ability_page=2', parentNode: broken.document }; broken.document.listeners.click(navigation); assert.equal(navigation.defaultPrevented, true)
  const filter = event(); filter.target = {}; broken.document.listeners.submit(filter); assert.equal(filter.defaultPrevented, true)
  const submit = event(); broken.form.listeners.submit(submit); assert.equal(submit.defaultPrevented, true)
  broken.discard.listeners.click(event()); assert.match(broken.hidden.value, /"demo\/read":"blocked"/); assert.match(broken.feedback.textContent, /Discard failed/)
})

test('failed discard retains the durable draft and it recovers after storage becomes available', () => {
  const storage = new Map()
  let removalFails = true
  const storageApi = { getItem: key => storage.get(key) || null, setItem: (key, value) => storage.set(key, value), removeItem(key) { if (removalFails && !key.endsWith(':probe')) throw new Error('blocked'); storage.delete(key) } }
  const pending = page({ storageApi }); pending.change('blocked'); pending.review.listeners.click(event()); pending.discard.listeners.click(event())
  assert.match(pending.hidden.value, /"demo\/read":"blocked"/)
  assert.equal(pending.ability.value, 'blocked')
  assert.match(pending.feedback.textContent, /Discard failed/)
  removalFails = false
  const reloaded = page({ storageApi })
  assert.match(reloaded.hidden.value, /"demo\/read":"blocked"/)
  assert.equal(reloaded.ability.value, 'blocked')
})
