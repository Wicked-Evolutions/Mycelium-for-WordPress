<template>
  <div class="kl-view kl-agent-resources">
    <header class="kl-page-header"><div><h1 class="kl-page-title">Agent resources</h1><p class="kl-page-subtitle">Reusable definitions and instructions for your agents.</p></div></header>
    <div class="kl-view-body">
      <p class="kl-resource-intro">Inspect the definitions stored on this site. Open a resource to see its content, metadata and history, or make an editable copy of a locked original.</p>
      <nav class="kl-resource-types" aria-label="Resource types">
        <router-link v-for="kind in kinds" :key="kind.type" :to="{ name: 'agent-resources', query: { type: kind.type } }" :aria-current="activeType === kind.type ? 'page' : undefined">{{ kind.label }}</router-link>
      </nav>
      <form class="kl-resource-search" @submit.prevent="search">
        <input v-model="query" class="kl-search" type="search" :placeholder="`Search ${typeLabel.toLowerCase()}…`" :aria-label="`Search ${typeLabel.toLowerCase()}`" />
        <button class="kl-btn kl-btn-secondary" type="submit">Search</button>
      </form>
      <p v-if="error" class="kl-request-error" role="alert">{{ error }} <button class="kl-btn kl-btn-sm" @click="load()">Retry</button></p>
      <div v-loading="loading" class="kl-resource-list" :aria-busy="loading">
        <article v-for="resource in items" :key="resource.id" class="kl-resource-row">
          <span class="dashicons kl-resource-icon" :class="activeType === 'skill' ? 'dashicons-book-alt' : activeType === 'config' ? 'dashicons-admin-settings' : 'dashicons-admin-users'" aria-hidden="true"></span>
          <div class="kl-resource-copy">
            <router-link class="kl-resource-title" :to="detailRoute(resource)">{{ resource.title || 'Untitled resource' }}</router-link>
            <p>{{ resource.excerpt || 'No description provided.' }}</p>
            <div class="kl-resource-meta"><TypeBadge :type="resource.doc_type" /><StatusBadge :value="resource.status" /><span>{{ resource.source || 'plugin' }}</span><span>v{{ resource.version }}</span><span v-if="resource.locked">Locked original</span></div>
          </div>
          <router-link class="kl-btn kl-btn-secondary" :to="detailRoute(resource)">Inspect<span class="screen-reader-text"> {{ resource.title }}</span></router-link>
        </article>
        <p v-if="!loading && !error && !items.length" class="kl-resource-empty">No {{ typeLabel.toLowerCase() }} match this view.</p>
      </div>
      <Pagination :page="page" :per-page="perPage" :total="total" @update:page="changePage" @update:per-page="changePerPage" />
      <p class="kl-resource-footer"><router-link :to="{ name: 'documents', query: { record_scope: 'all' } }">Open all records</router-link> to manage the complete collection.</p>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { api } from '../api.js'
import Pagination from '../components/Pagination.vue'
import TypeBadge from '../components/TypeBadge.vue'
import StatusBadge from '../components/StatusBadge.vue'

const route = useRoute()
const kinds = [{ type: 'agent', label: 'Agents' }, { type: 'skill', label: 'Skills' }, { type: 'config', label: 'Configuration' }]
const activeType = computed(() => kinds.some((kind) => kind.type === route.query.type) ? route.query.type : 'agent')
const typeLabel = computed(() => kinds.find((kind) => kind.type === activeType.value).label)
const items = ref([])
const total = ref(0)
const page = ref(1)
const perPage = ref(10)
const query = ref('')
const loading = ref(false)
const error = ref('')
let requestId = 0

async function load(nextPage = page.value, nextPerPage = perPage.value) {
  const request = ++requestId
  loading.value = true
  error.value = ''
  items.value = []
  total.value = 0
  try {
    const result = await api.getCollection('documents', { doc_type: activeType.value, status: 'all', page: nextPage, per_page: nextPerPage, order_by: 'title', order: 'asc', search: query.value.trim() })
    if (request !== requestId) return
    items.value = result.items
    total.value = result.total
    page.value = nextPage
    perPage.value = nextPerPage
  } catch (failure) {
    if (request !== requestId) return
    error.value = failure?.message || 'Resources could not be loaded.'
  } finally {
    if (request === requestId) loading.value = false
  }
}

function detailRoute(resource) {
  return { name: 'document-detail', params: { id: resource.id }, query: { record_scope: 'agent-resources', resource_type: activeType.value } }
}
function search() { page.value = 1; load() }
function changePage(value) { page.value = value; load() }
function changePerPage(value) { return load(1, value) }
watch(activeType, () => { page.value = 1; query.value = ''; load() })
onMounted(load)
onUnmounted(() => { requestId += 1 })
</script>

<style scoped>
.kl-resource-intro, .kl-resource-footer { color: var(--text-muted); font-size: 12px; margin: 0 0 22px; }
.kl-resource-types { display: flex; gap: 22px; border-bottom: 1px solid var(--border-default); margin-bottom: 18px; }
#abilities-kl-app .kl-resource-types a { color: var(--text-muted); border-bottom: 2px solid transparent; padding: 0 0 12px; font-size: 12px; }
#abilities-kl-app .kl-resource-types a[aria-current="page"] { color: var(--text-primary); border-color: var(--accent); }
.kl-resource-search { display: flex; gap: 8px; margin-bottom: 16px; }
#abilities-kl-app .kl-resource-search .kl-search { flex: 1; width: auto; min-width: 0; }
.kl-resource-list { border: 1px solid var(--border-default); border-radius: 7px; overflow: hidden; min-height: 80px; background: var(--bg-surface); }
.kl-resource-row { display: flex; align-items: center; gap: 14px; padding: 18px 20px; }
.kl-resource-row + .kl-resource-row { border-top: 1px solid var(--border-default); }
.kl-resource-icon { color: var(--text-muted); flex-shrink: 0; }
.kl-resource-copy { flex: 1; min-width: 0; }
#abilities-kl-app .kl-resource-title { font-size: 14px; font-weight: 500; color: var(--text-primary); overflow-wrap: anywhere; }
.kl-resource-copy p { font-size: 12px; color: var(--text-muted); margin: 5px 0 8px; }
.kl-resource-meta { display: flex; flex-wrap: wrap; align-items: center; gap: 8px; font-size: 11px; color: var(--text-muted); }
.kl-resource-empty { padding: 22px; color: var(--text-muted); }
.kl-agent-resources :deep(.kl-pagination) { padding: 14px 0; border-top: 0; }
@media (max-width: 600px) { .kl-resource-row { padding: 16px; flex-wrap: wrap; } .kl-resource-row > .kl-btn { margin-left: 34px; } }
</style>
