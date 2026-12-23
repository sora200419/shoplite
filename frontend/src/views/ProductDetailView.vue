<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { ApiError } from '@/api/http'
import { getProduct } from '@/api/products'
import { formatPrice } from '@/lib/money'
import { usePageTitle } from '@/lib/pageTitle'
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

usePageTitle(() => {
  if (state.value === 'missing') return 'Product not found'
  return state.value === 'ready' ? product.value?.name : undefined
})
</script>

<template>
  <section>
    <RouterLink to="/" class="link text-sm">← All products</RouterLink>

    <div v-if="state === 'loading'" class="mt-6 grid animate-pulse gap-6 md:grid-cols-2" aria-busy="true" data-test="skeleton">
      <div class="aspect-square rounded-control bg-line" />
      <div>
        <div class="h-6 w-2/3 rounded-control bg-line" />
        <div class="mt-3 h-5 w-1/4 rounded-control bg-line" />
      </div>
    </div>

    <div v-else-if="state === 'missing'" class="mt-6" data-test="not-found">
      <h1 class="page-title">Product not found</h1>
      <p class="mt-2 text-ink-soft">It may have been removed. Browse the other products instead.</p>
    </div>

    <div v-else-if="state === 'error'" role="alert" class="mt-6 notice notice-danger" data-test="error">
      <p>{{ error }}</p>
      <button type="button" class="btn btn-primary btn-sm mt-3" @click="load">Try again</button>
    </div>

    <article v-else-if="product" class="mt-6 grid gap-6 md:grid-cols-2">
      <img
        v-if="product.image_url"
        :src="product.image_url"
        :alt="product.name"
        class="card aspect-square w-full object-cover"
      />
      <div v-else class="flex aspect-square items-center justify-center rounded-card bg-muted text-ink-soft">No image</div>
      <div>
        <h1 class="page-title wrap-anywhere" data-test="name">{{ product.name }}</h1>
        <p class="mt-2 text-xl font-medium">{{ formatPrice(product.price_cents) }}</p>
        <p class="mt-2 text-sm" :class="product.stock > 0 ? 'text-ink-soft' : 'text-danger'" data-test="stock">
          {{ product.stock > 0 ? `${product.stock} in stock` : 'Out of stock' }}
        </p>
        <p v-if="product.description" class="mt-4 whitespace-pre-line wrap-anywhere">{{ product.description }}</p>
        <form v-if="product.stock > 0" class="mt-6 flex flex-wrap items-end gap-3" @submit.prevent="addToCart">
          <label class="text-sm">
            Quantity
            <input
              v-model.number="quantity"
              type="number"
              min="1"
              :max="Math.min(99, product.stock)"
              required
              class="field mt-1 block w-20"
              data-test="add-quantity"
            />
          </label>
          <button
            type="submit"
            class="btn btn-primary"
            :disabled="adding"
            data-test="add-to-cart"
          >
            {{ adding ? 'Adding…' : 'Add to cart' }}
          </button>
        </form>
        <p v-if="addMessage" class="mt-2 text-sm text-success" role="status" data-test="added">
          {{ addMessage }} <RouterLink to="/cart" class="link">View cart</RouterLink>
        </p>
        <p v-if="addError" class="mt-2 text-sm text-danger" role="alert" data-test="add-error">{{ addError }}</p>
      </div>
    </article>
  </section>
</template>
