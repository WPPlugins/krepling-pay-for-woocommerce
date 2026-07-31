(function (window, document) {
  'use strict';

  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  /**
   * Sign in / Create account toggle for the verification panel.
   *
   * Sign-in mode is a thin presentational layer over the existing smart-
   * identifier flow: the same identifier input + Continue button (and their
   * account-lookup / OTP logic) are reused untouched. In the drawer that
   * Continue button is the explicit submit (identifier auto-submit is disabled);
   * the verification-code field still auto-submits.
   *
   * Create mode reveals a Full-name field, relabels the button, and forces email
   * entry. Submitting it does NOT verify (no OTP) — it captures the name + email
   * and continues as a guest; the account is created server-side at payment.
   *
   * The Full name is mirrored into the contact section's first/last name fields
   * so it is not collected and then discarded.
   */
  function createAuthModeController(options) {
    options = options || {};

    var root = options.rootElement || document;
    var panel = root.querySelector('[data-kp-auth-verify-panel]');
    var view = root.querySelector('[data-kp-checkout-tab]');
    var toCreate = root.querySelector('[data-kp-auth-to-create]');
    var toSignin = root.querySelector('[data-kp-auth-to-signin]');
    var nameInput = root.querySelector('[data-kp-signup-name]');
    var modeToggle = root.querySelector('[data-kp-identifier-mode-toggle]');
    var identifierInput = root.querySelector('[data-kp-identifier-input]');
    var firstNameInput = root.querySelector('[data-kp-contact-first-name]');
    var lastNameInput = root.querySelector('[data-kp-contact-last-name]');
    var contactEmailInput = root.querySelector('[data-kp-contact-email]');
    var createBanner = root.querySelector('[data-kp-create-banner]');
    var view = root.querySelector('[data-kp-checkout-view]');
    var contactFullNameInput = root.querySelector('[data-kp-contact-full-name]');
    var guestWelcomeBar = root.querySelector('[data-kp-welcome-bar-guest]');
    var guestWelcomeText = root.querySelector('[data-kp-welcome-guest-text]');
    var accountCreatedUndo = root.querySelector('[data-kp-account-created-undo]');
    var identifierError = root.querySelector('[data-kp-identifier-error]');
    var nameError = root.querySelector('[data-kp-signup-name-error]');
    var bound = false;

    // Toggle a create-account field's red border + inline message (matches the
    // guest checkout validation styling).
    function markCreateFieldError(inputEl, errorEl, invalid, message) {
      if (inputEl) {
        inputEl.classList.toggle('is-error', !!invalid);
      }
      if (errorEl) {
        errorEl.textContent = invalid ? (message || '') : '';
        errorEl.hidden = !invalid;
      }
    }

    // Full-name validation reuses the shared name utilities so the "Create
    // account" name field enforces exactly the same rules as the guest checkout.
    function validateCreateFullName(fullName) {
      return namespace.nameUtils.validateFullName(fullName);
    }

    function setMode(mode) {
      if (panel) {
        panel.setAttribute('data-kp-auth-mode', mode);
      }
    }

    function dispatchInput(node) {
      try {
        node.dispatchEvent(new window.Event('input', { bubbles: true }));
        node.dispatchEvent(new window.Event('change', { bubbles: true }));
      } catch (error) {
        /* no-op */
      }
    }

    // The identifier toggle exposes data-mode-target="email" only while it is
    // currently in phone mode; clicking it returns the field to email entry.
    function ensureEmailMode() {
      if (modeToggle && modeToggle.getAttribute('data-mode-target') === 'email') {
        modeToggle.click();
      }
    }

    function syncName() {
      if (!nameInput) {
        return;
      }

      var full = String(nameInput.value || '').trim();
      if (!full) {
        return;
      }

      var parts = full.split(/\s+/);
      var first = parts.shift() || '';
      var last = parts.join(' ');

      if (firstNameInput) {
        firstNameInput.value = first;
        dispatchInput(firstNameInput);
      }

      if (lastNameInput) {
        lastNameInput.value = last;
        dispatchInput(lastNameInput);
      }
    }

    function clearCreateErrors() {
      markCreateFieldError(nameInput, nameError, false, '');
      markCreateFieldError(identifierInput, identifierError, false, '');
    }

    function showCreate() {
      clearCreateErrors();
      ensureEmailMode();
      setMode('create');
      if (nameInput) {
        try {
          nameInput.focus();
        } catch (error) {
          /* no-op */
        }
      }
    }

    function showSignin() {
      clearCreateErrors();
      hideBanner();
      setMode('signin');
    }

    function escapeHtml(value) {
      return String(value).replace(/[&<>"']/g, function (ch) {
        return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch];
      });
    }

    function showBanner(firstName) {
      if (!createBanner) {
        return;
      }

      // Layout feedback item 12: a thin stroked check (SVG) instead of the heavy
      // &#10003; glyph, so the tick reads light like the design.
      var tick = '<span class="kp-legacy-checkout__create-banner-tick" aria-hidden="true">' +
        '<svg viewBox="0 0 24 24" width="15" height="15" fill="none" xmlns="http://www.w3.org/2000/svg">' +
        '<path d="M4.5 12.5l4.8 4.8L19.5 7" stroke="currentColor" stroke-width="1.7" ' +
        'stroke-linecap="round" stroke-linejoin="round"/></svg></span>';

      createBanner.innerHTML = tick + ' ' +
        (firstName
          ? 'Account created for <strong>' + escapeHtml(firstName) + '</strong> &mdash; enter your details to finish your first order.'
          : 'Account created &mdash; enter your details to finish your first order.');
      createBanner.hidden = false;
    }

    function hideBanner() {
      if (createBanner) {
        createBanner.hidden = true;
        createBanner.innerHTML = '';
      }
    }

    // Flag the checkout view so the drawer CSS hides the Sign in / Guest tabs and
    // reveals the guest welcome bar. Drawer-only effect (CSS is .kp-drawer-scoped);
    // setting it on the full-page checkout is a harmless no-op.
    function setAccountCreated(on) {
      if (!view) {
        return;
      }

      if (on) {
        view.setAttribute('data-kp-account-created', 'true');
      } else {
        view.removeAttribute('data-kp-account-created');
      }
    }

    function showGuestWelcome(firstName) {
      if (!guestWelcomeText) {
        return;
      }

      guestWelcomeText.innerHTML = firstName
        ? "You're all set, <strong>" + escapeHtml(firstName) + '</strong>'
        : "You're all set";
    }

    function hideGuestWelcome() {
      if (guestWelcomeText) {
        guestWelcomeText.innerHTML = '';
      }
    }

    function isCreateMode() {
      return !!panel && panel.getAttribute('data-kp-auth-mode') === 'create';
    }

    // Toggling "Use phone instead" / "Use email instead" clears the identifier
    // input (setManualMode). When the shopper returns to email entry, restore
    // the email they typed earlier (kept in the contact email field) so it is
    // not lost — they only lose it on a manual page refresh. Deferred so it runs
    // after the smart-identifier toggle handler has finished clearing the field.
    function onModeToggleClick() {
      window.setTimeout(function () {
        if (!modeToggle || !identifierInput) {
          return;
        }

        // After the switch, data-mode-target="phone" means we are now in email
        // mode (the button offers to switch to phone next).
        if (modeToggle.getAttribute('data-mode-target') !== 'phone') {
          return;
        }

        if (String(identifierInput.value || '').trim() !== '') {
          return;
        }

        var email = contactEmailInput ? String(contactEmailInput.value || '').trim() : '';
        if (!email) {
          return;
        }

        identifierInput.value = email;
        dispatchInput(identifierInput);
      }, 0);
    }

    function switchToGuestTab() {
      if (!view) {
        return;
      }

      view.setAttribute('data-kp-checkout-tab', 'guest');

      var tabs = view.querySelectorAll('[data-kp-checkout-tab-btn]');
      Array.prototype.forEach.call(tabs, function (btn) {
        var active = btn.getAttribute('data-kp-checkout-tab-btn') === 'guest';
        btn.classList.toggle('is-active', active);
        btn.setAttribute('aria-selected', active ? 'true' : 'false');
      });
    }

    // Create-account submit: a brand-new account is NOT verified up front (no
    // OTP). We capture the name + email and continue as a guest — the rest of
    // the checkout shows immediately and the account is created server-side at
    // payment. Runs in the capturing phase on an ancestor so it pre-empts the
    // smart-identifier Continue handler (which would otherwise run the lookup +
    // OTP). Sign-in mode is untouched (handler returns early).
    function onPanelClickCapture(event) {
      if (!isCreateMode()) {
        return;
      }

      var target = event.target;
      var submit = target && typeof target.closest === 'function'
        ? target.closest('[data-kp-identifier-submit]')
        : null;

      if (!submit) {
        return;
      }

      event.preventDefault();
      event.stopImmediatePropagation();

      // Validate Full name + Email before continuing: show the red border + inline
      // message on each (matching the guest checkout), and block until both are
      // valid. Create mode always forces email entry, so the identifier is an
      // email here.
      var email = identifierInput ? String(identifierInput.value || '').trim() : '';
      var fullName = nameInput ? String(nameInput.value || '').trim() : '';
      var emailEmpty = email === '';
      var emailValid = /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(email);
      // Same full-name rules as the guest checkout tab (first + last, letters only).
      var nameMessage = validateCreateFullName(fullName);
      var nameInvalid = nameMessage !== '';
      var emailInvalid = emailEmpty || !emailValid;

      markCreateFieldError(nameInput, nameError, nameInvalid, nameMessage);
      markCreateFieldError(
        identifierInput,
        identifierError,
        emailInvalid,
        emailEmpty
          ? 'Enter your email address — we send your receipt and order updates here.'
          : 'That email doesn’t look complete — it should look like name@email.com.'
      );

      if (nameInvalid || emailInvalid) {
        var focusEl = nameInvalid ? nameInput : identifierInput;
        if (focusEl) {
          try {
            focusEl.focus();
          } catch (error) {
            /* no-op */
          }
        }
        return;
      }

      syncName();

      // Persist the typed email as the account email. The account is NOT created
      // now — it is created at Pay (existing flow), and this email is what the
      // tokenize/order payload submits. If the shopper later switches to "Use
      // phone instead" in the guest tab, contact.js only ever *sets* the field
      // matching the identifier type and never clears the other, so this email
      // survives and both email + phone are linked to the new account.
      if (contactEmailInput) {
        contactEmailInput.value = email;
        dispatchInput(contactEmailInput);
      }

      var fullName = nameInput ? String(nameInput.value || '').trim() : '';
      var firstName = fullName ? fullName.split(/\s+/)[0] : '';

      switchToGuestTab();
      showBanner(firstName);
      // Leave the (now hidden) panel in sign-in mode so re-opening the Sign in
      // tab shows the default sign-in state rather than the create form.
      setMode('signin');

      // Enter the drawer "create account complete" layout: reuse the single
      // existing address / card sections (already shown by the guest-tab rules),
      // additionally hide the tabs + show the welcome bar (via the flag below),
      // and fold the entered name/email into the CONTACT card. Mirror the full
      // name into the contact Full Name field first so the card + checkout submit
      // carry it. All drawer-only — no-ops on the full-page checkout.
      if (contactFullNameInput) {
        contactFullNameInput.value = fullName;
        dispatchInput(contactFullNameInput);
      }

      setAccountCreated(true);
      showGuestWelcome(firstName);

      if (typeof namespace.collapseGuestContact === 'function') {
        namespace.collapseGuestContact();
      }
    }

    function bind() {
      if (bound || !panel) {
        return;
      }
      bound = true;

      if (toCreate) {
        toCreate.addEventListener('click', showCreate);
      }
      if (toSignin) {
        toSignin.addEventListener('click', showSignin);
      }
      if (nameInput) {
        nameInput.addEventListener('input', syncName);
      }
      if (modeToggle) {
        modeToggle.addEventListener('click', onModeToggleClick);
      }

      panel.addEventListener('click', onPanelClickCapture, true);

      // Guest welcome bar "Log out" backs out of the create-account state: drop
      // the flag (tabs reappear, welcome bar hides), clear the banner, and re-open
      // the contact entry so the shopper can edit their name / email again. This
      // is NOT the WP logout wired to [data-kp-welcome-logout]; the shopper was
      // never logged in (the account is created server-side at payment).
      if (accountCreatedUndo) {
        accountCreatedUndo.addEventListener('click', function (event) {
          event.preventDefault();
          setAccountCreated(false);
          hideGuestWelcome();
          hideBanner();

          if (view) {
            view.setAttribute('data-kp-guest-contact-collapsed', 'false');
          }
        });
      }
    }

    return { bind: bind };
  }

  namespace.createAuthModeController = createAuthModeController;
})(window, document);
