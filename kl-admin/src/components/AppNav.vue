<template>
  <nav v-if="navItems.length" ref="contextNavigation" class="kl-context-nav" :aria-label="navigationLabel">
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
  </nav>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'

const route = useRoute()
const contextNavigation = ref(null)
const mountLinks = document.getElementById('abilities-kl-app')?.dataset || {}
const isActivity = computed(() => ['activity', 'sessions', 'observations'].includes(route.name))
const isDashboard = computed(() => route.name === 'dashboard')
const isSettings = computed(() => route.name === 'diagnostics' || (route.name === 'documents' && route.query.record_scope === 'all') || ['settings', 'agent-resources'].includes(route.name) || (route.name === 'document-detail' && ['agent-resources', 'all'].includes(route.query.record_scope)))

const knowledgeItems = [
  { to: { name: 'documents' }, label: 'Documents', active: (current) => ['documents', 'document-detail'].includes(current.name) && !current.query.record_scope },
  { to: { name: 'documents', query: { record_scope: 'site' } }, label: 'About this site', active: (current) => ['documents', 'document-detail'].includes(current.name) && current.query.record_scope === 'site' },
  { to: { name: 'tags' }, label: 'Tags', active: (current) => current.name === 'tags' },
]

const activityItems = [
  { to: { name: 'sessions' }, label: 'Work history', active: (current) => current.name === 'sessions' },
  { to: { name: 'observations' }, label: 'Findings', active: (current) => current.name === 'observations' },
  { to: { name: 'activity', query: { mode: 'activity' } }, label: 'Ability events', active: (current) => current.name === 'activity' },
]

const settingsItems = computed(() => [
  { to: { name: 'settings' }, label: 'General', active: (current) => current.name === 'settings' },
  ...(mountLinks.myceliumSettingsNetworkUrl ? [{ href: mountLinks.myceliumSettingsNetworkUrl, label: 'Network', active: () => false }] : []),
  { to: { name: 'agent-resources' }, label: 'Agent resources', active: (current) => current.name === 'agent-resources' || (current.name === 'document-detail' && current.query.record_scope === 'agent-resources') },
  { to: { name: 'diagnostics' }, label: 'Diagnostics', active: (current) => current.name === 'diagnostics' },
  { to: { name: 'documents', query: { record_scope: 'all' } }, label: 'All records', active: (current) => ['documents', 'document-detail'].includes(current.name) && current.query.record_scope === 'all' },
  ...(mountLinks.myceliumSettingsLicenseUrl ? [{ href: mountLinks.myceliumSettingsLicenseUrl, label: 'License', active: () => false }] : []),
])

const navItems = computed(() => {
  if (isDashboard.value) return []
  if (isSettings.value) return settingsItems.value
  if (isActivity.value) return activityItems
  return knowledgeItems
})

const navigationLabel = computed(() => {
  if (isSettings.value) return 'Settings navigation'
  if (isActivity.value) return 'Activity navigation'
  return 'Knowledge navigation'
})

function isActive(item) {
  return item.active(route)
}

let contextNavigationObserver = null

function updateContextNavigationHeight() {
  const shell = document.getElementById('abilities-kl-app')?.closest('.mycelium-admin-shell')
  if (!shell) return
  const height = contextNavigation.value ? Math.ceil(contextNavigation.value.getBoundingClientRect().height) : 0
  shell.style.setProperty('--mycelium-shell-context-height', `${height}px`)
}

function observeContextNavigation() {
  contextNavigationObserver?.disconnect()
  contextNavigationObserver = null

  if (contextNavigation.value && 'ResizeObserver' in window) {
    contextNavigationObserver = new window.ResizeObserver(updateContextNavigationHeight)
    contextNavigationObserver.observe(contextNavigation.value)
  }
  updateContextNavigationHeight()
}

watch(contextNavigation, observeContextNavigation, { flush: 'post' })
onMounted(observeContextNavigation)
onBeforeUnmount(() => contextNavigationObserver?.disconnect())
</script>
