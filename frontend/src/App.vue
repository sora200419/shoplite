<script setup lang="ts">
import { ref, watch } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import { ApiError } from '@/api/http'
import { useAuthStore } from '@/stores/auth'
import { useCartStore } from '@/stores/cart'

const auth = useAuthStore()
const cart = useCartStore()
const router = useRouter()

// The cart belongs to the logged-in user: load it on login, forget it on logout.
watch(
  () => auth.user?.id,
  (id) => (id === undefined ? cart.clear() : cart.load()),
  { immediate: true },
)

const loggingOut = ref(false)
const logoutError = ref('')

async function logout() {
  loggingOut.value = true
  logoutError.value = ''
  try {
    await auth.logout()
    await router.push({ name: 'login' })
  } catch (err) {
    logoutError.value = err instanceof ApiError ? err.message : 'Could not log out. Try again.'
  } finally {
    loggingOut.value = false
  }
}
</script>

<template>
  <div class="min-h-screen bg-white text-gray-900">
    <header class="border-b border-gray-200">
      <nav class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-2 px-4 py-3">
        <RouterLink to="/" class="text-lg font-semibold">ShopLite</RouterLink>
        <div class="flex items-center gap-3 text-sm">
          <template v-if="auth.user">
            <RouterLink v-if="auth.isAdmin" to="/admin/products" class="underline" data-test="nav-admin">
              Manage products
            </RouterLink>
            <RouterLink to="/orders" class="underline" data-test="nav-orders">Orders</RouterLink>
            <RouterLink to="/cart" class="underline" data-test="nav-cart">Cart ({{ cart.count }})</RouterLink>
            <RouterLink to="/account" class="font-medium" data-test="nav-user">{{ auth.user.name }}</RouterLink>
            <span
              data-test="nav-role"
              class="rounded px-2 py-0.5 text-xs font-medium"
              :class="auth.isAdmin ? 'bg-amber-100 text-amber-900' : 'bg-gray-100 text-gray-700'"
            >
              {{ auth.user.role }}
            </span>
            <button type="button" class="underline disabled:opacity-50" :disabled="loggingOut" @click="logout">
              Log out
            </button>
          </template>
          <template v-else-if="auth.loaded">
            <RouterLink to="/login" class="underline">Log in</RouterLink>
            <RouterLink to="/register" class="rounded bg-gray-900 px-3 py-1 text-white">Register</RouterLink>
          </template>
        </div>
      </nav>
    </header>
    <p
      v-if="auth.loadError || logoutError"
      role="alert"
      class="mx-auto max-w-5xl px-4 pt-4 text-sm text-red-700"
    >
      {{ logoutError || auth.loadError }}
    </p>
    <main class="mx-auto max-w-5xl px-4 py-8">
      <RouterView />
    </main>
  </div>
</template>
