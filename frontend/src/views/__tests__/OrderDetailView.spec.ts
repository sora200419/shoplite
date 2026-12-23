import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import OrderDetailView from '../OrderDetailView.vue'
import { useAuthStore } from '@/stores/auth'
import type { Order } from '@/types/api'

/** The signed-in user in these tests is id 1; payment keys are stored per user and order. */
const PAY_KEY = 'shoplite.pendingPaymentKey.1.5'

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

function order(extra: Partial<Order> = {}): Order {
  return {
    id: 5,
    status: 'pending',
    total_cents: 2500,
    created_at: '2026-03-02T10:00:00Z',
    expires_at: '2026-03-02T10:15:00Z',
    seconds_left: 65,
    paid_at: null,
    cancelled_at: null,
    cancel_reason: null,
    items: [
      {
        product_id: 1,
        product_name: 'Mug',
        unit_price_cents: 2500,
        quantity: 1,
        line_total_cents: 2500,
      },
    ],
    ...extra,
  }
}

type Handler = () => Response | Promise<Response>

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

const requests = (fetchMock: ReturnType<typeof stubApi>) =>
  fetchMock.mock.calls.map(([input, init]) => `${init?.method ?? 'GET'} ${String(input)}`)

async function mountOrder(id = 5) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/orders/:id', name: 'order', component: OrderDetailView },
      { path: '/orders', name: 'orders', component: OrderDetailView },
    ],
  })
  await router.push(`/orders/${id}`)
  await router.isReady()
  const wrapper = mount(OrderDetailView, { global: { plugins: [router] } })
  await flushPromises()
  return wrapper
}

beforeEach(() => {
  setActivePinia(createPinia())
  useAuthStore().user = { id: 1, name: 'Ann', email: 'ann@example.test', role: 'customer' }
  document.cookie = 'XSRF-TOKEN=t; path=/'
  sessionStorage.clear()
})
afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

describe('OrderDetailView', () => {
  it('puts the order number in the page title', async () => {
    stubApi({ 'GET /api/orders/5': [() => json(200, { data: order({ status: 'paid' }) })] })
    await mountOrder()
    expect(document.title).toBe('Order #5 · ShopLite')
  })

  it("counts down from the server's seconds_left, then says the order is being cancelled", async () => {
    vi.useFakeTimers({
      now: new Date('2026-03-02T10:13:55Z'),
      toFake: ['setInterval', 'clearInterval', 'Date'],
    })
    stubApi({ 'GET /api/orders/5': [() => json(200, { data: order({ seconds_left: 65 }) })] })
    const wrapper = await mountOrder()

    expect(wrapper.get('[data-test="countdown"]').text()).toBe('1:05')
    await vi.advanceTimersByTimeAsync(5_000)
    expect(wrapper.get('[data-test="countdown"]').text()).toBe('1:00')
    await vi.advanceTimersByTimeAsync(60_000)

    expect(wrapper.find('[data-test="countdown"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="expired"]').text()).toContain('expired and is being cancelled')
  })

  it('ignores a wrong device clock: only seconds_left counts', async () => {
    // The device clock is a day ahead of the server; the order still has 10 minutes.
    vi.useFakeTimers({
      now: new Date('2026-03-03T10:05:00Z'),
      toFake: ['setInterval', 'clearInterval', 'Date'],
    })
    stubApi({ 'GET /api/orders/5': [() => json(200, { data: order({ seconds_left: 600 }) })] })
    const wrapper = await mountOrder()

    expect(wrapper.get('[data-test="countdown"]').text()).toBe('10:00')
  })

  it('shows the cancelled order after a successful cancel', async () => {
    stubApi({
      'GET /api/orders/5': [() => json(200, { data: order() })],
      'POST /api/orders/5/cancel': [
        () =>
          json(200, {
            data: order({ status: 'cancelled', seconds_left: 0, cancel_reason: 'customer' }),
          }),
      ],
    })
    const wrapper = await mountOrder()

    await wrapper.get('[data-test="cancel"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="status"]').text()).toBe('Cancelled')
    expect(wrapper.get('[data-test="cancelled-note"]').text()).toBe('You cancelled this order.')
    expect(wrapper.find('[data-test="cancel"]').exists()).toBe(false)
  })

  it.each([
    ['a timeout', () => Promise.reject(new DOMException('timed out', 'TimeoutError'))],
    ['a 502', () => new Response('bad gateway', { status: 502 })],
  ])(
    'after %s on cancel reloads the order instead of sending the cancel again',
    async (_, fail) => {
      const fetchMock = stubApi({
        'GET /api/orders/5': [
          () => json(200, { data: order() }),
          // The cancel did go through on the server.
          () =>
            json(200, {
              data: order({ status: 'cancelled', seconds_left: 0, cancel_reason: 'customer' }),
            }),
        ],
        'POST /api/orders/5/cancel': [fail as Handler],
      })
      const wrapper = await mountOrder()

      await wrapper.get('[data-test="cancel"]').trigger('click')
      await flushPromises()

      expect(requests(fetchMock)).toEqual([
        'GET /api/orders/5',
        'POST /api/orders/5/cancel',
        'GET /api/orders/5',
      ])
      expect(wrapper.get('[data-test="cancel-message"]').text()).toContain(
        'could not confirm the cancellation',
      )
      expect(wrapper.get('[data-test="status"]').text()).toBe('Cancelled')
    },
  )

  it('shows "not found" for an order that is not the user\'s (404)', async () => {
    stubApi({
      'GET /api/orders/9': [
        () => json(404, { error: { code: 'NOT_FOUND', message: 'Not found.' } }),
      ],
    })
    const wrapper = await mountOrder(9)

    expect(wrapper.find('[data-test="not-found"]').exists()).toBe(true)
  })
})

