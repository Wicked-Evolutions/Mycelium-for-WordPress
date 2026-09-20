import { defineStore } from 'pinia'
import { api } from '../api.js'

export const useSessionsStore = defineStore('sessions', {
  state: () => ({
    items: [],
    total: 0,
    page: 1,
    perPage: 20,
    loading: false,
    error: '',
    requestSequence: 0,
    filters: {
      agent_type: '',
      date_range: '',
      document_id: '',
    },
  }),

  actions: {
    async fetchSessions(page = this.page, perPage = this.perPage) {
      const request = ++this.requestSequence
      this.loading = true
      this.error = ''
      try {
        const params = { page, per_page: perPage }
        if (this.filters.agent_type) params.agent_type = this.filters.agent_type
        if (this.filters.date_range) {
          const days = Number(this.filters.date_range)
          if (Number.isFinite(days) && days > 0) {
            params.since = new Date(Date.now() - days * 86400000).toISOString().slice(0, 19).replace('T', ' ')
          }
        }
        if (this.filters.document_id) params.document_id = this.filters.document_id

        const result = await api.getCollection('sessions', params)
        if (request !== this.requestSequence) return { stale: true }
        this.items = result.items
        this.total = result.total
        this.page = page
        this.perPage = perPage
        return result
      } catch (error) {
        if (request !== this.requestSequence) return { stale: true }
        this.error = error?.message || 'Sessions could not be loaded.'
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

    setFilter(key, value) {
      this.filters[key] = value
      this.page = 1
    },

    setPage(page) {
      this.page = page
    },

  },
})
