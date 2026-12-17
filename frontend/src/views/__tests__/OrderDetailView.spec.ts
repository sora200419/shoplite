import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter } from 'vue-router'
import OrderDetailView from '../OrderDetailView.vue'
import type { Order } from '@/types/api'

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
  document.cookie = 'XSRF-TOKEN=t; path=/'
})
afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

describe('OrderDetailView', () => {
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
