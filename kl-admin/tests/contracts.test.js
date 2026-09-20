import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import vm from 'node:vm'
import { createPinia, setActivePinia } from 'pinia'
import * as Vue from 'vue'
import { createRenderer, defineComponent, h, nextTick } from 'vue'
import * as VueRouter from 'vue-router'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import { compileScript, compileTemplate, parse } from 'vue/compiler-sfc'

globalThis.window = {
  abilitiesKL: {
    rest: {
      url: 'https://example.test/wp-json/abilities-kl/v1',
      nonce: 'test-nonce',
    },
  },
}

const { api } = await import('../src/api.js')
const { bulkActionOutcome, useDocumentsStore } = await import('../src/stores/documents.js')
const { useTagsStore } = await import('../src/stores/tags.js')
const { documentScope, CREATABLE_DOCUMENT_TYPES } = await import('../src/utils/documentRecords.js')
const { confirmedPublishResult, documentContextQuery, revisionChangedBy } = await import('../src/utils/documentDetail.js')
const { useSessionsStore } = await import('../src/stores/sessions.js')
const { useObservationsStore } = await import('../src/stores/observations.js')
const { useActivityStore } = await import('../src/stores/activity.js')
const { useBoundaryStore } = await import('../src/stores/boundary.js')
const { observationBulkOutcome } = await import('../src/utils/activity.js')
const { documentReferences, sessionDurationMinutes } = await import('../src/utils/sessionDetail.js')

function jsonResponse(data, headers = {}) {
  return new Response(JSON.stringify(data), {
    status: 200,
    headers: { 'Content-Type': 'application/json', ...headers },
  })
}

function documentDetailAction(source, name, nextSignature, bindings) {
  const start = source.indexOf(`async function ${name}(`)
  const end = source.indexOf(`\n\n${nextSignature}`, start)
  assert.notEqual(start, -1, `${name} action must exist`)
  assert.notEqual(end, -1, `${name} action must end before ${nextSignature}`)
  const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor
  return new AsyncFunction(...Object.keys(bindings), `${source.slice(start, end)}\nreturn ${name}`)(...Object.values(bindings))
}

function viewAction(source, name, nextSignature, bindings) {
  const start = source.indexOf(`function ${name}(`)
  const end = source.indexOf(`\n\n${nextSignature}`, start)
  assert.notEqual(start, -1, `${name} action must exist`)
  assert.notEqual(end, -1, `${name} action must end before ${nextSignature}`)
  return new Function(...Object.keys(bindings), `${source.slice(start, end)}\nreturn ${name}`)(...Object.values(bindings))
}

function deferred() {
  let resolve
  let reject
  const promise = new Promise((resolvePromise, rejectPromise) => {
    resolve = resolvePromise
    reject = rejectPromise
  })
  return { promise, resolve, reject }
}

async function assertLatestRequestWins({ store, action, first, second, queryKey }) {
  const requests = []
  globalThis.fetch = (url) => {
    const response = deferred()
    requests.push({ url, ...response })
    return response.promise
  }

  first()
  const stale = store[action]()
  second()
  const current = store[action]()
  assert.equal(requests.length, 2)
  assert.equal(new URL(requests[0].url).searchParams.get(queryKey), '21')
  assert.equal(new URL(requests[1].url).searchParams.get(queryKey), '66')

  requests[1].resolve(jsonResponse([{ id: 66 }], { 'X-WP-Total': '66' }))
  await current
  assert.deepEqual(store.items, [{ id: 66 }])
  assert.equal(store.total, 66)
  assert.equal(store.loading, false)
  assert.equal(store.error, '')

  requests[0].resolve(jsonResponse([{ id: 21 }], { 'X-WP-Total': '21' }))
  await stale
  assert.deepEqual(store.items, [{ id: 66 }])
  assert.equal(store.total, 66)
  assert.equal(store.loading, false)
  assert.equal(store.error, '')
}

test('collection totals come from WordPress response headers', async () => {
  let requestedUrl = ''
  globalThis.fetch = async (url) => {
    requestedUrl = url
    return jsonResponse([{ id: 7 }], {
      'X-WP-Total': '47',
      'X-WP-TotalPages': '3',
    })
  }

  const result = await api.getCollection('documents', { page: 2, per_page: 20 })

  assert.equal(requestedUrl, 'https://example.test/wp-json/abilities-kl/v1/documents?page=2&per_page=20')
  assert.deepEqual(result.items, [{ id: 7 }])
  assert.equal(result.total, 47)
  assert.equal(result.totalPages, 3)
})

test('sessions map date ranges to the existing since contract and retain independent pagination', async () => {
  setActivePinia(createPinia())
  const store = useSessionsStore()
  store.filters.date_range = '7'
  store.filters.document_id = 21
  store.page = 2
  let requestedUrl = ''
  globalThis.fetch = async (url) => {
    requestedUrl = url
    return jsonResponse([{ id: 31, session_id: 'session-31' }], { 'X-WP-Total': '26' })
  }
  await store.fetchSessions()
  const query = new URL(requestedUrl).searchParams
  assert.equal(query.get('page'), '2')
  assert.equal(query.get('document_id'), '21')
  assert.match(query.get('since'), /^\d{4}-\d{2}-\d{2} /)
  assert.equal(store.total, 26)
})

test('findings sends status=all explicitly and preserves partial bulk failures', async () => {
  setActivePinia(createPinia())
  const store = useObservationsStore()
  store.filters.status = 'all'
  store.filters.document_id = 21
  let requestedUrl = ''
  globalThis.fetch = async (url) => {
    requestedUrl = url
    return jsonResponse([], { 'X-WP-Total': '26' })
  }
  await store.fetchObservations()
  const query = new URL(requestedUrl).searchParams
  assert.equal(query.get('status'), 'all')
  assert.equal(query.get('document_id'), '21')
  assert.deepEqual(observationBulkOutcome([1, 2, 3], { processed: 2, errors: [{ id: 2, error: 'Locked' }] }), {
    processed: 2,
    errors: [{ id: 2, error: 'Locked' }],
    confirmedIds: [1, 3],
    retainedIds: [2],
  })
})

test('latest feed response wins for sessions, findings, activity, and boundary feeds', async () => {
  setActivePinia(createPinia())
  const sessions = useSessionsStore()
  await assertLatestRequestWins({
    store: sessions,
    action: 'fetchSessions',
    first: () => { sessions.filters.document_id = 21 },
    second: () => { sessions.filters.document_id = 66 },
    queryKey: 'document_id',
  })

  const observations = useObservationsStore()
  await assertLatestRequestWins({
    store: observations,
    action: 'fetchObservations',
    first: () => { observations.filters.document_id = 21 },
    second: () => { observations.filters.document_id = 66 },
    queryKey: 'document_id',
  })

  const activity = useActivityStore()
  await assertLatestRequestWins({
    store: activity,
    action: 'fetchActivity',
    first: () => { activity.filters.user_id = 21 },
    second: () => { activity.filters.user_id = 66 },
    queryKey: 'user_id',
  })

  const boundary = useBoundaryStore()
  await assertLatestRequestWins({
    store: boundary,
    action: 'fetchBoundary',
    first: () => { boundary.filters.session_id = 21 },
    second: () => { boundary.filters.session_id = 66 },
    queryKey: 'session_id',
  })
})

test('a malformed bulk response retains every unconfirmed finding', () => {
  assert.deepEqual(observationBulkOutcome([1, 2], { processed: 1, errors: [] }), {
    processed: 1,
    errors: [{ id: 'selection', error: 'The bulk response did not identify every changed finding. Reload before retrying.' }],
    confirmedIds: [],
    retainedIds: [1, 2],
  })
})

