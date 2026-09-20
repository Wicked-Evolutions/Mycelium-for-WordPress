<template>
  <div class="kl-view kl-document-reader" v-loading="store.currentLoading">
    <template v-if="doc">
      <!-- Detail Header -->
      <div class="kl-detail-header">
        <div class="kl-reader-breadcrumb">
          <RouterLink class="kl-back" :to="backRoute"><span class="dashicons dashicons-arrow-left-alt2" aria-hidden="true"></span> {{ backLabel }}</RouterLink>
          <span>Full document</span>
        </div>
        <TypeBadge :type="doc.doc_type" />
        <h1 class="kl-detail-title">{{ doc.title }}</h1>
        <p v-if="doc.excerpt" class="kl-reader-excerpt">{{ doc.excerpt }}</p>
        <div class="kl-detail-meta">
          <StatusBadge :value="doc.status" />
          <span>Source: {{ doc.source || 'plugin' }}</span>
          <span>Version {{ doc.version ?? '—' }}</span>
          <span>Updated {{ formatFullDate(doc.updated_at) }}</span>
          <span v-if="doc.locked">Locked original</span>
        </div>
        <div class="kl-reader-actions">
          <button class="kl-btn kl-btn-secondary kl-btn-sm" :disabled="doc.locked" @click="activeTab = 'content'; editing = true">Edit content</button>
          <button class="kl-btn kl-btn-secondary kl-btn-sm" @click="showTagPicker = true">Tags &amp; status</button>
          <button class="kl-btn kl-btn-secondary kl-btn-sm" :disabled="doc.locked" :title="doc.locked ? 'Locked plugin-managed sources cannot be published. Fork to edit.' : ''" @click="openPublish">{{ doc.wp_post_id ? 'Update WordPress post' : 'Publish to WordPress' }}</button>
        </div>
      </div>

      <!-- Lock Banner -->
      <div v-if="doc.locked" class="kl-reader-lock">
        <div class="kl-lock-banner">
          <span class="dashicons dashicons-lock" aria-hidden="true"></span>
          <div>
            <strong style="display:block; font-size:.875rem; margin-bottom:2px;">This document is plugin-managed.</strong>
            Fork to create an editable copy. The original stays pristine for plugin updates.
          </div>
          <button class="kl-btn kl-btn-sm kl-btn-primary" style="margin-left:auto;" @click="forkDoc">Fork</button>
        </div>
      </div>
      <p v-if="mutationError" style="padding: 0 28px; color:var(--sev-action);" role="alert">{{ mutationError }}</p>
      <p v-if="historyError" style="padding: 0 28px; color:var(--sev-action);" role="alert">{{ historyError }}</p>

      <!-- Tabs -->
      <nav class="kl-tabs" aria-label="Document sections">
        <button
          v-for="tab in tabs"
          :key="tab.key"
          class="kl-tab"
          :class="{ active: activeTab === tab.key }"
          :aria-pressed="activeTab === tab.key"
          @click="activeTab = tab.key"
        >
          {{ tab.label }}
        </button>
      </nav>

      <!-- Tab: Content -->
      <div v-if="activeTab === 'content'" class="kl-view-body">
        <div v-if="editing" class="kl-reader-editor-tools">
          <button
            class="kl-btn kl-btn-sm kl-btn-ghost"
            :style="{ opacity: !editing ? 1 : .5 }"
            @click="editing = false"
          >Preview</button>
          <button
            v-if="!doc.locked"
            class="kl-btn kl-btn-sm kl-btn-ghost"
            :style="{ opacity: editing ? 1 : .5 }"
            @click="editing = true"
          >Edit Source</button>
          <span v-else class="kl-cell-muted">Content is locked; fork this source to edit.</span>
        </div>
        <div v-if="!editing" class="kl-content-preview" v-html="renderedContent"></div>
        <div v-else>
          <textarea
            v-model="editContent"
            aria-label="Document source"
            style="width:100%; min-height:400px; background:var(--bg-raised); border:1px solid var(--border-default); border-radius:var(--radius-md); padding:16px; color:var(--text-primary); font-family:var(--font-mono); font-size:.875rem; line-height:1.6; resize:vertical; outline:none;"
            @focus="$event.target.style.borderColor = 'var(--accent)'"
            @blur="$event.target.style.borderColor = 'var(--border-default)'"
          ></textarea>
          <div style="margin-top:10px; display:flex; gap:8px; justify-content:flex-end;">
            <button class="kl-btn kl-btn-secondary kl-btn-sm" @click="cancelContentEdit">Cancel</button>
            <button class="kl-btn kl-btn-primary kl-btn-sm" @click="saveContent">Save</button>
          </div>
        </div>
      </div>

      <!-- Tab: Metadata -->
      <div v-if="activeTab === 'metadata'" class="kl-view-body">
        <dl class="kl-reader-fields">
          <div v-for="(val, key) in metaFields" :key="key">
            <dt>{{ metadataLabels[key] || key }}</dt>
            <dd>{{ formatMetaValue(val) }}</dd>
          </div>
        </dl>
        <h2 class="kl-reader-data-heading">Additional metadata</h2>
        <pre class="kl-reader-json">{{ formatMetaValue(doc.metadata) }}</pre>
        <p class="kl-reader-note">Document export is not available yet.</p>
      </div>

      <!-- Tab: Revisions -->
      <div v-if="activeTab === 'revisions'" class="kl-view-body" v-loading="store.revisionsLoading">
        <div
          v-for="rev in store.revisions"
          :key="rev.id || rev.version"
          class="kl-revision-item"
        >
          <span class="kl-revision-ver">v{{ rev.version || '?' }}</span>
          <div class="kl-revision-info">
            <div class="kl-revision-summary">{{ rev.summary || rev.change_summary || 'No summary' }}</div>
            <div class="kl-revision-meta">{{ formatFullDate(rev.created_at) }} · {{ revisionAuthor(rev.changed_by) }}</div>
          </div>
          <button
            v-if="rev.is_current"
            class="kl-btn kl-btn-sm kl-btn-ghost"
          >Current</button>
          <button
            v-else
            class="kl-btn kl-btn-sm kl-btn-secondary"
            :disabled="doc.locked"
            :title="doc.locked ? 'Locked plugin-managed sources cannot be restored. Fork to edit.' : ''"
            @click="restoreRevision(rev)"
          >Restore</button>
        </div>
        <p v-if="!store.revisionsLoading && store.revisions.length === 0" style="color:var(--text-muted);">
          No revisions yet.
        </p>
        <p v-if="store.revisionsError" role="alert" style="color:var(--sev-action);">
          Revisions could not be loaded: {{ store.revisionsError }}
          <button class="kl-btn kl-btn-sm kl-btn-ghost" @click="retryRevisions">Retry</button>
        </p>
        <Pagination
          :page="store.revisionsPage"
          :per-page="store.revisionsPerPage"
          :total="store.revisionsTotal"
          @update:page="changeRevisionPage"
          @update:per-page="changeRevisionPerPage"
        />
      </div>

      <!-- Tab: Sessions -->
      <div v-if="activeTab === 'sessions'" class="kl-view-body">
        <p v-if="sessionHistory.truncated" style="color:var(--text-muted);">
          Showing {{ sessions.length }} of {{ sessionHistory.total }} linked sessions.
        </p>
        <div v-if="sessions.length" class="kl-feed">
          <div v-for="s in sessions" :key="s.id || s.session_id" class="kl-feed-item">
            <div class="kl-feed-body">
              <div class="kl-feed-title">Session #{{ (s.session_id || s.id || '').substring(0, 6) }} — {{ s.agent_type || 'Unknown' }}</div>
              <div class="kl-feed-sub">{{ formatFullDate(s.created_at || s.started_at) }} · {{ s.model || '' }}</div>
              <div v-if="s.summary" style="margin-top:6px; font-size:.8125rem; color:var(--text-secondary);">
                {{ s.summary }}
              </div>
            </div>
            <div class="kl-feed-right">
              <span v-if="s.agent_type" class="kl-badge badge-agent-type">{{ s.agent_type }}</span>
            </div>
          </div>
        </div>
        <p v-else style="color:var(--text-muted);">No sessions reference this document.</p>
        <Pagination :page="sessionPage" :per-page="sessionPerPage" :total="sessionHistory.total || 0" @update:page="changeSessionPage" @update:per-page="changeSessionPerPage" />
        <RouterLink :to="{ name: 'sessions', query: { document_id: doc.id } }">Open all sessions for document #{{ doc.id }}</RouterLink>
      </div>

      <!-- Tab: Observations -->
      <div v-if="activeTab === 'observations'" class="kl-view-body">
        <p v-if="observationHistory.truncated" style="color:var(--text-muted);">
          Showing {{ observations.length }} of {{ observationHistory.total }} observations for this session page.
        </p>
        <p v-else-if="observationHistory.session_scope_truncated" style="color:var(--text-muted);">
          Observations shown here cover {{ sessions.length }} of {{ sessionHistory.total }} linked sessions.
        </p>
        <div v-if="observations.length" class="kl-feed">
          <div v-for="obs in observations" :key="obs.id" class="kl-feed-item">
            <div class="kl-feed-body">
              <div style="display:flex; align-items:center; gap:8px; margin-bottom:4px;">
                <span class="kl-badge" :class="`badge-${obs.severity || 'info'}`">{{ obs.severity || 'info' }}</span>
                <span class="kl-badge" :class="`badge-${confirmedResolvedObservationIds.has(obs.id) ? 'resolved' : (obs.status || 'open')}`">{{ confirmedResolvedObservationIds.has(obs.id) ? 'resolved' : (obs.status || 'open') }}</span>
              </div>
              <div class="kl-feed-title">{{ obs.description || obs.title || obs.content || 'No description supplied.' }}</div>
              <div class="kl-feed-sub">Session {{ obs.session_id || '—' }} · {{ obs.category || '—' }} · {{ formatFullDate(obs.created_at) }}</div>
              <div v-if="obs.source_diagnostic" class="kl-feed-sub">Diagnostic: {{ obs.source_diagnostic }}</div>
              <div v-if="obs.resolution_note" class="kl-feed-sub">Resolution: {{ obs.resolution_note }}</div>
            </div>
            <div class="kl-feed-right">
              <button
                v-if="obs.status === 'open' && !confirmedResolvedObservationIds.has(obs.id)"
                class="kl-btn kl-btn-sm kl-btn-success"
                :disabled="resolvingObservationId === obs.id"
                @click="resolveObservation(obs)"
              >Resolve</button>
              <span v-else style="font-family:var(--font-mono); font-size:.75rem; color:var(--status-active);">✓</span>
            </div>
          </div>
        </div>
        <p v-else style="color:var(--text-muted);">No observations linked to this document.</p>
        <p v-if="observationError" class="kl-cell-muted" role="alert">{{ observationError }}</p>
        <p v-if="observationRefreshWarning" class="kl-cell-muted" role="status">
          Finding resolution was confirmed, but the document details could not be refreshed: {{ observationRefreshWarning }}
          <button class="kl-btn kl-btn-sm kl-btn-ghost" @click="retryObservationRefresh">Retry refresh</button>
        </p>
        <Pagination :page="observationPage" :per-page="observationPerPage" :total="observationHistory.total || 0" @update:page="changeObservationPage" @update:per-page="changeObservationPerPage" />
        <RouterLink :to="{ name: 'observations', query: { document_id: doc.id } }">Open all findings for document #{{ doc.id }}</RouterLink>
      </div>

      <!-- Existing document properties in a right-hand inspector. -->
      <el-drawer v-model="showTagPicker" title="Tags & status" size="380px" class="kl-document-settings" modal-class="kl-document-inspector-overlay">
        <label class="kl-field-label" for="kl-document-status">Document status</label>
        <select
          id="kl-document-status"
          class="kl-filter"
          :value="doc.status"
          :disabled="doc.locked"
          @change="changeStatus($event.target.value)"
        >
          <option value="active">Active</option>
          <option value="draft">Draft</option>
          <option value="seed">Seed</option>
          <option value="archived">Archived</option>
        </select>
        <p class="kl-reader-note">Knowledge status and WordPress publication are separate.</p>
        <div class="kl-field-label">Tags</div>
        <div class="kl-tags-row">
          <TagChip
            v-for="tag in (doc.tags || [])"
            :key="tag.id || tag.slug"
            :label="tag.title || tag.name || tag.slug"
            :color="tag.color || ''"
            :removable="!doc.locked"
            @remove="removeTag(tag)"
          />
          <span v-if="!doc.tags?.length" class="kl-cell-muted">No tags yet.</span>
        </div>
        <p v-if="doc.locked" class="kl-reader-note">This original is locked. Fork it to change its tags or status.</p>
        <el-select
          v-if="!doc.locked"
          v-model="tagToAdd"
          filterable
          aria-label="Tag to add"
          :teleported="false"
          placeholder="Search tags..."
          style="width:100%"
        >
          <el-option
            v-for="tag in availableTags"
            :key="tag.id"
            :label="tag.title"
            :value="tag.id"
          />
        </el-select>
        <p v-if="mutationError" class="kl-reader-error" role="alert">{{ mutationError }}</p>
        <template #footer>
          <button class="kl-btn kl-btn-secondary" @click="showTagPicker = false">Close</button>
          <button v-if="!doc.locked" class="kl-btn kl-btn-primary" :disabled="!tagToAdd" @click="addTag">Add tag</button>
        </template>
      </el-drawer>

      <!-- Publish Sidebar -->
      <el-drawer v-model="showPublish" :title="doc.wp_post_id ? 'Update WordPress post' : 'Publish to WordPress'" size="380px" class="kl-document-settings" modal-class="kl-document-inspector-overlay">
          <div class="kl-publish-body">
            <!-- Post-publish success state -->
            <div v-if="publishResult" style="margin-bottom:12px;">
              <div style="background:rgba(102,187,106,0.12); border:1px solid rgba(102,187,106,0.25); border-radius:var(--radius-md); padding:12px 16px; color:var(--status-active);">
                <strong style="display:block; margin-bottom:4px;">{{ publishResult.post_status === 'draft' ? 'Draft saved' : publishResult.post_status === 'private' ? 'Private post saved' : (publishResult.is_update ? 'Post updated' : 'Published') }} successfully</strong>
                <div style="font-size:.8125rem;">
                  Post ID: {{ publishResult.post_id }} · Status: {{ publishResult.post_status }}
                </div>
                <a v-if="publishResult.permalink" :href="publishResult.permalink" target="_blank" style="display:inline-block; margin-top:8px; font-size:.8125rem;">View Post →</a>
              </div>
            </div>
            <div v-if="publishError" role="alert" style="margin-bottom:12px; color:var(--sev-action);">
              Publish failed: {{ publishError }}
            </div>
            <div v-if="publishRefreshWarning" role="status" style="margin-bottom:12px; color:var(--sev-attention);">
              Post ID {{ publishResult?.post_id }} was confirmed, but the document details could not be refreshed: {{ publishRefreshWarning }}
            </div>

            <div class="kl-field-group">
              <label class="kl-field-label" for="kl-publish-title">Title</label>
              <input id="kl-publish-title" type="text" class="kl-field-input" v-model="pubTitle" />
            </div>
            <div class="kl-field-group">
              <label class="kl-field-label">Content</label>
              <div style="background:var(--bg-raised); border:1px solid var(--border-default); border-radius:6px; padding:12px; font-size:.8125rem; color:var(--text-muted);">
                The document content will become editable WordPress blocks.
              </div>
            </div>
            <div class="kl-field-group">
              <label class="kl-field-label" for="kl-publish-excerpt">Excerpt</label>
              <textarea id="kl-publish-excerpt" class="kl-field-textarea" rows="3" v-model="pubExcerpt"></textarea>
            </div>
            <div class="kl-field-group">
              <label class="kl-field-label">Post Status</label>
              <div style="display:flex; gap:16px; padding:4px 0;">
                <label style="display:flex; align-items:center; gap:6px; cursor:pointer; font-size:.875rem; color:var(--text-secondary);">
                  <input type="radio" v-model="pubStatus" value="draft" style="accent-color:var(--accent);" /> Draft
                </label>
                <label style="display:flex; align-items:center; gap:6px; cursor:pointer; font-size:.875rem; color:var(--text-secondary);">
                  <input type="radio" v-model="pubStatus" value="publish" style="accent-color:var(--accent);" /> Publish
                </label>
                <label style="display:flex; align-items:center; gap:6px; cursor:pointer; font-size:.875rem; color:var(--text-secondary);">
                  <input type="radio" v-model="pubStatus" value="private" style="accent-color:var(--accent);" /> Private
                </label>
              </div>
            </div>
            <div class="kl-field-group">
              <label class="kl-field-label">Tags</label>
              <div class="kl-tags-row">
                <TagChip
                  v-for="tag in (doc.tags || [])"
                  :key="tag.id || tag.slug"
                  :label="tag.title || tag.name || tag.slug"
                  :color="tag.color || ''"
                />
              </div>
              <p class="kl-reader-note">Document tags are added as WordPress tags.</p>
            </div>
          </div>
          <template #footer>
            <button class="kl-btn kl-btn-secondary" @click="showPublish = false">Cancel</button>
            <button class="kl-btn kl-btn-primary" @click="publishDoc" :disabled="publishing">
              {{ publishing ? 'Saving…' : pubStatus === 'draft' ? 'Save WordPress draft' : pubStatus === 'private' ? 'Save private post' : (doc.wp_post_id ? 'Update published post' : 'Publish') }}
            </button>
          </template>
      </el-drawer>
    </template>
  </div>
