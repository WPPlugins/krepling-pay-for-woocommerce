'use strict';

{
  const namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  /** @typedef {{order_summary:Record<string,string>, manual_address:Destination}} Model */
  /** @typedef {{viewModel:Model, selectedAddressId:number, deferWooRefresh:boolean, deliveryBlocked:boolean, deliveryPending:boolean, deliveryMessage:string}} State */
  /** @typedef {{getState:() => State, setState:(changes:Partial<State>) => void, subscribe:(fn:() => void) => void}} Store */
  /** @typedef {{showCartTotals:(values:Record<string,string>) => void}} Summary */
  /** @typedef {{line1:string, line2:string, city:string, state:string, zip:string, country:string}} Address */
  /** @typedef {{shipping:Address, billing:Address}} Destination */
  /** @typedef {{message:string, percent:number}} Progress */
  /** @typedef {{billing_address:Record<string,string>, shipping_address:Record<string,string>, extensions?:Record<string,Progress>} & Quote} Cart */

  // Shopper-facing text, translated in PHP (krepling_cart_destination_l10n, wp_localize_script);
  // the English copies are only a fallback. payments.js reads it from the namespace too.
  const text = Object.assign({
    updating: 'Calculating shipping options…',
    incomplete: 'Enter your delivery address to see available shipping methods.',
    noRate: 'No shipping methods are available for this address. Please check your address or contact the store for assistance.',
    invalid: 'Check your delivery address.',
    failed: 'Unable to load shipping methods.',
    changed: 'Your address or total changed. Review your order and try again.'
  }, window.kreplingCartDestinationL10n || {});
  namespace.cartDestinationText = text;

  /** @param {Address} value @returns {Record<string,string>} */
  function fields(value) {
    return {
      address_1: value.line1, address_2: value.line2, city: value.city,
      state: value.state, postcode: value.zip, country: value.country
    };
  }

  // Covers the response body too. AbortController + setTimeout rather than
  // AbortSignal's timeout helper, which Safari only has from 16 (iOS 15 still checks out).
  const UPDATE_TIMEOUT_MS = 12000;

  /**
   * Only core fields go to the cart session, never to saved or default addresses.
   * @param {HTMLElement} panel @param {string} path @param {Destination} address @param {object} [payload] @returns {Promise<Cart>}
   */
  async function request(panel, path, address, payload) {
    const url = new URL(path, location.href);
    if (url.origin !== location.origin) throw new Error('Invalid cart origin');
    if (path === panel.dataset.kpDestination) {
      payload = { shipping_address: fields(address.shipping), billing_address: fields(address.billing) };
    }
    const controller = new AbortController();
    const deadline = setTimeout(() => controller.abort(), UPDATE_TIMEOUT_MS);
    let cart;
    try {
      const response = await fetch(url, {
        signal: controller.signal,
        cache: 'no-store', method: payload ? 'POST' : 'GET', mode: 'same-origin', redirect: 'error',
        headers: {
          'Content-Type': 'application/json',
          Nonce: panel.dataset.cartNonce,
          'X-WP-Nonce': panel.dataset.restNonce
        },
        body: JSON.stringify(payload)
      });
      if (response.status === 400 && path === panel.dataset.kpDestination) throw new RangeError('Invalid destination');
      if (!response.ok) throw new Error('Cart update failed: ' + response.status);
      cart = await response.json();
    } finally {
      clearTimeout(deadline);
    }
    if (!matchesDestination(cart.shipping_address, address.shipping) ||
        !matchesDestination(cart.billing_address, address.billing)) {
      throw new Error('Unconfirmed destination');
    }
    return cart;
  }

  let regions;

  /** WooCommerce cleans address text with sanitize_text_field (runs of whitespace become one space).
   * @param {string} value @returns {string}
   */
  function normalized(value) {
    return value.trim().replace(/\s+/g, ' ').toUpperCase();
  }

  /**
   * The Store API saves postcodes formatted (wc_format_postcode): CA "V6B1A1" → "V6B 1A1",
   * GB "SW1A1AA" → "SW1A 1AA", US "941031234" → "94103-1234", PL/BR/JP get a hyphen,
   * IE a space, LV an "LV-" prefix. Compare them the way wc_normalize_postcode() does:
   * uppercase with no spaces or hyphens (and no LV prefix).
   * @param {string} value @param {string} country @returns {string}
   */
  function postcodeKey(value, country) {
    const key = value.toUpperCase().replace(/[\s-]+/g, '');
    return normalized(country) === 'LV' ? key.replace(/^LV/, '') : key;
  }

  /** Resolve codes against the store's WooCommerce list for this country only.
   * @param {string} state @param {string} country @returns {string}
   */
  function region(state, country) {
    const code = normalized(state);
    if (!regions) {
      const params = window.wc_country_select_params;
      regions = JSON.parse(((params && params.countries) || '{}').replace(/&quot;/g, '"'));
    }
    const states = regions[normalized(country)];
    return states && Object.prototype.hasOwnProperty.call(states, code) ? normalized(states[code]) : code;
  }

  /** @param {Record<string,string>} actual @param {Address} address @returns {boolean} */
  function matchesDestination(actual, address) {
    const expected = fields(address);
    return Object.entries(expected).every(([name, value]) => {
      if (typeof actual[name] !== 'string') return false;
      if (name === 'state') return region(actual.state, actual.country) === region(value, address.country);
      if (name === 'postcode') return postcodeKey(actual.postcode, address.country) === postcodeKey(value, address.country);
      return normalized(actual[name]) === normalized(value);
    });
  }

  /** @param {Cart} cart @param {string} currency @param {boolean} available @returns {Record<string,string>} */
  function amounts(cart, currency, available) {
    const totals = cart.totals;
    const digits = totals.currency_minor_unit;
    if (currency !== totals.currency_code || !Number.isInteger(digits)) throw new Error('Invalid currency');
    /** @param {string} value @returns {string} */
    function decimal(value) {
      if (!/^\d+$/.test(value)) throw new Error('Invalid amount');
      const padded = value.padStart(digits + 1, '0');
      return digits ? padded.slice(0, -digits) + '.' + padded.slice(-digits) : padded;
    }
    return {
      subtotal: decimal(totals.total_items), discount: decimal(totals.total_discount),
      shipping: available ? decimal(totals.total_shipping) : '—', tax: decimal(totals.total_tax),
      total: decimal(totals.total_price)
    };
  }

  /** @param {Destination} address @returns {string} */
  function keyOf(address) {
    return JSON.stringify(address, ['shipping', 'billing', 'line1', 'line2', 'city', 'state', 'zip', 'country']);
  }

  /** @param {Cart["extensions"]} extensions @returns {void} */
  function showCartProgress(extensions) {
    const block = document.querySelector('[data-kp-cart-progress]');
    if (!block) return;
    const data = extensions?.[block.dataset.kpCartProgress];
    block.hidden = true;
    if (!data || typeof data.message !== 'string' || !Number.isInteger(data.percent)) return;
    if (data.percent < 0 || data.percent > 100) return;

    const fill = block.querySelector('[role="progressbar"] > span');
    const label = block.querySelector('p');
    if (!fill || !label) return;
    label.textContent = data.message;
    fill.parentElement.setAttribute('aria-valuenow', String(data.percent));
    fill.style.width = data.percent + '%';
    block.classList.toggle('is-reached', data.percent === 100);
    block.hidden = false;
  }

  /** @param {Cart} cart @param {Store} store @param {Summary} summary @returns {boolean} */
  function present(cart, store, summary) {
    const model = store.getState().viewModel;
    const order = model.order_summary;
    const methods = cart.shipping_rates.map(group => group.shipping_rates.find(rate => rate.selected)?.rate_id);
    const available = methods.length > 0 && methods.every(Boolean);
    const next = amounts(cart, order.currency, available);
    next.shippingMethods = JSON.stringify(methods);
    showCartProgress(available ? cart.extensions : undefined);
    store.setState({ viewModel: { ...model, order_summary: { ...order, ...next } } });
    summary.showCartTotals(next);
    return available;
  }

  /**
   * @param {HTMLElement} panel
   * @param {Store} store
   * @param {() => Destination|null} read
   * @param {(value:Destination|null, key:string, retry:boolean) => void} submit
   * @returns {{latest:()=>string, rates:ReturnType<typeof namespace.shippingRates>}}
   */
  function watch(panel, store, read, submit) {
    const section = panel.closest('[data-kp-checkout-view]').querySelector('[data-kp-rates]');
    let timer;
    let signature = null;
    /** @param {boolean} retry @returns {void} */
    function schedule(retry = false) {
      clearTimeout(timer);
      timer = setTimeout(() => submit(read(), signature, retry), 350);
    }

    /** @returns {void} */
    function changed() {
      // A search phrase is not a committed street. Details or manual change commits it.
      const typing = store.getState().deferWooRefresh && document.activeElement?.id === 'registerSearchAddress';
      const address = typing ? null : read();
      const next = address ? keyOf(address) : '';
      if (signature === next) return;
      signature = next;
      rates.hide();
      status(panel, store, address ? 'updating' : 'incomplete');
      if (address) schedule();
      else clearTimeout(timer);
    }

    const rates = namespace.shippingRates(section, () => {
      status(panel, store, 'updating');
      submit(read(), signature, false);
    });
    watchCart(panel, () => {
      if (!panel.isConnected || !read()) return;
      status(panel, store, 'updating');
      schedule(true);
    });
    store.subscribe(changed);
    changed();
    return { latest: () => signature, rates };
  }

  /** @param {HTMLElement} panel @param {() => void} refresh @returns {void} */
  function watchCart(panel, refresh) {
    panel.querySelector('button').addEventListener('click', refresh);
    window.jQuery?.(document.body).off('updated_cart_totals.kpRates').on('updated_cart_totals.kpRates', refresh);
    window.jQuery?.(window).off('pageshow.kpRates').on('pageshow.kpRates', event => {
      if (event.originalEvent?.persisted) refresh();
    });
  }

  /** Only pending requests disable Pay. Otherwise a blocked cart shows its reason on press.
   * @param {HTMLElement} panel @param {Store} store @param {keyof typeof text | ''} key @param {boolean} [retry] @returns {void}
   */
  function status(panel, store, key, retry = false) {
    const message = key ? text[key] : '';
    panel.querySelector('span').textContent = message;
    panel.querySelector('button').hidden = !retry;
    panel.hidden = !message;
    store.setState({ deliveryBlocked: !!message, deliveryPending: key === 'updating', deliveryMessage: message });
  }

  /** @param {State} state @param {HTMLElement} panel @param {Destination|null} current @returns {string} */
  function initialKey(state, panel, current) {
    if (panel.dataset.hasRate !== '1') return '';
    if (current && state.selectedAddressId && state.selectedAddressId === Number(panel.dataset.sessionAddress)) {
      return keyOf(current);
    }
    return keyOf(state.viewModel.manual_address);
  }

  // The Woo session outlives a drawer instance. An abort cannot retract a write.
  let pending = Promise.resolve();
  let uncertain = false;

  /**
   * @param {HTMLElement} root
   * @param {Store} store
   * @param {() => Destination|null} read
   * @param {Summary} summary
   * @returns {void}
   */
  namespace.bindCartDestination = function (root, store, read, summary) {
    const panel = root?.closest('[data-kp-checkout-view]')?.querySelector('[data-kp-destination]');
    if (!panel || !summary) return;
    const confirmed = uncertain ? '' : initialKey(store.getState(), panel, read());
    let version = 0;
    const { latest, rates } = watch(panel, store, read, (address, key, retry) => {
      if (!address || !panel.isConnected) return;
      const revision = ++version;
      pending = pending.then(() => sync(address, key, retry, revision));
    });
    const delivery = { panel, rates, confirmed };

    /** @param {Destination} address @param {string} key @param {boolean} retry @param {number} revision @returns {Promise<void>} */
    async function sync(address, key, retry, revision) {
      /** @returns {boolean} */
      const current = () => panel.isConnected && key === latest() && version === revision;
      if (!current()) return;
      if (uncertain && !retry) {
        status(panel, store, 'failed', true);
        return;
      }
      uncertain = true;
      try {
        const cart = await namespace.confirmShipping(delivery, { address, key, retry, current }, request);
        uncertain = false;
        if (!current()) return;
        const available = present(cart, store, summary);
        rates.render(cart);
        status(panel, store, available ? '' : 'noRate');
      } catch (error) {
        uncertain = true;
        if (!current()) return;
        status(panel, store, error instanceof RangeError ? 'invalid' : 'failed', true);
      }
    }
  };
}
