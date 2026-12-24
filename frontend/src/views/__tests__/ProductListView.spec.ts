import { afterEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { createMemoryHistory, createRouter, RouterView } from 'vue-router'
import ProductListView from '../ProductListView.vue'
import type { Paginated, Product } from '@/types/api'

function product(id: number, name: string): Product {
  return { id, name, description: null, price_cents: 1000 + id, stock: 3, image_url: null }
}

function page(
  products: Product[],
  meta = { page: 1, last_page: 1, total: products.length },
): Response {
  const body: Paginated<Product> = { data: products, meta }
  return new Response(JSON.stringify(body), {
    status: 200,
    headers: { 'Content-Type': 'application/json' },
  })
}

/** A response the test releases when it wants, to put answers out of order. */
function deferred() {
  let release!: (res: Response) => void
  const promise = new Promise<Response>((resolve) => (release = resolve))
  return { promise, release }
}

async function mountAt(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', name: 'home', component: ProductListView },
      { path: '/products/:id', name: 'product', component: { render: () => h('p', 'detail') } },
    ],
  })
  await router.push(path)
  await router.isReady()
  const wrapper = mount(ProductListView, { global: { plugins: [router] } })
  return { wrapper, router }
}

const names = (wrapper: VueWrapper) =>
  wrapper.findAll('[data-test="product-name"]').map((n) => n.text())

afterEach(() => {
  vi.unstubAllGlobals()
  vi.useRealTimers()
})

describe('ProductListView', () => {
  it('shows a skeleton while loading, then the products', async () => {
    const answer = deferred()
    vi.stubGlobal('fetch', vi.fn<typeof fetch>().mockReturnValue(answer.promise))

    const { wrapper } = await mountAt('/')
    expect(wrapper.find('[data-test="skeleton"]').exists()).toBe(true)

    answer.release(page([product(1, 'Blue Mug')]))
    await flushPromises()
    expect(wrapper.find('[data-test="skeleton"]').exists()).toBe(false)
    expect(names(wrapper)).toEqual(['Blue Mug'])
  })

  it('says so when nothing matches the search in the URL', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(page([]))
    vi.stubGlobal('fetch', fetchMock)

    const { wrapper } = await mountAt('/?q=lamp')
    await flushPromises()

    expect(fetchMock.mock.calls[0]![0]).toBe('/api/products?q=lamp')
    expect(wrapper.get('[data-test="empty"]').text()).toBe('No products match “lamp”.')
  })

  it('shows the error and loads again on "Try again"', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn<typeof fetch>()
        .mockRejectedValueOnce(new TypeError('Failed to fetch'))
        .mockResolvedValueOnce(page([product(1, 'Blue Mug')])),
    )

    const { wrapper } = await mountAt('/')
    await flushPromises()
    expect(wrapper.find('[data-test="error"]').exists()).toBe(true)

    await wrapper.get('[data-test="retry"]').trigger('click')
    await flushPromises()
    expect(names(wrapper)).toEqual(['Blue Mug'])
  })

  it('searches 300 ms after the last keystroke and puts the search in the URL', async () => {
    vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] })
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValue(page([product(1, 'Blue Mug')]))
    vi.stubGlobal('fetch', fetchMock)
    const { wrapper, router } = await mountAt('/?page=2')
    await flushPromises()

    await wrapper.get('[data-test="search"]').setValue('mu')
    vi.advanceTimersByTime(200)
    await wrapper.get('[data-test="search"]').setValue('mug')
    vi.advanceTimersByTime(299)
    await flushPromises()
    expect(router.currentRoute.value.query).toEqual({ page: '2' })

    vi.advanceTimersByTime(1)
    await flushPromises()
    // A new search starts again at page 1.
    expect(router.currentRoute.value.query).toEqual({ q: 'mug' })
    expect(fetchMock.mock.calls.map((c) => c[0])).toEqual([
      '/api/products?page=2',
      '/api/products?q=mug',
    ])
  })

  it('keeps the newest answer when an older one arrives later', async () => {
    const slow = deferred()
    vi.stubGlobal(
      'fetch',
      vi
        .fn<typeof fetch>()
        .mockReturnValueOnce(slow.promise) // first load (no search), slow
        .mockResolvedValueOnce(page([product(2, 'Blue Mug')])), // the search, fast
    )
    const { wrapper, router } = await mountAt('/')

    await router.replace({ query: { q: 'mug' } })
    await flushPromises()
    slow.release(page([product(1, 'Everything (stale)')]))
    await flushPromises()

    expect(names(wrapper)).toEqual(['Blue Mug'])
  })

  it('goes to the last page when the page in the URL is past it, keeping search and sort', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockImplementation(async (input) => {
      const asked = Number(new URL(String(input), 'http://localhost').searchParams.get('page'))
      return page(asked === 2 ? [product(1, 'Last Mug')] : [], {
        page: asked,
        last_page: 2,
        total: 13,
      })
    })
    vi.stubGlobal('fetch', fetchMock)
    const { wrapper, router } = await mountAt('/?q=mug&sort=price_asc&page=99999999')
    await flushPromises()

    expect(router.currentRoute.value.query).toEqual({ q: 'mug', sort: 'price_asc', page: '2' })
    expect(names(wrapper)).toEqual(['Last Mug'])
    // The API refuses page numbers above 10000, so that is the most it is asked for.
    expect(fetchMock.mock.calls.map((c) => c[0])).toEqual([
      '/api/products?q=mug&sort=price_asc&page=10000',
      '/api/products?q=mug&sort=price_asc&page=2',
    ])
  })

  it('leaves the URL alone when a past-the-end answer arrives after the user has moved on', async () => {
    const late = deferred()
    vi.stubGlobal('fetch', () => late.promise)
    const router = createRouter({
      history: createMemoryHistory(),
      routes: [
        { path: '/', component: ProductListView },
        { path: '/login', component: { render: () => h('p', 'login') } },
      ],
    })
    await router.push('/?page=9')
    mount(RouterView, { global: { plugins: [router] } })
    await flushPromises()

    await router.push('/login?redirect=/cart')
    late.release(page([], { page: 9, last_page: 2, total: 13 }))
    await flushPromises()

    expect(router.currentRoute.value.fullPath).toBe('/login?redirect=/cart')
  })

  it('pages with Next and keeps the sort', async () => {
    const fetchMock = vi
      .fn<typeof fetch>()
      .mockImplementation(async () => page([product(1, 'A')], { page: 1, last_page: 2, total: 13 }))
    vi.stubGlobal('fetch', fetchMock)
    const { wrapper, router } = await mountAt('/?sort=price_asc')
    await flushPromises()

    await wrapper.get('[data-test="next"]').trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.query).toEqual({ sort: 'price_asc', page: '2' })
    expect(fetchMock.mock.calls.at(-1)![0]).toBe('/api/products?sort=price_asc&page=2')
  })
})
