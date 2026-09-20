<template>
  <div class="kl-view">
    <div class="kl-page-header">
      <div><h1 class="kl-page-title">Diagnostics</h1><p class="kl-page-subtitle">Technical evidence when you need to investigate.</p></div>
    </div>

    <p v-if="error" class="kl-request-error" role="alert">
      {{ error }} <button class="kl-btn kl-btn-sm" @click="load">Retry</button>
    </p>

    <div class="kl-diagnostic-body">
      <div class="kl-diagnostic-links">
        <router-link :to="{ name: 'activity' }"><div><strong>Ability execution details</strong><p>Inspect individual calls, outcomes and execution evidence.</p></div><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></router-link>
        <a v-if="transportUrl" :href="transportUrl"><div><strong>MCP transport &amp; connections</strong><p>Check connection health and authentication diagnostics.</p></div><span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></a>
      </div>
    <details v-if="dashboard" class="kl-diagnostic-disclosure">
      <summary><strong>Site activity &amp; record totals</strong><span>Knowledge, sessions, findings and recent evidence</span></summary>
      <div class="kl-stats-grid">
        <div class="kl-stat-card">
          <div class="kl-stat-label">Non-archived documents</div>
          <div class="kl-stat-value">{{ dashboard.documents?.total || 0 }}</div>
          <div class="kl-stat-sub"><span v-for="(count, status) in dashboard.documents?.by_status" :key="status">{{ count }} {{ status }} </span></div>
        </div>
        <div class="kl-stat-card">
          <div class="kl-stat-label">Sessions</div>
          <div class="kl-stat-value">{{ dashboard.sessions?.total || 0 }}</div>
          <div class="kl-stat-sub">{{ dashboard.sessions?.last_7d || 0 }} / 7d · {{ dashboard.sessions?.last_30d || 0 }} / 30d</div>
        </div>
        <div class="kl-stat-card">
          <div class="kl-stat-label">Open findings</div>
          <div class="kl-stat-value">{{ dashboard.observations?.open || 0 }}</div>
          <div class="kl-stat-sub">{{ dashboard.observations?.by_severity?.action_needed || 0 }} action · {{ dashboard.observations?.by_severity?.attention || 0 }} attention · {{ dashboard.observations?.by_severity?.info || 0 }} info</div>
        </div>
        <div class="kl-stat-card">
          <div class="kl-stat-label">Tags</div>
          <div class="kl-stat-value">{{ dashboard.tags?.total || 0 }}</div>
          <div class="kl-stat-sub">{{ dashboard.tags?.assignments || 0 }} assignments</div>
        </div>
        <div class="kl-stat-card">
          <div class="kl-stat-label">Executions</div>
          <div class="kl-stat-value">{{ dashboard.activity?.total || 0 }}</div>
          <div class="kl-stat-sub">{{ dashboard.activity?.total_error || 0 }} errors · {{ dashboard.activity?.total_compiled || 0 }} compiled ({{ dashboard.activity?.compiled_pct || 0 }}%)</div>
        </div>
      </div>

      <div class="kl-dashboard-grid">
        <section>
          <div class="kl-section-title">Documents by type</div>
          <p v-for="(count, type) in dashboard.documents?.by_type" :key="type">{{ type }}: {{ count }}</p>
          <div class="kl-section-title">Caller origins</div>
          <p v-for="(count, caller) in dashboard.activity?.caller_origins" :key="caller">{{ caller || 'unknown' }}: {{ count }} ({{ percentage(count, dashboard.activity?.total) }}%)</p>
          <p v-if="!originCount" class="kl-cell-muted">No caller data yet.</p>
          <div class="kl-section-title">Compiled and CRUD</div>
          <p>Compiled: {{ dashboard.activity?.total_compiled || 0 }} · CRUD: {{ crud }}</p>
          <p class="kl-cell-muted">Compiled calls span plugin boundaries; CRUD calls are single-domain operations.</p>
        </section>
        <section>
          <div class="kl-section-title">Cache candidates</div>
          <p class="kl-cell-muted">Candidates require at least 5 successful calls with a response hash.</p>
          <p v-for="candidate in dashboard.activity?.cache_candidates" :key="candidate.name">{{ candidate.name }}: {{ candidate.total_calls }} calls · {{ percentage(candidate.repeat_rate, 1) }}% repeat</p>
          <p v-if="!dashboard.activity?.cache_candidates?.length" class="kl-cell-muted">No cache candidates meet that threshold.</p>
          <div class="kl-section-title">Replaced surfaces / response size</div>
          <p>{{ dashboard.activity?.replaced_unique || 0 }} unique surfaces. Average successful response: {{ bytes(dashboard.activity?.avg_response_bytes) }}.</p>
        </section>
      </div>

      <div class="kl-dashboard-grid">
        <Feed title="Recent sessions" :items="dashboard.sessions?.recent" :label="sessionLabel" :meta="sessionMeta" />
        <Feed title="Recent findings" :items="dashboard.observations?.recent" :label="(item) => item.description || 'Finding without a description'" :meta="(item) => `${item.severity || 'info'} · ${item.category || 'general'} · session ${item.session_id || '—'} · ${item.created_at || 'Date unavailable'}`" />
        <Feed title="Recently modified documents" :items="dashboard.documents?.recent" :label="(item) => item.title || 'Untitled document'" :meta="(item) => `${item.doc_type || 'unknown'} · v${item.version ?? '—'} · ${item.updated_at || 'Date unavailable'}`" :to="(item) => ({ name: 'document-detail', params: { id: item.id } })" />
        <Feed title="Recent ability events" :items="dashboard.activity?.recent" :label="(item) => item.ability_name || 'Unnamed ability'" :meta="(item) => `${item.status || '—'} · ${item.duration_ms || 0}ms${item.error_code ? ` · ${item.error_code}` : ''} · ${item.created_at || 'Date unavailable'}`" :to="() => ({ name: 'activity' })" />
      </div>
    </details>
    <p v-else-if="dashboardError" class="kl-request-error" role="alert">Dashboard aggregates are unavailable: {{ dashboardError }}</p>

    <details v-if="activity" class="kl-diagnostic-disclosure">
      <summary><strong>Performance evidence</strong><span>Execution duration, memory, queries and replaced surfaces</span></summary>
      <p>{{ activity.total_success || 0 }} successful executions · {{ activity.total_error || 0 }} errors · {{ activity.avg_duration || 0 }}ms average duration.</p>
      <div class="kl-dashboard-grid">
        <div><strong>Memory hotspots</strong><p v-for="item in activity.memory_hotspots" :key="item.name">{{ item.name }}: {{ bytes(item.avg_bytes) }} avg / {{ item.count }} calls</p><p v-if="!activity.memory_hotspots?.length" class="kl-cell-muted">No memory hotspots recorded.</p></div>
        <div><strong>Query hotspots</strong><p v-for="item in activity.query_hotspots" :key="item.name">{{ item.name }}: {{ item.avg_queries }} avg / {{ item.count }} calls</p><p v-if="!activity.query_hotspots?.length" class="kl-cell-muted">No query hotspots recorded.</p></div>
        <div><strong>Replaced surfaces</strong><p v-for="item in activity.replaced_surfaces?.top" :key="item.surface">{{ item.surface }}: {{ item.count }} calls</p><p v-if="!activity.replaced_surfaces?.top?.length" class="kl-cell-muted">No replaced surfaces recorded.</p></div>
      </div>
    </details>
    <p v-else-if="activityError" class="kl-request-error" role="alert">Performance evidence is unavailable: {{ activityError }}</p>

    <details v-if="boundary" class="kl-diagnostic-disclosure">
      <summary><strong>Recent boundary events</strong><span>Security and access events recorded by Mycelium</span></summary>
      <p>Total: {{ boundary.total || 0 }}</p>
      <div v-if="boundary.recent?.length" class="kl-feed">
        <div v-for="item in boundary.recent" :key="item.id" class="kl-feed-item"><div class="kl-feed-body"><div class="kl-feed-title">{{ item.event }}</div><div class="kl-feed-sub">{{ item.severity }} · {{ item.created_at }} · IP deliberately truncated: {{ item.ip_truncated || 'not recorded' }}</div></div></div>
      </div>
      <p v-else class="kl-cell-muted">No boundary events recorded.</p>
    </details>
    <p v-else-if="boundaryError" class="kl-request-error" role="alert">Boundary evidence is unavailable: {{ boundaryError }}</p>
    </div>
  </div>
