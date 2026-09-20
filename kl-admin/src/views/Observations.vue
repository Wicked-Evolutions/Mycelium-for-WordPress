<template>
  <div class="kl-view">
    <div class="kl-page-header">
      <h1 class="kl-page-title">Findings</h1>
      <span style="flex:1"></span>
      <span v-if="store.filters.document_id" class="kl-cell-muted">From sessions that modified document #{{ store.filters.document_id }}</span>
      <span v-else-if="store.filters.session_id" class="kl-cell-muted">From session {{ store.filters.session_id }}</span>
    </div>

    <div class="kl-bulk-bar" :class="{ visible: selectedIds.length || bulkProcessed !== null || bulkRequestError }">
      <span class="kl-bulk-count">{{ selectedIds.length }} selected</span>
      <button class="kl-btn kl-btn-sm kl-btn-success" :disabled="mutationPending || !selectedIds.length" @click="bulk('resolve')">Resolve</button>
      <button class="kl-btn kl-btn-sm kl-btn-secondary" :disabled="mutationPending || !selectedIds.length" @click="bulk('defer')">Defer</button>
      <button class="kl-btn kl-btn-sm kl-btn-secondary" :disabled="mutationPending || !selectedIds.length" @click="bulk('wont_fix')">Won’t fix</button>
      <span v-if="bulkProcessed !== null">{{ bulkProcessed }} processed.</span>
      <span v-if="bulkRequestError" class="is-error" role="alert">{{ bulkRequestError }}</span>
    </div>
    <ul v-if="bulkErrors.length" class="kl-bulk-errors" role="alert">
      <li v-for="error in bulkErrors" :key="error.id">Finding #{{ error.id }}: {{ error.error || error.code || 'Unknown error' }}</li>
    </ul>

    <div class="kl-toolbar">
      <select v-model="store.filters.status" class="kl-filter" aria-label="Filter findings by status" @change="applyFilters">
        <option value="all">All statuses</option><option value="open">Open</option><option value="resolved">Resolved</option><option value="deferred">Deferred</option><option value="wont_fix">Won’t fix</option>
      </select>
      <select v-model="store.filters.category" class="kl-filter" aria-label="Filter findings by category" @change="applyFilters">
        <option value="">All categories</option><option v-for="category in categories" :key="category" :value="category">{{ category }}</option>
      </select>
      <select v-model="store.filters.severity" class="kl-filter" aria-label="Filter findings by severity" @change="applyFilters">
        <option value="">All severities</option><option value="action_needed">Action needed</option><option value="attention">Attention</option><option value="info">Info</option>
      </select>
    </div>

    <p v-if="relationshipError" class="kl-request-error" role="alert">{{ relationshipError }}</p>
    <p v-else-if="store.error" class="kl-request-error" role="alert">
      Findings could not be loaded: {{ store.error }}
      <button class="kl-btn kl-btn-sm" @click="load">Retry</button>
    </p>

    <div class="kl-table-wrap" v-loading="store.loading">
      <table class="kl-table">
        <thead>
          <tr>
            <th><input aria-label="Select visible findings" type="checkbox" :disabled="mutationPending" :checked="allSelected" @change="toggleAll"></th>
            <th>Expand</th><th>Severity</th><th>Category</th><th>Description</th><th>Status</th><th>Session</th><th>Created</th><th>Actions</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="finding in store.items" :key="finding.id">
            <tr :style="{ opacity: isClosed(finding) ? .65 : 1 }">
              <td @click.stop><input :aria-label="`Select finding ${finding.id}`" type="checkbox" :disabled="mutationPending" :checked="selectedIds.includes(finding.id)" @change="toggleSelect(finding.id)"></td>
              <td><button class="kl-btn kl-btn-sm" :aria-label="`${expandedId === finding.id ? 'Collapse' : 'Expand'} finding ${finding.id}`" :aria-expanded="expandedId === finding.id" @click="toggleExpand(finding.id)">{{ expandedId === finding.id ? '−' : '+' }}</button></td>
              <td><span class="kl-badge" :class="`badge-${finding.severity || 'info'}`">{{ (finding.severity || 'info').replace(/_/g, ' ') }}</span></td>
              <td><span class="kl-badge badge-agent-type">{{ finding.category || 'general' }}</span></td>
              <td>{{ truncate(finding.description, 90) }}</td>
              <td><span class="kl-badge" :class="`badge-${finding.status || 'open'}`">{{ (finding.status || 'open').replace(/_/g, ' ') }}</span></td>
              <td class="kl-cell-mono">#{{ finding.session_id || '—' }}</td>
              <td class="kl-cell-mono kl-cell-muted">{{ formatDate(finding.created_at) }}</td>
              <td>
                <template v-if="finding.status === 'open'">
                  <button class="kl-btn kl-btn-sm kl-btn-success" :disabled="mutationPending" @click="openResolve(finding)">Resolve</button>
                  <button class="kl-btn kl-btn-sm kl-btn-ghost" :disabled="mutationPending" @click="single('defer', finding.id)">Defer</button>
                </template>
                <span v-else class="kl-cell-muted">{{ formatDate(finding.resolved_at || finding.updated_at) }}</span>
              </td>
            </tr>
            <tr v-if="expandedId === finding.id" class="kl-expand-row"><td colspan="9"><div class="kl-expand-content">
              <strong>Complete description</strong><p>{{ finding.description || 'No description recorded.' }}</p>
              <div class="kl-detail-grid">
                <div><strong>Source diagnostic</strong><span>{{ finding.source_diagnostic || '—' }}</span></div>
                <div><strong>Full session ID</strong><span class="kl-cell-mono">{{ finding.session_id || '—' }}</span></div>
                <div><strong>Created</strong><span>{{ formatFullDate(finding.created_at) }}</span></div>
                <div><strong>Resolved</strong><span>{{ formatFullDate(finding.resolved_at) }}</span></div>
              </div>
              <strong>Resolution note</strong><p>{{ finding.resolution_note || 'No note recorded.' }}</p>
            </div></td></tr>
          </template>
          <tr v-if="!store.loading && !store.error && !store.items.length"><td colspan="9" class="kl-empty-cell">No findings match these filters.</td></tr>
        </tbody>
      </table>
    </div>
    <Pagination :page="store.page" :per-page="store.perPage" :total="store.total" @update:page="changePage" @update:per-page="changePerPage" />

    <el-dialog
      v-model="showResolve"
      title="Resolve finding"
      width="min(480px, calc(100vw - 32px))"
      :before-close="beforeResolveClose"
      :close-on-click-modal="!mutationPending"
      :close-on-press-escape="!mutationPending"
      :show-close="!mutationPending"
    >
      <p>{{ resolveTarget?.description }}</p>
      <el-input v-model="resolveNote" type="textarea" :rows="3" :disabled="mutationPending" placeholder="Resolution note (optional)" />
      <p v-if="resolveError" class="is-error" role="alert">{{ resolveError }}</p>
      <template #footer>
        <el-button :disabled="mutationPending" @click="closeResolve">Cancel</el-button>
        <el-button type="primary" :loading="mutationPending" :disabled="mutationPending" @click="confirmResolve">Resolve</el-button>
      </template>
    </el-dialog>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useObservationsStore } from '../stores/index.js'
