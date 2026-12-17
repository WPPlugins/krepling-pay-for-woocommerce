(function () {
  // Capitalize the first letter of every word in the cardholder name as the user types.
  // Delegated on document so it covers the field across re-renders and both checkouts;
  // guarded so it only binds once per page.
  if (window.__kreplingCardholderNameTitleCaseBound) {
    return;
  }
  window.__kreplingCardholderNameTitleCaseBound = true;

  function capitalizeCardholderWords(value) {
    return String(value).replace(/\S+/g, function (word) {
      return word.charAt(0).toUpperCase() + word.slice(1);
    });
  }

  document.addEventListener('input', function (event) {
    var node = event.target;

    if (!node || node.id !== 'card_holder_name') {
      return;
    }

    var start = node.selectionStart;
    var end = node.selectionEnd;
    var next = capitalizeCardholderWords(node.value);

    if (next === node.value) {
      return;
    }

    node.value = next;

    // Only letter case changes, so length is unchanged and the caret stays valid.
    try {
      node.setSelectionRange(start, end);
    } catch (error) {
      // Some input states disallow setSelectionRange; safe to ignore.
    }
  }, true);
})();

(function () {
  // Guest-checkout contact fields: capitalize the name (first letter of every word) and
  // lowercase the email/identifier as the user types. Delegated on document so it covers
  // the fields across re-renders; guarded so it only binds once per page.
  if (window.__kreplingGuestContactCaseBound) {
    return;
  }
  window.__kreplingGuestContactCaseBound = true;

  function capitalizeWords(value) {
    return String(value).replace(/\S+/g, function (word) {
      return word.charAt(0).toUpperCase() + word.slice(1);
    });
  }

  function lowercaseValue(value) {
    return String(value).toLowerCase();
  }

  function applyTransform(node, transform) {
    var start = node.selectionStart;
    var end = node.selectionEnd;
    var next = transform(node.value);

    if (next === node.value) {
      return;
    }

    node.value = next;

    // Only letter case changes, so length is unchanged and the caret stays valid.
    try {
      node.setSelectionRange(start, end);
    } catch (error) {
      // Some input states disallow setSelectionRange; safe to ignore.
    }
  }

  document.addEventListener('input', function (event) {
    var node = event.target;

    if (!node || typeof node.matches !== 'function') {
      return;
    }

    // Capitalize the first letter of every word for the guest Full Name and the
    // create-account Full name field.
    if (node.matches('[data-kp-contact-full-name], [data-kp-signup-name]')) {
      applyTransform(node, capitalizeWords);
    } else if (node.matches('[data-kp-identifier-input]')) {
      applyTransform(node, lowercaseValue);
    }
  }, true);
})();

