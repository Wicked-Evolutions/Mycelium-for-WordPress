import assert from 'node:assert/strict'
import { readFile } from 'node:fs/promises'
import test from 'node:test'
import vm from 'node:vm'
import { createPinia, setActivePinia } from 'pinia'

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
const { confirmedPublishResult, revisionChangedBy } = await import('../src/utils/documentDetail.js')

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
  assert.match(source, /query: \{ tab: 'revisions' \}/)
  assert.match(source, /background: var\(--bg-overlay\)/)
})

test('only confirmed publish responses render success', () => {
  assert.equal(confirmedPublishResult({ post_id: 88 }), true)
  assert.equal(confirmedPublishResult({ error: 'forbidden' }), false)
  assert.equal(confirmedPublishResult(null), false)
})

test('post-publication refresh preserves the selected history pages and unsaved editor version', async () => {
  const source = await readFile(new URL('../src/views/DocumentDetail.vue', import.meta.url), 'utf8')
  const sessionPage = { value: 2 }
  const observationPage = { value: 3 }
  const sessionHistory = { value: { total_pages: 4 } }
  const observationHistory = { value: { total_pages: 5 } }
  const refreshes = []
  const store = {
    fetchDocument: async (id, query) => refreshes.push({ id, query }),
  }
  const historyPage = (page, totalPages) => Math.min(Math.max(1, Number(page) || 1), Math.max(1, Number(totalPages) || 1))
  const loadHistory = await documentDetailAction(source, 'loadHistory', 'async function changeStatus', {
    route: { params: { id: 21 } }, store, sessionPage, observationPage, sessionHistory, observationHistory, historyPerPage: 20, historyPage,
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
  const shellStyles = await readFile(new URL('../../src/Admin/assets/cockpit-shell.css', import.meta.url), 'utf8')
  const router = await readFile(new URL('../src/router.js', import.meta.url), 'utf8')
  const fixture = await readFile(new URL('../../tests/fixtures/admin-shell-layout.html', import.meta.url), 'utf8')

  assert.match(source, /watch\(\(\) => route\.name, \(\) => applyPrimaryArea\(route\)\)/)
  assert.match(source, /current\.name === 'dashboard'\) return 'overview'/)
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
})

test('shared shell helper restores the saved native theme and selects a safe narrow fixture mode', async () => {
  const helper = await readFile(new URL('../../src/Admin/assets/cockpit-shell.js', import.meta.url), 'utf8')
  const root = { dataset: {} }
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

test('scoped dark controls use readable text tokens and resist WordPress form backgrounds', async () => {
  const source = await readFile(new URL('../src/App.vue', import.meta.url), 'utf8')

  assert.match(source, /--text-muted:\s+rgba\(224,221,213,0\.52\)/)
  assert.match(source, /#abilities-kl-app \.kl-search \{[\s\S]*background: var\(--bg-raised\);[\s\S]*color: var\(--text-primary\)/)
  assert.match(source, /#abilities-kl-app \.kl-search::placeholder \{ color: var\(--text-muted\); opacity: 1;/)
  assert.match(source, /#abilities-kl-app \.kl-filter \{[\s\S]*background: var\(--bg-raised\);[\s\S]*color: var\(--text-secondary\)/)
  assert.match(source, /\.kl-theme-btn \{[\s\S]*color: var\(--text-secondary\)/)
})
