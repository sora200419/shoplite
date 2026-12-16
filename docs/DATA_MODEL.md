# Data model: ShopLite

<!-- Attributes are added per slice. Once migrations exist they are the only source of truth for
     attributes: do not list them here. -->

Schema files: `backend/database/migrations/`

## Entities
| Entity | What it is | Owned by |
| --- | --- | --- |
| User | A customer or an admin (`role`) | itself |
| Product | Something for sale, with price and stock | admin |
| CartItem | A product and quantity in a user's cart | user |
| Order | A placed order, prices copied at order time | user |
| OrderItem | One product line of an order | order |

## Relationships
```mermaid
erDiagram
  USER ||--o{ CART_ITEM : has
  USER ||--o{ ORDER : places
  PRODUCT ||--o{ CART_ITEM : "in"
  ORDER ||--|{ ORDER_ITEM : contains
  PRODUCT ||--o{ ORDER_ITEM : "sold as"
```

## Invariants (rules that must never break)
- `products.stock >= 0`, always (conditional update + unsigned column).
- `products.stock` changes only by one atomic conditional increment or decrement, never by writing a new value, so admin stock changes and orders cannot overwrite each other (`App\Support\ProductCatalog::adjustStock`).
- Stock taken by an order is returned exactly once, and only when that order is cancelled.
- An order total equals the sum of its items' `unit_price_cents * quantity`, copied from the product at order time.
- One `(user_id, idempotency_key)` maps to at most one order (unique index).
- Order status moves only along the transitions below.

## Order status
`pending` → `paid` · `pending` → `cancelled`. `paid` and `cancelled` are final.
Every transition happens inside a transaction holding a row lock on the order, after re-reading its status.

## Ownership and access
See the role table in `docs/SECURITY.md`.

## Conventions (decide once, apply to every table)
- [x] Primary key: `bigint` auto-increment (Laravel default)
- [x] Owner field on user data: `user_id`
- [x] `created_at` / `updated_at` on every table, stored in UTC
- [x] Money: integer cents (`*_cents`), single currency USD (`CURRENCY` in `frontend/src/lib/money.ts`)
- [x] Status fields: string enums backed by PHP enums, transitions above
- [x] Delete: products soft-deleted (orders keep pointing at them); everything else hard
- [x] Unique: `users.email`, `orders(user_id, idempotency_key)`, `cart_items(user_id, product_id)`