test('finding resolve captures its submitted target and blocks overlapping writes', async () => {
  const source = await readFile(new URL('../src/views/Observations.vue', import.meta.url), 'utf8')
  const resolveTarget = { value: { id: 'A', description: 'Finding A' } }
  const resolveNote = { value: 'Note A' }
  const mutationPending = { value: false }
  const resolveError = { value: '' }
  const store = { items: [{ id: 'A', status: 'open' }, { id: 'B', status: 'open' }], resolveObservation: null }
  const request = deferred()
  const writes = []
  store.resolveObservation = async (...args) => {
    writes.push(args)
    return request.promise
  }
  const applyLocalMutation = (ids, action, note) => {
    store.items = store.items.map((item) => ids.includes(item.id) ? { ...item, status: action === 'resolve' ? 'resolved' : item.status, resolution_note: note } : item)
  }
  const showResolve = { value: true }
  const relationshipGeneration = { value: 0 }
  const confirmResolve = await documentDetailAction(source, 'confirmResolve', 'function closeResolveAfterSuccess', {
    resolveTarget, resolveNote, mutationPending, resolveError, clearActionFeedback: () => {}, store, applyLocalMutation,
    mutationCanApply: (generation) => generation === relationshipGeneration.value,
    closeResolveAfterSuccess: () => { showResolve.value = false }, refreshAfterMutation: async () => {}, relationshipGeneration,
  })

  const first = confirmResolve()
  resolveTarget.value = { id: 'B', description: 'Finding B' }
  resolveNote.value = 'Note B'
  const overlapping = confirmResolve()
  assert.equal(writes.length, 1)
  assert.deepEqual(writes[0], ['A', 'Note A'])

  request.resolve({ id: 'A', status: 'resolved' })
  await Promise.all([first, overlapping])
  assert.equal(store.items.find((item) => item.id === 'A').status, 'resolved')
  assert.equal(store.items.find((item) => item.id === 'B').status, 'open')
  assert.equal(showResolve.value, false)
  assert.equal(mutationPending.value, false)
})

test('finding bulk action blocks overlapping writes and retains confirmed partial results', async () => {
  const source = await readFile(new URL('../src/views/Observations.vue', import.meta.url), 'utf8')
  const request = deferred()
  const writes = []
  const store = {
    bulkAction: async (...args) => {
      writes.push(args)
      return request.promise
    },
  }
  const mutationPending = { value: false }
  const selectedIds = { value: [7, 9] }
  const bulkErrors = { value: [] }
  const bulkProcessed = { value: null }
  const bulkRequestError = { value: '' }
  const relationshipGeneration = { value: 0 }
  const mutated = []
  const bulk = await documentDetailAction(source, 'bulk', 'async function refreshAfterMutation', {
    mutationPending, selectedIds, clearActionFeedback: () => { bulkErrors.value = []; bulkProcessed.value = null; bulkRequestError.value = '' },
    store, observationBulkOutcome, applyLocalMutation: (ids, action) => mutated.push({ ids, action }), bulkProcessed, bulkErrors, bulkRequestError,
    mutationCanApply: (generation) => generation === relationshipGeneration.value, refreshAfterMutation: async () => {}, relationshipGeneration,
  })

  const first = bulk('resolve')
  const overlapping = bulk('defer')
  assert.deepEqual(writes, [['resolve', [7, 9]]])
  request.resolve({ processed: 1, errors: [{ id: 9, error: 'Locked' }] })
  await Promise.all([first, overlapping])
  assert.deepEqual(mutated, [{ ids: [7], action: 'resolve' }])
  assert.equal(bulkProcessed.value, 1)
  assert.deepEqual(selectedIds.value, [9])
  assert.equal(mutationPending.value, false)
})

test('finding relationship routes reset unrelated filters, retain all linked statuses, and reject malformed links', async () => {
  const source = await readFile(new URL('../src/views/Observations.vue', import.meta.url), 'utf8')
  const route = { query: { session_id: 'session-66' } }
  const relationshipError = { value: '' }
  const store = { filters: { status: 'open', category: 'security', severity: 'action_needed', document_id: 21, session_id: '' } }
  const syncRouteFilters = viewAction(source, 'syncRouteFilters', 'function validStatus', {
    route, relationshipError, store, validStatus: (status) => ['all', 'open', 'resolved', 'deferred', 'wont_fix'].includes(status) ? status : 'open',
    validSeverity: (severity) => ['action_needed', 'attention', 'info'].includes(severity) ? severity : '',
  })

  assert.equal(syncRouteFilters(), true)
  assert.deepEqual(store.filters, { status: 'all', category: '', severity: '', document_id: '', session_id: 'session-66' })

  route.query = { document_id: '21' }
  store.filters.category = 'technical'
  store.filters.severity = 'info'
  assert.equal(syncRouteFilters(), true)
  assert.deepEqual(store.filters, { status: 'all', category: '', severity: '', document_id: 21, session_id: '' })

  route.query = { session_id: ['session-66'] }
  assert.equal(syncRouteFilters(), false)
  assert.match(relationshipError.value, /invalid/)
  assert.equal(store.filters.document_id, '')
  assert.equal(store.filters.session_id, '')

  route.query = { session_id: '0' }
  assert.equal(syncRouteFilters(), false)
  assert.match(relationshipError.value, /invalid/)
})

test('invalid relationship routes invalidate pending finding reads and clear stale actionable state', async () => {
  setActivePinia(createPinia())
  const store = useObservationsStore()
  store.items = [{ id: 21, status: 'open' }]
  store.total = 1
  const request = deferred()
  globalThis.fetch = () => request.promise
  const pending = store.fetchObservations()
  store.invalidateReads()
  request.resolve(jsonResponse([{ id: 66, status: 'open' }], { 'X-WP-Total': '1' }))
  await pending
  assert.deepEqual(store.items, [])
  assert.equal(store.total, 0)
  assert.equal(store.loading, false)
  assert.equal(store.error, '')

  const source = await readFile(new URL('../src/views/Observations.vue', import.meta.url), 'utf8')
  assert.match(source, /function invalidateInvalidRelationship\(\)[\s\S]*?selectedIds\.value = \[\]/)
  assert.match(source, /function invalidateInvalidRelationship\(\)[\s\S]*?expandedId\.value = null/)
})

test('deferred finding mutations do not affect an invalid or replacement relationship', async () => {
  const source = await readFile(new URL('../src/views/Observations.vue', import.meta.url), 'utf8')
  const makeState = () => {
    setActivePinia(createPinia())
    const store = useObservationsStore()
    store.items = [{ id: 7, status: 'open' }, { id: 9, status: 'open' }]
    store.fetchObservations = async () => { throw new Error('a stale relationship must not refresh') }
    return {
      store,
      selectedIds: { value: [7, 9] }, expandedId: { value: 7 }, showResolve: { value: true },
      resolveTarget: { value: { id: 7, description: 'Finding 7' } }, resolveNote: { value: 'Resolved' }, resolveError: { value: '' },
      mutationPending: { value: false }, bulkErrors: { value: [] }, bulkProcessed: { value: null }, bulkRequestError: { value: '' },
      relationshipError: { value: '' }, relationshipGeneration: { value: 4 }, localMutations: [], refreshes: 0,
    }
  }

  const invalidSuccess = makeState()
  const successWrite = deferred()
  invalidSuccess.store.resolveObservation = () => successWrite.promise
  const invalidate = viewAction(source, 'invalidateInvalidRelationship', 'watch', invalidSuccess)
  const confirmResolve = await documentDetailAction(source, 'confirmResolve', 'function closeResolveAfterSuccess', {
    ...invalidSuccess,
    clearActionFeedback: () => {},
    mutationCanApply: (generation) => generation === invalidSuccess.relationshipGeneration.value && !invalidSuccess.relationshipError.value,
    applyLocalMutation: (...args) => invalidSuccess.localMutations.push(args),
    closeResolveAfterSuccess: () => { invalidSuccess.showResolve.value = false },
    refreshAfterMutation: async () => { invalidSuccess.refreshes += 1 },
  })
  const pendingSuccess = confirmResolve()
  invalidSuccess.relationshipGeneration.value += 1
  invalidSuccess.relationshipError.value = 'Invalid relationship'
  invalidate()
  successWrite.resolve({ id: 7, status: 'resolved' })
  await pendingSuccess
  assert.deepEqual(invalidSuccess.localMutations, [])
  assert.equal(invalidSuccess.refreshes, 0)
  assert.deepEqual(invalidSuccess.selectedIds.value, [])
  assert.equal(invalidSuccess.showResolve.value, false)
  assert.equal(invalidSuccess.resolveTarget.value, null)

  const replacementFailure = makeState()
  const failedWrite = deferred()
  replacementFailure.store.resolveObservation = () => failedWrite.promise
  const failedResolve = await documentDetailAction(source, 'confirmResolve', 'function closeResolveAfterSuccess', {
    ...replacementFailure,
    clearActionFeedback: () => {},
    mutationCanApply: (generation) => generation === replacementFailure.relationshipGeneration.value && !replacementFailure.relationshipError.value,
    applyLocalMutation: (...args) => replacementFailure.localMutations.push(args),
    closeResolveAfterSuccess: () => { replacementFailure.showResolve.value = false },
    refreshAfterMutation: async () => { replacementFailure.refreshes += 1 },
  })
  const pendingFailure = failedResolve()
  replacementFailure.relationshipGeneration.value += 1
  const invalidateReplacement = viewAction(source, 'invalidateInvalidRelationship', 'watch', replacementFailure)
  invalidateReplacement()
  failedWrite.reject(new Error('Write rejected'))
  await pendingFailure
  assert.equal(replacementFailure.resolveError.value, '')
  assert.equal(replacementFailure.showResolve.value, false)
  assert.equal(replacementFailure.resolveTarget.value, null)

  for (const replacement of [false, true]) {
    const state = makeState()
    const partialWrite = deferred()
    state.store.bulkAction = () => partialWrite.promise
    const bulk = await documentDetailAction(source, 'bulk', 'async function refreshAfterMutation', {
      ...state,
      clearActionFeedback: () => {}, observationBulkOutcome,
      mutationCanApply: (generation) => generation === state.relationshipGeneration.value && !state.relationshipError.value,
      applyLocalMutation: (...args) => state.localMutations.push(args),
      refreshAfterMutation: async () => { state.refreshes += 1 },
    })
    const pendingBulk = bulk('resolve')
    state.relationshipGeneration.value += 1
    if (!replacement) state.relationshipError.value = 'Invalid relationship'
    const invalidateState = viewAction(source, 'invalidateInvalidRelationship', 'watch', state)
    invalidateState()
    partialWrite.resolve({ processed: 1, errors: [{ id: 9, error: 'Locked' }] })
    await pendingBulk
    assert.deepEqual(state.localMutations, [])
    assert.equal(state.refreshes, 0)
    assert.equal(state.bulkProcessed.value, null)
    assert.deepEqual(state.selectedIds.value, [])
    assert.deepEqual(state.bulkErrors.value, [])
  }
})

