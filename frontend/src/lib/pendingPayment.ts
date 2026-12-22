/**
 * The Idempotency-Key of a payment the user started for one order. Like the order key
 * (pendingOrder.ts), it is kept in sessionStorage until the server has clearly answered: the paid
 * order, or a refusal of the payment. While the outcome is unknown (timeout, lost connection,
 * 5xx), "Check again" sends the same key, which can only ever answer with that one payment, never
 * pay twice.
 *
 * Keys are stored per user and order: another user in the same tab never sends an earlier user's
 * key, and a key for one order is never sent for another (the server would refuse it with 422).
 */
const STORAGE_PREFIX = 'shoplite.pendingPaymentKey.'

const storageKey = (userId: number, orderId: number) => `${STORAGE_PREFIX}${userId}.${orderId}`

/** The key of this user's payment of this order in progress, or a new one if there is none. */
export function pendingPaymentKey(userId: number, orderId: number): string {
  const existing = sessionStorage.getItem(storageKey(userId, orderId))
  if (existing) return existing
  const key = crypto.randomUUID()
  sessionStorage.setItem(storageKey(userId, orderId), key)
  return key
}

/** True while an earlier payment of this order by this user has an unknown outcome. */
export function hasPendingPayment(userId: number, orderId: number): boolean {
  return sessionStorage.getItem(storageKey(userId, orderId)) !== null
}

/** The server answered clearly (paid, or refused): a later payment gets a new key. */
export function clearPendingPayment(userId: number, orderId: number): void {
  sessionStorage.removeItem(storageKey(userId, orderId))
}
