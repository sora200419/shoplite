/**
 * The Idempotency-Key of the order the user is placing. One key per attempt to order: it is kept
 * (in sessionStorage, so a reload keeps it too) until the server has clearly answered, either
 * with the order or with a refusal of the order. While the outcome is unknown (timeout, lost
 * connection, 5xx) the same key is sent again, which can only ever return that one order, never a
 * second one.
 *
 * Keys are stored per user id: after a logout, another user in the same tab never sees an
 * earlier user's open attempt or sends their key.
 */
const STORAGE_PREFIX = 'shoplite.pendingOrderKey.'

const storageKey = (userId: number) => `${STORAGE_PREFIX}${userId}`

/** The key of this user's attempt in progress, or a new one if there is none. */
export function pendingOrderKey(userId: number): string {
  const existing = sessionStorage.getItem(storageKey(userId))
  if (existing) return existing
  const key = crypto.randomUUID()
  sessionStorage.setItem(storageKey(userId), key)
  return key
}

/** True while an earlier attempt of this user has an unknown outcome. */
export function hasPendingOrder(userId: number): boolean {
  return sessionStorage.getItem(storageKey(userId)) !== null
}

/** The server answered clearly (order or refusal): the next attempt gets a new key. */
export function clearPendingOrder(userId: number): void {
  sessionStorage.removeItem(storageKey(userId))
}
