# Kiosk checkout — Shopify theme files (Glozin 3.5)

These files replace the old `custom-checkout` page. They only collect the cart, the
customer's name + phone and the payment method; Laravel (`kiosk-api`) does the rest.
API contract: [`../docs/kiosk-checkout-api.md`](../docs/kiosk-checkout-api.md).

## Files

| File | Purpose |
| --- | --- |
| `templates/page.kiosk-checkout.json` | Page template: banner → items → total → customer → payment |
| `sections/kiosk-checkout-banner.liquid` | "Back to the menu" button, title, subtitle, colours |
| `sections/kiosk-checkout-cart.liquid` | Order lines: quantity −/+, remove, note per item |
| `sections/kiosk-checkout-summary.liquid` | Order total card |
| `sections/kiosk-checkout-customer.liquid` | Name + Egyptian mobile number |
| `sections/kiosk-checkout-payment.liquid` | Payment method blocks, sticky "Place order" bar, Laravel URL |
| `snippets/kiosk-cart-line.liquid` | One order line (+ its variants as JSON for "Change") |
| `snippets/kiosk-variant-dialog.liquid` | "Change flavour / size" dialog |
| `snippets/kiosk-payment-dialogs.liquid` | Processing / card machine / error dialogs |
| `snippets/kiosk-icon.liquid` | Inline icons |
| `snippets/kiosk-floating-cart.liquid` | Floating cart button on every page except `/pages/checkouts` and `/pages/order-success`; opens the Glozin cart drawer. Add `{% render 'kiosk-floating-cart' %}` before `</body>` in `layout/theme.liquid` |
| `snippets/kiosk-login-guard.liquid` | Not signed in → Shopify customer login, then back to this page |
| `templates/page.kiosk-order-success.json` + `sections/kiosk-order-success.liquid` | Order placed: number, items, total, instruction, print, back to the menu |
| `sections/kiosk-account-guard.liquid` + `templates/customers/register.json` | No customer registration |
| `assets/kiosk-checkout.css` | Styles (colours at the top as CSS variables) |
| `assets/kiosk-checkout.js` | Cart updates, validation, talking to Laravel |

Every section has its texts in **Customize**, and each one can be removed, reordered or
added again (they are limited to page templates).

## Install (on a duplicate of the live theme first)

1. Online Store → Themes → live theme → **Duplicate**. Work on the copy.
2. On the copy → **Edit code**, create each file above with the same name and paste its contents.
3. Online Store → Pages → the checkout page → Theme template: **kiosk-checkout**
   (or create a new page with that template and point the cart button to it).
4. Customize → the page → "Kiosk checkout: payment" → check **App proxy path**
   (default `/apps/kiosk`) and the **Success page**. Upload the two payment images on the
   method blocks.

Orders go through the **kiosk app's App Proxy** (set up in the Laravel step): Shopify signs
each request and adds the signed-in customer's id, and Laravel only accepts customers
registered as kiosks. The kiosk must be signed in with its customer account: anyone who opens the page signed
out is sent to the Shopify customer login and back (not inside the theme editor). No key or secret is stored in the theme.

Until the app and Laravel are running, the page works (cart, validation, change flavour)
but "Place order" shows an error.

## Menu page (collections + pick several)

Files: `templates/page.kiosk-menu.json`, `sections/kiosk-menu.liquid`,
`sections/kiosk-menu-grid.liquid` (internal, fetched by the page), `snippets/kiosk-menu-products.liquid`,
`snippets/kiosk-menu-card.liquid`, `snippets/kiosk-menu-dialog.liquid`, `assets/kiosk-menu.js`,
`assets/kiosk-menu.css` (also needs `kiosk-checkout.css` and `snippets/kiosk-icon.liquid`).

1. Upload the files (snippets first, then assets, then sections, then the template).
2. Pages → Add page (e.g. "Menu"), template **kiosk-menu**.
3. Customize → that page → "Kiosk: menu" → pick the **collections** for the sidebar (in order),
   logo and texts.

How it stays fast: only the first collection's first 24 products are in the page; other
collections and further pages load from `kiosk-menu-grid` (Section Rendering API) when
tapped / scrolled and stay in memory; a product's options load only when it is tapped
(`/products/{handle}.js`); images are lazy-loaded at card size. In the pop-up the customer
ticks several variants (sold-out ones are struck out and can't be ticked), sets each quantity
and adds them all with one `/cart/add.js` request; if stock is short Shopify refuses the whole
request and the pop-up shows why. The floating cart updates itself.

## Success page and receipt printer

1. Pages → Add page → title "Order placed", handle **order-success**, template
   **kiosk-order-success** (the checkout's "Success page" setting points to `/pages/order-success`).
2. The cart is emptied only when Laravel reports the order: `completed` (Shopify order
   created) or `paid` (card money received; the Shopify order follows automatically).
   Never on `failed` / `expired`. The checkout page clears it before redirecting and the
   success page clears it again as a safety net.
3. Printer: SPRT POS88, 80 mm paper, 72 mm print width, USB, ESC/POS, auto-cut. The page
   prints only the receipt, sized 72 mm, through the Windows printer driver (so Arabic
   names print correctly — no code page involved). On the kiosk PC:
   - install the SPRT POS88 Windows driver, set it as the **default printer**, paper size
     **80 mm × receipt (roll)**, margins 0;
   - start the browser in kiosk mode with silent printing:
     `chrome.exe --kiosk --kiosk-printing https://your-store.example.com/pages/product-categories`
   - in Customize → "Kiosk: order placed", tick **Print the receipt automatically** if every
     order should print without pressing the button.

## Flavours and sizes

Flavours / sizes are normal Shopify **variants** (Globo Product Options is no longer used —
uninstall it so its script doesn't load). A product with more than one variant shows a
**Change** button on its line: the dialog offers only combinations that exist and are in
stock, keeps the quantity and the note, and swaps the line (add new variant → remove old).
