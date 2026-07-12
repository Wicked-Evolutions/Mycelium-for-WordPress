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

function tagResponse(tag) {
  return tag && tag.name === undefined
    ? { ...tag, name: tag.title }
    : tag
}

export const useTagsStore = defineStore('tags', {
  state: () => ({
    items: [],
    total: 0,
    loading: false,
    fetched: false,
  }),

  actions: {
    async fetchTags(force = false) {
      if (this.fetched && !force) return
      this.loading = true
      try {
        const result = await api.getCollection('tags', { per_page: 100 })
        this.items = result.items.map(tagResponse)
        this.total = result.total
        this.fetched = true
      } finally {
        this.loading = false
      }
    },

    async createTag(data) {
      const tag = await api.post('tags', tagRequest(data))
      this.fetched = false
      await this.fetchTags(true)
      return tagResponse(tag)
    },

    async updateTag(id, data) {
      const tag = await api.put(`tags/${id}`, tagRequest(data))
      this.fetched = false
      await this.fetchTags(true)
      return tagResponse(tag)
    },

    async deleteTag(id) {
      await api.del(`tags/${id}`)
      this.fetched = false
      await this.fetchTags(true)
    },
  },
})
