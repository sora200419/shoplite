import { computed, ref } from 'vue'
import { defineStore } from 'pinia'
import { ApiError } from '@/api/http'
import { getCart, removeCartItem, setCartItem } from '@/api/cart'
import type { Cart } from '@/types/api'

/** The logged-in user's cart. The server is the truth; every change answers with the whole cart. */
export const useCartStore = defineStore('cart', () => {
  const cart = ref<Cart | null>(null)
  /** Set when the last load failed; cleared by any later answer from the server. */
  const loadError = ref<string | null>(null)

  /** Units in the cart, for the "Cart (n)" link. */
  const count = computed(() => cart.value?.item_count ?? 0)

  function quantityOf(productId: number): number {
    return cart.value?.items.find((line) => line.product_id === productId)?.quantity ?? 0
  }

  /** Reloads the cart. Never throws: a failure is kept in `loadError`. */
  async function load(): Promise<void> {
    try {
      cart.value = await getCart()
      loadError.value = null
    } catch (err) {
      loadError.value = err instanceof ApiError ? err.message : 'Could not load your cart.'
    }
  }

  /** Sets one line to `quantity`. Throws ApiError (e.g. 422 above the stock). */
  async function set(productId: number, quantity: number): Promise<void> {
    cart.value = await setCartItem(productId, quantity)
    loadError.value = null
  }

  /** Removes one line. Throws ApiError. */
  async function remove(productId: number): Promise<void> {
    cart.value = await removeCartItem(productId)
    loadError.value = null
  }

  /** Forgets the cart (after logging out). */
  function clear(): void {
    cart.value = null
    loadError.value = null
  }

  return { cart, loadError, count, quantityOf, load, set, remove, clear }
})
