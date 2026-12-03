# Kiosk checkout API (contract between the Shopify page and Laravel)

The Shopify page (`shopify-theme/assets/kiosk-checkout.js`) calls the store's own
**App Proxy** path; Shopify forwards each request to Laravel and signs it.
Laravel is the only place that talks to Paymob, Shopify Admin API and the SMS gateway.

```
browser ──▶ https://shop.example.com/apps/kiosk/checkouts   (same origin, no secret)
                Shopify adds: shop, path_prefix, timestamp, logged_in_customer_id, signature
            ──▶ {app proxy url}/checkouts   (Laravel: route prefix api/kiosk/v1)
```

Paths below are relative to the proxy path in the browser (`/apps/kiosk`, a setting of the
"Kiosk checkout: payment" section) and to `api/kiosk/v1` in Laravel.

## Authentication (Laravel middleware, every request)

1. **Signature.** Take every query parameter except `signature`; URL-decoded values, arrays
   joined with `,`; build `key=value` strings, sort them, concatenate with no separator;
   `hash_hmac('sha256', $message, $appClientSecret)` (hex) must equal `signature`
   (`hash_equals`). Otherwise `401`. Do not hard-code the parameter list: Shopify may add more.
2. **Shop.** `shop` must equal the configured `*.myshopify.com` domain.
3. **Freshness.** `timestamp` within ±5 minutes of server time.
4. **Kiosk.** `logged_in_customer_id` must be non-empty and belong to an active row in
   `kiosks` (Shopify customer id → branch name, Paymob terminal id). Otherwise `403`.
   The kiosk decides the card machine; the browser never sends a terminal id.
5. **Role.** Each account has one role (`kiosks.role`): `kiosk` may only use `/checkouts`,
   `cashier` only `/cashier/...`, `kitchen` only `/kitchen/...` (`403` otherwise).
   `/session` answers every role and tells the page which one it is.
6. **Ownership.** A checkout can only be read by the kiosk that created it; staff only see
   orders of kiosks in their own branch (`404` otherwise).
7. **Rate limit** per account; every rejected request is logged.

The request body is not covered by the signature, but the browser never sees a
signature, and Laravel trusts nothing in the body except what it re-validates
(prices and stock come from Shopify). Shopify strips cookies both ways; no CORS is needed.

## Money

All amounts are integers in piastres (Shopify "cents"): 485.00 EGP = `48500`.

## POST /checkouts

Starts a checkout. Safe to repeat: the same `idempotency_key` always returns the same checkout.

```json
{
  "idempotency_key": "6f1c…-uuid",
  "payment_method": "cash",
  "customer": { "name": "Ahmed Ali", "phone": "01012345678" },
  "lines": [
    {
      "variant_id": 45123456789,
      "quantity": 2,
      "properties": {},
      "note": "no sauce"
    }
  ],
  "expected_total": 48500,
  "currency": "EGP",
  "discount_code": "SAVE20"
}
```

`discount_code` is optional (one coupon per order). A scanned shop link
`https://…/discount/SAVE20?…` is accepted too: Laravel takes the code out of it.

Flavours and sizes are Shopify variants, so `variant_id` says everything; `properties`
is normally empty and only kept for line properties a product may still add.

Laravel ignores any price from the browser: it loads each variant's real price from
Shopify, prices the cart with Shopify's discounts (see `POST /checkouts/quote`) and compares
the total after discounts with `expected_total`.

### Responses

| Status | When | Body |
| --- | --- | --- |
| `201` / `200` | Checkout created (or the same key repeated) | `{ "data": Checkout }` |
| `401` | Bad / missing signature, wrong shop, stale timestamp | `{ "message": "…" }` |
| `403` | Not signed in, or the customer is not an active kiosk | `{ "message": "…" }` |
| `409` | `price_changed`, `out_of_stock`, `variant_unavailable` | `{ "message": "…", "code": "…", "lines": [ { "variant_id": 1, "message": "…" } ] }` |
| `409` | Coupon: `coupon_not_applicable`, `coupon_used_up`, `coupon_already_used`, `coupons_unavailable` | `{ "message": "…", "code": "…" }`: the page takes the coupon off and shows the new total, no reload |
| `503` | `pricing_unavailable` (Shopify's discount pricing didn't answer) | `{ "message": "…", "code": "…" }` |
| `422` | Validation (name, phone, lines…) | Laravel validation shape: `{ "message": "…", "errors": { "customer.phone": ["…"] } }` |
| `429` | Too many requests | `{ "message": "…" }` |
| `5xx` | Unexpected | `{ "message": "…" }` |

