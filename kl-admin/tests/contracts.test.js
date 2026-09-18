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

function jsonResponse(data, headers = {}) {
  return new Response(JSON.stringify(data), {
    status: 200,
    headers: { 'Content-Type': 'application/json', ...headers },
  })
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
  for (const call of calls) assert.match(call, /doc\.value\.version\)/)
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
})
