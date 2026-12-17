import type {
  ApiErrorBody,
  ClientErrorCode,
  FieldErrors,
  ServerErrorCode,
  UploadForm,
} from '@/types/api'

/** Every request gives up after this long. */
export const REQUEST_TIMEOUT_MS = 10_000

/** A direct image upload to storage (at most 2 MB) gives up after this long. */
export const UPLOAD_TIMEOUT_MS = 60_000

/** Laravel puts the CSRF token in this cookie; it is sent back in the X-XSRF-TOKEN header. */
const XSRF_COOKIE = 'XSRF-TOKEN'

/** Any failed API call: the server's error envelope, or a problem found by the app itself. */
export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly code: ServerErrorCode | ClientErrorCode,
    message: string,
    readonly fields: FieldErrors = {},
    /** Seconds to wait, from the Retry-After header (429). */
    readonly retryAfter: number | null = null,
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE'

function readCookie(name: string): string | null {
  const prefix = `${name}=`
  const found = document.cookie.split('; ').find((part) => part.startsWith(prefix))
  return found === undefined ? null : decodeURIComponent(found.slice(prefix.length))
}

async function send(
  method: Method,
  path: string,
  body?: unknown,
  extraHeaders: Record<string, string> = {},
): Promise<Response> {
  const headers: Record<string, string> = { ...extraHeaders, Accept: 'application/json' }
  if (body !== undefined) headers['Content-Type'] = 'application/json'
  if (method !== 'GET') {
    const token = readCookie(XSRF_COOKIE)
    if (token !== null) headers['X-XSRF-TOKEN'] = token
  }

  try {
    // Same origin (the Vite proxy in development), so the session cookie goes along.
    return await fetch(path, {
      method,
      headers,
      credentials: 'same-origin',
      body: body === undefined ? undefined : JSON.stringify(body),
      signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
    })
  } catch (err) {
    if ((err as { name?: unknown } | null)?.name === 'TimeoutError') {
      throw new ApiError(0, 'TIMEOUT', 'The server took too long to answer. Try again.')
    }
    throw new ApiError(
      0,
      'NETWORK_ERROR',
      'Could not reach the server. Check your connection and try again.',
    )
  }
}

function isApiErrorBody(value: unknown): value is ApiErrorBody {
  if (typeof value !== 'object' || value === null || !('error' in value)) return false
  const error: unknown = value.error
  return (
    typeof error === 'object' &&
    error !== null &&
    'code' in error &&
    typeof error.code === 'string' &&
    'message' in error &&
    typeof error.message === 'string'
  )
}

async function toApiError(res: Response): Promise<ApiError> {
  const seconds = Number(res.headers.get('Retry-After'))
  const retryAfter = Number.isFinite(seconds) && seconds > 0 ? seconds : null
  // An error page that is not JSON (e.g. a proxy's 502 page) has no envelope: fall back below.
  const body: unknown = await res.json().catch(() => null)
  if (isApiErrorBody(body)) {
    return new ApiError(
      res.status,
      body.error.code,
      body.error.message,
      body.error.fields ?? {},
      retryAfter,
    )
  }
  const code = res.status >= 500 ? 'SERVER_ERROR' : 'HTTP_ERROR'
  return new ApiError(res.status, code, `The server answered HTTP ${res.status}.`, {}, retryAfter)
}

/** Makes sure the XSRF-TOKEN cookie exists (or renews it when `force`). */
async function ensureCsrfCookie(force: boolean): Promise<void> {
  if (!force && readCookie(XSRF_COOKIE) !== null) return
  const res = await send('GET', '/sanctum/csrf-cookie')
  if (!res.ok) throw await toApiError(res)
}

/**
 * Calls the API and returns the parsed JSON (undefined for 204). Throws ApiError on any failure.
 * State-changing requests carry the CSRF token; a 419 (stale token) is retried once with a new one.
 * `headers` adds request headers, e.g. an Idempotency-Key.
 */
export async function request<T>(
  method: Method,
  path: string,
  body?: unknown,
  headers: Record<string, string> = {},
): Promise<T> {
  if (method !== 'GET') await ensureCsrfCookie(false)

  let res = await send(method, path, body, headers)
  if (res.status === 419 && method !== 'GET') {
    // Laravel rejects a stale token before running the request, so sending it again is safe.
    await ensureCsrfCookie(true)
    res = await send(method, path, body, headers)
  }

  if (!res.ok) throw await toApiError(res)
  if (res.status === 204) return undefined as T

  try {
    return (await res.json()) as T
  } catch {
    throw new ApiError(
      res.status,
      'BAD_RESPONSE',
      'The server sent an answer the app could not read.',
    )
  }
}

/** S3 error codes a direct upload can get, in words the user can act on. */
const STORAGE_ERRORS: Record<string, string> = {
  EntityTooLarge: 'The image is larger than 2 MB. Choose a smaller one.',
  AccessDenied:
    'Storage refused the upload (the upload form may have expired). Choose the image again.',
}

/**
 * Uploads a file straight to S3 storage with a signed form from POST /api/admin/uploads. Storage
 * is another origin: no cookies and no CSRF token go there, only the signed form fields.
 * Throws ApiError (UPLOAD_FAILED, TIMEOUT or NETWORK_ERROR) on failure.
 */
export async function uploadToStorage(form: UploadForm, file: File): Promise<void> {
  const body = new FormData()
  for (const [name, value] of Object.entries(form.fields)) body.append(name, value)
  // S3 ignores every form field after the file, so it must come last.
  body.append('file', file)

  let res: Response
  try {
    res = await fetch(form.url, {
      method: 'POST',
      body,
      credentials: 'omit',
      signal: AbortSignal.timeout(UPLOAD_TIMEOUT_MS),
    })
  } catch (err) {
    if ((err as { name?: unknown } | null)?.name === 'TimeoutError') {
      throw new ApiError(0, 'TIMEOUT', 'The upload took too long. Try again.')
    }
    throw new ApiError(
      0,
      'NETWORK_ERROR',
      'Could not reach image storage. Check your connection and try again.',
    )
  }
  if (res.ok) return

  const text = await res.text().catch(() => '')
  const code = /<Code>([^<]+)<\/Code>/.exec(text)?.[1] ?? ''
  throw new ApiError(
    res.status,
    'UPLOAD_FAILED',
    STORAGE_ERRORS[code] ??
      `Image storage refused the upload (HTTP ${res.status}${code ? `, ${code}` : ''}).`,
  )
}
