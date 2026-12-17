<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { ApiError } from '@/api/http'
import { cancelOrder, getOrder } from '@/api/orders'
import { formatPrice } from '@/lib/money'
import { formatCountdown, statusClass, statusLabel } from '@/lib/orderStatus'
import type { Order } from '@/types/api'

const route = useRoute()

const state = ref<'loading' | 'ready' | 'missing' | 'error'>('loading')
const order = ref<Order | null>(null)
const error = ref('')
const cancelling = ref(false)
const cancelMessage = ref('')

/** Seconds left to pay, counted down from the server's `seconds_left` (not the device clock). */
const remaining = ref(0)
let deadline = 0
let timer: ReturnType<typeof setInterval> | undefined
let latestRequest = 0

const isPending = computed(() => order.value?.status === 'pending')
const expired = computed(() => isPending.value && remaining.value === 0)

function tick() {
  remaining.value = Math.max(0, Math.ceil((deadline - Date.now()) / 1000))
  if (remaining.value === 0) clearInterval(timer)
}

function show(found: Order) {
  order.value = found
  clearInterval(timer)
  if (found.status !== 'pending') {
    remaining.value = 0
    return
  }
  deadline = Date.now() + found.seconds_left * 1000
  tick()
  if (remaining.value > 0) timer = setInterval(tick, 1000)
}

onBeforeUnmount(() => clearInterval(timer))

/** Loads the order; `quiet` keeps the page on screen (a reload after a cancel attempt). */
async function load(quiet = false) {
  const ticket = ++latestRequest
  const id = Number(route.params.id)
  if (!quiet) state.value = 'loading'
  if (!Number.isInteger(id) || id < 1) {
    state.value = 'missing'
    return
  }
  try {
    const found = await getOrder(id)
    if (ticket !== latestRequest) return
    show(found)
    state.value = 'ready'
  } catch (err) {
    if (ticket !== latestRequest) return
    if (err instanceof ApiError && err.status === 404) {
      state.value = 'missing'
    } else if (!quiet) {
      error.value = err instanceof ApiError ? err.message : 'Could not load this order.'
      state.value = 'error'
    } else {
      cancelMessage.value += ' The order could not be reloaded either; reload the page.'
    }
  }
}

/**
 * Cancels once. Without a clear answer (timeout, lost connection, 5xx) the order is reloaded to
 * show what really happened; the cancel is never sent again by itself.
 */
async function cancel() {
  if (!order.value) return
  cancelling.value = true
  cancelMessage.value = ''
  try {
    show(await cancelOrder(order.value.id))
  } catch (err) {
    cancelMessage.value =
      err instanceof ApiError && err.status >= 400 && err.status < 500
        ? err.message
        : 'We could not confirm the cancellation. This is the order as it is now.'
    await load(true)
  } finally {
    cancelling.value = false
  }
}

watch(() => route.params.id, () => load(), { immediate: true })
</script>

<template>
  <section>
    <RouterLink to="/orders" class="text-sm underline">← My orders</RouterLink>

    <div v-if="state === 'loading'" class="mt-6 animate-pulse space-y-3" aria-busy="true" data-test="skeleton">
      <div class="h-6 w-1/3 rounded bg-gray-200" />
      <div class="h-24 rounded bg-gray-200" />
    </div>

    <div v-else-if="state === 'missing'" class="mt-6" data-test="not-found">
      <h1 class="text-2xl font-bold">Order not found</h1>
      <p class="mt-2 text-gray-600">There is no order with this number in your account.</p>
    </div>

    <div v-else-if="state === 'error'" role="alert" class="mt-6 rounded border border-red-200 bg-red-50 p-4">
      <p class="text-red-800">{{ error }}</p>
      <button type="button" class="mt-3 rounded bg-gray-900 px-3 py-1 text-white" @click="load()">Try again</button>
    </div>

    <article v-else-if="order" class="mt-6">
      <div class="flex flex-wrap items-center gap-3">
        <h1 class="text-2xl font-bold">Order #{{ order.id }}</h1>
        <span class="rounded px-2 py-0.5 text-xs font-medium" :class="statusClass(order.status)" data-test="status">
          {{ statusLabel(order.status) }}
        </span>
      </div>
      <p class="mt-1 text-sm text-gray-600">Placed {{ new Date(order.created_at).toLocaleString() }}</p>

      <div v-if="isPending" class="mt-4 rounded border border-amber-300 bg-amber-50 p-4" data-test="countdown-box">
        <p v-if="!expired" class="text-amber-900">
          Pay within <span class="font-mono font-bold" data-test="countdown">{{ formatCountdown(remaining) }}</span>,
          or the order is cancelled and the products go back on sale.
        </p>
        <p v-else class="text-amber-900" role="status" data-test="expired">
          This order has expired and is being cancelled.
        </p>
      </div>
      <p v-else-if="order.status === 'cancelled'" class="mt-4 text-gray-700" data-test="cancelled-note">
        {{ order.cancel_reason === 'expired' ? 'Cancelled because it was not paid in time.' : 'You cancelled this order.' }}
      </p>

      <ul class="mt-6 divide-y divide-gray-200 border-y border-gray-200">
        <li v-for="item in order.items" :key="item.product_id" class="flex flex-wrap justify-between gap-2 py-3">
          <span>{{ item.product_name }} × {{ item.quantity }}</span>
          <span class="text-sm text-gray-600">{{ formatPrice(item.unit_price_cents) }} each</span>
          <span class="font-medium">{{ formatPrice(item.line_total_cents) }}</span>
        </li>
      </ul>
      <p class="mt-4 text-right text-lg">
        Total <span class="font-bold" data-test="total">{{ formatPrice(order.total_cents) }}</span>
      </p>

      <p v-if="cancelMessage" role="alert" class="mt-4 text-sm text-red-700" data-test="cancel-message">
        {{ cancelMessage }}
      </p>
      <button
        v-if="isPending"
        type="button"
        class="mt-4 rounded border border-gray-900 px-4 py-2 disabled:opacity-50"
        :disabled="cancelling"
        data-test="cancel"
        @click="cancel"
      >
        {{ cancelling ? 'Cancelling…' : 'Cancel order' }}
      </button>
    </article>
  </section>
</template>
