import { request } from '@/api/http'
import type { Cart, DataEnvelope } from '@/types/api'

/** GET /api/cart: the logged-in user's cart with current prices. */
export async function getCart(): Promise<Cart> {
  return (await request<DataEnvelope<Cart>>('GET', '/api/cart')).data
}

/**
 * PUT /api/cart/items/{id}: sets the line to `quantity` (1-99). Sending the same value again
 * changes nothing, so it is safe to repeat. 422 when above the stock or the cart is full.
 */
export async function setCartItem(productId: number, quantity: number): Promise<Cart> {
  return (await request<DataEnvelope<Cart>>('PUT', `/api/cart/items/${productId}`, { quantity }))
    .data
}

/** DELETE /api/cart/items/{id}: removes the line (also one whose product was deleted). */
export async function removeCartItem(productId: number): Promise<Cart> {
  return (await request<DataEnvelope<Cart>>('DELETE', `/api/cart/items/${productId}`)).data
}
