# Kiosk checkout — Shopify theme files (Glozin 3.5)

These files replace the old `custom-checkout` page. They only collect the cart, the
customer's name + phone and the payment method; Laravel (`kiosk-api`) does the rest.
API contract: [`../docs/kiosk-checkout-api.md`](../docs/kiosk-checkout-api.md).

## Files

| File | Purpose |
| --- | --- |
| `templates/page.kiosk-checkout.json` | Page template: banner → items → coupon → total → customer → payment |
| `sections/kiosk-checkout-banner.liquid` | "Back to the menu" button, title, subtitle, colours |
| `sections/kiosk-checkout-cart.liquid` | Order lines: quantity −/+, remove, note per item |
| `sections/kiosk-checkout-coupon.liquid` | Coupon box: type the code or scan its barcode / QR; Apply, Remove coupon |
| `sections/kiosk-checkout-summary.liquid` | Order total card (subtotal and each discount when there are any) |
| `sections/kiosk-checkout-customer.liquid` | Name + Egyptian mobile number |
| `sections/kiosk-checkout-payment.liquid` | Payment method blocks, sticky "Place order" bar, Laravel URL |
| `snippets/kiosk-cart-line.liquid` | One order line (+ its variants as JSON for "Change") |
| `snippets/kiosk-variant-dialog.liquid` | "Change flavour / size" dialog |
| `snippets/kiosk-payment-dialogs.liquid` | Processing / card machine / error dialogs |
| `snippets/kiosk-icon.liquid` | Inline icons |
| `snippets/kiosk-floating-cart.liquid` | Floating cart button on every page except `/pages/checkouts` and `/pages/order-success`; opens the Glozin cart drawer. Add `{% render 'kiosk-floating-cart' %}` before `</body>` in `layout/theme.liquid` |
| `snippets/kiosk-login-guard.liquid` | Rendered by every kiosk section; renders `kiosk-role-guard` |
| `snippets/kiosk-role-guard.liquid` | Sends each account to its pages (see "Login and screens per account") |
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
out is sent to the login page (not inside the theme editor). No key or secret is stored in the theme.

Until the app and Laravel are running, the page works (cart, validation, change flavour)
but "Place order" shows an error.

## Coupons and discounts

Shopify decides every discount: the page only sends the cart and the code to Laravel
(`POST /apps/kiosk/checkouts/quote`), which asks Shopify through a Storefront API cart.
Discount codes (amount, percentage, Buy X get Y), automatic discounts and discount apps
(Kite free gift, EGO tiers) all apply, as on the online store. Free-shipping codes and gift
cards don't.

- Each line shows its price after discounts (old price struck out, "FREE" for a free gift)
  and which discount it got; the total card lists the subtotal and each discount; the
  sticky bar shows "You save …".
- One coupon per order: a new code replaces it, **Remove coupon** takes it off. A code that
  can't be used stays out with Shopify's reason ("expired", "doesn't apply to these items"…);
  the order can still be placed without it.
- The coupon survives a page reload, not a new order.
- The success page, the receipts, the SMS, the cashier card and the history show the
  discount; the kitchen screen doesn't show prices.

**USB scanner (Zebra DS22 or any keyboard-mode scanner).** The scanner must type the code
and then **Enter** (its default "keyboard" mode, suffix Enter). The page catches a scan
wherever the focus is (keys under 60 ms apart, at least 4, then Enter), puts back whatever
it typed into another field and applies the code. A QR with a shop link
`https://…/discount/CODE` works too. Untick **Read codes from a USB scanner** in the
section to turn this off.

**Laravel setup (once):**

1. Add these scopes to the kiosk app (Dev Dashboard → new version → Release → approve
   in the store): `unauthenticated_read_product_listings`, `unauthenticated_read_checkouts`,
   `unauthenticated_write_checkouts`. Laravel then makes its own Storefront token once
   (titled "Kiosk checkout") and keeps it; nothing to paste anywhere.
   Instead, a Headless channel *private access token* can go in the server `.env` as
   `SHOPIFY_STOREFRONT_PRIVATE_TOKEN` (never in the theme); it wins when set.
   Without either, the kiosk works at full prices and coupons answer "not available".
2. Add the **`read_discounts`** scope to the kiosk app (usage limits), then reinstall/approve.
3. Discounts that use an app (Kite, EGO) must be active for the Online Store channel.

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

## Login and screens per account

Files: `sections/kiosk-login.liquid` + `templates/page.kiosk-login.json`,
`snippets/kiosk-role-guard.liquid` (styles in `kiosk-staff.css`).

Shopify does the sign-in (works with new customer accounts); Laravel only says what the
signed-in customer is (`/apps/kiosk/session` → `role`). No user or password is stored in Laravel.

