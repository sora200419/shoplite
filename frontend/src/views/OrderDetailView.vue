<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch, type Ref } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { ApiError } from '@/api/http'
import { cancelOrder, getOrder, payOrder } from '@/api/orders'
import { formatPrice } from '@/lib/money'
import { formatCountdown, statusClass, statusLabel } from '@/lib/orderStatus'
import { clearPendingPayment, hasPendingPayment, pendingPaymentKey } from '@/lib/pendingPayment'
import { useAuthStore } from '@/stores/auth'
import type { Order } from '@/types/api'

const route = useRoute()
const auth = useAuthStore()

/** The route requires a login, so a user is always there; 0 never matches a real id. */
const userId = (): number => auth.user?.id ?? 0

const state = ref<'loading' | 'ready' | 'missing' | 'error'>('loading')
const order = ref<Order | null>(null)
const error = ref('')
const cancelling = ref(false)
const cancelMessage = ref('')
const paying = ref(false)
const payMessage = ref('')
/** An earlier "Pay now" of this user for this order got no clear answer: it may be paid. */
const payUnknown = ref(false)
/** This page just paid the order (shows that the confirmation email was queued). */
const justPaid = ref(false)

/** Seconds left to pay, counted down from the server's `seconds_left` (not the device clock). */
const remaining = ref(0)
let deadline = 0
let timer: ReturnType<typeof setInterval> | undefined
let latestRequest = 0

const isPending = computed(() => order.value?.status === 'pending')
const expired = computed(() => isPending.value && remaining.value === 0)
const busy = computed(() => paying.value || cancelling.value)

function tick() {
  remaining.value = Math.max(0, Math.ceil((deadline - Date.now()) / 1000))
  if (remaining.value === 0) clearInterval(timer)
}

function show(found: Order) {
  order.value = found
  clearInterval(timer)
  if (found.status !== 'pending') {
    // Paid or cancelled is final: an open payment key for it can never be needed again.
    clearPendingPayment(userId(), found.id)
    payUnknown.value = false
    remaining.value = 0
    return
  }
  payUnknown.value = hasPendingPayment(userId(), found.id)
  deadline = Date.now() + found.seconds_left * 1000
  tick()
  if (remaining.value > 0) timer = setInterval(tick, 1000)
}

onBeforeUnmount(() => clearInterval(timer))

/**
 * Loads the order; `quiet` keeps the page on screen (a reload after a cancel or pay attempt), and a
 * failed quiet reload is told in `notice`, the message of the action that asked for it.
 */
