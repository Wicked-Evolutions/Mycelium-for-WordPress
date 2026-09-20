<template>
  <div class="kl-view">
    <div class="kl-page-header">
      <h1 class="kl-page-title">Work history</h1>
      <span style="flex:1"></span>
      <span class="kl-cell-muted">Read-only work summaries — not chat conversations</span>
    </div>

    <div class="kl-toolbar">
      <select v-model="store.filters.agent_type" class="kl-filter" aria-label="Filter work history by agent type" @change="applyFilters">
        <option value="">All agent types</option>
        <option v-for="agent in agentTypes" :key="agent" :value="agent">{{ agent }}</option>
      </select>
      <select v-model="store.filters.date_range" class="kl-filter" aria-label="Filter work history by date range" @change="applyFilters">
        <option value="">All time</option>
        <option value="7">Last 7 days</option>
        <option value="30">Last 30 days</option>
        <option value="90">Last 90 days</option>
      </select>
      <span v-if="store.filters.document_id" class="kl-cell-muted">Filtered to document #{{ store.filters.document_id }}</span>
    </div>

    <p v-if="store.error" class="kl-request-error" role="alert">
      Work history could not be loaded: {{ store.error }}
      <button class="kl-btn kl-btn-sm" @click="load">Retry</button>
    </p>
    <p v-if="relationshipError" class="kl-request-error" role="alert">{{ relationshipError }}</p>
    <p v-if="focusError" class="kl-request-error" role="alert">
      The selected session could not be loaded: {{ focusError }}
      <button class="kl-btn kl-btn-sm" @click="loadFocusedSession">Retry</button>
    </p>

    <section v-if="focusedSession" class="kl-focused-session">
      <div class="kl-section-title">Selected session #{{ focusedSession.session_id || focusedSession.id }}</div>
      <SessionDetails :session="focusedSession" />
    </section>

    <div class="kl-table-wrap" v-loading="store.loading">
      <table class="kl-table">
        <thead>
          <tr>
            <th>Expand</th><th>Session ID</th><th>Agent</th><th>Model</th><th>Started</th><th>Duration</th><th>Summary</th><th>Findings</th>
          </tr>
        </thead>
        <tbody>
          <template v-for="session in store.items" :key="session.id">
            <tr>
              <td><button class="kl-btn kl-btn-sm" type="button" :aria-expanded="expandedId === session.id" :aria-label="`${expandedId === session.id ? 'Collapse' : 'Expand'} session ${session.session_id || session.id}`" @click="toggleExpand(session.id)">{{ expandedId === session.id ? '−' : '+' }}</button></td>
              <td class="kl-cell-mono">#{{ session.session_id || session.id }}</td>
              <td><span class="kl-badge badge-agent-type">{{ session.agent_type || 'unknown' }}</span></td>
              <td class="kl-cell-mono kl-cell-muted">{{ session.model || '—' }}</td>
              <td class="kl-cell-mono kl-cell-muted">{{ formatDateTime(session.started_at || session.created_at) }}</td>
              <td class="kl-cell-mono kl-cell-muted">{{ formatDuration(sessionDurationMinutes(session)) }}</td>
              <td>{{ truncate(session.summary, 90) }}</td>
              <td class="kl-cell-mono">{{ session.observation_count ?? (Array.isArray(session.findings) ? session.findings.length : 0) }}</td>
            </tr>
            <tr v-if="expandedId === session.id" class="kl-expand-row">
              <td colspan="8"><SessionDetails :session="session" /></td>
            </tr>
          </template>
          <tr v-if="!store.loading && !store.error && store.items.length === 0"><td colspan="8" class="kl-empty-cell">No work summaries found.</td></tr>
        </tbody>
      </table>
    </div>
    <Pagination :page="store.page" :per-page="store.perPage" :total="store.total" @update:page="changePage" @update:per-page="changePerPage" />
  </div>
</template>

<script setup>
import { onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api.js'
import { useSessionsStore } from '../stores/index.js'
import Pagination from '../components/Pagination.vue'
import SessionDetails from '../components/SessionDetails.vue'
import { sessionDurationMinutes } from '../utils/sessionDetail.js'

const store = useSessionsStore()
const route = useRoute()
const expandedId = ref(null)
const focusedSession = ref(null)
const focusError = ref('')
const relationshipError = ref('')
let focusRequest = 0

const agentTypes = ['diagnostician', 'publisher', 'designer', 'maintainer', 'operator']

function syncRouteFilters() {
  const hasDocument = Object.prototype.hasOwnProperty.call(route.query, 'document_id')
  const rawId = route.query.document_id
  const id = typeof rawId === 'string' && /^\d+$/.test(rawId) ? Number(rawId) : NaN
  relationshipError.value = ''
  store.filters.document_id = ''
  if (!hasDocument) return true
  if (!Number.isSafeInteger(id) || id <= 0) {
    relationshipError.value = 'The supplied document relationship is invalid; no unfiltered work history was loaded.'
    return false
  }
  // A document relationship is a distinct summary scope. Do not carry a
  // publisher/date filter from the unscoped list into it and hide every row.
  store.filters.agent_type = ''
  store.filters.date_range = ''
  store.filters.document_id = id
  return true
}

function selectedSessionId() {
  const id = Number(route.query.session)
  return Number.isInteger(id) && id > 0 ? id : null
}

function load() {
  if (relationshipError.value) return Promise.resolve()
  return store.fetchSessions().catch(() => undefined)
}

async function loadFocusedSession() {
  if (relationshipError.value) return
  const id = selectedSessionId()
  const request = ++focusRequest
  focusedSession.value = null
  focusError.value = ''
  if (!id) return

  try {
    const session = await api.get(`sessions/${id}`)
    if (request !== focusRequest) return
    focusedSession.value = session
    expandedId.value = session.id
  } catch (error) {
    if (request !== focusRequest) return
    focusError.value = error?.message || 'Request failed.'
  }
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
  if (!relationshipError.value) return store.fetchSessions(1, perPage).catch(() => undefined)
}

function toggleExpand(id) {
  expandedId.value = expandedId.value === id ? null : id
}

function truncate(value, length) {
  return !value ? '—' : (value.length > length ? `${value.slice(0, length)}…` : value)
}

function formatDuration(value) {
  return value === null || value === undefined ? '—' : `${value} min`
}

function formatDateTime(value) {
  return !value ? '—' : new Date(value).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' })
}

function invalidateInvalidRelationship() {
  store.invalidateReads()
  expandedId.value = null
  focusedSession.value = null
  focusError.value = ''
  ++focusRequest
}

watch(() => route.fullPath, () => {
  if (!syncRouteFilters()) {
    invalidateInvalidRelationship()
    return
  }
  store.page = 1
  load()
  loadFocusedSession()
})

onMounted(() => {
  if (!syncRouteFilters()) {
    invalidateInvalidRelationship()
    return
  }
  load()
  loadFocusedSession()
})
</script>

<style scoped>
.kl-request-error { color: var(--sev-action); margin: 16px var(--content-pad); }
.kl-empty-cell { text-align: center; padding: 40px; color: var(--text-muted); }
.kl-focused-session { margin: 16px var(--content-pad); padding: 16px; border: 1px solid var(--border); border-radius: 6px; }
.kl-detail-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px 24px; }
.kl-detail-grid strong { display: block; font-size: .6875rem; text-transform: uppercase; color: var(--text-muted); }
.kl-related-link { margin-right: 8px; }
</style>
