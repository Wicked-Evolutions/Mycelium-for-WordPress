<template>
  <div class="kl-pagination">
    <span class="kl-pagination-info" aria-live="polite">
      {{ resultSummary }}
    </span>
    <label class="kl-pagination-size">
      <span>Rows per page</span>
      <select :value="perPage" @change="changePerPage">
        <option v-for="size in pageSizeOptions" :key="size" :value="size">{{ size }}</option>
      </select>
    </label>
    <div class="kl-pagination-pages" aria-label="Pagination">
      <button
        class="kl-page-btn"
        type="button"
        :disabled="currentPage <= 1"
        @click="emit('update:page', currentPage - 1)"
      >Previous</button>
      <span class="kl-pagination-page" aria-current="page">Page {{ currentPage }} of {{ totalPages }}</span>
      <button
        class="kl-page-btn"
        type="button"
        :disabled="currentPage >= totalPages"
        @click="emit('update:page', currentPage + 1)"
      >Next</button>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  page: { type: Number, required: true },
  perPage: { type: Number, required: true },
  total: { type: Number, required: true },
})

const emit = defineEmits(['update:page', 'update:perPage'])

const pageSizeOptions = [10, 20, 50, 100, 150, 300]
const totalPages = computed(() => Math.max(1, Math.ceil(props.total / props.perPage)))
const currentPage = computed(() => Math.min(Math.max(1, props.page), totalPages.value))
const start = computed(() => props.total > 0 ? (currentPage.value - 1) * props.perPage + 1 : 0)
const end = computed(() => props.total > 0 ? Math.min(currentPage.value * props.perPage, props.total) : 0)
const resultSummary = computed(() => props.total > 0 ? `${start.value}–${end.value} of ${props.total} results` : '0 results')

function changePerPage(event) {
  const size = Number(event.target.value)
  // Keep the confirmed selection when a parent waits for a successful read.
  event.target.value = String(props.perPage)
  emit('update:perPage', size)
}
</script>
