# Security: ShopLite

<!-- Any change to a claim here must be made in README, UI text and code comments in the same change. -->

## Assets to protect
- User accounts (password hashes, sessions), admin role.
- Stock and order state (the "money-like" data: overselling or double-cancel is a real bug even with mock payments).
- Personal data: email, name.

## Roles and permissions
| Role | Can read | Can change | Cannot |
| --- | --- | --- | --- |
| Anonymous | Product list and detail | Register, log in | Cart, orders, admin |
| Customer (own data) | Own profile, cart, orders | Own cart, place and pay own orders | Other users' carts/orders; products; Horizon |
| Admin | Everything above, all products, Horizon | Products and images | Pay or cancel other users' orders |

## Threats
| Threat | Where | Defence | Test |
| --- | --- | --- | --- |
| Accessing another user's order by id (IDOR) | `GET/POST /api/orders/{id}` | Policy: owner from session | Feature test: other user gets 404/403 |
| Replay / double submit | `POST /api/orders` | `Idempotency-Key` + unique index | Same key twice → same order; concurrent same key |
| Overselling | Place order | Row lock + conditional `stock >= qty` update | 20 concurrent orders on stock 1 |
| Pay vs timeout cancel race | Pay endpoint, cancel job | Same row lock + status re-read | Concurrent pay and cancel → one outcome |
| Client-supplied price or user id | Order, cart | Prices from DB, user from session | Request with extra `price`/`user_id` is ignored |
| Brute-force login | `POST /api/login` | Rate limit per IP+email | 6th attempt → 429 |
| CSRF on cookie auth | All state-changing routes | Sanctum SPA CSRF cookie, stateful domains list | Request without XSRF token → 419 |
| Unrestricted upload | Presigned URL | Admin only, content-type allow-list, size limit, short expiry, server-chosen key | Non-admin → 403; bad type rejected |
| Mass assignment of `role` | Register | `role` not fillable | Register with `role=admin` → customer |

## Privacy claims, per party
| Party | Already knows | Can infer from public data | Our claim |
| --- | --- | --- | --- |
| Our server (admin) | Email, name, orders | — | Stored in plain text in MySQL except passwords (bcrypt/argon hash). No other claim. |
| Other users | Nothing | Product stock levels | Cannot read another user's profile, cart or orders. |

## External services
| Service / SDK | Version | Network | Timeout | Rate limit | On failure |
| --- | --- | --- | --- | --- | --- |
| SeaweedFS (S3 API) | pinned in compose | local | TODO | — | Upload shows error; product saves without image |
| Mailpit (SMTP) | pinned in compose | local | TODO | — | Mail job retries with backoff, then failed_jobs |
