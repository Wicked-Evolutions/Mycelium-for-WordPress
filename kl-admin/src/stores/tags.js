import { defineStore } from 'pinia'
import { api } from '../api.js'

export function tagRequest(data) {
  const payload = { ...data }
  if (payload.title === undefined && payload.name !== undefined) {
    payload.title = payload.name
  }
  delete payload.name
  return payload
}

export function tagResponse(tag) {
  if (!tag) return tag
  const title = tag.title ?? tag.name ?? ''
  return { ...tag, title, name: title }
}

export const useTagsStore = defineStore('tags', {
  state: () => ({
    items: [],
    total: 0,
    page: 1,
    perPage: 100,
    allItems: [],
    loading: false,
    fetched: false,
    requestSequence: 0,
  }),

  actions: {
    async fetchTags(force = false, page = this.page, perPage = this.perPage) {
      if (this.fetched && !force && page === this.page) return
      const request = ++this.requestSequence
      this.loading = true
      try {
        const result = await api.getCollection('tags', { page, per_page: perPage })
        if (request !== this.requestSequence) return { stale: true }
        this.items = result.items.map(tagResponse)
        this.total = result.total
        this.page = page
        this.perPage = perPage
        this.fetched = true
        return result
      } catch (error) {
        if (request !== this.requestSequence) return { stale: true }
        throw error
      } finally {
        if (request === this.requestSequence) this.loading = false
      }
    },

    async fetchAllTags(force = false) {
      if (this.allItems.length && !force) return this.allItems
      this.loading = true
      try {
        const first = await api.getCollection('tags', { page: 1, per_page: 100 })
        const items = first.items.map(tagResponse)
        const pages = Math.ceil(first.total / 100)
        for (let page = 2; page <= pages; page += 1) {
          const result = await api.getCollection('tags', { page, per_page: 100 })
          items.push(...result.items.map(tagResponse))
        }
        this.allItems = items
        this.total = first.total
        return items
      } finally {
        this.loading = false
      }
    },

    async createTag(data) {
      const tag = await api.post('tags', tagRequest(data))
      this.fetched = false
      this.allItems = []
      await this.fetchTags(true)
      return tagResponse(tag)
    },

    async updateTag(id, data) {
      const tag = await api.put(`tags/${id}`, tagRequest(data))
      this.fetched = false
      this.allItems = []
      await this.fetchTags(true)
      return tagResponse(tag)
    },

    async deleteTag(id) {
      await api.del(`tags/${id}`)
      this.fetched = false
      this.allItems = []
      const remaining = Math.max(0, this.total - 1)
      const lastPage = Math.max(1, Math.ceil(remaining / this.perPage))
      await this.fetchTags(true, Math.min(this.page, lastPage))
    },

  },
})