(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createContactController(options) {
    var contactRoot = options.contactRoot;
    var store = options.store;
    var lastVerificationKey = '';
    var lastIdentifierPrefillKey = '';
    var elements = {
      // The guest name and its error can belong to Delivery.
      error: options.checkoutRoot.querySelector('[data-kp-contact-error]'),
      fullName: options.checkoutRoot.querySelector('[data-kp-contact-full-name]'),
      companyToggle: contactRoot ? contactRoot.querySelector('[data-kp-contact-company-toggle]') : null,
      companyToggleRow: contactRoot ? contactRoot.querySelector('[data-kp-contact-company-toggle-row]') : null,
      companyField: contactRoot ? contactRoot.querySelector('[data-kp-contact-company-field]') : null,
      company: contactRoot ? contactRoot.querySelector('[data-kp-contact-company]') : null,
      firstName: contactRoot ? contactRoot.querySelector('[data-kp-contact-first-name]') : null,
      lastName: contactRoot ? contactRoot.querySelector('[data-kp-contact-last-name]') : null,
      email: contactRoot ? contactRoot.querySelector('[data-kp-contact-email]') : null,
      phone: contactRoot ? contactRoot.querySelector('[data-kp-contact-phone]') : null
    };

    function getState() {
      return store && typeof store.getState === 'function' ? (store.getState() || {}) : {};
    }

    function setText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
      node.hidden = !text;
    }

    function showError(message) {
      setText(elements.error, message || 'Enter valid contact details.');
    }

    function clearError() {
      setText(elements.error, '');
    }

    function markField(node, hasError) {
      if (!node) {
        return;
      }

      node.classList.toggle('is-error', !!hasError);
    }

    function clearFieldErrors() {
      [
        elements.fullName,
        elements.firstName,
        elements.lastName,
        elements.email,
        elements.phone
      ].forEach(function (node) {
        markField(node, false);
      });
    }

    function valueOf(node) {
      return node ? String(node.value || '').trim() : '';
    }

    // Delegates to the shared name utilities (assets/js/legacy-checkout/name-utils.js)
    // so the guest checkout and the "Create account" flow enforce identical rules.
    function parseFullName(value) {
      return namespace.nameUtils.parseFullName(value);
    }

    function syncNameFieldsFromFullName() {
      var parsedName;

      if (!elements.fullName) {
        return;
      }

      parsedName = parseFullName(valueOf(elements.fullName));

      if (elements.firstName) {
        elements.firstName.value = parsedName.firstName;
      }

      if (elements.lastName) {
        elements.lastName.value = parsedName.lastName;
      }

      syncCardholderNameFromFullName();
    }

    function syncFullNameFieldFromNames() {
      var fullName;

      if (!elements.fullName) {
        return;
      }

      fullName = [valueOf(elements.firstName), valueOf(elements.lastName)]
        .filter(Boolean)
        .join(' ')
        .trim();

      if (!valueOf(elements.fullName) && fullName) {
        elements.fullName.value = fullName;
      }
    }

    function syncCardholderNameFromFullName() {
      var cardholderNameNode;
      var fullName;
      var nextValue;

      if (!elements.fullName) {
        return;
      }

      cardholderNameNode = document.getElementById('card_holder_name');
      fullName = valueOf(elements.fullName);
      nextValue = fullName;

      if (!cardholderNameNode || !fullName) {
        return;
      }

      if (String(cardholderNameNode.value || '').trim() === nextValue) {
        return;
      }

      cardholderNameNode.value = nextValue;
      cardholderNameNode.dispatchEvent(new window.Event('input', { bubbles: true }));
      cardholderNameNode.dispatchEvent(new window.Event('change', { bubbles: true }));
    }

    function getIdentifierFallback() {
      var state = getState();
      var response = state.verificationResponse || {};
      var payload = state.signupIdentifierPayload || state.identifierPayload || {};
      var identifierType = String(
        response.identifier_type ||
        payload.identifier_type ||
        payload.type ||
        ''
      ).trim();
      var normalizedIdentifier = String(
        response.normalized_identifier ||
        payload.normalized_identifier ||
        payload.normalized ||
        payload.identifier ||
        ''
      ).trim();
      var email = String(response.login_email || '').trim().toLowerCase();
      var phone = '';

      if (!email && identifierType === 'email' && isValidEmail(normalizedIdentifier)) {
        email = normalizedIdentifier.toLowerCase();
      }

      if (identifierType === 'phone' && normalizedIdentifier) {
        phone = normalizedIdentifier;
      }

      return {
        type: identifierType,
        email: email,
        phone: phone
      };
    }

    function applyIdentifierFallback() {
      var fallback = getIdentifierFallback();

      if (elements.email && fallback.email && valueOf(elements.email).toLowerCase() !== fallback.email.toLowerCase()) {
        elements.email.value = fallback.email;
      }

      if (elements.phone && fallback.phone && valueOf(elements.phone) !== fallback.phone) {
        elements.phone.value = fallback.phone;
      }

      return fallback;
    }

    function updateStore() {
      syncNameFieldsFromFullName();
      applyIdentifierFallback();

      store.setState({
        contact: {
          firstName: valueOf(elements.firstName),
          lastName: valueOf(elements.lastName),
          email: valueOf(elements.email),
          phone: valueOf(elements.phone),
          company: valueOf(elements.company)
        }
      });
    }

    function getValues() {
      syncNameFieldsFromFullName();
      applyIdentifierFallback();

      return {
        firstName: valueOf(elements.firstName),
        lastName: valueOf(elements.lastName),
        email: valueOf(elements.email),
        phone: valueOf(elements.phone),
        company: valueOf(elements.company)
      };
    }

    function isValidEmail(value) {
      return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value || '').trim().toLowerCase());
    }

    function isValidLegacyFullName(value) {
      return namespace.nameUtils.isValidLegacyFullName(value);
    }

    function validate(showErrors) {
      var shouldShowErrors = showErrors !== false;
      var fullName = valueOf(elements.fullName);
      var parsedName = parseFullName(fullName);
      var firstName = fullName ? parsedName.firstName : valueOf(elements.firstName);
      var lastName = fullName ? parsedName.lastName : valueOf(elements.lastName);
      var normalizedName = [firstName, lastName].filter(Boolean).join(' ').trim();
      var fallback = applyIdentifierFallback();
      var email = valueOf(elements.email) || fallback.email;
      var phone = valueOf(elements.phone) || fallback.phone;
      var phoneDigits = phone.replace(/\D/g, '');

      if (shouldShowErrors) {
        clearError();
        clearFieldErrors();
      }

      if (!firstName) {
        if (shouldShowErrors) {
          markField(elements.fullName || elements.firstName, true);
        }
        return elements.fullName ? 'Enter your full name' : 'First name is a required field.';
      }

      if (!lastName) {
        if (shouldShowErrors) {
          markField(elements.fullName || elements.lastName, true);
        }
        return elements.fullName ? 'Enter your full name' : 'Last name is a required field.';
      }

      if (!isValidLegacyFullName(normalizedName)) {
        if (shouldShowErrors) {
          markField(elements.fullName || elements.firstName, true);
          if (!elements.fullName) {
            markField(elements.lastName, true);
          }
        }
        return 'Enter a valid name. Avoid using numbers or special symbols';
      }

      if (email && !isValidEmail(email)) {
        if (shouldShowErrors) {
          markField(elements.email, true);
        }
        return 'Enter a valid email address.';
      }

      if (phone && phoneDigits.length < 7) {
        if (shouldShowErrors) {
          markField(elements.phone, true);
        }
        return 'Enter a valid phone number.';
      }

      if (!isValidEmail(email) && phoneDigits.length < 7) {
        if (shouldShowErrors) {
          markField(elements.fullName, false);
        }
        return 'Enter a valid email address or phone number.';
      }

      return '';
    }

    function getSubmissionData() {
      syncNameFieldsFromFullName();

      var message = validate(true);

      if (message) {
        showError(message);

        return {
          valid: false,
          message: message
        };
      }

      updateStore();

      var payload = {
        billing_first_name: valueOf(elements.firstName),
        billing_last_name: valueOf(elements.lastName),
        billing_company: valueOf(elements.company)
      };

      if (valueOf(elements.email)) {
        payload.billing_email = valueOf(elements.email);
      }

      if (valueOf(elements.phone)) {
        payload.billing_phone = valueOf(elements.phone);
      }

      return {
        valid: true,
        payload: payload
      };
    }

    function prefillFromVerification(response) {
      var identifierType;
      var normalizedIdentifier;
      var emailCandidate;
      var phoneCandidate;
      var currentKey;

      if (!response) {
        return;
      }

      identifierType = String(response.identifier_type || '').trim();
      normalizedIdentifier = String(response.normalized_identifier || '').trim();
      currentKey = [
        String(response.login_email || '').trim(),
        identifierType,
        normalizedIdentifier
      ].join('|');

      if (!currentKey || currentKey === lastVerificationKey) {
        return;
      }

      lastVerificationKey = currentKey;
      emailCandidate = String(response.login_email || '').trim();

      if (!emailCandidate && identifierType === 'email') {
        emailCandidate = normalizedIdentifier;
      }

      if (emailCandidate && valueOf(elements.email).toLowerCase() !== emailCandidate.toLowerCase()) {
        elements.email.value = emailCandidate;
      }

      if (identifierType === 'phone') {
        phoneCandidate = normalizedIdentifier;

        if (!valueOf(elements.phone) && phoneCandidate) {
          elements.phone.value = phoneCandidate;
        }
      }

      updateStore();
    }

    function prefillFromIdentifier(identifierPayload) {
      var identifierType;
      var normalizedIdentifier;
      var currentKey;

      if (!identifierPayload) {
        return;
      }

      identifierType = String(identifierPayload.identifier_type || identifierPayload.type || '').trim();
      normalizedIdentifier = String(
        identifierPayload.normalized_identifier ||
        identifierPayload.normalized ||
        identifierPayload.identifier ||
        ''
      ).trim();
      currentKey = [identifierType, normalizedIdentifier].join('|');

      if (!currentKey || currentKey === lastIdentifierPrefillKey) {
        return;
      }

      lastIdentifierPrefillKey = currentKey;

      if (identifierType === 'email' && normalizedIdentifier && valueOf(elements.email).toLowerCase() !== normalizedIdentifier.toLowerCase()) {
        elements.email.value = normalizedIdentifier.toLowerCase();
      }

      if (identifierType === 'phone' && normalizedIdentifier && valueOf(elements.phone) !== normalizedIdentifier) {
        elements.phone.value = normalizedIdentifier;
      }

      updateStore();
    }

    function bind() {
      var nodes = [
        elements.firstName,
        elements.lastName,
        elements.email,
        elements.phone
      ];

      nodes.forEach(function (node) {
        if (!node) {
          return;
        }

        $(node)
          .off('.kreplingLegacyContact')
          .on('input.kreplingLegacyContact change.kreplingLegacyContact', function () {
            clearError();
            markField(node, false);
            updateStore();
          });
      });

      if (elements.fullName) {
        $(elements.fullName)
          .off('.kreplingLegacyContactFullName')
          .on('input.kreplingLegacyContactFullName change.kreplingLegacyContactFullName', function () {
            clearError();
            markField(elements.fullName, false);
            syncNameFieldsFromFullName();
            updateStore();
          });
      }

      if (elements.companyToggle && elements.companyField) {
        $(elements.companyToggle)
          .off('.kreplingLegacyContactCompany')
          .on('click.kreplingLegacyContactCompany', function (event) {
            event.preventDefault();
            elements.companyField.hidden = false;
            if (elements.companyToggleRow) {
              elements.companyToggleRow.hidden = true;
            }
            window.setTimeout(function () {
              if (elements.company) {
                elements.company.focus();
              }
            }, 0);
          });
      }

      if (store && typeof store.subscribe === 'function') {
        store.subscribe(function (state) {
          prefillFromVerification(state ? state.verificationResponse : null);

          if (state && (state.signupMode === 'unrecognized' || state.signupMode === 'store_account')) {
            prefillFromIdentifier(state.signupIdentifierPayload || state.identifierPayload || null);
          }
        });
      }

      syncFullNameFieldFromNames();
      applyIdentifierFallback();
      syncCardholderNameFromFullName();
      updateStore();
    }

    return {
      bind: bind,
      clearError: clearError,
      getSubmissionData: getSubmissionData,
      isReadyForPayment: function () {
        return validate(false) === '';
      },
      getValues: getValues,
      prefillFromIdentifier: prefillFromIdentifier
    };
  }

  namespace.createContactController = createContactController;
})(window, window.jQuery);

