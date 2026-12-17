'use strict';

{
  const namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};
  // The attribution logo URL comes from PHP (wp_localize_script, kreplingAddressMenu): the
  // script's own src can be rewritten by optimisation/CDN plugins, and document.currentScript
  // is null when the script is deferred, concatenated or run as a module.
  const logoUrl = (window.kreplingAddressMenu && window.kreplingAddressMenu.logoUrl) || '';
  let nextId = 0;

  /** @typedef {{text: string, place_id: string}} Suggestion */
  /** @typedef {{line1?: string, formatted_address?: string}} Place */
  /** @typedef {HTMLElement & {dismiss: () => void}} Menu */
  /** @typedef {HTMLInputElement & {_kpMenu: Menu}} AddressInput */

  /** @param {AddressInput} input @returns {HTMLElement} */
  function createList(input) {
    const list = document.createElement('div');
    list.id = 'kp-address-options-' + (++nextId);
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', input.labels[0]?.textContent.trim() || input.placeholder);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-controls', list.id);
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    // Places results shown without a Google map must carry the attribution: the logo, or
    // the name in text if the logo URL is missing.
    let logo;
    if (logoUrl) {
      logo = document.createElement('img');
      logo.src = logoUrl;
      logo.alt = 'Google Maps';
      logo.width = 98;
      logo.height = 18;
    } else {
      logo = document.createElement('span');
      logo.textContent = 'Google Maps';
    }
    input._kpMenu.classList.add('kp-places');
    input._kpMenu.append(list, logo);
    return list;
  }

  /** @param {AddressInput} input @param {HTMLElement} list @param {number} step @returns {void} */
  function move(input, list, step) {
    const rows = Array.from(list.children);
    const active = rows.findIndex(row => row.getAttribute('aria-selected') === 'true');
    let next = (active + step + rows.length) % rows.length;
    if (active < 0) next = step > 0 ? 0 : rows.length - 1;

    rows.forEach((row, index) => row.setAttribute('aria-selected', String(index === next)));
    const option = rows[next];
    input.setAttribute('aria-activedescendant', option.id);
    option.scrollIntoView({ block: 'nearest' });
  }

  /** @param {AddressInput} input @param {KeyboardEvent} event @returns {void} */
  function navigate(input, event) {
    const list = input._kpMenu.firstElementChild;
    if (!list.children.length) {
      if (event.key === 'Escape') input._kpMenu.dismiss();
      return;
    }

    switch (event.key) {
      case 'ArrowDown':
      case 'ArrowUp':
        event.preventDefault();
        move(input, list, event.key === 'ArrowDown' ? 1 : -1);
        break;
      case 'Enter': {
        const option = list.querySelector('[aria-selected="true"]');
        if (option) {
          event.preventDefault();
          option.click();
        }
        break;
      }
      case 'Escape':
        event.preventDefault();
        event.stopPropagation();
        input._kpMenu.dismiss();
        break;
    }
  }

  /** @param {AddressInput} input @param {HTMLElement} list @returns {void} */
  function close(input, list) {
    list.replaceChildren();
    input._kpMenu.classList.add('kp-autocomplete-hidden');
    input._kpMenu.classList.remove('kp-places-above');
    input.setAttribute('aria-expanded', 'false');
    input.removeAttribute('aria-activedescendant');
  }

  /**
   * @param {AddressInput} input
   * @param {(query: string) => Promise<Suggestion[]>} suggest
   * @param {(id: string) => Promise<Place>} details
   * @param {(place: Place) => void} apply
   * @returns {void}
   */
  namespace.bindAddressMenu = function (input, suggest, details, apply) {
    const list = createList(input);
    let timer;
    let revision = 0;
    /** @returns {void} */
    input._kpMenu.dismiss = function () {
      ++revision;
      hide();
    };
    /** @returns {void} */
    function hide() {
      clearTimeout(timer);
      close(input, list);
    }

    /** @param {Suggestion} item @returns {Promise<void>} */
    async function select(item) {
      input._kpMenu.dismiss();
      const selected = revision;
      const place = await details(item.place_id).catch(() => null);
      if (!place || selected !== revision || !input.isConnected) return;
      apply(place);
      input.value = place.line1 || place.formatted_address || item.text;
    }

    // Tabbing away hides results but must not cancel a confirmed selection.
    input.addEventListener('blur', hide);
    listen(input, () => {
      input._kpMenu.dismiss();
      const query = input.value.trim();
      if (query.length < 3) return;
      const request = revision;
      timer = setTimeout(async () => {
        const items = await suggest(query).catch(() => []);
        if (request === revision && input.matches(':focus') && items.length) {
          render(input, list, items, select);
        }
      }, 250);
    });
  };

  /** @param {AddressInput} input @param {() => void} search @returns {void} */
  function listen(input, search) {
    let composing = false;
    input.addEventListener('compositionstart', () => {
      composing = true;
      input._kpMenu.dismiss();
    });
    input.addEventListener('compositionend', () => {
      composing = false;
      search();
    });
    input.addEventListener('input', event => {
      if (!composing && !event.isComposing) search();
    });
    input.addEventListener('keydown', event => {
      if (composing || event.isComposing || event.keyCode === 229) return;
      if (event.shiftKey || event.altKey || event.ctrlKey || event.metaKey) return;
      navigate(input, event);
    });
    input.addEventListener('focus', () => {
      // The guest Change action focuses an existing address for editing.
      if (input.dataset.kpSuppressFocusLookup === '1') {
        input.dataset.kpSuppressFocusLookup = '';
      } else {
        search();
      }
    });
  }

  /**
   * @param {AddressInput} input
   * @param {HTMLElement} list
   * @param {Suggestion[]} items
   * @param {(item: Suggestion) => Promise<void>} select
   * @returns {void}
   */
  function render(input, list, items, select) {
    items.forEach((item, index) => {
      const row = document.createElement('div');
      row.id = list.id + '-' + index;
      row.className = 'kp-autocomplete-item';
      row.textContent = item.text;
      row.setAttribute('role', 'option');
      row.setAttribute('aria-selected', 'false');
      row.addEventListener('mousedown', event => event.preventDefault());
      row.addEventListener('click', () => select(item));
      list.appendChild(row);
    });
    const menu = input._kpMenu;
    menu.classList.remove('kp-autocomplete-hidden');
    const foot = input.closest('.kp-drawer')?.querySelector('[data-kp-fullpage-foot], [data-kp-drawer-foot]');
    const bottom = foot?.offsetHeight ? Math.min(innerHeight, foot.getBoundingClientRect().top) : innerHeight;
    const box = menu.getBoundingClientRect();
    if (box.bottom > bottom && input.getBoundingClientRect().top >= box.height) {
      menu.classList.add('kp-places-above');
    }
    list.scrollTop = 0;
    input.setAttribute('aria-expanded', 'true');
  }
}