function hostText(node) {
  if (node.type === '#text') return node.text
  return node.children.map(hostText).join('')
}

function hostNodes(node, predicate, found = []) {
  if (predicate(node)) found.push(node)
  for (const child of node.children || []) hostNodes(child, predicate, found)
  return found
}

function hostAncestorHasClass(node, className) {
  for (let current = node.parent; current; current = current.parent) {
    if (String(current.props?.class || '').split(' ').includes(className)) return true
  }
  return false
}

function clickHostNode(node, event = {}) {
  const handler = node.props.onClick || node.props.onChange
  assert.ok(handler, `Expected ${node.type} to have an event handler`)
  for (const callback of Array.isArray(handler) ? handler : [handler]) callback(event)
}

function insertHostNode(child, parent, anchor = null) {
  child.parent = parent
  const position = anchor ? parent.children.indexOf(anchor) : -1
  if (position === -1) parent.children.push(child)
  else parent.children.splice(position, 0, child)
}

const hostRenderer = createRenderer({
  createElement: (type) => ({
    type,
    tagName: type.toUpperCase(),
    props: {},
    children: [],
    parent: null,
    options: [],
    selectedIndex: -1,
    addEventListener: () => {},
    removeEventListener: () => {},
    setAttribute: () => {},
    removeAttribute: () => {},
  }),
  createText: (text) => ({ type: '#text', text, children: [], parent: null }),
  createComment: (text) => ({ type: '#comment', text, children: [], parent: null }),
  setText: (node, text) => { node.text = text },
  setElementText: (node, text) => { node.children = [{ type: '#text', text, children: [], parent: node }] },
  parentNode: (node) => node.parent,
  nextSibling: (node) => node.parent?.children[node.parent.children.indexOf(node) + 1] || null,
  insert: insertHostNode,
  remove: (child) => {
    if (!child.parent) return
    child.parent.children.splice(child.parent.children.indexOf(child), 1)
    child.parent = null
  },
  patchProp: (node, key, _previous, value) => {
    if (value == null) delete node.props[key]
    else node.props[key] = value
  },
  setScopeId: () => {},
  cloneNode: (node) => ({ ...node, props: { ...node.props }, children: [...node.children] }),
  insertStaticContent: (content, parent, anchor) => {
    const node = { type: '#static', text: content, props: {}, children: [], parent: null }
    insertHostNode(node, parent, anchor)
    return [node, node]
  },
})

async function flushView() {
  for (let pass = 0; pass < 8; pass += 1) await Promise.resolve()
  await new Promise((resolve) => setImmediate(resolve))
  await nextTick()
}

test('Findings router teardown invalidates single and bulk mutations before an invalid remount', async () => {
  const source = await readFile(new URL('../src/views/Observations.vue', import.meta.url), 'utf8')
  const { descriptor } = parse(source, { filename: 'Observations.vue' })
  const script = compileScript(descriptor, { id: 'observations-router-test' })
  const template = compileTemplate({
    source: descriptor.template.content,
    filename: 'Observations.vue',
    id: 'observations-router-test',
    compilerOptions: { mode: 'function', bindingMetadata: script.bindings },
  })
  assert.deepEqual(template.errors, [])
  const render = new Function('Vue', template.code)(Vue)
  const componentSource = script.content
    .replace(/import\s+\{([^}]+)\}\s+from\s+['"]vue['"]/, 'const {$1} = Vue')
    .replace(/import\s+\{([^}]+)\}\s+from\s+['"]vue-router['"]/, 'const {$1} = VueRouter')
    .replace(/import\s+\{\s*useObservationsStore\s*\}\s+from\s+['"][^'"]+['"]/, 'const { useObservationsStore } = stores')
    .replace(/import\s+\{\s*observationBulkOutcome\s*\}\s+from\s+['"][^'"]+['"]/, 'const { observationBulkOutcome } = activity')
    .replace(/import\s+Pagination\s+from\s+['"][^'"]+['"]/, '')
    .replace('export default', 'return')
  const Observations = new Function('Vue', 'VueRouter', 'stores', 'activity', 'Pagination', componentSource)(
    Vue,
    VueRouter,
    { useObservationsStore },
    { observationBulkOutcome },
    defineComponent({ render: () => null }),
  )
  Observations.render = render
  const Away = defineComponent({ render: () => h('main', 'Away') })
  const ElButton = defineComponent({
    inheritAttrs: false,
    setup: (_props, { attrs, slots }) => () => h('button', attrs, slots.default?.()),
  })
  const ElDialog = defineComponent({
    inheritAttrs: false,
    props: { modelValue: Boolean },
    setup: (props, { attrs, slots }) => () => props.modelValue
      ? h('section', { ...attrs, role: 'dialog' }, [slots.default?.(), slots.footer?.()])
      : null,
  })
  const ElInput = defineComponent({
    inheritAttrs: false,
    setup: (_props, { attrs }) => () => h('textarea', attrs),
  })

  async function mountFindings() {
    const pinia = createPinia()
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/observations', component: Observations },
        { path: '/documents', component: Away },
      ],
    })
    await router.push('/observations?session_id=old')
    const container = { type: 'root', props: {}, children: [], parent: null }
    const app = hostRenderer.createApp(defineComponent({ render: () => h(RouterView) }))
    app.use(pinia)
    app.use(router)
    app.component('el-button', ElButton)
    app.component('el-dialog', ElDialog)
    app.component('el-input', ElInput)
    app.directive('loading', {})
    app.mount(container)
    await router.isReady()
    await flushView()
    return { app, container, pinia, router }
  }

  async function runMutation(kind) {
    const requests = []
    globalThis.fetch = (url, options = {}) => {
      const request = deferred()
      requests.push({ url: String(url), options, ...request })
      return request.promise
    }
    const mounted = await mountFindings()
    assert.equal(requests.length, 1, `${kind} starts from the linked Findings read`)
    requests[0].resolve(jsonResponse([{ id: 7, status: 'open', description: 'Finding 7' }], { 'X-WP-Total': '1' }))
    await flushView()

    if (kind === 'bulk') {
      const checkbox = hostNodes(mounted.container, (node) => node.type === 'input' && node.props['aria-label'] === 'Select finding 7')[0]
      clickHostNode(checkbox, { target: { checked: true } })
      await flushView()
      clickHostNode(hostNodes(mounted.container, (node) => node.type === 'button' && hostText(node) === 'Resolve' && hostAncestorHasClass(node, 'kl-bulk-bar'))[0])
    } else {
      const actionButtons = hostNodes(mounted.container, (node) => node.type === 'button' && hostText(node) === 'Resolve' && !hostAncestorHasClass(node, 'kl-bulk-bar'))
      assert.ok(actionButtons.length, hostNodes(mounted.container, (node) => node.type === 'button').map(hostText).join(', '))
      clickHostNode(actionButtons[0])
      await flushView()
      const resolveButtons = hostNodes(mounted.container, (node) => node.type === 'button' && hostText(node) === 'Resolve' && !hostAncestorHasClass(node, 'kl-bulk-bar'))
      clickHostNode(resolveButtons.at(-1))
    }
    await flushView()
    assert.equal(requests.length, 2, `${kind} starts exactly one mutation`)

    await mounted.router.push('/documents')
    await flushView()
    await mounted.router.push('/observations?session_id=0')
    await flushView()
    assert.match(hostText(mounted.container), /invalid/)

    if (kind === 'failure') requests[1].reject(new Error('Write rejected'))
    else if (kind === 'bulk') requests[1].resolve(jsonResponse({ processed: 1, errors: [{ id: 7, error: 'Locked' }] }))
    else requests[1].resolve(jsonResponse({ id: 7, status: 'resolved' }))
    await flushView()

    const store = useObservationsStore(mounted.pinia)
    assert.equal(requests.length, 2, `${kind} cannot refresh the invalid replacement route`)
    assert.deepEqual(store.items, [])
    mounted.app.unmount()
  }

  await runMutation('success')
  await runMutation('failure')
  await runMutation('bulk')

  const requests = []
  globalThis.fetch = (url, options = {}) => {
    const request = deferred()
    requests.push({ url: String(url), options, ...request })
    return request.promise
  }
  const mounted = await mountFindings()
  requests[0].resolve(jsonResponse([{ id: 7, status: 'open', description: 'Finding 7' }], { 'X-WP-Total': '1' }))
  await flushView()
  clickHostNode(hostNodes(mounted.container, (node) => node.type === 'button' && hostText(node) === 'Resolve' && !hostAncestorHasClass(node, 'kl-bulk-bar'))[0])
  await flushView()
  clickHostNode(hostNodes(mounted.container, (node) => node.type === 'button' && hostText(node) === 'Resolve' && !hostAncestorHasClass(node, 'kl-bulk-bar')).at(-1))
  await flushView()
  requests[1].resolve(jsonResponse({ id: 7, status: 'resolved' }))
  await flushView()
  assert.equal(requests.length, 3, 'the active view starts its confirmed-save refresh')

  await mounted.router.push('/documents')
  await flushView()
  await mounted.router.push('/observations?session_id=0')
  await flushView()
  requests[2].resolve(jsonResponse([{ id: 99, status: 'open' }], { 'X-WP-Total': '1' }))
  await flushView()
  assert.equal(requests.length, 3, 'the deferred refresh cannot repopulate the invalid replacement view')
  assert.deepEqual(useObservationsStore(mounted.pinia).items, [])
  mounted.app.unmount()
})

