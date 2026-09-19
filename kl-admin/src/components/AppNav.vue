<template>
  <nav class="kl-context-nav" :aria-label="navigationLabel">
    <div class="kl-context-nav-links">
      <template v-for="item in navItems" :key="item.label">
        <a
          v-if="item.href"
          :href="item.href"
          class="kl-context-nav-item"
          :aria-current="isActive(item) ? 'page' : undefined"
        >
          {{ item.label }}
        </a>
        <router-link
          v-else
          :to="item.to"
          class="kl-context-nav-item"
          :aria-current="isActive(item) ? 'page' : undefined"
        >
          {{ item.label }}
        </router-link>
      </template>
    </div>
    <div class="kl-context-nav-tools">
      <button
        class="kl-theme-btn"
        type="button"
        @click="$emit('toggle-theme')"
      >
        {{ theme === 'dark' ? '☀ Light' : '🌙 Dark' }}
      </button>
    </div>
  </nav>
</template>

<script setup>
import { computed } from 'vue'
import { useRoute } from 'vue-router'

defineProps({
  theme: { type: String, default: 'dark' },
})

defineEmits(['toggle-theme'])

const route = useRoute()
const isActivity = computed(() => ['activity', 'sessions', 'observations'].includes(route.name))
const isOverview = computed(() => route.name === 'dashboard')
const isSettings = computed(() => route.name === 'diagnostics')
const settingsLinks = document.getElementById('abilities-kl-app')?.dataset || {}
const knowledgeItems = [
  { to: { name: 'documents' }, label: 'Documents', active: (current) => (current.name === 'documents' && !current.query.record_scope) || current.name === 'document-detail' },
  { to: { name: 'documents', query: { record_scope: 'site' } }, label: 'About this site', active: (current) => current.name === 'documents' && current.query.record_scope === 'site' },
  { to: { name: 'tags' }, label: 'Tags', active: (current) => current.name === 'tags' },
  { to: { name: 'documents', query: { record_scope: 'all' } }, label: 'All records', active: (current) => current.name === 'documents' && current.query.record_scope === 'all' },
]

const activityItems = [
  { to: { name: 'sessions' }, label: 'Work history', active: (current) => current.name === 'sessions' },
  { to: { name: 'observations' }, label: 'Findings', active: (current) => current.name === 'observations' },
  { to: { name: 'activity', query: { mode: 'activity' } }, label: 'Ability events', active: (current) => current.name === 'activity' && (!current.query.mode || current.query.mode === 'activity') },
  { to: { name: 'activity', query: { mode: 'boundary' } }, label: 'Boundary events', active: (current) => current.name === 'activity' && current.query.mode === 'boundary' },
  { to: { name: 'activity', query: { mode: 'both' } }, label: 'Combined', active: (current) => current.name === 'activity' && current.query.mode === 'both' },
  { to: { name: 'diagnostics' }, label: 'Diagnostics', active: (current) => current.name === 'diagnostics' },
]
const overviewItems = [
  { to: { name: 'dashboard' }, label: 'Overview', active: (current) => current.name === 'dashboard' },
  { to: { name: 'observations', query: { status: 'open', severity: 'action_needed' } }, label: 'Action needed', active: (current) => current.name === 'observations' && current.query.severity === 'action_needed' },
  { to: { name: 'sessions' }, label: 'Work history', active: (current) => current.name === 'sessions' },
  { to: { name: 'diagnostics' }, label: 'Diagnostics', active: (current) => current.name === 'diagnostics' },
]
const settingsItems = computed(() => [
  { to: { name: 'diagnostics' }, label: 'Diagnostics', active: (current) => current.name === 'diagnostics' },
  ...(settingsLinks.myceliumSettingsNetworkUrl ? [{ href: settingsLinks.myceliumSettingsNetworkUrl, label: 'Network', active: () => false }] : []),
  ...(settingsLinks.myceliumSettingsLicenseUrl ? [{ href: settingsLinks.myceliumSettingsLicenseUrl, label: 'License', active: () => false }] : []),
])
const navItems = computed(() => isSettings.value ? settingsItems.value : isOverview.value ? overviewItems : isActivity.value ? activityItems : knowledgeItems)
const navigationLabel = computed(() => isSettings.value ? 'Settings navigation' : isOverview.value ? 'Overview navigation' : isActivity.value ? 'Activity navigation' : 'Knowledge navigation')

function isActive(item) {
  return item.active(route)
}
</script>
