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
  <div class="min-h-screen">
    <header class="border-b border-line bg-surface">
      <nav class="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-x-6 gap-y-2 px-4 py-3">
        <RouterLink to="/" class="text-lg font-bold tracking-tight text-primary">ShopLite</RouterLink>
        <div class="flex min-w-0 flex-wrap items-center gap-x-4 gap-y-2 text-sm">
          <template v-if="auth.user">
            <RouterLink v-if="auth.isAdmin" to="/admin/products" class="nav-link" data-test="nav-admin">
              Manage products
            </RouterLink>
            <RouterLink to="/orders" class="nav-link" data-test="nav-orders">Orders</RouterLink>
            <RouterLink to="/cart" class="nav-link" data-test="nav-cart">Cart ({{ cart.count }})</RouterLink>
            <RouterLink
              to="/account"
              class="nav-link max-w-40 truncate"
              :title="auth.user.name"
              data-test="nav-user"
              >{{ auth.user.name }}</RouterLink
            >
            <span
              data-test="nav-role"
              class="badge"
              :class="auth.isAdmin ? 'bg-warning-soft text-warning' : 'bg-muted text-ink-soft'"
            >
              {{ auth.user.role }}
            </span>
            <button type="button" class="nav-link disabled:opacity-50" :disabled="loggingOut" @click="logout">
              Log out
            </button>
          </template>
          <template v-else-if="auth.loaded">
            <RouterLink to="/login" class="nav-link">Log in</RouterLink>
            <RouterLink to="/register" class="btn btn-primary btn-sm">Register</RouterLink>
          </template>
        </div>
      </nav>
    </header>
    <p
      v-if="auth.loadError || logoutError"
      role="alert"
      class="mx-auto max-w-5xl px-4 pt-4 text-sm text-danger"
    >
      {{ logoutError || auth.loadError }}
    </p>
    <main class="mx-auto max-w-5xl px-4 py-8">
      <RouterView />
    </main>
  </div>
</template>
