import { request } from '@/api/http'
import type { DataEnvelope, Order, Paginated } from '@/types/api'

/**
 * POST /api/orders: turns the cart into an order. The same `key` always gives the same order, so
 * sending it again after a lost answer is safe (it never creates a second order).
 */
export async function placeOrder(key: string): Promise<Order> {
  return (
    await request<DataEnvelope<Order>>('POST', '/api/orders', undefined, {
      'Idempotency-Key': key,
    })
  ).data
}

/** GET /api/orders?page=: the user's own orders, newest first. */
export function listOrders(page = 1): Promise<Paginated<Order>> {
  return request<Paginated<Order>>('GET', page > 1 ? `/api/orders?page=${page}` : '/api/orders')
}

/** GET /api/orders/{id}: 404 also for another user's order. */
export async function getOrder(id: number): Promise<Order> {
  return (await request<DataEnvelope<Order>>('GET', `/api/orders/${id}`)).data
}

/**
 * POST /api/orders/{id}/pay: the mock payment. The same `key` always gives the same answer for
 * this order, so sending it again after a lost answer is safe (it never pays twice). 409 when the
 * order is no longer pending, 422 when the key already paid another order.
 */
export async function payOrder(id: number, key: string): Promise<Order> {
  return (
    await request<DataEnvelope<Order>>('POST', `/api/orders/${id}/pay`, undefined, {
      'Idempotency-Key': key,
    })
  ).data
}

/** POST /api/orders/{id}/cancel: 200 also when it was already cancelled; 409 when paid. */
export async function cancelOrder(id: number): Promise<Order> {
  return (await request<DataEnvelope<Order>>('POST', `/api/orders/${id}/cancel`)).data
}