import { observationBulkOutcome } from '../utils/activity.js'
import Pagination from '../components/Pagination.vue'

const store = useObservationsStore()
const route = useRoute()
const selectedIds = ref([])
const expandedId = ref(null)
const showResolve = ref(false)
const resolveTarget = ref(null)
const resolveNote = ref('')
const resolveError = ref('')
const mutationPending = ref(false)
const bulkErrors = ref([])
const bulkProcessed = ref(null)
const bulkRequestError = ref('')
const relationshipError = ref('')
const relationshipGeneration = ref(0)
const categories = ['technical', 'strategic', 'security', 'content', 'design']

const allSelected = computed(() => store.items.length > 0 && store.items.every((item) => selectedIds.value.includes(item.id)))

function syncRouteFilters() {
  const hasDocument = Object.prototype.hasOwnProperty.call(route.query, 'document_id')
  const hasSession = Object.prototype.hasOwnProperty.call(route.query, 'session_id')
  const documentId = Number(route.query.document_id)
  const sessionId = typeof route.query.session_id === 'string' ? route.query.session_id.trim() : ''

  relationshipError.value = ''
  store.filters.document_id = ''
  store.filters.session_id = ''
  store.filters.category = ''
  store.filters.severity = ''

  if (hasDocument && (!Number.isInteger(documentId) || documentId <= 0)) {
    relationshipError.value = 'The supplied document relationship is invalid; no unfiltered findings were loaded.'
    return false
  }
  if (hasSession && (!sessionId || sessionId === '0')) {
    relationshipError.value = 'The supplied session relationship is invalid; no unfiltered findings were loaded.'
    return false
  }

  if (hasDocument) store.filters.document_id = documentId
  if (hasSession) store.filters.session_id = sessionId
  store.filters.status = hasDocument || hasSession ? 'all' : validStatus(route.query.status)
  if (!hasDocument && !hasSession) store.filters.severity = validSeverity(route.query.severity)
  return true
}

