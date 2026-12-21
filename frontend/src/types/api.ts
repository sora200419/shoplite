/** Mirrors backend/app/Http/Resources/UserResource.php. */
export type Role = 'customer' | 'admin'

export interface User {
  id: number
  name: string
  email: string
  role: Role
}

/** Mirrors backend/app/Http/Resources/ProductResource.php. Money is in cents. */
export interface Product {
  id: number
  name: string
  description: string | null
  price_cents: number
  stock: number
  image_url: string | null
}

/** One cart line with the current price. Mirrors App\Support\Cart::show(). */
export interface CartLine {
  product_id: number
  name: string
  image_url: string | null
  unit_price_cents: number
  quantity: number
  line_total_cents: number
  stock: number
  /** False once the product was deleted: it cannot be ordered, only removed. */
  available: boolean
}

export interface Cart {
  items: CartLine[]
  /** Sum of the available lines. */
  total_cents: number
  /** Number of units in the cart. */
  item_count: number
}

/** Mirrors App\Enums\OrderStatus. */
export type OrderStatus = 'pending' | 'paid' | 'cancelled'

/** Mirrors App\Enums\CancelReason. */
export type CancelReason = 'customer' | 'expired'

/** Name and price as copied when the order was placed. */
export interface OrderItem {
  product_id: number
  product_name: string
  unit_price_cents: number
  quantity: number
  line_total_cents: number
}

/** Mirrors backend/app/Http/Resources/OrderResource.php. Times are ISO 8601 UTC. */
export interface Order {
  id: number
  status: OrderStatus
  total_cents: number
  created_at: string
  expires_at: string
  /** Seconds until an unpaid order is cancelled, counted by the server (0 unless pending). */
  seconds_left: number
  paid_at: string | null
  cancelled_at: string | null
  cancel_reason: CancelReason | null
  items: OrderItem[]
}

/** Mirrors App\Support\ProductCatalog::SORTS. */
export type ProductSort = 'newest' | 'price_asc' | 'price_desc'

/** Successful API answers wrap their payload in `data`. */
export interface DataEnvelope<T> {
  data: T
}

/** One page of a list: GET /api/products. */
export interface Paginated<T> {
  data: T[]
  meta: { page: number; last_page: number; total: number }
}

/**
 * A signed S3 upload form: POST `fields` plus the file (last) to `url`; storage itself checks the
 * key, the content type and the size. Mirrors App\Support\ProductImages::presignUpload().
 */
export interface UploadForm {
  key: string
  url: string
  fields: Record<string, string>
  max_bytes: number
  expires_in: number
}

/** Mirrors backend/app/Support/ErrorCode.php. */
export type ServerErrorCode =
  | 'VALIDATION_FAILED'
  | 'UNAUTHENTICATED'
  | 'INVALID_CREDENTIALS'
  | 'SESSION_REQUIRED'
  | 'FORBIDDEN'
  | 'NOT_FOUND'
  | 'METHOD_NOT_ALLOWED'
  | 'CSRF_TOKEN_MISMATCH'
  | 'INSUFFICIENT_STOCK'
  | 'CART_EMPTY'
  | 'IDEMPOTENCY_KEY_REQUIRED'
  | 'ORDER_NOT_PENDING'
  | 'IDEMPOTENCY_KEY_REUSED'
  | 'STORAGE_UNAVAILABLE'
  | 'TOO_MANY_ATTEMPTS'
  | 'HTTP_ERROR'
  | 'SERVER_ERROR'

/**
 * Problems the app detects itself, when there is no usable API answer. UPLOAD_FAILED: S3 storage
 * refused or lost a direct upload.
 */
export type ClientErrorCode = 'NETWORK_ERROR' | 'TIMEOUT' | 'BAD_RESPONSE' | 'UPLOAD_FAILED'

/** Server messages per field, e.g. { email: ['The email has already been taken.'] }. */
export type FieldErrors = Record<string, string[]>

/** The body of every API error. */
export interface ApiErrorBody {
  error: {
    code: ServerErrorCode
    message: string
    fields?: FieldErrors
  }
}