async function load(quiet = false, notice: Ref<string> = cancelMessage) {
  const ticket = ++latestRequest
  const id = Number(route.params.id)
  if (!quiet) {
    state.value = 'loading'
    payMessage.value = ''
    cancelMessage.value = ''
    justPaid.value = false
  }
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
      notice.value += ' The order could not be reloaded either; reload the page.'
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

/** A 4xx: the server refused this request without running it. */
const isRefusal = (err: unknown): err is ApiError =>
  err instanceof ApiError && err.status >= 400 && err.status < 500

/**
 * The status and code pairs only the payment code itself answers with (OrderController::pay,
 * OrderPayment): a bad key, a key that paid another order, or an order no longer pending.
 */
const PAYMENT_REFUSALS: ReadonlyArray<readonly [number, ApiError['code']]> = [
  [400, 'IDEMPOTENCY_KEY_REQUIRED'],
  [409, 'ORDER_NOT_PENDING'],
  [422, 'IDEMPOTENCY_KEY_REUSED'],
]

/**
 * The payment itself was refused: the payment code ran with this key and did not pay, and a key
 * that had already paid this order is answered with the paid order first, so nothing is open.
 * Both status and code must match, so a 4xx from something in front of Laravel never counts.
 * 429, 401 and 419 are refused by middleware first, so they say nothing about an earlier attempt
 * with the same key (FAILURES.md F-018).
 */
const isPaymentRefusal = (err: unknown): err is ApiError =>
  err instanceof ApiError &&
  PAYMENT_REFUSALS.some(([status, code]) => err.status === status && err.code === code)

/**
 * Pays with this payment's key. Only a clear answer (the paid order, or a refusal of the payment)
 * ends the attempt. A timeout, lost connection or 5xx leaves the outcome unknown: "Check again"
 * then sends the SAME key, which answers with the paid order if it went through and never pays
 * twice. A 429, 401 or 419 on "Check again" keeps that unknown outcome.
 */
async function pay() {
  if (!order.value) return
  const id = order.value.id
  const owner = userId()
  // A key whose earlier attempt got no clear answer: the order may be paid.
  const earlierUnanswered = payUnknown.value
  paying.value = true
  payMessage.value = ''
  try {
    const paid = await payOrder(id, pendingPaymentKey(owner, id))
    clearPendingPayment(owner, id)
    payUnknown.value = false
    show(paid)
    justPaid.value = paid.status === 'paid'
  } catch (err) {
    if (isPaymentRefusal(err)) {
      clearPendingPayment(owner, id)
      payUnknown.value = false
      payMessage.value = err.message
      await load(true, payMessage)
    } else if (isRefusal(err) && !earlierUnanswered) {
      // 429, 401, 419, 404: refused before any payment code ran, and no earlier attempt is open.
      clearPendingPayment(owner, id)
      payMessage.value = err.message
    } else {
      // No answer, or a refusal of THIS request that says nothing about the earlier attempt:
      // keep the key and the "unknown" notice, so "Check again" can still find the payment.
      payUnknown.value = true
      if (isRefusal(err)) payMessage.value = err.message
    }
  } finally {
    paying.value = false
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
      <div
        v-else-if="order.status === 'paid'"
        class="mt-4 rounded border border-green-300 bg-green-50 p-4 text-green-900"
        role="status"
        data-test="paid-note"
      >
        <p>
          Paid
          <span v-if="order.paid_at" data-test="paid-at">{{ new Date(order.paid_at).toLocaleString() }}</span>.
        </p>
        <p v-if="justPaid" class="mt-1 text-sm" data-test="email-queued">
          A confirmation email has been queued and is on its way.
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

      <div
        v-if="isPending && payUnknown"
        role="alert"
        class="mt-4 rounded border border-amber-300 bg-amber-50 p-4"
        data-test="pay-unknown"
      >
        <p class="text-amber-900">
          We could not confirm your payment: it may or may not have gone through. Check again to
          find out. This never pays twice.
        </p>
        <button
          type="button"
          class="mt-3 rounded bg-gray-900 px-3 py-1 text-white disabled:opacity-50"
          :disabled="busy"
          data-test="check-payment"
          @click="pay"
        >
          {{ paying ? 'Checking…' : 'Check again' }}
        </button>
      </div>

      <p v-if="payMessage" role="alert" class="mt-4 text-sm text-red-700" data-test="pay-message">
        {{ payMessage }}
      </p>
      <p v-if="cancelMessage" role="alert" class="mt-4 text-sm text-red-700" data-test="cancel-message">
        {{ cancelMessage }}
      </p>
      <div v-if="isPending" class="mt-4 flex flex-wrap gap-3">
        <button
          v-if="!expired && !payUnknown"
          type="button"
          class="rounded bg-gray-900 px-4 py-2 text-white disabled:opacity-50"
          :disabled="busy"
          data-test="pay"
          @click="pay"
        >
          {{ paying ? 'Paying…' : 'Pay now (test payment)' }}
        </button>
        <button
          type="button"
          class="rounded border border-gray-900 px-4 py-2 disabled:opacity-50"
          :disabled="busy"
          data-test="cancel"
          @click="cancel"
        >
          {{ cancelling ? 'Cancelling…' : 'Cancel order' }}
        </button>
      </div>
    </article>
  </section>
</template>
