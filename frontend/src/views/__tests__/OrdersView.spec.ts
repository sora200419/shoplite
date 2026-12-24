import { afterEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import OrdersView from '../OrdersView.vue'
import type { Order } from '@/types/api'

const order = (id: number): Order => ({
  id,
  status: 'paid',
  total_cents: 2500,
  created_at: '2026-03-02T10:00:00Z',
  expires_at: '2026-03-02T10:15:00Z',
  seconds_left: 0,
  paid_at: '2026-03-02T10:05:00Z',
  cancelled_at: null,
  cancel_reason: null,
  items: [],
})

/** Answers GET /api/orders like the API: a page past the end is empty, with the real last_page. */
function stubOrders(pages: Order[][]) {
  const total = pages.flat().length
  const fetchMock = vi.fn<typeof fetch>(async (input) => {
    const page = Number(new URL(String(input), 'http://localhost').searchParams.get('page') ?? 1)
    return new Response(
      JSON.stringify({
        data: pages[page - 1] ?? [],
        meta: { page, last_page: Math.max(1, pages.length), total },
      }),
      { status: 200, headers: { 'Content-Type': 'application/json' } },
    )
  })
  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

async function mountAt(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/orders', name: 'orders', component: OrdersView },
      { path: '/orders/:id', name: 'order', component: { render: () => h('p', 'order') } },
      { path: '/', name: 'home', component: { render: () => h('p', 'home') } },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount(OrdersView, { global: { plugins: [router] } })
  await flushPromises()
  return { wrapper, router }
}

afterEach(() => vi.unstubAllGlobals())

describe('OrdersView', () => {
  it('goes to the last page when the page in the URL is past it', async () => {
    const fetchMock = stubOrders([[order(3), order(2)], [order(1)]])
    const { wrapper, router } = await mountAt('/orders?page=9')

    expect(router.currentRoute.value.query).toEqual({ page: '2' })
    expect(wrapper.findAll('[data-test="order-row"]')).toHaveLength(1)
    expect(wrapper.find('[data-test="empty"]').exists()).toBe(false)
    expect(fetchMock.mock.calls.map((c) => c[0])).toEqual([
      '/api/orders?page=9',
      '/api/orders?page=2',
    ])
  })

  it('leaves the URL alone when the answer arrives after the user has moved on', async () => {
    let release!: (res: Response) => void
    vi.stubGlobal('fetch', () => new Promise<Response>((resolve) => (release = resolve)))
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/orders', component: OrdersView },
        { path: '/', component: { render: () => h('p', 'home') } },
      ],
    })
    await router.push('/orders?page=9')
    mount(RouterView, { global: { plugins: [router] } })
    await flushPromises()

    await router.push('/?q=mug&sort=price_asc')
    release(
      new Response(JSON.stringify({ data: [], meta: { page: 9, last_page: 2, total: 3 } }), {
        headers: { 'Content-Type': 'application/json' },
      }),
    )
    await flushPromises()

    expect(router.currentRoute.value.fullPath).toBe('/?q=mug&sort=price_asc')
  })

  it('never asks for a page number the API refuses', async () => {
    const fetchMock = stubOrders([[order(1)]])
    const { wrapper, router } = await mountAt('/orders?page=99999999')

    expect(fetchMock.mock.calls[0]![0]).toBe('/api/orders?page=10000')
    expect(router.currentRoute.value.query).toEqual({})
    expect(wrapper.findAll('[data-test="order-row"]')).toHaveLength(1)
  })

  it('says there are no orders only when there are none', async () => {
    stubOrders([])
    const { wrapper } = await mountAt('/orders')

    expect(wrapper.get('[data-test="empty"]').text()).toContain('No orders yet.')
  })
})
