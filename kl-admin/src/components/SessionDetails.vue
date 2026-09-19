<template>
  <div class="kl-expand-content">
    <div class="kl-detail-grid">
      <div><strong>Full session ID</strong><span class="kl-cell-mono">{{ session.session_id || session.id }}</span></div>
      <div><strong>Agent / model</strong><span>{{ session.agent_type || 'unknown' }} · {{ session.model || '—' }}</span></div>
      <div><strong>Started / recorded</strong><span>{{ formatFullDate(session.started_at) }} · {{ formatFullDate(session.created_at) }}</span></div>
      <div><strong>Ended</strong><span>{{ formatFullDate(session.ended_at) }}</span></div>
      <div><strong>Duration</strong><span>{{ formatDuration(sessionDurationMinutes(session)) }}</span></div>
      <div><strong>User ID</strong><span class="kl-cell-mono">{{ session.user_id ?? '—' }}</span></div>
      <div><strong>Observation count</strong><span>{{ session.observation_count ?? (Array.isArray(session.findings) ? session.findings.length : '—') }}</span></div>
    </div>
    <strong>Summary</strong><p>{{ session.summary || 'No summary recorded.' }}</p>
    <strong>Protocols run</strong><p>{{ listValue(session.protocols_run) }}</p>
    <strong>Documents modified</strong>
    <p>
      <template v-if="documentReferences(session.documents_modified).length">
        <template v-for="reference in documentReferences(session.documents_modified)" :key="reference.key">
          <router-link v-if="reference.id" :to="{ name: 'document-detail', params: { id: reference.id } }" class="kl-related-link">{{ reference.label }}</router-link>
          <span v-else class="kl-related-link">{{ reference.label }}</span>
        </template>
      </template>
      <template v-else>None recorded.</template>
    </p>
    <strong>Findings</strong><p>{{ listValue(session.findings) }}</p>
    <strong>What’s next</strong><p>{{ session.whats_next || 'Nothing recorded.' }}</p>
    <router-link v-if="session.session_id || session.id" :to="{ name: 'observations', query: { session_id: session.session_id || session.id } }">View findings from this session</router-link>
  </div>
</template>

<script setup>
import { documentReferences, sessionDurationMinutes } from '../utils/sessionDetail.js'

defineProps({
  session: { type: Object, required: true },
})

function listValue(value) {
  if (Array.isArray(value)) return value.length ? value.map((item) => typeof item === 'object' ? JSON.stringify(item) : item).join(', ') : 'None recorded.'
  return value || 'None recorded.'
}

function formatDuration(value) {
  return value === null || value === undefined ? '—' : `${value} min`
}

function formatFullDate(value) {
  return !value ? '—' : new Date(value).toLocaleString()
}
</script>