### What happens (cash, built 2026-12-01)

1. The idempotency key is locked; a repeat returns the existing checkout (`200`).
2. Variants are loaded from Shopify (`nodes`): must exist, product `ACTIVE`, available,
   and enough stock when tracked with policy `DENY`. Total is computed from Shopify prices
   and must equal `expected_total`, otherwise `409` and nothing is stored.
3. The checkout is stored, then `orderCreate` runs: `financialStatus: PENDING`, the kiosk
   customer associated, `sourceIdentifier` = checkout id, tags `kiosk`, `Cash`, branch,
   name/phone in `customAttributes`, line notes as a `Note` property,
   `inventoryBehaviour: DECREMENT_OBEYING_POLICY`, no Shopify emails.
4. If Shopify refuses or is down: the checkout is `failed` (`order_failed`), nothing charged.
5. The SMS is sent after the response; `kiosk:retry` (cron, every minute) re-sends failures.

### Card (card machine, built 2026-12-01)

Same steps 1–3 up to storing the checkout, then:

1. Paymob: `POST /api/auth/tokens` (key from `.env`, token cached 50 min) →
   `POST /api/ecommerce/orders` with `amount_cents`, `send_pay_notification_to_terminal_id`
   = the kiosk's terminal (never from the browser), `merchant_order_id` = checkout id.
   The checkout becomes `awaiting_payment` with `expires_at` = now + 90 s.
   Machine unreachable → `failed` / `machine_unavailable`.
2. Each page poll (`GET /checkouts/{id}`) asks Paymob `transaction_inquiry` at most every
   2 s per checkout. Reading, as on the old page: `PAID` → paid; `UNPAID`/`REJECTED`/`DECLINED`
   → `failed` / `card_declined` with the bank reason (code 51 → "Insufficient funds."…);
   otherwise still waiting; after `expires_at` → `expired` / `payment_timeout`.
3. Paid: amount and currency must equal the checkout (else `failed` / `amount_mismatch`,
   logged as critical for staff). Then `orderCreate` with `financialStatus: PAID` and a
   `SALE`/`SUCCESS` transaction (gateway "Paymob card machine", Paymob transaction id as
   `authorizationCode`), then the SMS. If Shopify is down the checkout stays `paid`
   (the page shows success) and `kiosk:retry` creates the order, looking it up by
   `sourceIdentifier` first.
4. `kiosk:retry` keeps asking Paymob for 15 minutes after `expires_at` (closed page or
   late payment): money that arrives late still becomes an order.

A kiosk with no `paymob_terminal_id` gets `422` for card payments.

Shopify app scopes used: `write_orders`, `read_products`, `read_inventory`, `read_customers`, `read_discounts`,
`unauthenticated_read_product_listings`, `unauthenticated_read_checkouts`, `unauthenticated_write_checkouts`
(the last three let Laravel create its own Storefront token for discount pricing; not needed
when `SHOPIFY_STOREFRONT_PRIVATE_TOKEN` is set),
`write_app_proxy`. Note from the docs: `orderCreate` "is only accessible to apps authenticated
using offline tokens"; if the client-credentials token is refused, set
`SHOPIFY_ADMIN_ACCESS_TOKEN` to an offline token.

## POST /checkouts/quote (prices and discounts)

Called by the checkout page whenever the cart or the coupon changes. Nothing is stored.

```json
{ "lines": [ { "variant_id": 45123456789, "quantity": 2, "properties": {}, "note": null } ], "discount_code": "SAVE20" }
```

Laravel builds a Shopify **Storefront API cart** (`cartCreate`, server side, with the
Storefront private token) with these lines and the code, and reads Shopify's answer. So
Shopify decides everything: discount codes (amount, percentage, Buy X get Y), automatic
discounts, and discount apps such as Kite (free gift) and EGO (tiers). Free-shipping
codes and gift cards are not used on the kiosk.

