<script setup lang="ts">
import { reactive, ref } from 'vue'
import { RouterLink, useRouter } from 'vue-router'
import FormField from '@/components/FormField.vue'
import { ApiError } from '@/api/http'
import { useAuthStore, type RegisterInput } from '@/stores/auth'
import type { FieldErrors } from '@/types/api'

const auth = useAuthStore()
const router = useRouter()

const form = reactive<RegisterInput>({ name: '', email: '', password: '', password_confirmation: '' })
const submitting = ref(false)
const fieldErrors = ref<FieldErrors>({})
const formError = ref('')

async function submit() {
  submitting.value = true
  fieldErrors.value = {}
  formError.value = ''
  try {
    await auth.register({ ...form })
    await router.push('/')
  } catch (err) {
    if (err instanceof ApiError) {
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
    <h1 class="text-2xl font-bold">Create an account</h1>
    <form class="mt-6 space-y-4" @submit.prevent="submit">
      <FormField id="name" v-model="form.name" label="Name" autocomplete="name" :errors="fieldErrors.name" />
      <FormField
        id="email"
        v-model="form.email"
        label="Email"
        type="email"
        autocomplete="email"
        :errors="fieldErrors.email"
      />
      <FormField
        id="password"
        v-model="form.password"
        label="Password (at least 8 characters)"
        type="password"
        autocomplete="new-password"
        :errors="fieldErrors.password"
      />
      <FormField
        id="password_confirmation"
        v-model="form.password_confirmation"
        label="Repeat password"
        type="password"
        autocomplete="new-password"
        :errors="fieldErrors.password_confirmation"
      />
      <p v-if="formError" role="alert" data-test="form-error" class="text-sm text-red-700">{{ formError }}</p>
      <button
        type="submit"
        :disabled="submitting"
        class="w-full rounded bg-gray-900 px-4 py-2 font-medium text-white disabled:opacity-50"
      >
        {{ submitting ? 'Creating account…' : 'Create account' }}
      </button>
    </form>
    <p class="mt-4 text-sm text-gray-600">
      Already registered? <RouterLink to="/login" class="underline">Log in</RouterLink>
    </p>
  </section>
</template>
