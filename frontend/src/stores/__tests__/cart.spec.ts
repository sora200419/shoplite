import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { createPinia, setActivePinia } from 'pinia'
import { useCartStore } from '../cart'
import type { Cart } from '@/types/api'

function json(status: number, body: unknown) {
  return new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
  })
}

const cartWith = (quantity: number): Cart => ({
  items: [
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

beforeEach(() => {
  setActivePinia(createPinia())
  document.cookie = 'XSRF-TOKEN=t; path=/'
})
afterEach(() => vi.unstubAllGlobals())

describe('cart store', () => {
  it('loads the cart and counts its units', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(json(200, { data: cartWith(3) })))
    const cart = useCartStore()

    await cart.load()

    expect(cart.count).toBe(3)
    expect(cart.quantityOf(7)).toBe(3)
    expect(cart.quantityOf(8)).toBe(0)
  })

  it('sets a line with PUT and the whole quantity, then shows the answer', async () => {
    const fetchMock = vi.fn<typeof fetch>().mockResolvedValueOnce(json(200, { data: cartWith(5) }))
    vi.stubGlobal('fetch', fetchMock)
    const cart = useCartStore()

    await cart.set(7, 5)

    expect(fetchMock.mock.calls[0]?.[0]).toBe('/api/cart/items/7')
    expect(fetchMock.mock.calls[0]?.[1]?.method).toBe('PUT')
    expect(JSON.parse(String(fetchMock.mock.calls[0]?.[1]?.body))).toEqual({ quantity: 5 })
    expect(cart.count).toBe(5)
  })

  it('keeps a failed load as an error, and clears it once a later load succeeds', async () => {
    vi.stubGlobal(
      'fetch',
      vi
        .fn()
        .mockResolvedValueOnce(json(503, { error: { code: 'SERVER_ERROR', message: 'Down.' } }))
        .mockResolvedValueOnce(json(200, { data: cartWith(1) })),
    )
    const cart = useCartStore()

    await cart.load()
    expect(cart.loadError).toBe('Down.')
    expect(cart.count).toBe(0)

    await cart.load()
    expect(cart.loadError).toBeNull()
    expect(cart.count).toBe(1)
  })

  it('forgets the cart on clear (logout)', async () => {
    vi.stubGlobal('fetch', vi.fn().mockResolvedValueOnce(json(200, { data: cartWith(2) })))
    const cart = useCartStore()
    await cart.load()

    cart.clear()

    expect(cart.cart).toBeNull()
    expect(cart.count).toBe(0)
  })
})
