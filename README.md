# Kiosk Checkout API

A Laravel 13 backend that turns a Shopify storefront into a **self-ordering kiosk**:
customers build their order on a touch screen, pay **cash at the cashier** or **by card on a
Paymob card machine**, and get a printed 80 mm receipt — while every order lands in Shopify.

The browser never holds a key, a price it can change, or a way to create an order directly.
Shopify's **App Proxy** signs each request, and Laravel decides everything else.

```mermaid
sequenceDiagram
    participant K as Kiosk page (Shopify theme)
    participant S as Shopify App Proxy
    participant L as Laravel (this app)
    participant P as Paymob card machine
    participant A as Shopify Admin API

    K->>S: POST /apps/kiosk/checkouts (cart, name, phone, method)
    S->>L: + shop, timestamp, logged_in_customer_id, HMAC signature
    L->>L: verify signature → shop → timestamp → kiosk account
    L->>A: price & stock of each variant (never the browser's)
    alt cash
        L->>A: orderCreate (PENDING)
    else card
        L->>P: send amount to this kiosk's terminal
        K->>L: poll status every 3 s (through the proxy)
        L->>P: transaction inquiry
        L->>A: orderCreate (PAID + transaction)
    end
    L-->>K: order number → success page + receipt, cart cleared
```

## Highlights

- **Request authentication without secrets in the browser** — Shopify App Proxy HMAC-SHA256
  verified from the raw query string (checked against Shopify's documented example),
  shop check, ±5 min timestamp window, allow-listed kiosk accounts, generic errors to the
  caller and the real reason in the log. See `app/Http/Middleware/VerifyShopifyAppProxy.php`.
- **Money can't be tampered with** — prices and stock come from the Shopify Admin GraphQL
  API; the browser's total is only compared. Money is stored as integer minor units.
- **Idempotent and race-safe** — idempotency keys (unique per kiosk) + cache locks: a double
  tap, a retried request or two tabs end on the same checkout. Shopify orders carry the
  checkout id as `sourceIdentifier` and are looked up before any retry, so an order is never
  created twice.
- **No paid order gets lost** — if the card is paid and Shopify is down, the checkout stays
  `paid` and a scheduler retries; late card payments are still picked up for 15 minutes.
- **Built for shared hosting** — no queue daemon: work happens during page polls,
  after the response, and from a one-minute cron (`kiosk:retry`).
- **API-only surface** — one route group, everything else is a JSON 404, CORS off,
  no sessions, cookies or file serving.
- **Shopify theme included** (`shopify-theme/`) — sections editable in the theme editor:
  cart with quantity / variant changes, customer form, payment dialogs, success page and an
  80 mm thermal receipt.
- **Touch menu page** — collections sidebar, products loaded 24 at a time through the
  Section Rendering API and kept in memory, and a pop-up to tick several variants (sold-out
  ones struck out) with their own quantities, added in one `/cart/add.js` call; the theme's
  mini-cart is refreshed in place without touching theme files.

- **Coupons and discounts decided by Shopify** — the cart is priced through a server-side
  Storefront API cart, so discount codes, automatic discounts and discount apps (free gifts,
  tiers) work exactly as online. Codes can be typed or scanned (USB barcode / QR); an
  unusable code comes back with Shopify's reason, never as an error. Usage limits are kept
  across kiosks (Shopify counts Admin-API orders late), wrong codes are rate-limited, and
  the order carries the discount, the note lists each one.

- **Cashier and kitchen screens** — accounts carry a role (kiosk, cashier, kitchen) and a
  branch. The cashier takes the cash (the order joins a four-column kitchen board) or cancels
  it; the kitchen's last column marks cash orders paid and fulfils every order on Shopify
  (`orderMarkAsPaid`, `fulfillmentCreate`) and is final. Before that the kitchen can send an
  order back to the cashier, who returns it to the kitchen, cancels it, or refunds a card order
  (`orderCancel` with restock and refund). Each action runs once, under a lock per order. A
  read-only history lists closed orders by date, payment and status, or by order number.

## Tests

```bash
php artisan test
```

107 Pest tests cover the signature rules (forged, replayed, wrong shop, wrong secret,
unknown or disabled kiosk, rate limits), roles and branches, pricing and stock conflicts,
coupons and discounts (refused codes, usage limits, rate limits, Shopify down),
idempotency, cash and card flows, declined / expired / late payments, the cashier and
kitchen actions, Shopify outages and SMS retries — with every external service faked.

## Project map

| Path | What |
| --- | --- |
| `app/Http/Middleware/VerifyShopifyAppProxy.php` | The only way in |
| `app/Services/Shopify/` | App Proxy signature, Admin GraphQL client (token, retries) |
| `app/Services/Checkout/` | Pricing, idempotent checkout, card payment, Shopify order creation |
| `app/Services/Paymob/` | Card machine (POS terminal) client |
| `app/Services/Staff/` | Cashier desk (paid / cancel) and kitchen board |
| `app/Console/Commands/` | `kiosk:add`, `kiosk:list`, `kiosk:retry` |
| `docs/kiosk-checkout-api.md` | API contract and security rules |
| `shopify-theme/` | Theme sections, snippets and assets |

## Setup

```bash
composer install
cp .env.example .env    # fill DB_*, SHOPIFY_* (incl. SHOPIFY_STOREFRONT_PRIVATE_TOKEN), PAYMOB_API_KEY (and SMS_* if used)
php artisan key:generate
php artisan migrate
php artisan kiosk:add <shopify-customer-id> --name="Kiosk 1" --branch="Downtown" --terminal=<paymob-terminal-id>
```

Shopify app (Dev Dashboard): scopes `write_orders, read_products, read_inventory,
read_customers, write_app_proxy, read_merchant_managed_fulfillment_orders,
write_merchant_managed_fulfillment_orders`; App proxy `apps` / `kiosk` → `https://<this host>/api/kiosk/v1`.
Cron: `* * * * * php artisan schedule:run`.
