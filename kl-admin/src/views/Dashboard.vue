<template>
  <div class="kl-view kl-dashboard" v-loading="loading">
    <div class="kl-page-header">
      <div>
        <h1 class="kl-page-title">Dashboard</h1>
        <p class="kl-page-subtitle">Continue your work and see what needs attention.</p>
      </div>
      <span v-if="siteName" class="kl-cell-muted">{{ siteName }}</span>
    </div>

    <p v-if="error" class="kl-request-error" role="alert">
      Dashboard could not be loaded: {{ error }}
      <button class="kl-btn kl-btn-sm" @click="load">Retry</button>
    </p>

    <div v-else-if="stats" class="kl-dashboard-layout">
      <section class="kl-dashboard-primary" aria-labelledby="continue-working-heading">
        <div class="kl-dashboard-section">
          <h2 id="continue-working-heading" class="kl-section-title">Continue working</h2>
          <router-link class="kl-work-row" :to="{ name: 'documents' }">
            <span class="dashicons dashicons-book-alt kl-work-icon" aria-hidden="true"></span>
            <span class="kl-work-copy">
              <strong>Your knowledge library</strong>
              <small>Read, write and maintain the documents behind your work.</small>
            </span>
            <span class="kl-dashboard-action">Open library</span>
          </router-link>
          <router-link class="kl-work-row" :to="{ name: 'documents', query: { record_scope: 'site' } }">
            <span class="dashicons dashicons-admin-site-alt3 kl-work-icon" aria-hidden="true"></span>
            <span class="kl-work-copy">
              <strong>About this site</strong>
              <small>Identity, voice and the latest site context in one place.</small>
            </span>
            <span class="kl-dashboard-action">View</span>
          </router-link>
          <router-link class="kl-work-row" :to="{ name: 'agent-resources' }">
            <span class="dashicons dashicons-admin-users kl-work-icon" aria-hidden="true"></span>
            <span class="kl-work-copy"><strong>Agent resources</strong><small>Review the agents and skills available to support your work.</small></span>
            <span class="kl-dashboard-action">Inspect</span>
          </router-link>
        </div>

        <div class="kl-dashboard-section">
          <h2 class="kl-section-title">Recent work</h2>
          <div v-if="recentSessions.length" class="kl-feed">
            <router-link
              v-for="session in recentSessions.slice(0, 3)"
              :key="session.id"
              class="kl-feed-item kl-dashboard-feed-item"
              :to="{ name: 'sessions', query: { session: session.id } }"
            >
              <div class="kl-feed-body">
                <div class="kl-feed-title">{{ session.summary || `Session #${session.session_id || session.id}` }}</div>
                <div class="kl-feed-sub">{{ session.agent_type || 'unknown' }} · {{ formatDate(session.started_at || session.created_at) }}</div>
              </div>
              <span class="kl-dashboard-detail">View summary <span class="dashicons dashicons-external" aria-hidden="true"></span></span>
            </router-link>
          </div>
          <p v-else-if="sessionsLoaded" class="kl-cell-muted">No work sessions recorded.</p>
          <p v-else class="kl-cell-muted">Recent work data is unavailable.</p>
        </div>
      </section>

      <aside class="kl-dashboard-aside">
        <section class="kl-dashboard-section">
          <h2 class="kl-section-title">Needs attention</h2>
          <p v-if="actionNeededCount > 0" class="kl-dashboard-attention-summary">
            <router-link :to="{ name: 'observations', query: { status: 'open', severity: 'action_needed' } }">{{ actionNeededCount }} {{ actionNeededCount === 1 ? 'finding needs' : 'findings need' }} action</router-link>
          </p>
          <div v-if="priorityFindings.length" class="kl-feed">
            <router-link
              v-for="finding in priorityFindings.slice(0, 3)"
              :key="finding.id"
              class="kl-feed-item kl-dashboard-feed-item"
              :to="findingRoute(finding)"
            >
              <div class="kl-feed-body">
                <span class="kl-badge" :class="`badge-${finding.severity}`">{{ finding.severity === 'action_needed' ? 'Action needed' : 'Attention' }}</span>
                <div class="kl-feed-title">{{ finding.description || 'Finding without a description' }}</div>
                <div class="kl-feed-sub">{{ finding.category || 'general' }} · session #{{ finding.session_id || '—' }}</div>
              </div>
              <span class="kl-dashboard-detail">Review <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></span>
            </router-link>
          </div>
          <div v-else-if="openFindings.length" class="kl-dashboard-finding-note">
            <span class="dashicons dashicons-info-outline kl-work-icon" aria-hidden="true"></span>
            <div>
              <strong>Recent findings are informational</strong>
              <p>This preview covers the latest five open findings. View all findings for the full history.</p>
            </div>
          </div>
          <p v-else-if="findingsLoaded" class="kl-cell-muted">No open findings.</p>
          <p v-else class="kl-cell-muted">Open finding data is unavailable.</p>
          <router-link v-if="findingsLoaded" class="kl-dashboard-detail" :to="{ name: 'observations', query: { status: 'open' } }">View all open findings <span class="dashicons dashicons-arrow-right-alt2" aria-hidden="true"></span></router-link>
        </section>

        <section class="kl-dashboard-section">
          <h2 class="kl-section-title">Administration</h2>
          <a v-if="abilitiesUrl" class="kl-work-row" :href="abilitiesUrl">
            <span class="kl-work-copy">
              <strong>Abilities &amp; permissions</strong>
              <small>Inspect the boundaries for actions on this site.</small>
            </span>
            <span class="kl-dashboard-detail">Open <span class="dashicons dashicons-external" aria-hidden="true"></span></span>
          </a>
          <a v-if="connectionsUrl" class="kl-work-row" :href="connectionsUrl">
            <span class="kl-work-copy">
              <strong>Connected clients</strong>
              <small>Inspect registrations and authorization.</small>
            </span>
            <span class="kl-dashboard-detail">Open <span class="dashicons dashicons-external" aria-hidden="true"></span></span>
          </a>
        </section>
      </aside>
    </div>

    <p v-else-if="!loading" class="kl-cell-muted kl-dashboard-unavailable">Dashboard data is unavailable.</p>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { api } from '../api.js'

