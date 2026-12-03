/**
 * Kiosk checkout — the Shopify side.
 *
 * <kiosk-cart>              quantity / remove through Shopify's Cart API, re-renders sections
 * <kiosk-coupon>            coupon typed or scanned (USB barcode / QR scanner), Remove coupon
 * <kiosk-summary>           subtotal, one line per discount, total
 * <kiosk-customer-form>     name + Egyptian mobile number
 * <kiosk-checkout-payment>  payment method, "Place order", talks to Laravel (kiosk-api)
 *
 * Prices on the page come from Laravel (POST /checkouts/quote), which asks Shopify's own
 * cart: prices, the coupon, automatic and app discounts. The page shows that and sends the
 * same total back when placing the order; Laravel checks it again.
 *
 * Nothing is paid or created on Shopify from the browser. The page sends the cart to
 * the store's App Proxy (/apps/kiosk/...). Shopify forwards it to Laravel with an HMAC
 * signature and the signed-in customer's id; Laravel verifies both, prices the cart
 * from Shopify, charges the card machine (card) and creates the Shopify order.
 * No key or secret exists in this file or the page. Contract: kiosk-api/docs/kiosk-checkout-api.md
 *
 * The file can be included by several sections; it only runs once.
 */
(() => {
  if (window.KioskCheckout) return;

  const REQUEST_TIMEOUT_MS = 20000;
  const POLL_INTERVAL_MS = 3000;
  const POLL_GRACE_MS = 20000; // keep asking a little after expires_at: the machine may answer late
  const SUBMIT_RETRIES = 2; // same idempotency key, so a retry never creates a second order
  const FALLBACK_PAYMENT_WINDOW_MS = 120000;

  const shopRoot = (window.Shopify && window.Shopify.routes && window.Shopify.routes.root) || '/';

  /* ------------------------------------------------------------------ */
  /* Shared state                                                        */
  /* ------------------------------------------------------------------ */

  /** Notes typed per cart line, kept across section re-renders. Key = Shopify line key. */
  const lineNotes = new Map();

  const store = {
    state: {
      cart: { itemCount: 0, totalCents: 0, totalText: '', busy: false },
      // Laravel's prices. code: the coupon in use; message: why a coupon was refused.
      pricing: { loading: false, quote: null, code: null, message: '', failed: false },
      customer: { name: '', phone: '', nameValid: false, phoneValid: false },
      method: null,
    },
    listeners: new Set(),
    update(key, value) {
      const isObject = value !== null && typeof value === 'object';
      this.state = { ...this.state, [key]: isObject ? { ...this.state[key], ...value } : value };
      this.listeners.forEach((listener) => listener(this.state));
    },
    subscribe(listener) {
      this.listeners.add(listener);
      listener(this.state);
      return () => this.listeners.delete(listener);
    },
  };

  window.KioskCheckout = { store, lineNotes };

  /* ------------------------------------------------------------------ */
  /* Helpers                                                             */
  /* ------------------------------------------------------------------ */

  const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

  /** Arabic-Indic and Persian digits → 0-9 (the on-screen keyboard may switch language). */
  const toLatinDigits = (value) =>
    String(value)
      .replace(/[٠-٩]/g, (d) => String(d.charCodeAt(0) - 0x0660))
      .replace(/[۰-۹]/g, (d) => String(d.charCodeAt(0) - 0x06f0));

  /** Same rule as before: 11 digits, starts with 01, operator digit 0/1/2/5. Laravel re-checks. */
  function checkPhone(phone) {
    if (!phone) return 'empty';
    if (phone.length !== 11) return 'length';
    if (!phone.startsWith('01')) return 'prefix';
    if (!['0', '1', '2', '5'].includes(phone.charAt(2))) return 'operator';
    return 'ok';
  }

  function uuid() {
    if (window.crypto && typeof window.crypto.randomUUID === 'function') return window.crypto.randomUUID();
    const bytes = window.crypto.getRandomValues(new Uint8Array(16));
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = [...bytes].map((b) => b.toString(16).padStart(2, '0')).join('');
    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
  }

  async function fetchWithTimeout(url, options = {}, timeout = REQUEST_TIMEOUT_MS) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeout);
    try {
      return await fetch(url, { ...options, signal: controller.signal });
    } finally {
      clearTimeout(timer);
    }
  }

  /** Shopify Ajax Cart API. Throws an Error with .network or .status on failure. */
  async function cartRequest(path, body) {
    let response;
    try {
      response = await fetchWithTimeout(`${shopRoot}${path}`, {
        method: body ? 'POST' : 'GET',
        headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
        body: body ? JSON.stringify(body) : undefined,
      });
    } catch (networkError) {
      const error = new Error('network');
      error.network = true;
      throw error;
    }

    const data = await response.json().catch(() => null);
    if (!response.ok) {
      const error = new Error((data && (data.description || data.message)) || 'Cart error');
      error.status = response.status;
      throw error;
    }
    return data;
  }

  /** Swaps each section's content with the HTML Shopify returned. False if anything is missing. */
  function renderSections(targets, sections) {
    if (!sections) return false;
    const parser = new DOMParser();

    for (const target of targets) {
      const id = target.dataset.sectionId;
      const html = sections[id];
      if (!html) return false;

      const fresh = parser
        .parseFromString(html, 'text/html')
        .querySelector(`[data-section-id="${CSS.escape(id)}"]`);
      if (!fresh) return false;

      for (const { name, value } of [...fresh.attributes]) target.setAttribute(name, value);
      target.innerHTML = fresh.innerHTML;
    }
    return true;
  }

  /** Formats piastres with the shop's money format, e.g. "{{amount_no_decimals}} EGP". */
  function formatMoney(cents, format) {
    const value = Number(cents) / 100;
    const number = (decimals, thousands, decimal) => {
      const [whole, fraction] = value.toFixed(decimals).split('.');
      const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, thousands);
      return fraction ? `${grouped}${decimal}${fraction}` : grouped;
    };
    return (format || '{{amount}}').replace(/\{\{\s*(\w+)\s*\}\}/, (match, key) => {
      switch (key) {
        case 'amount_no_decimals':
          return number(0, ',', '.');
        case 'amount_with_comma_separator':
          return number(2, '.', ',');
        case 'amount_no_decimals_with_comma_separator':
          return number(0, '.', ',');
        case 'amount_with_apostrophe_separator':
          return number(2, "'", '.');
        default:
          return number(2, ',', '.');
      }
    });
  }

  /* ------------------------------------------------------------------ */
  /* Prices from Laravel (Shopify's prices and discounts)                */
  /* ------------------------------------------------------------------ */

  const COUPON_STORAGE_KEY = 'kiosk-coupon';
  const COUPON_PROBLEMS = ['coupon_not_applicable', 'coupon_used_up', 'coupon_already_used', 'coupons_unavailable'];

  /** "save10", " SAVE10 " or a scanned shop link ".../discount/SAVE10?redirect=/" → "SAVE10". Laravel re-checks. */
  function normalizeCoupon(value) {
    let code = String(value || '').trim();
    const link = code.match(/\/discount\/([^/?#]+)/i);
    if (link) {
      try {
        code = decodeURIComponent(link[1]);
      } catch (error) {
        code = link[1];
      }
    }
    return code.replace(/[\u0000-\u001f\u007f]/g, '').trim().toUpperCase();
  }

  function proxyPath() {
    const element = document.querySelector('kiosk-checkout-payment[data-proxy-path], kiosk-coupon[data-proxy-path]');
    return `/${((element && element.dataset.proxyPath) || '/apps/kiosk').replace(/^\/+|\/+$/g, '')}`;
  }

  /** Same-origin call to Laravel through the App Proxy. Never throws. */
  async function proxyRequest(method, path, body) {
    try {
      const response = await fetchWithTimeout(`${proxyPath()}${path}`, {
        method,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', 'Content-Type': 'application/json' },
        body: body ? JSON.stringify(body) : undefined,
      });
      const data = await response.json().catch(() => null);
      return { ok: response.ok, status: response.status, data };
    } catch (error) {
      return { ok: false, status: 0, network: true, data: null };
    }
  }

  /** The live cart's lines, as Laravel wants them. */
  function cartLines(cart) {
    return (cart.items || []).map((item) => ({
      variant_id: item.variant_id,
      quantity: item.quantity,
      properties: item.properties || {},
      note: (lineNotes.get(item.key) || '').trim() || null,
    }));
  }

  /**
   * The code already on the Shopify cart (typed in the theme's side cart / drawer).
   * cart.js lists it in discount_codes; older answers only in cart_level_discount_applications.
   */
  function cartCoupon(cart) {
    const codes = (cart.discount_codes || []).filter((entry) => entry && entry.code);
    const usable = codes.find((entry) => entry.applicable !== false) || codes[0];
    if (usable) return normalizeCoupon(usable.code);
    const application = (cart.cart_level_discount_applications || []).find((entry) => entry.type === 'discount_code');
    return application ? normalizeCoupon(application.title) : null;
  }

  /** Keeps the Shopify cart (and so the side cart) on the same coupon as this page. */
  function setCartCoupon(code) {
    return cartRequest('cart/update.js', { discount: code || '' }).catch(() => {});
  }

  const pricing = {
    request: 0,
    timer: null,
    // A side-cart code that Laravel refused: not picked up again on every refresh.
    refusedCartCode: null,

    savedCode() {
      try {
        return window.sessionStorage.getItem(COUPON_STORAGE_KEY) || null;
      } catch (error) {
        return null;
      }
    },

    /** The coupon survives a page reload (e.g. after "prices changed"), not a new order. */
    remember(code) {
      try {
        if (code) window.sessionStorage.setItem(COUPON_STORAGE_KEY, code);
        else window.sessionStorage.removeItem(COUPON_STORAGE_KEY);
      } catch (error) {
        // Private mode: the coupon is simply not kept across reloads.
      }
    },

    /** Re-price soon (cart changed). Place order waits until the new prices are in. */
    schedule(delay = 200) {
      clearTimeout(this.timer);
      store.update('pricing', { loading: true });
      this.timer = setTimeout(() => this.refresh(), delay);
    },

    async removeCoupon() {
      this.remember(null);
      store.update('pricing', { code: null, message: '' });
      await setCartCoupon('');
      return this.refresh();
    },

    /**
     * Asks Laravel for the prices, with the coupon in use or a new one to try.
     * Resolves with { applied, message } for the coupon box.
     */
    async refresh({ tryCode = null } = {}) {
      clearTimeout(this.timer);
      const request = ++this.request;
      let code = tryCode || store.state.pricing.code;
      store.update('pricing', { loading: true });

      let cart;
      try {
        cart = await cartRequest('cart.js');
      } catch (error) {
        if (request === this.request) store.update('pricing', { loading: false, failed: true });
        return { applied: false, message: '' };
      }
      if (request !== this.request) return { stale: true };

      // A coupon typed in the side cart before coming here counts as this page's coupon.
      const onCart = cartCoupon(cart);
      let fromCart = false;
      if (!code && onCart && onCart !== this.refusedCartCode) {
        code = onCart;
        fromCart = true;
      }

      if (!cart.items || cart.items.length === 0) {
        store.update('pricing', { loading: false, quote: null, failed: false });
        return { applied: false, message: '' };
      }

      const result = await proxyRequest('POST', '/checkouts/quote', { lines: cartLines(cart), discount_code: code || null });
      if (request !== this.request) return { stale: true };

      const body = result.data || {};

      if (result.ok && body.data) {
        const quote = body.data;
        const coupon = quote.coupon;
        const applied = Boolean(coupon && coupon.applied);
        const newCode = applied ? coupon.code : tryCode ? store.state.pricing.code : null;
        const message = coupon && !coupon.applied ? coupon.message || '' : '';
        if (fromCart && !applied) this.refusedCartCode = onCart;
        if (applied && onCart !== coupon.code) setCartCoupon(coupon.code);

        // A refused new code keeps the coupon already in use (re-priced with it next time).
        this.remember(newCode);
        store.update('pricing', { loading: false, failed: false, quote, code: newCode, message });
        store.update('cart', { totalCents: quote.total.amount, totalText: quote.total.formatted });
        if (tryCode && !applied && store.state.pricing.code) this.schedule(0);
        return { applied, message };
      }

      // 429 (too many tries) or 409 (coupons off): the message is for the coupon box.
      if (code && (result.status === 429 || COUPON_PROBLEMS.includes(body.code))) {
        if (fromCart) this.refusedCartCode = onCart;
        if (!tryCode) this.remember(null);
        store.update('pricing', { loading: false, code: tryCode ? store.state.pricing.code : null, message: body.message || '' });
        if (!tryCode) this.schedule(0);
        return { applied: false, message: body.message || '' };
      }

      store.update('pricing', { loading: false, failed: true });
      return { applied: false, message: result.network ? '' : body.message || '' };
    },
  };

  document.addEventListener('kiosk:cart-updated', () => pricing.schedule());

  window.KioskCheckout.pricing = pricing;

  /* ------------------------------------------------------------------ */
  /* Change flavour / size dialog                                        */
  /* ------------------------------------------------------------------ */

  /**
   * Lets the customer switch a cart line to another variant of the same product.
   * A value is offered only if, with the other current choices, it makes a variant
   * that exists and is in stock (same as the product page).
   */
  class VariantPicker {
    constructor(dialog, onSave) {
      this.dialog = dialog;
      this.onSave = onSave;
      this.saving = false;

      this.mediaEl = dialog.querySelector('[data-kiosk-variant-media]');
      this.titleEl = dialog.querySelector('[data-kiosk-variant-title]');
      this.priceEl = dialog.querySelector('[data-kiosk-variant-price]');
      this.optionsEl = dialog.querySelector('[data-kiosk-variant-options]');
      this.errorEl = dialog.querySelector('[data-kiosk-variant-error]');
      this.saveButton = dialog.querySelector('[data-kiosk-variant-save]');

      dialog.querySelectorAll('[data-kiosk-variant-close]').forEach((button) =>
        button.addEventListener('click', () => this.close())
      );
      dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        this.close();
      });
      this.saveButton.addEventListener('click', () => this.save());
      this.optionsEl.addEventListener('click', (event) => {
        const pill = event.target.closest('[data-option-index]');
        if (pill && !pill.disabled) this.pick(Number(pill.dataset.optionIndex), pill.dataset.value);
      });
    }

    open({ data, lineKey, variantId, quantity, returnFocus }) {
      this.data = data;
      this.lineKey = lineKey;
      this.quantity = quantity;
      this.returnFocus = returnFocus;
      this.current = data.variants.find((variant) => variant.id === variantId) || data.variants[0];
      this.selected = [...this.current.options];
      this.values = data.options.map((name, index) => [
        ...new Set(data.variants.map((variant) => variant.options[index])),
      ]);

      this.showError('');
      this.setSaving(false);
      this.render();
      if (!this.dialog.open) this.dialog.showModal();
      this.optionsEl.querySelector('[aria-pressed="true"]:not(:disabled)')?.focus();
    }

    close() {
      if (this.saving) return;
      if (this.dialog.open) this.dialog.close();
      if (this.returnFocus && this.returnFocus.isConnected) this.returnFocus.focus();
    }

    variantFor(selection) {
      return this.data.variants.find((variant) =>
        variant.options.every((value, index) => value === selection[index])
      );
    }

    isPickable(index, value) {
      const selection = [...this.selected];
      selection[index] = value;
      const variant = this.variantFor(selection);
      return Boolean(variant && variant.available);
    }

    pick(index, value) {
      this.selected[index] = value;
      const exact = this.variantFor(this.selected);
      if (!exact || !exact.available) {
        // Keep the value just picked and as many of the other choices as possible.
        const best = this.data.variants
          .filter((variant) => variant.available && variant.options[index] === value)
          .sort((a, b) => this.matches(b) - this.matches(a))[0];
        if (best) this.selected = [...best.options];
      }
      this.showError('');
      this.render();
      this.optionsEl
        .querySelector(`[data-option-index="${index}"][data-value="${CSS.escape(value)}"]`)
        ?.focus();
    }

    matches(variant) {
      return variant.options.filter((value, index) => value === this.selected[index]).length;
    }

    render() {
      const variant = this.variantFor(this.selected);
      const format = this.dialog.dataset.moneyFormat;
      const image = (variant && variant.image) || this.data.image;

      this.titleEl.textContent = this.data.title;
      this.priceEl.textContent = variant ? formatMoney(variant.price, format) : '';
      this.mediaEl.replaceChildren();
      if (image) {
        const img = document.createElement('img');
        img.src = image;
        img.alt = '';
        img.width = 120;
        img.height = 120;
        this.mediaEl.append(img);
      }

      this.optionsEl.replaceChildren(
        ...this.data.options.map((name, index) => this.renderOption(name, index))
      );

      const canSave = Boolean(variant && variant.available && variant.id !== this.current.id);
      this.saveButton.disabled = !canSave || this.saving;
      this.saveButton.textContent = this.saving
        ? this.dialog.dataset.labelUpdating
        : variant
          ? `${this.dialog.dataset.labelUpdate} · ${formatMoney(variant.price * this.quantity, format)}`
          : this.dialog.dataset.labelUpdate;
    }

    renderOption(name, index) {
      const fieldset = document.createElement('fieldset');
      fieldset.className = 'kiosk-variant__option';

      const legend = document.createElement('legend');
      legend.className = 'kiosk-variant__legend';
      const chosen = document.createElement('span');
      chosen.textContent = this.selected[index];
      legend.append(`${name}: `, chosen);

      const grid = document.createElement('div');
      grid.className = 'kiosk-variant__values';

      this.values[index].forEach((value) => {
        const pickable = this.isPickable(index, value);
        const pill = document.createElement('button');
        pill.type = 'button';
        pill.className = 'kiosk-pill';
        pill.dataset.optionIndex = String(index);
        pill.dataset.value = value;
        pill.setAttribute('aria-pressed', String(this.selected[index] === value));
        pill.disabled = !pickable;

        const label = document.createElement('span');
        label.className = 'kiosk-pill__label';
        label.textContent = value;
        pill.append(label);

        if (!pickable) {
          const note = document.createElement('span');
          note.className = 'kiosk-pill__note';
          note.textContent = this.dialog.dataset.labelSoldOut;
          pill.append(note);
        }
        grid.append(pill);
      });

      fieldset.append(legend, grid);
      return fieldset;
    }

    async save() {
      const variant = this.variantFor(this.selected);
      if (this.saving || !variant || !variant.available || variant.id === this.current.id) return;

      this.setSaving(true);
      this.showError('');
      try {
        await this.onSave({ lineKey: this.lineKey, variantId: variant.id, quantity: this.quantity });
        this.setSaving(false);
        if (this.dialog.open) this.dialog.close();
      } catch (error) {
        this.setSaving(false);
        this.showError(
          error.network ? 'Connection problem. Please try again.' : error.message || this.dialog.dataset.msgError
        );
      }
    }

    setSaving(saving) {
      this.saving = saving;
      this.dialog.classList.toggle('is-busy', saving);
      if (this.data) this.render();
    }

    showError(message) {
      this.errorEl.textContent = message;
      this.errorEl.hidden = !message;
    }
  }

  /* ------------------------------------------------------------------ */
  /* <kiosk-cart>                                                        */
  /* ------------------------------------------------------------------ */

  class KioskCart extends HTMLElement {
    connectedCallback() {
      if (this.initialised) return;
      this.initialised = true;

      this.addEventListener('click', (event) => this.onClick(event));
      this.addEventListener('input', (event) => this.onInput(event));
      this.restoreNotes();
      this.publish();

      store.subscribe((state) => this.showDiscounts(state.pricing.quote));
      store.update('pricing', { code: pricing.savedCode() });
      if (store.state.cart.itemCount > 0) pricing.schedule(0);
    }

    /**
     * Shopify's discount per line: the old price struck out, the new one (or "FREE"),
     * and which discount it was. Lines and quote lines are in the same (cart) order.
     */
    showDiscounts(quote) {
      const lines = [...this.querySelectorAll('[data-line-key]')];
      const quoted = (quote && quote.lines) || [];
      const matches =
        quoted.length === lines.length &&
        lines.every(
          (line, index) =>
            Number(line.dataset.variantId) === quoted[index].variant_id &&
            Number(line.dataset.quantity) === quoted[index].quantity
        );

      lines.forEach((line, index) => {
        const was = line.querySelector('[data-kiosk-line-was]');
        const total = line.querySelector('[data-kiosk-line-total]');
        const deal = line.querySelector('[data-kiosk-line-deal]');
        const priced = matches ? quoted[index] : null;
        const discounted = Boolean(priced && priced.discount.amount > 0);

        line.classList.toggle('has-discount', discounted);
        if (total) {
          if (!total.dataset.original) total.dataset.original = total.textContent;
          total.textContent = !priced
            ? total.dataset.original
            : priced.final_total.amount === 0
              ? this.dataset.freeLabel || priced.final_total.formatted
              : priced.final_total.formatted;
        }
        if (was) {
          was.hidden = !discounted;
          was.textContent = discounted ? priced.line_total.formatted : '';
        }
        if (deal) {
          deal.hidden = !discounted;
          deal.textContent = discounted ? priced.discounts.map((d) => d.label).join(' · ') : '';
        }
      });
    }

    publish() {
      store.update('cart', {
        itemCount: Number(this.dataset.itemCount) || 0,
        totalCents: Number(this.dataset.totalCents) || 0,
        totalText: this.dataset.totalText || '',
      });
    }

    onInput(event) {
      const input = event.target.closest('[data-kiosk-line-note]');
      if (!input) return;
      const line = input.closest('[data-line-key]');
      if (line) lineNotes.set(line.dataset.lineKey, input.value);
    }

    onClick(event) {
      const changeButton = event.target.closest('[data-kiosk-change]');
      if (changeButton) {
        this.openVariantPicker(changeButton);
        return;
      }

      const qtyButton = event.target.closest('[data-kiosk-qty]');
      const removeButton = event.target.closest('[data-kiosk-remove]');
      const button = qtyButton || removeButton;
      if (!button || button.disabled) return;

      const line = button.closest('[data-line-key]');
      if (!line) return;

      const current = Number(line.dataset.quantity) || 1;
      const quantity = removeButton ? 0 : Math.max(1, current + Number(qtyButton.dataset.kioskQty));
      if (quantity === current) return;

      const focusSelector = qtyButton ? `[data-kiosk-qty="${qtyButton.dataset.kioskQty}"]` : null;
      this.changeLine(line.dataset.lineKey, quantity, focusSelector);
    }

    async changeLine(key, quantity, focusSelector) {
      if (store.state.cart.busy) return;
      this.setBusy(true);
      this.showError('');

      const targets = [...document.querySelectorAll('[data-kiosk-rerender][data-section-id]')];

      try {
        const data = await cartRequest('cart/change.js', {
          id: key,
          quantity,
          sections: targets.map((target) => target.dataset.sectionId),
          sections_url: window.location.pathname,
        });

        if (quantity === 0) lineNotes.delete(key);

        if (!renderSections(targets, data.sections)) {
          window.location.reload();
          return;
        }

        this.restoreNotes();
        this.publish();
        this.showDiscounts(null);
        this.restoreFocus(key, focusSelector);
        document.dispatchEvent(new CustomEvent('kiosk:cart-updated', { detail: { cart: data } }));
      } catch (error) {
        this.showError(
          error.network
            ? 'Connection problem. Please try again.'
            : error.message || 'This item could not be updated. Please try again.'
        );
      } finally {
        this.setBusy(false);
      }
    }

    openVariantPicker(button) {
      if (store.state.cart.busy) return;
      const line = button.closest('[data-line-key]');
      const json = line && line.querySelector('[data-kiosk-variant-data]');
      const dialog = document.querySelector('[data-kiosk-variant-dialog]');
      if (!json || !dialog) return;

      let data;
      try {
        data = JSON.parse(json.textContent);
      } catch (error) {
        console.error('[kiosk-checkout] bad variant data', error);
        return;
      }

      if (!this.variantPicker) {
        this.variantPicker = new VariantPicker(dialog, (change) => this.replaceVariant(change));
      }
      this.variantPicker.open({
        data,
        lineKey: line.dataset.lineKey,
        variantId: Number(line.dataset.variantId),
        quantity: Number(line.dataset.quantity) || 1,
        returnFocus: button,
      });
    }

    /**
     * Swaps a line to another variant with the same quantity: add the new variant
     * first (Shopify refuses it if there isn't enough stock, and the old line stays),
     * then remove the old line and re-render. Throws so the dialog can show the error.
     */
    async replaceVariant({ lineKey, variantId, quantity }) {
      if (store.state.cart.busy) throw new Error('');
      this.setBusy(true);
      this.showError('');

      const targets = [...document.querySelectorAll('[data-kiosk-rerender][data-section-id]')];

      try {
        await cartRequest('cart/add.js', { items: [{ id: variantId, quantity }] });

        let data;
        try {
          data = await cartRequest('cart/change.js', {
            id: lineKey,
            quantity: 0,
            sections: targets.map((target) => target.dataset.sectionId),
            sections_url: window.location.pathname,
          });
        } catch (error) {
          // The new variant is in the cart but the old line is still there: show the real cart.
          window.location.reload();
          return;
        }

        const note = lineNotes.get(lineKey);
        lineNotes.delete(lineKey);
        const newLine = (data.items || []).find((item) => item.variant_id === variantId);
        if (newLine && note && !lineNotes.get(newLine.key)) lineNotes.set(newLine.key, note);

        if (!renderSections(targets, data.sections)) {
          window.location.reload();
          return;
        }

        this.restoreNotes();
        this.publish();
        this.showDiscounts(null);
        if (newLine) {
          this.querySelector(`[data-line-key="${CSS.escape(newLine.key)}"] [data-kiosk-change]`)?.focus();
          if (this.variantPicker) this.variantPicker.returnFocus = null;
        }
        document.dispatchEvent(new CustomEvent('kiosk:cart-updated', { detail: { cart: data } }));
      } finally {
        this.setBusy(false);
      }
    }

    restoreNotes() {
      this.querySelectorAll('[data-line-key]').forEach((line) => {
        const input = line.querySelector('[data-kiosk-line-note]');
        if (input) input.value = lineNotes.get(line.dataset.lineKey) || '';
      });
    }

    restoreFocus(key, selector) {
      const line = this.querySelector(`[data-line-key="${CSS.escape(key)}"]`);
      const target = (line && selector && line.querySelector(selector)) || null;
      if (target && !target.disabled) {
        target.focus();
      } else if (line) {
        line.querySelector('[data-kiosk-qty="1"]')?.focus();
      }
    }

    setBusy(busy) {
      this.classList.toggle('is-busy', busy);
      this.setAttribute('aria-busy', String(busy));
      store.update('cart', { busy });
    }

    showError(message) {
      const box = this.querySelector('[data-kiosk-cart-error]');
      if (!box) return;
      box.textContent = message;
      box.hidden = !message;
    }
  }

  /* ------------------------------------------------------------------ */
  /* <kiosk-summary> — subtotal, discounts, total                        */
  /* ------------------------------------------------------------------ */

  class KioskSummary extends HTMLElement {
    connectedCallback() {
      this.unsubscribe = store.subscribe((state) => this.render(state.pricing.quote));
    }

    disconnectedCallback() {
      if (this.unsubscribe) this.unsubscribe();
    }

    render(quote) {
      const rows = this.querySelector('[data-kiosk-summary-rows]');
      const total = this.querySelector('[data-kiosk-summary-total]');
      if (!quote) return;

      if (total) total.textContent = quote.total.formatted;
      if (!rows) return;

      const hasDiscounts = quote.discounts.length > 0;
      rows.hidden = !hasDiscounts;
      if (!hasDiscounts) return;

      this.querySelector('[data-kiosk-summary-subtotal]').textContent = quote.subtotal.formatted;
      this.querySelector('[data-kiosk-summary-discounts]').replaceChildren(
        ...quote.discounts.map((discount) => {
          const row = document.createElement('div');
          row.className = 'kiosk-summary__row kiosk-summary__row--discount';
          const label = document.createElement('span');
          label.textContent = discount.label;
          const amount = document.createElement('span');
          amount.textContent = `−${discount.amount.formatted}`;
          row.append(label, amount);
          return row;
        })
      );
    }
  }

  /* ------------------------------------------------------------------ */
  /* <kiosk-coupon> — typed or scanned coupon                            */
  /* ------------------------------------------------------------------ */

  /**
   * A USB barcode / QR scanner works as a keyboard: it types the code very fast and
   * presses Enter. Keys less than SCAN_GAP_MS apart, at least SCAN_MIN_LENGTH of them,
   * ending with Enter, are a scan, wherever the focus is. If the focus was in another
   * field (name, phone, a note), what the scanner typed there is taken back out.
   * A person on the touch keyboard is far slower, so typing is never mistaken for a scan.
   */
  const SCAN_GAP_MS = 60;
  const SCAN_MIN_LENGTH = 4;

  function listenForScanner(onScan) {
    let buffer = '';
    let lastKeyAt = 0;
    let field = null;
    let valueBefore = null;

    document.addEventListener(
      'keydown',
      (event) => {
        if (event.ctrlKey || event.altKey || event.metaKey) return;
        const now = performance.now();
        const fast = now - lastKeyAt < SCAN_GAP_MS;
        lastKeyAt = now;

        if (event.key === 'Enter') {
          const scanned = buffer;
          const target = field;
          const before = valueBefore;
          buffer = '';
          field = null;
          if (!fast || scanned.length < SCAN_MIN_LENGTH) return;

          event.preventDefault();
          event.stopPropagation();
          if (target && before !== null && !target.matches('[data-kiosk-coupon-input]')) {
            target.value = before;
            target.dispatchEvent(new Event('input', { bubbles: true }));
          }
          onScan(scanned);
          return;
        }

        if (event.key.length !== 1) {
          buffer = '';
          return;
        }

        if (!fast) {
          // First key of what may be a scan: remember the field as it was.
          buffer = '';
          const target = event.target;
          field = target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA') ? target : null;
          valueBefore = field ? field.value : null;
        }
        buffer += event.key;
      },
      true
    );
  }

  class KioskCoupon extends HTMLElement {
    connectedCallback() {
      if (this.initialised) return;
      this.initialised = true;

      this.form = this.querySelector('[data-kiosk-coupon-form]');
      this.input = this.querySelector('[data-kiosk-coupon-input]');
      this.applyButton = this.querySelector('[data-kiosk-coupon-apply]');
      this.appliedBox = this.querySelector('[data-kiosk-coupon-applied]');
      this.messageEl = this.querySelector('[data-kiosk-coupon-message]');
      this.noteEl = this.querySelector('[data-kiosk-coupon-note]');
      this.checking = false;

      this.form?.addEventListener('submit', (event) => {
        event.preventDefault();
        this.apply(this.input.value);
      });
      this.input?.addEventListener('input', () => {
        this.localMessage = '';
        this.render(store.state);
      });
      this.querySelector('[data-kiosk-coupon-remove]')?.addEventListener('click', () => this.remove());

      if (this.dataset.scanner === 'true' && !window.__kioskScanner) {
        window.__kioskScanner = true;
        listenForScanner((code) => this.apply(code));
      }

      store.subscribe((state) => this.render(state));
    }

    async apply(raw) {
      const code = normalizeCoupon(raw);
      if (!code || this.checking || store.state.cart.itemCount < 1) return;

      this.checking = true;
      this.localMessage = '';
      if (this.input) this.input.value = code;
      this.render(store.state);

      const result = await pricing.refresh({ tryCode: code });

      this.checking = false;
      if (result.stale) {
        this.render(store.state);
        return;
      }
      if (result.applied) {
        if (this.input) this.input.value = '';
      } else {
        this.localMessage = result.message || this.dataset.msgConnection || '';
      }
      this.render(store.state);
    }

    async remove() {
      this.localMessage = '';
      await pricing.removeCoupon();
      this.render(store.state);
      this.input?.focus();
    }

    render(state) {
      this.hidden = state.cart.itemCount < 1;
      const { code, quote, message } = state.pricing;
      const applied = Boolean(code && quote && quote.coupon && quote.coupon.applied && quote.coupon.code === code);

      if (this.form) this.form.hidden = applied;
      if (this.appliedBox) this.appliedBox.hidden = !applied;
      if (this.noteEl) this.noteEl.hidden = !applied;
      this.classList.toggle('is-applied', applied);

      if (applied) {
        const discount = quote.discounts.find((d) => d.code === code);
        this.querySelector('[data-kiosk-coupon-code]').textContent = code;
        this.querySelector('[data-kiosk-coupon-saving]').textContent = discount
          ? (this.dataset.msgSaving || '').replace('[amount]', discount.amount.formatted)
          : '';
      }

      // The reason a coupon was refused: from this box's last try, or from re-pricing
      // (e.g. the cart changed and the coupon no longer applies).
      const shown = this.localMessage || (!applied ? message : '');
      if (this.messageEl) {
        this.messageEl.textContent = shown;
        this.messageEl.hidden = !shown;
      }
      this.classList.toggle('has-error', Boolean(shown));

      if (this.applyButton) {
        const empty = !this.input || !this.input.value.trim();
        this.applyButton.disabled = this.checking || empty;
        this.applyButton.textContent = this.checking ? this.dataset.labelChecking : this.dataset.labelApply;
      }
    }
  }

  /* ------------------------------------------------------------------ */
  /* <kiosk-customer-form>                                               */
  /* ------------------------------------------------------------------ */

  class KioskCustomerForm extends HTMLElement {
    connectedCallback() {
      if (this.initialised) return;
      this.initialised = true;

      this.nameInput = this.querySelector('[data-kiosk-name]');
      this.phoneInput = this.querySelector('[data-kiosk-phone]');
      this.nameMessage = this.querySelector('[data-kiosk-name-message]');
      this.phoneMessage = this.querySelector('[data-kiosk-phone-message]');
      this.touched = { name: false, phone: false };
      if (!this.nameInput || !this.phoneInput) return;

      this.nameInput.addEventListener('input', () => this.validate());
      this.nameInput.addEventListener('blur', () => {
        this.touched.name = true;
        this.validate();
      });
      this.phoneInput.addEventListener('input', () => {
        const clean = toLatinDigits(this.phoneInput.value).replace(/\D/g, '').slice(0, 11);
        if (clean !== this.phoneInput.value) this.phoneInput.value = clean;
        this.touched.phone = true;
        this.validate();
      });

      document.addEventListener('kiosk:field-errors', (event) => this.showServerErrors(event.detail || {}));
      this.validate();
    }

    validate() {
      const name = this.nameInput.value.trim().replace(/\s+/g, ' ');
      const phone = this.phoneInput.value;
      const nameValid = name.length >= 2;
      const phoneCheck = checkPhone(phone);
      const phoneValid = phoneCheck === 'ok';

      this.setMessage(
        this.nameInput,
        this.nameMessage,
        this.touched.name && !nameValid ? this.dataset.msgNameRequired : '',
        this.touched.name ? nameValid : null
      );

      const phoneMessages = {
        empty: '',
        length: this.dataset.msgPhoneLength,
        prefix: this.dataset.msgPhonePrefix,
        operator: this.dataset.msgPhoneOperator,
        ok: this.dataset.msgPhoneOk,
      };
      this.setMessage(
        this.phoneInput,
        this.phoneMessage,
        phoneMessages[phoneCheck],
        phoneCheck === 'empty' ? null : phoneValid
      );

      store.update('customer', { name, phone, nameValid, phoneValid });
    }

    /** valid: true / false / null (neutral). */
    setMessage(input, messageEl, message, valid) {
      input.classList.toggle('is-valid', valid === true);
      input.classList.toggle('is-invalid', valid === false);
      input.setAttribute('aria-invalid', String(valid === false));
      if (!messageEl) return;
      messageEl.textContent = message || '';
      messageEl.classList.toggle('is-valid', valid === true);
    }

    /** Errors Laravel returned (422) for the name or phone. */
    showServerErrors(errors) {
      if (errors.name) this.setMessage(this.nameInput, this.nameMessage, errors.name, false);
      if (errors.phone) this.setMessage(this.phoneInput, this.phoneMessage, errors.phone, false);
      const first = errors.name ? this.nameInput : errors.phone ? this.phoneInput : null;
      if (first) {
        store.update('customer', errors.name ? { nameValid: false } : { phoneValid: false });
        first.scrollIntoView({ block: 'center', behavior: 'smooth' });
        first.focus({ preventScroll: true });
      }
    }
  }

  /* ------------------------------------------------------------------ */
  /* <kiosk-checkout-payment>                                            */
  /* ------------------------------------------------------------------ */

  class KioskCheckoutPayment extends HTMLElement {
    connectedCallback() {
      if (this.initialised) return;
      this.initialised = true;

      this.ready = this.dataset.ready === 'true';
      // Same-origin App Proxy path, e.g. "/apps/kiosk" (merchants can rename it in Shopify).
      this.proxyPath = `/${(this.dataset.proxyPath || '/apps/kiosk').replace(/^\/+|\/+$/g, '')}`;
      this.busy = false;

      this.placeButton = this.querySelector('[data-kiosk-place]');
      this.missingEl = this.querySelector('[data-kiosk-missing]');
      this.totalEl = this.querySelector('[data-kiosk-total]');
      this.countEl = this.querySelector('[data-kiosk-item-count]');
      this.savingEl = this.querySelector('[data-kiosk-saving]');
      this.methodButtons = [...this.querySelectorAll('[data-kiosk-method]')];
      this.dialogs = {
        processing: this.querySelector('[data-kiosk-dialog="processing"]'),
        terminal: this.querySelector('[data-kiosk-dialog="terminal"]'),
        error: this.querySelector('[data-kiosk-dialog="error"]'),
      };

      this.methodButtons.forEach((button) =>
        button.addEventListener('click', () => store.update('method', button.dataset.kioskMethod))
      );
      this.placeButton?.addEventListener('click', () => this.placeOrder(store.state.method));

      // The customer must not dismiss "processing" / "card machine" with Escape.
      ['processing', 'terminal'].forEach((name) =>
        this.dialogs[name]?.addEventListener('cancel', (event) => event.preventDefault())
      );
      this.dialogs.error?.addEventListener('cancel', (event) => {
        event.preventDefault();
        this.onErrorAction('close');
      });
      this.querySelectorAll('[data-kiosk-error-action]').forEach((button) =>
        button.addEventListener('click', () => this.onErrorAction(button.dataset.kioskErrorAction))
      );

      store.subscribe((state) => this.render(state));
    }

    /* ---------- UI state ---------- */

    hasMethod(method) {
      return this.methodButtons.some((button) => button.dataset.kioskMethod === method);
    }

    missingDetails(state) {
      const missing = [];
      if (state.cart.itemCount < 1) missing.push(this.dataset.missingItems);
      if (!state.customer.nameValid) missing.push(this.dataset.missingName);
      if (!state.customer.phoneValid) missing.push(this.dataset.missingPhone);
      if (!state.method) missing.push(this.dataset.missingMethod);
      return missing;
    }

    render(state) {
      this.methodButtons.forEach((button) =>
        button.setAttribute('aria-pressed', String(button.dataset.kioskMethod === state.method))
      );

      if (this.totalEl && state.cart.totalText) this.totalEl.textContent = state.cart.totalText;
      if (this.countEl) this.countEl.textContent = state.cart.itemCount;

      if (this.savingEl) {
        const quote = state.pricing.quote;
        const saving = quote && quote.discount_total && quote.discount_total.amount > 0 ? quote.discount_total : null;
        this.savingEl.hidden = !saving;
        if (saving) this.savingEl.textContent = (this.savingEl.dataset.label || '').replace('[amount]', saving.formatted);
      }

      const missing = this.missingDetails(state);
      // While the prices / discounts are being worked out, the total isn't final yet.
      const canPlace = this.ready && missing.length === 0 && !state.cart.busy && !state.pricing.loading && !this.busy;

      if (this.placeButton) {
        this.placeButton.disabled = !canPlace;
        this.placeButton.textContent =
          state.method === 'card'
            ? (this.dataset.cardButtonLabel || '').replace('[total]', state.cart.totalText)
            : this.dataset.buttonLabel;
      }

      if (this.missingEl) {
        if (!this.ready) this.missingEl.textContent = this.dataset.msgNotReady;
        else if (missing.length) this.missingEl.textContent = `${this.dataset.missingPrefix} ${missing.join(', ')}`;
        else this.missingEl.textContent = '';
      }
    }

    setBusy(busy) {
      this.busy = busy;
      this.render(store.state);
    }

    /* ---------- Dialogs ---------- */

    openDialog(name) {
      Object.entries(this.dialogs).forEach(([key, dialog]) => {
        if (!dialog) return;
        if (key === name) {
          if (!dialog.open) dialog.showModal();
        } else if (dialog.open) {
          dialog.close();
        }
      });
    }

    closeDialogs() {
      Object.values(this.dialogs).forEach((dialog) => dialog?.open && dialog.close());
    }

    /**
     * kind: "payment" (the card failed: offer Try again / Pay at the cashier)
     *       "order"   (validation, sold out, connection…: back to the order)
     */
    showError({ kind, message, method = null, reloadOnClose = false }) {
      const dialog = this.dialogs.error;
      if (!dialog) {
        window.alert(message);
        return;
      }

      const title = dialog.querySelector('[data-kiosk-error-title]');
      title.textContent = kind === 'payment' ? title.dataset.titlePayment : title.dataset.titleOrder;
      dialog.querySelector('[data-kiosk-error-message]').textContent = message || this.dataset.msgUnexpected;
      dialog.querySelector('[data-kiosk-error-reassure]').hidden = kind !== 'payment';
      dialog.querySelector('[data-kiosk-error-action="retry"]').hidden = kind !== 'payment';
      dialog.querySelector('[data-kiosk-error-action="cash"]').hidden = !(
        kind === 'payment' && method !== 'cash' && this.hasMethod('cash')
      );

      this.errorContext = { kind, method, reloadOnClose };
      this.openDialog('error');
    }

    onErrorAction(action) {
      const context = this.errorContext || {};
      this.dialogs.error?.close();

      if (action === 'retry' && context.method) {
        this.placeOrder(context.method);
      } else if (action === 'cash') {
        store.update('method', 'cash');
        this.placeOrder('cash');
      } else if (context.reloadOnClose) {
        window.location.reload();
      }
    }

    /* ---------- Laravel API (through the Shopify App Proxy) ---------- */

    async api(method, path, body) {
      try {
        // Same origin: the browser sends the store session, Shopify adds
        // logged_in_customer_id + signature and strips the cookies before Laravel.
        const response = await fetchWithTimeout(`${this.proxyPath}${path}`, {
          method,
          credentials: 'same-origin',
          headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
          },
          body: body ? JSON.stringify(body) : undefined,
        });
        const data = await response.json().catch(() => null);
        return { ok: response.ok, status: response.status, data };
      } catch (error) {
        return { ok: false, status: 0, network: true, data: null };
      }
    }

    async createCheckout(payload) {
      let result;
      for (let attempt = 0; attempt <= SUBMIT_RETRIES; attempt += 1) {
        result = await this.api('POST', '/checkouts', payload);
        if (!result.network && result.status < 500) return result;
        if (attempt < SUBMIT_RETRIES) await sleep(1500 * (attempt + 1));
      }
      return result;
    }

    /* ---------- Flow ---------- */

    async placeOrder(method) {
      const state = store.state;
      if (this.busy || !method || !this.ready || this.missingDetails(state).length) return;

      this.setBusy(true);
      this.openDialog('processing');

      try {
        // Read the live cart (with every line property) instead of trusting the page.
        const cart = await cartRequest('cart.js');
        if (!cart.items || cart.items.length === 0) {
          window.location.reload();
          return;
        }

        // The total the customer saw: Shopify's price after discounts (from the quote).
        // Laravel prices the cart again and refuses the order if it differs.
        const quote = state.pricing.quote;
        const payload = {
          idempotency_key: uuid(),
          payment_method: method,
          customer: { name: state.customer.name, phone: state.customer.phone },
          lines: cartLines(cart),
          expected_total: quote ? quote.total.amount : cart.total_price,
          currency: cart.currency,
          discount_code: state.pricing.code || null,
        };

        const result = await this.createCheckout(payload);
        await this.handleCreateResult(result, method);
      } catch (error) {
        console.error('[kiosk-checkout]', error);
        this.showError({
          kind: 'order',
          message: error.network ? this.dataset.msgConnection : this.dataset.msgUnexpected,
        });
      } finally {
        this.setBusy(false);
      }
    }

    async handleCreateResult(result, method) {
      if (result.network) {
        this.showError({ kind: 'order', message: this.dataset.msgConnection });
        return;
      }

      if (result.ok && result.data && result.data.data) {
        await this.followCheckout(result.data.data, method);
        return;
      }

      const body = result.data || {};

      if (result.status === 422 && body.errors) {
        const fieldErrors = {};
        if (body.errors['customer.name']) fieldErrors.name = body.errors['customer.name'][0];
        if (body.errors['customer.phone']) fieldErrors.phone = body.errors['customer.phone'][0];
        if (Object.keys(fieldErrors).length) {
          this.closeDialogs();
          document.dispatchEvent(new CustomEvent('kiosk:field-errors', { detail: fieldErrors }));
          return;
        }
      }

      if (result.status === 409 && COUPON_PROBLEMS.includes(body.code)) {
        // The coupon can't be used (any more): take it off and show the new total.
        // The cart itself is fine, so no reload.
        this.showError({ kind: 'order', message: body.message });
        await pricing.removeCoupon();
        return;
      }

      if (result.status === 409) {
        // Prices changed or an item sold out: show why, then reload to show the fresh cart.
        const details = (body.lines || []).map((line) => line.message).filter(Boolean);
        this.showError({
          kind: 'order',
          message: [body.message, ...details].filter(Boolean).join(' '),
          reloadOnClose: true,
        });
        return;
      }

      this.showError({ kind: 'order', message: body.message || this.dataset.msgUnexpected });
    }

    async followCheckout(checkout, method) {
      const errorKind = method === 'card' ? 'payment' : 'order';

      switch (checkout.status) {
        case 'completed':
        case 'paid':
          await this.finish(checkout);
          return;
        case 'awaiting_payment':
          await this.waitForPayment(checkout);
          return;
        case 'failed':
          this.showError({ kind: errorKind, method, message: checkout.error && checkout.error.message });
          return;
        case 'expired':
          this.showError({ kind: errorKind, method, message: this.dataset.msgTimeout });
          return;
        default:
          this.showError({ kind: 'order', message: this.dataset.msgUnexpected });
      }
    }

    async waitForPayment(checkout) {
      const dialog = this.dialogs.terminal;
      const amountEl = dialog?.querySelector('[data-kiosk-terminal-amount]');
      const countdownEl = dialog?.querySelector('[data-kiosk-terminal-countdown]');
      const progressEl = dialog?.querySelector('[data-kiosk-terminal-progress]');

      if (amountEl) amountEl.textContent = (checkout.total && checkout.total.formatted) || store.state.cart.totalText;
      this.openDialog('terminal');

      const startedAt = Date.now();
      const expiresAt = Date.parse(checkout.expires_at) || startedAt + FALLBACK_PAYMENT_WINDOW_MS;
      const windowMs = Math.max(expiresAt - startedAt, 1000);

      const tick = () => {
        const left = Math.max(0, expiresAt - Date.now());
        const seconds = Math.ceil(left / 1000);
        if (countdownEl) countdownEl.textContent = `${Math.floor(seconds / 60)}:${String(seconds % 60).padStart(2, '0')}`;
        if (progressEl) progressEl.style.width = `${Math.min(100, (1 - left / windowMs) * 100)}%`;
      };
      tick();
      const timer = setInterval(tick, 1000);

      try {
        for (;;) {
          await sleep(POLL_INTERVAL_MS);
          const result = await this.api('GET', `/checkouts/${encodeURIComponent(checkout.id)}`);

          if (result.ok && result.data && result.data.data) {
            const current = result.data.data;
            if (current.status !== 'awaiting_payment') {
              await this.followCheckout(current, 'card');
              return;
            }
          } else if (!result.network && result.status >= 400 && result.status < 500 && result.status !== 429) {
            this.showError({ kind: 'order', message: (result.data && result.data.message) || this.dataset.msgUnexpected });
            return;
          }
          // Network errors / 5xx / 429: keep asking until the payment window is over.

          if (Date.now() > expiresAt + POLL_GRACE_MS) {
            this.showError({ kind: 'payment', method: 'card', message: this.dataset.msgTimeout });
            return;
          }
        }
      } finally {
        clearInterval(timer);
      }
    }

    async finish(checkout) {
      this.openDialog('processing');
      try {
        await cartRequest('cart/clear.js', {});
      } catch (error) {
        // The success page clears the cart again, so a failure here is not fatal.
      }
      lineNotes.clear();
      pricing.remember(null);

      const url = new URL(this.dataset.successUrl || '/pages/order-success', window.location.origin);
      url.searchParams.set('checkout', checkout.id);
      window.location.assign(url.toString());
    }
  }

  /* ------------------------------------------------------------------ */

  /* ------------------------------------------------------------------ */
  /* <kiosk-order-success> — success page + 80 mm receipt               */
  /* ------------------------------------------------------------------ */

  class KioskOrderSuccess extends HTMLElement {
    connectedCallback() {
      if (this.initialised) return;
      this.initialised = true;

      this.checkoutId = new URLSearchParams(window.location.search).get('checkout') || '';
      this.proxyPath = `/${(this.dataset.proxyPath || '/apps/kiosk').replace(/^\/+|\/+$/g, '')}`;
      this.waitingSince = Date.now();

      this.querySelector('[data-kiosk-print]')?.addEventListener('click', () => window.print());

      if (!/^[0-9a-f-]{36}$/i.test(this.checkoutId)) {
        this.showState(this.dataset.notFound, true);
        return;
      }

      this.load();
    }

    q(selector) {
      return this.querySelector(selector);
    }

    setText(selector, text) {
      const element = this.q(selector);
      if (element) element.textContent = text == null ? '' : String(text);
    }

    async load() {
      let result;
      try {
        const response = await fetchWithTimeout(`${this.proxyPath}/checkouts/${encodeURIComponent(this.checkoutId)}`, {
          credentials: 'same-origin',
          headers: { Accept: 'application/json' },
        });
        result = { ok: response.ok, status: response.status, data: await response.json().catch(() => null) };
      } catch (error) {
        result = { ok: false, status: 0, data: null };
      }

      const checkout = result.ok && result.data ? result.data.data : null;

      if (!checkout) {
        // Network hiccup: try again for a little while before giving up.
        if (result.status === 0 && Date.now() - this.waitingSince < 60000) {
          setTimeout(() => this.load(), 3000);
          return;
        }
        this.showState(this.dataset.notFound, true);
        return;
      }

      if (checkout.status === 'completed' && checkout.order) {
        this.clearCart();
        this.render(checkout);
        return;
      }

      if (checkout.status === 'paid') {
        // Card paid; Laravel is still creating the Shopify order (it retries by itself).
        this.clearCart();
        this.showState(this.dataset.paidWaiting, Date.now() - this.waitingSince > 120000);
        if (Date.now() - this.waitingSince <= 120000) setTimeout(() => this.load(), 5000);
        return;
      }

      this.showState(this.dataset.notFound, true);
    }

    /** The order exists: the checkout page cleared the cart already; this is the safety net. */
    clearCart() {
      if (this.cartCleared) return;
      this.cartCleared = true;
      cartRequest('cart/clear.js', {}).catch(() => {});
    }

    showState(text, withButton) {
      this.q('[data-kiosk-success-content]').hidden = true;
      const state = this.q('[data-kiosk-success-state]');
      state.hidden = false;
      state.querySelector('.kiosk-spinner').hidden = withButton;
      this.setText('[data-kiosk-success-state-text]', text);
      state.querySelector('[data-kiosk-success-state-button]').hidden = !withButton;
      if (withButton) this.startCountdown();
    }

    render(checkout) {
      const order = checkout.order;
      const isPaid = order.payment_status === 'paid';
      const paymentText = isPaid ? this.dataset.labelPaid : this.dataset.labelPending;
      const created = order.created_at ? new Date(order.created_at) : new Date();
      const date = created.toLocaleString('en-GB', {
        timeZone: 'Africa/Cairo',
        day: '2-digit',
        month: '2-digit',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
      });

      this.setText('[data-kiosk-success-title]', (this.dataset.thanks || '').replace('[name]', order.customer_name.split(' ')[0]));
      this.setText('[data-kiosk-success-subtitle]', this.dataset.subtitle);
      this.setText('[data-kiosk-success-number]', order.name);
      this.setText('[data-kiosk-success-payment]', paymentText);
      this.q('[data-kiosk-success-payment]').classList.toggle('kiosk-badge--paid', isPaid);
      this.setText('[data-kiosk-success-instruction]', order.instruction);
      this.setText('[data-kiosk-success-total]', order.total.formatted);
      this.setText('[data-kiosk-success-tax]', order.tax ? order.tax.formatted : '');
      this.q('[data-kiosk-success-tax-row]').hidden = !order.tax;

      const screenLines = this.q('[data-kiosk-success-lines]');
      const receiptLines = this.q('[data-kiosk-receipt-lines]');
      screenLines.replaceChildren();
      receiptLines.replaceChildren();

      order.lines.forEach((line) => {
        const details = [line.variant_title, ...(line.options || [])].filter(Boolean);
        screenLines.append(this.screenLine(line, details));
        receiptLines.append(this.receiptLine(line, details));
      });
      this.renderDiscounts(order);

      // Receipt
      this.setText('[data-kiosk-receipt-branch]', order.branch);
      this.setText('[data-kiosk-receipt-date]', date);
      this.setText('[data-kiosk-receipt-number]', order.name);
      this.setText('[data-kiosk-receipt-customer]', `${order.customer_name} · ${order.phone_masked}`);
      this.setText('[data-kiosk-receipt-total]', order.total.formatted);
      this.setText('[data-kiosk-receipt-tax]', order.tax ? order.tax.formatted : '');
      this.q('[data-kiosk-receipt-tax-row]').hidden = !order.tax;
      this.setText('[data-kiosk-receipt-payment]', paymentText);
      this.setText('[data-kiosk-receipt-instruction]', order.instruction);

      this.q('[data-kiosk-success-state]').hidden = true;
      this.q('[data-kiosk-success-content]').hidden = false;

      this.autoPrint();
      this.startCountdown();
    }

    screenLine(line, details) {
      const item = document.createElement('li');
      item.className = 'kiosk-success__line';
      const info = document.createElement('div');
      const title = document.createElement('strong');
      title.textContent = `${line.quantity} × ${line.title}`;
      info.append(title);
      if (details.length) {
        const extra = document.createElement('span');
        extra.className = 'kiosk-muted';
        extra.textContent = details.join(' · ');
        info.append(extra);
      }
      if (line.note) {
        const note = document.createElement('span');
        note.className = 'kiosk-muted';
        note.textContent = `Note: ${line.note}`;
        info.append(note);
      }
      item.append(info, this.linePrice(line, 'strong'));
      return item;
    }

    /** The line's price after discounts; the full price struck out above it when discounted. */
    linePrice(line, tag) {
      const price = document.createElement(tag);
      price.className = 'kiosk-success__price';
      const discounted = line.discount && line.discount.amount > 0;
      if (discounted) {
        const was = document.createElement('s');
        was.textContent = line.line_total.formatted;
        price.append(was, ' ');
      }
      const final = discounted ? line.final_total : line.line_total;
      price.append(final.amount === 0 && discounted ? this.dataset.labelFree || final.formatted : final.formatted);
      return price;
    }

    /** Subtotal + one row per discount, on the screen and the receipt. */
    renderDiscounts(order) {
      const discounts = order.discounts || [];
      const has = discounts.length > 0 && order.discount_total && order.discount_total.amount > 0;
      const row = (className) => (discount) => {
        const div = document.createElement('div');
        div.className = className;
        const label = document.createElement('span');
        label.textContent = discount.label;
        const amount = document.createElement('span');
        amount.textContent = `−${discount.amount.formatted}`;
        div.append(label, amount);
        return div;
      };

      [
        ['success', 'kiosk-success__row kiosk-success__discount'],
        ['receipt', 'kiosk-receipt__row'],
      ].forEach(([where, className]) => {
        const rows = this.q(`[data-kiosk-${where}-discount-rows]`);
        if (!rows) return;
        rows.hidden = !has;
        this.setText(`[data-kiosk-${where}-subtotal]`, has ? order.subtotal.formatted : '');
        this.q(`[data-kiosk-${where}-discounts]`).replaceChildren(...(has ? discounts.map(row(className)) : []));
      });

      const saved = this.q('[data-kiosk-receipt-saved]');
      if (saved) {
        saved.hidden = !has;
        saved.textContent = has ? (this.dataset.labelSaved || '').replace('[amount]', order.discount_total.formatted) : '';
      }
    }

    receiptLine(line, details) {
      const block = document.createElement('div');
      block.className = 'kiosk-receipt__line';
      const row = document.createElement('div');
      row.className = 'kiosk-receipt__row';
      const name = document.createElement('span');
      name.textContent = `${line.quantity} ${line.title}`;
      row.append(name, this.linePrice(line, 'span'));
      block.append(row);
      details.forEach((detail) => {
        const sub = document.createElement('span');
        sub.className = 'kiosk-receipt__sub';
        sub.textContent = detail;
        block.append(sub);
      });
      if (line.note) {
        const note = document.createElement('span');
        note.className = 'kiosk-receipt__sub';
        note.textContent = `* ${line.note}`;
        block.append(note);
      }
      return block;
    }

    /** Prints once per order, even if the page is reloaded. */
    autoPrint() {
      if (this.dataset.autoPrint !== 'true') return;
      const key = `kiosk-printed:${this.checkoutId}`;
      try {
        if (window.sessionStorage.getItem(key)) return;
        window.sessionStorage.setItem(key, '1');
      } catch (error) {
        // Storage blocked: print anyway.
      }
      setTimeout(() => window.print(), 300);
    }

    startCountdown() {
      let seconds = Number(this.dataset.returnSeconds) || 0;
      if (seconds <= 0 || this.countdownTimer) return;

      const output = this.q('[data-kiosk-success-countdown]');
      const menuUrl = this.dataset.menuUrl || '/';

      // Any touch on the screen restarts the countdown.
      const restart = () => {
        seconds = Number(this.dataset.returnSeconds) || 0;
      };
      ['pointerdown', 'keydown'].forEach((type) => document.addEventListener(type, restart, { passive: true }));

      this.countdownTimer = setInterval(() => {
        seconds -= 1;
        if (output) output.textContent = String(Math.max(0, seconds));
        if (seconds <= 0) {
          clearInterval(this.countdownTimer);
          window.location.assign(menuUrl);
        }
      }, 1000);
    }
  }

  const elements = {
    'kiosk-cart': KioskCart,
    'kiosk-summary': KioskSummary,
    'kiosk-coupon': KioskCoupon,
    'kiosk-customer-form': KioskCustomerForm,
    'kiosk-checkout-payment': KioskCheckoutPayment,
    'kiosk-order-success': KioskOrderSuccess,
  };
  Object.entries(elements).forEach(([name, element]) => {
    if (!customElements.get(name)) customElements.define(name, element);
  });
})();
