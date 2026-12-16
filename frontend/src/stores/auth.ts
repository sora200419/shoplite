import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { ApiError, request } from '@/api/http'
import type { DataEnvelope, User } from '@/types/api'

export interface RegisterInput {
  name: string
  email: string
  password: string
  password_confirmation: string
}

/** Who is logged in. The server's session is the truth; this store only mirrors it. */
export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  /** True once the first /api/user check has finished, whatever its result. */
  const loaded = ref(false)
  /** Set when that check failed for a reason other than "not logged in" (e.g. the API is down). */
  const loadError = ref<string | null>(null)

  const isLoggedIn = computed(() => user.value !== null)
  const isAdmin = computed(() => user.value?.role === 'admin')

  async function fetchUser(): Promise<void> {
    try {
      user.value = (await request<DataEnvelope<User>>('GET', '/api/user')).data
      loadError.value = null
    } catch (err) {
      user.value = null
      const notLoggedIn = err instanceof ApiError && err.status === 401
      loadError.value = notLoggedIn
        ? null
        : err instanceof ApiError
          ? err.message
          : 'Could not check whether you are logged in.'
    } finally {
      loaded.value = true
    }
  }

  // A successful login or register proves the API is reachable again, so an earlier
  // "could not check" error no longer applies.
  async function login(email: string, password: string): Promise<void> {
    user.value = (await request<DataEnvelope<User>>('POST', '/api/login', { email, password })).data
    loadError.value = null
  }

  async function register(input: RegisterInput): Promise<void> {
    user.value = (await request<DataEnvelope<User>>('POST', '/api/register', input)).data
    loadError.value = null
  }

  async function logout(): Promise<void> {
    try {
      await request<void>('POST', '/api/logout')
    } catch (err) {
      // 401: the session had already ended, which is what logging out wants anyway.
      if (!(err instanceof ApiError && err.status === 401)) throw err
    }
    user.value = null
  }

  return { user, loaded, loadError, isLoggedIn, isAdmin, fetchUser, login, register, logout }
})
