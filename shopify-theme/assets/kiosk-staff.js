/**
 * Kiosk staff screens — the Shopify side.
 *
 * <kiosk-cashier>            cash orders waiting for payment (Paid order / Cancel order) and orders
 *                            the kitchen sent back (Return to kitchen / Cancel order or Refund)
 * <kiosk-cashier-history>    closed orders: search by number, or filter by date, payment, status
 * <kiosk-order-management>   kitchen board: New → In Progress → Ready → Completed, Send to cashier
 *
 * Both talk to Laravel through the store's App Proxy (/apps/kiosk/...): Shopify signs each
 * request with the signed-in customer's id and Laravel checks the account's role and
 * branch. No key or secret exists in this file or the page.
 * Contract: kiosk-api/docs/kiosk-checkout-api.md → "Staff screens".
 */
(() => {
  if (window.KioskStaff) return;
  window.KioskStaff = true;

  const REQUEST_TIMEOUT_MS = 15000;
  const LONG_PRESS_MS = 450;
  const TOUCH_SLOP_PX = 10;
  const MOUSE_SLOP_PX = 6;
  const FRESH_MS = 120000;

  /* ------------------------------------------------------------------ */
  /* Helpers                                                             */
  /* ------------------------------------------------------------------ */

  async function fetchWithTimeout(url, options = {}) {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), REQUEST_TIMEOUT_MS);
    try {
      return await fetch(url, { ...options, signal: controller.signal });
    } finally {
      clearTimeout(timer);
    }
  }

  /** Calls Laravel through the App Proxy. Throws an Error with .status and .code. */
  async function callApi(proxyPath, path, { method = 'GET', body } = {}) {
    let response;
    try {
      response = await fetchWithTimeout(`${proxyPath}${path}`, {
        method,
        credentials: 'same-origin',
        headers: { Accept: 'application/json', ...(body ? { 'Content-Type': 'application/json' } : {}) },
        body: body ? JSON.stringify(body) : undefined,
      });
    } catch (networkError) {
      const error = new Error('No connection — trying again…');
      error.status = 0;
      throw error;
    }

    let data = null;
    try {
      data = await response.json();
    } catch (parseError) {
      data = null;
    }

    if (!response.ok) {
      const error = new Error(
        (data && data.message) ||
          (response.status === 404 ? 'The kiosk app is not reachable (App Proxy).' : `Something went wrong (${response.status}).`),
      );
      error.status = response.status;
      error.code = data && data.code;
      throw error;
    }
    return data;
  }

  const cleanProxyPath = (value) => `/${String(value || '/apps/kiosk').replace(/^\/+|\/+$/g, '')}`;

  /**
   * The status pill next to an order number. kind: pending | cashier | visa | cancelled | refunded.
   * Texts come from the section's data-badge-* attributes.
   */
  function badge(element, kind) {
    const texts = {
      pending: element.dataset.badgePending,
      cashier: element.dataset.badgeCashier,
      visa: element.dataset.badgeVisa,
      cancelled: element.dataset.badgeCancelled,
      refunded: element.dataset.badgeRefunded,
    };
    return h('span', { class: `kiosk-badge kiosk-badge--${kind}`, text: texts[kind] || kind });
  }

  /** Paid at cashier / Paid Visa for an order that is paid. */
  const paidKind = (order) => (order.payment_method === 'card' ? 'visa' : 'cashier');

  /** Builds an element: h('div', { class: 'x', dataset: { id } }, [children | 'text']). Text is never parsed as HTML. */
  function h(tag, attributes = {}, children = []) {
    const element = document.createElement(tag);
    for (const [key, value] of Object.entries(attributes)) {
      if (value === null || value === undefined || value === false) continue;
      if (key === 'class') element.className = value;
      else if (key === 'dataset') Object.assign(element.dataset, value);
      else if (key === 'text') element.textContent = value;
      else element.setAttribute(key, value === true ? '' : value);
    }
    for (const child of [].concat(children)) {
      if (child === null || child === undefined || child === false) continue;
      element.append(child instanceof Node ? child : document.createTextNode(String(child)));
    }
    return element;
  }

  const fill = (template, values) =>
    String(template || '').replace(/\[(\w+)\]/g, (match, key) => (key in values ? values[key] : match));

  const timeOf = (iso) => (iso ? new Date(iso).toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) : '');
  const dateOf = (iso) => (iso ? new Date(iso).toLocaleDateString([], { day: 'numeric', month: 'short' }) : '');

  /** YYYY-MM-DD of the screen's local day, $daysAgo days back. */
  function localDay(daysAgo = 0) {
    const day = new Date();
    day.setDate(day.getDate() - daysAgo);
    const pad = (n) => String(n).padStart(2, '0');
    return `${day.getFullYear()}-${pad(day.getMonth() + 1)}-${pad(day.getDate())}`;
  }

  /** "Medium / Pistachio" — nothing for Shopify's "Default Title". */
  function variantText(line) {
    const parts = [];
    if (line.variant_title && line.variant_title !== 'Default Title') parts.push(line.variant_title);
    (line.options || []).forEach((value) => value && parts.push(value));
    return parts.join(' · ');
  }

  /* Discounts (coupons, automatic discounts, free gifts). Older orders have none. */

  const hasDiscount = (order) => Boolean(order.discount_total && order.discount_total.amount > 0 && order.discounts);

  /** The line's price after discounts, the full price struck out when discounted. */
  function linePrice(line, className) {
    const discounted = line.discount && line.discount.amount > 0;
    return h('span', { class: className }, [
      discounted && h('s', { class: 'kiosk-order__was', text: line.line_total.formatted }),
      discounted && ' ',
      (discounted ? line.final_total : line.line_total).formatted,
    ]);
  }

  /** "Subtotal" (when a label is given), then one "label −amount" row per discount. */
  function discountRows(order, className, subtotalLabel = null) {
    if (!hasDiscount(order)) return [];
    const row = (label, amount, extra = '') =>
      h('div', { class: `${className} ${extra}`.trim() }, [h('span', { text: label }), h('span', { text: amount })]);
    return [
      subtotalLabel && order.subtotal && row(subtotalLabel, order.subtotal.formatted),
      ...order.discounts.map((d) => row(d.label, `−${d.amount.formatted}`, 'is-discount')),
    ].filter(Boolean);
  }

  /* ------------------------------------------------------------------ */
  /* Bell                                                                */
  /* ------------------------------------------------------------------ */

  /** A two-tone bell made with Web Audio (no sound file). Works after the first tap. */
  const bell = {
    context: null,
    unlock() {
      const AudioContext = window.AudioContext || window.webkitAudioContext;
      if (!AudioContext) return;
      this.context = this.context || new AudioContext();
      if (this.context.state === 'suspended') this.context.resume();
    },
    ring() {
      if (!this.context) return;
      const now = this.context.currentTime;
      [[880, 0], [660, 0.32], [880, 0.9], [660, 1.22]].forEach(([frequency, at]) => {
        const oscillator = this.context.createOscillator();
        const gain = this.context.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.value = frequency;
        gain.gain.setValueAtTime(0.0001, now + at);
        gain.gain.exponentialRampToValueAtTime(0.6, now + at + 0.02);
        gain.gain.exponentialRampToValueAtTime(0.0001, now + at + 0.6);
        oscillator.connect(gain).connect(this.context.destination);
        oscillator.start(now + at);
        oscillator.stop(now + at + 0.65);
      });
    },
  };

  /* ------------------------------------------------------------------ */
  /* Shared screen                                                       */
  /* ------------------------------------------------------------------ */

  class StaffScreen extends HTMLElement {
    /** Role the signed-in account must have; set by subclasses. */
    static role = '';

    connectedCallback() {
      if (this.started !== undefined) return;
      this.started = false;
      this.proxyPath = cleanProxyPath(this.dataset.proxyPath);
      this.refreshMs = Math.max(3, Number(this.dataset.refreshSeconds) || 4) * 1000;
      this.bellAllowed = this.dataset.bell !== 'false';
      this.soundKey = `kiosk-staff-sound:${this.constructor.role}`;
      this.soundOn = this.bellAllowed && localStorage.getItem(this.soundKey) !== 'off';
      this.known = null; // ids seen so far; null until the first load (which never rings)

      this.errorBox = this.querySelector('[data-staff-error]');
      this.countBox = this.querySelector('[data-staff-count]');
      this.toastBox = this.querySelector('[data-staff-toast]');
      this.soundButton = this.querySelector('[data-staff-sound]');

      if (this.soundButton) {
        this.soundButton.hidden = !this.bellAllowed;
        this.soundButton.addEventListener('click', () => this.setSound(!this.soundOn));
        this.setSound(this.soundOn);
      }

      const start = this.querySelector('[data-staff-start]');
      this.querySelector('[data-staff-start-button]')?.addEventListener('click', () => {
        bell.unlock();
        if ('Notification' in window && Notification.permission === 'default') Notification.requestPermission();
        start.hidden = true;
        this.begin();
      });

      document.addEventListener('visibilitychange', () => {
        if (!document.hidden && this.started) this.refreshNow();
      });
    }

    setSound(on) {
      this.soundOn = on;
      localStorage.setItem(this.soundKey, on ? 'on' : 'off');
      this.soundButton.setAttribute('aria-pressed', String(on));
      this.soundButton.classList.toggle('is-off', !on);
    }

    async begin() {
      if (this.started) return;
      this.started = true;
      try {
        const session = await this.api('/session');
        const data = session.data || {};
        if (data.role !== this.constructor.role) {
          this.showError(`This screen needs the ${this.constructor.role} account. You are signed in as “${data.kiosk || data.role}”.`, true);
          return;
        }
        this.branch = data.branch || '';
        const branch = this.querySelector('[data-staff-branch]');
        if (branch) branch.textContent = this.branch;
      } catch (error) {
        this.showError(error.message, error.status === 403);
        if (error.status === 403) return;
      }
      this.refreshNow();
    }

    refreshNow() {
      clearTimeout(this.timer);
      this.tick();
    }

    async tick() {
      try {
        await this.refresh();
        this.showError('');
      } catch (error) {
        this.showError(error.message);
      } finally {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.tick(), this.refreshMs);
      }
    }

    api(path, options) {
      return callApi(this.proxyPath, path, options);
    }

    /** What makes an order "new" to this screen; an order that comes back gets a new key. */
    arrivalKey(order) {
      return order.id;
    }

    /**
     * Rings and announces orders not seen before (or back again). The first load only
     * remembers them.
     *
     * @return {Set<string>} the ids that are new this time
     */
    detectNew(orders) {
      const keys = orders.map((order) => this.arrivalKey(order));
      if (this.known === null) {
        this.known = new Set(keys);
        return new Set();
      }
      const fresh = orders.filter((order) => !this.known.has(this.arrivalKey(order)));
      keys.forEach((key) => this.known.add(key));

      if (fresh.length) {
        const text = fill(this.dataset.msgNew, { number: fresh.map((order) => order.number).join(', ') });
        this.toast(text);
        if (this.soundOn) bell.ring();
        if ('Notification' in window && Notification.permission === 'granted' && document.hidden) {
          try {
            new Notification(text, { tag: `kiosk-${this.constructor.role}` });
          } catch (error) {
            /* some browsers only allow notifications from a service worker */
          }
        }
      }
      return new Set(fresh.map((order) => order.id));
    }

    toast(text) {
      if (!this.toastBox) return;
      this.toastBox.querySelector('[data-staff-toast-text]').textContent = text;
      this.toastBox.hidden = false;
      clearTimeout(this.toastTimer);
      this.toastTimer = setTimeout(() => (this.toastBox.hidden = true), 4000);
    }

    showError(message, permanent = false) {
      if (!this.errorBox) return;
      this.errorBox.textContent = message || '';
      this.errorBox.hidden = !message;
      if (permanent) clearTimeout(this.timer);
    }

    linesList(order, withPrices) {
      return h(
        'ul',
        { class: 'kiosk-order__lines', role: 'list' },
        order.lines.map((line) =>
          h('li', { class: 'kiosk-order__line' }, [
            h('div', { class: 'kiosk-order__line-main' }, [
              h('span', { class: 'kiosk-order__line-title', text: `${line.quantity} × ${line.title}` }),
              variantText(line) && h('span', { class: 'kiosk-order__line-variant', text: variantText(line) }),
              line.note && h('span', { class: 'kiosk-order__line-note', text: line.note }),
            ]),
            withPrices && linePrice(line, 'kiosk-order__line-price'),
          ]),
        ),
      );
    }
  }

  /* ------------------------------------------------------------------ */
  /* Cashier                                                             */
  /* ------------------------------------------------------------------ */

  class KioskCashier extends StaffScreen {
    static role = 'cashier';

    connectedCallback() {
      super.connectedCallback();
      this.list = this.querySelector('[data-cashier-list]');
      this.cards = new Map(); // id → <li>
      this.orders = new Map(); // id → order (for the receipt)
      this.busy = new Set(); // ids with a request running
      this.confirming = null;

      this.list.addEventListener('click', (event) => {
        const button = event.target.closest('[data-action]');
        if (!button) return;
        const id = button.closest('[data-order-id]').dataset.orderId;
        const action = button.dataset.action;
        if (action === 'ask-cancel') this.setConfirming(id);
        else if (action === 'keep') this.setConfirming(null);
        else this.settle(id, action);
      });
    }

    /** A sent-back order rings again, even if this screen saw it before. */
    arrivalKey(order) {
      return `${order.id}|${order.returned_at || ''}`;
    }

    /** pending: a new cash order · cash: a paid cash order sent back · card: a card order sent back. */
    kindOf(order) {
      if (!order.returned_at) return 'pending';
      return order.payment_method === 'card' ? 'card' : 'cash';
    }

    setConfirming(id) {
      this.confirming = id;
      for (const [cardId, card] of this.cards) {
        card.querySelector('.kiosk-order__confirm').hidden = cardId !== id;
        card.querySelector('.kiosk-order__actions').hidden = cardId === id;
      }
    }

    async refresh() {
      const { data: orders } = await this.api('/cashier/orders');
      this.querySelector('[data-staff-loading]').hidden = true;
      const fresh = this.detectNew(orders);
      this.render(orders, fresh);
    }

    render(orders, fresh) {
      const ids = new Set(orders.map((order) => order.id));

      for (const [id, card] of this.cards) {
        if (!ids.has(id) && !this.busy.has(id)) {
          card.remove();
          this.cards.delete(id);
          this.orders.delete(id);
        }
      }

      orders.forEach((order, index) => {
        this.orders.set(order.id, order);
        let card = this.cards.get(order.id);
        // The same order can come back in another state (e.g. sent back by the kitchen).
        if (card && card.dataset.kind !== this.kindOf(order) && !this.busy.has(order.id)) {
          card.remove();
          card = null;
        }
        if (!card) {
          card = this.card(order);
          this.cards.set(order.id, card);
        }
        if (fresh.has(order.id)) card.classList.add('is-new');
        if (this.list.children[index] !== card) this.list.insertBefore(card, this.list.children[index] || null);
      });

      this.updateCount();
    }

    updateCount() {
      const count = this.cards.size;
      this.querySelector('[data-staff-empty]').hidden = count > 0;
      this.countBox.textContent = count === 1 ? this.dataset.labelWaitingOne : fill(this.dataset.labelWaitingMany, { count });
    }

    card(order) {
      const d = this.dataset;
      const kind = this.kindOf(order);
      const text = {
        pending: { badge: 'pending', total: d.labelTotal, stop: d.labelCancel, go: d.labelPaid, goAction: 'paid', question: d.labelConfirmCancel, yes: d.labelYesCancel },
        cash: { badge: 'cashier', total: d.labelTotalCollected, stop: d.labelCancel, go: d.labelReturn, goAction: 'return', question: d.labelConfirmCancelReturned, yes: d.labelYesCancel },
        card: { badge: 'visa', total: d.labelTotalCard, stop: d.labelRefund, go: d.labelReturn, goAction: 'return', question: d.labelConfirmRefund, yes: d.labelYesRefund },
      }[kind];
      const classes = ['kiosk-order', 'kiosk-order--cashier'];
      if (kind !== 'pending') classes.push('is-returned');

      return h('li', { class: classes.join(' '), dataset: { orderId: order.id, kind } }, [
        kind !== 'pending' &&
          h('p', { class: 'kiosk-order__returned' }, [h('span', { 'aria-hidden': 'true', text: '↺' }), fill(d.labelSentBack, { time: timeOf(order.returned_at) })]),
        h('div', { class: 'kiosk-order__top' }, [
          h('div', { class: 'kiosk-order__id' }, [
            h('div', { class: 'kiosk-order__number-row' }, [h('span', { class: 'kiosk-order__number', text: order.number }), badge(this, text.badge)]),
            h('span', { class: 'kiosk-order__meta', text: `${timeOf(order.created_at)} · ${order.kiosk}` }),
          ]),
          h('div', { class: 'kiosk-order__customer kiosk-order__customer--end' }, [
            h('span', { class: 'kiosk-order__customer-name', text: order.customer.name }),
            h('span', { class: 'kiosk-order__customer-phone', text: order.customer.phone }),
          ]),
        ]),
        this.linesList(order, true),
        ...discountRows(order, 'kiosk-order__discount'),
        h('div', { class: 'kiosk-order__total' }, [h('span', { text: text.total }), h('strong', { text: order.total.formatted })]),
        h('p', { class: 'kiosk-alert kiosk-alert--error kiosk-order__error', role: 'alert', hidden: true }),
        h('div', { class: 'kiosk-order__confirm', hidden: true }, [
          h('span', { text: fill(text.question, { number: order.number }) }),
          h('div', { class: 'kiosk-order__confirm-actions' }, [
            h('button', { type: 'button', class: 'kiosk-button kiosk-button--outline kiosk-order__button', dataset: { action: 'keep' }, text: d.labelKeep }),
            h('button', { type: 'button', class: 'kiosk-button kiosk-order__button kiosk-order__button--danger', dataset: { action: 'cancel' }, text: text.yes }),
          ]),
        ]),
        h('div', { class: 'kiosk-order__actions' }, [
          h('button', { type: 'button', class: 'kiosk-button kiosk-order__button kiosk-order__button--danger-outline', dataset: { action: 'ask-cancel' }, text: text.stop }),
          h('button', { type: 'button', class: 'kiosk-button kiosk-order__button kiosk-order__button--success', dataset: { action: text.goAction }, text: text.go }),
        ]),
      ]);
    }

    /** action: paid | return | cancel (a card order sent back is refunded by "cancel"). */
    async settle(id, action) {
      if (this.busy.has(id)) return;
      const card = this.cards.get(id);
      const kind = card.dataset.kind;
      const number = card.querySelector('.kiosk-order__number').textContent;
      const errorBox = card.querySelector('.kiosk-order__error');

      this.busy.add(id);
      card.classList.add('is-busy');
      card.querySelectorAll('button').forEach((button) => (button.disabled = true));
      errorBox.hidden = true;

      try {
        await this.api(`/cashier/orders/${encodeURIComponent(id)}/${action}`, { method: 'POST' });
        const message = {
          paid: this.dataset.msgPaid,
          return: this.dataset.msgReturned,
          cancel: kind === 'card' ? this.dataset.msgRefunded : this.dataset.msgCancelled,
        }[action];
        this.toast(fill(message, { number }));
        if (action === 'paid') this.printReceipt(this.orders.get(id));
        this.removeCard(id);
      } catch (error) {
        if (error.code === 'already_handled') {
          this.toast(error.message);
          this.removeCard(id);
        } else {
          errorBox.textContent = error.message;
          errorBox.hidden = false;
          card.classList.remove('is-busy');
          card.querySelectorAll('button').forEach((button) => (button.disabled = false));
        }
      } finally {
        this.busy.delete(id);
        if (this.confirming === id) this.setConfirming(null);
      }
    }

    removeCard(id) {
      this.cards.get(id)?.remove();
      this.cards.delete(id);
      this.orders.delete(id);
      this.updateCount();
    }

    /** Fills the off-screen 80 mm receipt with a paid order and prints it ("PAID AT CASHIER"). */
    printReceipt(order) {
      const receipt = this.querySelector('[data-cashier-receipt]');
      if (!order || !receipt || receipt.dataset.printOnPaid === 'false') return;
      // One receipt at a time, so two quick "Paid" taps print two receipts, not the last one twice.
      // The short wait lets the toast and the card removal paint first (print() blocks the page).
      this.printing = (this.printing || Promise.resolve()).then(
        () =>
          new Promise((resolve) => {
            setTimeout(() => {
              this.fillReceipt(receipt, order);
              window.print();
              resolve();
            }, 300);
          }),
      );
    }

    fillReceipt(receipt, order) {
      const set = (selector, text) => {
        const element = receipt.querySelector(selector);
        if (element) element.textContent = text || '';
      };
      const phone = String(order.customer.phone || '');
      const maskedPhone = phone.length > 6 ? `${phone.slice(0, 3)}•••••${phone.slice(-3)}` : phone;

      set('[data-receipt-branch]', this.branch);
      set('[data-receipt-date]', new Date().toLocaleString([], { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }));
      set('[data-receipt-number]', order.number);
      set('[data-receipt-customer]', [order.customer.name, maskedPhone].filter(Boolean).join(' · '));
      set('[data-receipt-total]', order.total.formatted);
      const discounts = receipt.querySelector('[data-receipt-discounts]');
      if (discounts) discounts.replaceChildren(...discountRows(order, 'kiosk-receipt__row', receipt.dataset.labelSubtotal || 'Subtotal'));
      set('[data-receipt-tax]', order.tax ? order.tax.formatted : '');
      receipt.querySelector('[data-receipt-tax-row]').hidden = !order.tax;

      receipt.querySelector('[data-receipt-lines]').replaceChildren(
        ...order.lines.map((line) =>
          h('div', { class: 'kiosk-receipt__line' }, [
            h('div', { class: 'kiosk-receipt__row' }, [
              h('span', { text: `${line.quantity} ${line.title}` }),
              linePrice(line),
            ]),
            variantText(line) && h('span', { class: 'kiosk-receipt__sub', text: variantText(line) }),
            line.note && h('span', { class: 'kiosk-receipt__sub', text: `* ${line.note}` }),
          ]),
        ),
      );
    }
  }

  /* ------------------------------------------------------------------ */
  /* Kitchen board                                                       */
  /* ------------------------------------------------------------------ */

  const STATUSES = ['new', 'in_progress', 'ready', 'completed'];

  class KioskOrderManagement extends StaffScreen {
    static role = 'kitchen';

    connectedCallback() {
      super.connectedCallback();
      const d = this.dataset;
      this.board = this.querySelector('[data-board]');
      this.orders = new Map(); // id → order
      this.fresh = new Map(); // id → time it arrived (highlighted for a while)
      this.pending = new Set(); // ids being moved
      this.confirming = null; // id asking "Send to cashier?"
      this.newestFirst = false;
      this.range = 'today';
      this.columns = STATUSES.filter(
        (status) => (status !== 'in_progress' || d.showInProgress !== 'false') && (status !== 'ready' || d.showReady !== 'false'),
      );
      this.titles = { new: d.colNew, in_progress: d.colInProgress, ready: d.colReady, completed: d.colCompleted };

      this.querySelector('[data-board-range]').addEventListener('change', (event) => {
        this.range = event.target.value;
        this.known = null; // changing the days must not ring for old orders
        this.orders.clear();
        this.render();
        this.refreshNow();
      });

      const sort = this.querySelector('[data-board-sort]');
      sort.addEventListener('click', () => {
        this.newestFirst = !this.newestFirst;
        sort.querySelector('[data-board-sort-oldest]').hidden = this.newestFirst;
        sort.querySelector('[data-board-sort-newest]').hidden = !this.newestFirst;
        this.render();
      });

      this.board.addEventListener('click', (event) => {
        if (this.justDragged) return;
        const button = event.target.closest('[data-move-to], [data-send]');
        if (!button) return;
        const id = button.closest('[data-order-id]').dataset.orderId;
        if (button.dataset.moveTo) this.move(id, button.dataset.moveTo);
        else if (button.dataset.send === 'ask') this.setConfirming(id);
        else if (button.dataset.send === 'keep') this.setConfirming(null);
        else if (button.dataset.send === 'yes') this.sendToCashier(id);
      });

      this.setUpDragging();
      this.render();
    }

    /** An order the cashier returned to the kitchen rings again. */
    arrivalKey(order) {
      return `${order.id}|${order.kitchen_received_at || ''}`;
    }

    setConfirming(id) {
      this.confirming = id;
      if (!this.drag) this.render();
    }

    dateRange() {
      if (this.range === 'yesterday') return { from: localDay(1), to: localDay(1) };
      if (this.range === 'week') return { from: localDay(6), to: localDay(0) };
      return { from: localDay(0), to: localDay(0) };
    }

    async refresh() {
      const { from, to } = this.dateRange();
      const { data: orders } = await this.api(`/kitchen/orders?from=${from}&to=${to}`);
      const arrived = this.detectNew(orders);
      arrived.forEach((id) => this.fresh.set(id, Date.now()));

      const ids = new Set(orders.map((order) => order.id));
      for (const id of this.orders.keys()) if (!ids.has(id) && !this.pending.has(id)) this.orders.delete(id);
      // An order being moved keeps the column it is going to until Laravel answers.
      orders.forEach((order) => {
        if (!this.pending.has(order.id)) this.orders.set(order.id, order);
      });

      if (!this.drag) this.render();
    }

    /** The visible column of a status (a hidden column's orders show in the one before it). */
    columnOf(status) {
      let index = STATUSES.indexOf(status);
      while (index > 0 && !this.columns.includes(STATUSES[index])) index -= 1;
      return STATUSES[Math.max(0, index)];
    }

    render() {
      const now = Date.now();
      for (const [id, at] of this.fresh) if (now - at > FRESH_MS) this.fresh.delete(id);

      const scroll = {};
      this.board.querySelectorAll('[data-column]').forEach((column) => {
        scroll[column.dataset.column] = column.querySelector('.kiosk-board__cards').scrollTop;
      });

      const sorted = [...this.orders.values()].sort((a, b) => {
        const difference = new Date(a.created_at) - new Date(b.created_at);
        return this.newestFirst ? -difference : difference;
      });

      const columns = this.columns.map((status, index) => {
        const orders = sorted.filter((order) => this.columnOf(order.kitchen_status) === status);
        const cards = h('div', { class: 'kiosk-board__cards' }, orders.map((order) => this.card(order, index)));
        if (!orders.length) cards.append(h('p', { class: 'kiosk-board__empty', text: this.dataset.labelEmpty }));

        return h('section', { class: 'kiosk-board__column', dataset: { column: status }, 'aria-label': this.titles[status] }, [
          h('div', { class: 'kiosk-board__column-head' }, [
            h('h2', { class: 'kiosk-board__column-title', text: this.titles[status] }),
            h('span', { class: 'kiosk-board__column-count', text: String(orders.length) }),
          ]),
          cards,
        ]);
      });

      this.board.style.setProperty('--kiosk-board-columns', String(this.columns.length));
      this.board.replaceChildren(...columns);
      this.board.querySelectorAll('[data-column]').forEach((column) => {
        column.querySelector('.kiosk-board__cards').scrollTop = scroll[column.dataset.column] || 0;
      });

      const inKitchen = sorted.filter((order) => order.kitchen_status !== 'completed').length;
      this.countBox.textContent = fill(this.dataset.labelCount, { count: inKitchen });
    }

    nextLabel(columnIndex) {
      const next = this.columns[columnIndex + 1];
      if (next === 'completed') return this.dataset.labelComplete;
      if (columnIndex === 0) return this.dataset.labelAccept;
      if (next === 'ready') return this.dataset.labelReady;
      return this.titles[next];
    }

    card(order, columnIndex) {
      const d = this.dataset;
      const status = this.columns[columnIndex];
      const done = status === 'completed';
      const next = this.columns[columnIndex + 1];
      const previous = done ? null : this.columns[columnIndex - 1];
      const busy = this.pending.has(order.id);
      const confirming = !done && this.confirming === order.id;

      const classes = ['kiosk-order', 'kiosk-order--kitchen'];
      if (done) classes.push('is-done');
      if (busy) classes.push('is-busy');
      if (this.fresh.has(order.id) && order.kitchen_status === 'new') classes.push('is-new');

      return h('article', { class: classes.join(' '), dataset: { orderId: order.id, draggable: done || busy ? 'false' : 'true' } }, [
        h('div', { class: 'kiosk-order__top' }, [
          h('div', { class: 'kiosk-order__id' }, [
            h('span', { class: 'kiosk-order__number', text: order.number }),
            h('span', { class: 'kiosk-order__meta', text: timeOf(order.created_at) }),
            badge(this, paidKind(order)),
          ]),
          !done &&
            h('div', { class: 'kiosk-order__top-actions' }, [
              next && h('button', { type: 'button', class: 'kiosk-order__next', dataset: { moveTo: next }, disabled: busy, text: this.nextLabel(columnIndex) }),
              !confirming && h('button', { type: 'button', class: 'kiosk-order__send', dataset: { send: 'ask' }, disabled: busy, text: d.labelSend }),
            ]),
          done && h('span', { class: 'kiosk-order__done', text: `✓ ${d.labelDone}` }),
        ]),
        confirming &&
          h('div', { class: 'kiosk-order__send-confirm' }, [
            h('span', { text: fill(d.labelSendQuestion, { number: order.number }) }),
            h('div', { class: 'kiosk-order__confirm-actions' }, [
              h('button', { type: 'button', class: 'kiosk-button kiosk-button--outline kiosk-order__button', dataset: { send: 'keep' }, text: d.labelKeep }),
              h('button', { type: 'button', class: 'kiosk-button kiosk-order__button kiosk-order__button--danger', dataset: { send: 'yes' }, text: d.labelSendYes }),
            ]),
          ]),
        h('div', { class: 'kiosk-order__section' }, [
          h('span', { class: 'kiosk-order__label', text: d.labelItems }),
          this.linesList(order, false),
        ]),
        d.showCustomer !== 'false' &&
          h('div', { class: 'kiosk-order__section' }, [
            h('span', { class: 'kiosk-order__label', text: d.labelCustomer }),
            h('span', { class: 'kiosk-order__customer-name', text: order.customer.name }),
            h('span', { class: 'kiosk-order__customer-phone', text: order.customer.phone }),
          ]),
        h('div', { class: 'kiosk-order__bottom' }, [
          h('span', { class: 'kiosk-order__date', text: dateOf(order.created_at) }),
          previous &&
            h('button', { type: 'button', class: 'kiosk-order__back', dataset: { moveTo: previous }, disabled: busy, text: `↺ ${fill(d.labelMoveTo, { column: this.titles[previous] })}` }),
        ]),
      ]);
    }

    async move(id, to) {
      const order = this.orders.get(id);
      if (!order || this.pending.has(id) || order.kitchen_status === 'completed') return;
      if (this.columnOf(order.kitchen_status) === to) return;

      const before = order.kitchen_status;
      this.orders.set(id, { ...order, kitchen_status: to });
      this.fresh.delete(id);
      this.pending.add(id);
      this.render();

      try {
        const { data } = await this.api(`/kitchen/orders/${encodeURIComponent(id)}/status`, { method: 'POST', body: { status: to } });
        this.orders.set(id, data);
      } catch (error) {
        this.orders.set(id, { ...order, kitchen_status: before });
        this.toast(error.message);
        if (error.code === 'already_completed') this.refreshNow();
      } finally {
        this.pending.delete(id);
        if (!this.drag) this.render();
      }
    }

    /** Takes the order off the board; it waits at the cashier. */
    async sendToCashier(id) {
      const order = this.orders.get(id);
      if (!order || this.pending.has(id)) return;
      this.confirming = null;
      this.pending.add(id);
      this.render();

      try {
        await this.api(`/kitchen/orders/${encodeURIComponent(id)}/send-to-cashier`, { method: 'POST' });
        this.orders.delete(id);
        this.fresh.delete(id);
        this.toast(fill(this.dataset.msgSent, { number: order.number }));
      } catch (error) {
        this.toast(error.message);
        if (error.code === 'already_completed' || error.code === 'not_in_kitchen') this.refreshNow();
      } finally {
        this.pending.delete(id);
        if (!this.drag) this.render();
      }
    }

    /* ---------------- drag and drop (mouse + touch) ---------------- */

    setUpDragging() {
      // Touch: a swipe scrolls; press and hold ~0.5 s, then drag. Mouse: drag right away.
      this.board.addEventListener('pointerdown', (event) => this.pointerDown(event));
      this.board.addEventListener('pointermove', (event) => this.pointerMove(event));
      this.board.addEventListener('pointerup', (event) => this.pointerUp(event));
      this.board.addEventListener('pointercancel', () => this.cancelPress());
      // Released outside the board (no capture yet): forget the press.
      window.addEventListener('pointerup', (event) => {
        if (!this.drag && this.press && event.pointerId === this.press.pointerId) this.cancelPress();
      });
      // Once a drag has started, the finger must not scroll the column.
      this.board.addEventListener('touchmove', (event) => this.drag && event.cancelable && event.preventDefault(), { passive: false });
      this.board.addEventListener('contextmenu', (event) => event.target.closest('.kiosk-order') && event.preventDefault());
    }

    pointerDown(event) {
      if (event.button > 0 || event.target.closest('button')) return;
      const card = event.target.closest('[data-order-id]');
      if (!card || card.dataset.draggable !== 'true') return;

      this.press = { card, id: card.dataset.orderId, x: event.clientX, y: event.clientY, pointerId: event.pointerId, type: event.pointerType };
      if (event.pointerType !== 'mouse') {
        card.classList.add('is-pressing');
        this.press.timer = setTimeout(() => this.startDrag(event.clientX, event.clientY), LONG_PRESS_MS);
      }
    }

    pointerMove(event) {
      if (this.drag) {
        event.preventDefault();
        this.moveGhost(event.clientX, event.clientY);
        return;
      }
      if (!this.press || event.pointerId !== this.press.pointerId) return;
      const distance = Math.hypot(event.clientX - this.press.x, event.clientY - this.press.y);
      if (this.press.type === 'mouse') {
        if (distance > MOUSE_SLOP_PX) this.startDrag(event.clientX, event.clientY);
      } else if (distance > TOUCH_SLOP_PX) {
        this.cancelPress(); // the finger is scrolling
      }
    }

    pointerUp(event) {
      if (this.drag) {
        this.drop(event.clientX, event.clientY);
        return;
      }
      this.cancelPress();
    }

    cancelPress() {
      if (this.press) {
        clearTimeout(this.press.timer);
        this.press.card.classList.remove('is-pressing');
        this.press = null;
      }
      if (this.drag) this.endDrag();
    }

    startDrag(x, y) {
      const press = this.press;
      if (!press) return;
      clearTimeout(press.timer);
      press.card.classList.remove('is-pressing');

      const rect = press.card.getBoundingClientRect();
      const ghost = press.card.cloneNode(true);
      ghost.classList.add('kiosk-order--ghost');
      ghost.style.width = `${rect.width}px`;
      document.body.append(ghost);

      this.drag = { id: press.id, card: press.card, ghost, offsetX: x - rect.left, offsetY: y - rect.top, target: null };
      press.card.classList.add('is-dragging');
      try {
        this.board.setPointerCapture(press.pointerId);
      } catch (error) {
        /* not every browser can capture here */
      }
      if (navigator.vibrate) navigator.vibrate(25);
      this.moveGhost(x, y);
    }

    moveGhost(x, y) {
      const { ghost, offsetX, offsetY } = this.drag;
      ghost.style.transform = `translate(${x - offsetX}px, ${y - offsetY}px) rotate(2deg)`;

      const column = document.elementFromPoint(x, y)?.closest('[data-column]');
      const target = column && this.board.contains(column) ? column.dataset.column : null;
      if (target !== this.drag.target) {
        this.board.querySelectorAll('[data-column]').forEach((element) => element.classList.toggle('is-drop-target', element.dataset.column === target));
        this.drag.target = target;
      }

      // Scroll the column under the finger when the card is held near its top or bottom.
      if (column) {
        const list = column.querySelector('.kiosk-board__cards');
        const box = list.getBoundingClientRect();
        if (y > box.bottom - 60) list.scrollTop += 12;
        else if (y < box.top + 60) list.scrollTop -= 12;
      }
    }

    drop() {
      const { id, target } = this.drag;
      this.endDrag();
      // A tap-like release after a drag must not also press a button.
      this.justDragged = true;
      setTimeout(() => (this.justDragged = false), 300);
      if (target) this.move(id, target);
    }

    endDrag() {
      if (!this.drag) return;
      this.drag.ghost.remove();
      this.drag.card.classList.remove('is-dragging');
      this.board.querySelectorAll('.is-drop-target').forEach((element) => element.classList.remove('is-drop-target'));
      this.drag = null;
      this.press = null;
      this.render();
    }
  }

  /* ------------------------------------------------------------------ */
  /* Cashier history                                                     */
  /* ------------------------------------------------------------------ */

  /**
   * Closed orders of the branch, read only. A typed order number finds the order whatever
   * the date, payment and status filters say; otherwise the filters apply.
   */
  class KioskCashierHistory extends HTMLElement {
    connectedCallback() {
      if (this.ready) return;
      this.ready = true;
      this.proxyPath = cleanProxyPath(this.dataset.proxyPath);
      this.range = 'today';
      this.request = 0;

      this.search = this.querySelector('[data-history-search]');
      this.rows = this.querySelector('[data-history-rows]');
      this.summary = this.querySelector('[data-history-summary]');
      this.errorBox = this.querySelector('[data-staff-error]');
      this.filters = this.querySelector('[data-history-filters]');

      this.search.addEventListener('input', () => {
        clearTimeout(this.typing);
        this.typing = setTimeout(() => this.load(), 300);
      });
      this.querySelectorAll('[data-history-range]').forEach((button) =>
        button.addEventListener('click', () => {
          this.range = button.dataset.historyRange;
          this.load();
        }),
      );
      this.querySelectorAll('[data-history-payment], [data-history-status]').forEach((box) => box.addEventListener('change', () => this.load()));
      document.addEventListener('visibilitychange', () => !document.hidden && this.load());

      this.showBranch();
      this.load();
    }

    async showBranch() {
      try {
        const { data } = await callApi(this.proxyPath, '/session');
        const branch = this.querySelector('[data-staff-branch]');
        if (branch) branch.textContent = data.branch || '';
      } catch (error) {
        /* the list below shows the error */
      }
    }

    checked(attribute) {
      return [...this.querySelectorAll(`[${attribute}]`)].filter((box) => box.checked).map((box) => box.value);
    }

    async load() {
      const number = this.search.value.replace(/\D/g, '');
      const payments = this.checked('data-history-payment');
      const statuses = this.checked('data-history-status');
      const searching = number !== '';

      this.filters.classList.toggle('is-ignored', searching);
      this.querySelectorAll('[data-history-range]').forEach((button) =>
        button.setAttribute('aria-pressed', String(!searching && button.dataset.historyRange === this.range)),
      );

      if (!searching && (!payments.length || !statuses.length)) {
        this.show([], this.dataset.emptyFilters);
        return;
      }

      const query = searching
        ? `number=${number}`
        : `range=${this.range}&payment=${payments.join(',')}&status=${statuses.join(',')}`;
      const request = ++this.request;
      this.rows.setAttribute('aria-busy', 'true');

      try {
        const { data } = await callApi(this.proxyPath, `/cashier/history?${query}`);
        if (request !== this.request) return; // a newer search started meanwhile
        this.errorBox.hidden = true;
        this.show(data, searching ? fill(this.dataset.emptyNumber, { number }) : this.dataset.emptyFilters);
        const rangeLabel = this.querySelector(`[data-history-range="${this.range}"]`)?.textContent.trim() || '';
        this.summary.textContent = searching
          ? fill(this.dataset.summarySearch, { number, count: data.length })
          : fill(data.length === 1 && this.dataset.summaryOne ? this.dataset.summaryOne : this.dataset.summary, { count: data.length, range: rangeLabel });
      } catch (error) {
        if (request !== this.request) return;
        this.errorBox.textContent = error.message;
        this.errorBox.hidden = false;
      } finally {
        if (request === this.request) this.rows.removeAttribute('aria-busy');
      }
    }

    show(orders, emptyText) {
      if (!orders.length) {
        this.rows.replaceChildren(h('p', { class: 'kiosk-history__empty', text: emptyText }));
        this.summary.textContent = '';
        return;
      }
      this.rows.replaceChildren(...orders.map((order) => this.row(order)));
    }

    row(order) {
      const kind = order.closed === 'completed' ? paidKind(order) : order.closed;
      const items = order.lines.map((line) => `${line.quantity} × ${line.title}`).join(' · ');
      return h('div', { class: `kiosk-history__row${order.closed === 'completed' ? '' : ' is-closed-off'}`, role: 'row' }, [
        h('div', { class: 'kiosk-history__cell kiosk-history__order', role: 'cell' }, [
          h('span', { class: 'kiosk-history__number', text: order.number }),
          badge(this, kind),
        ]),
        h('div', { class: 'kiosk-history__cell kiosk-history__when', role: 'cell' }, [
          h('strong', { text: timeOf(order.closed_at) }),
          h('span', { text: dateOf(order.closed_at) }),
        ]),
        h('div', { class: 'kiosk-history__cell kiosk-history__items', role: 'cell', text: items }),
        h('div', { class: 'kiosk-history__cell kiosk-history__customer', role: 'cell' }, [
          h('strong', { text: order.customer.name }),
          h('span', { text: order.customer.phone }),
        ]),
        h('div', { class: 'kiosk-history__cell kiosk-history__total', role: 'cell' }, [
          h('strong', { text: order.total.formatted }),
          hasDiscount(order) &&
            h('span', {
              class: 'kiosk-history__discount',
              text: `${order.discount_code ? `Coupon ${order.discount_code}` : order.discounts.map((d) => d.label).join(' + ')} · −${order.discount_total.formatted}`,
            }),
        ]),
      ]);
    }
  }

  if (!customElements.get('kiosk-cashier')) customElements.define('kiosk-cashier', KioskCashier);
  if (!customElements.get('kiosk-cashier-history')) customElements.define('kiosk-cashier-history', KioskCashierHistory);
  if (!customElements.get('kiosk-order-management')) customElements.define('kiosk-order-management', KioskOrderManagement);
})();
