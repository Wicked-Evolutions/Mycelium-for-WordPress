import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import { createPinia, setActivePinia } from 'pinia'
import * as Vue from 'vue'
import { compileScript, compileTemplate, parse } from 'vue/compiler-sfc'

globalThis.window = {
  abilitiesKL: {
    rest: {
      url: 'https://example.test/wp-json/abilities-kl/v1',
      nonce: 'pagination-test-nonce',
    },
  },
}

const { useSessionsStore } = await import('../src/stores/sessions.js')
const { useDocumentsStore } = await import('../src/stores/documents.js')
const { useTagsStore } = await import('../src/stores/tags.js')
const { useObservationsStore } = await import('../src/stores/observations.js')
const { useActivityStore } = await import('../src/stores/activity.js')
const { useBoundaryStore } = await import('../src/stores/boundary.js')

function deferred() {
  let resolve
  let reject
  const promise = new Promise((resolvePromise, rejectPromise) => {
    resolve = resolvePromise
    reject = rejectPromise
  })
  return { promise, resolve, reject }
}

function jsonResponse(data, headers = {}) {
  return new Response(JSON.stringify(data), {
    status: 200,
    headers: { 'Content-Type': 'application/json', ...headers },
  })
}

function textOf(node) {
  if (!node) return ''
  return `${node.text || ''}${(node.children || []).map(textOf).join('')}`
}

function nodesOf(node, predicate, found = []) {
  if (predicate(node)) found.push(node)
  for (const child of node.children || []) nodesOf(child, predicate, found)
  return found
}

const renderer = Vue.createRenderer({
  createElement: type => ({ type, props: {}, children: [], parent: null, text: '' }),
  createText: text => ({ type: '#text', props: {}, children: [], parent: null, text }),
  createComment: text => ({ type: '#comment', props: {}, children: [], parent: null, text }),
  setText: (node, text) => { node.text = text },
  setElementText: (node, text) => { node.children = []; node.text = text },
  parentNode: node => node.parent,
  nextSibling: node => node.parent?.children[node.parent.children.indexOf(node) + 1] || null,
  insert: (node, parent, anchor) => {
    node.parent = parent
    const index = anchor ? parent.children.indexOf(anchor) : -1
    if (index >= 0) parent.children.splice(index, 0, node)
    else parent.children.push(node)
  },
  remove: node => {
    if (!node.parent) return
    node.parent.children.splice(node.parent.children.indexOf(node), 1)
    node.parent = null
  },
  patchProp: (node, key, _previous, value) => {
    if (value == null) delete node.props[key]
    else node.props[key] = value
  },
  setScopeId: () => {},
  cloneNode: node => ({ ...node, props: { ...node.props }, children: [...node.children] }),
  insertStaticContent: (content, parent, anchor) => {
    const node = { type: '#static', props: {}, children: [], parent: null, text: content }
    const index = anchor ? parent.children.indexOf(anchor) : -1
    node.parent = parent
    if (index >= 0) parent.children.splice(index, 0, node)
    else parent.children.push(node)
    return [node, node]
  },
})

