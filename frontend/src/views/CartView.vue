<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import { ApiError } from '@/api/http'
import { placeOrder } from '@/api/orders'
import { formatPrice } from '@/lib/money'
import { clearPendingOrder, hasPendingOrder, pendingOrderKey } from '@/lib/pendingOrder'
import { useAuthStore } from '@/stores/auth'
import { useCartStore } from '@/stores/cart'

const auth = useAuthStore()
const cartStore = useCartStore()
const router = useRouter()

/** The route requires a login, so a user is always there; 0 never matches a real id. */
const userId = (): number => auth.user?.id ?? 0

const loading = ref(true)
const placing = ref(false)
/** An earlier "Place order" of this user got no clear answer: the order may exist. */
const unknown = ref(hasPendingOrder(userId()))
const orderError = ref('')
/** Messages per product id: quantity errors, and the lines a refused order named. */
const lineErrors = ref<Record<number, string>>({})
const busyLine = ref<number | null>(null)

const lines = computed(() => cartStore.cart?.items ?? [])
const canOrder = computed(
  () => lines.value.length > 0 && lines.value.every((line) => line.available) && !placing.value,
)

onMounted(async () => {
  await cartStore.load()
  loading.value = false
})

/** A 4xx is a clear refusal: the server did not apply the request. */
const isRefusal = (err: unknown): err is ApiError =>
  err instanceof ApiError && err.status >= 400 && err.status < 500

/**
 * The status and code pairs only the order code itself answers with (OrderController,
 * OrderPlacement): a bad key, not enough stock, an empty cart or a product no longer sold.
 */
const ORDER_REFUSALS: ReadonlyArray<readonly [number, ApiError['code']]> = [
  [400, 'IDEMPOTENCY_KEY_REQUIRED'],
  [409, 'INSUFFICIENT_STOCK'],
  [422, 'CART_EMPTY'],
  [422, 'VALIDATION_FAILED'],
]

/**
 * The order itself was refused: the controller ran and, since a key that already has an order is
 * answered with that order first, no order exists for it. Both status and code must match, so a
 * 4xx from something in front of Laravel (a proxy's plain 400, code HTTP_ERROR) never counts.
 * 429, 401 and 419 are refused by middleware before that lookup, so they say nothing about an
 * earlier attempt with the same key.
 */
const isOrderRefusal = (err: unknown): err is ApiError =>
  err instanceof ApiError &&
  ORDER_REFUSALS.some(([status, code]) => err.status === status && err.code === code)

function setLineError(productId: number, message: string | null) {
  const next = { ...lineErrors.value }
  if (message === null) delete next[productId]
  else next[productId] = message
  lineErrors.value = next
}

/** `items.{product_id}` field errors of a refused order, per product id. */
function errorsPerLine(err: ApiError): Record<number, string> {
  const found: Record<number, string> = {}
  for (const [field, messages] of Object.entries(err.fields)) {
    const match = /^items\.(\d+)$/.exec(field)
    if (match && messages[0]) found[Number(match[1])] = messages[0]
  }
  return found
}

async function changeQuantity(productId: number, event: Event) {
  const input = event.target as HTMLInputElement
  const quantity = Number(input.value)
  if (!Number.isInteger(quantity) || quantity < 1 || quantity > 99) {
    setLineError(productId, 'Enter a whole number from 1 to 99.')
    input.value = String(cartStore.quantityOf(productId))
    return
  }
  busyLine.value = productId
  try {
    await cartStore.set(productId, quantity)
    setLineError(productId, null)
  } catch (err) {
    // Setting a quantity is safe to repeat, but the real cart is the truth: reload it.
    setLineError(
      productId,
      isRefusal(err)
        ? (err.fields.quantity?.[0] ?? err.message)
        : 'Could not confirm the change. This is your cart as it is saved.',
    )
    await cartStore.load()
    input.value = String(cartStore.quantityOf(productId))
  } finally {
    busyLine.value = null
  }
}

async function remove(productId: number) {
  busyLine.value = productId
  try {
    await cartStore.remove(productId)
    setLineError(productId, null)
  } catch (err) {
    setLineError(productId, isRefusal(err) ? err.message : 'Could not confirm the removal.')
    await cartStore.load()
  } finally {
    busyLine.value = null
  }
}

/**
 * Places the order with this attempt's key. Only a clear answer (the order, or a refusal of the
 * order: see isOrderRefusal) ends the attempt; a 429, 401 or 419 on "Check again" does not. A timeout, lost connection or 5xx leaves the outcome unknown: "Check again"
 * then sends the SAME key, which returns the order if it was placed and never makes a second one.
 */
