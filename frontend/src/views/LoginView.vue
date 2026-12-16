<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import FormField from '@/components/FormField.vue'
import { ApiError } from '@/api/http'
import { safeRedirect } from '@/router/redirect'
import { useAuthStore } from '@/stores/auth'
import type { FieldErrors } from '@/types/api'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const email = ref('')
const password = ref('')
const submitting = ref(false)
const fieldErrors = ref<FieldErrors>({})
const formError = ref('')

// After a 429: seconds until the server accepts another attempt.
const retryIn = ref(0)
let countdown: ReturnType<typeof setInterval> | undefined

function startCountdown(seconds: number) {
  clearInterval(countdown)
  retryIn.value = seconds
  countdown = setInterval(() => {
    retryIn.value -= 1
    if (retryIn.value <= 0) clearInterval(countdown)
  }, 1000)
}

onBeforeUnmount(() => clearInterval(countdown))

async function submit() {
  submitting.value = true
  fieldErrors.value = {}
  formError.value = ''
  try {
    await auth.login(email.value, password.value)
    await router.push(safeRedirect(route.query.redirect))
  } catch (err) {
    if (err instanceof ApiError && err.code === 'TOO_MANY_ATTEMPTS') {
      startCountdown(err.retryAfter ?? 60)
    } else if (err instanceof ApiError) {
      fieldErrors.value = err.fields
      if (err.code !== 'VALIDATION_FAILED') formError.value = err.message
    } else {
      console.error(err)
      formError.value = 'Something went wrong. Try again.'
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <section class="mx-auto max-w-sm">
    <h1 class="text-2xl font-bold">Log in</h1>
    <form class="mt-6 space-y-4" @submit.prevent="submit">
      <FormField
        id="email"
        v-model="email"
        label="Email"
        type="email"
        autocomplete="email"
        :errors="fieldErrors.email"
      />
      <FormField
        id="password"
        v-model="password"
        label="Password"
        type="password"
        autocomplete="current-password"
        :errors="fieldErrors.password"
      />
      <p v-if="retryIn > 0" role="alert" data-test="retry" class="text-sm text-red-700">
        Too many attempts. Try again in {{ retryIn }} seconds.
      </p>
      <p v-else-if="formError" role="alert" data-test="form-error" class="text-sm text-red-700">
        {{ formError }}
      </p>
      <button
        type="submit"
        :disabled="submitting || retryIn > 0"
        class="w-full rounded bg-gray-900 px-4 py-2 font-medium text-white disabled:opacity-50"
      >
        {{ submitting ? 'Logging in…' : 'Log in' }}
      </button>
    </form>
    <p class="mt-4 text-sm text-gray-600">
      No account yet? <RouterLink to="/register" class="underline">Register</RouterLink>
    </p>
  </section>
</template>