function validStatus(status) {
  return ['all', 'open', 'resolved', 'deferred', 'wont_fix'].includes(status) ? status : 'open'
}

function validSeverity(severity) {
  return ['action_needed', 'attention', 'info'].includes(severity) ? severity : ''
}

function mutationCanApply(generation) {
  return generation === relationshipGeneration.value && !relationshipError.value
}

function load() {
  if (relationshipError.value) return Promise.resolve()
  return store.fetchObservations().catch(() => undefined)
}

function applyFilters() {
  store.page = 1
  load()
}

function changePage(page) {
  store.setPage(page)
  load()
}

function changePerPage(perPage) {
  if (!relationshipError.value) return store.fetchObservations(1, perPage).catch(() => undefined)
}

function toggleSelect(id) {
  if (mutationPending.value) return
  selectedIds.value = selectedIds.value.includes(id) ? selectedIds.value.filter((selected) => selected !== id) : [...selectedIds.value, id]
}

function toggleAll() {
  if (mutationPending.value) return
  selectedIds.value = allSelected.value
    ? selectedIds.value.filter((id) => !store.items.some((item) => item.id === id))
    : [...new Set([...selectedIds.value, ...store.items.map((item) => item.id)])]
}

function toggleExpand(id) {
  expandedId.value = expandedId.value === id ? null : id
}

function isClosed(finding) {
  return ['resolved', 'wont_fix', 'deferred'].includes(finding.status)
}

function clearActionFeedback() {
  bulkErrors.value = []
  bulkProcessed.value = null
  bulkRequestError.value = ''
}

function openResolve(finding) {
  if (mutationPending.value) return
  resolveTarget.value = { id: finding.id, description: finding.description }
  resolveNote.value = ''
  resolveError.value = ''
  showResolve.value = true
}

function closeResolve() {
  if (mutationPending.value) return
  showResolve.value = false
  resolveTarget.value = null
  resolveError.value = ''
}

function beforeResolveClose(done) {
  if (!mutationPending.value) done()
}

function applyLocalMutation(ids, action, note = '') {
  const status = action === 'resolve' ? 'resolved' : action === 'defer' ? 'deferred' : 'wont_fix'
  const at = new Date().toISOString()
  store.items = store.items.map((item) => ids.includes(item.id)
    ? { ...item, status, resolved_at: at, resolution_note: note || item.resolution_note }
    : item)
}