async function submit() {
  // A key whose earlier attempt got no clear answer: that order may exist.
  const earlierUnanswered = unknown.value
  const owner = userId()
  placing.value = true
  orderError.value = ''
  lineErrors.value = {}
  try {
    const order = await placeOrder(pendingOrderKey(owner))
    clearPendingOrder(owner)
    unknown.value = false
    await cartStore.load()
    await router.push({ name: 'order', params: { id: order.id } })
  } catch (err) {
    if (isOrderRefusal(err)) {
      clearPendingOrder(owner)
      unknown.value = false
      orderError.value = err.message
      lineErrors.value = errorsPerLine(err)
      await cartStore.load()
    } else if (isRefusal(err) && !earlierUnanswered) {
      // 429, 401, 419: refused before any order code ran, and no earlier attempt is open.
      clearPendingOrder(owner)
      orderError.value = err.message
    } else {
      // No answer, or a refusal of THIS request (429, 401, 419) that says nothing about the
      // earlier attempt: keep the key and the "unknown" banner, so "Check again" can still find it.
      unknown.value = true
      if (isRefusal(err)) orderError.value = err.message
    }
  } finally {
    placing.value = false
  }
}
</script>

<template>
  <section>
    <h1 class="text-2xl font-bold">Your cart</h1>

    <div
      v-if="unknown"
      role="alert"
      class="mt-4 rounded border border-amber-300 bg-amber-50 p-4"
      data-test="order-unknown"
    >
      <p class="text-amber-900">
        We could not confirm your order: it may or may not have been placed. Check again to find
        out. This never places a second order.
      </p>
      <button
        type="button"
        class="mt-3 rounded bg-gray-900 px-3 py-1 text-white disabled:opacity-50"
        :disabled="placing"
        data-test="check-again"
        @click="submit"
      >
        {{ placing ? 'Checking…' : 'Check again' }}
      </button>
    </div>

    <!-- Above the cart states: a refusal can leave the cart empty (CART_EMPTY after another tab ordered). -->
    <p v-if="orderError" role="alert" class="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-800" data-test="order-error">
      {{ orderError }}
    </p>

    <div v-if="loading" class="mt-6 animate-pulse space-y-3" aria-busy="true" data-test="skeleton">
      <div class="h-16 rounded bg-gray-200" />
      <div class="h-16 rounded bg-gray-200" />
    </div>

    <div
      v-else-if="cartStore.loadError && !cartStore.cart"
      role="alert"
      class="mt-6 rounded border border-red-200 bg-red-50 p-4"
      data-test="load-error"
    >
      <p class="text-red-800">{{ cartStore.loadError }}</p>
      <button type="button" class="mt-3 rounded bg-gray-900 px-3 py-1 text-white" @click="cartStore.load">
        Try again
      </button>
    </div>

    <div v-else-if="lines.length === 0" class="mt-6" data-test="empty">
      <p class="text-gray-600">Your cart is empty.</p>
      <RouterLink to="/" class="mt-2 inline-block underline">Browse products</RouterLink>
    </div>

    <template v-else>
      <ul class="mt-6 divide-y divide-gray-200 border-y border-gray-200">
        <li
          v-for="line in lines"
          :key="line.product_id"
          class="flex flex-col gap-3 py-4 sm:flex-row sm:items-center"
          :class="{ 'bg-red-50': !line.available || lineErrors[line.product_id] }"
          :data-test="`line-${line.product_id}`"
        >
          <div class="min-w-0 flex-1">
            <RouterLink
              v-if="line.available"
              :to="{ name: 'product', params: { id: line.product_id } }"
              class="font-medium underline"
            >
              {{ line.name }}
            </RouterLink>
            <span v-else class="font-medium text-gray-500 line-through">{{ line.name }}</span>
            <p class="text-sm text-gray-600">{{ formatPrice(line.unit_price_cents) }} each</p>
            <p v-if="!line.available" class="text-sm text-red-700" data-test="unavailable">
              No longer sold. Remove it to place your order.
            </p>
            <p v-if="lineErrors[line.product_id]" class="text-sm text-red-700" data-test="line-error">
              {{ lineErrors[line.product_id] }}
            </p>
          </div>
          <div class="flex items-center gap-3">
            <label class="sr-only" :for="`qty-${line.product_id}`">Quantity of {{ line.name }}</label>
            <input
              :id="`qty-${line.product_id}`"
              type="number"
              min="1"
              max="99"
              :value="line.quantity"
              :disabled="!line.available || busyLine === line.product_id"
              class="w-20 rounded border border-gray-300 px-2 py-1"
              data-test="quantity"
              @change="changeQuantity(line.product_id, $event)"
            />
            <span class="w-24 text-right font-medium">{{ formatPrice(line.line_total_cents) }}</span>
            <button
              type="button"
              class="text-sm underline disabled:opacity-50"
              :disabled="busyLine === line.product_id"
              data-test="remove"
              @click="remove(line.product_id)"
            >
              Remove
            </button>
          </div>
        </li>
      </ul>

      <div class="mt-4 flex flex-col items-end gap-3">
        <p class="text-lg">
          Total <span class="font-bold" data-test="total">{{ formatPrice(cartStore.cart?.total_cents ?? 0) }}</span>
        </p>
        <button
          v-if="!unknown"
          type="button"
          class="rounded bg-gray-900 px-4 py-2 text-white disabled:opacity-50"
          :disabled="!canOrder"
          data-test="place-order"
          @click="submit"
        >
          {{ placing ? 'Placing order…' : 'Place order' }}
        </button>
      </div>
    </template>
  </section>
</template>