(function (window, document) {
  'use strict';

  // Drawer-only guest collapse: once the Full Name (contact section) + Email
  // (auth/identifier section) are valid, fold them into a compact "Contact … /
  // Change" card 3s after focus leaves both fields — mirroring the guest address
  // and new-card collapse. Display-only: nothing is moved, cleared, or submitted;
  // it toggles a single attribute and CSS does the show/hide, so the identity /
  // OTP / submission flow is untouched. Document-delegated + guarded so it binds
  // once and survives drawer re-renders.
  if (window.__kreplingGuestContactCollapseBound) {
    return;
  }
  window.__kreplingGuestContactCollapseBound = true;

  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};
  var COLLAPSE_DELAY = 3000;
  var NAME_SELECTOR = '[data-kp-contact-full-name]';
  var EMAIL_SELECTOR = '[data-kp-identifier-input]';
  var collapseTimer = null;
  // True while a "Change" expand is settling, so the focus churn from re-showing
  // the fields doesn't immediately re-arm the countdown.
  var expanding = false;

  function valueOf(node) {
    return node ? String(node.value || '').trim() : '';
  }

  function isValidEmail(value) {
    return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value || '').trim().toLowerCase());
  }

  function isValidName(value) {
    return /^[\p{L}]+(?:[ '-][\p{L}]+)+$/u.test(String(value || '').trim());
  }

  // The identifier can be email or phone (guest can "use phone instead"); accept
  // either so the collapse works for both, and display whatever was typed.
  function isValidIdentifier(value) {
    var normalized = String(value || '').trim();

    return isValidEmail(normalized) || normalized.replace(/\D/g, '').length >= 7;
  }

  // Resolve the active drawer guest-contact context, or null when the collapse
  // does not apply (no drawer, not the guest tab, or any field/card missing).
  function getContext() {
    var view = document.querySelector('.kp-drawer [data-kp-checkout-tab]');

    if (!view || view.getAttribute('data-kp-checkout-tab') !== 'guest') {
      return null;
    }

    var nameInput = document.querySelector('.kp-drawer ' + NAME_SELECTOR);
    var emailInput = document.querySelector('.kp-drawer ' + EMAIL_SELECTOR);
    var summary = document.querySelector('.kp-drawer [data-kp-guest-contact-summary]');

    if (!nameInput || !emailInput || !summary) {
      return null;
    }

    return {
      view: view,
      nameInput: nameInput,
      emailInput: emailInput,
      summary: summary
    };
  }

  function isComplete(context) {
    return isValidName(valueOf(context.nameInput)) && isValidIdentifier(valueOf(context.emailInput));
  }

  function isCollapsed(context) {
    return context.view.getAttribute('data-kp-guest-contact-collapsed') === 'true';
  }

  function setText(node, text) {
    if (!node) {
      return;
    }

    node.textContent = text || '';
    node.hidden = !text;
  }

  function fillSummary(context) {
    setText(context.summary.querySelector('[data-kp-guest-contact-summary-name]'), valueOf(context.nameInput));
    setText(context.summary.querySelector('[data-kp-guest-contact-summary-email]'), valueOf(context.emailInput));
  }

  function clearTimer() {
    if (collapseTimer) {
      window.clearTimeout(collapseTimer);
      collapseTimer = null;
    }
  }

  function collapse(context) {
    clearTimer();
    fillSummary(context);
    context.view.setAttribute('data-kp-guest-contact-collapsed', 'true');
  }

  function expand(context) {
    clearTimer();
    expanding = true;
    context.view.setAttribute('data-kp-guest-contact-collapsed', 'false');

    window.setTimeout(function () {
      try {
        context.nameInput.focus();
      } catch (error) {
        // Focus is best-effort; ignore environments that reject it.
      }

      // Drop any countdown the expand's focus churn slipped in, then re-enable
      // collapse once focus has landed in the field.
      clearTimer();
      window.setTimeout(function () {
        expanding = false;
      }, 60);
    }, 0);
  }

  // (Re)arm the collapse countdown. Called when the shopper types into or leaves
  // the name/email fields: once both are valid, fold them away after 3s of
  // inactivity. The timer is idle-based (not gated on focus leaving) so re-editing
  // via "Change" re-folds even if the shopper finishes without blurring onto
  // another focusable element. Each keystroke resets it (see the input handler).
  function scheduleCollapse() {
    if (expanding) {
      return;
    }

    clearTimer();

    var context = getContext();

    if (!context || isCollapsed(context) || !isComplete(context)) {
      return;
    }

    collapseTimer = window.setTimeout(function () {
      collapseTimer = null;

      var next = getContext();

      if (next && !isCollapsed(next) && isComplete(next)) {
        collapse(next);
      }
    }, COLLAPSE_DELAY);
  }

  function isTrackedField(node) {
    return !!(
      node &&
      typeof node.matches === 'function' &&
      node.matches(NAME_SELECTOR + ', ' + EMAIL_SELECTOR) &&
      typeof node.closest === 'function' &&
      node.closest('.kp-drawer')
    );
  }

  // Focus leaving a tracked field: defer so document.activeElement settles, then
  // arm the countdown if focus has left both fields.
  document.addEventListener('focusout', function (event) {
    if (!isTrackedField(event.target)) {
      return;
    }

    window.setTimeout(scheduleCollapse, 0);
  }, true);

  // Focus returning to a tracked field cancels a pending collapse (a fresh
  // keystroke re-arms it via the input handler below).
  document.addEventListener('focusin', function (event) {
    if (!isTrackedField(event.target)) {
      return;
    }

    clearTimer();
  }, true);

  // Typing into a tracked field (re)arms the idle countdown, so editing the name
  // or email — e.g. after "Change" — re-folds the card once entry settles, even
  // if the shopper never blurs onto another focusable element.
  document.addEventListener('input', function (event) {
    if (!isTrackedField(event.target)) {
      return;
    }

    scheduleCollapse();
  }, true);

  // "Change" on the summary card re-opens the fields for editing.
  document.addEventListener('click', function (event) {
    var target = event.target;

    if (!target || typeof target.closest !== 'function') {
      return;
    }

    var change = target.closest('[data-kp-guest-contact-change]');

    if (!change || !change.closest('.kp-drawer')) {
      return;
    }

    event.preventDefault();

    var context = getContext();

    if (context) {
      expand(context);
    }
  }, false);

  // Programmatic collapse for other controllers (e.g. auth-mode.js folds the
  // name/email into the card immediately after "Create account & continue").
  // No-ops outside the drawer / guest tab, or if the entry isn't valid.
  namespace.collapseGuestContact = function () {
    var context = getContext();

    if (context && !isCollapsed(context) && isComplete(context)) {
      collapse(context);
    }
  };
})(window, document);
