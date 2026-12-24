<script setup lang="ts">
import { onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError } from '@/api/http'
import { listOrders } from '@/api/orders'
import { formatPrice } from '@/lib/money'
import { statusLabel, statusClass } from '@/lib/orderStatus'
import { pageNumber } from '@/lib/pageNumber'
import type { Order } from '@/types/api'

const route = useRoute()
const router = useRouter()

const state = ref<'loading' | 'ready' | 'error'>('loading')
const orders = ref<Order[]>([])
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const error = ref('')
let latestRequest = 0

async function load() {
  const ticket = ++latestRequest
  state.value = 'loading'
  try {
    const result = await listOrders(pageNumber(route.query.page))
    if (ticket !== latestRequest) return
    if (result.meta.page > result.meta.last_page) {
      // Past the end (an old link): show the last page. The new URL loads it.
      const last = result.meta.last_page
      await router.replace({ query: last > 1 ? { page: last } : {} })
      return
    }
    orders.value = result.data
    page.value = result.meta.page
    lastPage.value = result.meta.last_page
    total.value = result.meta.total
    state.value = 'ready'
  } catch (err) {
    if (ticket !== latestRequest) return
    error.value = err instanceof ApiError ? err.message : 'Could not load your orders.'
    state.value = 'error'
  }
}

watch(() => route.query.page, load, { immediate: true })
// A late answer must not change the URL of the page the user has moved on to.
onBeforeUnmount(() => latestRequest++)
</script>

<template>
  <section>
    <h1 class="page-title">My orders</h1>

    <div v-if="state === 'loading'" class="mt-6 animate-pulse space-y-3" aria-busy="true" data-test="skeleton">
      <div class="h-12 rounded-control bg-line" />
      <div class="h-12 rounded-control bg-line" />
    </div>

    <div v-else-if="state === 'error'" role="alert" class="mt-6 notice notice-danger">
      <p>{{ error }}</p>
      <button type="button" class="btn btn-primary btn-sm mt-3" @click="load">Try again</button>
    </div>

    <p v-else-if="total === 0" class="mt-6 text-ink-soft" data-test="empty">
      No orders yet. <RouterLink to="/" class="link">Browse products</RouterLink>
    </p>

    <template v-else>
      <ul class="card mt-6 divide-y divide-line overflow-hidden">
        <li v-for="order in orders" :key="order.id" data-test="order-row">
          <RouterLink
            :to="{ name: 'order', params: { id: order.id } }"
            class="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 px-4 py-3 hover:bg-muted"
          >
            <span class="font-medium">Order #{{ order.id }}</span>
            <span class="text-sm text-ink-soft">{{ new Date(order.created_at).toLocaleString() }}</span>
            <span class="badge" :class="statusClass(order.status)">
              {{ statusLabel(order.status) }}
            </span>
            <span class="font-medium">{{ formatPrice(order.total_cents) }}</span>
          </RouterLink>
        </li>
      </ul>
      <nav v-if="lastPage > 1" class="mt-4 flex items-center gap-4 text-sm" aria-label="Pages">
        <RouterLink v-if="page > 1" :to="{ query: { page: page - 1 } }" class="btn btn-secondary btn-sm">Previous</RouterLink>
        <span>Page {{ page }} of {{ lastPage }}</span>
        <RouterLink v-if="page < lastPage" :to="{ query: { page: page + 1 } }" class="btn btn-secondary btn-sm">Next</RouterLink>
      </nav>
    </template>
  </section>
</template>
