The API behind the ShopLite single-page app: catalogue, cart, orders, a mock payment and product management. Requests and answers are JSON. Money is in cents (integers), times are UTC (ISO 8601).

## Logging in

The API uses a session cookie, not tokens.

1. `GET /sanctum/csrf-cookie` (at the root of the server, not under `/api`) answers 204 and sets the `XSRF-TOKEN` cookie.
2. `POST /login` or `POST /register` with that value in the `X-XSRF-TOKEN` header. The answer sets the session cookie, which the browser sends from then on, and a new `XSRF-TOKEN`.
3. Every request other than GET needs the current value in `X-XSRF-TOKEN` (URL-decoded), otherwise it answers 419 `CSRF_TOKEN_MISMATCH`.

Requests must come from the app's own address (`Origin` or `Referer`, set by the browser). From anywhere else no session is started: logging in answers 400 `SESSION_REQUIRED`.

## Errors

Every error has the same shape, whatever caused it:

```json
{ "error": { "code": "VALIDATION_FAILED", "message": "The given data was invalid.", "fields": { "email": ["The email field is required."] } } }
```

`code` is one of the values of `ErrorCode`; `fields` is only there when the error belongs to input fields. Besides the errors listed per endpoint, any request can answer 405 `METHOD_NOT_ALLOWED` or 500 `SERVER_ERROR`.

## Safe retries

Placing an order and paying need an `Idempotency-Key` header. If the answer is lost, send the same request with the same key: it returns the first result instead of ordering or paying twice.

## Rate limits

Login: 5 attempts per minute per email and address. Per user and minute: 10 orders placed or cancelled, 10 payments, 60 cart changes. Above that the answer is 429 `TOO_MANY_ATTEMPTS`, and `Retry-After` says how many seconds to wait.