test('malformed work-history document relationships do not fall back to an unfiltered collection', async () => {
  const source = await readFile(new URL('../src/views/Sessions.vue', import.meta.url), 'utf8')
  const route = { query: { document_id: 'invalid' } }
  const relationshipError = { value: '' }
  let reads = 0
  const store = { filters: { document_id: 21, agent_type: 'publisher', date_range: '7' }, page: 3, setPage() {}, fetchSessions: async () => { reads += 1 } }
  const syncRouteFilters = viewAction(source, 'syncRouteFilters', 'function selectedSessionId', { route, relationshipError, store })

  assert.equal(syncRouteFilters(), false)
  assert.equal(store.filters.document_id, '')
  assert.match(relationshipError.value, /no unfiltered work history/)

  route.query = { document_id: '21' }
  assert.equal(syncRouteFilters(), true)
  assert.equal(store.filters.document_id, 21)
  assert.equal(store.filters.agent_type, '')
  assert.equal(store.filters.date_range, '')

  route.query = { document_id: 'invalid' }
  assert.equal(syncRouteFilters(), false)
  const load = viewAction(source, 'load', 'async function loadFocusedSession', { relationshipError, store })
  const applyFilters = viewAction(source, 'applyFilters', 'function changePage', { store, load })
  const changePage = viewAction(source, 'changePage', 'function toggleExpand', { store, load })
  await load()
  applyFilters()
  changePage(2)
  assert.equal(reads, 0)
})

test('combined timeline ignores stale rows, totals, errors, and loading transitions', async () => {
  const source = await readFile(new URL('../src/views/Activity.vue', import.meta.url), 'utf8')
  const requests = []
  const api = {
    getCollection: (_path, params) => {
      const request = deferred()
      requests.push({ params, ...request })
      return request.promise
    },
  }
  const timelineItems = { value: [{ id: 'confirmed' }] }
  const timelineTotal = { value: 1 }
  const timelinePage = { value: 2 }
  const timelinePerPage = { value: 20 }
  const timelineLoading = { value: false }
  const timelineError = { value: 'previous failure' }
  const fetchTimeline = await documentDetailAction(source, 'fetchTimeline', 'function onViewChange', {
    timelineRequest: 0, timelineLoading, timelineError, timelinePage, timelinePerPage, api, timelineItems, timelineTotal,
  })

  const stale = fetchTimeline()
  timelinePage.value = 3
  const current = fetchTimeline()
  assert.deepEqual(requests.map((request) => request.params.page), [2, 3])
  requests[1].resolve({ items: [{ id: 3 }], total: 30 })
  await current
  assert.deepEqual(timelineItems.value, [{ id: 3 }])
  assert.equal(timelineTotal.value, 30)
  assert.equal(timelineError.value, '')
  assert.equal(timelineLoading.value, false)

  requests[0].reject(new Error('stale failure'))
  await stale
  assert.deepEqual(timelineItems.value, [{ id: 3 }])
  assert.equal(timelineTotal.value, 30)
  assert.equal(timelineError.value, '')
  assert.equal(timelineLoading.value, false)

  timelinePage.value = 4
  const oldSuccess = fetchTimeline()
  timelinePage.value = 5
  const currentFailure = fetchTimeline()
  requests[3].reject(new Error('current failure'))
  await currentFailure
  requests[2].resolve({ items: [{ id: 4 }], total: 40 })
  await oldSuccess
  assert.deepEqual(timelineItems.value, [{ id: 3 }])
  assert.equal(timelineTotal.value, 30)
  assert.equal(timelineError.value, 'current failure')
  assert.equal(timelineLoading.value, false)
})

test('session details preserve legacy evidence safely and derive duration from timestamps', () => {
  assert.deepEqual(documentReferences([21, { id: 66, title: 'Synthetic legacy document title' }, 'Synthetic primitive reference', 0]), [
    { id: 21, label: '#21', key: '21-0' },
    { id: 66, label: 'Synthetic legacy document title', key: '66-1' },
    { id: null, label: 'Synthetic primitive reference', key: 'reference-2' },
    { id: null, label: '0', key: 'reference-3' },
  ])
  assert.equal(sessionDurationMinutes({ started_at: '2026-09-19 10:00:00', ended_at: '2026-09-19 10:02:00' }), 2)
  assert.equal(sessionDurationMinutes({ duration_minutes: null }), null)
  assert.equal(sessionDurationMinutes({ duration_minutes: '' }), null)
  assert.equal(sessionDurationMinutes({ duration_minutes: 0 }), 0)
  assert.equal(sessionDurationMinutes({ duration_minutes: null, started_at: '2026-09-19 10:00:00', ended_at: '2026-09-19 10:02:00' }), 2)
  assert.equal(sessionDurationMinutes({ duration_minutes: 3, started_at: '2026-09-19 10:00:00', ended_at: '2026-09-19 10:02:00' }), 3)
})

test('activity and boundary read failures remain failures instead of empty successful feeds', async () => {
  setActivePinia(createPinia())
  globalThis.fetch = async () => new Response('Service unavailable', { status: 503 })
  const activity = useActivityStore()
  activity.items = [{ id: 1 }]
  await assert.rejects(() => activity.fetchActivity(), /Service unavailable/)
  assert.equal(activity.error, 'Service unavailable')
  assert.deepEqual(activity.items, [{ id: 1 }])
  const boundary = useBoundaryStore()
  boundary.items = [{ id: 2 }]
  await assert.rejects(() => boundary.fetchBoundary(), /Service unavailable/)
  assert.equal(boundary.error, 'Service unavailable')
  assert.deepEqual(boundary.items, [{ id: 2 }])
})

