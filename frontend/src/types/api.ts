/** Mirrors backend/app/Http/Resources/UserResource.php. */
export type Role = 'customer' | 'admin'

export interface User {
  id: number
  name: string
  email: string
  role: Role
}

/** Successful API answers wrap their payload in `data`. */
export interface DataEnvelope<T> {
  data: T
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
  | 'TOO_MANY_ATTEMPTS'
  | 'HTTP_ERROR'
  | 'SERVER_ERROR'

/** Problems the app detects itself, when there is no usable server answer. */
export type ClientErrorCode = 'NETWORK_ERROR' | 'TIMEOUT' | 'BAD_RESPONSE'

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
