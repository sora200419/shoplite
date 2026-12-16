import { request } from '@/api/http'
import type { DataEnvelope, Paginated, Product, ProductSort, UploadForm } from '@/types/api'

export interface ProductQuery {
  q?: string
  sort?: ProductSort
  page?: number
}

export interface ProductInput {
  name: string
  description: string | null
  price_cents: number
  image_key?: string | null
}

/** GET /api/products (public). */
export function listProducts(query: ProductQuery = {}): Promise<Paginated<Product>> {
  const params = new URLSearchParams()
  if (query.q) params.set('q', query.q)
  if (query.sort && query.sort !== 'newest') params.set('sort', query.sort)
  if (query.page && query.page > 1) params.set('page', String(query.page))
  const qs = params.toString()
  return request<Paginated<Product>>('GET', qs ? `/api/products?${qs}` : '/api/products')
}

/** GET /api/products/{id} (public). */
export async function getProduct(id: number): Promise<Product> {
  return (await request<DataEnvelope<Product>>('GET', `/api/products/${id}`)).data
}

/** POST /api/admin/products. `stock` is the starting stock. */
export async function createProduct(input: ProductInput & { stock: number }): Promise<Product> {
  return (await request<DataEnvelope<Product>>('POST', '/api/admin/products', input)).data
}

/** PATCH /api/admin/products/{id}. Stock cannot be set here: use adjustStock. */
export async function updateProduct(id: number, input: Partial<ProductInput>): Promise<Product> {
  return (await request<DataEnvelope<Product>>('PATCH', `/api/admin/products/${id}`, input)).data
}

/** POST /api/admin/products/{id}/stock: adds `delta` (negative removes). 409 if it would go below 0. */
export async function adjustStock(id: number, delta: number): Promise<Product> {
  return (
    await request<DataEnvelope<Product>>('POST', `/api/admin/products/${id}/stock`, { delta })
  ).data
}

/** DELETE /api/admin/products/{id} (soft delete). */
export function deleteProduct(id: number): Promise<void> {
  return request<void>('DELETE', `/api/admin/products/${id}`)
}

/** POST /api/admin/uploads: a signed form for one image upload. */
export function createUploadForm(file: File): Promise<UploadForm> {
  return request<UploadForm>('POST', '/api/admin/uploads', {
    content_type: file.type,
    size: file.size,
  })
}