```json
{
  "data": {
    "lines": [
      {
        "variant_id": 45123456789, "quantity": 2,
        "unit_price": { "amount": 15000, "formatted": "150 EGP" },
        "line_total": { "amount": 30000, "formatted": "300 EGP" },
        "discount": { "amount": 6000, "formatted": "60 EGP" },
        "final_total": { "amount": 24000, "formatted": "240 EGP" },
        "discounts": [ { "label": "Coupon SAVE20", "amount": { "amount": 6000, "formatted": "60 EGP" } } ]
      }
    ],
    "subtotal": { "amount": 30000, "formatted": "300 EGP" },
    "discounts": [ { "label": "Coupon SAVE20", "code": "SAVE20", "amount": { "amount": 6000, "formatted": "60 EGP" } } ],
    "discount_total": { "amount": 6000, "formatted": "60 EGP" },
    "total": { "amount": 24000, "formatted": "240 EGP" },
    "coupon": { "code": "SAVE20", "applied": true, "message": null }
  }
}
```

- An unusable code is **not an error**: `200` with `coupon.applied: false` and the reason in
  `coupon.message` ("This coupon has expired.", "…doesn't apply to the items in your order."…),
  and the prices without it.
- Automatic discounts come first in `discounts`, the coupon last.
- Wrong codes are limited per kiosk (`KIOSK_COUPON_TRIES_PER_MINUTE`, default 10):
  then `429` `too_many_coupon_tries` with `retry_after` (seconds).
- No Storefront token configured: without a code, prices without discounts; with a code,
  `409` `coupons_unavailable`.

### Coupons when the order is placed

1. The cart is priced again exactly as above; a code that no longer applies → `409`
   `coupon_not_applicable`; a different total → `409` `price_changed`.
2. Shopify counts the uses of orders made through the Admin API only after a while, so
   Laravel also counts the kiosks' own orders with the code (under a lock per code):
   usage limit reached → `coupon_used_up`; "one use per customer" and the same mobile
   number already used it → `coupon_already_used`. Needs the `read_discounts` scope; if
   Shopify can't tell the limits, Shopify's own check still applies.