| Account | Can open | Anything else |
| --- | --- | --- |
| signed out | the login page | → login page |
| kiosk | every page except cashier, history, kitchen and login | → home |
| cashier | the cashier page and its history page | → cashier page |
| kitchen | the kitchen page | → kitchen page |
| not registered in Laravel | the login page ("This account isn’t set up" + Log out) | → login page |

1. Pages → Add page "Login", handle **login**, template **kiosk-login**. The cashier page must
   have the handle **cashier**, its history page **cashier-history** and the kitchen page
   **kitchen** (or change the paths below).
2. In `layout/theme.liquid`, inside `<head>`, add one line (the only change to a Glozin file
   besides the floating cart):
   `{% render 'kiosk-role-guard' %}`
   Other paths: `{% render 'kiosk-role-guard', login: '/pages/login', cashier: '/pages/cashier', cashier_history: '/pages/cashier-history', kitchen: '/pages/kitchen', home: '/' %}`.
   Without this line only the kiosk pages (menu, checkout, cashier, kitchen, success) are guarded.
3. The cashier and kitchen top bars have **Log out**: it signs out on Shopify and the guard
   brings the screen back to the login page. The kiosk has no Log out button.

The answer is remembered in the browser tab for 10 minutes, so pages don't wait for Laravel
each time (a changed role applies after that, or after signing out and in). If Laravel can't
be reached the page is shown; the guard only picks the page, Laravel still refuses any
request from an account without the right role.

## Cashier and kitchen screens

Files: `sections/kiosk-cashier.liquid` + `templates/page.kiosk-cashier.json`,
`sections/kiosk-cashier-history.liquid` + `templates/page.kiosk-cashier-history.json`,
`sections/kiosk-order-management.liquid` + `templates/page.kiosk-order-management.json`,
`snippets/kiosk-staff-bar.liquid`, `snippets/kiosk-staff-start.liquid`,
`snippets/kiosk-staff-full-screen.liquid`, `assets/kiosk-staff.js`, `assets/kiosk-staff.css`
(also needs `kiosk-checkout.css`, `kiosk-icon` and `kiosk-login-guard`).

1. Upload the files (snippets, assets, sections, then templates).
2. Pages → Add page "Cashier", handle **cashier**, template **kiosk-cashier**; Add page
   "Cashier history", handle **cashier-history**, template **kiosk-cashier-history**; Add page
   "Kitchen", handle **kitchen**, template **kiosk-order-management**.
3. Each screen signs in with its own Shopify customer account, registered in Laravel with
   the role `cashier` or `kitchen` and the same branch as the kiosks
   (`php artisan kiosk:add <id> --role=kitchen --branch="..."`). Another account gets
   "This screen needs the … account".
4. Customize → the page → the section: columns In Progress / Ready on or off, bell, customer
   details, refresh interval, all texts, and "Hide the theme's header and footer".

On opening, the screen shows a **Start** button once: browsers only allow the bell after a
tap (it also asks to show notifications). Then it checks for orders every few seconds.

- **Cashier** — orders to settle, oldest first, with items and the total:
  - a new cash order (badge **Pending**): **Paid order** takes the cash, sends it to the
    kitchen and prints an 80 mm receipt marked **PAID AT CASHIER** (Customize → "Receipt";
    same printer set-up as the success page below, `--kiosk-printing` for no dialog).
    Shopify stays **Pending** until the kitchen completes the order.
    **Cancel order** asks once more, then cancels it on Shopify (restocked).
  - an order the kitchen sent back ("Sent back by the kitchen at …"): cash (badge **Paid at
    cashier**) → **Cancel order** (cancelled + restocked; give the cash back) or **Return to
    kitchen**; card (badge **Paid Visa**) → **Refund (cash)** (cancelled, refunded and
    restocked on Shopify; the cashier pays the customer back from the drawer) or **Return to
    kitchen**. Cancel and refund ask once more. Returned orders go back to **New** and ring again.
  - **History** in the top bar opens the history page.
- **Cashier history** (read only): the branch's closed orders — completed, cancelled and
  refunded — with badges Paid at cashier / Paid Visa / Cancelled / Refunded (cash).
  Date: Last 1h, Today, Yesterday, Last 30 days; Payment: Cash, Visa; Status: Completed,
  Cancelled (refunded orders count as cancelled). Typing an **order number** finds it in any
  date, payment or status of the branch; the filters are ignored while searching.
- **Kitchen:** New → In Progress → Ready → Completed. The top button moves an order forward,
  "Move to …" moves it back, and cards can be dragged between columns — with a mouse
  straight away, on a touch screen **press and hold, then drag** (a normal swipe scrolls).
  **Completed** marks a cash order paid on Shopify and fulfils every order; it can't be moved
  back. Before that, **Send to cashier** (asks once more) takes the order off the board and
  shows it at the cashier. A hidden column's orders show in the column before it.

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
