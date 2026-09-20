import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import vm from 'node:vm'

const source = await readFile(new URL('../../src/Admin/assets/ability-explorer.js', import.meta.url), 'utf8')

function event() {
  return { defaultPrevented: false, preventDefault() { this.defaultPrevented = true }, stopImmediatePropagation() { this.stopped = true } }
}

function control(dataset = {}) {
  return {
    dataset,
    disabled: false,
    checked: true,
    value: '',
    listeners: {},
    addEventListener(type, callback) { this.listeners[type] = callback },
  }
}

function harness({ scope = 'installation-a-network-0-user-7', action = 'https://example.test/wp-admin/admin-post.php', storage = new Map(), narrow = false } = {}) {
  const module = control({ myceliumModule: 'content', myceliumOperation: 'read', myceliumBefore: '1' })
  const payload = control()
  const review = control()
  const dialog = control()
  dialog.open = false
  dialog.showModal = () => { dialog.open = true }
  dialog.close = () => { dialog.open = false }
  const list = control()
  const feedback = control()
  const cancel = control()
  const discard = control()
  const save = control()
  dialog.contains = (target) => [dialog, cancel, discard, save].includes(target)
  const children = []
	const inspector = {
		hidden: true,
		focused: false,
		scrolled: false,
		focus() { this.focused = true },
		scrollIntoView() { this.scrolled = true },
	}
	const workspace = {
		listeners: {},
		classList: { active: false, add() { this.active = true }, remove() { this.active = false } },
		addEventListener(type, callback) { this.listeners[type] = callback },
		querySelectorAll(selector) { return selector === '[data-mycelium-inspector]' ? [inspector] : [] },
		querySelector(selector) { return selector === '[data-mycelium-inspector]:not([hidden])' && !inspector.hidden ? inspector : null },
	}
  const form = {
    // A native form can have this property clobbered by its hidden action input.
    action: { name: 'action', value: 'mycelium_save_permission_changes' },
    listeners: {},
    getAttribute(name) {
      if (name === 'action') return action
      if (name === 'data-mycelium-draft-scope') return scope
      return null
    },
    addEventListener(type, callback) { this.listeners[type] = callback },
    querySelector(selector) {
      return {
        '[name="mycelium_permission_changes"]': payload,
        '[data-mycelium-review]': review,
        '[data-mycelium-review-dialog]': dialog,
        '[data-mycelium-review-list]': list,
        '[data-mycelium-feedback]': feedback,
        '[data-mycelium-cancel-review]': cancel,
        '[data-mycelium-discard]': discard,
        '[data-mycelium-save]': save,
      }[selector] || null
    },
    querySelectorAll(selector) {
      return selector === '[data-mycelium-module], [data-mycelium-ability]' ? [module] : []
    },
  }
  list.children = children
  list.appendChild = (child) => children.push(child)
  const document = {
    listeners: {},
    addEventListener(type, callback) { this.listeners[type] = callback },
    querySelectorAll: (selector) => selector === '[data-mycelium-permission-form]' ? [form] : selector === '[data-mycelium-ability-workspace]' ? [workspace] : [],
		getElementById: (id) => id === 'ability-inspector' ? inspector : null,
    createElement: () => ({ textContent: '', children: [], appendChild(child) { this.children.push(child) } }),
  }
  const requests = []
  let fetchImpl = async () => ({ ok: true, json: async () => ({ success: true }) })
  const window = {
    sessionStorage: {
      getItem: (key) => storage.get(key) || null,
      setItem: (key, value) => storage.set(key, value),
      removeItem: (key) => storage.delete(key),
    },
    FormData: class { constructor(value) { this.form = value } },
    URL,
		matchMedia: () => ({ matches: narrow }),
    location: {
      href: 'https://example.test/wp-admin/admin.php?page=mycelium',
      assign: (url) => { window.location.assigned = url },
      reload: () => { window.location.reloaded = true },
    },
    fetch: (...args) => { requests.push(args); return fetchImpl(...args) },
  }

  vm.runInNewContext(source, { window, document })
  return {
    document, form, module, payload, review, dialog, list, cancel, discard, save, storage, requests, workspace, inspector,
    setFetch: (value) => { fetchImpl = value },
    change: () => form.listeners.change({ target: module }),
    reviewChanges: () => review.listeners.click(event()),
    saveChanges: () => save.listeners.click(event()),
  }
}

