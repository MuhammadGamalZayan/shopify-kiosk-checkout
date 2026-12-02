/**
 * Kiosk menu — collections sidebar, products grid, pick-several pop-up.
 *
 * Speed:
 *  - The first collection's first 24 products come with the page (Liquid).
 *  - Other collections and next pages are fetched as HTML from the kiosk-menu-grid
 *    section (Section Rendering API) only when needed, and each collection keeps its
 *    own panel in the page, so going back to it is instant.
 *  - Product details (/products/{handle}.js) are fetched only when a product is tapped
 *    and kept in memory.
 *  - Adding uses /cart/add.js with all the ticked variants in one request.
 */
(() => {
  if (window.KioskMenuLoaded) return;
  window.KioskMenuLoaded = true;

  const shopRoot = (window.Shopify && window.Shopify.routes && window.Shopify.routes.root) || '/';
  const GRID_SECTION = 'kiosk-menu-grid';
  const MAX_PER_ROW = 20;
  const REQUEST_TIMEOUT_MS = 15000;

  async function fetchWithTimeout(url, options = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
    try {
      return await fetch(url, { credentials: 'same-origin', ...options, signal: controller.signal });
    } finally {
      clearTimeout(timer);
    }
  }

  /** Formats cents with the shop's money format, e.g. "{{amount_no_decimals}} EGP". */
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
        default:
          return number(2, ',', '.');
      }
    });
  }

  /** Shopify CDN image URL at a given width. */
  function sizedImage(url, width) {
    if (!url) return null;
    const absolute = url.startsWith('//') ? `https:${url}` : url;
    return `${absolute}${absolute.includes('?') ? '&' : '?'}width=${width}`;
  }

  /*
   * Refreshing the theme's minicart (Glozin) exactly the way the theme does it in
   * cart-components.js (CartNotification.updateQuantity), without changing theme files:
   *  - only the INNER HTML of the existing <div id="minicart-form"> is replaced, so every
   *    element the theme keeps a reference to (countdown, free-shipping bar…) stays;
   *  - counts: ".cart-count-drawer" → "(n)", other ".cart-count" → n ("~" above 100);
   *  - then the theme's own helpers: header-total-price.updateTotal(cart),
   *    free-ship-progress-bar.init(subtotal), cart-notification.cartAction() to re-bind
   *    the drawer buttons, and BlsLazyloadImg.init() for the images.
   * The theme asks for the section "minicart-form"; "mini-form" is a fallback name.
   */
  const THEME_CART_SECTIONS = ['minicart-form', 'mini-form'];

  async function refreshThemeCart(sections) {
    try {
      const pick = (data) => data && (data['minicart-form'] || data['mini-form']);
      let html = pick(sections);
      if (!html) {
        const response = await fetchWithTimeout(`${shopRoot}?sections=${THEME_CART_SECTIONS.join(',')}`, {
          headers: { Accept: 'application/json' },
        });
        html = response.ok ? pick(await response.json()) : null;
      }

      const target = document.getElementById('minicart-form');
      const fresh = html && new DOMParser().parseFromString(html, 'text/html').querySelector('#minicart-form');
      if (target && fresh) target.innerHTML = fresh.innerHTML;

      const cart = await (await fetchWithTimeout(`${shopRoot}cart.js`, { headers: { Accept: 'application/json' } })).json();
      document.querySelectorAll('.cart-count').forEach((node) => {
        node.innerHTML = node.classList.contains('cart-count-drawer')
          ? `(${cart.item_count})`
          : cart.item_count > 100 ? '~' : String(cart.item_count);
      });

      const headerTotal = document.querySelector('header-total-price');
      if (headerTotal && typeof headerTotal.updateTotal === 'function') headerTotal.updateTotal(cart);

      const freeShipping = document.querySelector('free-ship-progress-bar');
      if (freeShipping && typeof freeShipping.init === 'function') freeShipping.init(cart.items_subtotal_price);

      const drawer = document.querySelector('cart-notification');
      if (drawer && typeof drawer.cartAction === 'function') drawer.cartAction();

      // The theme declares BlsLazyloadImg as a global class (not on window).
      // eslint-disable-next-line no-undef
      if (typeof BlsLazyloadImg !== 'undefined' && typeof BlsLazyloadImg.init === 'function') BlsLazyloadImg.init();
    } catch (error) {
      // The items are in the cart either way; the drawer shows them after the next page load.
    }
  }

  const element = (tag, className, text) => {
    const node = document.createElement(tag);
    if (className) node.className = className;
    if (text != null) node.textContent = text;
    return node;
  };

  /* ------------------------------------------------------------------ */
  /* Pick-several pop-up                                                 */
  /* ------------------------------------------------------------------ */

  class PickDialog {
    constructor(dialog, labels) {
      this.dialog = dialog;
      this.labels = labels;
      this.products = new Map();
      this.picked = new Map(); // variant id → quantity
      this.busy = false;

      this.mediaEl = dialog.querySelector('[data-kiosk-pick-media]');
      this.titleEl = dialog.querySelector('[data-kiosk-pick-title]');
      this.bodyEl = dialog.querySelector('[data-kiosk-pick-body]');
      this.errorEl = dialog.querySelector('[data-kiosk-pick-error]');
      this.addButton = dialog.querySelector('[data-kiosk-pick-add]');

      dialog.querySelectorAll('[data-kiosk-pick-close]').forEach((button) =>
        button.addEventListener('click', () => this.close())
      );
      dialog.addEventListener('cancel', (event) => {
        event.preventDefault();
        this.close();
      });
      // Tap on the backdrop closes too.
      dialog.addEventListener('click', (event) => {
        if (event.target === dialog) this.close();
      });
      this.bodyEl.addEventListener('click', (event) => this.onBodyClick(event));
      this.addButton.addEventListener('click', () => this.add());
    }

    async open(handle, returnFocus) {
      this.returnFocus = returnFocus;
      this.picked = new Map();
      this.product = null;
      this.showError('');
      this.titleEl.textContent = returnFocus ? returnFocus.querySelector('.kiosk-menu-card__title')?.textContent || '' : '';
      this.mediaEl.replaceChildren();
      this.bodyEl.replaceChildren(element('span', 'kiosk-spinner'));
      this.renderAddButton();
      if (!this.dialog.open) this.dialog.showModal();

      try {
        this.product = await this.load(handle);
      } catch (error) {
        this.bodyEl.replaceChildren();
        this.showError(this.labels.loadError);
        return;
      }

      // Products without options: one row, ticked with quantity 1.
      if (this.isSingle()) this.picked.set(this.product.variants[0].id, 1);
      this.render();
      this.bodyEl.querySelector('button:not(:disabled)')?.focus();
    }

    async load(handle) {
      if (this.products.has(handle)) return this.products.get(handle);
      const response = await fetchWithTimeout(`${shopRoot}products/${encodeURIComponent(handle)}.js`, {
        headers: { Accept: 'application/json' },
      });
      if (!response.ok) throw new Error(`HTTP ${response.status}`);
      const product = await response.json();
      this.products.set(handle, product);
      return product;
    }

    close() {
      if (this.busy) return;
      if (this.dialog.open) this.dialog.close();
      if (this.returnFocus && this.returnFocus.isConnected) this.returnFocus.focus();
    }

    isSingle() {
      const variants = this.product.variants || [];
      return variants.length === 1 && (variants[0].title === 'Default Title' || !(this.product.options || []).length);
    }

    /** Rows grouped by the first option when there are two or more options. */
    groups() {
      const variants = this.product.variants || [];
      const optionNames = (this.product.options || []).map((option) => (typeof option === 'string' ? option : option.name));

      if (this.isSingle()) {
        return [{ title: null, rows: [{ variant: variants[0], label: this.labels.quantity }] }];
      }

      if (optionNames.length < 2) {
        return [{ title: null, rows: variants.map((variant) => ({ variant, label: variant.option1 || variant.title })) }];
      }

      const groups = new Map();
      variants.forEach((variant) => {
        const key = variant.option1;
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push({
          variant,
          label: [variant.option2, variant.option3].filter(Boolean).join(' / '),
        });
      });

      return [...groups.entries()].map(([title, rows]) => ({ title: `${optionNames[0]}: ${title}`, rows }));
    }

    render() {
      const product = this.product;
      const format = this.labels.moneyFormat;

      this.titleEl.textContent = product.title;
      this.mediaEl.replaceChildren();
      const image = sizedImage(product.featured_image, 240);
      if (image) {
        const img = element('img');
        img.src = image;
        img.alt = '';
        img.width = 120;
        img.height = 120;
        this.mediaEl.append(img);
      }

      const fragment = document.createDocumentFragment();
      this.groups().forEach((group) => {
        const section = element('section', 'kiosk-pick__group');
        if (group.title) section.append(element('h3', 'kiosk-pick__group-title', group.title));

        group.rows.forEach(({ variant, label }) => {
          const quantity = this.picked.get(variant.id) || 0;
          const soldOut = !variant.available;
          const row = element('div', 'kiosk-pick__row');
          row.classList.toggle('is-picked', quantity > 0);
          row.classList.toggle('is-sold-out', soldOut);

          const check = element('button', 'kiosk-pick__check');
          check.type = 'button';
          check.setAttribute('role', 'checkbox');
          check.setAttribute('aria-checked', String(quantity > 0));
          check.setAttribute('aria-label', label || product.title);
          check.dataset.variant = String(variant.id);
          check.dataset.action = 'toggle';
          check.disabled = soldOut;
          // A product without options is always "ticked": only the quantity matters.
          check.hidden = this.isSingle();
          check.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6L9 17l-5-5"/></svg>';

          const text = element('div', 'kiosk-pick__label');
          text.append(element('span', 'kiosk-pick__name', label));
          if (soldOut) text.append(element('span', 'kiosk-pick__sold-out', this.labels.soldOut));

          const price = element('span', 'kiosk-pick__price', formatMoney(variant.price, format));
          const stepperSlot = element('div', 'kiosk-pick__qty');

          if (quantity > 0) {
            const stepper = element('div', 'kiosk-stepper');
            stepper.setAttribute('role', 'group');
            stepper.setAttribute('aria-label', `${this.labels.quantity}: ${label || product.title}`);
            const minus = element('button', 'kiosk-stepper__button', '−');
            minus.type = 'button';
            minus.dataset.variant = String(variant.id);
            minus.dataset.action = 'minus';
            minus.setAttribute('aria-label', 'Decrease quantity');
            const value = element('output', 'kiosk-stepper__value', String(quantity));
            const plus = element('button', 'kiosk-stepper__button', '+');
            plus.type = 'button';
            plus.dataset.variant = String(variant.id);
            plus.dataset.action = 'plus';
            plus.setAttribute('aria-label', 'Increase quantity');
            plus.disabled = quantity >= MAX_PER_ROW;
            stepper.append(minus, value, plus);
            stepperSlot.append(stepper);
          }

          row.append(check, text, price, stepperSlot);
          section.append(row);
        });

        fragment.append(section);
      });

      this.bodyEl.replaceChildren(fragment);
      this.renderAddButton();
    }

    onBodyClick(event) {
      const button = event.target.closest('[data-action]');
      if (!button || button.disabled || this.busy) return;

      const id = Number(button.dataset.variant);
      const current = this.picked.get(id) || 0;
      const single = this.isSingle();
      let next = current;

      if (button.dataset.action === 'toggle') next = current > 0 ? 0 : 1;
      if (button.dataset.action === 'plus') next = Math.min(MAX_PER_ROW, current + 1);
      if (button.dataset.action === 'minus') next = single ? Math.max(1, current - 1) : current - 1;

      if (next > 0) this.picked.set(id, next);
      else this.picked.delete(id);

      this.showError('');
      this.render();
      this.bodyEl.querySelector(`[data-variant="${id}"][data-action="${button.dataset.action}"]`)?.focus()
        || this.bodyEl.querySelector(`[data-variant="${id}"][data-action="toggle"]`)?.focus();
    }

    totals() {
      let count = 0;
      let total = 0;
      (this.product ? this.product.variants : []).forEach((variant) => {
        const quantity = this.picked.get(variant.id) || 0;
        count += quantity;
        total += quantity * variant.price;
      });
      return { count, total };
    }

    renderAddButton() {
      const { count, total } = this.totals();
      this.addButton.disabled = this.busy || count === 0;
      if (this.busy) {
        this.addButton.textContent = this.labels.adding;
      } else if (count === 0) {
        this.addButton.textContent = this.labels.none;
      } else {
        this.addButton.textContent = this.labels.add
          .replace('[count]', String(count))
          .replace('[total]', formatMoney(total, this.labels.moneyFormat));
      }
    }

    async add() {
      const items = [...this.picked.entries()].map(([id, quantity]) => ({ id, quantity }));
      if (this.busy || items.length === 0) return;

      this.busy = true;
      this.renderAddButton();
      this.showError('');

      try {
        const response = await fetchWithTimeout(`${shopRoot}cart/add.js`, {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
          // Ask Shopify for the theme's fresh minicart in the same request (Section Rendering API).
          body: JSON.stringify({ items, sections: THEME_CART_SECTIONS, sections_url: window.location.pathname }),
        });
        const data = await response.json().catch(() => null);

        if (!response.ok) {
          // e.g. 422 "You can only add 2 of this item to your cart." — nothing was added.
          this.showError((data && (data.description || data.message)) || this.labels.addError);
          return;
        }

        this.busy = false;
        this.close();
        await refreshThemeCart(data && data.sections);
        document.dispatchEvent(new CustomEvent('kiosk:cart-updated', { detail: { added: data } }));
      } catch (error) {
        this.showError(this.labels.addError);
      } finally {
        this.busy = false;
        this.renderAddButton();
      }
    }

    showError(message) {
      this.errorEl.textContent = message;
      this.errorEl.hidden = !message;
    }
  }

  /* ------------------------------------------------------------------ */
  /* <kiosk-menu>                                                        */
  /* ------------------------------------------------------------------ */

  class KioskMenu extends HTMLElement {
    connectedCallback() {
      if (this.initialised) return;
      this.initialised = true;

      this.main = this.querySelector('[data-kiosk-menu-main]');
      this.links = [...this.querySelectorAll('[data-kiosk-collection]')];
      this.loading = new Map(); // handle → promise

      const dialog = this.querySelector('[data-kiosk-pick-dialog]');
      this.picker = dialog
        ? new PickDialog(dialog, {
            moneyFormat: this.dataset.moneyFormat,
            add: this.dataset.labelAdd || 'Add [count] to cart · [total]',
            none: this.dataset.labelNone || 'Tick at least one item',
            adding: this.dataset.labelAdding || 'Adding…',
            soldOut: this.dataset.labelSoldOut || 'Sold out',
            quantity: this.dataset.labelQuantity || 'Quantity',
            loadError: this.dataset.msgLoadError,
            addError: this.dataset.msgAddError,
          })
        : null;

      this.observer = new IntersectionObserver((entries) => {
        entries.forEach((entry) => {
          if (entry.isIntersecting) this.loadMore(entry.target);
        });
      }, { root: null, rootMargin: '600px 0px' });
      this.querySelectorAll('[data-kiosk-more]').forEach((sentinel) => this.observer.observe(sentinel));

      this.links.forEach((link) =>
        link.addEventListener('click', (event) => {
          event.preventDefault();
          this.select(link.dataset.kioskCollection);
        })
      );

      this.main.addEventListener('click', (event) => {
        const card = event.target.closest('[data-kiosk-product]');
        if (card && !card.disabled && this.picker) this.picker.open(card.dataset.kioskProduct, card);

        const retry = event.target.closest('[data-kiosk-retry]');
        if (retry) this.select(retry.dataset.kioskRetry, true);
      });

      // Open the collection named in the URL (?c=handle), e.g. after a refresh.
      const wanted = new URLSearchParams(window.location.search).get('c');
      if (wanted && this.links.some((link) => link.dataset.kioskCollection === wanted)) this.select(wanted);
    }

    panel(handle) {
      return this.main.querySelector(`[data-kiosk-panel="${CSS.escape(handle)}"]`);
    }

    async select(handle, retry = false) {
      this.links.forEach((link) => {
        if (link.dataset.kioskCollection === handle) link.setAttribute('aria-current', 'page');
        else link.removeAttribute('aria-current');
      });

      const url = new URL(window.location.href);
      url.searchParams.set('c', handle);
      window.history.replaceState(null, '', url);

      let panel = this.panel(handle);
      if (panel && retry) {
        panel.remove();
        panel = null;
      }
      this.main.querySelectorAll('[data-kiosk-panel]').forEach((other) => {
        other.hidden = other !== panel;
      });
      this.main.scrollTop = 0;
      window.scrollTo({ top: Math.min(window.scrollY, this.offsetTop), behavior: 'auto' });

      if (panel) return;

      panel = element('div', 'kiosk-menu__panel');
      panel.dataset.kioskPanel = handle;
      panel.setAttribute('aria-busy', 'true');
      panel.append(element('span', 'kiosk-spinner'));
      this.main.append(panel);

      try {
        const html = await this.fetchPage(handle, 1);
        panel.replaceChildren(...html.childNodes);
        panel.querySelectorAll('[data-kiosk-more]').forEach((sentinel) => this.observer.observe(sentinel));
      } catch (error) {
        const message = element('div', 'kiosk-menu__error');
        message.append(element('p', null, this.dataset.msgLoadError));
        const button = element('button', 'kiosk-button kiosk-button--primary', 'Try again');
        button.type = 'button';
        button.dataset.kioskRetry = handle;
        message.append(button);
        panel.replaceChildren(message);
      } finally {
        panel.removeAttribute('aria-busy');
      }
    }

    /** Returns the grid section's content for one page of a collection. */
    async fetchPage(handle, page) {
      const key = `${handle}:${page}`;
      if (!this.loading.has(key)) {
        const url = `${shopRoot}collections/${encodeURIComponent(handle)}?section_id=${GRID_SECTION}&page=${page}`;
        this.loading.set(key, fetchWithTimeout(url, { headers: { Accept: 'text/html' } }).then(async (response) => {
          if (!response.ok) throw new Error(`HTTP ${response.status}`);
          const doc = new DOMParser().parseFromString(await response.text(), 'text/html');
          return doc.getElementById(`shopify-section-${GRID_SECTION}`) || doc.body;
        }));
      }

      try {
        return await this.loading.get(key);
      } catch (error) {
        this.loading.delete(key);
        throw error;
      }
    }

    async loadMore(sentinel) {
      if (sentinel.dataset.loading) return;
      sentinel.dataset.loading = 'true';

      const handle = sentinel.dataset.collection;
      const page = Number(sentinel.dataset.nextPage);
      const panel = sentinel.closest('[data-kiosk-panel]');
      const grid = panel && panel.querySelector('[data-kiosk-grid]');

      try {
        const html = await this.fetchPage(handle, page);
        const items = html.querySelectorAll('[data-kiosk-grid] > li');
        if (grid) grid.append(...items);

        const next = html.querySelector('[data-kiosk-more]');
        this.observer.unobserve(sentinel);
        if (next) {
          sentinel.replaceWith(next);
          this.observer.observe(next);
        } else {
          sentinel.remove();
        }
      } catch (error) {
        // Keep the sentinel and try again shortly (observing again re-checks visibility).
        delete sentinel.dataset.loading;
        setTimeout(() => {
          if (!sentinel.isConnected) return;
          this.observer.unobserve(sentinel);
          this.observer.observe(sentinel);
        }, 3000);
      }
    }
  }

  if (!customElements.get('kiosk-menu')) customElements.define('kiosk-menu', KioskMenu);
})();