const stats = ref(null)
const loading = ref(false)
const error = ref('')
const siteName = window.abilitiesKL?.site_name || ''
const openFindings = ref([])
const recentSessions = ref([])
const findingsLoaded = ref(false)
const sessionsLoaded = ref(false)
const priorityFindings = computed(() => openFindings.value.filter((finding) => ['action_needed', 'attention'].includes(finding.severity)))
const actionNeededCount = computed(() => Number(stats.value?.observations?.by_severity?.action_needed || 0))

function shellAreaUrl(area) {
  if (typeof document === 'undefined') return ''
  return document.querySelector(`[data-mycelium-area="${area}"]`)?.href || ''
}

const abilitiesUrl = shellAreaUrl('abilities')
const connectionsUrl = shellAreaUrl('connections')

async function load() {
  loading.value = true
  error.value = ''
  try {
    const data = await api.get('dashboard/stats')
    stats.value = data
    findingsLoaded.value = Array.isArray(data.observations?.recent)
    sessionsLoaded.value = Array.isArray(data.sessions?.recent)
    openFindings.value = findingsLoaded.value ? data.observations.recent : []
    recentSessions.value = sessionsLoaded.value ? data.sessions.recent : []
  } catch (requestError) {
    error.value = requestError?.message || 'Request failed.'
  } finally {
    loading.value = false
  }
}

function findingRoute(finding) {
  return finding.session_id
    ? { name: 'observations', query: { session_id: finding.session_id } }
    : { name: 'observations' }
}

function formatDate(value) {
  return value ? new Date(value).toLocaleString() : 'Date unavailable'
}

onMounted(load)
</script>

