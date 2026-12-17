<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { ApiError } from '@/api/http'
import { listOrders } from '@/api/orders'
import { formatPrice } from '@/lib/money'
import { statusLabel, statusClass } from '@/lib/orderStatus'
import type { Order } from '@/types/api'

const route = useRoute()

const state = ref<'loading' | 'ready' | 'error'>('loading')
const orders = ref<Order[]>([])
const page = ref(1)
const lastPage = ref(1)
const error = ref('')
let latestRequest = 0

function pageFromQuery(): number {
  const value = Number(route.query.page)
  return Number.isInteger(value) && value > 0 ? value : 1
}

async function load() {
  const ticket = ++latestRequest
  state.value = 'loading'
  try {
    const result = await listOrders(pageFromQuery())
    if (ticket !== latestRequest) return
    orders.value = result.data
    page.value = result.meta.page
    lastPage.value = result.meta.last_page
    state.value = 'ready'
  } catch (err) {
    if (ticket !== latestRequest) return
    error.value = err instanceof ApiError ? err.message : 'Could not load your orders.'
    state.value = 'error'
  }
}

watch(() => route.query.page, load, { immediate: true })
</script>

<template>
  <section>
    <h1 class="text-2xl font-bold">My orders</h1>

    <div v-if="state === 'loading'" class="mt-6 animate-pulse space-y-3" aria-busy="true" data-test="skeleton">
      <div class="h-12 rounded bg-gray-200" />
      <div class="h-12 rounded bg-gray-200" />
    </div>

    <div v-else-if="state === 'error'" role="alert" class="mt-6 rounded border border-red-200 bg-red-50 p-4">
      <p class="text-red-800">{{ error }}</p>
      <button type="button" class="mt-3 rounded bg-gray-900 px-3 py-1 text-white" @click="load">Try again</button>
    </div>

    <p v-else-if="orders.length === 0" class="mt-6 text-gray-600" data-test="empty">
      No orders yet. <RouterLink to="/" class="underline">Browse products</RouterLink>
    </p>

    <template v-else>
      <ul class="mt-6 divide-y divide-gray-200 border-y border-gray-200">
        <li v-for="order in orders" :key="order.id" data-test="order-row">
          <RouterLink
            :to="{ name: 'order', params: { id: order.id } }"
            class="flex flex-wrap items-center justify-between gap-2 py-3 hover:bg-gray-50"
          >
            <span class="font-medium">Order #{{ order.id }}</span>
            <span class="text-sm text-gray-600">{{ new Date(order.created_at).toLocaleString() }}</span>
            <span class="rounded px-2 py-0.5 text-xs font-medium" :class="statusClass(order.status)">
              {{ statusLabel(order.status) }}
            </span>
            <span class="font-medium">{{ formatPrice(order.total_cents) }}</span>
          </RouterLink>
        </li>
      </ul>
      <nav v-if="lastPage > 1" class="mt-4 flex items-center gap-4 text-sm" aria-label="Pages">
        <RouterLink v-if="page > 1" :to="{ query: { page: page - 1 } }" class="underline">Previous</RouterLink>
        <span>Page {{ page }} of {{ lastPage }}</span>
        <RouterLink v-if="page < lastPage" :to="{ query: { page: page + 1 } }" class="underline">Next</RouterLink>
      </nav>
    </template>
  </section>
</template>
