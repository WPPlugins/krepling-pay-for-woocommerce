(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createContactController(options) {
    var contactRoot = options.contactRoot;
    var store = options.store;
    var lastVerificationKey = '';
    var lastIdentifierPrefillKey = '';
    var elements = {
      error: contactRoot ? contactRoot.querySelector('[data-kp-contact-error]') : null,
      fullName: contactRoot ? contactRoot.querySelector('[data-kp-contact-full-name]') : null,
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

    function parseFullName(value) {
      var normalized = String(value || '').trim();
      var parts;
      var lastName;

      if (!normalized) {
        return {
          firstName: '',
          lastName: ''
        };
      }

      parts = normalized.split(/\s+/);

      if (parts.length === 1) {
        return {
          firstName: parts[0],
          lastName: ''
        };
      }

      lastName = parts.pop() || '';

      return {
        firstName: parts.join(' '),
        lastName: lastName
      };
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
      return /^[\p{L}]+(?:[ '-][\p{L}]+)+$/u.test(String(value || '').trim());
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

          if (state && state.signupMode === 'unrecognized') {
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
