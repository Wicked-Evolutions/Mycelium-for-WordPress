import { defineStore } from 'pinia'
import { api } from '../api.js'

export function bulkActionOutcome(selectedIds, result) {
  const errors = Array.isArray(result?.errors) ? result.errors : []
  const failedIds = new Set(errors.map((error) => Number(error.id)))
  const processed = Number(result?.processed)

  return {
    processed: Number.isFinite(processed) && processed >= 0 ? processed : 0,
    errors,
    retainedIds: selectedIds.filter((id) => failedIds.has(Number(id))),
  }
}

export const useDocumentsStore = defineStore('documents', {
  state: () => ({
    items: [],
    versionsById: {},
    total: 0,
    page: 1,
    perPage: 20,
    loading: false,
    current: null,
    currentLoading: false,
    revisions: [],
    revisionsTotal: 0,
    revisionsPage: 1,
    revisionsPerPage: 20,
    revisionsLoading: false,
    revisionsError: '',
    filters: {
      doc_type: '',
      status: '',
      search: '',
      tags: '',
    },
    orderBy: 'updated_at',
    order: 'desc',
  }),

  actions: {
    async fetchDocuments() {
      this.loading = true
      try {
        const params = {
          page: this.page,
          per_page: this.perPage,
          order_by: this.orderBy,
          order: this.order,
        }
        if (this.filters.doc_type) params.doc_type = this.filters.doc_type
        params.status = this.filters.status || 'all'
        if (this.filters.search) params.search = this.filters.search
        if (this.filters.tags) params.tags = this.filters.tags

        const result = await api.getCollection('documents', params)
        this.items = result.items
        this.total = result.total
        this.cacheDocumentVersions(result.items)
      } finally {
        this.loading = false
      }
    },

    async fetchDocument(id, history = {}) {
      this.currentLoading = true
      try {
        const params = new URLSearchParams()
        for (const [key, value] of Object.entries(history)) {
          if (value !== undefined && value !== null) params.set(key, value)
        }
        const query = params.toString()
        this.current = await api.get(`documents/${id}${query ? `?${query}` : ''}`)
        this.cacheDocumentVersions([this.current])
      } finally {
        this.currentLoading = false
      }
    },

    async updateDocument(id, data, expectedVersion) {
      const version = Number(expectedVersion)
      if (!Number.isInteger(version) || version < 1) {
        throw new Error('A valid loaded document version is required before updating.')
      }
      const updated = await api.put(`documents/${id}`, { ...data, expected_version: version })
      this.current = updated
      this.cacheDocumentVersions([updated])
      return updated
    },

    async forkDocument(id) {
      const forked = await api.post(`documents/${id}/fork`)
      return forked
    },

    async fetchRevisions(id, page = this.revisionsPage) {
      this.revisionsLoading = true
      this.revisionsError = ''
      try {
        const requestedPage = Math.max(1, Number(page) || 1)
        const result = await api.getCollection(`documents/${id}/revisions`, {
          page: requestedPage,
          per_page: this.revisionsPerPage,
        })
        this.revisions = result.items
        this.revisionsTotal = result.total
        this.revisionsPage = requestedPage
      } catch (error) {
        this.revisionsError = error?.message || 'Revisions could not be loaded.'
        throw error
      } finally {
        this.revisionsLoading = false
      }
    },

    async createDocument(data) {
      const doc = await api.post('documents', data)
      return doc
    },

    async restoreRevision(id, version, expectedVersion) {
      const currentVersion = Number(expectedVersion)
      if (!Number.isInteger(currentVersion) || currentVersion < 1) {
        throw new Error('A valid loaded document version is required before restoring.')
      }
      const restored = await api.post(`documents/${id}/restore/${version}`, { expected_version: currentVersion })
      this.current = restored
      this.cacheDocumentVersions([restored])
      return restored
    },

    async bulkAction(action, ids, extra = {}) {
      const versions = Object.fromEntries(
        ids
          .map((id) => [id, this.versionsById[String(id)]])
          .filter(([, version]) => Number.isInteger(Number(version)) && Number(version) > 0),
      )
      const result = await api.post('documents/bulk-action', { action, ids, versions, ...extra })
      const failedIds = new Set((result?.errors || []).map((error) => Number(error.id)))
      for (const id of ids) {
        if (!failedIds.has(Number(id))) delete this.versionsById[String(id)]
      }
      return result
    },

    cacheDocumentVersions(documents) {
      for (const document of documents || []) {
        const id = document?.id
        const version = Number(document?.version)
        if (id !== undefined && id !== null && Number.isInteger(version) && version > 0) {
          this.versionsById[String(id)] = version
        }
      }
    },

    setFilter(key, value) {
      this.filters[key] = value
      this.page = 1
    },

    setPage(page) {
      this.page = page
    },

    setSort(field) {
      if (this.orderBy === field) {
        this.order = this.order === 'asc' ? 'desc' : 'asc'
      } else {
        this.orderBy = field
        this.order = 'desc'
      }
    },
  },
})
