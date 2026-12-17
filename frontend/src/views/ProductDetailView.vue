<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError } from '@/api/http'
import { getProduct } from '@/api/products'
import { formatPrice } from '@/lib/money'
import { useAuthStore } from '@/stores/auth'
import { useCartStore } from '@/stores/cart'
import type { Product } from '@/types/api'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const cartStore = useCartStore()

const quantity = ref(1)
const adding = ref(false)
const addMessage = ref('')
const addError = ref('')

/**
 * Adds `quantity` to what is already in the cart (the API sets a line's total quantity, so the
 * new total is sent: repeating it after a lost answer does not add twice). The cart is reloaded
 * first, so a copy from another tab or an earlier failed load never lowers a line; if that load
 * fails, nothing is sent. Guests log in first and come back here.
 */
async function addToCart() {
  if (!product.value) return
  if (!auth.isLoggedIn) {
    await router.push({ name: 'login', query: { redirect: route.fullPath } })
    return
  }
  adding.value = true
  addMessage.value = ''
  addError.value = ''
  try {
    await cartStore.load()
    if (cartStore.loadError !== null || !cartStore.cart) {
      addError.value = `Could not read your cart, so nothing was added: ${cartStore.loadError ?? 'no answer'}`
      return
    }
    await cartStore.set(product.value.id, cartStore.quantityOf(product.value.id) + quantity.value)
    addMessage.value = 'Added to your cart.'
  } catch (err) {
    if (err instanceof ApiError && err.status >= 400 && err.status < 500) {
      addError.value = err.fields.quantity?.[0] ?? err.fields.product?.[0] ?? err.message
    } else {
      addError.value = 'Could not confirm that it was added. Check your cart.'
      await cartStore.load()
    }
  } finally {
    adding.value = false
  }
}

const state = ref<'loading' | 'ready' | 'missing' | 'error'>('loading')
const product = ref<Product | null>(null)
const error = ref('')
let latestRequest = 0

async function load() {
  const ticket = ++latestRequest
  const id = Number(route.params.id)
  state.value = 'loading'
  if (!Number.isInteger(id) || id < 1) {
    state.value = 'missing'
    return
  }
  try {
    const found = await getProduct(id)
    if (ticket !== latestRequest) return
    product.value = found
    state.value = 'ready'
  } catch (err) {
    if (ticket !== latestRequest) return
    if (err instanceof ApiError && err.status === 404) {
      state.value = 'missing'
    } else {
      error.value = err instanceof ApiError ? err.message : 'Could not load this product.'
      state.value = 'error'
    }
  }
}

watch(() => route.params.id, load, { immediate: true })
</script>

<template>
  <section>
    <RouterLink to="/" class="text-sm underline">← All products</RouterLink>

    <div v-if="state === 'loading'" class="mt-6 grid animate-pulse gap-6 md:grid-cols-2" aria-busy="true" data-test="skeleton">
      <div class="aspect-square rounded bg-gray-200" />
      <div>
        <div class="h-6 w-2/3 rounded bg-gray-200" />
        <div class="mt-3 h-5 w-1/4 rounded bg-gray-200" />
      </div>
    </div>

    <div v-else-if="state === 'missing'" class="mt-6" data-test="not-found">
      <h1 class="text-2xl font-bold">Product not found</h1>
      <p class="mt-2 text-gray-600">It may have been removed. Browse the other products instead.</p>
    </div>

    <div v-else-if="state === 'error'" role="alert" class="mt-6 rounded border border-red-200 bg-red-50 p-4" data-test="error">
      <p class="text-red-800">{{ error }}</p>
      <button type="button" class="mt-3 rounded bg-gray-900 px-3 py-1 text-white" @click="load">Try again</button>
    </div>

    <article v-else-if="product" class="mt-6 grid gap-6 md:grid-cols-2">
      <img
        v-if="product.image_url"
        :src="product.image_url"
        :alt="product.name"
        class="aspect-square w-full rounded object-cover"
      />
      <div v-else class="flex aspect-square items-center justify-center rounded bg-gray-100 text-gray-500">No image</div>
      <div>
        <h1 class="text-2xl font-bold" data-test="name">{{ product.name }}</h1>
        <p class="mt-2 text-xl">{{ formatPrice(product.price_cents) }}</p>
        <p class="mt-2 text-sm" :class="product.stock > 0 ? 'text-gray-600' : 'text-red-700'" data-test="stock">
          {{ product.stock > 0 ? `${product.stock} in stock` : 'Out of stock' }}
        </p>
        <p v-if="product.description" class="mt-4 whitespace-pre-line text-gray-800">{{ product.description }}</p>
        <form v-if="product.stock > 0" class="mt-6 flex flex-wrap items-end gap-3" @submit.prevent="addToCart">
          <label class="text-sm">
            Quantity
            <input
              v-model.number="quantity"
              type="number"
              min="1"
              :max="Math.min(99, product.stock)"
              required
              class="mt-1 block w-20 rounded border border-gray-300 px-2 py-1"
              data-test="add-quantity"
            />
          </label>
          <button
            type="submit"
            class="rounded bg-gray-900 px-4 py-2 text-white disabled:opacity-50"
            :disabled="adding"
            data-test="add-to-cart"
          >
            {{ adding ? 'Adding…' : 'Add to cart' }}
          </button>
        </form>
        <p v-if="addMessage" class="mt-2 text-sm text-green-800" role="status" data-test="added">
          {{ addMessage }} <RouterLink to="/cart" class="underline">View cart</RouterLink>
        </p>
        <p v-if="addError" class="mt-2 text-sm text-red-700" role="alert" data-test="add-error">{{ addError }}</p>
      </div>
    </article>
  </section>
</template>
