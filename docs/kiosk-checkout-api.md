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
5. **Ownership.** A checkout can only be read by the kiosk that created it (`404` otherwise).
6. **Rate limit** per kiosk; every rejected request is logged.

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
  "currency": "EGP"
}
```

Flavours and sizes are Shopify variants, so `variant_id` says everything; `properties`
is normally empty and only kept for line properties a product may still add.

Laravel ignores any price from the browser: it loads each variant's real price from
Shopify and compares the result with `expected_total`.

### Responses

| Status | When | Body |
| --- | --- | --- |
| `201` / `200` | Checkout created (or the same key repeated) | `{ "data": Checkout }` |
| `401` | Bad / missing signature, wrong shop, stale timestamp | `{ "message": "…" }` |
| `403` | Not signed in, or the customer is not an active kiosk | `{ "message": "…" }` |
| `409` | `price_changed`, `out_of_stock`, `variant_unavailable` | `{ "message": "…", "code": "…", "lines": [ { "variant_id": 1, "message": "…" } ] }` |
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

Shopify app scopes used: `write_orders`, `read_products`, `read_inventory`, `read_customers`,
`write_app_proxy`. Note from the docs: `orderCreate` "is only accessible to apps authenticated
using offline tokens"; if the client-credentials token is refused, set
`SHOPIFY_ADMIN_ACCESS_TOKEN` to an offline token.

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
    { "title": "Gelato cup", "variant_title": "Medium", "quantity": 2, "options": ["Pistachio", "Mango"], "note": "no sauce", "line_total": { "amount": 30000, "formatted": "300 EGP" } }
  ],
  "tax": { "amount": 5956, "formatted": "59.56 EGP" },
  "total": { "amount": 48500, "formatted": "485 EGP" }
}
```
