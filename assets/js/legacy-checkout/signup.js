(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createSignupController(options) {
    var contactRoot = options.contactRoot;
    var shellRoot = contactRoot ? contactRoot.closest('.kp-legacy-checkout') : null;
    var store = options.store;
    var api = options.api;
    var contact = options.contact;
    var elements = {
      root: contactRoot ? contactRoot.querySelector('[data-kp-signup-root]') : null,
      note: contactRoot ? contactRoot.querySelector('[data-kp-signup-note]') : null,
      status: contactRoot ? contactRoot.querySelector('[data-kp-signup-status]') : null,
      error: contactRoot ? contactRoot.querySelector('[data-kp-signup-error]') : null,
      sendButton: contactRoot ? contactRoot.querySelector('[data-kp-signup-send]') : null,
      otpPanel: contactRoot ? contactRoot.querySelector('[data-kp-signup-otp-panel]') : null,
      otpInput: contactRoot ? contactRoot.querySelector('[data-kp-signup-otp]') : null,
      verifyButton: contactRoot ? contactRoot.querySelector('[data-kp-signup-verify]') : null,
      resendButton: contactRoot ? contactRoot.querySelector('[data-kp-signup-resend]') : null,
      emailInput: contactRoot ? contactRoot.querySelector('[data-kp-contact-email]') : null,
      savePaymentToggle: shellRoot ? shellRoot.querySelector('[data-kp-save-payment-toggle]') : null
    };
    var autoSendTimer = 0;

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

    function setBusy(node, isBusy) {
      if (!node) {
        return;
      }

      node.disabled = !!isBusy;
      node.classList.toggle('is-busy', !!isBusy);
      node.setAttribute('aria-busy', isBusy ? 'true' : 'false');
    }

    function showError(message) {
      setText(elements.status, '');
      setText(elements.error, message || 'Unable to continue with signup verification.');
    }

    function showStatus(message) {
      setText(elements.error, '');
      setText(elements.status, message || '');
    }

    function clearMessages() {
      setText(elements.status, '');
      setText(elements.error, '');
    }

    function hideOtpPanel() {
      if (elements.otpPanel) {
        elements.otpPanel.hidden = true;
      }
    }

    function showOtpPanel() {
      if (!elements.otpPanel) {
        return;
      }

      elements.otpPanel.hidden = false;

      if (elements.otpInput) {
        window.setTimeout(function () {
          elements.otpInput.focus();
        }, 0);
      }
    }

    function valueOf(node) {
      return node ? String(node.value || '').trim() : '';
    }

    function parseResponse(rawResponse) {
      if (typeof rawResponse === 'string') {
        try {
          return JSON.parse(rawResponse);
        } catch (error) {
          return {
            status: 500,
            message: 'Invalid response.'
          };
        }
      }

      return rawResponse || {};
    }

    function isValidEmail(value) {
      return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value || '').trim().toLowerCase());
    }

    function savePaymentEnabled() {
      return !elements.savePaymentToggle || !!elements.savePaymentToggle.checked;
    }

    function getSignupContext(state) {
      var currentState = state || getState();
      var viewModel = currentState.viewModel || {};
      var auth = viewModel.auth || {};

      if (auth.is_authenticated || currentState.signupMode !== 'unrecognized' || !savePaymentEnabled()) {
        return null;
      }

      return currentState.signupIdentifierPayload || currentState.identifierPayload || null;
    }

    function resetVerificationState(clearStatus) {
      var currentState = getState();

      if (currentState.signupEmailVerified || currentState.signupOtpSent || currentState.signupVerifiedEmail) {
        store.setState({
          signupEmailVerified: false,
          signupOtpSent: false,
          signupVerifiedEmail: '',
          signupLastOtpEmail: ''
        });
      }

      if (elements.otpInput) {
        elements.otpInput.value = '';
      }

      hideOtpPanel();
      setText(elements.error, '');

      if (clearStatus !== false) {
        setText(elements.status, '');
      }
    }

    function updateVisibility() {
      var signupContext = getSignupContext();
      var identifierType;
      var verifiedEmail;

      if (!elements.root) {
        return;
      }

      if (!signupContext) {
        elements.root.hidden = true;
        clearMessages();
        hideOtpPanel();
        return;
      }

      identifierType = String(signupContext.identifier_type || signupContext.type || '').trim();
      verifiedEmail = String(getState().signupVerifiedEmail || '').trim().toLowerCase();
      elements.root.hidden = false;

      if (elements.note) {
        elements.note.textContent = identifierType === 'phone'
          ? 'No existing Krepling account matched that phone number. Verify your email below to create one before payment.'
          : 'No existing Krepling account matched that email address. Verify it below to create your Krepling account before payment.';
      }

      if (
        getState().signupEmailVerified &&
        verifiedEmail !== '' &&
        verifiedEmail === valueOf(elements.emailInput).toLowerCase()
      ) {
        hideOtpPanel();
        showStatus('Email verified. Your Krepling account can be created when you submit payment.');
        return;
      }

      if (getState().signupOtpSent) {
        showOtpPanel();
      } else {
        hideOtpPanel();
      }
    }

    function getSubmissionData() {
      var signupContext = getSignupContext();
      var contactValues;
      var identifierType;
      var normalizedIdentifier;
      var verifiedEmail;

      if (!signupContext) {
        return {
          valid: true,
          payload: {}
        };
      }

      contactValues = contact && typeof contact.getValues === 'function'
        ? contact.getValues()
        : {
            email: valueOf(elements.emailInput)
          };
      verifiedEmail = String(getState().signupVerifiedEmail || '').trim().toLowerCase();

      if (!isValidEmail(contactValues.email)) {
        return {
          valid: false,
          message: 'Enter a valid email address before continuing.'
        };
      }

      if (!getState().signupEmailVerified || verifiedEmail !== String(contactValues.email || '').trim().toLowerCase()) {
        return {
          valid: false,
          message: 'Verify your email address to create your Krepling account before continuing.'
        };
      }

      identifierType = String(signupContext.identifier_type || signupContext.type || '').trim();
      normalizedIdentifier = String(
        signupContext.normalized_identifier ||
        signupContext.normalized ||
        signupContext.identifier ||
        ''
      ).trim();

      if (identifierType === 'email') {
        normalizedIdentifier = String(contactValues.email || '').trim().toLowerCase();
      }

      return {
        valid: true,
        payload: {
          signup_required: '1',
          signup_email_verified: '1',
          signup_verified_email: String(contactValues.email || '').trim().toLowerCase(),
          signup_identifier_type: identifierType,
          signup_normalized_identifier: normalizedIdentifier,
          signup_country_iso2: String(signupContext.country_iso2 || '').trim().toUpperCase()
        }
      };
    }

    function sendVerificationCode(forceResend) {
      var submission = getSubmissionData();
      var email = valueOf(elements.emailInput).toLowerCase();
      var currentState = getState();

      clearMessages();

      if (!getSignupContext()) {
        return;
      }

      if (!submission.valid && !isValidEmail(email)) {
        showError(submission.message || 'Enter a valid email address before continuing.');
        if (elements.emailInput) {
          elements.emailInput.classList.add('is-error');
          elements.emailInput.focus();
        }
        return;
      }

      if (
        !forceResend &&
        currentState.signupEmailVerified &&
        String(currentState.signupVerifiedEmail || '').trim().toLowerCase() === email
      ) {
        showStatus('Email already verified. Continue to payment.');
        return;
      }

      setBusy(elements.sendButton, true);
      setBusy(elements.resendButton, true);

      api.request('getSignupEmailOtp', {
        email: email
      }).done(function (rawResponse) {
        var response = parseResponse(rawResponse);
        var responseStatus = parseInt(response.status, 10);

        if (isSuccessStatus(responseStatus)) {
          store.setState({
            signupOtpSent: true,
            signupEmailVerified: false,
            signupVerifiedEmail: '',
            signupLastOtpEmail: email
          });
          showOtpPanel();
          showStatus(response.message || 'Verification code sent.');
          return;
        }

        showError(response.message || 'Unable to send the verification code.');
      }).fail(function () {
        showError('Unable to send the verification code.');
      }).always(function () {
        setBusy(elements.sendButton, false);
        setBusy(elements.resendButton, false);
      });
    }

    // The services API answers with HTTP-style statuses (200/201) while older
    // endpoints used 1/2; both mean success (same rule as login.js, addresses.js).
    function isSuccessStatus(status) {
      return status === 1 || status === 2 || (status >= 200 && status < 300);
    }

    function verifyEmailOtp() {
      var email = valueOf(elements.emailInput).toLowerCase();
      var otp = valueOf(elements.otpInput).replace(/\D/g, '').slice(0, 6);

      clearMessages();

      if (!getSignupContext()) {
        return;
      }

      if (!isValidEmail(email)) {
        showError('Enter a valid email address before continuing.');
        return;
      }

      if (otp.length !== 6) {
        showError('Enter 6-digit code');
        if (elements.otpInput) {
          elements.otpInput.focus();
        }
        return;
      }

      setBusy(elements.verifyButton, true);

      api.request('verifyOTP', {
        email: email,
        otp: otp
      }).done(function (rawResponse) {
        var response = parseResponse(rawResponse);

        if (isSuccessStatus(parseInt(response.status, 10))) {
          store.setState({
            signupEmailVerified: true,
            signupOtpSent: true,
            signupVerifiedEmail: email,
            signupLastOtpEmail: email
          });
          hideOtpPanel();
          showStatus('Email verified. Your Krepling account can be created when you submit payment.');
          return;
        }

        showError(response.message || 'That verification code is incorrect.');
      }).fail(function () {
        showError('Unable to verify the code right now.');
      }).always(function () {
        setBusy(elements.verifyButton, false);
      });
    }

    function scheduleAutoSend() {
      var email = valueOf(elements.emailInput).toLowerCase();
      var currentState = getState();

      window.clearTimeout(autoSendTimer);

      if (!getSignupContext() || !isValidEmail(email)) {
        return;
      }

      if (
        currentState.signupEmailVerified &&
        String(currentState.signupVerifiedEmail || '').trim().toLowerCase() === email
      ) {
        return;
      }

      if (
        currentState.signupOtpSent &&
        String(currentState.signupLastOtpEmail || '').trim().toLowerCase() === email
      ) {
        return;
      }

      autoSendTimer = window.setTimeout(function () {
        sendVerificationCode(false);
      }, 120);
    }

    function bind() {
      if (!contactRoot || !elements.root) {
        return;
      }

      if (elements.emailInput) {
        $(elements.emailInput)
          .off('.kreplingLegacySignup')
          .on('input.kreplingLegacySignup change.kreplingLegacySignup', function () {
            elements.emailInput.classList.remove('is-error');
            resetVerificationState(true);
          })
          .on('blur.kreplingLegacySignup', function () {
            scheduleAutoSend();
          });
      }

      if (elements.savePaymentToggle) {
        $(elements.savePaymentToggle)
          .off('.kreplingLegacySignupToggle')
          .on('change.kreplingLegacySignupToggle', function () {
            resetVerificationState(true);
            clearMessages();
            updateVisibility();

            if (savePaymentEnabled()) {
              scheduleAutoSend();
            }
          });
      }

      if (elements.sendButton) {
        $(elements.sendButton)
          .off('.kreplingLegacySignup')
          .on('click.kreplingLegacySignup', function () {
            sendVerificationCode(false);
          });
      }

      if (elements.resendButton) {
        $(elements.resendButton)
          .off('.kreplingLegacySignup')
          .on('click.kreplingLegacySignup', function () {
            sendVerificationCode(true);
          });
      }

      if (elements.verifyButton) {
        $(elements.verifyButton)
          .off('.kreplingLegacySignup')
          .on('click.kreplingLegacySignup', function () {
            verifyEmailOtp();
          });
      }

      if (elements.otpInput) {
        $(elements.otpInput)
          .off('.kreplingLegacySignup')
          .on('input.kreplingLegacySignup', function () {
            elements.otpInput.classList.remove('is-error');
            if (valueOf(elements.otpInput).replace(/\D/g, '').length === 6) {
              verifyEmailOtp();
            }
          });
      }

      if (store && typeof store.subscribe === 'function') {
        store.subscribe(function () {
          updateVisibility();
        });
      }

      updateVisibility();
    }

    return {
      bind: bind,
      getSubmissionData: getSubmissionData
    };
  }

  namespace.createSignupController = createSignupController;
})(window, window.jQuery);
