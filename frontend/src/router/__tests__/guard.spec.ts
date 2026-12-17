import { afterEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import router from '../index'
import { useAuthStore } from '@/stores/auth'

afterEach(() => vi.unstubAllGlobals())

function userAnswer(role: 'customer' | 'admin') {
  return new Response(
    JSON.stringify({ data: { id: 1, name: 'Ada', email: 'ada@example.test', role } }),
    {
      status: 200,
      headers: { 'Content-Type': 'application/json' },
    },
  )
}

describe('admin pages', () => {
  it('send a logged-in customer home', async () => {
    setActivePinia(createPinia())
    vi.stubGlobal('fetch', vi.fn<typeof fetch>().mockResolvedValue(userAnswer('customer')))

    await router.push('/admin/products')

    expect(router.currentRoute.value.name).toBe('home')
  })

  it('let an admin in', async () => {
    setActivePinia(createPinia())
    vi.stubGlobal('fetch', vi.fn<typeof fetch>().mockResolvedValue(userAnswer('admin')))

    await router.push('/admin/products')

    expect(router.currentRoute.value.name).toBe('admin-products')
  })
})

describe('route guard', () => {
  it('checks the session again after an outage, so a logged-in user reaches /account', async () => {
    setActivePinia(createPinia())
    const user = { id: 1, name: 'Ada', email: 'ada@example.test', role: 'customer' }
    vi.stubGlobal(
      'fetch',
      vi
        .fn<typeof fetch>()
        .mockRejectedValueOnce(new TypeError('Failed to fetch'))
        .mockResolvedValueOnce(
          new Response(JSON.stringify({ data: user }), {
            status: 200,
            headers: { 'Content-Type': 'application/json' },
          }),
        ),
    )
    const auth = useAuthStore()

    await router.push('/') // first check fails: API down
    expect(auth.loadError).not.toBeNull()

    await router.push('/account') // API back: the check runs again and finds the session

    expect(auth.loadError).toBeNull()
    expect(auth.user).toEqual(user)
    expect(router.currentRoute.value.name).toBe('account')
  })
})
