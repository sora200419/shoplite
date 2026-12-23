import type { LocationQuery } from 'vue-router'

/** The API answers 422 for anything higher (ProductIndexRequest, OrderController::index). */
const MAX_PAGE = 10_000

/** `?page=` as a page number the API accepts; 1 when it is missing or not a page number. */
export function pageNumber(value: LocationQuery[string] | undefined): number {
  const page = Number((Array.isArray(value) ? value[0] : value) ?? 1)
  return Number.isInteger(page) && page > 0 ? Math.min(page, MAX_PAGE) : 1
}
