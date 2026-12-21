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

    /**
     * 409: a stock change would take the stock below 0 (or above its maximum); nothing changed.
     * For an order, `fields` names the product: { "items.{product_id}": ["..."] }.
     */
    case InsufficientStock = 'INSUFFICIENT_STOCK';

    /** 422: an order was placed with an empty cart; nothing was created. */
    case CartEmpty = 'CART_EMPTY';

    /**
     * 400: POST /api/orders or /api/orders/{id}/pay without a valid Idempotency-Key header (1-64
     * of A-Z a-z 0-9 _ -).
     */
    case IdempotencyKeyRequired = 'IDEMPOTENCY_KEY_REQUIRED';

    /**
     * 409: the order is no longer pending: a paid order cannot be cancelled; a cancelled, expired
     * or already paid (with another key) order cannot be paid.
     */
    case OrderNotPending = 'ORDER_NOT_PENDING';

    /** 422: the payment's Idempotency-Key already paid another of the user's orders. */
    case IdempotencyKeyReused = 'IDEMPOTENCY_KEY_REUSED';

    /** 503: S3 image storage could not be reached; the cause is only in the server log. */
    case StorageUnavailable = 'STORAGE_UNAVAILABLE';

    /** 429: rate limit hit; the Retry-After header says how many seconds to wait. */
    case TooManyAttempts = 'TOO_MANY_ATTEMPTS';

    /** Any other 4xx HTTP error. */
    case HttpError = 'HTTP_ERROR';

    /** 5xx: an unexpected error; details are only in the server log. */
    case ServerError = 'SERVER_ERROR';
}
