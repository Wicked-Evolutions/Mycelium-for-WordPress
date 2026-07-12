<template>
  <div class="kl-view">
    <!-- Page Header -->
    <div class="kl-page-header">
      <h1 class="kl-page-title">Documents</h1>
      <span style="flex:1"></span>
      <button class="kl-btn kl-btn-primary" @click="showCreate = true">+ Create</button>
    </div>

    <!-- Bulk Action Bar -->
    <div class="kl-bulk-bar" :class="{ visible: selectedIds.length > 0 || bulkProcessed !== null || bulkRequestError }">
      <template v-if="selectedIds.length > 0">
        <span class="kl-bulk-count">{{ selectedIds.length }} selected</span>
        <button class="kl-btn kl-btn-sm kl-btn-secondary" :disabled="bulkRunning" @click="bulkAddTags">Add Tags</button>
        <button class="kl-btn kl-btn-sm kl-btn-secondary" :disabled="bulkRunning" @click="bulkChangeStatus">Change Status</button>
        <button class="kl-btn kl-btn-sm kl-btn-danger" :disabled="bulkRunning" @click="bulkArchive">Archive</button>
      </template>
      <span v-if="bulkProcessed !== null" class="kl-bulk-feedback">{{ bulkProcessed }} processed</span>
      <span v-if="bulkRequestError" class="kl-bulk-feedback is-error" role="alert">{{ bulkRequestError }}</span>
    </div>
    <ul v-if="bulkErrors.length" class="kl-bulk-errors" role="alert">
      <li v-for="error in bulkErrors" :key="`${error.id}-${error.code}`">
        Document {{ error.id }}: {{ error.error || error.code || 'Unknown error' }}
      </li>
    </ul>

    <!-- Toolbar -->
    <div class="kl-toolbar">
      <input
        type="search"
        class="kl-search"
        placeholder="Search documents…"
        v-model="searchInput"
        @input="onSearchInput"
      />
      <select class="kl-filter" v-model="store.filters.doc_type" @change="applyFilters">
        <option value="">All Types</option>
        <option v-for="t in docTypes" :key="t" :value="t">{{ t }}</option>
      </select>
      <select class="kl-filter" v-model="store.filters.status" @change="applyFilters">
        <option value="">All Statuses</option>
        <option value="active">active</option>
        <option value="draft">draft</option>
        <option value="seed">seed</option>
        <option value="archived">archived</option>
      </select>
      <select class="kl-filter" v-model="store.filters.tags" @change="applyFilters">
        <option value="">All Tags</option>
        <option v-for="tag in tagsStore.items" :key="tag.id" :value="tag.id">{{ tag.title }}</option>
      </select>
    </div>

    <!-- Table -->
    <div class="kl-table-wrap" v-loading="store.loading">
      <table class="kl-table">
        <thead>
          <tr>
            <th class="col-check">
              <input type="checkbox" :checked="allSelected" @change="toggleAll" />
            </th>
            <th @click="sort('title')" style="cursor:pointer">Title</th>
            <th>Type</th>
            <th>Tags</th>
            <th @click="sort('status')" style="cursor:pointer">Status</th>
            <th>Source</th>
            <th @click="sort('updated_at')" style="cursor:pointer">Updated</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="doc in store.items"
            :key="doc.id"
            @click="goToDetail(doc.id)"
          >
            <td class="col-check" @click.stop>
              <input
                type="checkbox"
                :checked="selectedIds.includes(doc.id)"
                @change="toggleSelect(doc.id)"
              />
            </td>
            <td class="kl-cell-title">{{ doc.title }}</td>
            <td><TypeBadge :type="doc.doc_type" /></td>
            <td>
              <div class="kl-tags-row">
                <TagChip
                  v-for="tag in (doc.tags || [])"
                  :key="tag.id || tag.slug"
                  :label="tag.title || tag.slug"
                  :color="tag.color || ''"
                />
              </div>
            </td>
            <td><StatusBadge :value="doc.status" /></td>
            <td class="kl-cell-muted">{{ doc.source || 'plugin' }}</td>
            <td class="kl-cell-mono kl-cell-muted">{{ formatDate(doc.updated_at) }}</td>
          </tr>
          <tr v-if="!store.loading && store.items.length === 0">
            <td colspan="7" style="text-align:center; padding:40px; color:var(--text-muted);">
              No documents found.
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <!-- Pagination -->
    <Pagination
      :page="store.page"
      :per-page="store.perPage"
      :total="store.total"
      @update:page="changePage"
    />

    <!-- Bulk Tag Dialog -->
    <el-dialog v-model="showBulkTags" title="Add Tags" width="400px">
      <el-select
        v-model="bulkTagSelection"
        multiple
        filterable
        placeholder="Select tags"
        style="width:100%"
      >
        <el-option
          v-for="tag in tagsStore.items"
          :key="tag.id"
          :label="tag.title"
          :value="tag.id"
        />
      </el-select>
      <template #footer>
        <el-button @click="showBulkTags = false">Cancel</el-button>
        <el-button type="primary" @click="confirmBulkTags">Apply</el-button>
      </template>
    </el-dialog>

    <!-- Bulk Status Dialog -->
    <el-dialog v-model="showBulkStatus" title="Change Status" width="360px">
      <el-select v-model="bulkStatusSelection" placeholder="Select status" style="width:100%">
        <el-option value="active" label="Active" />
        <el-option value="draft" label="Draft" />
        <el-option value="seed" label="Seed" />
        <el-option value="archived" label="Archived" />
      </el-select>
      <template #footer>
        <el-button @click="showBulkStatus = false">Cancel</el-button>
        <el-button type="primary" @click="confirmBulkStatus">Apply</el-button>
      </template>
    </el-dialog>

    <!-- Create Document Dialog -->
    <el-dialog v-model="showCreate" title="Create Document" width="560px">
      <div class="kl-create-form">
        <div class="kl-form-row">
          <label class="kl-form-label">Title</label>
          <el-input v-model="newDoc.title" placeholder="Document title" />
        </div>
        <div class="kl-form-row">
          <label class="kl-form-label">Type</label>
          <el-select v-model="newDoc.doc_type" placeholder="Select type" style="width:100%">
            <el-option v-for="t in docTypes" :key="t" :value="t" :label="t" />
          </el-select>
        </div>
        <div class="kl-form-row">
          <label class="kl-form-label">Slug</label>
          <el-input v-model="newDoc.slug" placeholder="Auto-generated from title if empty" />
        </div>
        <div class="kl-form-row">
          <label class="kl-form-label">Status</label>
          <el-select v-model="newDoc.status" style="width:100%">
            <el-option value="active" label="Active" />
            <el-option value="draft" label="Draft" />
            <el-option value="seed" label="Seed" />
          </el-select>
        </div>
        <div class="kl-form-row">
          <label class="kl-form-label">Source</label>
          <el-select v-model="newDoc.source" style="width:100%">
            <el-option value="human" label="Human" />
            <el-option value="ai" label="AI" />
            <el-option value="plugin" label="Plugin" />
          </el-select>
        </div>
        <div class="kl-form-row">
          <label class="kl-form-label">Tags</label>
          <el-select
            v-model="newDoc.tag_ids"
            multiple
            filterable
            placeholder="Select tags"
            style="width:100%"
          >
            <el-option
              v-for="tag in tagsStore.items"
              :key="tag.id"
              :label="tag.title"
              :value="tag.id"
            />
          </el-select>
        </div>
        <div class="kl-form-row">
          <label class="kl-form-label">Excerpt</label>
          <el-input v-model="newDoc.excerpt" type="textarea" :rows="2" placeholder="Short description" />
        </div>
        <div class="kl-form-row">
          <label class="kl-form-label">Content</label>
          <el-input v-model="newDoc.content" type="textarea" :rows="6" placeholder="Document content (markdown)" />
        </div>
      </div>
      <template #footer>
        <el-button @click="showCreate = false">Cancel</el-button>
        <el-button type="primary" :disabled="!newDoc.title || !newDoc.doc_type" @click="confirmCreate">Create</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { ref, reactive, computed, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { useDocumentsStore, useTagsStore } from '../stores/index.js'
import { bulkActionOutcome } from '../stores/documents.js'
import TypeBadge from '../components/TypeBadge.vue'
import StatusBadge from '../components/StatusBadge.vue'
import TagChip from '../components/TagChip.vue'
import Pagination from '../components/Pagination.vue'

const router = useRouter()
const store = useDocumentsStore()
const tagsStore = useTagsStore()

const searchInput = ref(store.filters.search)
const selectedIds = ref([])
const showCreate = ref(false)

const defaultDoc = () => ({
  title: '',
  doc_type: '',
  slug: '',
  status: 'draft',
  source: 'human',
  content: '',
  excerpt: '',
  tag_ids: [],
})
const newDoc = reactive(defaultDoc())

// Bulk action dialogs
const showBulkTags = ref(false)
const showBulkStatus = ref(false)
const bulkTagSelection = ref([])
const bulkStatusSelection = ref('')
const bulkProcessed = ref(null)
const bulkErrors = ref([])
const bulkRequestError = ref('')
const bulkRunning = ref(false)

const docTypes = [
  'skill', 'agent', 'knowledge', 'course', 'config',
  'diagnostic', 'boot', 'essence', 'template',
  'site-identity', 'site-state', 'capabilities',
]

const allSelected = computed(() =>
  store.items.length > 0 && store.items.every(d => selectedIds.value.includes(d.id))
)

let searchTimer = null
function onSearchInput() {
  clearTimeout(searchTimer)
  searchTimer = setTimeout(() => {
    store.setFilter('search', searchInput.value)
    store.fetchDocuments()
  }, 400)
}

function applyFilters() {
  store.page = 1
  store.fetchDocuments()
}

function sort(field) {
  store.setSort(field)
  store.fetchDocuments()
}

function changePage(p) {
  store.setPage(p)
  store.fetchDocuments()
}

function goToDetail(id) {
  router.push(`/documents/${id}`)
}

function toggleSelect(id) {
  const idx = selectedIds.value.indexOf(id)
  if (idx > -1) {
    selectedIds.value.splice(idx, 1)
  } else {
    selectedIds.value.push(id)
  }
}

function toggleAll() {
  const pageIds = new Set(store.items.map((document) => Number(document.id)))
  if (allSelected.value) {
    selectedIds.value = selectedIds.value.filter((id) => !pageIds.has(Number(id)))
  } else {
    selectedIds.value = [
      ...selectedIds.value,
      ...store.items.map((document) => document.id).filter((id) => !selectedIds.value.includes(id)),
    ]
  }
}

function bulkAddTags() {
  bulkTagSelection.value = []
  showBulkTags.value = true
}

async function confirmBulkTags() {
  if (await runBulkAction('tag', { tag_ids: bulkTagSelection.value })) {
    showBulkTags.value = false
  }
}

function bulkChangeStatus() {
  bulkStatusSelection.value = ''
  showBulkStatus.value = true
}

async function confirmBulkStatus() {
  if (await runBulkAction('status', { status: bulkStatusSelection.value })) {
    showBulkStatus.value = false
  }
}

async function bulkArchive() {
  await runBulkAction('archive')
}

async function runBulkAction(action, extra = {}) {
  const attemptedIds = [...selectedIds.value]
  bulkProcessed.value = null
  bulkErrors.value = []
  bulkRequestError.value = ''
  bulkRunning.value = true

  try {
    const result = await store.bulkAction(action, attemptedIds, extra)
    const outcome = bulkActionOutcome(attemptedIds, result)
    bulkProcessed.value = outcome.processed
    bulkErrors.value = outcome.errors
    selectedIds.value = outcome.retainedIds

    try {
      await store.fetchDocuments()
    } catch (error) {
      bulkRequestError.value = 'Bulk action completed, but the document list could not be refreshed.'
    }
    return true
  } catch (error) {
    bulkRequestError.value = `Bulk action failed: ${error?.message || 'Request failed.'}`
    return false
  } finally {
    bulkRunning.value = false
  }
}

async function confirmCreate() {
  const payload = { ...newDoc }
  if (!payload.slug) delete payload.slug
  const created = await store.createDocument(payload)
  showCreate.value = false
  Object.assign(newDoc, defaultDoc())
  if (created?.id) {
    router.push(`/documents/${created.id}`)
  } else {
    store.fetchDocuments()
  }
}

function formatDate(dateStr) {
  if (!dateStr) return '—'
  const d = new Date(dateStr)
  const now = new Date()
  const diffMs = now - d
  const diffDays = Math.floor(diffMs / 86400000)
  if (diffDays === 0) return 'Today'
  if (diffDays === 1) return '1d ago'
  if (diffDays < 7) return `${diffDays}d ago`
  return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' })
}

onMounted(() => {
  store.fetchDocuments()
  tagsStore.fetchTags()
})
</script>

<style scoped>
.kl-bulk-feedback {
  margin-left: auto;
  color: var(--text-secondary);
  font-family: var(--font-mono);
  font-size: .75rem;
}

.kl-bulk-feedback.is-error,
.kl-bulk-errors {
  color: var(--sev-action);
}

.kl-bulk-errors {
  margin: 0;
  padding: 8px var(--content-pad) 8px calc(var(--content-pad) + 18px);
  border-bottom: 1px solid var(--border-default);
  background: var(--bg-elevated);
  font-family: var(--font-mono);
  font-size: .75rem;
  line-height: 1.6;
}
</style>