test('permission drafts are isolated by the server-provided installation, network, and user scope', () => {
  const storage = new Map()
  const first = harness({ scope: 'installation-a-network-0-user-7', storage })
  first.module.checked = false
  first.change()

  const second = harness({ scope: 'installation-b-network-0-user-7', storage })
  const otherUser = harness({ scope: 'installation-a-network-0-user-8', storage })

  assert.equal(second.module.checked, true)
  assert.equal(otherUser.module.checked, true)
  assert.match(first.payload.value, /"read":"0"/)
  assert.equal(storage.has('mycelium-ability-permission-draft:installation-a-network-0-user-7'), true)
  assert.equal(storage.has('mycelium-ability-permission-draft'), false)
})

test('ability inspector opens beside the table, closes on Escape, and restores opener focus', () => {
  const page = harness()
  let openerFocused = false
  const opener = {
    matches: (selector) => selector === '[data-mycelium-inspect]',
    getAttribute: (name) => name === 'aria-controls' ? 'ability-inspector' : null,
    focus: () => { openerFocused = true },
  }

  page.workspace.listeners.click({ target: opener })
  assert.equal(page.inspector.hidden, false)
  assert.equal(page.inspector.focused, true)
  assert.equal(page.workspace.classList.active, true)

  const escape = event()
  escape.key = 'Escape'
  page.workspace.listeners.keydown(escape)
  assert.equal(escape.defaultPrevented, true)
  assert.equal(page.inspector.hidden, true)
  assert.equal(page.workspace.classList.active, false)
  assert.equal(openerFocused, true)
})

test('a narrow one-column explorer scrolls the selected inspector into view', () => {
  const page = harness({ narrow: true })
  const opener = {
    matches: (selector) => selector === '[data-mycelium-inspect]',
    getAttribute: () => 'ability-inspector',
    focus() {},
  }

  page.workspace.listeners.click({ target: opener })

  assert.equal(page.inspector.scrolled, true)
})

test('permission saving uses the attribute endpoint when a hidden action input clobbers form.action', async () => {
  const page = harness({ action: 'https://example.test/wp-admin/admin-post.php' })
  page.module.checked = false
  page.change()

  await page.saveChanges()

  assert.equal(page.requests.length, 1)
  assert.equal(page.requests[0][0], 'https://example.test/wp-admin/admin-post.php')
})

test('permission saving blocks duplicate submissions and edits until an in-flight request settles', async () => {
  const page = harness()
  page.module.checked = false
  page.change()
  let resolveRequest
  page.setFetch(() => new Promise((resolve) => { resolveRequest = resolve }))

  const firstSave = page.saveChanges()
  const secondSave = page.saveChanges()
  page.module.checked = true
  page.change()

  assert.equal(page.requests.length, 1)
  assert.equal(page.module.disabled, true)
  assert.equal(page.cancel.disabled, true)
  assert.equal(page.discard.disabled, true)
  assert.equal(page.save.disabled, true)
  assert.match(page.payload.value, /"read":"0"/)

  resolveRequest({ ok: false, json: async () => ({ data: { message: 'Save failed' } }) })
  await firstSave
  await secondSave

  assert.equal(page.module.disabled, false)
  assert.equal(page.save.disabled, false)
  assert.match(page.payload.value, /"read":"0"/)
})

test('the review dialog uses human-readable narrowed-policy labels', () => {
  const page = harness()
  page.module.checked = false
  page.change()

  page.reviewChanges()

  assert.equal(page.list.children[0].children[0].textContent, 'content / read: Allowed → Blocked')
})

test('Escape and filter navigation cannot abandon an in-flight permission save', async () => {
  const page = harness()
  page.module.checked = false
  page.change()
  page.reviewChanges()
  let settle
  page.setFetch(() => new Promise(resolve => { settle = resolve }))
  const pending = page.saveChanges()

  const escape = event()
  page.dialog.listeners.cancel(escape)
  if (!escape.defaultPrevented) page.dialog.close()
  assert.equal(page.dialog.open, true)

  const filterSubmit = event()
  filterSubmit.target = { action: 'filter' }
  page.document.listeners.submit(filterSubmit)
  const navigation = event()
  navigation.target = { href: '?ability_page=2' }
  page.document.listeners.click(navigation)
  assert.equal(filterSubmit.defaultPrevented, true)
  assert.equal(navigation.defaultPrevented, true)
  assert.equal(page.requests.length, 1)

  settle({ ok: false, json: async () => ({ data: { message: 'Retry later' } }) })
  await pending
  const afterFailure = event()
  page.document.listeners.submit(afterFailure)
  assert.equal(afterFailure.defaultPrevented, false)
  assert.match(page.payload.value, /"read":"0"/)
})
