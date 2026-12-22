import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import CartView from '../CartView.vue'
import { useAuthStore } from '@/stores/auth'
import type { Cart, CartLine, Order } from '@/types/api'

/** The signed-in user in these tests is id 1; keys are stored per user. */
const KEY_STORAGE = 'shoplite.pendingOrderKey.1'

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function line(productId: number, quantity: number, extra: Partial<CartLine> = {}): CartLine {
  return {
    product_id: productId,
    name: `Product ${productId}`,
    image_url: null,
    unit_price_cents: 1000,
    quantity,
    line_total_cents: 1000 * quantity,
    stock: 10,
    available: true,
    ...extra,
  }
}

function cartOf(...lines: CartLine[]): Cart {
  const units = lines.reduce((sum, l) => sum + l.quantity, 0)
  return { items: lines, total_cents: units * 1000, item_count: units }
}

const placed: Order = {
  id: 42,
  status: 'pending',
  total_cents: 2000,
  created_at: '2026-03-02T10:00:00Z',
  expires_at: '2026-03-02T10:15:00Z',
  seconds_left: 900,
  paid_at: null,
  cancelled_at: null,
  cancel_reason: null,
  items: [],
}

type Handler = () => Response | Promise<Response>

/** Answers fetch by "METHOD url" from a queue per key; fails on anything unexpected. */
function stubApi(handlers: Record<string, Handler[]>) {
  const fetchMock = vi.fn<typeof fetch>(async (input, init) => {
    const key = `${init?.method ?? 'GET'} ${String(input)}`
    const handler = handlers[key]?.shift()
    if (!handler) throw new Error(`unexpected request ${key}`)
    return handler()
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

/** The Idempotency-Key header of every POST /api/orders, in order. */
const sentKeys = (fetchMock: ReturnType<typeof stubApi>) =>
  fetchMock.mock.calls
    .filter(([input, init]) => init?.method === 'POST' && String(input) === '/api/orders')
    .map(([, init]) => (init?.headers as Record<string, string> | undefined)?.['Idempotency-Key'])

async function mountCart() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/cart', name: 'cart', component: CartView },
      { path: '/', name: 'home', component: { render: () => h('p', 'home') } },
      { path: '/products/:id', name: 'product', component: { render: () => h('p', 'product') } },
      { path: '/orders/:id', name: 'order', component: { render: () => h('p', 'order') } },
    ],
  })
  await router.push('/cart')
  await router.isReady()
  const wrapper = mount(CartView, { global: { plugins: [router] } })
  await flushPromises()
  return { wrapper, router }
}

beforeEach(() => {
  setActivePinia(createPinia())
  useAuthStore().user = { id: 1, name: 'Ann', email: 'ann@example.test', role: 'customer' }
  document.cookie = 'XSRF-TOKEN=t; path=/'
  sessionStorage.clear()
})
afterEach(() => vi.unstubAllGlobals())

