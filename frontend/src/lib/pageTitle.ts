import { watchEffect } from 'vue'

const APP_NAME = 'ShopLite'

/** "Orders" → "Orders · ShopLite" in the browser tab. The router calls it with `meta.title`. */
export function setPageTitle(title?: string) {
  document.title = title ? `${title} · ${APP_NAME}` : APP_NAME
}

/**
 * For pages named after what they show: once `title` returns something, it replaces the route's
 * title. It stops with the component, so an answer that arrives after the user has left the page
 * does not rename the next one.
 */
export function usePageTitle(title: () => string | undefined) {
  watchEffect(() => {
    const value = title()
    if (value) setPageTitle(value)
  })
}
