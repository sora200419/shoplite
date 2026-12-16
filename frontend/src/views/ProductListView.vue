<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter, type LocationQuery } from 'vue-router'
import { ApiError } from '@/api/http'
import { listProducts, type ProductQuery } from '@/api/products'
import { formatPrice } from '@/lib/money'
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
  const page = Number(first(route.query.page))
  return {
    q: first(route.query.q).trim(),
    sort: SORTS.some((s) => s.value === sort) ? (sort as ProductSort) : 'newest',
    page: Number.isInteger(page) && page > 0 ? page : 1,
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
onBeforeUnmount(() => clearTimeout(debounce))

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
    <h1 class="text-2xl font-bold">Products</h1>

    <div class="mt-4 flex flex-col gap-3 sm:flex-row">
      <label class="flex-1">
        <span class="sr-only">Search products</span>
        <input
          v-model="search"
          type="search"
          placeholder="Search products"
          data-test="search"
          class="w-full rounded border border-gray-300 px-3 py-2 focus:border-gray-900 focus:ring-1 focus:ring-gray-900 focus:outline-none"
        />
      </label>
      <label>
        <span class="sr-only">Sort</span>
        <select
          v-model="sort"
          data-test="sort"
          class="w-full rounded border border-gray-300 px-3 py-2 sm:w-auto"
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
      <li v-for="n in 6" :key="n" class="animate-pulse rounded border border-gray-200 p-3">
        <div class="aspect-square rounded bg-gray-200" />
        <div class="mt-3 h-4 w-3/4 rounded bg-gray-200" />
        <div class="mt-2 h-4 w-1/3 rounded bg-gray-200" />
      </li>
    </ul>

    <div
      v-else-if="state === 'error'"
      role="alert"
      class="mt-6 rounded border border-red-200 bg-red-50 p-4"
      data-test="error"
    >
      <p class="text-red-800">{{ error }}</p>
      <button type="button" class="mt-3 rounded bg-gray-900 px-3 py-1 text-white" data-test="retry" @click="load">
        Try again
      </button>
    </div>

    <p v-else-if="result && result.data.length === 0" class="mt-6 text-gray-600" data-test="empty">
      {{ queryFromUrl().q ? `No products match “${queryFromUrl().q}”.` : 'No products yet.' }}
    </p>

    <template v-else-if="result">
      <ul class="mt-6 grid grid-cols-2 gap-4 md:grid-cols-3" data-test="products">
        <li v-for="product in result.data" :key="product.id">
          <RouterLink
            :to="{ name: 'product', params: { id: product.id } }"
            class="block rounded border border-gray-200 p-3 hover:border-gray-900 focus:outline-none focus-visible:ring-2 focus-visible:ring-gray-900"
          >
            <img
              v-if="product.image_url"
              :src="product.image_url"
              :alt="product.name"
              loading="lazy"
              class="aspect-square w-full rounded object-cover"
            />
            <div v-else class="flex aspect-square items-center justify-center rounded bg-gray-100 text-sm text-gray-500">
              No image
            </div>
            <p class="mt-2 font-medium" data-test="product-name">{{ product.name }}</p>
            <p class="text-gray-700">{{ formatPrice(product.price_cents) }}</p>
            <p v-if="product.stock === 0" class="text-sm text-red-700">Out of stock</p>
          </RouterLink>
        </li>
      </ul>

      <nav v-if="result.meta.last_page > 1" class="mt-6 flex items-center justify-between" aria-label="Pages">
        <button
          type="button"
          class="rounded border border-gray-300 px-3 py-1 disabled:opacity-50"
          :disabled="result.meta.page <= 1"
          @click="goToPage(result.meta.page - 1)"
        >
          Previous
        </button>
        <span class="text-sm text-gray-600" data-test="page">
          Page {{ result.meta.page }} of {{ result.meta.last_page }}
        </span>
        <button
          type="button"
          class="rounded border border-gray-300 px-3 py-1 disabled:opacity-50"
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