test('activity navigation keeps its existing source modes in the activity screen and provides its concise context row', async () => {
	const nav = await readFile(new URL('../src/components/AppNav.vue', import.meta.url), 'utf8')
	const activity = await readFile(new URL('../src/views/Activity.vue', import.meta.url), 'utf8')
	const sessions = await readFile(new URL('../src/views/Sessions.vue', import.meta.url), 'utf8')
	const observations = await readFile(new URL('../src/views/Observations.vue', import.meta.url), 'utf8')
	assert.match(nav, /label: 'Work history'/)
	assert.match(nav, /label: 'Findings'/)
	assert.match(nav, /label: 'Ability events'/)
	assert.match(activity, /'activity', 'boundary', 'both'/)
  assert.match(sessions, /route\.query\.document_id/)
  assert.match(observations, /route\.query\.document_id/)
  assert.match(observations, /status.*all/)
})

test('dashboard composition and modified activity filters have explicit context and accessible names', async () => {
  const nav = await readFile(new URL('../src/components/AppNav.vue', import.meta.url), 'utf8')
  const dashboard = await readFile(new URL('../src/views/Dashboard.vue', import.meta.url), 'utf8')
  const sessions = await readFile(new URL('../src/views/Sessions.vue', import.meta.url), 'utf8')
  const observations = await readFile(new URL('../src/views/Observations.vue', import.meta.url), 'utf8')
  const activity = await readFile(new URL('../src/views/Activity.vue', import.meta.url), 'utf8')
	assert.match(nav, /if \(isDashboard\.value\) return \[\]/)
	assert.match(nav, /Settings navigation/)
	assert.match(dashboard, /<h1 class="kl-page-title">Dashboard<\/h1>/)
	assert.match(dashboard, /Continue your work and see what needs attention\./)
	assert.match(dashboard, /Continue working/)
	assert.match(dashboard, /Your knowledge library/)
	assert.match(dashboard, /Open library/)
	assert.match(dashboard, /About this site/)
	assert.match(dashboard, /Connected clients/)
	assert.match(dashboard, /priorityFindings/)
	assert.match(dashboard, /Recent work data is unavailable/)
	assert.match(dashboard, /-webkit-line-clamp: 2/)
	assert.match(dashboard, /Needs attention/)
	assert.match(dashboard, /Administration/)
  assert.match(sessions, /aria-label="Filter work history by agent type"/)
  assert.match(observations, /aria-label="Filter findings by severity"/)
  assert.match(activity, /aria-label="Filter boundary events by session ID"/)
})

test('Dashboard retains older actionable findings beyond its five recent informational records', async () => {
  const source = await readFile(new URL('../src/views/Dashboard.vue', import.meta.url), 'utf8')
  const { descriptor } = parse(source, { filename: 'Dashboard.vue' })
  const script = compileScript(descriptor, { id: 'dashboard-attention-test' })
  const template = compileTemplate({
    source: descriptor.template.content, filename: 'Dashboard.vue', id: 'dashboard-attention-test',
    compilerOptions: { mode: 'function', bindingMetadata: script.bindings },
  })
  assert.deepEqual(template.errors, [])
  const componentSource = script.content
    .replace(/import\s+\{([^}]+)\}\s+from\s+['"]vue['"]/, 'const {$1} = Vue')
    .replace(/import\s+\{\s*api\s*\}\s+from\s+['"][^'"]+['"]/, 'const { api } = dependencies')
    .replace('export default', 'return')
  const Dashboard = new Function('Vue', 'dependencies', componentSource)(Vue, {
    api: { get: async () => ({
      sessions: { recent: [] },
      observations: {
        open: 6, by_severity: { info: 5, action_needed: 1 },
        recent: Array.from({ length: 5 }, (_, index) => ({ id: index + 1, severity: 'info', session_id: 'recent-session' })),
      },
    }) },
  })
  Dashboard.render = new Function('Vue', template.code)(Vue)
  const router = createRouter({
    history: createMemoryHistory(),
    routes: ['dashboard', 'observations', 'documents', 'sessions', 'agent-resources'].map(name => ({ path: `/${name}`, name, component: Dashboard })),
  })
  await router.push('/dashboard')
  const container = { type: 'root', props: {}, children: [], parent: null }
  const app = hostRenderer.createApp(Dashboard)
  app.use(router)
  app.directive('loading', {})
  app.mount(container)
  try {
    await flushView()
    assert.match(hostText(container), /1 finding needs action/)
    const links = hostNodes(container, node => node.type === 'a')
    const urgent = links.find(node => hostText(node) === '1 finding needs action')
    assert.match(urgent.props.href, /status=open/)
    assert.match(urgent.props.href, /severity=action_needed/)
    assert.doesNotMatch(urgent.props.href, /session_id/)
    const allOpen = links.find(node => hostText(node).startsWith('View all open findings'))
    assert.equal(allOpen.props.href, '/observations?status=open')
  } finally {
    app.unmount()
  }
})

test('WordPress JSON errors expose their human message and retain typed details', async () => {
  globalThis.fetch = async () => new Response(JSON.stringify({
    code: 'duplicate_slug',
    message: 'A document with this slug already exists.',
    data: { status: 409, slug: 'already-used' },
  }), {
    status: 409,
    headers: { 'Content-Type': 'application/json' },
  })

  await assert.rejects(
    () => api.post('documents', { title: 'Duplicate' }),
    (error) => {
      assert.equal(error.message, 'A document with this slug already exists.')
      assert.equal(error.status, 409)
      assert.equal(error.code, 'duplicate_slug')
      assert.deepEqual(error.data, { status: 409, slug: 'already-used' })
      return true
    },
  )
})

test('plain-text transport errors remain readable fallbacks', async () => {
  globalThis.fetch = async () => new Response('Gateway unavailable', { status: 502 })

  await assert.rejects(() => api.get('documents/12'), /Gateway unavailable/)
})

test('document store keeps header totals and sends the sorting contract', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  store.orderBy = 'title'
  store.order = 'asc'

  let requestedUrl = ''
  globalThis.fetch = async (url) => {
    requestedUrl = url
    return jsonResponse([{ id: 9, title: 'Alpha' }], {
      'X-WP-Total': '31',
      'X-WP-TotalPages': '2',
    })
  }

  await store.fetchDocuments()

  assert.equal(store.total, 31)
  assert.equal(store.items[0].title, 'Alpha')
  assert.match(requestedUrl, /order_by=title/)
  assert.match(requestedUrl, /order=asc/)
})

test('revision restore calls the dedicated restore operation', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  let request = null

  globalThis.fetch = async (url, options) => {
    request = { url, options }
    return jsonResponse({ id: 12, version: 5 })
  }

  const restored = await store.restoreRevision(12, 3, 4)

  assert.equal(request.url, 'https://example.test/wp-json/abilities-kl/v1/documents/12/restore/3')
	assert.equal(request.options.method, 'POST')
	assert.deepEqual(JSON.parse(request.options.body), { expected_version: 4 })
	assert.equal(restored.version, 5)
	assert.equal(store.current.id, 12)
	await assert.rejects(() => store.restoreRevision(12, 3), /valid loaded document version/)
})

test('destructive bulk document actions carry a per-document version map', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  store.items = [{ id: 12, version: 4 }, { id: 13, version: 7 }]
  store.cacheDocumentVersions(store.items)
  let request = null
  globalThis.fetch = async (url, options) => {
    request = { url, options }
    return jsonResponse({ processed: 2, errors: [] })
  }

  await store.bulkAction('archive', [12, 13])

  assert.deepEqual(JSON.parse(request.options.body), {
    action: 'archive',
    ids: [12, 13],
    versions: { 12: 4, 13: 7 },
  })
})

test('bulk tag actions carry each selected document version', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  store.items = [{ id: 12, version: 4 }, { id: 13, version: 7 }]
  store.cacheDocumentVersions(store.items)
  let request = null
  globalThis.fetch = async (url, options) => {
    request = { url, options }
    return jsonResponse({ processed: 2, errors: [] })
  }

  await store.bulkAction('tag', [12, 13], { tag_ids: [5] })

  assert.deepEqual(JSON.parse(request.options.body), {
    action: 'tag',
    ids: [12, 13],
    versions: { 12: 4, 13: 7 },
    tag_ids: [5],
  })
})

test('document version cache supports bulk selections across fetched pages', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  const requests = []

  globalThis.fetch = async (url, options = {}) => {
    requests.push({ url, options })
    if (options.method === 'POST') {
      return jsonResponse({ processed: 2, errors: [] })
    }
    const page = new URL(url).searchParams.get('page')
    return jsonResponse(
      page === '1' ? [{ id: 12, version: 4 }] : [{ id: 27, version: 9 }],
      { 'X-WP-Total': '2', 'X-WP-TotalPages': '2' },
    )
  }

  await store.fetchDocuments()
  store.setPage(2)
  await store.fetchDocuments()
  await store.bulkAction('archive', [12, 27])

  assert.deepEqual(JSON.parse(requests.at(-1).options.body).versions, { 12: 4, 27: 9 })
})

