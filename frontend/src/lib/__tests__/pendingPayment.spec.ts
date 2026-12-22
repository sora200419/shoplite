import { beforeEach, describe, expect, it } from 'vitest'
import { clearPendingPayment, hasPendingPayment, pendingPaymentKey } from '../pendingPayment'

beforeEach(() => sessionStorage.clear())

describe('pendingPayment', () => {
  it('keeps one key per user and order until it is cleared', () => {
    const first = pendingPaymentKey(1, 5)

    expect(pendingPaymentKey(1, 5)).toBe(first)
    expect(hasPendingPayment(1, 5)).toBe(true)
    clearPendingPayment(1, 5)
    expect(hasPendingPayment(1, 5)).toBe(false)
    expect(pendingPaymentKey(1, 5)).not.toBe(first)
  })

  it('never shares a key between orders or between users', () => {
    const key = pendingPaymentKey(1, 5)

    expect(pendingPaymentKey(1, 6)).not.toBe(key)
    expect(hasPendingPayment(2, 5)).toBe(false)
    expect(pendingPaymentKey(2, 5)).not.toBe(key)
  })
})