/** The Idempotency-Key header of every POST /api/orders/5/pay, in order. */
const payKeys = (fetchMock: ReturnType<typeof stubApi>) =>
  fetchMock.mock.calls
    .filter(([input, init]) => init?.method === 'POST' && String(input) === '/api/orders/5/pay')
    .map(([, init]) => (init?.headers as Record<string, string> | undefined)?.['Idempotency-Key'])

const paidOrder = () =>
  order({ status: 'paid', seconds_left: 0, paid_at: '2026-03-02T10:03:00Z' })
const timeout = () => Promise.reject(new DOMException('timed out', 'TimeoutError'))
const refusal = (status: number, code: string, message: string) => () =>
  json(status, { error: { code, message } })

describe('OrderDetailView: paying', () => {
  it('pays with a new key, shows the paid time and the queued email, and clears the key', async () => {
    const fetchMock = stubApi({
      'GET /api/orders/5': [() => json(200, { data: order() })],
      'POST /api/orders/5/pay': [() => json(200, { data: paidOrder() })],
    })
    const wrapper = await mountOrder()

    await wrapper.get('[data-test="pay"]').trigger('click')
    await flushPromises()

    expect(payKeys(fetchMock)).toHaveLength(1)
    expect(payKeys(fetchMock)[0]).toMatch(/^[0-9a-f-]{36}$/)
    expect(wrapper.get('[data-test="status"]').text()).toBe('Paid')
    expect(wrapper.get('[data-test="paid-at"]').text()).toBe(
      new Date('2026-03-02T10:03:00Z').toLocaleString(),
    )
    expect(wrapper.get('[data-test="email-queued"]').text()).toContain('confirmation email has been queued')
    expect(wrapper.find('[data-test="pay"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="cancel"]').exists()).toBe(false)
    expect(sessionStorage.getItem(PAY_KEY)).toBeNull()
  })

  it.each([
    ['a timeout', timeout],
    ['a 502', () => new Response('bad gateway', { status: 502 })],
    ['a 500 from Laravel', refusal(500, 'SERVER_ERROR', 'Something went wrong.')],
  ])(
    'after %s keeps the key, says the outcome is unknown, and "Check again" sends the same key',
    async (_, fail) => {
      const fetchMock = stubApi({
        'GET /api/orders/5': [() => json(200, { data: order() })],
        'POST /api/orders/5/pay': [fail as Handler, () => json(200, { data: paidOrder() })],
      })
      const wrapper = await mountOrder()

      await wrapper.get('[data-test="pay"]').trigger('click')
      await flushPromises()

      const firstKey = sessionStorage.getItem(PAY_KEY)
      expect(firstKey).not.toBeNull()
      expect(wrapper.get('[data-test="pay-unknown"]').text()).toContain('may or may not have gone through')
      expect(wrapper.find('[data-test="pay"]').exists()).toBe(false)

      await wrapper.get('[data-test="check-payment"]').trigger('click')
      await flushPromises()

      expect(payKeys(fetchMock)).toEqual([firstKey, firstKey])
      expect(wrapper.get('[data-test="status"]').text()).toBe('Paid')
      expect(wrapper.find('[data-test="pay-unknown"]').exists()).toBe(false)
      expect(sessionStorage.getItem(PAY_KEY)).toBeNull()
    },
  )

  it.each([
    [409, 'ORDER_NOT_PENDING', 'This order was cancelled and can no longer be paid.'],
    [422, 'IDEMPOTENCY_KEY_REUSED', 'This Idempotency-Key already paid another order.'],
    [400, 'IDEMPOTENCY_KEY_REQUIRED', 'Send an Idempotency-Key header.'],
  ])(
    'a clear refusal of the payment (%i %s) clears the key, shows why and reloads the order',
    async (status, code, message) => {
      const fetchMock = stubApi({
        'GET /api/orders/5': [
          () => json(200, { data: order() }),
          () => json(200, { data: order({ status: 'cancelled', seconds_left: 0, cancel_reason: 'expired' }) }),
        ],
        'POST /api/orders/5/pay': [timeout, refusal(status, code, message)],
      })
      const wrapper = await mountOrder()
      await wrapper.get('[data-test="pay"]').trigger('click')
      await flushPromises()

      // Even after an unknown first attempt: the payment code itself refused this key.
      await wrapper.get('[data-test="check-payment"]').trigger('click')
      await flushPromises()

      expect(sessionStorage.getItem(PAY_KEY)).toBeNull()
      expect(wrapper.get('[data-test="pay-message"]').text()).toBe(message)
      expect(wrapper.find('[data-test="pay-unknown"]').exists()).toBe(false)
      expect(requests(fetchMock).filter((r) => r === 'GET /api/orders/5')).toHaveLength(2)
      expect(wrapper.get('[data-test="status"]').text()).toBe('Cancelled')
    },
  )

  it('tells a failed reload after a refused payment next to the payment message', async () => {
    stubApi({
      'GET /api/orders/5': [
        () => json(200, { data: order() }),
        () => new Response('bad gateway', { status: 502 }),
      ],
      'POST /api/orders/5/pay': [
        refusal(409, 'ORDER_NOT_PENDING', 'This order was cancelled and can no longer be paid.'),
      ],
    })
    const wrapper = await mountOrder()

    await wrapper.get('[data-test="pay"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="pay-message"]').text()).toBe(
      'This order was cancelled and can no longer be paid. The order could not be reloaded either; reload the page.',
    )
    expect(wrapper.find('[data-test="cancel-message"]').exists()).toBe(false)
  })

  it.each([
    [429, 'TOO_MANY_ATTEMPTS', 'Too many attempts. Try again in 60 seconds.'],
    [401, 'UNAUTHENTICATED', 'Log in to continue.'],
    [419, 'CSRF_TOKEN_MISMATCH', 'Your session expired. Reload the page.'],
  ])(
    'keeps the unknown outcome and its key when "Check again" gets %i (that refuses the check, not the payment)',
    async (status, code, message) => {
      const fetchMock = stubApi({
        'GET /api/orders/5': [() => json(200, { data: order() })],
        'GET /sanctum/csrf-cookie': [() => new Response(null, { status: 204 })],
        'POST /api/orders/5/pay': [
          timeout,
          refusal(status, code, message),
          // 419 is retried once by http.ts with a new CSRF token; give that retry the same answer.
          ...(status === 419 ? [refusal(status, code, message)] : []),
          () => json(200, { data: paidOrder() }),
        ],
      })
      const wrapper = await mountOrder()
      await wrapper.get('[data-test="pay"]').trigger('click')
      await flushPromises()
      const firstKey = sessionStorage.getItem(PAY_KEY)

      await wrapper.get('[data-test="check-payment"]').trigger('click')
      await flushPromises()

      expect(wrapper.find('[data-test="pay-unknown"]').exists()).toBe(true)
      expect(wrapper.get('[data-test="pay-message"]').text()).toBe(message)
      expect(sessionStorage.getItem(PAY_KEY)).toBe(firstKey)

      await wrapper.get('[data-test="check-payment"]').trigger('click')
      await flushPromises()

      expect(new Set(payKeys(fetchMock))).toEqual(new Set([firstKey]))
      expect(wrapper.get('[data-test="status"]').text()).toBe('Paid')
    },
  )

  it('starts over after a 429 on a first attempt (nothing was open, nothing was paid)', async () => {
    const fetchMock = stubApi({
      'GET /api/orders/5': [() => json(200, { data: order() })],
      'POST /api/orders/5/pay': [
        refusal(429, 'TOO_MANY_ATTEMPTS', 'Too many attempts. Try again in 60 seconds.'),
        () => json(200, { data: paidOrder() }),
      ],
    })
    const wrapper = await mountOrder()

    await wrapper.get('[data-test="pay"]').trigger('click')
    await flushPromises()

    expect(sessionStorage.getItem(PAY_KEY)).toBeNull()
    expect(wrapper.find('[data-test="pay-unknown"]').exists()).toBe(false)
    expect(wrapper.get('[data-test="pay-message"]').text()).toContain('Too many attempts')

    await wrapper.get('[data-test="pay"]').trigger('click')
    await flushPromises()
    const [first, second] = payKeys(fetchMock)
    expect(second).not.toBe(first)
  })

  it('after a reload, offers "Check again" with the stored key for a still pending order', async () => {
    sessionStorage.setItem(PAY_KEY, 'earlier-key')
    const fetchMock = stubApi({
      'GET /api/orders/5': [() => json(200, { data: order() })],
      'POST /api/orders/5/pay': [() => json(200, { data: paidOrder() })],
    })
    const wrapper = await mountOrder()

    expect(wrapper.find('[data-test="pay-unknown"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="pay"]').exists()).toBe(false)
    await wrapper.get('[data-test="check-payment"]').trigger('click')
    await flushPromises()

    expect(payKeys(fetchMock)).toEqual(['earlier-key'])
  })

  it.each([
    ['paid', paidOrder()],
    ['cancelled', order({ status: 'cancelled', seconds_left: 0, cancel_reason: 'customer' })],
  ])('clears a stale key when the order is already %s on load', async (_, found) => {
    sessionStorage.setItem(PAY_KEY, 'earlier-key')
    stubApi({ 'GET /api/orders/5': [() => json(200, { data: found })] })
    const wrapper = await mountOrder()

    expect(sessionStorage.getItem(PAY_KEY)).toBeNull()
    expect(wrapper.find('[data-test="pay-unknown"]').exists()).toBe(false)
  })

  it('disables pay and cancel while a payment is in flight', async () => {
    let answer: (r: Response) => void = () => {}
    stubApi({
      'GET /api/orders/5': [() => json(200, { data: order() })],
      'POST /api/orders/5/pay': [() => new Promise<Response>((resolve) => (answer = resolve))],
    })
    const wrapper = await mountOrder()

    await wrapper.get('[data-test="pay"]').trigger('click')
    await flushPromises()

    expect(wrapper.get('[data-test="pay"]').attributes('disabled')).toBeDefined()
    expect(wrapper.get('[data-test="pay"]').text()).toBe('Paying…')
    expect(wrapper.get('[data-test="cancel"]').attributes('disabled')).toBeDefined()
    answer(json(200, { data: paidOrder() }))
    await flushPromises()
    expect(wrapper.get('[data-test="status"]').text()).toBe('Paid')
  })

  it('offers no payment once the countdown has run out', async () => {
    stubApi({ 'GET /api/orders/5': [() => json(200, { data: order({ seconds_left: 0 }) })] })
    const wrapper = await mountOrder()

    expect(wrapper.find('[data-test="expired"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="pay"]').exists()).toBe(false)
  })

  it('shows when a paid order was paid, without the email note, on a later visit', async () => {
    stubApi({ 'GET /api/orders/5': [() => json(200, { data: paidOrder() })] })
    const wrapper = await mountOrder()

    expect(wrapper.find('[data-test="paid-at"]').exists()).toBe(true)
    expect(wrapper.find('[data-test="email-queued"]').exists()).toBe(false)
  })
})
