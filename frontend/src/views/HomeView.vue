<script setup lang="ts">
import { onMounted, ref } from 'vue'

type ApiStatus = 'checking' | 'up' | 'down'

const status = ref<ApiStatus>('checking')
const detail = ref('')

onMounted(async () => {
  try {
    const res = await fetch('/up', { signal: AbortSignal.timeout(5000) })
    status.value = res.ok ? 'up' : 'down'
    detail.value = res.ok ? '' : `HTTP ${res.status}`
  } catch (err) {
    status.value = 'down'
    detail.value = err instanceof Error ? err.name : 'network error'
  }
})
</script>

<template>
  <section>
    <h1 class="text-2xl font-bold">ShopLite</h1>
    <p class="mt-2 text-gray-600">Walking skeleton: Vue 3 SPA talking to a Laravel API.</p>
    <p class="mt-6" data-test="api-status">
      API:
      <span v-if="status === 'checking'" class="text-gray-500">checking…</span>
      <span v-else-if="status === 'up'" class="font-medium text-green-700">up</span>
      <span v-else class="font-medium text-red-700">down {{ detail }}</span>
    </p>
  </section>
</template>