<style scoped>
.kl-page-header { justify-content: space-between; border: 0; padding-top: 30px; padding-bottom: 24px; }
.kl-page-title { font-size: 25px; }
.kl-page-subtitle { color: var(--text-muted); font-size: .75rem; margin: 7px 0 0; }
.kl-dashboard-layout { display: grid; gap: 28px; grid-template-columns: minmax(0, 1.65fr) minmax(220px, 1fr); padding: 0 var(--content-pad) var(--content-pad); }
.kl-dashboard-section { min-width: 0; }
.kl-dashboard-section + .kl-dashboard-section { margin-top: 34px; }
.kl-dashboard-aside { border-left: 1px solid var(--border-subtle); padding-left: 25px; }
.kl-section-title { border: 0; font-size: .9375rem; font-weight: 500; margin-bottom: 16px; padding: 0; }
.kl-work-row { align-items: center; border-top: 1px solid var(--border-subtle); color: var(--text-primary); display: flex; gap: 12px; min-width: 0; padding: 16px 0; }
.kl-work-row:first-of-type { border-top: 0; }
.kl-work-row:hover { color: var(--text-primary); opacity: 1; }
.kl-work-copy { flex: 1; min-width: 0; }
.kl-work-row strong, .kl-work-row small { display: block; overflow-wrap: anywhere; }
.kl-work-row strong { color: var(--text-primary); font-size: 13px; font-weight: 500; line-height: 1.5; }
.kl-work-row small { color: var(--text-muted); font-family: var(--font-body); font-size: .75rem; line-height: 1.55; margin-top: 5px; }
.kl-work-icon { color: var(--text-muted); flex: 0 0 auto; font-size: 19px; height: 19px; width: 19px; }
.kl-dashboard-action { background: var(--bg-surface); border: 1px solid var(--border-default); border-radius: var(--radius-md); color: var(--text-primary); flex: 0 0 auto; font-size: .75rem; line-height: 1.2; padding: 8px 11px; white-space: nowrap; }
.kl-work-row:hover .kl-dashboard-action { background: var(--bg-hover); }
.kl-dashboard .kl-feed { background: transparent; border: 0; border-radius: 0; gap: 0; }
.kl-dashboard .kl-feed-item { background: transparent; padding: 16px 0; }
.kl-dashboard .kl-feed-item:hover { background: transparent; }
.kl-dashboard-feed-item { align-items: center; color: var(--text-primary); display: flex; gap: 12px; min-width: 0; }
.kl-dashboard-feed-item + .kl-dashboard-feed-item { border-top: 1px solid var(--border-subtle); }
.kl-feed-body { min-width: 0; }
.kl-feed-title { -webkit-box-orient: vertical; -webkit-line-clamp: 2; display: -webkit-box; font-size: .8125rem; font-weight: 500; line-height: 1.5; overflow: hidden; overflow-wrap: anywhere; }
.kl-feed-sub { -webkit-box-orient: vertical; -webkit-line-clamp: 2; color: var(--text-muted); display: -webkit-box; font-family: var(--font-body); font-size: .75rem; line-height: 1.55; margin-top: 4px; overflow: hidden; overflow-wrap: anywhere; }
.kl-dashboard-detail { align-items: center; color: var(--accent-text); display: inline-flex; flex: 0 0 auto; font-size: .6875rem; gap: 5px; line-height: 1.4; text-decoration: none; white-space: nowrap; }
.kl-dashboard-detail .dashicons { font-size: 14px; height: 14px; width: 14px; }
.kl-dashboard-finding-note { align-items: flex-start; border-top: 1px solid var(--border-subtle); display: flex; gap: 12px; padding: 16px 0; }
.kl-dashboard-finding-note strong { display: block; font-size: .8125rem; font-weight: 500; }
.kl-dashboard-finding-note p { color: var(--text-muted); font-size: .75rem; line-height: 1.55; margin: 5px 0 11px; }
.kl-dashboard-unavailable { margin: 0 var(--content-pad); }
.kl-dashboard-attention-summary { margin: 0 0 12px; font-size: 12px; }
@container mycelium-center (max-width: 680px) { .kl-dashboard-layout { grid-template-columns: 1fr; gap: 24px; } .kl-dashboard-aside { border-left: 0; border-top: 1px solid var(--border-subtle); padding: 23px 0 0; } }
@container mycelium-center (max-width: 440px) { .kl-work-row, .kl-dashboard-feed-item { align-items: flex-start; } .kl-dashboard-detail { white-space: normal; } }
</style>