3. `orderCreate` takes one discount for the whole order, so the total discount goes in as
   `discountCode.itemFixedDiscountCode` named after the coupon (or the automatic
   discounts' titles), each discount is listed in the order note, and the coupon is also
   a `Coupon` order attribute. The lines keep their full prices.
4. Stored on the checkout: `subtotal`, `discount_total`, `discount_code`, `discounts`.
   The SMS says "Total: 378 EGP (you saved 82 EGP)".

## GET /checkouts/{id}

Polled by the page every 3 seconds while the customer pays on the card machine,
and read by the success page.

## Checkout object

```json
{
  "id": "9b2f…-uuid",
  "status": "awaiting_payment",
  "payment_method": "card",
  "total": { "amount": 48500, "formatted": "485 EGP" },
  "expires_at": "2026-12-01T12:34:56Z",
  "error": null,
  "order": null
}
```

| `status` | Meaning | What the page does |
| --- | --- | --- |
| `awaiting_payment` | Amount sent to the card machine | Shows "Pay on the card machine", polls |
| `paid` | Card paid, Shopify order still being created (Laravel retries) | Treated as success |
| `completed` | Shopify order exists | Clears the cart, opens the success page |
| `failed` | Card declined / machine error | Shows `error.message` with Try again / Pay at the cashier |
| `expired` | No answer from the machine in time | Shows the timeout message |

`error`: `{ "code": "insufficient_funds", "message": "Insufficient funds on this card." }`

`order` (once created):

```json
{
  "name": "#1045",
  "created_at": "2026-12-01T12:32:10Z",
  "payment_status": "paid",
  "customer_name": "Ahmed Ali",
  "phone_masked": "010•••••678",
  "branch": "Downtown",
  "instruction": "Please go to the fridge to collect your order.",
  "lines": [
    { "title": "Gelato cup", "variant_title": "Medium", "quantity": 2, "options": ["Pistachio", "Mango"], "note": "no sauce",
      "line_total": { "amount": 30000, "formatted": "300 EGP" }, "discount": { "amount": 0, "formatted": "0 EGP" },
      "final_total": { "amount": 30000, "formatted": "300 EGP" }, "discounts": [] }
  ],
  "subtotal": { "amount": 48500, "formatted": "485 EGP" },
  "discounts": [],
  "discount_total": { "amount": 0, "formatted": "0 EGP" },
  "discount_code": null,
  "tax": { "amount": 5956, "formatted": "59.56 EGP" },
  "total": { "amount": 48500, "formatted": "485 EGP" }
}
```

Staff orders (cashier, kitchen, history) carry the same price fields; the kitchen screen
shows no prices.

## Staff screens (cashier and kitchen)

Staff screens are theme pages signed in with their own Shopify customer account, registered
with a role and the branch they serve:

```bash
php artisan kiosk:add <customer-id> --role=cashier --branch="Downtown"
php artisan kiosk:add <customer-id> --role=kitchen --branch="Downtown"
```

Both read the **staff order object**:

```json
{
  "id": "0193…", "number": "#1045", "created_at": "2026-12-02T12:31:00Z",
  "kiosk": "Kiosk 1", "payment_method": "cash", "paid": false,
  "customer": { "name": "Ahmed Ali", "phone": "01012345678" },
  "lines": [{ "title": "Gelato cup", "variant_title": "Medium / Pistachio", "quantity": 2,
              "options": [], "note": "no sauce", "line_total": { "amount": 30000, "formatted": "300 EGP" } }],
  "total": { "amount": 30000, "formatted": "300 EGP" },
  "tax": { "amount": 3684, "formatted": "36.84 EGP" },
  "kitchen_status": null, "kitchen_received_at": null,
  "returned_at": null, "closed": null, "closed_at": null
}
```

`paid`: card paid on the machine, or cash taken by the cashier. `returned_at`: when the
kitchen sent the order back to the cashier (null otherwise). `closed`: `completed`,
`cancelled` or `refunded` once the order is closed, with `closed_at`.

### Cashier

| Request | What it does |
| --- | --- |
| `GET /cashier/orders` | Oldest first: cash orders of the branch still waiting for payment, and orders the kitchen sent back (`returned_at` set; cash or card). Poll every few seconds; a new `id` = ring the bell. |
| `POST /cashier/orders/{id}/paid` | A waiting cash order: the money is taken and the order enters the kitchen board (`kitchen_status: "new"`). Shopify stays **pending**: it is marked paid when the kitchen completes the order. |
| `POST /cashier/orders/{id}/return` | A sent-back order goes to the kitchen again, in `new` (it keeps its order time). |
| `POST /cashier/orders/{id}/cancel` | A waiting cash order, or a sent-back one: `orderCancel` (reason customer, restocked, customer not notified). A sent-back **card** order is also refunded on Shopify (`refundMethod.originalPaymentMethodsRefund`; the gateway is manual, so no money moves: the cashier pays it back in cash) and gets `closed: "refunded"`. |
| `GET /cashier/history` | Closed orders of the branch, most recently closed first (max 300). `?number=1036` finds that order whatever the other filters say. Otherwise `range` = `last_hour`, `today` (default), `yesterday` or `last_30_days` (local days, `KIOSK_TIMEZONE`), `payment` = `cash,card` and `status` = `completed,cancelled` (comma-separated, default both; cancelled includes refunded). |

An action works once: a second press (or a second cashier) gets `409 already_handled`.
If Shopify refuses, nothing changes on our side and the answer is `502 shopify_failed`
(the screen keeps the order and can try again). An order already cancelled by hand in
Shopify admin counts as done.

### Kitchen

| Request | What it does |
| --- | --- |
| `GET /kitchen/orders?from=YYYY-MM-DD&to=YYYY-MM-DD` | Paid orders of the branch placed on those local days (`KIOSK_TIMEZONE`, default today; at most 31 days), oldest first. Card orders arrive as soon as their Shopify order exists, cash orders when the cashier presses Paid. |
| `POST /kitchen/orders/{id}/status` `{"status": "in_progress"}` | Moves the order: `new`, `in_progress`, `ready`, `completed`. Any column may follow any other (columns can be hidden in the theme editor). |
| `POST /kitchen/orders/{id}/send-to-cashier` | The order leaves the board and waits at the cashier (Return to kitchen / Cancel / Refund). Not once completed. |

`completed` means the customer has the order: a cash order is marked paid on Shopify
(`orderMarkAsPaid`; already paid by hand counts as done), then every order is fulfilled
(every open fulfillment order, customer not notified). It is final: moving or sending it
again answers `409 already_completed`. If Shopify refuses, the order stays where it was
(`502 shopify_failed`).

The Shopify app needs, besides the checkout scopes, `write_merchant_managed_fulfillment_orders`
(and its read scope) for the kitchen's Completed column.