test('detail, update, and restore responses refresh the document version cache', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  const versions = [3, 4, 6]

  globalThis.fetch = async () => jsonResponse({ id: 12, version: versions.shift() })

  await store.fetchDocument(12)
  assert.equal(store.versionsById[12], 3)
  await store.updateDocument(12, { title: 'Updated' }, 3)
  assert.equal(store.versionsById[12], 4)
  await store.restoreRevision(12, 2, 4)
  assert.equal(store.versionsById[12], 6)
})

test('revision paging requests the requested page and preserves REST currentness and actor data', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  let requestedUrl = ''
  globalThis.fetch = async (url) => {
    requestedUrl = url
    return jsonResponse([{ id: 51, version: 23, changed_by: 7, is_current: false }], {
      'X-WP-Total': '24', 'X-WP-TotalPages': '2',
    })
  }

  await store.fetchRevisions(21, 2)

  assert.match(requestedUrl, /documents\/21\/revisions\?page=2&per_page=20/)
  assert.equal(store.revisionsPage, 2)
  assert.equal(store.revisionsTotal, 24)
  assert.deepEqual(store.revisions[0], { id: 51, version: 23, changed_by: 7, is_current: false })
  assert.equal(revisionChangedBy(store.revisions[0].changed_by), 'User #7')
  assert.equal(revisionChangedBy(0), 'System')
})

test('failed revision page requests preserve the confirmed page and rows for retry', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  store.revisionsPage = 1
  store.revisionsTotal = 24
  store.revisions = [{ id: 12, version: 4 }]
  globalThis.fetch = async () => new Response(JSON.stringify({
    code: 'history_unavailable',
    message: 'Revision history is temporarily unavailable.',
  }), { status: 503, headers: { 'Content-Type': 'application/json' } })

  await assert.rejects(() => store.fetchRevisions(21, 2), /Revision history is temporarily unavailable/)
  assert.equal(store.revisionsPage, 1)
  assert.equal(store.revisionsTotal, 24)
  assert.deepEqual(store.revisions, [{ id: 12, version: 4 }])
  assert.equal(store.revisionsError, 'Revision history is temporarily unavailable.')

  globalThis.fetch = async () => jsonResponse([{ id: 31, version: 3 }], {
    'X-WP-Total': '25', 'X-WP-TotalPages': '2',
  })
  await store.fetchRevisions(21, 2)
  assert.equal(store.revisionsPage, 2)
  assert.deepEqual(store.revisions, [{ id: 31, version: 3 }])
  assert.equal(store.revisionsError, '')
})

test('document detail requests full relationship pages instead of stopping at the default page', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  let requestedUrl = ''
  globalThis.fetch = async (url) => {
    requestedUrl = url
    return jsonResponse({ id: 21, version: 24, metadata: { nested: { enabled: false } } })
  }

  await store.fetchDocument(21, {
    sessions_page: 2,
    sessions_per_page: 20,
    observations_page: 2,
    observations_per_page: 20,
  })

  assert.match(requestedUrl, /documents\/21\?sessions_page=2&sessions_per_page=20&observations_page=2&observations_per_page=20/)
  assert.equal(store.current.metadata.nested.enabled, false)
})