async function confirmResolve() {
  if (!resolveTarget.value || mutationPending.value) return

  const target = { ...resolveTarget.value }
  const note = resolveNote.value
  const generation = relationshipGeneration.value
  mutationPending.value = true
  resolveError.value = ''
  clearActionFeedback()

  try {
    const updated = await store.resolveObservation(target.id, note)
    if (!mutationCanApply(generation)) return
    applyLocalMutation([target.id], 'resolve', note)
    if (updated) {
      store.items = store.items.map((item) => item.id === target.id ? { ...item, ...updated } : item)
    }
    closeResolveAfterSuccess()
    await refreshAfterMutation([], generation)
  } catch (error) {
    if (!mutationCanApply(generation)) return
    resolveError.value = `Resolve failed: ${error?.message || 'Request failed.'}`
  } finally {
    mutationPending.value = false
  }
}

function closeResolveAfterSuccess() {
  showResolve.value = false
  resolveTarget.value = null
  resolveError.value = ''
}

async function single(action, id) {
  if (mutationPending.value) return
  await bulk(action, [id])
}

async function bulk(action, ids = selectedIds.value) {
  if (mutationPending.value || !ids.length) return

  const attempted = [...ids]
  const generation = relationshipGeneration.value
  mutationPending.value = true
  clearActionFeedback()

  try {
    const outcome = observationBulkOutcome(attempted, await store.bulkAction(action, attempted))
    if (!mutationCanApply(generation)) return
    applyLocalMutation(outcome.confirmedIds, action)
    bulkProcessed.value = outcome.processed
    bulkErrors.value = outcome.errors
    selectedIds.value = outcome.retainedIds
    await refreshAfterMutation(outcome.retainedIds, generation)
  } catch (error) {
    if (!mutationCanApply(generation)) return
    bulkRequestError.value = `Bulk action failed: ${error?.message || 'Request failed.'}`
  } finally {
    mutationPending.value = false
  }
}

async function refreshAfterMutation(retainedIds, generation) {
  if (!mutationCanApply(generation)) return
  try {
    await store.fetchObservations()
    if (!mutationCanApply(generation)) return
  } catch {
    if (!mutationCanApply(generation)) return
    bulkRequestError.value = 'The update was confirmed, but the findings list could not be refreshed. Retry only reloads the list.'
    selectedIds.value = retainedIds
  }
}

function truncate(value, length) {
  return !value ? '—' : value.length > length ? `${value.slice(0, length)}…` : value
}

function formatDate(value) {
  return !value ? '—' : new Date(value).toLocaleDateString()
}

function formatFullDate(value) {
  return !value ? '—' : new Date(value).toLocaleString()
}

function invalidateInvalidRelationship() {
  store.invalidateReads()
  selectedIds.value = []
  expandedId.value = null
  showResolve.value = false
  resolveTarget.value = null
  resolveError.value = ''
}

watch(() => route.fullPath, () => {
  relationshipGeneration.value += 1
  invalidateInvalidRelationship()
  if (!syncRouteFilters()) {
    return
  }
  store.page = 1
  selectedIds.value = []
  load()
})

onMounted(() => {
  if (!syncRouteFilters()) {
    invalidateInvalidRelationship()
    return
  }
  load()
})

onBeforeUnmount(() => {
  relationshipGeneration.value += 1
  store.invalidateReads()
})
</script>

<style scoped>
.kl-request-error, .is-error, .kl-bulk-errors { color: var(--sev-action); }
.kl-request-error { margin: 16px var(--content-pad); }
.kl-bulk-errors { margin: 0 var(--content-pad) 12px; }
.kl-empty-cell { text-align: center; padding: 40px; color: var(--text-muted); }
.kl-detail-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; }
.kl-detail-grid strong { display: block; color: var(--text-muted); font-size: .6875rem; text-transform: uppercase; }
</style>
