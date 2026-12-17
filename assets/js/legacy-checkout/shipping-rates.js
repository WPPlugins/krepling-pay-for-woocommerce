'use strict';

{
  const namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  /** @typedef {{rate_id:string, selected:boolean, name:string, price:string, taxes:string}} Rate */
  /** @typedef {{package_id:number|string, name:string, shipping_rates:Rate[]}} Package */
  /** @typedef {{shipping_rates:Package[], totals:Record<string,string|null> & {currency_minor_unit:number}}} Quote */
  /** @typedef {{package_id:number|string, rate_id:string}} Choice */

  /** @param {Rate} rate @returns {number} */
  function cost(rate) {
    if (!/^\d+$/.test(rate.price) || !/^\d+$/.test(rate.taxes)) throw new Error('Invalid shipping rate');
    const value = Number(rate.price) + Number(rate.taxes);
    if (!Number.isSafeInteger(value) || value < 0) throw new Error('Invalid shipping rate');
    return value;
  }

  /** @param {Rate} rate @param {Quote['totals']} totals @param {string} free @returns {string} */
  function price(rate, totals, free) {
    const value = cost(rate);
    if (!value) return free;
    const digits = totals.currency_minor_unit;
    const amount = String(value).padStart(digits + 1, '0');
    const whole = digits ? amount.slice(0, -digits) : amount;
    const fraction = digits ? totals.currency_decimal_separator + amount.slice(-digits) : '';
    const grouped = whole.replace(/\B(?=(\d{3})+(?!\d))/g, () => totals.currency_thousand_separator);
    return totals.currency_prefix + grouped + fraction + totals.currency_suffix;
  }

  /** @param {Package} group @param {Quote} cart @param {string} free @returns {HTMLFieldSetElement} */
  function options(group, cart, free) {
    const list = document.createElement('fieldset');
    const legend = document.createElement('legend');
    legend.textContent = group.name;
    if (cart.shipping_rates.length === 1) legend.className = 'screen-reader-text';
    list.append(legend);
    for (const rate of group.shipping_rates) {
      const row = document.createElement('label');
      const radio = document.createElement('input');
      radio.type = 'radio';
      radio.name = 'kp-shipping-' + group.package_id;
      radio.value = rate.rate_id;
      radio.checked = rate.selected;
      const name = document.createElement('span');
      name.textContent = rate.name;
      row.append(radio, name, price(rate, cart.totals, free));
      list.append(row);
    }
    return list;
  }

  /** @param {Package} group @param {string|undefined} choice @returns {Rate} */
  function preferred(group, choice) {
    const rates = group.shipping_rates;
    return rates.find(rate => rate.rate_id === choice) ||
      rates.reduce((best, rate) => cost(rate) < cost(best) ? rate : best);
  }

  /** @param {HTMLElement} section @param {() => void} submit @returns {{changes:(cart:Quote)=>Choice[], render:(cart:Quote)=>void, hide:()=>void}} */
  namespace.shippingRates = function (section, submit) {
    /** @type {Map<string,string>} */
    const choices = new Map(Object.entries(JSON.parse(section.dataset.kpRates || '{}')));
    const selector = section.lastElementChild;
    section.addEventListener('change', event => {
      const radio = event.target;
      if (!(radio instanceof HTMLInputElement) || !radio.checked) return;
      choices.set(radio.name.slice('kp-shipping-'.length), radio.value);
      submit();
    });

    /** @param {Quote} cart @returns {Choice[]} */
    function changes(cart) {
      return cart.shipping_rates.flatMap(group => {
        if (!group.shipping_rates.length) return [];
        const rate = preferred(group, choices.get(String(group.package_id)));
        if (rate.selected) return [];
        return [{ package_id: group.package_id, rate_id: rate.rate_id }];
      });
    }

    /** @param {Quote} cart @returns {void} */
    function render(cart) {
      const active = document.activeElement;
      const focused = section.contains(active);
      const groups = cart.shipping_rates.filter(group => group.shipping_rates.length);
      selector.replaceChildren(...groups.map(group => options(group, cart, section.dataset.free)));
      selector.hidden = !groups.length;
      for (const group of cart.shipping_rates) {
        const id = String(group.package_id);
        if (!group.shipping_rates.some(rate => rate.rate_id === choices.get(id))) choices.delete(id);
      }
      if (focused) {
        const inputs = Array.from(section.querySelectorAll('input'));
        inputs.find(input => input.name === active.name && input.value === active.value)?.focus({ preventScroll: true });
      }
    }

    return { changes, render, hide: () => { selector.hidden = true; } };
  };

  /** @typedef {(panel:HTMLElement, path:string, address:Destination, payload?:object)=>Promise<Cart>} CartRequest */
  /** @param {Cart} cart @param {Choice} choice @returns {boolean} */
  function selected(cart, choice) {
    const group = cart.shipping_rates.find(item => item.package_id === choice.package_id);
    return !!group?.shipping_rates.some(rate => rate.selected && rate.rate_id === choice.rate_id);
  }

  /** @typedef {{panel:HTMLElement, rates:ReturnType<typeof namespace.shippingRates>, confirmed:string, cart?:Cart}} Delivery */
  /** @typedef {{address:Destination, key:string, retry:boolean, current:()=>boolean}} Update */

  /** @param {Delivery} delivery @param {Update} update @param {CartRequest} request @returns {Promise<Cart>} */
  namespace.confirmShipping = async function (delivery, update, request) {
    const { panel, rates, confirmed } = delivery;
    const { address, key, retry, current } = update;
    const restore = key === confirmed && !retry;
    let cart = delivery.cart;
    if (!cart || !restore) {
      const path = restore ? panel.dataset.cart : panel.dataset.kpDestination;
      cart = await request(panel, path, address);
    }
    const changes = rates.changes(cart);
    for (const change of changes) {
      if (!current()) break;
      cart = await request(panel, panel.dataset.selectRate, address, change);
    }
    if (current() && !changes.every(change => selected(cart, change))) {
      throw new Error('Unconfirmed shipping method');
    }
    delivery.cart = cart;
    delivery.confirmed = key;
    return cart;
  };
}