async function paginationComponent() {
  const source = await readFile(new URL('../src/components/Pagination.vue', import.meta.url), 'utf8')
  const { descriptor } = parse(source, { filename: 'Pagination.vue' })
  const script = compileScript(descriptor, { id: 'pagination-test' })
  const template = compileTemplate({
    source: descriptor.template.content,
    filename: 'Pagination.vue',
    id: 'pagination-test',
    compilerOptions: { mode: 'function', bindingMetadata: script.bindings },
  })
  assert.deepEqual(template.errors, [])
  const componentSource = script.content
    .replace(/import\s+\{([^}]+)\}\s+from\s+['"]vue['"]/, 'const {$1} = Vue')
    .replace('export default', 'return')
  const component = new Function('Vue', componentSource)(Vue)
  component.render = new Function('Vue', template.code)(Vue)
  return component
}

function asyncAction(source, name, nextSignature, bindings) {
  const start = source.indexOf(`async function ${name}(`)
  const end = source.indexOf(`\n\n${nextSignature}`, start)
  assert.notEqual(start, -1, `${name} must exist`)
  assert.notEqual(end, -1, `${name} must end before ${nextSignature}`)
  const AsyncFunction = Object.getPrototypeOf(async function () {}).constructor
  return new AsyncFunction(...Object.keys(bindings), `${source.slice(start, end)}\nreturn ${name}`)(...Object.values(bindings))
}

test('pagination emits selected sizes, resets the parent page, and disables unavailable navigation', async () => {
  const Pagination = await paginationComponent()
  const page = Vue.ref(3)
  const perPage = Vue.ref(20)
  const events = []
  const Root = Vue.defineComponent({
    setup: () => () => Vue.h(Pagination, {
      page: page.value,
      perPage: perPage.value,
      total: 121,
      'onUpdate:page': value => { page.value = value; events.push(['page', value]) },
      'onUpdate:perPage': value => { perPage.value = value; page.value = 1; events.push(['perPage', value]) },
    }),
  })
  const container = { type: 'root', props: {}, children: [], parent: null, text: '' }
  const app = renderer.createApp(Root)
  app.mount(container)
  try {
    const select = nodesOf(container, node => node.type === 'select')[0]
    assert.equal(select.props.value, 20)
    assert.deepEqual(nodesOf(select, node => node.type === 'option').map(node => node.props.value), [10, 20, 50, 100, 150, 300])
    select.props.onChange({ target: { value: '50' } })
    await Vue.nextTick()
    assert.deepEqual(events, [['perPage', 50]])
    assert.equal(page.value, 1)
    assert.match(textOf(container), /Page 1 of 3/)

    const next = nodesOf(container, node => node.type === 'button' && textOf(node) === 'Next')[0]
    next.props.onClick()
    await Vue.nextTick()
    assert.deepEqual(events.at(-1), ['page', 2])

    const previous = nodesOf(container, node => node.type === 'button' && textOf(node) === 'Previous')[0]
    assert.equal(previous.props.disabled, false)
  } finally {
    app.unmount()
  }

  const empty = renderer.createApp(Pagination, { page: 1, perPage: 20, total: 0 })
  const emptyContainer = { type: 'root', props: {}, children: [], parent: null, text: '' }
  empty.mount(emptyContainer)
  try {
    assert.match(textOf(emptyContainer), /0 results/)
    for (const button of nodesOf(emptyContainer, node => node.type === 'button')) assert.equal(button.props.disabled, true)
  } finally {
    empty.unmount()
  }
})

test('store-backed pagination resets to page one and requests the selected size', async () => {
  setActivePinia(createPinia())
  const store = useSessionsStore()
  store.page = 3
  let requestedUrl = ''
  globalThis.fetch = async url => {
    requestedUrl = url
    return jsonResponse([], { 'X-WP-Total': '0' })
  }

  await store.fetchSessions(1, 150)
  const query = new URL(requestedUrl).searchParams
  assert.equal(store.page, 1)
  assert.equal(query.get('page'), '1')
  assert.equal(query.get('per_page'), '150')
})

test('local timeline and independent document histories keep their own selected sizes', async () => {
  const activitySource = await readFile(new URL('../src/views/Activity.vue', import.meta.url), 'utf8')
  const timelinePage = { value: 2 }
  const timelinePerPage = { value: 300 }
  const timelineItems = { value: [] }
  const timelineTotal = { value: 0 }
  const timelineLoading = { value: false }
  const timelineError = { value: '' }
  const requests = []
  const fetchTimeline = await asyncAction(activitySource, 'fetchTimeline', 'function onViewChange', {
    timelineRequest: 0,
    timelineLoading,
    timelineError,
    timelinePage,
    timelinePerPage,
    api: { getCollection: async (endpoint, params) => { requests.push({ endpoint, params }); return { items: [], total: 0 } } },
    timelineItems,
    timelineTotal,
  })
  await fetchTimeline()
  assert.deepEqual(requests, [{ endpoint: 'timeline', params: { view: 'both', page: 2, per_page: 300 } }])

  const detailSource = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  const documentRequests = []
  const sessionPage = { value: 2 }
  const observationPage = { value: 3 }
  const sessionPerPage = { value: 50 }
  const observationPerPage = { value: 150 }
  const loadHistory = await asyncAction(detailSource, 'loadHistory', 'async function changeStatus', {
    route: { params: { id: 21 } },
    store: {
      fetchDocument: async (id, query) => { documentRequests.push({ id, query }); return { id, history: { sessions: { total_pages: 4 }, observations: { total_pages: 5 } } } },
      cacheDocumentVersions: () => {},
    },
    sessionPage,
    observationPage,
    sessionHistory: { value: { total_pages: 4 } },
    observationHistory: { value: { total_pages: 5 } },
    sessionPerPage,
    observationPerPage,
    historyPage: (page, totalPages) => Math.min(Math.max(1, Number(page) || 1), Math.max(1, Number(totalPages) || 1)),
  })
  await loadHistory()
  assert.deepEqual(documentRequests, [{
    id: 21,
    query: { sessions_page: 2, sessions_per_page: 50, observations_page: 3, observations_per_page: 150 },
  }])

  const changeSessionPerPage = await asyncAction(detailSource, 'changeSessionPerPage', 'async function changeObservationPage', {
    sessionPerPage,
    observationPage,
    observationPerPage,
    historyError: { value: '' },
    loadHistory: async (...args) => documentRequests.push({ changed: args }),
  })
  await changeSessionPerPage(300)
  assert.equal(sessionPerPage.value, 50, 'The confirmed size remains until history loads successfully')
  assert.deepEqual(documentRequests.at(-1), { changed: [1, 3, 300, 150] })
})

test('the latest document detail response wins when history size changes', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  const requests = []
  globalThis.fetch = url => {
    const response = deferred()
    requests.push({ url, ...response })
    return response.promise
  }

  const first = store.fetchDocument(21, { sessions_page: 1, sessions_per_page: 20, observations_page: 1, observations_per_page: 20 })
  const second = store.fetchDocument(21, { sessions_page: 1, sessions_per_page: 50, observations_page: 1, observations_per_page: 20 })
  assert.equal(new URL(requests[0].url).searchParams.get('sessions_per_page'), '20')
  assert.equal(new URL(requests[1].url).searchParams.get('sessions_per_page'), '50')

  requests[1].resolve(jsonResponse({ id: 21, title: 'Current history size' }))
  await second
  requests[0].resolve(jsonResponse({ id: 21, title: 'Stale history size' }))
  assert.deepEqual(await first, { stale: true })
  assert.equal(store.current.title, 'Current history size')
})

