<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter, type LocationQuery } from 'vue-router'
import { ApiError } from '@/api/http'
import { listProducts, type ProductQuery } from '@/api/products'
import { formatPrice } from '@/lib/money'
import { pageNumber } from '@/lib/pageNumber'
import type { Paginated, Product, ProductSort } from '@/types/api'

/** Wait this long after the last keystroke before searching. */
const SEARCH_DEBOUNCE_MS = 300
const SORTS: { value: ProductSort; label: string }[] = [
  { value: 'newest', label: 'Newest' },
  { value: 'price_asc', label: 'Price: low to high' },
  { value: 'price_desc', label: 'Price: high to low' },
]

const route = useRoute()
const router = useRouter()

function first(value: LocationQuery[string] | undefined): string {
  return (Array.isArray(value) ? value[0] : value) ?? ''
}

/** The URL is the source of truth for search, sort and page, so links and Back work. */
function queryFromUrl(): Required<ProductQuery> {
  const sort = first(route.query.sort)
  return {
    q: first(route.query.q).trim(),
    sort: SORTS.some((s) => s.value === sort) ? (sort as ProductSort) : 'newest',
    page: pageNumber(route.query.page),
  }
}

const state = ref<'loading' | 'ready' | 'error'>('loading')
const result = ref<Paginated<Product> | null>(null)
const error = ref('')
const search = ref(queryFromUrl().q)
const sort = ref<ProductSort>(queryFromUrl().sort)

// Answers can arrive out of order (a slow search, then a fast one): only the newest counts.
let latestRequest = 0

async function load() {
  const ticket = ++latestRequest
  state.value = 'loading'
  error.value = ''
  try {
    const page = await listProducts(queryFromUrl())
    if (ticket !== latestRequest) return
    if (page.meta.page > page.meta.last_page) {
      // Past the end (an old link, or products deleted since): show the last page instead. The
      // new URL loads it.
      goToPage(page.meta.last_page)
      return
    }
    result.value = page
    state.value = 'ready'
  } catch (err) {
    if (ticket !== latestRequest) return
    error.value = err instanceof ApiError ? err.message : 'Could not load the products.'
    state.value = 'error'
  }
}

/** Changes some query parameters (undefined removes one) and keeps the rest. */
function setQuery(changes: Record<string, string | undefined>) {
  const query: Record<string, string> = {}
  for (const key of new Set([...Object.keys(route.query), ...Object.keys(changes)])) {
    const value = key in changes ? changes[key] : first(route.query[key])
    if (value) query[key] = value
  }
  return router.replace({ query })
}

let debounce: ReturnType<typeof setTimeout> | undefined
watch(search, (value) => {
  clearTimeout(debounce)
  debounce = setTimeout(() => {
    if (value.trim() !== queryFromUrl().q) void setQuery({ q: value.trim() || undefined, page: undefined })
  }, SEARCH_DEBOUNCE_MS)
})
onBeforeUnmount(() => {
  clearTimeout(debounce)
  latestRequest++ // a late answer must not change the URL of the page the user has moved on to
})

function changeSort() {
  void setQuery({ sort: sort.value === 'newest' ? undefined : sort.value, page: undefined })
}

function goToPage(page: number) {
  void setQuery({ page: page > 1 ? String(page) : undefined })
}

watch(
  () => route.query,
  () => {
    const q = queryFromUrl()
    if (search.value.trim() !== q.q) search.value = q.q
    sort.value = q.sort
    void load()
  },
  { immediate: true },
)
</script>

<template>
  <section>
    <h1 class="page-title">Products</h1>

    <div class="mt-4 flex flex-col gap-3 sm:flex-row">
      <label class="flex-1">
        <span class="sr-only">Search products</span>
        <input
          v-model="search"
          type="search"
          placeholder="Search products"
          data-test="search"
          class="field w-full"
        />
      </label>
      <label>
        <span class="sr-only">Sort</span>
        <select
          v-model="sort"
          data-test="sort"
          class="field w-full sm:w-auto"
          @change="changeSort"
        >
          <option v-for="s in SORTS" :key="s.value" :value="s.value">{{ s.label }}</option>
        </select>
      </label>
    </div>

    <ul
      v-if="state === 'loading'"
      class="mt-6 grid grid-cols-2 gap-4 md:grid-cols-3"
      data-test="skeleton"
      aria-busy="true"
    >
      <li v-for="n in 6" :key="n" class="card animate-pulse p-3">
        <div class="aspect-square rounded-control bg-line" />
        <div class="mt-3 h-4 w-3/4 rounded-control bg-line" />
        <div class="mt-2 h-4 w-1/3 rounded-control bg-line" />
      </li>
    </ul>

    <div
      v-else-if="state === 'error'"
      role="alert"
      class="mt-6 notice notice-danger"
      data-test="error"
    >
      <p>{{ error }}</p>
      <button type="button" class="btn btn-primary btn-sm mt-3" data-test="retry" @click="load">
        Try again
      </button>
    </div>

    <p v-else-if="result && result.meta.total === 0" class="mt-6 text-ink-soft wrap-anywhere" data-test="empty">
      {{ queryFromUrl().q ? `No products match “${queryFromUrl().q}”.` : 'No products yet.' }}
    </p>

    <template v-else-if="result">
      <ul class="mt-6 grid grid-cols-2 gap-4 md:grid-cols-3" data-test="products">
        <li v-for="product in result.data" :key="product.id">
          <RouterLink
            :to="{ name: 'product', params: { id: product.id } }"
            class="card block h-full overflow-hidden transition-colors hover:border-primary"
          >
            <img
              v-if="product.image_url"
              :src="product.image_url"
              :alt="product.name"
              loading="lazy"
              class="aspect-square w-full object-cover"
            />
            <div v-else class="flex aspect-square items-center justify-center bg-muted text-sm text-ink-soft">
              No image
            </div>
            <div class="p-3">
              <p class="font-medium wrap-anywhere" data-test="product-name">{{ product.name }}</p>
              <p class="text-ink-soft">{{ formatPrice(product.price_cents) }}</p>
              <p v-if="product.stock === 0" class="text-sm text-danger">Out of stock</p>
            </div>
          </RouterLink>
        </li>
      </ul>

      <nav v-if="result.meta.last_page > 1" class="mt-6 flex items-center justify-between" aria-label="Pages">
        <button
          type="button"
          class="btn btn-secondary btn-sm"
          :disabled="result.meta.page <= 1"
          @click="goToPage(result.meta.page - 1)"
        >
          Previous
        </button>
        <span class="text-sm text-ink-soft" data-test="page">
          Page {{ result.meta.page }} of {{ result.meta.last_page }}
        </span>
        <button
          type="button"
          class="btn btn-secondary btn-sm"
          :disabled="result.meta.page >= result.meta.last_page"
          data-test="next"
          @click="goToPage(result.meta.page + 1)"
        >
          Next
        </button>
      </nav>
    </template>
  </section>
</template>