</template>

<script setup>
import { computed, defineComponent, h, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import { api } from '../api.js'

const dashboard = ref(null)
const activity = ref(null)
const boundary = ref(null)
const dashboardError = ref('')
const activityError = ref('')
const boundaryError = ref('')
const error = ref('')
const connectionsUrl = typeof document !== 'undefined' ? document.querySelector('[data-mycelium-area="connections"]')?.href : ''
const transportUrl = connectionsUrl ? (() => { const url = new URL(connectionsUrl); url.searchParams.set('connections_view', 'diagnostics'); return url.href })() : ''

const Feed = defineComponent({
  props: { title: String, items: Array, label: Function, meta: Function, to: Function },
  setup(props) {
    return () => h('section', [
      h('div', { class: 'kl-section-title' }, props.title),
      ...(props.items?.length
        ? props.items.map((item) => {
          const body = h('div', { class: 'kl-feed-body' }, [h('div', { class: 'kl-feed-title' }, props.label(item)), h('div', { class: 'kl-feed-sub' }, props.meta(item))])
          return props.to
            ? h(RouterLink, { class: 'kl-feed-item', key: item.id, to: props.to(item) }, () => body)
            : h('div', { class: 'kl-feed-item', key: item.id }, [body])
        })
        : [h('p', { class: 'kl-cell-muted' }, 'No records.')]),
    ])
  },
})

const crud = computed(() => Math.max(0, Number(dashboard.value?.activity?.total || 0) - Number(dashboard.value?.activity?.total_compiled || 0)))
const originCount = computed(() => Object.keys(dashboard.value?.activity?.caller_origins || {}).length)

function percentage(value, total) {
  const base = Number(total)
  return base > 0 ? Math.round(Number(value || 0) / base * 100) : 0
}

function bytes(value) {
  const number = Number(value || 0)
  return number < 1024 ? `${number} B` : `${(number / 1024).toFixed(1)} KB`
}

function sessionLabel(item) {
  return item.summary || `#${item.session_id || item.id}`
}

function sessionMeta(item) {
  return `${item.agent_type || 'unknown'} · #${item.session_id || item.id || '—'} · ${item.model || 'Model unavailable'} · ${item.started_at || item.created_at || 'Date unavailable'} · ${item.duration_minutes ?? '—'} min`
}

function sourceError(result) {
  return result.status === 'rejected' ? result.reason?.message || 'Request failed.' : ''
}

async function load() {
  error.value = ''
  dashboardError.value = ''
  activityError.value = ''
  boundaryError.value = ''

  const results = await Promise.allSettled([api.get('dashboard/stats'), api.get('activity/stats'), api.get('boundary/stats')])
  dashboard.value = results[0].status === 'fulfilled' ? results[0].value : null
  activity.value = results[1].status === 'fulfilled' ? results[1].value : null
  boundary.value = results[2].status === 'fulfilled' ? results[2].value : null
  dashboardError.value = sourceError(results[0])
  activityError.value = sourceError(results[1])
  boundaryError.value = sourceError(results[2])

  const failures = results.filter((result) => result.status === 'rejected')
  if (failures.length) error.value = `${failures.length} diagnostic request${failures.length === 1 ? '' : 's'} failed; successful sections remain visible.`
}

onMounted(() => {
  load().catch((requestError) => {
    error.value = requestError?.message || 'Diagnostics could not be loaded.'
  })
})
</script>

<style scoped>
.kl-request-error { color: var(--sev-action); margin: 16px var(--content-pad); }
.kl-diagnostic-body { padding: 0 var(--content-pad) var(--content-pad); }
.kl-diagnostic-links { margin-bottom: 28px; }
#abilities-kl-app .kl-diagnostic-links > a { color: var(--text-primary); display: flex; align-items: center; justify-content: space-between; gap: 16px; padding: 18px 0; border-bottom: 1px solid var(--border-default); }
.kl-diagnostic-links strong { font-size: 14px; font-weight: 500; }
.kl-diagnostic-links p { color: var(--text-muted); font-size: 12px; margin: 5px 0 0; }
.kl-diagnostic-disclosure { border: 1px solid var(--border-default); border-radius: 7px; background: var(--bg-surface); margin: 12px 0; padding: 16px 20px; }
.kl-diagnostic-disclosure summary { cursor: pointer; font-size: 14px; }
.kl-diagnostic-disclosure summary strong { font-weight: 500; }
.kl-diagnostic-disclosure summary span { color: var(--text-muted); display: block; font-size: 12px; margin: 5px 0 0 16px; }
.kl-diagnostic-disclosure[open] summary { margin-bottom: 20px; }
.kl-diagnostic-disclosure .kl-stats-grid, .kl-diagnostic-disclosure .kl-dashboard-grid { padding: 0; }
.kl-diagnostic-disclosure .kl-dashboard-grid { margin-top: 24px; }
.kl-diagnostic-disclosure .kl-section-title { font-size: 14px; }
</style>
