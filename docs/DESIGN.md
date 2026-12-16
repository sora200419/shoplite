# Design: ShopLite

<!-- Fill before the first UI slice (M5). Once components exist, the code is the source of truth. -->

## Direction
TODO: the feeling in one or two sentences, plus 1-3 reference products.

## Mockups
- TODO

## Tokens
| Token | Light | Dark |
| --- | --- | --- |
| Background | TODO | TODO |
| Text | TODO | TODO |
| Accent | TODO | TODO |
| Danger | TODO | TODO |

- Font: TODO
- Spacing scale: Tailwind default
- Radius: TODO

## Screens (core path first)
| Screen | Step in core path | Loading | Empty | Error |
| --- | --- | --- | --- | --- |
| Login / Register | 1 | button disabled | — | field errors from API |
| Product list | 2 | skeleton | "no products" | retry |
| Product detail | 2–3 | skeleton | 404 page | retry |
| Cart | 3 | spinner | "cart is empty" | out-of-stock message |
| My orders | 4 | skeleton | "no orders" | retry |
| Order detail (countdown, pay) | 4 | spinner | — | "already cancelled" |
| Admin products (with image upload) | 6 | skeleton | "no products" | upload error |

## Baseline
- Works at phone width (375px) without horizontal scroll.
- Keyboard reachable, visible focus, text contrast at least 4.5:1.
- Every form: inline validation, disabled submit while sending, error message the user can act on.
