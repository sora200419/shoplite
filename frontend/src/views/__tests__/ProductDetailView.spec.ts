import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { h } from 'vue'
import { flushPromises, mount } from '@vue/test-utils'
import { createPinia, setActivePinia } from 'pinia'
import { createMemoryHistory, createRouter } from 'vue-router'
import ProductDetailView from '../ProductDetailView.vue'
import { useAuthStore } from '@/stores/auth'
import { useCartStore } from '@/stores/cart'
import type { Cart, Product } from '@/types/api'

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

const lamp: Product = {
  id: 7,
  name: 'Desk lamp',
  description: null,
  price_cents: 2500,
  stock: 10,
  image_url: null,
}

const cartWith = (quantity: number): Cart => ({
  items:
    quantity === 0
      ? []
      : [
          {
            product_id: 7,
            name: 'Desk lamp',
            image_url: null,
            unit_price_cents: 2500,
            quantity,
            line_total_cents: 2500 * quantity,
            stock: 10,
            available: true,
          },
        ],
  total_cents: 2500 * quantity,
  item_count: quantity,
})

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

/** The quantities sent with PUT /api/cart/items/7, in order. */
const putQuantities = (fetchMock: ReturnType<typeof stubApi>) =>
  fetchMock.mock.calls
    .filter(([input, init]) => init?.method === 'PUT' && String(input) === '/api/cart/items/7')
    .map(([, init]) => (JSON.parse(String(init?.body)) as { quantity: number }).quantity)

async function mountProduct() {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/products/:id', name: 'product', component: ProductDetailView },
      { path: '/login', name: 'login', component: { render: () => h('p', 'login') } },
      { path: '/cart', name: 'cart', component: { render: () => h('p', 'cart') } },
      { path: '/', name: 'home', component: { render: () => h('p', 'home') } },
    ],
  })
  await router.push('/products/7')
  await router.isReady()
  const wrapper = mount(ProductDetailView, { global: { plugins: [router] } })
  await flushPromises()
  return { wrapper, router }
}

function signedIn() {
  useAuthStore().user = { id: 1, name: 'Ann', email: 'ann@example.test', role: 'customer' }
}

beforeEach(() => {
  setActivePinia(createPinia())
  document.cookie = 'XSRF-TOKEN=t; path=/'
})
afterEach(() => vi.unstubAllGlobals())

describe('ProductDetailView: page title', () => {
  it('is the product name', async () => {
    stubApi({ 'GET /api/products/7': [() => json(200, { data: lamp })] })
    await mountProduct()
    expect(document.title).toBe('Desk lamp · ShopLite')
  })

  it('is left alone by an answer that arrives after the page was left', async () => {
    let release!: (res: Response) => void
    stubApi({
      'GET /api/products/7': [() => new Promise<Response>((resolve) => (release = resolve))],
    })
    const { wrapper } = await mountProduct()
    wrapper.unmount()
    document.title = 'Your cart · ShopLite'

    release(json(200, { data: lamp }))
    await flushPromises()

    expect(document.title).toBe('Your cart · ShopLite')
  })
})

describe('ProductDetailView: add to cart', () => {
  it('adds to the quantity the server has now, not to an older copy in the store', async () => {
    signedIn()
    // This tab's store still has 1 from earlier; another tab has since raised the line to 3.
    useCartStore().cart = cartWith(1)
    const fetchMock = stubApi({
      'GET /api/products/7': [() => json(200, { data: lamp })],
      'GET /api/cart': [() => json(200, { data: cartWith(3) })],
      'PUT /api/cart/items/7': [() => json(200, { data: cartWith(4) })],
    })
    const { wrapper } = await mountProduct()

    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(putQuantities(fetchMock)).toEqual([4])
    expect(wrapper.get('[data-test="added"]').text()).toContain('Added to your cart.')
  })

  it('sends nothing and says so when the cart cannot be read first', async () => {
    signedIn()
    useCartStore().cart = cartWith(3)
    const fetchMock = stubApi({
      'GET /api/products/7': [() => json(200, { data: lamp })],
      'GET /api/cart': [() => json(503, { error: { code: 'SERVER_ERROR', message: 'Down.' } })],
    })
    const { wrapper } = await mountProduct()

    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(putQuantities(fetchMock)).toEqual([])
    expect(wrapper.get('[data-test="add-error"]').text()).toContain('nothing was added')
    expect(wrapper.find('[data-test="added"]').exists()).toBe(false)
  })

  it('sends a guest to log in and back to this product', async () => {
    const fetchMock = stubApi({ 'GET /api/products/7': [() => json(200, { data: lamp })] })
    const { wrapper, router } = await mountProduct()

    await wrapper.get('form').trigger('submit')
    await flushPromises()

    expect(router.currentRoute.value.name).toBe('login')
    expect(router.currentRoute.value.query.redirect).toBe('/products/7')
    expect(putQuantities(fetchMock)).toEqual([])
  })
})