</template>

<script setup>
import { ref, computed, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { api } from '../api.js'
import { useDocumentsStore, useTagsStore } from '../stores/index.js'
import TypeBadge from '../components/TypeBadge.vue'
import StatusBadge from '../components/StatusBadge.vue'
import TagChip from '../components/TagChip.vue'
import Pagination from '../components/Pagination.vue'
import { confirmedPublishResult, documentContextQuery, revisionChangedBy } from '../utils/documentDetail.js'

const route = useRoute()
const router = useRouter()
const backRoute = computed(() => {
  if (route.query.record_scope === 'agent-resources') return { name: 'agent-resources', query: { type: ['agent', 'skill', 'config'].includes(route.query.resource_type) ? route.query.resource_type : 'agent' } }
  if (['all', 'site'].includes(route.query.record_scope)) return { name: 'documents', query: { record_scope: route.query.record_scope } }
  return { name: 'documents' }
})
const backLabel = computed(() => route.query.record_scope === 'agent-resources' ? 'Back to agent resources' : route.query.record_scope === 'all' ? 'Back to all records' : route.query.record_scope === 'site' ? 'Back to about this site' : 'Back to documents')
const store = useDocumentsStore()
const tagsStore = useTagsStore()

const activeTab = ref('content')
const editing = ref(false)
const editContent = ref('')
const editVersion = ref(null)
const showTagPicker = ref(false)
const tagToAdd = ref('')
const showPublish = ref(false)
const publishing = ref(false)
const publishResult = ref(null)
const publishError = ref('')
const publishRefreshWarning = ref('')
const pubTitle = ref('')
const pubExcerpt = ref('')
const pubStatus = ref('draft')
const sessionPage = ref(1)
const observationPage = ref(1)
const sessionPerPage = ref(20)
const observationPerPage = ref(20)
const historyError = ref('')
const resolvingObservationId = ref(null)
const observationError = ref('')
const observationRefreshWarning = ref('')
const confirmedResolvedObservationIds = ref(new Set())
const mutationError = ref('')

const tabs = [
  { key: 'content', label: 'Content' },
  { key: 'metadata', label: 'Metadata' },
  { key: 'revisions', label: 'Revisions' },
  { key: 'sessions', label: 'Sessions' },
  { key: 'observations', label: 'Findings' },
]

const doc = computed(() => store.current)

const renderedContent = computed(() => {
  if (!doc.value?.content) return '<p style="color:var(--text-muted);">No content.</p>'
  // Basic markdown-to-HTML: headings, paragraphs, code, lists
  return simpleMarkdown(doc.value.content)
})

const metadataLabels = {
  id: 'Document ID', title: 'Title', doc_type: 'Type', status: 'Status', slug: 'Slug',
  locked: 'Locked', source: 'Source', version: 'Version', parent_id: 'Copied from',
  author_id: 'Author ID', wp_post_id: 'WordPress post', excerpt: 'Excerpt',
  created_at: 'Created', updated_at: 'Updated',
}

const metaFields = computed(() => {
  if (!doc.value) return {}
  const d = doc.value
  return {
    id: d.id,
    title: d.title,
    doc_type: d.doc_type,
    status: d.status,
    slug: d.slug,
    locked: Boolean(d.locked),
    source: d.source ?? 'plugin',
    version: d.version ?? null,
    parent_id: d.parent_id ?? null,
    author_id: d.author_id ?? null,
    wp_post_id: d.wp_post_id ?? null,
    excerpt: d.excerpt ?? null,
    created_at: d.created_at ?? null,
    updated_at: d.updated_at ?? null,
  }
})

const sessions = computed(() => doc.value?.sessions || [])
const observations = computed(() => doc.value?.observations || [])
const sessionHistory = computed(() => doc.value?.history?.sessions || {})
const observationHistory = computed(() => doc.value?.history?.observations || {})

const availableTags = computed(() => {
  const existingIds = new Set((doc.value?.tags || []).map(t => Number(t.id)))
  const tags = tagsStore.allItems.length ? tagsStore.allItems : tagsStore.items
  return tags.filter(t => !existingIds.has(Number(t.id)))
})

async function loadDocument({ resetEditor = true, loadRevisions = true } = {}) {
  const id = route.params.id
  await loadHistory()
  if (resetEditor && doc.value) {
    editContent.value = doc.value.content || ''
    editVersion.value = doc.value.version
  }
  if (loadRevisions) {
    lastRevisionRequest = null
    try {
      await store.fetchRevisions(id, 1)
    } catch {
      // The revisions tab retains its last confirmed page and shows a retryable error.
    }
  }
  if (loadRevisions) {
    tagsStore.fetchTags()
    tagsStore.fetchAllTags()
  }
}

function historyPage(page, totalPages) {
  return Math.min(Math.max(1, Number(page) || 1), Math.max(1, Number(totalPages) || 1))
}

async function loadHistory(nextSessionPage = sessionPage.value, nextObservationPage = observationPage.value, nextSessionPerPage = sessionPerPage.value, nextObservationPerPage = observationPerPage.value) {
  const id = route.params.id
  const requestHistory = async (sessionsPage, observationsPage) => {
    return store.fetchDocument(id, {
      sessions_page: sessionsPage,
      sessions_per_page: nextSessionPerPage,
      observations_page: observationsPage,
      observations_per_page: nextObservationPerPage,
    }, { commit: false })
  }

  let document = await requestHistory(nextSessionPage, nextObservationPage)
  if (document?.stale) return document
  const validSessionPage = historyPage(nextSessionPage, document.history?.sessions?.total_pages)
  const validObservationPage = historyPage(nextObservationPage, document.history?.observations?.total_pages)
  if (validSessionPage !== nextSessionPage || validObservationPage !== nextObservationPage) {
    document = await requestHistory(validSessionPage, validObservationPage)
    if (document?.stale) return document
  }
  store.current = document
  store.cacheDocumentVersions([document])
  sessionPage.value = validSessionPage
  observationPage.value = validObservationPage
  sessionPerPage.value = nextSessionPerPage
  observationPerPage.value = nextObservationPerPage
}

async function changeStatus(status) {
  await documentMutation(() => store.updateDocument(route.params.id, { status }, doc.value.version))
}

async function saveContent() {
  if (await documentMutation(() => store.updateDocument(route.params.id, { content: editContent.value }, editVersion.value))) {
    editContent.value = doc.value.content || ''
    editVersion.value = doc.value.version
    editing.value = false
  }
}

function cancelContentEdit() {
  editContent.value = doc.value?.content || ''
  editVersion.value = doc.value?.version || null
  editing.value = false
}

async function forkDoc() {
  const forked = await documentMutation(() => store.forkDocument(route.params.id))
  if (forked?.id) {
    router.push({ name: 'document-detail', params: { id: forked.id }, query: documentContextQuery(route.query) })
  }
}

async function removeTag(tag) {
  const tagIds = (doc.value.tags || [])
    .filter(t => Number(t.id) !== Number(tag.id))
    .map(t => Number(t.id))
  await documentMutation(() => store.updateDocument(route.params.id, { tag_ids: tagIds }, doc.value.version))
}

async function addTag() {
  if (!tagToAdd.value) return
  const tagIds = new Set((doc.value.tags || []).map(t => Number(t.id)))
  tagIds.add(Number(tagToAdd.value))
  if (await documentMutation(() => store.updateDocument(route.params.id, { tag_ids: [...tagIds] }, doc.value.version))) {
    showTagPicker.value = false
    tagToAdd.value = ''
  }
}

async function restoreRevision(rev) {
  if (await documentMutation(() => store.restoreRevision(route.params.id, rev.version, doc.value.version))) await loadDocument()
}

async function documentMutation(action) {
  mutationError.value = ''
  try {
    return await action()
  } catch (error) {
    mutationError.value = `Document could not be saved: ${error?.message || 'Request failed.'}`
    return null
  }
}

let lastRevisionRequest = null

async function changeRevisionPage(page, perPage = store.revisionsPerPage) {
  lastRevisionRequest = { page, perPage }
  try {
    await store.fetchRevisions(route.params.id, page, perPage)
  } catch {
    // The store retains the last confirmed page and exposes a retryable error.
  }
}

async function changeRevisionPerPage(perPage) {
  await changeRevisionPage(1, perPage)
}

function retryRevisions() {
  return changeRevisionPage(lastRevisionRequest?.page ?? store.revisionsPage, lastRevisionRequest?.perPage ?? store.revisionsPerPage)
}

async function changeSessionPage(page) {
  await loadHistory(page, 1)
}

async function changeSessionPerPage(perPage) {
  historyError.value = ''
  try {
    await loadHistory(1, observationPage.value, perPage, observationPerPage.value)
  } catch (error) {
    historyError.value = `Sessions could not be loaded: ${error?.message || 'Request failed.'}`
  }
}

async function changeObservationPage(page) {
  await loadHistory(sessionPage.value, page)
}

async function changeObservationPerPage(perPage) {
  historyError.value = ''
  try {
    await loadHistory(sessionPage.value, 1, sessionPerPage.value, perPage)
  } catch (error) {
    historyError.value = `Findings could not be loaded: ${error?.message || 'Request failed.'}`
  }
}

async function resolveObservation(obs) {
  observationError.value = ''
  observationRefreshWarning.value = ''
  resolvingObservationId.value = obs.id
  try {
    await api.put(`observations/${obs.id}/resolve`, { note: '' })
    confirmedResolvedObservationIds.value = new Set([...confirmedResolvedObservationIds.value, obs.id])
  } catch (error) {
    observationError.value = `Finding could not be resolved: ${error?.message || 'Request failed.'}`
    return
  } finally {
    resolvingObservationId.value = null
  }

  try {
    await loadHistory()
  } catch (error) {
    observationRefreshWarning.value = error?.message || 'Request failed.'
  }
}

async function retryObservationRefresh() {
  observationRefreshWarning.value = ''
  try {
    await loadHistory()
  } catch (error) {
    observationRefreshWarning.value = error?.message || 'Request failed.'
  }
}

function openPublish() {
  pubTitle.value = doc.value.title
  pubExcerpt.value = doc.value.excerpt || ''
  pubStatus.value = 'draft'
  publishResult.value = null
  publishError.value = ''
  publishRefreshWarning.value = ''
  showPublish.value = true
}

async function publishDoc() {
  publishing.value = true
  publishResult.value = null
  publishError.value = ''
  publishRefreshWarning.value = ''
  try {
    const method = doc.value.wp_post_id ? 'put' : 'post'
    const result = await api[method](`documents/${route.params.id}/publish`, {
      expected_version: doc.value.version,
      post_title: pubTitle.value,
      post_excerpt: pubExcerpt.value,
      post_status: pubStatus.value,
    })
    if (!confirmedPublishResult(result)) throw new Error('The publish response did not confirm a post ID.')
    publishResult.value = result
    try {
      await loadHistory()
    } catch (error) {
      publishRefreshWarning.value = error?.message || 'Request failed.'
    }
  } catch (e) {
    publishError.value = e?.message || 'Request failed.'
  } finally {
    publishing.value = false
  }
}

function formatFullDate(dateStr) {
  if (!dateStr) return '—'
  const d = new Date(dateStr)
  return d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
}

function formatMetaValue(val) {
  if (val === null || val === undefined) return 'null'
  if (typeof val === 'object') return JSON.stringify(val, null, 2)
  return String(val)
}

function revisionAuthor(changedBy) {
  return revisionChangedBy(changedBy)
}

function simpleMarkdown(md) {
  if (!md) return ''
  let html = md
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')

  // Headings
  html = html.replace(/^### (.+)$/gm, '<h3>$1</h3>')
  html = html.replace(/^## (.+)$/gm, '<h2>$1</h2>')
  html = html.replace(/^# (.+)$/gm, '<h1>$1</h1>')

  // Inline code
  html = html.replace(/`([^`]+)`/g, '<code>$1</code>')

  // Bold and italic
  html = html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
  html = html.replace(/\*(.+?)\*/g, '<em>$1</em>')

  // List items
  html = html.replace(/^- (.+)$/gm, '<li>$1</li>')

  // Wrap consecutive <li> in <ul>
  html = html.replace(/((?:<li>.*<\/li>\n?)+)/g, '<ul>$1</ul>')

  // Paragraphs: wrap non-tag lines
  html = html.replace(/^(?!<[hulo])(.*\S.*)$/gm, '<p>$1</p>')

  // Clean up empty paragraphs
  html = html.replace(/<p><\/p>/g, '')

  return html
}

watch(() => route.params.id, () => {
  if (route.params.id) {
    sessionPage.value = 1
    observationPage.value = 1
    editVersion.value = null
    observationError.value = ''
    observationRefreshWarning.value = ''
    confirmedResolvedObservationIds.value = new Set()
    loadDocument()
  }
})

watch(() => route.query.tab, (tab) => {
  if (tabs.some((candidate) => candidate.key === tab)) activeTab.value = tab
}, { immediate: true })

onMounted(loadDocument)
</script>

<style scoped>
.kl-document-reader .kl-detail-header { padding: 24px var(--content-pad) 0; border: 0; }
.kl-reader-breadcrumb { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 25px; color: var(--text-muted); font-size: 10px; }
.kl-reader-breadcrumb .kl-back { margin: 0; font-size: 12px; font-weight: 400; color: var(--text-muted); }
.kl-reader-breadcrumb .dashicons { width: 16px; height: 16px; font-size: 16px; }
.kl-document-reader .kl-detail-title { margin: 10px 0 0; max-width: 24em; font-size: 29px; line-height: 1.22; font-weight: 500; letter-spacing: -.8px; overflow-wrap: anywhere; }
.kl-reader-excerpt { margin: 11px 0 21px; max-width: 49em; color: var(--text-muted); font-size: 13px; line-height: 1.7; }
.kl-document-reader .kl-detail-meta { display: flex; align-items: center; flex-wrap: wrap; gap: 10px 16px; margin: 21px 0 0; font-family: var(--font-body); font-size: 11px; }
.kl-document-reader .kl-detail-meta > span { margin: 0; }
.kl-reader-actions { display: flex; flex-wrap: wrap; gap: 8px; margin: 20px 0 26px; }
.kl-reader-actions .kl-btn { min-height: 32px; font-size: 12px; font-weight: 400; letter-spacing: normal; }
.kl-reader-actions .kl-btn:disabled, .kl-document-settings .kl-btn:disabled { opacity: .45; cursor: not-allowed; }
.kl-reader-lock { padding: 0 var(--content-pad); }
.kl-document-reader .kl-tabs { flex-wrap: wrap; gap: 11px 22px; padding: 0; margin: 18px var(--content-pad); }
.kl-document-reader .kl-tab { padding: 0 0 9px; font-size: 12px; font-weight: 400; }
.kl-document-reader button:focus-visible, .kl-document-reader a:focus-visible { outline: 2px solid var(--accent); outline-offset: 3px; }
.kl-reader-editor-tools { display: flex; align-items: center; gap: 8px; margin-bottom: 12px; }
.kl-document-reader .kl-content-preview { max-width: 660px; max-height: none; overflow: visible; padding: 0 0 17px; border: 0; background: transparent; font-size: 15px; line-height: 1.85; }
.kl-content-preview :deep(h2) { margin: 27px 0 11px; font-size: 18px; line-height: 1.5; font-weight: 500; letter-spacing: -.25px; }
.kl-content-preview :deep(h2:first-child) { margin-top: 0; }
.kl-content-preview :deep(p) { margin: 0 0 18px; }
.kl-content-preview :deep(ul) { margin: 0 0 20px; padding-left: 21px; list-style: disc; }
.kl-content-preview :deep(li) { padding-left: 3px; margin-bottom: 8px; }
.kl-content-preview :deep(strong) { font-weight: 600; }
.kl-document-reader :deep(.kl-badge) { font-size: 11px; font-weight: 500; letter-spacing: normal; text-transform: capitalize; }
.kl-reader-fields { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 18px 24px; margin: 0; }
.kl-reader-fields dt { margin-bottom: 4px; color: var(--text-muted); font-size: 11px; }
.kl-reader-fields dd { margin: 0; font-size: 12px; line-height: 1.6; overflow-wrap: anywhere; }
.kl-reader-data-heading { margin: 25px 0 10px; color: var(--text-primary); font-size: 13px; font-weight: 500; }
.kl-reader-json { max-width: 100%; white-space: pre-wrap; overflow-wrap: anywhere; padding: 14px; background: var(--bg-surface); border: 1px solid var(--border-default); border-radius: 5px; font: 12px/1.6 var(--font-mono); }
.kl-reader-note { color: var(--text-muted); font-size: 12px; line-height: 1.6; }
.kl-reader-error { color: var(--sev-action); }
.kl-document-reader :deep(.kl-document-settings) {
  max-width: 100%; background: var(--bg-surface); color: var(--text-primary);
  --el-bg-color: var(--bg-surface); --el-bg-color-overlay: var(--bg-raised);
  --el-text-color-primary: var(--text-primary); --el-text-color-regular: var(--text-secondary);
  --el-text-color-placeholder: var(--text-muted); --el-border-color: var(--border-default);
  --el-fill-color-blank: var(--bg-raised); --el-fill-color-light: var(--bg-hover);
}
.kl-document-reader :deep(.el-drawer__header) { color: var(--text-primary); border-bottom: 1px solid var(--border-default); padding: 20px; margin: 0; }
.kl-document-reader :deep(.el-drawer__title) { font-size: 16px; font-weight: 500; }
.kl-document-reader :deep(.kl-document-inspector-overlay) { top: var(--wp-admin--admin-bar--height, 32px); height: auto; }
.kl-document-reader :deep(.el-select__input) { background: transparent; border: 0; box-shadow: none; color: var(--text-primary); min-height: 0; padding: 0; }
.kl-document-reader :deep(.el-drawer__footer) { border-top: 1px solid var(--border-default); display: flex; justify-content: flex-end; gap: 8px; }
.kl-document-settings .kl-field-label { display: block; font-size: 12px; font-weight: 500; letter-spacing: normal; text-transform: none; margin-bottom: 8px; }
.kl-document-settings input.kl-field-input { background: var(--bg-raised); border: 1px solid var(--border-default); color: var(--text-primary); }
.kl-document-settings .kl-tags-row { margin: 8px 0 16px; }
.kl-document-settings .kl-publish-body { padding: 0; }
@container mycelium-center (max-width: 700px) {
  .kl-reader-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .kl-document-reader .kl-detail-title { font-size: 25px; }
}
@container mycelium-center (max-width: 440px) {
  .kl-reader-fields { grid-template-columns: 1fr; }
  .kl-reader-breadcrumb > span { display: none; }
  .kl-document-reader .kl-content-preview { font-size: 14px; }
}
@media (pointer: coarse) {
  .kl-document-reader .kl-tab, .kl-reader-actions .kl-btn { min-height: 44px; }
}
</style>
