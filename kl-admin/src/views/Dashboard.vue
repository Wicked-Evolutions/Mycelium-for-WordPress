<template>
  <div class="kl-view">
    <div class="kl-page-header">
      <h1 class="kl-page-title">Overview</h1>
      <span style="flex:1"></span>
      <span class="kl-cell-muted">{{ siteName }}</span>
    </div>

    <p v-if="error" class="kl-request-error" role="alert">
      Overview could not be loaded: {{ error }}
      <button class="kl-btn kl-btn-sm" @click="load">Retry</button>
    </p>

    <template v-else-if="stats">
      <div class="kl-stats-grid">
        <div class="kl-stat-card">
          <div class="kl-stat-label">Open findings</div>
          <div class="kl-stat-value" style="color:var(--sev-attention)">{{ stats.observations?.open || 0 }}</div>
          <div class="kl-stat-sub">
            {{ stats.observations?.by_severity?.action_needed || 0 }} action needed ·
            {{ stats.observations?.by_severity?.attention || 0 }} attention ·
            {{ stats.observations?.by_severity?.info || 0 }} info
          </div>
        </div>
        <div class="kl-stat-card">
          <div class="kl-stat-label">Recent work sessions</div>
          <div class="kl-stat-value">{{ stats.sessions?.last_7d || 0 }}</div>
          <div class="kl-stat-sub">in the last 7 days · {{ stats.sessions?.total || 0 }} total</div>
        </div>
        <div class="kl-stat-card">
          <div class="kl-stat-label">Ability errors</div>
          <div class="kl-stat-value">{{ stats.activity?.total_error || 0 }}</div>
          <div class="kl-stat-sub">{{ stats.activity?.total || 0 }} recorded executions</div>
        </div>
      </div>

      <div class="kl-dashboard-grid">
        <section>
          <div class="kl-section-title">Recent open findings</div>
          <p class="kl-cell-muted">Most recently recorded open findings; this list is not priority ordered. <router-link :to="{ name: 'observations', query: { status: 'open', severity: 'action_needed' } }">View action-needed findings</router-link>.</p>
          <div v-if="openFindings.length" class="kl-feed">
            <router-link v-for="finding in openFindings" :key="finding.id" class="kl-feed-item" :to="{ name: 'observations', query: { session_id: finding.session_id } }">
              <div class="kl-feed-body">
                <span class="kl-badge" :class="`badge-${finding.severity || 'info'}`">{{ finding.severity || 'info' }}</span>
                <div class="kl-feed-title">{{ finding.description }}</div>
                <div class="kl-feed-sub">{{ finding.category || 'general' }} · session #{{ finding.session_id || '—' }}</div>
              </div>
            </router-link>
          </div>
          <p v-else class="kl-cell-muted">No open findings.</p>
        </section>

        <section>
          <div class="kl-section-title">Continue work</div>
          <div v-if="recentSessions.length" class="kl-feed">
            <router-link v-for="session in recentSessions" :key="session.id" class="kl-feed-item" :to="{ name: 'sessions', query: { session: session.id } }">
              <div class="kl-feed-body">
                <span class="kl-badge badge-agent-type">{{ session.agent_type || 'unknown' }}</span>
                <div class="kl-feed-title">{{ session.summary || `Session #${session.session_id || session.id}` }}</div>
                <div class="kl-feed-sub">{{ session.model || 'Model unavailable' }} · {{ formatDate(session.started_at || session.created_at) }} · {{ session.whats_next || 'No next step recorded.' }}</div>
              </div>
            </router-link>
          </div>
          <p v-else class="kl-cell-muted">No work sessions recorded.</p>
        </section>
      </div>

      <p class="kl-cell-muted">
        Counts retain their established definitions. <router-link :to="{ name: 'diagnostics' }">Open Diagnostics</router-link>
        for document/type/status, tags, execution, cache, response-size, replaced-surface, and complete recent-feed evidence.
      </p>
    </template>
    <p v-else-if="!loading" class="kl-cell-muted">Overview data is unavailable.</p>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { api } from '../api.js'

const stats = ref(null)
const loading = ref(false)
const error = ref('')
const siteName = window.abilitiesKL?.site_name || ''
const openFindings = ref([])
const recentSessions = ref([])

async function load() {
  loading.value = true
  error.value = ''
  try {
    const data = await api.get('dashboard/stats')
    stats.value = data
    openFindings.value = data.observations?.recent || []
    recentSessions.value = data.sessions?.recent || []
  } catch (requestError) {
    error.value = requestError?.message || 'Request failed.'
  } finally {
    loading.value = false
  }
}

function formatDate(value) {
  return value ? new Date(value).toLocaleString() : 'Date unavailable'
}

onMounted(load)
</script>

<style scoped>
.kl-request-error { color: var(--sev-action); margin: 16px var(--content-pad); }
</style>
