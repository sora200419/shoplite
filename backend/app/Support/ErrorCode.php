<?php

namespace App\Support;

/**
 * Every `error.code` the API can return, in the envelope
 * { "error": { "code": "...", "message": "...", "fields"?: { "field": ["..."] } } }.
 * The frontend mirrors these strings in frontend/src/types/api.ts.
 */
enum ErrorCode: string
{
    /** 422: a Form Request rejected the input; `fields` lists the messages per field. */
    case ValidationFailed = 'VALIDATION_FAILED';

    /** 401: no logged-in user on a route that needs one. */
    case Unauthenticated = 'UNAUTHENTICATED';

    /** 401: login with an unknown email or a wrong password (deliberately not told apart). */
    case InvalidCredentials = 'INVALID_CREDENTIALS';

    /** 400: register or login sent without a session (not from the SPA's origin, see docs/SECURITY.md). */
    case SessionRequired = 'SESSION_REQUIRED';

    /** 403: logged in, but the role does not allow this. */
    case Forbidden = 'FORBIDDEN';

    /** 404: no such route or record. */
    case NotFound = 'NOT_FOUND';

    /** 405: the route exists, but not for this HTTP method. */
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';

    /** 419: the CSRF token (X-XSRF-TOKEN header) is missing or wrong. */
    case CsrfTokenMismatch = 'CSRF_TOKEN_MISMATCH';

    /** 409: a stock change would take the stock below 0 (or above its maximum); nothing changed. */
    case InsufficientStock = 'INSUFFICIENT_STOCK';

    /** 503: S3 image storage could not be reached; the cause is only in the server log. */
    case StorageUnavailable = 'STORAGE_UNAVAILABLE';

    /** 429: rate limit hit; the Retry-After header says how many seconds to wait. */
    case TooManyAttempts = 'TOO_MANY_ATTEMPTS';

    /** Any other 4xx HTTP error. */
    case HttpError = 'HTTP_ERROR';

    /** 5xx: an unexpected error; details are only in the server log. */
    case ServerError = 'SERVER_ERROR';
}