test('partial bulk results retain failed IDs and expose processed and per-document errors', async () => {
  const result = bulkActionOutcome(
    [12, 27, 31],
    {
      processed: 2,
      errors: [{ id: 27, code: 'edit_conflict', error: 'Document changed.' }],
    },
  )

  assert.equal(result.processed, 2)
  assert.deepEqual(result.retainedIds, [27])
  assert.deepEqual(result.errors, [{ id: 27, code: 'edit_conflict', error: 'Document changed.' }])

  const source = await readFile(new URL('../src/views/Documents.vue', import.meta.url), 'utf8')
  assert.match(source, /selectedIds\.value = selectedIds\.value\.filter\(\(id\) => !pageIds\.has\(Number\(id\)\)\)/)
  assert.match(source, /selectedIds\.value = outcome\.retainedIds/)
  assert.match(source, /\{\{ bulkProcessed \}\} processed/)
  assert.match(source, /Document \{\{ error\.id \}\}: \{\{ error\.error \|\| error\.code/)
  assert.match(source, /catch \(error\) \{\s*bulkRequestError\.value = `Bulk action failed:/)
  const requestFailureBlock = source.match(
    /catch \(error\) \{\s*bulkRequestError\.value = `Bulk action failed:[\s\S]*?return false\s*\}/,
  )
  assert.ok(requestFailureBlock)
  assert.doesNotMatch(requestFailureBlock[0], /selectedIds\.value\s*=/)
})

test('document store sends the version loaded by the editor as a write precondition', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  let request = null
  globalThis.fetch = async (url, options) => {
    request = { url, options }
    return jsonResponse({ id: 12, version: 8, content: 'Saved' })
  }

  await store.updateDocument(12, { content: 'Saved' }, 7)

  assert.deepEqual(JSON.parse(request.options.body), { content: 'Saved', expected_version: 7 })
  assert.equal(store.current.version, 8)
  await assert.rejects(() => store.updateDocument(12, { content: 'No version' }), /valid loaded document version/)
})

test('document detail publishes the exact version loaded by the editor', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')

  assert.match(
    source,
    /documents\/\$\{route\.params\.id\}\/publish`,\s*\{\s*expected_version:\s*doc\.value\.version,/,
  )
})

test('tag creation translates the frontend name to PHP title', async () => {
  setActivePinia(createPinia())
  const store = useTagsStore()
  const requests = []

  globalThis.fetch = async (url, options = {}) => {
    requests.push({ url, options })
    if (options.method === 'POST') {
      return jsonResponse({ id: 4, title: 'Security', slug: 'security' })
    }
    return jsonResponse(
      [{ id: 4, title: 'Security', slug: 'security' }],
      { 'X-WP-Total': '1', 'X-WP-TotalPages': '1' },
    )
  }

  const created = await store.createTag({ name: 'Security', color: '#42A5F5' })
  const body = JSON.parse(requests[0].options.body)

  assert.deepEqual(body, { title: 'Security', color: '#42A5F5' })
  assert.equal(created.name, 'Security')
  assert.equal(store.items[0].name, 'Security')
  assert.equal(store.total, 1)
})

test('tag options load every paginated REST page and normalize PHP title fields', async () => {
  setActivePinia(createPinia())
  const store = useTagsStore()
  const urls = []
  globalThis.fetch = async (url) => {
    urls.push(url)
    const page = new URL(url).searchParams.get('page')
    return jsonResponse(
      page === '2' ? [{ id: 105, title: 'One hundred five' }] : [{ id: 1, title: 'First' }],
      { 'X-WP-Total': '105', 'X-WP-TotalPages': '2' },
    )
  }

  const tags = await store.fetchAllTags()

  assert.equal(tags.length, 2)
  assert.deepEqual(tags[1], { id: 105, title: 'One hundred five', name: 'One hundred five' })
  assert.match(urls[0], /tags\?page=1&per_page=100/)
  assert.match(urls[1], /tags\?page=2&per_page=100/)
})

test('deleting the last tag on a later page returns the manager to the last valid page', async () => {
  setActivePinia(createPinia())
  const store = useTagsStore()
  store.page = 2
  store.perPage = 100
  store.total = 101
  store.items = [{ id: 101, title: 'Last tag' }]
  const urls = []
  globalThis.fetch = async (url) => {
    urls.push(url)
    if (url.endsWith('/tags/101')) return new Response(null, { status: 204 })
    return jsonResponse(Array.from({ length: 100 }, (_, id) => ({ id: id + 1, title: `Tag ${id + 1}` })), {
      'X-WP-Total': '100', 'X-WP-TotalPages': '1',
    })
  }

  await store.deleteTag(101)

  assert.equal(store.page, 1)
  assert.equal(store.total, 100)
  assert.equal(store.items.length, 100)
  assert.match(urls.at(-1), /tags\?page=1&per_page=100/)
})

test('record scopes keep all eighteen model types and about-site filtering server-scalar', async () => {
  assert.equal(CREATABLE_DOCUMENT_TYPES.length, 12)
  assert.equal(documentScope('all').types.length, 18)
  assert.deepEqual(documentScope('site').types, ['essence', 'site-identity', 'site-state'])
  assert.equal(documentScope('all').title, 'All records')
})

test('document list keeps creation errors in the active dialog, limits site scope, and invalidates stale quick views', async () => {
  const source = await readFile(new URL('../src/views/Documents.vue', import.meta.url), 'utf8')

  assert.match(source, /<el-dialog v-model="showCreate"[\s\S]*?<p v-if="createError"/)
  assert.match(source, /createRunning\.value\) return/)
  assert.match(source, /:disabled="!newDoc\.title \|\| !newDoc\.doc_type \|\| createRunning"/)
  assert.match(source, /<option v-if="!isSiteRecords" value="">/)
  assert.match(source, /if \(isSiteRecords\.value && !scope\.value\.types\.includes\(store\.filters\.doc_type\)\)/)
  assert.match(source, /const request = \+\+quickRequest/)
  assert.match(source, /request !== quickRequest \|\| expandedId\.value !== id/)
  assert.match(source, /quickDocument\.content \|\| 'No content\.'/)
  assert.match(source, /detailRoute\(doc.id, 'revisions'\)/)
  assert.match(source, /background: var\(--bg-overlay\)/)
})

test('only confirmed publish responses render success', () => {
  assert.equal(confirmedPublishResult({ post_id: 88 }), true)
  assert.equal(confirmedPublishResult({ error: 'forbidden' }), false)
  assert.equal(confirmedPublishResult(null), false)
})

test('editable copies retain only the validated resource or record context', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  for (const query of [
    ...['agent', 'skill', 'config'].map(resource_type => ({ record_scope: 'agent-resources', resource_type })),
    { record_scope: 'all' }, { record_scope: 'site' },
  ]) {
    const destinations = []
    const forkDoc = await documentDetailAction(source, 'forkDoc', 'async function removeTag', {
      route: { params: { id: 12 }, query: { ...query, stale: 'discard-me' } },
      store: { forkDocument: async id => { assert.equal(id, 12); return { id: 34 } } },
      router: { push: route => destinations.push(route) }, documentMutation: action => action(), documentContextQuery,
    })
    await forkDoc()
    assert.deepEqual(destinations, [{ name: 'document-detail', params: { id: 34 }, query }])
  }
  assert.deepEqual(documentContextQuery({ record_scope: 'agent-resources', resource_type: 'unknown' }), { record_scope: 'agent-resources', resource_type: 'agent' })
  assert.deepEqual(documentContextQuery({ record_scope: ['all'], resource_type: 'skill' }), {})
})

test('post-publication refresh preserves the selected history pages and unsaved editor version', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  const sessionPage = { value: 2 }
  const observationPage = { value: 3 }
  const sessionHistory = { value: { total_pages: 4 } }
  const observationHistory = { value: { total_pages: 5 } }
  const refreshes = []
  const store = {
    fetchDocument: async (id, query) => {
      refreshes.push({ id, query })
      return { id, history: { sessions: sessionHistory.value, observations: observationHistory.value } }
    },
    cacheDocumentVersions: () => {},
  }
  const historyPage = (page, totalPages) => Math.min(Math.max(1, Number(page) || 1), Math.max(1, Number(totalPages) || 1))
  const loadHistory = await documentDetailAction(source, 'loadHistory', 'async function changeStatus', {
    route: { params: { id: 21 } }, store, sessionPage, observationPage, sessionHistory, observationHistory,
    sessionPerPage: { value: 20 }, observationPerPage: { value: 20 }, historyPage,
  })
  const editContent = { value: 'Unsaved draft content' }
  const editVersion = { value: 7 }
  const publishing = { value: false }
  const publishResult = { value: null }
  const publishError = { value: '' }
  const publishRefreshWarning = { value: '' }
  const apiCalls = []
  const publishDoc = await documentDetailAction(source, 'publishDoc', 'function formatFullDate', {
    api: { post: async (...args) => { apiCalls.push(args); return { post_id: 88, post_status: 'draft' } } },
    store, route: { params: { id: 21 } }, doc: { value: { version: 12, wp_post_id: null } }, publishing, publishResult, publishError, publishRefreshWarning,
    pubTitle: { value: 'Published title' }, pubExcerpt: { value: 'Excerpt' }, pubStatus: { value: 'draft' }, loadHistory, confirmedPublishResult,
  })

  await publishDoc()

  assert.equal(apiCalls.length, 1)
  assert.deepEqual(refreshes, [{ id: 21, query: { sessions_page: 2, sessions_per_page: 20, observations_page: 3, observations_per_page: 20 } }])
  assert.equal(editContent.value, 'Unsaved draft content')
  assert.equal(editVersion.value, 7)
  assert.equal(publishRefreshWarning.value, '')
})

test('confirmed finding resolution retains confirmation when its refresh fails and retries only the read', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  const observationError = { value: '' }
  const observationRefreshWarning = { value: '' }
  const resolvingObservationId = { value: null }
  const confirmedResolvedObservationIds = { value: new Set() }
  const editContent = { value: 'Unsaved draft content' }
  const editVersion = { value: 7 }
  let refreshes = 0
  const loadHistory = async () => {
    refreshes += 1
    throw new Error('GET temporarily unavailable')
  }
  const putCalls = []
  const commonBindings = {
    api: { put: async (...args) => { putCalls.push(args) } }, observationError, observationRefreshWarning, resolvingObservationId,
    confirmedResolvedObservationIds, loadHistory,
  }
  const resolveObservation = await documentDetailAction(source, 'resolveObservation', 'async function retryObservationRefresh', commonBindings)

  await resolveObservation({ id: 34, status: 'open' })

  assert.equal(putCalls.length, 1)
  assert.equal(refreshes, 1)
  assert.equal(observationError.value, '')
  assert.equal(observationRefreshWarning.value, 'GET temporarily unavailable')
  assert.equal(confirmedResolvedObservationIds.value.has(34), true)
  assert.equal(editContent.value, 'Unsaved draft content')
  assert.equal(editVersion.value, 7)

  const retryObservationRefresh = await documentDetailAction(source, 'retryObservationRefresh', 'function openPublish', {
    observationRefreshWarning,
    loadHistory: async () => { refreshes += 1 },
  })
  await retryObservationRefresh()

  assert.equal(putCalls.length, 1)
  assert.equal(refreshes, 2)
  assert.equal(observationRefreshWarning.value, '')
})

test('shared shell follows Knowledge hash history and uses the shared selected-theme helper', async () => {
  const source = await readFile(new URL('../src/App.vue', import.meta.url), 'utf8')
  const nav = await readFile(new URL('../src/components/AppNav.vue', import.meta.url), 'utf8')
  const shellStyles = await readFile(new URL('../../src/Admin/assets/cockpit-shell.css', import.meta.url), 'utf8')
  const router = await readFile(new URL('../src/router.js', import.meta.url), 'utf8')
  const fixture = await readFile(new URL('../../tests/fixtures/admin-shell-layout.html', import.meta.url), 'utf8')

  assert.match(source, /watch\(\(\) => route\.fullPath, \(\) => applyPrimaryArea\(route\)\)/)
  assert.match(source, /current\.name === 'dashboard'\) return 'overview'/)
  assert.match(source, /current\.name === 'diagnostics' \|\| \(current\.name === 'documents' && current\.query\.record_scope === 'all'\)\) return 'settings'/)
  assert.match(source, /current\.name === 'activity'\) return 'activity'/)
  assert.match(source, /window\.MyceliumAdminShellTheme/)
  assert.match(source, /shellTheme\.apply\(shell, val\)/)
  assert.match(source, /link\.setAttribute\('aria-current', 'page'\)/)
  assert.match(shellStyles, /\.mycelium-admin-shell\[data-theme="light"\]/)
  assert.match(shellStyles, /\[data-chat-mode="pinned"\][\s\S]*minmax\(440px, 1fr\) var\(--mycelium-shell-chat-width\)/)
  assert.match(shellStyles, /@container \(max-width: 780px\)/)
  assert.match(router, /#\/documents\?record_scope=all/)
  assert.match(router, /#\/sessions\?document_id=<id>/)
  assert.match(router, /#\/observations\?document_id=<id>/)
  assert.match(fixture, /data-fixture-chat-mode="hidden"/)
  assert.match(fixture, /data-fixture-chat-mode="floating"/)
  assert.match(fixture, /data-fixture-chat-mode="pinned"/)
  assert.match(fixture, /data-fixture-chat-mode="expanded"/)
  assert.match(fixture, /data-fixture-chat-mode="compact"/)
  assert.match(fixture, /data-fixture-chat-close/)
  assert.match(fixture, /Focusable center control/)
  assert.doesNotMatch(fixture, /textarea|contenteditable|Send message/i)
  assert.match(nav, /Settings navigation/)
  assert.match(nav, /route\.name === 'diagnostics' \|\| \(route\.name === 'documents' && route\.query\.record_scope === 'all'\)/)
  assert.doesNotMatch(nav, /connectionsItems|myceliumConnections/)
  assert.match(nav, /myceliumSettingsNetworkUrl/)
  assert.match(nav, /myceliumSettingsLicenseUrl/)
  assert.match(nav, /v-if="item\.href"/)
})

test('shared shell helper restores the saved native theme and selects a safe narrow fixture mode', async () => {
  const helper = await readFile(new URL('../../src/Admin/assets/cockpit-shell.js', import.meta.url), 'utf8')
  const root = { dataset: {}, querySelector: () => null }
  const storage = new Map([['abilities-kl-theme', 'light']])
  const window = {
    localStorage: {
      getItem: (key) => storage.get(key) || null,
      setItem: (key, value) => storage.set(key, value),
    },
  }
  const document = {
    readyState: 'complete',
    querySelectorAll: (selector) => selector === '.mycelium-admin-shell' ? [root] : [],
  }

  vm.runInNewContext(helper, { window, document })

  assert.equal(root.dataset.theme, 'light')
  window.MyceliumAdminShellTheme.apply(root, 'dark')
  assert.equal(root.dataset.theme, 'dark')
  assert.equal(storage.get('abilities-kl-theme'), 'dark')
  assert.equal(window.MyceliumAdminShellLayout.modeForWidth('pinned', 760), 'pinned')
  assert.equal(window.MyceliumAdminShellLayout.modeForWidth('pinned', 320), 'floating')
  assert.equal(window.MyceliumAdminShellLayout.modeForWidth('expanded', 320), 'expanded')
})

test('document detail sends numeric tag_ids for add and remove operations', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')

  assert.match(source, /:value="tag\.id"/)
  assert.match(source, /updateDocument\(route\.params\.id, \{ tag_ids: tagIds \}, doc\.value\.version\)/)
  assert.match(source, /updateDocument\(route\.params\.id, \{ tag_ids: \[\.\.\.tagIds\] \}, doc\.value\.version\)/)
	assert.doesNotMatch(source, /updateDocument\(route\.params\.id, \{ tags:/)
})

test('every document detail mutation carries the currently loaded version', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  const calls = source.match(/store\.updateDocument\([^\n]+/g) || []

  assert.equal(calls.length, 4)
  assert.match(source, /store\.updateDocument\(route\.params\.id, \{ content: editContent\.value \}, editVersion\.value\)/)
  for (const call of calls.filter((call) => !call.includes('content: editContent'))) {
    assert.match(call, /doc\.value\.version\)/)
  }
})

test('document detail restore carries the currently loaded version', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')

	assert.match(source, /restoreRevision\(route\.params\.id, rev\.version, doc\.value\.version\)/)
})

test('document detail surfaces partial history metadata', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')

  assert.match(source, /doc\.value\?\.history\?\.sessions/)
  assert.match(source, /sessionHistory\.truncated/)
  assert.match(source, /observationHistory\.session_scope_truncated/)
  assert.match(source, /await loadHistory\(page, 1\)/)
  assert.match(source, /loadHistory\(sessionPage\.value, page\)/)
  assert.match(source, /watch\(\(\) => route\.query\.tab/)
  assert.match(source, /publishRefreshWarning/)
  assert.match(source, /store\.revisionsError/)
})

test('scoped reference-theme controls use readable tokens and resist WordPress form backgrounds', async () => {
  const source = await readFile(new URL('../src/App.vue', import.meta.url), 'utf8')

	assert.match(source, /--text-muted:\s+#a0a69b/)
  assert.match(source, /#abilities-kl-app \.kl-search \{[\s\S]*background: var\(--bg-raised\);[\s\S]*color: var\(--text-primary\)/)
  assert.match(source, /#abilities-kl-app \.kl-search::placeholder \{ color: var\(--text-muted\); opacity: 1;/)
  assert.match(source, /#abilities-kl-app \.kl-filter \{[\s\S]*background: var\(--bg-raised\);[\s\S]*color: var\(--text-secondary\)/)
	assert.match(source, /#abilities-kl-app\.light-theme \{[\s\S]*--bg-base:\s+#f5f5f2/)
})

test('Agent resources uses scalar type queries, ignores late responses, and keeps resource context in full view', async () => {
  const source = await readFile(new URL('../src/views/AgentResources.vue', import.meta.url), 'utf8')
  const { descriptor } = parse(source, { filename: 'AgentResources.vue' })
  const script = compileScript(descriptor, { id: 'resources-navigation-test' })
  const template = compileTemplate({ source: descriptor.template.content, filename: 'AgentResources.vue', id: 'resources-navigation-test', compilerOptions: { mode: 'function', bindingMetadata: script.bindings } })
  assert.deepEqual(template.errors, [])
  const componentSource = script.content
    .replace(/import\s+\{([^}]+)\}\s+from\s+['"]vue['"]/, 'const {$1} = Vue')
    .replace(/import\s+\{([^}]+)\}\s+from\s+['"]vue-router['"]/, 'const {$1} = VueRouter')
    .replace(/import\s+\{\s*api\s*\}\s+from\s+['"][^'"]+['"]/, 'const { api } = dependencies')
    .replace(/import\s+(Pagination|TypeBadge|StatusBadge)\s+from\s+['"][^'"]+['"]/g, '')
    .replace('export default', 'return')
  const requests = []
  const deps = { api: { getCollection: (endpoint, params) => { const pending = deferred(); requests.push({ endpoint, params, ...pending }); return pending.promise } } }
  const Blank = defineComponent({ render: () => null })
  const Pager = defineComponent({ emits: ['update:page'], setup: (_, { emit }) => () => h('button', { onClick: () => emit('update:page', 2) }, 'Next resource page') })
  const Resources = new Function('Vue', 'VueRouter', 'dependencies', 'Pagination', 'TypeBadge', 'StatusBadge', componentSource)(Vue, VueRouter, deps, Pager, Blank, Blank)
  Resources.render = new Function('Vue', template.code)(Vue)
  const router = createRouter({ history: createMemoryHistory(), routes: [
    { path: '/agent-resources', name: 'agent-resources', component: Resources },
    { path: '/documents/:id', name: 'document-detail', component: Blank },
    { path: '/documents', name: 'documents', component: Blank },
  ] })
  await router.push('/agent-resources')
  const container = { type: 'root', props: {}, children: [], parent: null }
  const app = hostRenderer.createApp(Resources); app.use(router); app.directive('loading', {}); app.mount(container)
  try {
    await flushView()
    assert.equal(requests[0].endpoint, 'documents')
    assert.equal(requests[0].params.doc_type, 'agent')
    assert.equal(requests[0].params.status, 'all')
    await router.push('/agent-resources?type=skill'); await flushView()
    assert.equal(requests[1].params.doc_type, 'skill')
    requests[1].resolve({ items: [{ id: 12, title: 'Editing guide', doc_type: 'skill', status: 'active' }], total: 11 })
    await flushView()
    requests[0].resolve({ items: [{ id: 1, title: 'Stale agent' }], total: 1 }); await flushView()
    assert.match(hostText(container), /Editing guide/)
    assert.doesNotMatch(hostText(container), /Stale agent/)
    const full = hostNodes(container, node => node.type === 'a' && hostText(node) === 'Editing guide')[0]
    assert.equal(full.props.href, '/documents/12?record_scope=agent-resources&resource_type=skill')
    clickHostNode(hostNodes(container, node => node.type === 'button' && hostText(node) === 'Next resource page')[0]); await flushView()
    assert.equal(requests[2].params.page, 2)
    requests[2].reject(new Error('Resource connection failed')); await flushView()
    assert.match(hostText(container), /Resource connection failed/)
    assert.doesNotMatch(hostText(container), /Editing guide/)
    clickHostNode(hostNodes(container, node => node.type === 'button' && hostText(node) === 'Retry')[0]); await flushView()
    assert.equal(requests[3].params.page, 2)
    requests[3].resolve({ items: [], total: 0 }); await flushView()
    assert.match(hostText(container), /No skills match this view/)
  } finally { app.unmount() }
})
