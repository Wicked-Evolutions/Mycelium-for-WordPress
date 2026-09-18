<template>
  <nav class="kl-context-nav" :aria-label="isActivity ? 'Activity navigation' : 'Knowledge navigation'">
    <div class="kl-context-nav-links">
      <router-link
        v-for="item in navItems"
        :key="item.label"
        :to="item.to"
        class="kl-context-nav-item"
        :aria-current="isActive(item) ? 'page' : undefined"
      >
        {{ item.label }}
      </router-link>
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
const knowledgeItems = [
  { to: { name: 'documents' }, label: 'Documents', active: (current) => (current.name === 'documents' && current.query.record_scope !== 'all') || current.name === 'document-detail' },
  { to: { name: 'dashboard' }, label: 'About this site', active: (current) => current.name === 'dashboard' },
  { to: { name: 'tags' }, label: 'Tags', active: (current) => current.name === 'tags' },
  // Package C owns the records view. Until then this is the existing Documents
  // view with an explicit, preserved query handoff rather than a fake screen.
  { to: { name: 'documents', query: { record_scope: 'all' } }, label: 'All records', active: (current) => current.name === 'documents' && current.query.record_scope === 'all' },
]

const activityItems = [
  { to: { name: 'sessions' }, label: 'Sessions', active: (current) => current.name === 'sessions' },
  { to: { name: 'observations' }, label: 'Findings', active: (current) => current.name === 'observations' },
  { to: { name: 'activity' }, label: 'Events', active: (current) => current.name === 'activity' },
]
const navItems = computed(() => isActivity.value ? activityItems : knowledgeItems)

function isActive(item) {
  return item.active(route)
}
</script>
