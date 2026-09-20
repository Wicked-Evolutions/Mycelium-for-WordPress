import { defineStore } from 'pinia'
import { api } from '../api.js'

export const useBoundaryStore = defineStore('boundary', {
  state: () => ({
    items: [],
    total: 0,
    page: 1,
    perPage: 20,
    loading: false,
    error: '',
    requestSequence: 0,
    filters: {
      event: '',
      severity: '',
      session_id: '',
      date_range: '',
    },
  }),

  actions: {
    async fetchBoundary(page = this.page, perPage = this.perPage) {
      const request = ++this.requestSequence
      this.loading = true
      this.error = ''
      try {
        const params = {
          page,
          per_page: perPage,
        }
        if (this.filters.event) params.event = this.filters.event
        if (this.filters.severity) params.severity = this.filters.severity
        if (this.filters.session_id) params.session_id = this.filters.session_id
        if (this.filters.date_range) {
          const days = parseInt(this.filters.date_range)
          if (days) {
            const from = new Date(Date.now() - days * 86400000)
            params.date_from = from.toISOString().slice(0, 19).replace('T', ' ')
          }
        }
        const result = await api.getCollection('boundary', params)
        if (request !== this.requestSequence) return { stale: true }
        this.items = result.items
        this.total = result.total
        this.page = page
        this.perPage = perPage
        return result
      } catch (error) {
        if (request !== this.requestSequence) return { stale: true }
        this.error = error?.message || 'Boundary events could not be loaded.'
        throw error
      } finally {
        if (request === this.requestSequence) this.loading = false
      }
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
