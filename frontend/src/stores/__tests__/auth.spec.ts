import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useAuthStore } from '../auth'
import type { User } from '@/types/api'

const ada: User = { id: 1, name: 'Ada Lovelace', email: 'ada@example.test', role: 'customer' }

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

beforeEach(() => {
  setActivePinia(createPinia())
  // A CSRF cookie is already there, so each action makes exactly one request.
  document.cookie = 'XSRF-TOKEN=t; path=/'
})
afterEach(() => vi.unstubAllGlobals())

describe('auth store', () => {
  it('stores the user after a successful login', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(json(200, { data: ada })))
    const auth = useAuthStore()

    await auth.login('ada@example.test', 'correct-horse-9')

    expect(auth.user).toEqual(ada)
    expect(auth.isLoggedIn).toBe(true)
    expect(auth.isAdmin).toBe(false)
  })

  it('passes the field errors of a 422 on and stays logged out', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValueOnce(
        json(422, {
          error: { code: 'VALIDATION_FAILED', message: 'Invalid.', fields: { email: ['Taken.'] } },
        }),
      ),
    )
    const auth = useAuthStore()

    await expect(
      auth.register({ name: 'Ada', email: 'ada@example.test', password: 'x', password_confirmation: 'x' }),
    ).rejects.toMatchObject({ status: 422, fields: { email: ['Taken.'] } })
    expect(auth.user).toBeNull()
  })

  it('treats 401 on /api/user as logged out, not as an error', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn().mockResolvedValueOnce(json(401, { error: { code: 'UNAUTHENTICATED', message: 'No.' } })),
    )
    const auth = useAuthStore()

    await auth.fetchUser()

    expect(auth.user).toBeNull()
    expect(auth.loaded).toBe(true)
    expect(auth.loadError).toBeNull()
  })

  it('keeps an API outage visible instead of pretending the user is a guest', async () => {
    vi.stubGlobal('fetch', vi.fn().mockRejectedValueOnce(new TypeError('Failed to fetch')))
    const auth = useAuthStore()

    await auth.fetchUser()

    expect(auth.user).toBeNull()
    expect(auth.loaded).toBe(true)
    expect(auth.loadError).toMatch(/Could not reach the server/)
  })

  it('clears an earlier outage error after a successful login', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn<typeof fetch>()
        .mockRejectedValueOnce(new TypeError('Failed to fetch'))
        .mockResolvedValueOnce(json(200, { data: ada })),
    )
    const auth = useAuthStore()
    await auth.fetchUser()
    expect(auth.loadError).not.toBeNull()

    await auth.login('ada@example.test', 'correct-horse-9')

    expect(auth.user).toEqual(ada)
    expect(auth.loadError).toBeNull()
  })

  it('clears the user on logout, also when the session had already ended', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValueOnce(json(200, { data: ada }))
        .mockResolvedValueOnce(json(401, { error: { code: 'UNAUTHENTICATED', message: 'No.' } })),
    )
    const auth = useAuthStore()
    await auth.login('ada@example.test', 'correct-horse-9')

    await auth.logout()

    expect(auth.user).toBeNull()
  })

  it('keeps the user when logout fails for another reason', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValueOnce(json(200, { data: ada }))
        .mockResolvedValueOnce(json(500, { error: { code: 'SERVER_ERROR', message: 'Oops.' } })),
    )
    const auth = useAuthStore()
    await auth.login('ada@example.test', 'correct-horse-9')

    await expect(auth.logout()).rejects.toMatchObject({ status: 500 })
    expect(auth.user).toEqual(ada)
  })
})
