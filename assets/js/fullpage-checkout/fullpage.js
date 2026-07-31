/*
 * Full-page checkout controller (display mode: full_page).
 *
 * The checkout form is server-rendered inside `.kp-drawer.kp-fullpage` and
 * self-boots via the legacy-checkout observer. This controller only adapts it to
 * the two-column page: it relocates the amount hero + order summary into the
 * left column once booted, reveals the Apple Pay express block, and wires the
 * Sign in / Guest tab toggle — the SAME small behaviours the drawer uses (no
 * open/close/scrim, since the form is already on the page).
 */
(function () {
  'use strict';

  var SUMMARY_COL = '[data-kp-fullpage-summary]';
  var MOUNT = '[data-kp-fullpage-mount]';

  // Move the amount hero + order summary out of the form into the left column
  // AS SOON AS the markup exists (it is server-rendered, so on the first tick) —
  // not after boot. Combined with the CSS that hides them inside the form mount,
  // they never paint on the right, so there is no boot-time right->left jump. The
  // move is display-only (no controller needed: the drawer hides the currency
  // control and the summary is shown expanded here, so it is a static display).
  function relocateSummary() {
    var mount = document.querySelector(MOUNT);
    var col = document.querySelector(SUMMARY_COL);
    if (!mount || !col) {
      return;
    }

    // Append into the slot (between the "Order summary" heading and the trust
    // line), falling back to the column itself.
    var slot = col.querySelector('[data-kp-fullpage-summary-slot]') || col;

    var tries = 0;
    (function attempt() {
      var root = mount.querySelector('.kp-legacy-checkout');
      var summary = root ? root.querySelector('.kp-legacy-checkout__section--summary') : null;

      if (summary) {
        var hero = root.querySelector('[data-kp-amount-hero]');
        if (hero) {
          slot.appendChild(hero);
        }
        slot.appendChild(summary);

        // The left column shows the summary expanded (not the drawer's collapsed
        // toggle); reflect that on the section + its toggle.
        summary.setAttribute('data-kp-summary-expanded', 'true');
        var toggle = summary.querySelector('[data-kp-summary-toggle]');
        if (toggle) {
          toggle.setAttribute('aria-expanded', 'true');
        }
        return;
      }

      tries += 1;
      if (tries > 80) {
        return;
      }
      window.setTimeout(attempt, 25);
    })();
  }

  // Reveal + bind the Apple Pay express block once the engine is loaded and the
  // device can use it (mirrors the drawer's initExpress). The engine loads async,
  // so poll briefly for it.
  function initExpress() {
    var express = document.querySelector(MOUNT + ' [data-kp-express]');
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

  function initExpressWhenReady() {
    var tries = 0;
    (function attempt() {
      if (window.KreplingApplePay) {
        initExpress();
        return;
      }
      tries += 1;
      if (tries > 80) {
        return;
      }
      window.setTimeout(attempt, 25);
    })();
  }

  // Sign in / Guest tab toggle (mirrors the drawer's onTabClick), scoped to the
  // full-page form so it never reacts elsewhere.
  function onTabClick(event) {
    var btn = event.target.closest ? event.target.closest('[data-kp-checkout-tab-btn]') : null;
    if (!btn || !btn.closest('.kp-fullpage')) {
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

  // Move the pay button (+ "Payments secured" caption) to the very end of the
  // form so it is always the last thing. In the authenticated layout the payment
  // section is reordered ABOVE the address ("Pay with" over "Deliver to"), and the
  // pay button lives inside that payment section — without this it renders
  // mid-form, between "Pay with" and "Deliver to". Mirrors the drawer's pay-foot
  // relocation; the button click is bound on the node, so moving it is safe.
  function relocatePayButton() {
    var mount = document.querySelector(MOUNT);
    var foot = document.querySelector('[data-kp-fullpage-foot]');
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
      var actions = root.querySelector('.kp-legacy-checkout__section--payment .kp-legacy-checkout__actions');

      if (booted && actions) {
        // The actions leave the .kp-legacy-checkout scope (where --kp-button-color
        // is set inline on the root), so carry the brand colour onto the foot.
        var brand = root.style.getPropertyValue('--kp-button-color');
        if (brand) {
          foot.style.setProperty('--kp-button-color', brand.trim());
        }
        foot.appendChild(actions);
        return;
      }

      tries += 1;
      if (tries > 120) {
        return;
      }
      window.setTimeout(attempt, 25);
    })();
  }

  // Add the right column's section subtitle under the "Checkout" title (the
  // legacy header carries the title but no subtitle). Idempotent.
  function injectSectionSub() {
    var mount = document.querySelector(MOUNT);
    if (!mount || mount.querySelector('.kp-fullpage-section-sub')) {
      return;
    }

    var title = mount.querySelector('.kp-legacy-checkout__title');
    if (!title) {
      return;
    }

    var sub = document.createElement('p');
    sub.className = 'kp-fullpage-section-sub';
    sub.textContent = 'Complete your purchase securely with Krepling Pay.';
    title.parentNode.insertBefore(sub, title.nextSibling);
  }

  // Smooth contact collapse: the exact JS-measured max-height FLIP the address /
  // card-details blocks use, applied to the Full Name (contact) + Email (auth)
  // containers whenever the shared collapse flag toggles. Watching the flag (set
  // by contact.js) keeps this full-page-only and leaves the shared controller
  // untouched. CSS supplies the transition + the opacity/margin fade.
  function flipElement(el, collapsed) {
    if (!el) {
      return;
    }

    // Cancel any in-flight release listener so rapid toggles start clean.
    if (el._kpContactFlipEnd) {
      el.removeEventListener('transitionend', el._kpContactFlipEnd);
      el._kpContactFlipEnd = null;
    }

    el.style.overflow = 'hidden';

    if (collapsed) {
      // Measured height -> 0.
      el.style.maxHeight = el.scrollHeight + 'px';
      void el.offsetHeight; // reflow so the pinned height is the start value
      el.style.maxHeight = '0px';
    } else {
      // 0 -> measured height, then RELEASE the cap so the box grows naturally
      // afterwards (e.g. when "Use phone instead" changes the field height).
      el.style.maxHeight = '0px';
      void el.offsetHeight;
      el.style.maxHeight = el.scrollHeight + 'px';

      var onEnd = function (event) {
        if (event && event.propertyName !== 'max-height') {
          return;
        }
        el.style.maxHeight = 'none';
        el.style.overflow = '';
        el.removeEventListener('transitionend', onEnd);
        el._kpContactFlipEnd = null;
      };
      el._kpContactFlipEnd = onEnd;
      el.addEventListener('transitionend', onEnd);
    }
  }

  function setupContactFlip() {
    var view = document.querySelector('.kp-fullpage [data-kp-checkout-tab]');
    var mount = document.querySelector(MOUNT);
    if (!view || !mount || typeof window.MutationObserver !== 'function') {
      return;
    }

    function targets() {
      return [
        mount.querySelector('.kp-legacy-checkout__section--contact .kp-legacy-checkout__contact-grid'),
        mount.querySelector('.kp-legacy-checkout__section--auth')
      ];
    }

    var last = view.getAttribute('data-kp-guest-contact-collapsed') === 'true';

    var observer = new window.MutationObserver(function () {
      var collapsed = view.getAttribute('data-kp-guest-contact-collapsed') === 'true';
      if (collapsed === last) {
        return;
      }
      last = collapsed;
      targets().forEach(function (el) {
        flipElement(el, collapsed);
      });
    });

    observer.observe(view, {
      attributes: true,
      attributeFilter: ['data-kp-guest-contact-collapsed']
    });
  }

  // ---- Country-code picker (phone identifier) --------------------------------
  // A self-contained mirror of the drawer's picker (assets/js/drawer-checkout/
  // drawer.js). drawer.js isn't loaded on the full page, so the popup is driven
  // here instead. Same markup/classes/behaviour; positioned relative to the
  // full-page form card ([data-kp-fullpage]) rather than the drawer panel.
  var FP_PICKER = {
    root: null,
    picker: null,
    list: null,
    search: null,
    anchor: null
  };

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
    if (!FP_PICKER.list) {
      return;
    }

    var data = getCountryData();
    var query = String(filter || '').trim().toLowerCase();
    var byIso = {};
    data.forEach(function (c) { byIso[c.iso2] = c; });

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

    FP_PICKER.list.innerHTML = html || '<div class="kp-drawer__country-empty">No countries found</div>';
  }

  function isPickerOpen() {
    return !!(FP_PICKER.picker && FP_PICKER.picker.classList.contains('is-open'));
  }

  // Position the popup just below the flag trigger, clamped inside the form card.
  function positionPicker(anchor) {
    var root = FP_PICKER.root;
    var picker = FP_PICKER.picker;
    if (!picker || !root || !anchor || typeof anchor.getBoundingClientRect !== 'function') {
      return;
    }
    var rootRect = root.getBoundingClientRect();
    var anchorRect = anchor.getBoundingClientRect();
    var pickerWidth = picker.offsetWidth || 300;
    var top = (anchorRect.bottom - rootRect.top) + 6;
    var left = anchorRect.left - rootRect.left;
    var maxLeft = root.clientWidth - pickerWidth - 16;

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
    if (FP_PICKER.picker && FP_PICKER.picker.contains(target)) {
      return;
    }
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
    if (!FP_PICKER.picker) {
      return;
    }
    if (anchor) {
      FP_PICKER.anchor = anchor;
    }
    buildCountryList('');
    if (FP_PICKER.search) {
      FP_PICKER.search.value = '';
    }
    FP_PICKER.picker.classList.add('is-mounted');
    positionPicker(FP_PICKER.anchor);
    window.requestAnimationFrame(function () {
      positionPicker(FP_PICKER.anchor);
      window.requestAnimationFrame(function () {
        FP_PICKER.picker.classList.add('is-open');
      });
    });
    FP_PICKER.picker.setAttribute('aria-hidden', 'false');
    bindPickerDismiss();
    if (FP_PICKER.search) {
      window.setTimeout(function () {
        FP_PICKER.search.focus();
      }, 120);
    }
  }

  function closePicker() {
    if (!FP_PICKER.picker) {
      return;
    }
    unbindPickerDismiss();
    FP_PICKER.picker.classList.remove('is-open');
    FP_PICKER.picker.setAttribute('aria-hidden', 'true');
    window.setTimeout(function () {
      if (FP_PICKER.picker && !FP_PICKER.picker.classList.contains('is-open')) {
        FP_PICKER.picker.classList.remove('is-mounted');
        if (FP_PICKER.list) {
          FP_PICKER.list.innerHTML = '';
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

  // Intercept the intl-tel flag click (inside the full-page form) and open our
  // picker instead of the library's native dropdown.
  function onFlagClick(event) {
    var flag = event.target.closest ? event.target.closest('.iti__selected-flag, .selected-flag') : null;
    if (!flag || !flag.closest('[data-kp-fullpage]')) {
      return;
    }
    event.preventDefault();
    event.stopImmediatePropagation();
    if (isPickerOpen()) {
      closePicker();
    } else {
      openPicker(flag);
    }
  }

  function initCountryPicker() {
    FP_PICKER.root = document.querySelector('[data-kp-fullpage]');
    FP_PICKER.picker = document.querySelector('[data-kp-country-picker]');
    if (!FP_PICKER.root || !FP_PICKER.picker) {
      return;
    }
    FP_PICKER.list = FP_PICKER.picker.querySelector('[data-kp-country-picker-list]');
    FP_PICKER.search = FP_PICKER.picker.querySelector('[data-kp-country-picker-search]');

    document.addEventListener('click', onFlagClick, true);

    var pickerClose = FP_PICKER.picker.querySelector('[data-kp-country-picker-close]');
    if (pickerClose) {
      pickerClose.addEventListener('click', closePicker);
    }
    if (FP_PICKER.search) {
      FP_PICKER.search.addEventListener('input', function () {
        buildCountryList(this.value);
      });
    }
    if (FP_PICKER.list) {
      FP_PICKER.list.addEventListener('click', function (event) {
        var item = event.target.closest('[data-iso2]');
        if (item) {
          selectCountry(item.getAttribute('data-iso2'));
        }
      });
    }
    // Keep the popup glued to the trigger if the page scrolls/resizes while open.
    window.addEventListener('resize', function () {
      if (isPickerOpen()) {
        positionPicker(FP_PICKER.anchor);
      }
    });
    window.addEventListener('scroll', function () {
      if (isPickerOpen()) {
        positionPicker(FP_PICKER.anchor);
      }
    }, true);
  }

  function init() {
    document.addEventListener('click', onTabClick);
    relocateSummary();
    relocatePayButton();
    injectSectionSub();
    setupContactFlip();
    initExpressWhenReady();
    initCountryPicker();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
