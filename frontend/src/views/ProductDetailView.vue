<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink, useRoute } from 'vue-router'
import { ApiError } from '@/api/http'
import { getProduct } from '@/api/products'
import { formatPrice } from '@/lib/money'
import type { Product } from '@/types/api'

const route = useRoute()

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
      </div>
    </article>
  </section>
</template>