test('tag rows and pagination retain the latest successful request when responses finish out of order', async () => {
  setActivePinia(createPinia())
  const store = useTagsStore()
  const requests = []
  globalThis.fetch = url => {
    const response = deferred()
    requests.push({ url, ...response })
    return response.promise
  }
  const first = store.fetchTags(true, 1, 300)
  const second = store.fetchTags(true, 1, 10)
  requests[1].resolve(jsonResponse(Array.from({ length: 10 }, (_, id) => ({ id, title: `Tag ${id}` })), { 'X-WP-Total': '305' }))
  await second
  requests[0].resolve(jsonResponse(Array.from({ length: 300 }, (_, id) => ({ id, title: 'Obsolete result' })), { 'X-WP-Total': '999' }))
  assert.deepEqual(await first, { stale: true })
  assert.equal(store.items.length, 10)
  assert.equal(store.perPage, 10)
  assert.equal(store.total, 305)
  assert.equal(store.loading, false)

  const failed = store.fetchTags(true, 1, 150)
  requests[2].resolve(new Response(JSON.stringify({ message: 'Try again' }), { status: 500 }))
  await assert.rejects(failed, /Try again/)
  assert.equal(store.items.length, 10)
  assert.equal(store.perPage, 10)
  assert.equal(store.total, 305)
})

test('revision size failure retains confirmed rows and retry uses the requested page and size', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  store.revisions = [{ id: 61, version: 41 }]
  store.revisionsPage = 3
  store.revisionsPerPage = 20
  store.revisionsTotal = 121
  globalThis.fetch = async () => new Response(JSON.stringify({ message: 'Revision history unavailable' }), { status: 500 })
  await assert.rejects(store.fetchRevisions(21, 1, 50), /Revision history unavailable/)
  assert.equal(store.revisionsPage, 3)
  assert.equal(store.revisionsPerPage, 20)
  assert.deepEqual(store.revisions, [{ id: 61, version: 41 }])
  assert.equal(store.revisionsTotal, 121)

  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  const requestStart = source.indexOf('let lastRevisionRequest = null')
  const requestEnd = source.indexOf('\n\nasync function changeSessionPage', requestStart)
  const actions = new Function('store', 'route', `${source.slice(requestStart, requestEnd)}\nreturn { changeRevisionPerPage, retryRevisions }`)(store, { params: { id: 21 } })
  await actions.changeRevisionPerPage(50)
  assert.equal(store.revisionsPerPage, 20)
  let requestedUrl = ''
  globalThis.fetch = async url => {
    requestedUrl = url
    return jsonResponse([{ id: 62, version: 42 }], { 'X-WP-Total': '121' })
  }
  await actions.retryRevisions()
  assert.equal(new URL(requestedUrl).searchParams.get('per_page'), '50')
  assert.equal(new URL(requestedUrl).searchParams.get('page'), '1')
  assert.equal(store.revisionsPage, 1)
  assert.equal(store.revisionsPerPage, 50)
  assert.deepEqual(store.revisions, [{ id: 62, version: 42 }])
})

