import { defineStore } from 'pinia'
import { api } from '../api.js'

export const useObservationsStore = defineStore('observations', {
  state: () => ({
    items: [],
    total: 0,
    page: 1,
    perPage: 20,
    loading: false,
    error: '',
    requestSequence: 0,
    filters: {
      status: 'open',
      category: '',
      severity: '',
      document_id: '',
      session_id: '',
    },
  }),

  actions: {
    async fetchObservations(page = this.page, perPage = this.perPage) {
      const request = ++this.requestSequence
      this.loading = true
      this.error = ''
      try {
        const params = { page, per_page: perPage }
        if (this.filters.status) params.status = this.filters.status
        if (this.filters.category) params.category = this.filters.category
        if (this.filters.severity) params.severity = this.filters.severity
        if (this.filters.document_id) params.document_id = this.filters.document_id
        if (this.filters.session_id) params.session_id = this.filters.session_id

        const result = await api.getCollection('observations', params)
        if (request !== this.requestSequence) return { stale: true }
        this.items = result.items
        this.total = result.total
        this.page = page
        this.perPage = perPage
        return result
      } catch (error) {
        if (request !== this.requestSequence) return { stale: true }
        this.error = error?.message || 'Findings could not be loaded.'
        throw error
      } finally {
        if (request === this.requestSequence) this.loading = false
      }
    },

    invalidateReads() {
      ++this.requestSequence
      this.loading = false
      this.error = ''
      this.items = []
      this.total = 0
    },

    async resolveObservation(id, note = '') {
      const result = await api.put(`observations/${id}/resolve`, { resolution_note: note })
      return result
    },

    async bulkAction(action, ids) {
      return api.post('observations/bulk-action', { action, ids })
    },

    setFilter(key, value) {
      this.filters[key] = value
      this.page = 1
    },

    setPage(page) {
      this.page = page
    },

  },
})