describe('CartView', () => {
  it('places the order with a new key, clears the key and opens the order', async () => {
    const fetchMock = stubApi({
      'GET /api/cart': [
        () => json(200, { data: cartOf(line(1, 2)) }),
        () => json(200, { data: cartOf() }),
      ],
      'POST /api/orders': [() => json(201, { data: placed })],
    })
    const { wrapper, router } = await mountCart()

    await wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()

    expect(sentKeys(fetchMock)).toHaveLength(1)
    expect(sentKeys(fetchMock)[0]).toMatch(/^[0-9a-f-]{36}$/)
    expect(sessionStorage.getItem(KEY_STORAGE)).toBeNull()
    expect(router.currentRoute.value.fullPath).toBe('/orders/42')
  })

  it.each([
    ['a timeout', () => Promise.reject(new DOMException('timed out', 'TimeoutError'))],
    ['a lost connection', () => Promise.reject(new TypeError('Failed to fetch'))],
    ['a 502', () => new Response('<html>Bad gateway</html>', { status: 502 })],
  ])('after %s says the outcome is unknown and checks again with the SAME key', async (_, fail) => {
    const fetchMock = stubApi({
      'GET /api/cart': [
        () => json(200, { data: cartOf(line(1, 2)) }),
        () => json(200, { data: cartOf() }),
      ],
      'POST /api/orders': [fail as Handler, () => json(200, { data: placed })],
    })
    const { wrapper, router } = await mountCart()

    await wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="order-unknown"]').text()).toContain(
      'could not confirm your order',
    )
    // No "Place order" (which could look like starting over), no automatic resend.
    expect(wrapper.find('[data-test="place-order"]').exists()).toBe(false)
    expect(sentKeys(fetchMock)).toHaveLength(1)
    const firstKey = sentKeys(fetchMock)[0]
    expect(sessionStorage.getItem(KEY_STORAGE)).toBe(firstKey)

    await wrapper.get('[data-test="check-again"]').trigger('click')
    await flushPromises()

    expect(sentKeys(fetchMock)).toEqual([firstKey, firstKey])
    expect(sessionStorage.getItem(KEY_STORAGE)).toBeNull()
    expect(router.currentRoute.value.fullPath).toBe('/orders/42')
  })

  it('keeps an unknown outcome across a reload of the page (the key is in sessionStorage)', async () => {
    sessionStorage.setItem(KEY_STORAGE, 'earlier-attempt-key')
    const fetchMock = stubApi({
      'GET /api/cart': [() => json(200, { data: cartOf() }), () => json(200, { data: cartOf() })],
      'POST /api/orders': [() => json(200, { data: placed })],
    })
    const { wrapper } = await mountCart()

    expect(wrapper.find('[data-test="order-unknown"]').exists()).toBe(true)
    await wrapper.get('[data-test="check-again"]').trigger('click')
    await flushPromises()

    expect(sentKeys(fetchMock)).toEqual(['earlier-attempt-key'])
  })

  it("never shows or sends another user's open attempt (same tab after a logout)", async () => {
    const fetchMock = stubApi({
      'GET /api/cart': [
        () => json(200, { data: cartOf(line(1, 1)) }),
        () => json(200, { data: cartOf(line(1, 1)) }),
        () => json(200, { data: cartOf() }),
      ],
      'POST /api/orders': [
        () => Promise.reject(new DOMException('timed out', 'TimeoutError')),
        () => json(201, { data: placed }),
      ],
    })
    // User 2 places an order and gets no answer: their attempt stays open.
    useAuthStore().user = { id: 2, name: 'Bo', email: 'bo@example.test', role: 'customer' }
    const first = await mountCart()
    await first.wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()
    expect(first.wrapper.find('[data-test="order-unknown"]').exists()).toBe(true)
    first.wrapper.unmount()

    // User 1 logs in in the same tab.
    useAuthStore().user = { id: 1, name: 'Ann', email: 'ann@example.test', role: 'customer' }
    const { wrapper } = await mountCart()
    expect(wrapper.find('[data-test="order-unknown"]').exists()).toBe(false)
    await wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()

    const [usersTwoKey, usersOneKey] = sentKeys(fetchMock)
    expect(usersOneKey).toBeDefined()
    expect(usersOneKey).not.toBe(usersTwoKey)
  })

  it('marks the line that is short of stock after a 409, reloads the cart and starts a new key next time', async () => {
    const fetchMock = stubApi({
      'GET /api/cart': [
        () => json(200, { data: cartOf(line(1, 1), line(2, 3)) }),
        () => json(200, { data: cartOf(line(1, 1), line(2, 3, { stock: 1 })) }),
      ],
      'POST /api/orders': [
        () =>
          json(409, {
            error: {
              code: 'INSUFFICIENT_STOCK',
              message: 'Not enough stock for Product 2: 1 left. Change the quantity and try again.',
              fields: { 'items.2': ['Only 1 left.'] },
            },
          }),
        () => json(201, { data: placed }),
      ],
    })
    const { wrapper } = await mountCart()

    await wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="line-2"]').get('[data-test="line-error"]').text()).toBe(
      'Only 1 left.',
    )
    expect(wrapper.get('[data-test="line-1"]').find('[data-test="line-error"]').exists()).toBe(
      false,
    )
    expect(wrapper.get('[data-test="order-error"]').text()).toContain('Not enough stock')
    expect(fetchMock.mock.calls.filter(([input]) => String(input) === '/api/cart')).toHaveLength(2)
    expect(sessionStorage.getItem(KEY_STORAGE)).toBeNull()

    await wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()
    const [first, second] = sentKeys(fetchMock)
    expect(second).not.toBe(first)
  })

  it.each([
    [429, 'TOO_MANY_ATTEMPTS', 'Too many attempts. Try again in 60 seconds.'],
    [401, 'UNAUTHENTICATED', 'Log in to continue.'],
    [419, 'CSRF_TOKEN_MISMATCH', 'Your session expired. Reload the page.'],
  ])(
    'keeps the unknown outcome and its key when "Check again" gets %i (that refuses the check, not the order)',
    async (status, code, message) => {
      const fetchMock = stubApi({
        'GET /api/cart': [
          () => json(200, { data: cartOf(line(1, 2)) }),
          () => json(200, { data: cartOf() }),
        ],
        'GET /sanctum/csrf-cookie': [() => new Response(null, { status: 204 })],
        'POST /api/orders': [
          () => Promise.reject(new DOMException('timed out', 'TimeoutError')),
          () => json(status, { error: { code, message } }),
          // 419 is retried once by http.ts with a new CSRF token; give that retry the same answer.
          ...(status === 419 ? [() => json(status, { error: { code, message } })] : []),
          () => json(200, { data: placed }),
        ],
      })
      const { wrapper, router } = await mountCart()

      await wrapper.get('[data-test="place-order"]').trigger('click')
      await flushPromises()
      const firstKey = sessionStorage.getItem(KEY_STORAGE)
      await wrapper.get('[data-test="check-again"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-test="order-unknown"]').exists()).toBe(true)
      expect(wrapper.find('[data-test="place-order"]').exists()).toBe(false)
      expect(wrapper.get('[data-test="order-error"]').text()).toBe(message)
      expect(sessionStorage.getItem(KEY_STORAGE)).toBe(firstKey)

      await wrapper.get('[data-test="check-again"]').trigger('click')
      await flushPromises()

      const keys = sentKeys(fetchMock)
      expect(new Set(keys)).toEqual(new Set([firstKey]))
      expect(router.currentRoute.value.fullPath).toBe('/orders/42')
    },
  )

  it('keeps the unknown outcome when "Check again" gets a plain 400 from a proxy (not an answer of the order code)', async () => {
    const fetchMock = stubApi({
      'GET /api/cart': [
        () => json(200, { data: cartOf(line(1, 2)) }),
        () => json(200, { data: cartOf() }),
      ],
      'POST /api/orders': [
        () => Promise.reject(new DOMException('timed out', 'TimeoutError')),
        () => new Response('<html>400 Request Header Or Cookie Too Large</html>', { status: 400 }),
        () => json(200, { data: placed }),
      ],
    })
    const { wrapper, router } = await mountCart()

    await wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()
    const firstKey = sessionStorage.getItem(KEY_STORAGE)
    await wrapper.get('[data-test="check-again"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="order-unknown"]').exists()).toBe(true)
    expect(sessionStorage.getItem(KEY_STORAGE)).toBe(firstKey)

    await wrapper.get('[data-test="check-again"]').trigger('click')
    await flushPromises()

    expect(new Set(sentKeys(fetchMock))).toEqual(new Set([firstKey]))
    expect(router.currentRoute.value.fullPath).toBe('/orders/42')
  })

  it('starts over after a 429 on a first attempt (nothing was open, nothing was placed)', async () => {
    const fetchMock = stubApi({
      'GET /api/cart': [() => json(200, { data: cartOf(line(1, 2)) })],
      'POST /api/orders': [
        () =>
          json(429, {
            error: {
              code: 'TOO_MANY_ATTEMPTS',
              message: 'Too many attempts. Try again in 60 seconds.',
            },
          }),
        () => json(201, { data: placed }),
      ],
    })
    const { wrapper } = await mountCart()

    await wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="order-unknown"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="order-error"]').text()).toContain('Too many attempts')
    expect(sessionStorage.getItem(KEY_STORAGE)).toBeNull()
    expect(sentKeys(fetchMock)).toHaveLength(1)
  })

  it('shows a refusal even when the reloaded cart is empty (another tab already ordered it)', async () => {
    stubApi({
      'GET /api/cart': [
        () => json(200, { data: cartOf(line(1, 1)) }),
        () => json(200, { data: cartOf() }),
      ],
      'POST /api/orders': [
        () =>
          json(422, {
            error: { code: 'CART_EMPTY', message: 'Your cart is empty. Add a product first.' },
          }),
      ],
    })
    const { wrapper, router } = await mountCart()

    await wrapper.get('[data-test="place-order"]').trigger('click')
    await flushPromises()

    expect(wrapper.find('[data-test="empty"]').exists()).toBe(true)
    expect(wrapper.get('[data-test="order-error"]').text()).toBe(
      'Your cart is empty. Add a product first.',
    )
    expect(router.currentRoute.value.fullPath).toBe('/cart')
    expect(sessionStorage.getItem(KEY_STORAGE)).toBeNull()
  })

  it('marks a deleted product and does not let the order be placed', async () => {
    stubApi({
      'GET /api/cart': [
        () => json(200, { data: cartOf(line(1, 1), line(2, 1, { available: false })) }),
      ],
    })
    const { wrapper } = await mountCart()

    expect(wrapper.get('[data-test="line-2"]').get('[data-test="unavailable"]').text()).toContain(
      'No longer sold',
    )
    expect(wrapper.get('[data-test="place-order"]').attributes('disabled')).toBeDefined()
  })
})