test('failed list-size changes retain the confirmed page, size, rows and total', async () => {
  for (const [useStore, method] of [[useDocumentsStore, 'fetchDocuments'], [useSessionsStore, 'fetchSessions'], [useObservationsStore, 'fetchObservations'], [useActivityStore, 'fetchActivity'], [useBoundaryStore, 'fetchBoundary']]) {
    setActivePinia(createPinia())
    const store = useStore()
    store.items = [{ id: 41 }]
    store.page = 3
    store.perPage = 20
    store.total = 121
    globalThis.fetch = async () => new Response(JSON.stringify({ message: 'Temporary failure' }), { status: 500 })
    await assert.rejects(store[method](1, 150), /Temporary failure/)
    assert.equal(store.page, 3, method)
    assert.equal(store.perPage, 20, method)
    assert.deepEqual(store.items, [{ id: 41 }], method)
    assert.equal(store.total, 121, method)
    assert.equal(store.loading, false, method)

    globalThis.fetch = async () => jsonResponse([{ id: 1 }], { 'X-WP-Total': '121' })
    await store[method](1, 150)
    assert.equal(store.page, 1, method)
    assert.equal(store.perPage, 150, method)
    assert.deepEqual(store.items, [{ id: 1 }], method)
  }
})

test('failed related-history size changes leave both histories consistent', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  const sessionPage = { value: 3 }
  const observationPage = { value: 2 }
  const sessionPerPage = { value: 20 }
  const observationPerPage = { value: 50 }
  const loadHistory = await asyncAction(source, 'loadHistory', 'async function changeStatus', {
    route: { params: { id: 21 } },
    store: { fetchDocument: async () => { throw new Error('Temporary failure') } },
    sessionPage, observationPage, sessionPerPage, observationPerPage,
  })
  await assert.rejects(loadHistory(1, 2, 300, 50), /Temporary failure/)
  assert.deepEqual([sessionPage.value, observationPage.value, sessionPerPage.value, observationPerPage.value], [3, 2, 20, 50])
})

test('failed corrective history read retains the entire confirmed document and pagination', async () => {
  setActivePinia(createPinia())
  const store = useDocumentsStore()
  const original = { id: 21, version: 7, content: 'Confirmed content', metadata: { custom: { preserved: true } }, sessions: [{ id: 41 }], observations: [{ id: 42 }] }
  store.current = original
  const sessionPage = { value: 3 }
  const observationPage = { value: 3 }
  const sessionPerPage = { value: 20 }
  const observationPerPage = { value: 20 }
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  const loadHistory = await asyncAction(source, 'loadHistory', 'async function changeStatus', {
    route: { params: { id: 21 } }, store, sessionPage, observationPage, sessionPerPage, observationPerPage,
    historyPage: (page, pages) => Math.min(Math.max(1, page), Math.max(1, pages || 1)),
  })
  const requests = []
  const first = { ...original, sessions: Array.from({ length: 50 }, (_, id) => ({ id })), observations: [], history: { sessions: { total_pages: 2 }, observations: { total_pages: 2 } } }
  globalThis.fetch = async url => {
    requests.push(url)
    if (requests.length === 1) return jsonResponse(first)
    return new Response(JSON.stringify({ message: 'Corrective read failed' }), { status: 500 })
  }
  await assert.rejects(loadHistory(1, 3, 50, 20), /Corrective read failed/)
  assert.equal(requests.length, 2)
  assert.equal(new URL(requests[1]).searchParams.get('observations_page'), '2')
  assert.deepEqual(store.current, original)
  assert.deepEqual([sessionPage.value, observationPage.value, sessionPerPage.value, observationPerPage.value], [3, 3, 20, 20])

  const confirmed = { ...first, observations: [{ id: 21 }] }
  globalThis.fetch = async () => jsonResponse(confirmed)
  await loadHistory(1, 2, 50, 20)
  assert.deepEqual(store.current, confirmed)
  assert.deepEqual([sessionPage.value, observationPage.value, sessionPerPage.value, observationPerPage.value], [1, 2, 50, 20])
})
