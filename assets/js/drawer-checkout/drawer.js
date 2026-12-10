/**
 * Krepling Pay drawer checkout controller (native render).
 *
 * Intercepts cart / mini-cart "Checkout" actions and a product "Buy now" and,
 * instead of navigating, opens a slide-in panel. The panel's content is the
 * Krepling checkout markup, AJAX-rendered for the live cart and injected into
 * the panel — the checkout's own MutationObserver (legacy-checkout/index.js)
 * then boots it (smart contact, OTP, hosted-field card, address, pay flow).
 * No iframe, no WooCommerce checkout chrome.
 */
(function () {
  'use strict';

  var config = window.kreplingDrawerConfig || {};
  var ajaxUrl = config.ajaxUrl || '';
  var renderAction = config.renderAction || 'krepling_drawer_render';
  var renderNonce = config.renderNonce || '';
  var addToCartUrl = config.addToCartUrl || '';
  // On the checkout page the same drawer is used directly: auto-open on load (no
  // trigger exists there). Closing just hides it — the shopper stays on the
  // checkout page, where a re-open button (rendered in the payment section in
  // place of the suppressed inline panel) brings the drawer back.
  var checkoutMode = !!config.checkout;

  if (!ajaxUrl) {
    return;
  }

  // Checkout-bound triggers, site-wide: cart proceed button (classic + block)
  // and mini-cart "Checkout" links (classic widget + block mini-cart).
  var TRIGGER_SELECTOR = [
    '.wc-proceed-to-checkout a.checkout-button',
    'a.checkout-button',
    '.wc-block-cart__submit-button',
    '.wp-block-woocommerce-proceed-to-checkout-block a',
    '.widget_shopping_cart a.checkout',
    'a.button.wc-forward.checkout',
    '.wc-block-mini-cart__footer-checkout'
  ].join(',');

  var drawer = null;
  var scrim = null;
  var mount = null;
  var loader = null;
  var foot = null;
  var picker = null;
  var pickerList = null;
  var pickerSearch = null;
  // Layout feedback item 6: the country picker opens as a small popup dropdown
  // anchored to the flag trigger (not a full-screen cover); remember the trigger
  // so the dropdown can be positioned/repositioned against it.
  var pickerAnchor = null;
  var lastTrigger = null;
  var rendered = false;
  // The rendered panel is reused while open; flagged stale when the cart changes
  // underneath it (Buy now, cart quantity edits, fragment refreshes).
  var needsReload = false;
  // Tab to activate after the next in-place re-render (e.g. show "Sign in" after
  // a logout). Cleared once applied.
  var pendingTab = null;

  function lockScroll(locked) {
    var root = document.documentElement;
    var body = document.body;
    if (locked) {
      root.classList.add('kp-drawer-open');
      body.classList.add('kp-drawer-open');
    } else {
      root.classList.remove('kp-drawer-open');
      body.classList.remove('kp-drawer-open');
    }
  }

  function showLoader(visible) {
    if (!loader) {
      return;
    }
    loader.classList.toggle('is-hidden', !visible);
  }

  // Move the pay button + "secured" line into the pinned drawer foot once the
  // checkout has booted (so the payments controller has already bound the
  // button). The button's click handler is bound on the node itself, so moving
  // the node keeps it working. Polls for the booted flag, which the checkout
  // sets only after binding its controllers.
  function relocatePayFoot() {
    if (!mount || !foot) {
      return;
    }

    var root = mount.querySelector('.kp-legacy-checkout');
    if (!root) {
      return;
    }

    var tries = 0;
    (function attempt() {
      var booted = root.getAttribute('data-kp-legacy-booted') === 'true';
      var actions = mount.querySelector('.kp-legacy-checkout__section--payment .kp-legacy-checkout__actions');

      if (booted && actions) {
        // The button leaves the .kp-legacy-checkout scope, so carry the
        // merchant brand colour (set inline on the root) onto the foot.
        var brand = root.style.getPropertyValue('--kp-button-color');
        if (brand) {
          foot.style.setProperty('--kp-button-color', brand.trim());
        }
        foot.innerHTML = '';
        foot.appendChild(actions);
        var secured = mount.querySelector('.kp-legacy-checkout__shell-footer');
        if (secured) {
          foot.appendChild(secured);
        }
        reserveFootSpace(foot);
        revealPaymentMessages(mount);
        return;
      }

      tries += 1;
      if (tries > 80) {
        return;
      }
      window.setTimeout(attempt, 25);
    })();
  }

  // The pinned foot overlays the bottom of the scroll area, and the scroll area
  // reserves room under the form for it. That room was a fixed 132px, but the foot
  // (pay button + "secured by" line + trust badges) is taller, so even fully
  // scrolled the last line of the form (where a decline shows) stayed under it.
  // Publish the foot's real height as --kp-drawer-foot-h for drawer.css.
  function reserveFootSpace(foot) {
    var drawer = foot.closest ? foot.closest('.kp-drawer') : null;
    if (!drawer) {
      return;
    }
    var apply = function () {
      var h = foot.offsetHeight;
      if (h > 0) {
        drawer.style.setProperty('--kp-drawer-foot-h', h + 'px');
      }
    };
    apply();
    if (typeof window.ResizeObserver === 'function' && foot.getAttribute('data-kp-foot-observed') !== 'true') {
      foot.setAttribute('data-kp-foot-observed', 'true');
      new window.ResizeObserver(apply).observe(foot);
    }
  }

  // The payment line (a declined card, "Payment failed", ...) sits at the end of
  // the payment section, which in the drawer is right under the pinned, frosted
  // pay foot, so a shopper who hasn't scrolled to the very bottom never sees it.
  // When it (or the status line) appears, scroll it into view above the foot.
  // The node stays where it is: payments.js and checkout-bridge.js look it up
  // inside the payment section. (CSS: scroll-margin-bottom clears the foot.)
  function revealPaymentMessages(mount) {
    if (typeof window.MutationObserver !== 'function') {
      return;
    }
    var nodes = mount.querySelectorAll('[data-kp-payment-error], [data-kp-payment-status]');
    Array.prototype.forEach.call(nodes, function (node) {
      if (node.getAttribute('data-kp-drawer-reveal') === 'true') {
        return;
      }
      node.setAttribute('data-kp-drawer-reveal', 'true');
      var lastText = '';
      new window.MutationObserver(function () {
        var text = node.hidden ? '' : (node.textContent || '').trim();
        if (text && text !== lastText && typeof node.scrollIntoView === 'function') {
          node.scrollIntoView({ block: 'nearest', behavior: 'smooth' });
        }
        lastText = text;
      }).observe(node, { attributes: true, attributeFilter: ['hidden'], childList: true, characterData: true, subtree: true });
    });
  }

  function renderPanel() {
    if (!mount || !window.fetch) {
      return;
    }

    showLoader(true);
    if (foot) {
      foot.innerHTML = '';
    }

    var body = new FormData();
    body.append('action', renderAction);
    body.append('nonce', renderNonce);

    window.fetch(ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (response) {
        return response.json();
      })
      .then(function (result) {
        // Subscription carts are completed on the checkout page (the server says where).
        if (result && result.success && result.data && result.data.redirect) {
          window.location.assign(result.data.redirect);
          return;
        }
        if (result && result.success && result.data && typeof result.data.html === 'string') {
          // Injecting the markup triggers the checkout's MutationObserver, which
          // boots the panel (hosted fields, summary, contact, pay flow).
          mount.innerHTML = result.data.html;
          rendered = true;
          needsReload = false;
          relocatePayFoot();
          if (pendingTab) {
            applyTabSelection(pendingTab);
            pendingTab = null;
          }
          initExpress();
        } else {
          mount.innerHTML = '<p class="kp-drawer__error">' +
            'Sorry — the checkout could not be loaded. Please try again.</p>';
        }
        showLoader(false);
      })
      .catch(function () {
        mount.innerHTML = '<p class="kp-drawer__error">' +
          'Sorry — the checkout could not be loaded. Please try again.</p>';
        showLoader(false);
      });
  }

  function openDrawer(trigger, opts) {
    if (!drawer || !scrim) {
      return;
    }

    opts = opts || {};
    lastTrigger = trigger || null;

    scrim.classList.add('is-open');
    drawer.classList.add('is-open');
    drawer.setAttribute('aria-hidden', 'false');
    lockScroll(true);

    // Render on first open; re-render when the cart changed since last render.
    if (!rendered || opts.reload || needsReload) {
      renderPanel();
    }

    var closeBtn = drawer.querySelector('[data-kp-drawer-close]');
    if (closeBtn) {
      window.setTimeout(function () {
        closeBtn.focus();
      }, 60);
    }
  }

  function closeDrawer() {
    if (!drawer || !scrim) {
      return;
    }

    closePicker();
    scrim.classList.remove('is-open');
    drawer.classList.remove('is-open');
    drawer.setAttribute('aria-hidden', 'true');
    lockScroll(false);

    if (lastTrigger && typeof lastTrigger.focus === 'function') {
      lastTrigger.focus();
    }
  }

  function isPlainLeftClick(event) {
    return (
      event.button === 0 &&
      !event.metaKey &&
      !event.ctrlKey &&
      !event.shiftKey &&
      !event.altKey
    );
  }

  function onTriggerClick(event) {
    if (!isPlainLeftClick(event)) {
      // Allow modified clicks (open in new tab, etc.) to behave normally.
      return;
    }

    var trigger = event.target.closest ? event.target.closest(TRIGGER_SELECTOR) : null;
    if (!trigger) {
      return;
    }

    // Intercept before the cart's own navigation (classic <a> or block handler).
    event.preventDefault();
    event.stopPropagation();
    if (typeof event.stopImmediatePropagation === 'function') {
      event.stopImmediatePropagation();
    }

    openDrawer(trigger);
  }

  function onBuyNowClick(event) {
    var btn = event.target.closest ? event.target.closest('[data-kp-buy-now]') : null;
    if (!btn) {
      return;
    }

    event.preventDefault();

    var form = btn.closest('form.cart');

    // No product form (or no AJAX endpoint) — just open the drawer over the
    // current cart rather than risk a broken add.
    if (!form || !addToCartUrl) {
      openDrawer(btn, { reload: true });
      return;
    }

    var data = new FormData(form);
    if (!data.get('add-to-cart')) {
      var idField = form.querySelector('[name="add-to-cart"], [name="product_id"]');
      var pid = idField ? idField.value : btn.getAttribute('data-product-id');
      if (pid) {
        data.set('add-to-cart', pid);
      }
    }
    // WooCommerce's ?wc-ajax=add_to_cart reads product_id and returns an empty
    // body without it, which made Buy now fall back to a full page reload.
    if (!data.get('product_id') && data.get('add-to-cart')) {
      data.set('product_id', data.get('add-to-cart'));
    }
    // Never post add-to-cart here as well: WooCommerce's form handler adds the item for any
    // request carrying add-to-cart, and then the AJAX handler adds it again (Buy now put 2 in
    // the cart for a quantity of 1).
    data.delete('add-to-cart');

    btn.classList.add('is-busy');

    window.fetch(addToCartUrl, { method: 'POST', body: data, credentials: 'same-origin' })
      .then(function (response) {
        return response.json();
      })
      .then(function (result) {
        btn.classList.remove('is-busy');

        // WooCommerce signals a validation problem (e.g. choose a variation) by
        // returning an error. Defer to WooCommerce's own UX: click its native
        // add-to-cart button so its inline notice shows, then fall back.
        if (result && result.error) {
          var nativeBtn = form.querySelector('.single_add_to_cart_button');
          if (nativeBtn && !nativeBtn.disabled) {
            nativeBtn.click();
          } else if (result.product_url) {
            window.location.assign(result.product_url);
          }
          return;
        }

        // Let mini-cart / fragment listeners refresh.
        try {
          if (window.jQuery) {
            window.jQuery(document.body).trigger('added_to_cart', [
              result && result.fragments,
              result && result.cart_hash,
              window.jQuery(btn)
            ]);
          }
        } catch (e) {
          /* no-op */
        }

        // Cart changed — open the drawer with a freshly rendered panel.
        openDrawer(btn, { reload: true });
      })
      .catch(function () {
        btn.classList.remove('is-busy');
        form.submit();
      });
  }

  // Re-open the drawer from the checkout-page payment section (the button shown
  // in place of the suppressed inline panel). Reuses the already-rendered panel,
  // so the shopper's entered email / card / address are preserved.
  function onReopenClick(event) {
    var btn = event.target.closest ? event.target.closest('[data-kp-drawer-open]') : null;
    if (!btn) {
      return;
    }
    event.preventDefault();
    openDrawer(btn);
  }

  function onKeydown(event) {
    if (event.key !== 'Escape') {
      return;
    }
    if (isPickerOpen()) {
      closePicker();
      return;
    }
    if (drawer && drawer.classList.contains('is-open')) {
      closeDrawer();
    }
  }

  // Sign in / Guest checkout tabs: toggle which sections show (pure visibility,
  // driven by the data-kp-checkout-tab attribute; CSS does the rest). All
  // controllers stay bound to their elements regardless of the active tab.
  function onTabClick(event) {
    var btn = event.target.closest ? event.target.closest('[data-kp-checkout-tab-btn]') : null;
    if (!btn) {
      return;
    }

    var root = btn.closest('[data-kp-checkout-tab]');
    if (!root) {
      return;
    }

    var tab = btn.getAttribute('data-kp-checkout-tab-btn');
    root.setAttribute('data-kp-checkout-tab', tab);

    var tabs = root.querySelectorAll('[data-kp-checkout-tab-btn]');
    Array.prototype.forEach.call(tabs, function (node) {
      var active = node === btn;
      node.classList.toggle('is-active', active);
      node.setAttribute('aria-selected', active ? 'true' : 'false');
    });
  }

  // Reveal + bind the Apple Pay express block after a render. The block is
  // hidden by default; show it only when this device can actually use Apple Pay
  // (so non-Apple shoppers never see an orphan "or" divider). The Apple Pay
  // engine (krepling-apple-pay.js) does the rest via its delegated click + the
  // bindClassicButtons re-scan.
  function initExpress() {
    if (!mount) {
      return;
    }
    var express = mount.querySelector('[data-kp-express]');
    if (!express) {
      return;
    }
    var ap = window.KreplingApplePay;
    var ok = !!(ap && typeof ap.canMakePayment === 'function' && ap.canMakePayment());
    express.hidden = !ok;
    if (ok && typeof ap.bindClassicButtons === 'function') {
      ap.bindClassicButtons(express);
    }
  }

  // Programmatically activate a tab on the freshly rendered markup (used after an
  // in-place re-render — e.g. show the "Sign in" tab once a logout completes).
  function applyTabSelection(tabName) {
    if (!mount || !tabName) {
      return;
    }
    var root = mount.querySelector('[data-kp-checkout-tab]');
    if (!root) {
      return;
    }
    root.setAttribute('data-kp-checkout-tab', tabName);
    var tabs = root.querySelectorAll('[data-kp-checkout-tab-btn]');
    Array.prototype.forEach.call(tabs, function (node) {
      var active = node.getAttribute('data-kp-checkout-tab-btn') === tabName;
      node.classList.toggle('is-active', active);
      node.setAttribute('aria-selected', active ? 'true' : 'false');
    });
  }

  // ---- Country picker (full-screen overlay replacing intl-tel's dropdown) ----
  var PICKER_PREFERRED = ['gb', 'us', 'ie', 'fr', 'de', 'es', 'it', 'nl', 'au', 'ca', 'in', 'ng', 'za', 'jp', 'br', 'ae'];

  function iso2ToFlag(iso2) {
    if (!iso2 || iso2.length !== 2) {
      return '';
    }
    return iso2.toUpperCase().replace(/./g, function (ch) {
      return String.fromCodePoint(127397 + ch.charCodeAt(0));
    });
  }

  function escapeHtml(value) {
    return String(value).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  }

  function getCountryData() {
    if (!window.intlTelInputGlobals || typeof window.intlTelInputGlobals.getCountryData !== 'function') {
      return [];
    }
    try {
      return window.intlTelInputGlobals.getCountryData() || [];
    } catch (e) {
      return [];
    }
  }

  function buildCountryList(filter) {
    if (!pickerList) {
      return;
    }

    var data = getCountryData();
    var query = String(filter || '').trim().toLowerCase();
    var byIso = {};
    data.forEach(function (c) { byIso[c.iso2] = c; });

    // Preferred countries first, then the rest in the library's order.
    var ordered = [];
    PICKER_PREFERRED.forEach(function (iso) {
      if (byIso[iso]) {
        ordered.push(byIso[iso]);
      }
    });
    data.forEach(function (c) {
      if (PICKER_PREFERRED.indexOf(c.iso2) === -1) {
        ordered.push(c);
      }
    });

    var matches = ordered.filter(function (c) {
      if (!query) {
        return true;
      }
      var dial = '+' + c.dialCode;
      return c.name.toLowerCase().indexOf(query) !== -1 ||
        dial.indexOf(query) !== -1 ||
        c.dialCode.indexOf(query.replace('+', '')) !== -1;
    });

    var html = '';
    matches.forEach(function (c) {
      html += '<button type="button" class="kp-drawer__country-item" data-iso2="' + c.iso2 + '">' +
        '<span class="kp-drawer__country-flag" aria-hidden="true">' + iso2ToFlag(c.iso2) + '</span>' +
        '<span class="kp-drawer__country-name">' + escapeHtml(c.name) + '</span>' +
        '<span class="kp-drawer__country-dial">+' + escapeHtml(c.dialCode) + '</span>' +
        '</button>';
    });

    pickerList.innerHTML = html || '<div class="kp-drawer__country-empty">No countries found</div>';
  }

  function isPickerOpen() {
    return !!(picker && picker.classList.contains('is-open'));
  }

  // Position the popup dropdown just below the flag trigger, clamped inside the
  // drawer. The picker is an absolute child of .kp-drawer, so offsets are taken
  // relative to the drawer's box.
  function positionPicker(anchor) {
    if (!picker || !drawer || !anchor || typeof anchor.getBoundingClientRect !== 'function') {
      return;
    }
    var drawerRect = drawer.getBoundingClientRect();
    var anchorRect = anchor.getBoundingClientRect();
    var pickerWidth = picker.offsetWidth || 300;
    var top = (anchorRect.bottom - drawerRect.top) + 6;
    var left = anchorRect.left - drawerRect.left;
    var maxLeft = drawer.clientWidth - pickerWidth - 16;

    if (left > maxLeft) {
      left = maxLeft;
    }
    if (left < 16) {
      left = 16;
    }

    picker.style.top = top + 'px';
    picker.style.left = left + 'px';
  }

  function onPickerOutside(event) {
    if (!isPickerOpen()) {
      return;
    }
    var target = event.target;
    if (picker && picker.contains(target)) {
      return;
    }
    // A click on the flag trigger toggles/reopens via onFlagClick — don't close here.
    if (target && target.closest && target.closest('.iti__selected-flag, .selected-flag')) {
      return;
    }
    closePicker();
  }

  function onPickerKeydown(event) {
    if (event.key === 'Escape' || event.keyCode === 27) {
      closePicker();
    }
  }

  function bindPickerDismiss() {
    document.addEventListener('mousedown', onPickerOutside, true);
    document.addEventListener('keydown', onPickerKeydown, true);
  }

  function unbindPickerDismiss() {
    document.removeEventListener('mousedown', onPickerOutside, true);
    document.removeEventListener('keydown', onPickerKeydown, true);
  }

  function openPicker(anchor) {
    if (!picker) {
      return;
    }
    if (anchor) {
      pickerAnchor = anchor;
    }
    buildCountryList('');
    if (pickerSearch) {
      pickerSearch.value = '';
    }
    // Mount (display:flex) first, position against the trigger, then fade in.
    picker.classList.add('is-mounted');
    positionPicker(pickerAnchor);
    window.requestAnimationFrame(function () {
      positionPicker(pickerAnchor);
      window.requestAnimationFrame(function () {
        picker.classList.add('is-open');
      });
    });
    picker.setAttribute('aria-hidden', 'false');
    bindPickerDismiss();
    if (pickerSearch) {
      window.setTimeout(function () {
        pickerSearch.focus();
      }, 120);
    }
  }

  function closePicker() {
    if (!picker) {
      return;
    }
    unbindPickerDismiss();
    picker.classList.remove('is-open');
    picker.setAttribute('aria-hidden', 'true');
    // Unmount (display:none) once the fade finishes, so the off-screen list no
    // longer occupies any layout/scroll space behind the form.
    window.setTimeout(function () {
      if (!picker.classList.contains('is-open')) {
        picker.classList.remove('is-mounted');
        if (pickerList) {
          pickerList.innerHTML = '';
        }
      }
    }, 220);
  }

  function selectCountry(iso2) {
    try {
      if (window.jQuery) {
        var $input = window.jQuery('#smartIdentifierInput');
        if ($input.length && typeof $input.intlTelInput === 'function') {
          $input.intlTelInput('setCountry', iso2);
          $input.trigger('countrychange');
        }
      }
    } catch (e) {
      /* no-op */
    }
    closePicker();
  }

  // Intercept the intl-tel flag click (inside the drawer) and open our picker
  // instead of the library's native dropdown.
  function onFlagClick(event) {
    var flag = event.target.closest ? event.target.closest('.iti__selected-flag, .selected-flag') : null;
    if (!flag || !flag.closest('.kp-drawer')) {
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    // Toggle: a second click on the flag closes the open dropdown.
    if (isPickerOpen()) {
      closePicker();
    } else {
      openPicker(flag);
    }
  }

  // Resolve the picker nodes from the current drawer and bind their listeners.
  // Idempotent (guarded by a data attribute) so it can be re-run after the inline
  // checkout drawer is replaced by WooCommerce's order-review refresh — the new
  // picker node won't carry the guard, so it gets wired; the old one is gone.
  function wirePicker() {
    picker = drawer ? drawer.querySelector('[data-kp-country-picker]') : null;
    pickerList = picker ? picker.querySelector('[data-kp-country-picker-list]') : null;
    pickerSearch = picker ? picker.querySelector('[data-kp-country-picker-search]') : null;

    if (!picker || picker.getAttribute('data-kp-picker-wired') === 'true') {
      return;
    }
    picker.setAttribute('data-kp-picker-wired', 'true');

    var pickerClose = picker.querySelector('[data-kp-country-picker-close]');
    if (pickerClose) {
      pickerClose.addEventListener('click', closePicker);
    }
    if (pickerSearch) {
      pickerSearch.addEventListener('input', function () {
        buildCountryList(this.value);
      });
    }
    if (pickerList) {
      pickerList.addEventListener('click', function (event) {
        var item = event.target.closest('[data-iso2]');
        if (item) {
          selectCountry(item.getAttribute('data-iso2'));
        }
      });
    }
  }

  function init() {
    drawer = document.querySelector('[data-kp-drawer]');
    scrim = document.querySelector('[data-kp-drawer-scrim]');
    if (!drawer || !scrim) {
      return;
    }

    mount = drawer.querySelector('[data-kp-drawer-mount]');
    loader = drawer.querySelector('[data-kp-drawer-loader]');
    foot = drawer.querySelector('[data-kp-drawer-foot]');

    // Public hook so the auth controllers can re-render the panel in place after
    // a login / logout instead of reloading the page (which would close the
    // drawer). Returns true only when the drawer is open and handled it, so the
    // caller can fall back to its normal page reload otherwise (full-page mode).
    window.kreplingDrawer = window.kreplingDrawer || {};
    window.kreplingDrawer.rerenderIfOpen = function (opts) {
      opts = opts || {};
      if (!drawer || !mount || !drawer.classList.contains('is-open')) {
        return false;
      }
      pendingTab = opts.selectTab || null;
      renderPanel();
      return true;
    };
    // Country picker wiring (resolves picker refs + binds, idempotently).
    document.addEventListener('click', onFlagClick, true);
    wirePicker();

    // Capture phase so we intercept the cart's own click handlers.
    document.addEventListener('click', onTriggerClick, true);
    // Buy-now is our own button (no default action) — bubble phase is fine.
    document.addEventListener('click', onBuyNowClick, false);
    // Checkout-page re-open button (shown in the payment section when the drawer
    // is closed). Delegated so it survives WooCommerce's payment-section refresh.
    document.addEventListener('click', onReopenClick, false);
    // Sign in / Guest tab toggle (delegated; works on AJAX-injected markup).
    document.addEventListener('click', onTabClick, false);

    scrim.addEventListener('click', closeDrawer);
    document.addEventListener('keydown', onKeydown);

    var closeBtn = drawer.querySelector('[data-kp-drawer-close]');
    if (closeBtn) {
      closeBtn.addEventListener('click', closeDrawer);
    }

    // Mark the panel stale whenever WooCommerce reports the cart changed, so the
    // next open re-renders with correct totals. (The checkout JS restores the
    // shopper's entered contact/address from its own runtime state on re-boot.)
    if (window.jQuery) {
      window.jQuery(document.body).on(
        'added_to_cart updated_cart_totals updated_wc_div wc_fragments_refreshed wc_fragments_loaded',
        function () {
          needsReload = true;
        }
      );
    }

    // Mirror WooCommerce's variation gating: keep "Buy now" disabled on a
    // variable product until a valid variation is selected.
    if (window.jQuery) {
      var $ = window.jQuery;
      $(document).on('show_variation', '.variations_form', function (event, variation) {
        var b = this.querySelector('[data-kp-buy-now]');
        if (b && (!variation || variation.is_purchasable !== false)) {
          b.disabled = false;
        }
      });
      $(document).on('hide_variation reset_data', '.variations_form', function () {
        var b = this.querySelector('[data-kp-buy-now]');
        if (b && b.getAttribute('data-kp-needs-variation') === '1') {
          b.disabled = true;
        }
      });
    }

    // Checkout page: no trigger exists there, so open the same drawer directly on
    // load. The inline gateway panel is suppressed server-side, so this is the
    // only Krepling surface.
    if (checkoutMode) {
      openDrawer(null);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
