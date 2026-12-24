# Design: ShopLite

<!-- The code is the source of truth: tokens and shared classes in frontend/src/assets/main.css. -->

## Direction
A small, calm shop: warm paper background, white cards, one deep teal for everything you can act on. The product drawings carry the colour; the interface stays quiet. Light only.

## Tokens
| Token | Value | Used for |
| --- | --- | --- |
| `canvas` / `surface` | `#f7f4ef` / `#ffffff` | Page background / cards, header, inputs |
| `muted` / `line` / `field` | `#eee9e1` / `#ddd6ca` / `#857d71` | Hover and empty image / card borders and skeletons / input and secondary button borders |
| `ink` / `ink-soft` | `#211e1a` / `#5c564d` | Text / secondary text and placeholders |
| `primary` / `primary-strong` | `#0f5c58` / `#0a4441` | Primary buttons, links, focus ring / their hover |
| `danger`, `warning`, `success` | `#b3261e`, `#744606`, `#1d5e37` | Text of notices and status badges, on the matching `-soft` background with a `-line` border |

- Font: Tailwind's default system font stack (nothing to download)
- Spacing scale: Tailwind default
- Radius: `control` 0.5rem (buttons, inputs), `card` 0.75rem (cards, notices)
- Shared classes: `btn` with `btn-primary` / `btn-secondary` / `btn-sm`, `field`, `card`, `badge`, `notice-*`, `link`, `nav-link`, `page-title`

## Screens (core path first)
| Screen | Step in core path | Loading | Empty | Error |
| --- | --- | --- | --- | --- |
| Login / Register | 1 | button disabled | — | field errors from API, countdown after too many attempts |
| Product list | 2 | skeleton | "no products" | retry |
| Product detail | 2–3 | skeleton | "product not found" | retry |
| Cart | 3 | skeleton | "cart is empty" | message on the line; "check again" when an order's outcome is unknown |
| My orders | 4 | skeleton | "no orders" | retry |
| Order detail (countdown, pay) | 4 | skeleton | "order not found" | retry; "check again" when a payment's outcome is unknown |
| Admin products (with image upload) | 6 | skeleton | "no products" | retry; upload and field errors in the form, stock errors on the row |
| Page not found | — | — | — | link to the products |

## Baseline
- Works at phone width (375px) without horizontal scroll, also with long names without spaces.
- Every page has its own title; a page number past the end shows the last page.
- Keyboard reachable, visible focus, text contrast at least 4.5:1.
- Every form: inline validation, disabled submit while sending, error message the user can act on.
