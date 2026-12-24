import { beforeEach, afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { RouterView } from 'vue-router'
import router from '../index'
import { useAuthStore } from '@/stores/auth'

beforeEach(() => {
  setActivePinia(createPinia())
  // Session already checked, nobody logged in: the guard sends no request.
  useAuthStore().loaded = true
  vi.stubGlobal(
    'fetch',
    vi.fn<typeof fetch>(
      async () =>
        new Response(JSON.stringify({ data: [], meta: { page: 1, last_page: 1, total: 0 } }), {
          status: 200,
          headers: { 'Content-Type': 'application/json' },
        }),
    ),
  )
})
afterEach(() => vi.unstubAllGlobals())

describe('unknown addresses', () => {
  it.each(['/no-such-page', '/products/abc', '/orders/5/extra'])(
    'show a page with a link to the products for %s',
    async (path) => {
      await router.push(path)
      const wrapper = mount(RouterView, { global: { plugins: [router] } })
      await flushPromises()

      expect(wrapper.get('h1').text()).toBe('Page not found')
      expect(wrapper.get('a').attributes('href')).toBe('/')
      // The address stays, so a typo can be corrected.
      expect(router.currentRoute.value.path).toBe(path)
      expect(document.title).toBe('Page not found · ShopLite')
    },
  )
})

describe('page titles', () => {
  it('name the page', async () => {
    await router.push('/login')
    expect(document.title).toBe('Log in · ShopLite')
    await router.push('/register')
    expect(document.title).toBe('Register · ShopLite')
    await router.push('/')
    expect(document.title).toBe('Products · ShopLite')
  })

  it('are set for every route', () => {
    const untitled = router.getRoutes().filter((route) => !route.meta.title)
    expect(untitled.map((route) => route.path)).toEqual([])
  })
})
