(function (window, document, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createSmartIdentifierController(options) {
    var api = options.api;
    var store = options.store;
    var ui = options.ui;
    var shellRoot = document.querySelector('.kp-legacy-checkout');
    var AUTO_SUBMIT_IDLE_MS = 1500;
    var DEFAULT_OTP_RESEND_COOLDOWN_SECONDS = 60;
    var SUPPORT_URL = 'https://pay.krepling.com/';
    var autoSubmitTimerId = 0;
    var resendTimerId = 0;
    var cooldownTimerId = 0;
    var cooldownExpiresAt = 0;
    var retryTimerId = 0;
    var onlineRetryHandler = null;
    var suppressBlur = false;
    var emptyPhoneMaskArmed = false;
    var skipNextEmptyPhoneMaskReset = false;
    var emptyPhoneMaskResetTimerId = 0;
    var suppressAutoSubmitFingerprint = '';

    function appendAuthDebug(eventType, context) {
      if (namespace.api && typeof namespace.api.appendAuthDebug === 'function') {
        namespace.api.appendAuthDebug(eventType, context || {});
      }
    }

    // Analytics emission. Never pass PII (identifier/email/phone/masked
    // destination) — only the allow-listed fields the tracker accepts.
    function trackAnalytics(eventName, params) {
      if (namespace.analytics && typeof namespace.analytics.track === 'function') {
        namespace.analytics.track(eventName, params || {});
      }
    }

    var analyticsState = {
      inputFocused: false,
      lastIdentifierEntered: '',
      otpEntered: false
    };
    var lastAutoSubmittedIdentifier = '';
    var otpFailureCount = 0;
    var recoveryOption = 'contact_support';
    var channelCooldownExpiries = {
      email: 0,
      sms: 0
    };
    var otpContext = {
      selectedChannel: '',
      otpChannel: '',
      availableChannels: [],
      fallbackChannels: [],
      channelDestinations: {},
      channelExplanation: '',
      identifierType: '',
      normalizedIdentifier: ''
    };
    var elements = {
      root: document.getElementById('smartIdentifierGroup'),
      flow: document.querySelector('[data-kp-auth-verify-panel]'),
      input: document.getElementById('smartIdentifierInput'),
      typeField: document.getElementById('smartIdentifierType'),
      normalizedField: document.getElementById('smartIdentifierNormalized'),
      countryField: document.getElementById('smartIdentifierCountry'),
      dialCodeField: document.getElementById('smartIdentifierDialCode'),
      clearButton: document.getElementById('smartIdentifierClear'),
      loader: document.getElementById('smartIdentifierLoader'),
      requestButton: document.getElementById('smartIdentifierRequestOtpButton'),
      status: document.getElementById('smartIdentifierStatus'),
      error: document.getElementById('smartIdentifierError'),
      otpPanel: document.getElementById('stepThirdId'),
      otpEntryPanel: document.getElementById('smartOtpEntryPanel'),
      otpInput: document.getElementById('smartIdentifierOtpInput'),
      otpBoxes: document.querySelectorAll('.kp-legacy-checkout__otp-box'),
      otpError: document.getElementById('verifySignupOtpError'),
      otpHeading: document.getElementById('smartOtpHeading'),
      otpCopy: document.getElementById('smartOtpCopy'),
      otpNote: document.getElementById('smartOtpChannelNote'),
      otpResendLink: document.getElementById('sendSmsOtpAgain'),
      otpResendContent: document.querySelector('.sms_content'),
      otpCountdown: document.querySelector('.countdown'),
      otpSwitchCta: document.getElementById('smartOtpSwitchChannelCta'),
      otpSwitchLink: document.getElementById('smartOtpSwitchChannelLink'),
      otpRecoveryCta: document.getElementById('smartOtpRecoveryCta'),
      otpRecoveryLink: document.getElementById('smartOtpRecoveryLink'),
      otpContinueGuest: document.getElementById('smartOtpContinueGuest'),
      recoveryPanel: document.getElementById('smartRecoveryPanel'),
      recoveryOptions: document.querySelectorAll('[data-recovery-option]'),
      recoveryCopy: document.getElementById('smartRecoveryPanelCopy'),
      recoveryPrimaryTitle: document.getElementById('smartRecoveryPrimaryTitle'),
      recoveryPrimaryCopy: document.getElementById('smartRecoveryPrimaryCopy'),
      recoveryAlternateOption: document.getElementById('smartRecoveryOptionAlternate'),
      recoveryAlternateIcon: document.getElementById('smartRecoveryAlternateIcon'),
      recoveryAlternateTitle: document.getElementById('smartRecoveryAlternateTitle'),
      recoveryAlternateCopy: document.getElementById('smartRecoveryAlternateCopy'),
      recoveryContinue: document.getElementById('smartRecoveryContinue'),
      recoveryBack: document.getElementById('smartRecoveryBack'),
      verifiedPanel: document.getElementById('otpVerifiedPanel'),
      verifiedTitle: document.querySelector('#otpVerifiedPanel .kp-legacy-checkout__verified-title'),
      verifiedCopy: document.querySelector('#otpVerifiedPanel .kp-legacy-checkout__verified-copy'),
      savePaymentToggle: shellRoot ? shellRoot.querySelector('[data-kp-save-payment-toggle]') : null,
      modeToggle: document.getElementById('smartIdentifierModeToggle'),
      modeLabel: document.getElementById('smartIdentifierLabel')
    };

    // When set ('email' | 'phone'), the shopper has explicitly chosen the field
    // type via the toggle, so input auto-detection is locked to that mode (the
    // field behaves like two separate email / phone fields).
    var manualMode = '';

    function getState() {
      return store && typeof store.getState === 'function' ? (store.getState() || {}) : {};
    }

    function setState(nextState) {
      if (store && typeof store.setState === 'function') {
        store.setState(nextState);
      }
    }

    function toggleHidden(node, hidden) {
      if (!node) {
        return;
      }

      node.hidden = !!hidden;
    }

    function setText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
    }

    function showIdentifierError(message) {
      if (elements.input) {
        elements.input.classList.add('is-error');
        elements.input.classList.remove('is-success');
      }

      // In phone mode the border sits on the intl-tel wrapper, not the input, so
      // mark the group too (the drawer styles .smart-group.is-error .iti).
      if (elements.root) {
        var isPhoneMode = elements.input && elements.input.getAttribute('data-krepling-smart-mode') === 'phone';
        elements.root.classList.toggle('is-error', !!isPhoneMode);
      }

      setText(elements.error, message || '');
      toggleHidden(elements.error, !message);
    }

    function clearIdentifierError() {
      if (elements.input) {
        elements.input.classList.remove('is-error');
      }

      if (elements.root) {
        elements.root.classList.remove('is-error');
      }

      setText(elements.error, '');
      toggleHidden(elements.error, true);
    }

    function setIdentifierStatus(message, isSuccess) {
      if (elements.input) {
        elements.input.classList.toggle('is-success', !!(message && isSuccess));
      }

      setText(elements.status, message || '');
      toggleHidden(elements.status, !message);
    }

    function clearIdentifierStatus() {
      if (elements.input) {
        elements.input.classList.remove('is-success');
      }

      setText(elements.status, '');
      toggleHidden(elements.status, true);
    }

    function showOtpError(message) {
      if (elements.otpInput) {
        elements.otpInput.classList.add('is-error');
      }

      setText(elements.otpError, message || '');
      toggleHidden(elements.otpError, !message);
      renderOtpBoxes(valueOf(elements.otpInput), !!message);
    }

    function messageLooksSuccessful(message) {
      return /login successfully|signed in|verification succeeded|loading your saved checkout details|identifier verified/i.test(String(message || ''));
    }

    function resolveOtpFailureMessage(response) {
      var status = parseInt(response && response.status, 10) || 0;
      var message = response && response.message ? String(response.message) : '';

      if (!message || messageLooksSuccessful(message)) {
        return status === 3
          ? 'This verification code has expired. Please request a new one.'
          : 'That verification code is incorrect.';
      }

      return message;
    }

    function clearOtpError() {
      if (elements.otpInput) {
        elements.otpInput.classList.remove('is-error');
      }

      setText(elements.otpError, '');
      toggleHidden(elements.otpError, true);
      renderOtpBoxes(valueOf(elements.otpInput), false);
    }

    function showVerified(message, isAuthenticated) {
      if (elements.verifiedTitle) {
        elements.verifiedTitle.textContent = isAuthenticated
          ? 'Signed in to your Krepling account.'
          : 'Verification complete.';
      }

      if (elements.verifiedCopy) {
        elements.verifiedCopy.textContent = message || 'Continue below to confirm contact details, delivery address, and payment.';
      }

      toggleHidden(elements.verifiedPanel, false);
    }

    function hideVerified() {
      toggleHidden(elements.verifiedPanel, true);
    }

    function valueOf(node) {
      return node ? String(node.value || '').trim() : '';
    }

    function savePaymentEnabled() {
      return !elements.savePaymentToggle || !!elements.savePaymentToggle.checked;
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

    function recoveryOptionIconMarkup(channel) {
      var normalizedChannel = normalizeChannel(channel);

      if (normalizedChannel === 'sms') {
        return [
          '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false">',
          '<path d="M7.25 4.75H16.75C18.8211 4.75 20.5 6.42893 20.5 8.5V15.5C20.5 17.5711 18.8211 19.25 16.75 19.25H12.75L8.25 22V19.25H7.25C5.17893 19.25 3.5 17.5711 3.5 15.5V8.5C3.5 6.42893 5.17893 4.75 7.25 4.75Z" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/>',
          '<path d="M8 10.25H16" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
          '<path d="M8 13.75H13" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>',
          '</svg>'
        ].join('');
      }

      return [
        '<svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false">',
        '<path d="M3 6.75C3 5.7835 3.7835 5 4.75 5H19.25C20.2165 5 21 5.7835 21 6.75V17.25C21 18.2165 20.2165 19 19.25 19H4.75C3.7835 19 3 18.2165 3 17.25V6.75Z" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/>',
        '<path d="M4.5 7L12 13L19.5 7" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>',
        '</svg>'
      ].join('');
    }

    function normalizeEmail(value) {
      var normalized = String(value || '').trim().toLowerCase();

      return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(normalized) ? normalized : '';
    }

    function sanitizeEmailInput(value) {
      return String(value || '').replace(/[()\s-]/g, '');
    }

    function stripPhoneFormattingForEmail(value) {
      return String(value || '').replace(/[()\s_+-]/g, '');
    }

    function findCountryFromDialCode(rawValue, preferredIso2) {
      var digits = String(rawValue || '').replace(/\D/g, '');
      var countries;
      var matches = [];
      var longestDialCodeLength = 0;
      var index;
      var country;

      if (!digits || !window.intlTelInputGlobals || typeof window.intlTelInputGlobals.getCountryData !== 'function') {
        return null;
      }

      countries = window.intlTelInputGlobals.getCountryData();
      for (index = 0; index < countries.length; index += 1) {
        country = countries[index];

        if (!country || !country.dialCode || digits.indexOf(country.dialCode) !== 0) {
          continue;
        }

        if (country.dialCode.length > longestDialCodeLength) {
          longestDialCodeLength = country.dialCode.length;
          matches = [country];
        } else if (country.dialCode.length === longestDialCodeLength) {
          matches.push(country);
        }
      }

      if (!matches.length) {
        return null;
      }

      if (preferredIso2) {
        for (index = 0; index < matches.length; index += 1) {
          if (matches[index].iso2 === preferredIso2) {
            return matches[index];
          }
        }
      }

      return matches[0];
    }

    function detectIdentifierMode(value) {
      var trimmedValue = String(value || '').trim();
      var comparableValue = trimmedValue.replace(/_/g, '');
      var digitCount;
      var looksPhoneLike;
      var hasResolvedInternationalDialCode;

      if (!comparableValue) {
        return 'unknown';
      }

      if (/[A-Za-z@]/.test(trimmedValue)) {
        return 'email';
      }

      if (!/^[+\d().\s_-]+$/.test(trimmedValue)) {
        return 'unknown';
      }

      digitCount = comparableValue.replace(/\D/g, '').length;
      looksPhoneLike = comparableValue.charAt(0) === '+' || comparableValue.charAt(0) === '(' || /^\d/.test(comparableValue);
      hasResolvedInternationalDialCode = comparableValue.charAt(0) === '+' &&
        (
          !window.intlTelInputGlobals ||
          typeof window.intlTelInputGlobals.getCountryData !== 'function' ||
          !!findCountryFromDialCode(comparableValue)
        );

      if (!looksPhoneLike || digitCount < 1) {
        return 'unknown';
      }

      if (comparableValue.charAt(0) === '+') {
        return hasResolvedInternationalDialCode ? 'phone' : 'unknown';
      }

      if (comparableValue.charAt(0) === '(' || /[\s\-)]/.test(comparableValue)) {
        return 'phone';
      }

      return digitCount >= 2 ? 'phone' : 'unknown';
    }

    function normalizeChannel(channel) {
      var normalized = String(channel || '').toLowerCase();

      if (normalized === 'email' || normalized === 'mail') {
        return 'email';
      }

      if (normalized === 'sms' || normalized === 'text' || normalized === 'phone') {
        return 'sms';
      }

      return '';
    }

    function normalizeChannelList(channels) {
      var values = channels;
      var normalizedValues = [];

      if (typeof values === 'string') {
        values = values.split(/[,\s]+/);
      }

      if (!Array.isArray(values)) {
        return normalizedValues;
      }

      values.forEach(function (channel) {
        var normalized = normalizeChannel(channel);

        if (normalized && normalizedValues.indexOf(normalized) === -1) {
          normalizedValues.push(normalized);
        }
      });

      return normalizedValues;
    }

    function ensurePhonePlugin() {
      var $input = $(elements.input);
      var hadFocus;

      if (
        !$input.length ||
        typeof $input.intlTelInput !== 'function'
      ) {
        return;
      }

      if ($input.data('plugin_intlTelInput')) {
        return;
      }

      hadFocus = document.activeElement === $input.get(0);
      beginDomTransition();

      $input.intlTelInput({
        autoHideDialCode: true,
        autoPlaceholder: 'off',
        dropdownContainer: document.body,
        formatOnDisplay: true,
        initialCountry: 'auto',
        nationalMode: true,
        placeholderNumberType: 'MOBILE',
        preferredCountries: [],
        separateDialCode: true,
        geoIpLookup: function (callback) {
          fetch('https://ipapi.co/json')
            .then(function (response) {
              return response.json();
            })
            .then(function (data) {
              callback((data && data.country_code ? String(data.country_code) : 'us').toLowerCase());
            })
            .catch(function () {
              callback('us');
            });
        }
      });

      if (hadFocus) {
        refocusInput();
      }

      endDomTransition();
    }

    function getPhoneWrapper() {
      var $input = $(elements.input);

      return $input.length ? $input.closest('.intl-tel-input, .iti').first() : $();
    }

    function getPhonePickerWidth() {
      var $wrapper = getPhoneWrapper();
      var pickerNode = $wrapper.length ? $wrapper.find('.selected-flag, .iti__selected-flag').get(0) : null;

      return pickerNode && pickerNode.offsetWidth ? Math.ceil(pickerNode.offsetWidth) : 72;
    }

    function syncInputLayout(mode) {
      var $input = $(elements.input);
      var inputNode = $input.length ? $input.get(0) : null;
      var groupNode = elements.root;
      var pickerWidth = 0;

      if (!inputNode) {
        return;
      }

      inputNode.style.setProperty('margin-left', '0', 'important');
      inputNode.style.setProperty('text-align', 'left', 'important');

      if (mode === 'phone') {
        pickerWidth = getPhonePickerWidth();

        if (groupNode) {
          groupNode.style.setProperty('--kp-smart-picker-width', pickerWidth + 'px');
        }

        if (inputNode.closest && inputNode.closest('.kp-drawer')) {
          // Drawer: the country prefix is a flex segment (CSS), so the input
          // only needs normal padding — no measured offset that could overlap.
          inputNode.style.setProperty('padding-left', '14px', 'important');
          inputNode.style.setProperty('padding-right', '44px', 'important');
        } else {
          inputNode.style.setProperty('padding-left', '12px', 'important');
          inputNode.style.setProperty('padding-right', pickerWidth + 44 + 'px', 'important');
        }
        return;
      }

      if (groupNode) {
        groupNode.style.setProperty('--kp-smart-picker-width', '0px');
      }

      inputNode.style.setProperty('padding-left', '12px', 'important');
      inputNode.style.setProperty('padding-right', '44px', 'important');
    }

    function getSelectedCountryData() {
      var $input = $(elements.input);

      if (!$input.length || typeof $input.intlTelInput !== 'function' || !$input.data('plugin_intlTelInput')) {
        return {};
      }

      try {
        return $input.intlTelInput('getSelectedCountryData') || {};
      } catch (error) {
        return {};
      }
    }

    function destroyPhoneMask() {
      var $input = $(elements.input);

      if (!$input.length || typeof $input.inputmask !== 'function') {
        return;
      }

      try {
        $input.inputmask('remove');
      } catch (error) {
        // Ignore mask cleanup failures.
      }
    }

    function beginDomTransition() {
      suppressBlur = true;
    }

    function endDomTransition() {
      window.setTimeout(function () {
        suppressBlur = false;
      }, 0);
    }

    function focusInputIfNeeded(inputNode) {
      if (!inputNode || document.activeElement === inputNode) {
        return;
      }

      try {
        inputNode.focus();
      } catch (error) {
        // Ignore focus failures and leave the current keyboard state alone.
      }
    }

    function refocusInput() {
      window.setTimeout(function () {
        var inputNode = elements.input;
        var valueLength;

        if (!inputNode) {
          return;
        }

        focusInputIfNeeded(inputNode);

        try {
          valueLength = String(inputNode.value || '').length;
          inputNode.setSelectionRange(valueLength, valueLength);
        } catch (error) {
          // Some browsers block selection APIs here.
        }
      }, 0);
    }

    function positionInputCaret(position) {
      window.setTimeout(function () {
        var inputNode = elements.input;

        if (!inputNode) {
          return;
        }

        focusInputIfNeeded(inputNode);

        try {
          inputNode.setSelectionRange(position, position);
        } catch (error) {
          // Some browsers block selection APIs here.
        }
      }, 0);
    }

    function positionCaretAtNextMaskSlot() {
      var $input = $(elements.input);

      [0, 16, 48].forEach(function (delay) {
        window.setTimeout(function () {
          var inputNode = elements.input;
          var value;
          var underscoreIndex;
          var nextPosition;

          if (!inputNode) {
            return;
          }

          value = String(inputNode.value || '');
          underscoreIndex = value.indexOf('_');
          nextPosition = underscoreIndex !== -1 ? underscoreIndex : value.length;
          focusInputIfNeeded(inputNode);

          try {
            inputNode.setSelectionRange(nextPosition, nextPosition);
          } catch (error) {
            // Some browsers block selection APIs here.
          }
        }, delay);
      });
    }

    function setMaskedPhoneValue(rawValue) {
      var $input = $(elements.input);
      var sanitizedValue = String(rawValue || '').replace(/\D/g, '');

      if (!$input.length) {
        return;
      }

      try {
        $input.inputmask('setvalue', sanitizedValue);
        return;
      } catch (error) {
        // Fall back when the mask API is unavailable.
      }

      $input.val(sanitizedValue);

      try {
        $input.trigger('setvalue');
      } catch (triggerError) {
        // Ignore fallback trigger failures.
      }
    }

    function applyPhoneMask() {
      var $input = $(elements.input);
      var selectedCountry;
      var dialCode;
      var maskNumber;
      var mask;

      if (
        !$input.length ||
        typeof $input.intlTelInput !== 'function' ||
        !$input.data('plugin_intlTelInput') ||
        typeof window.intlTelInputUtils === 'undefined'
      ) {
        return;
      }

      try {
        selectedCountry = $input.intlTelInput('getSelectedCountryData') || {};
      } catch (error) {
        selectedCountry = {};
      }

      if (!selectedCountry.iso2) {
        return;
      }

      try {
        dialCode = selectedCountry.dialCode || '';
        maskNumber = window.intlTelInputUtils.getExampleNumber(selectedCountry.iso2, 0, 0);
        maskNumber = window.intlTelInputUtils.formatNumber(maskNumber, selectedCountry.iso2, 2);
        maskNumber = maskNumber.replace('+' + dialCode + ' ', '');
        mask = maskNumber.replace(/[0-9+]/ig, '9');
        destroyPhoneMask();
        $input.inputmask(mask);
        syncInputLayout('phone');
      } catch (error) {
        // Ignore mask failures.
      }
    }

    function setGroupMode(mode) {
      var $root = $(elements.root);
      var $flow = $(elements.flow);
      var $wrapper;

      if (!$root.length || !elements.input) {
        return;
      }

      // Only the dedicated guest email input needs an email keyboard.
      elements.input.setAttribute('inputmode', elements.input.type === 'email' ? 'email' : 'text');

      if (mode === 'phone') {
        ensurePhonePlugin();
        elements.input.setAttribute('autocomplete', 'tel');
        elements.input.setAttribute('placeholder', '(555) 123-4567');
      } else {
        destroyPhoneMask();
        elements.input.setAttribute('autocomplete', 'email');
        elements.input.setAttribute('placeholder', elements.input.getAttribute('data-guest-email') || 'e.g. john.doe@example.com');
      }

      $root.removeClass('is-unknown is-email is-phone is-recognized is-unrecognized').addClass('is-' + mode);
      $flow.removeClass('is-recognized is-unrecognized');
      elements.input.setAttribute('data-krepling-smart-mode', mode);
      $wrapper = getPhoneWrapper();

      if ($wrapper.length) {
        $wrapper.toggleClass('krepling-smart-phone-active', mode === 'phone');
      }

      syncInputLayout(mode);
    }

    function applyInternationalPhoneValue(rawValue) {
      var $input = $(elements.input);
      var currentCountry = getSelectedCountryData();
      var matchedCountry = findCountryFromDialCode(rawValue, currentCountry.iso2);
      var digits = String(rawValue || '').replace(/\D/g, '');
      var localDigits = digits;

      if (!$input.length || typeof $input.intlTelInput !== 'function' || !$input.data('plugin_intlTelInput')) {
        return;
      }

      if (matchedCountry && matchedCountry.iso2) {
        $input.intlTelInput('setCountry', matchedCountry.iso2);
      }

      applyPhoneMask();

      if (matchedCountry && matchedCountry.dialCode && digits.indexOf(matchedCountry.dialCode) === 0) {
        localDigits = digits.slice(matchedCountry.dialCode.length);
      }

      setMaskedPhoneValue(localDigits);
    }

    function activatePhoneMode(rawValue) {
      var value = String(rawValue || '').trim();
      var hadFocus = document.activeElement === elements.input;

      ensurePhonePlugin();
      setGroupMode('phone');

      if (!value) {
        applyPhoneMask();

        if (hadFocus) {
          positionCaretAtNextMaskSlot();
        }

        return;
      }

      if (value.charAt(0) === '+') {
        applyInternationalPhoneValue(value);

        if (hadFocus) {
          positionCaretAtNextMaskSlot();
        }

        return;
      }

      applyPhoneMask();
      setMaskedPhoneValue(value);

      if (hadFocus) {
        positionCaretAtNextMaskSlot();
      }
    }

    function deactivatePhoneMode(nextMode) {
      var currentValue = elements.input ? elements.input.value : '';

      destroyPhoneMask();

      if (elements.input && nextMode === 'email') {
        currentValue = sanitizeEmailInput(currentValue);
      }

      if (elements.input) {
        elements.input.value = currentValue;
      }

      setGroupMode(nextMode);

      if (document.activeElement !== elements.input) {
        refocusInput();
      }
    }

    // Update the field label + toggle copy to reflect the active mode.
    function updateModeUi() {
      var isPhone = manualMode === 'phone';

      if (elements.modeLabel) {
        elements.modeLabel.textContent = isPhone ? 'Mobile number' : 'Email address';
      }

      if (elements.modeToggle) {
        elements.modeToggle.textContent = isPhone ? 'Use email instead' : 'Use phone instead';
        elements.modeToggle.setAttribute('data-mode-target', isPhone ? 'email' : 'phone');
      }
    }

    // Explicitly switch the field between email and phone (clears the value, as
    // an email and a phone number aren't interchangeable) and lock the mode.
    function setManualMode(mode) {
      if (mode !== 'email' && mode !== 'phone') {
        return;
      }

      manualMode = mode;

      if (elements.input) {
        elements.input.value = '';
      }

      clearIdentifierFields();

      if (mode === 'phone') {
        activatePhoneMode('');
      } else {
        deactivatePhoneMode('email');
      }

      updateModeUi();
      setRecognizedState(false);
      setUnrecognizedState(false);
      hideVerified();
      clearIdentifierError();
      clearIdentifierStatus();
      resetOtpState();
      updateClearButton();
      updateRequestButton();

      if (elements.input) {
        try {
          elements.input.focus();
        } catch (error) {
          /* no-op */
        }
      }
    }

    function setRecognizedState(isRecognized) {
      var $root = $(elements.root);
      var $flow = $(elements.flow);

      if (!$root.length) {
        return;
      }

      $root.toggleClass('is-recognized', !!isRecognized);
      $flow.toggleClass('is-recognized', !!isRecognized);
    }

    function setUnrecognizedState(isUnrecognized) {
      var $root = $(elements.root);
      var $flow = $(elements.flow);

      if (!$root.length) {
        return;
      }

      $root.toggleClass('is-unrecognized', !!isUnrecognized);
      $flow.toggleClass('is-unrecognized', !!isUnrecognized);
    }

    function syncIdentifierFields(payload) {
      var resolvedPayload = payload || {};

      if (elements.typeField) {
        elements.typeField.value = String(resolvedPayload.identifier_type || '').trim();
      }

      if (elements.normalizedField) {
        elements.normalizedField.value = String(resolvedPayload.normalized_identifier || '').trim();
      }

      if (elements.countryField) {
        elements.countryField.value = String(resolvedPayload.country_iso2 || '').trim().toUpperCase();
      }

      if (elements.dialCodeField) {
        elements.dialCodeField.value = String(resolvedPayload.identifier_dial_code || '').trim();
      }
    }

    function clearIdentifierFields() {
      syncIdentifierFields(null);
    }

    function stopCooldownTimer() {
      if (cooldownTimerId) {
        window.clearInterval(cooldownTimerId);
        cooldownTimerId = 0;
      }

      cooldownExpiresAt = 0;
    }

    function stopRetryTimer() {
      if (retryTimerId) {
        window.clearTimeout(retryTimerId);
        retryTimerId = 0;
      }
    }

    function stopOnlineRetryWait() {
      if (!onlineRetryHandler) {
        return;
      }

      if (typeof window.removeEventListener === 'function') {
        window.removeEventListener('online', onlineRetryHandler);
      }

      onlineRetryHandler = null;
    }

    function releaseIdentifierInputLock() {
      if (elements.input && !resendTimerId) {
        elements.input.disabled = false;
      }

      updateClearButton();
      updateRequestButton();
    }

    function resolveCooldownSeconds(rawSeconds) {
      var parsed = parseInt(rawSeconds, 10) || 0;

      return parsed > 0 ? parsed : DEFAULT_OTP_RESEND_COOLDOWN_SECONDS;
    }

    function setChannelCooldown(channel, seconds) {
      var normalizedChannel = normalizeChannel(channel);
      var totalSeconds = parseInt(seconds, 10) || 0;

      if (!normalizedChannel || totalSeconds < 1) {
        return;
      }

      channelCooldownExpiries[normalizedChannel] = Date.now() + (totalSeconds * 1000);
    }

    function getChannelCooldownRemaining(channel) {
      var normalizedChannel = normalizeChannel(channel);
      var expiresAt = normalizedChannel ? (channelCooldownExpiries[normalizedChannel] || 0) : 0;

      if (!normalizedChannel || !expiresAt) {
        return 0;
      }

      return Math.max(0, Math.ceil((expiresAt - Date.now()) / 1000));
    }

    function startIdentifierCooldown(seconds, message) {
      var totalSeconds = parseInt(seconds, 10) || 0;

      if (totalSeconds < 1) {
        return false;
      }

      stopRetryTimer();
      stopCooldownTimer();

      cooldownExpiresAt = Date.now() + (totalSeconds * 1000);

      if (elements.input) {
        elements.input.disabled = true;
      }

      updateClearButton();
      updateRequestButton();

      function renderCooldown() {
        var secondsLeft = Math.max(0, Math.ceil((cooldownExpiresAt - Date.now()) / 1000));
        var prefix = String(message || 'Please wait before requesting another code.').trim();

        if (secondsLeft <= 0) {
          stopCooldownTimer();
          clearIdentifierStatus();
          releaseIdentifierInputLock();
          return;
        }

        setIdentifierStatus(prefix + ' (' + secondsLeft + 's)', false);
      }

      renderCooldown();
      cooldownTimerId = window.setInterval(renderCooldown, 1000);
      return true;
    }

    function resolveIdentifierPayload() {
      var rawValue = valueOf(elements.input);
      var mode = detectIdentifierMode(rawValue);
      var selectedCountry;
      var normalizedPhone = '';
      var isComplete = false;
      var phoneDigits = '';
      var dialCode = '';

      if (mode === 'email') {
        normalizedPhone = normalizeEmail(rawValue);
        return {
          valid: !!normalizedPhone,
          message: 'Enter a valid email address.',
          payload: {
            identifier: rawValue,
            identifier_type: 'email',
            normalized_identifier: normalizedPhone,
            country_iso2: ''
          }
        };
      }

      if (mode === 'phone') {
        ensurePhonePlugin();
        selectedCountry = getSelectedCountryData();
        isComplete = isPhoneInputComplete();
        phoneDigits = String(rawValue || '').replace(/\D/g, '');
        dialCode = selectedCountry.dialCode ? '+' + String(selectedCountry.dialCode) : '';

        if (
          isComplete &&
          typeof $(elements.input).intlTelInput === 'function' &&
          $(elements.input).data('plugin_intlTelInput')
        ) {
          try {
            normalizedPhone = $(elements.input).intlTelInput('getNumber') || '';
          } catch (error) {
            normalizedPhone = '';
          }
        }

        if (!normalizedPhone && isComplete && selectedCountry.dialCode && /^\d{4,15}$/.test(phoneDigits)) {
          normalizedPhone = '+' + String(selectedCountry.dialCode) + phoneDigits;
        }

        return {
          valid: !!(isComplete && normalizedPhone),
          message: 'Enter a valid phone number.',
          payload: {
            identifier: rawValue,
            identifier_type: 'phone',
            normalized_identifier: normalizedPhone,
            country_iso2: selectedCountry.iso2 ? String(selectedCountry.iso2).toUpperCase() : '',
            identifier_dial_code: dialCode
          }
        };
      }

      return {
        valid: false,
        message: 'Enter a valid email address or phone number.',
        payload: null
      };
    }

    function setLoading(isLoading) {
      if (elements.loader) {
        elements.loader.hidden = !isLoading;
      }

      if (elements.root) {
        elements.root.classList.toggle('is-loading', !!isLoading);
      }

      if (elements.requestButton) {
        elements.requestButton.disabled = !!isLoading;
        elements.requestButton.classList.toggle('is-busy', !!isLoading);
      }

      updateClearButton();
    }

    function getPhoneDigitCount(value) {
      return String(typeof value === 'undefined' ? valueOf(elements.input) : value).replace(/\D/g, '').length;
    }

    function getPhoneUnmaskedValue() {
      var $input = $(elements.input);
      var inputNode = elements.input;

      if (!inputNode) {
        return '';
      }

      if (inputNode.inputmask && typeof inputNode.inputmask.unmaskedvalue === 'function') {
        try {
          return String(inputNode.inputmask.unmaskedvalue() || '');
        } catch (error) {
          // Fall through to jQuery/plugin checks.
        }
      }

      if ($input.length && typeof $input.inputmask === 'function') {
        try {
          return String($input.inputmask('unmaskedvalue') || '');
        } catch (error) {
          // Fall through to raw digit extraction.
        }
      }

      return String(inputNode.value || '').replace(/\D/g, '');
    }

    function isPhoneMaskShell(value) {
      var rawValue = String(typeof value === 'undefined' ? valueOf(elements.input) : value);

      return getPhoneDigitCount(rawValue) === 0 && (/[ _()\-]/.test(rawValue) || getPhoneUnmaskedValue() === '');
    }

    function shouldResetEmptyPhoneMask() {
      var currentMode;

      if (!elements.input) {
        return false;
      }

      currentMode = String(elements.input.getAttribute('data-krepling-smart-mode') || 'unknown');
      return currentMode === 'phone' && isPhoneMaskShell();
    }

    function syncEmptyPhoneMaskState(value, mode) {
      var resolvedMode = typeof mode === 'string'
        ? mode
        : String(elements.input && elements.input.getAttribute('data-krepling-smart-mode') || 'unknown');
      var nextArmedState = resolvedMode === 'phone' && getPhoneDigitCount(value) === 0;

      if (nextArmedState && !emptyPhoneMaskArmed) {
        skipNextEmptyPhoneMaskReset = true;
      }

      if (!nextArmedState) {
        skipNextEmptyPhoneMaskReset = false;
      }

      emptyPhoneMaskArmed = nextArmedState;
    }

    function scheduleEmptyPhoneMaskReset() {
      // Locked to phone via the toggle — keep the empty mask, don't revert mode.
      if (manualMode === 'phone') {
        return;
      }

      if (emptyPhoneMaskResetTimerId) {
        return;
      }

      emptyPhoneMaskResetTimerId = window.setTimeout(function () {
        emptyPhoneMaskResetTimerId = 0;

        if (!emptyPhoneMaskArmed || !isPhoneMaskShell()) {
          return;
        }

        clearAll();
      }, 0);
    }

    function updateClearButton() {
      var currentMode;
      var rawValue;
      var hasContent;

      if (!elements.clearButton || !elements.input) {
        return;
      }

      currentMode = String(elements.input.getAttribute('data-krepling-smart-mode') || 'unknown');
      rawValue = String(elements.input.value || '');
      hasContent = currentMode === 'phone'
        ? getPhoneDigitCount(rawValue) > 0
        : rawValue.trim().length > 0;
      elements.clearButton.hidden = !hasContent || !!elements.input.disabled || !!(elements.root && elements.root.classList.contains('is-loading'));
    }

    function updateRequestButton() {
      var state = resolveIdentifierPayload();
      var otpVisible = !!(elements.otpPanel && !elements.otpPanel.hidden);
      var verifiedVisible = !!(elements.verifiedPanel && !elements.verifiedPanel.hidden);

      if (!elements.requestButton) {
        return;
      }

      elements.requestButton.hidden = otpVisible || verifiedVisible;
      // Layout feedback item 5: the "Continue" / "Create account & continue" button
      // stays clickable even when the field is empty/invalid — clicking then runs
      // handleLookupAndSendOtp(), which shows the field warning state (`is-error`)
      // and the inline validation message. Only disable it while the field is
      // programmatically locked or a request is in flight.
      elements.requestButton.disabled = !!elements.input.disabled || !!(elements.root && elements.root.classList.contains('is-loading'));
    }

    function startResendTimer(seconds) {
      var secondsLeft = resolveCooldownSeconds(seconds);

      stopResendTimer();

      if (elements.otpResendContent) {
        elements.otpResendContent.hidden = true;
      }

      if (elements.otpCountdown) {
        elements.otpCountdown.textContent = 'Resend in ' + secondsLeft + ' seconds';
      }

      if (elements.input) {
        elements.input.disabled = true;
      }

      updateClearButton();
      updateRequestButton();

      resendTimerId = window.setInterval(function () {
        secondsLeft -= 1;

        if (secondsLeft <= 0) {
          stopResendTimer();
          return;
        }

        if (elements.otpCountdown) {
          elements.otpCountdown.textContent = 'Resend in ' + secondsLeft + ' seconds';
        }

        updateSwitchChannelCta();
      }, 1000);
    }

    function stopResendTimer() {
      if (resendTimerId) {
        window.clearInterval(resendTimerId);
        resendTimerId = 0;
      }

      if (elements.otpCountdown) {
        elements.otpCountdown.textContent = '';
      }

      if (elements.otpResendContent) {
        elements.otpResendContent.hidden = false;
      }

      if (elements.input) {
        elements.input.disabled = false;
      }

      updateClearButton();
      updateRequestButton();
      updateSwitchChannelCta();
    }

    function getOtpDigits(value) {
      return String(value || '').replace(/\D/g, '').slice(0, 6);
    }

    function getOtpActiveIndex(value) {
      var digits = getOtpDigits(typeof value === 'undefined' ? valueOf(elements.otpInput) : value);
      var inputNode = elements.otpInput;
      var fallbackIndex = digits.length < 6 ? digits.length : 5;

      if (
        inputNode &&
        document.activeElement === inputNode &&
        typeof inputNode.selectionStart === 'number'
      ) {
        return Math.max(0, Math.min(5, inputNode.selectionStart));
      }

      return fallbackIndex;
    }

    function setOtpSelection(index, shouldSelectDigit) {
      var inputNode = elements.otpInput;
      var digits = getOtpDigits(valueOf(elements.otpInput));
      var safeIndex = Math.max(0, Math.min(digits.length, parseInt(index, 10) || 0));
      var endIndex = shouldSelectDigit && safeIndex < digits.length ? safeIndex + 1 : safeIndex;

      if (!inputNode) {
        return;
      }

      inputNode.focus();

      try {
        inputNode.setSelectionRange(safeIndex, endIndex);
      } catch (error) {
        // Ignore selection failures in older browsers.
      }

      renderOtpBoxes(digits, inputNode.classList.contains('is-error'), safeIndex);
    }

    function renderOtpBoxes(value, hasError, activeIndex) {
      var digits = String(value || '').replace(/\D/g, '').slice(0, 6);
      var resolvedActiveIndex = typeof activeIndex === 'number'
        ? Math.max(0, Math.min(5, activeIndex))
        : getOtpActiveIndex(digits);

      Array.prototype.forEach.call(elements.otpBoxes || [], function (box, index) {
        var digit = digits.charAt(index);

        box.textContent = digit || '';
        box.classList.toggle('is-filled', !!digit);
        box.classList.toggle('is-active', index === resolvedActiveIndex);
        box.classList.toggle('is-error', !!hasError);
      });
    }

    function resetOtpEntry() {
      clearOtpError();

      if (elements.otpInput) {
        elements.otpInput.value = '';
        elements.otpInput.disabled = false;
      }

      renderOtpBoxes('', false);
    }

    function isPhoneInputComplete() {
      var $input = $(elements.input);
      var inputNode = elements.input;
      var currentValue = String(($input.length ? $input.val() : '') || '');

      if (!currentValue || currentValue.indexOf('_') !== -1) {
        return false;
      }

      if (inputNode && inputNode.inputmask && typeof inputNode.inputmask.isComplete === 'function') {
        try {
          return !!inputNode.inputmask.isComplete();
        } catch (error) {
          // Fall through to plugin checks.
        }
      }

      if (typeof $input.inputmask === 'function') {
        try {
          return !!$input.inputmask('isComplete');
        } catch (error) {
          // Fall through to a conservative string check.
        }
      }

      return /\d/.test(currentValue);
    }

    function showOtpPanel() {
      toggleHidden(elements.otpPanel, false);
      hideRecoveryPanel(true);
      updateSwitchChannelCta();
      updateRecoveryCta();

      if (elements.otpInput) {
        window.setTimeout(function () {
          elements.otpInput.focus();
          renderOtpBoxes(valueOf(elements.otpInput), false);
        }, 0);
      }
    }

    function hideOtpPanel() {
      toggleHidden(elements.otpPanel, true);
      hideRecoveryPanel(true);
      updateSwitchChannelCta();
      updateRecoveryCta();
    }

    function resetOtpState() {
      otpFailureCount = 0;
      stopResendTimer();
      resetOtpEntry();
      hideOtpPanel();
      hideVerified();
      hideRecoveryPanel(true);
    }

    function resetIdentifierState() {
      suppressAutoSubmitFingerprint = '';
      stopRetryTimer();
      stopOnlineRetryWait();
      stopCooldownTimer();
      hideVerified();
      clearIdentifierError();
      clearIdentifierStatus();
      setRecognizedState(false);
      setUnrecognizedState(false);
      clearIdentifierFields();
      resetOtpState();
      otpContext = {
        selectedChannel: '',
        otpChannel: '',
        availableChannels: [],
        fallbackChannels: [],
        channelDestinations: {},
        channelExplanation: '',
        identifierType: '',
        normalizedIdentifier: ''
      };
      channelCooldownExpiries.email = 0;
      channelCooldownExpiries.sms = 0;

      setState({
        step: 'entry',
        verificationResponse: null,
        signupMode: '',
        signupIdentifierPayload: null,
        signupEmailVerified: false,
        signupVerifiedEmail: '',
        signupOtpSent: false,
        signupLastOtpEmail: ''
      });
    }

    function continueAsGuest() {
      var resolved = resolveIdentifierPayload();
      var fingerprint = requestFingerprint(resolved && resolved.payload ? resolved.payload : null);

      trackAnalytics('passwordless_continued_as_guest', {});

      if (autoSubmitTimerId) {
        window.clearTimeout(autoSubmitTimerId);
        autoSubmitTimerId = 0;
      }

      if (fingerprint) {
        suppressAutoSubmitFingerprint = fingerprint;
        lastAutoSubmittedIdentifier = fingerprint;
      }

      stopRetryTimer();
      stopOnlineRetryWait();
      stopCooldownTimer();
      setLoading(false);
      resetOtpState();
      clearIdentifierError();
      clearIdentifierStatus();
      clearIdentifierFields();
      setRecognizedState(false);
      setUnrecognizedState(false);
      setState({
        step: 'entry',
        verificationResponse: null,
        identifierPayload: null,
        signupMode: '',
        signupIdentifierPayload: null,
        signupEmailVerified: false,
        signupVerifiedEmail: '',
        signupOtpSent: false,
        signupLastOtpEmail: ''
      });
      updateClearButton();
      updateRequestButton();

      if (elements.input) {
        elements.input.disabled = false;
        elements.input.focus();
      }
    }

    function getMaskedDestinationForChannel(response, channel) {
      var normalizedChannel = normalizeChannel(channel);
      var destinations = response && response.channel_destinations && typeof response.channel_destinations === 'object'
        ? response.channel_destinations
        : {};
      var channelPayloads = response && response.channel_payloads && typeof response.channel_payloads === 'object'
        ? response.channel_payloads
        : {};
      var responseSelectedChannel = normalizeChannel(
        response && (response.selected_channel || response.otp_channel || response.channel)
      );
      var selectedPayload;
      var selectedPayloadIdentifier = '';

      if (!normalizedChannel) {
        return '';
      }

      if (destinations[normalizedChannel]) {
        return String(destinations[normalizedChannel]);
      }

      if (
        response &&
        response.masked_destination &&
        responseSelectedChannel === normalizedChannel
      ) {
        return String(response.masked_destination);
      }

      if (
        response &&
        responseSelectedChannel === normalizedChannel &&
        response.selected_identifier
      ) {
        selectedPayloadIdentifier = String(response.selected_identifier || '').trim();

        if (normalizedChannel === 'email' && selectedPayloadIdentifier.indexOf('@') !== -1) {
          return selectedPayloadIdentifier.charAt(0) + '....@' + selectedPayloadIdentifier.split('@').slice(1).join('@');
        }

        if (normalizedChannel === 'sms') {
          selectedPayloadIdentifier = selectedPayloadIdentifier.replace(/\D/g, '');
          if (selectedPayloadIdentifier) {
            return 'your phone ending in ..' + selectedPayloadIdentifier.slice(-4);
          }
        }
      }

      selectedPayload = channelPayloads[normalizedChannel];

      if (selectedPayload && typeof selectedPayload === 'object') {
        if (selectedPayload.masked_destination) {
          return String(selectedPayload.masked_destination);
        }

        selectedPayloadIdentifier = String(
          selectedPayload.normalized || selectedPayload.identifier || selectedPayload.lookup_phone || ''
        ).trim();

        if (normalizedChannel === 'email' && selectedPayloadIdentifier.indexOf('@') !== -1) {
          return selectedPayloadIdentifier.charAt(0) + '....@' + selectedPayloadIdentifier.split('@').slice(1).join('@');
        }

        if (normalizedChannel === 'sms') {
          selectedPayloadIdentifier = selectedPayloadIdentifier.replace(/\D/g, '');
          if (selectedPayloadIdentifier) {
            return 'your phone ending in ..' + selectedPayloadIdentifier.slice(-4);
          }
        }
      }

      if (
        response &&
        responseSelectedChannel === normalizedChannel &&
        response.normalized_identifier
      ) {
        selectedPayloadIdentifier = String(response.normalized_identifier || '').trim();

        if (
          normalizedChannel === 'email' &&
          selectedPayloadIdentifier.indexOf('@') !== -1
        ) {
          return selectedPayloadIdentifier.charAt(0) + '....@' + selectedPayloadIdentifier.split('@').slice(1).join('@');
        }

        if (normalizedChannel === 'sms') {
          selectedPayloadIdentifier = selectedPayloadIdentifier.replace(/\D/g, '');
          if (selectedPayloadIdentifier) {
            return 'your phone ending in ..' + selectedPayloadIdentifier.slice(-4);
          }
        }
      }

      return '';
    }

    function mergeChannelDestinations(response, requestedChannel) {
      var destinations = $.extend({}, otpContext.channelDestinations || {});
      var normalizedRequestedChannel = normalizeChannel(requestedChannel || '');
      var alternateChannel = normalizedRequestedChannel === 'sms'
        ? 'email'
        : (normalizedRequestedChannel === 'email' ? 'sms' : '');
      var anotherIdentifier = response && response.another_identifier
        ? String(response.another_identifier)
        : '';
      var anotherCountryCode = response && response.another_country_code
        ? String(response.another_country_code)
        : '';
      var digits;

      if (response && response.channel_destinations && typeof response.channel_destinations === 'object') {
        destinations = $.extend(destinations, response.channel_destinations);
      }

      if (
        normalizedRequestedChannel &&
        response &&
        response.masked_destination &&
        !destinations[normalizedRequestedChannel]
      ) {
        destinations[normalizedRequestedChannel] = String(response.masked_destination);
      }

      if (alternateChannel && anotherIdentifier && !destinations[alternateChannel]) {
        if (alternateChannel === 'email') {
          destinations.email = anotherIdentifier;
        } else {
          digits = anotherIdentifier.replace(/\D/g, '');
          if (digits) {
            destinations.sms = anotherCountryCode
              ? ('your phone ending in ..' + digits.slice(-4))
              : ('your phone ending in ..' + digits.slice(-4));
          }
        }
      }

      return destinations;
    }

    function buildSuccessfulAlternateChannelResponse(response, requestedChannel) {
      var normalizedRequestedChannel = normalizeChannel(requestedChannel || '');
      var availableChannels = normalizeChannelList(response && response.available_channels ? response.available_channels : []);
      var fallbackChannels = normalizeChannelList(response && response.fallback_channels ? response.fallback_channels : []);

      if (normalizedRequestedChannel && availableChannels.indexOf(normalizedRequestedChannel) === -1) {
        availableChannels.unshift(normalizedRequestedChannel);
      }

      if (!fallbackChannels.length) {
        fallbackChannels = availableChannels.filter(function (channel) {
          return channel && channel !== normalizedRequestedChannel;
        });
      }

      return $.extend({}, response, {
        selected_channel: normalizedRequestedChannel || response.selected_channel || response.otp_channel || response.channel || '',
        otp_channel: normalizedRequestedChannel || response.otp_channel || response.channel || response.selected_channel || '',
        channel: normalizedRequestedChannel || response.channel || response.otp_channel || response.selected_channel || '',
        available_channels: availableChannels,
        fallback_channels: fallbackChannels,
        channel_destinations: mergeChannelDestinations(response, normalizedRequestedChannel)
      });
    }

    function buildNextOtpIdentifierPayload(response, fallbackPayload, canonicalPayload) {
      var nextPayload = {
        identifier: response.normalized_identifier || fallbackPayload.identifier || fallbackPayload.normalized_identifier || '',
        identifier_type: response.identifier_type || fallbackPayload.identifier_type || '',
        normalized_identifier: response.normalized_identifier || fallbackPayload.normalized_identifier || '',
        country_iso2: response.country_iso2 || fallbackPayload.country_iso2 || '',
        identifier_dial_code: response.identifier_dial_code || fallbackPayload.identifier_dial_code || ''
      };

      if (!canonicalPayload || !canonicalPayload.normalized_identifier) {
        return nextPayload;
      }

      return {
        identifier: canonicalPayload.identifier || nextPayload.identifier,
        identifier_type: canonicalPayload.identifier_type || nextPayload.identifier_type,
        normalized_identifier: canonicalPayload.normalized_identifier || nextPayload.normalized_identifier,
        country_iso2: canonicalPayload.country_iso2 || nextPayload.country_iso2,
        identifier_dial_code: canonicalPayload.identifier_dial_code || nextPayload.identifier_dial_code
      };
    }

    function updateOtpContextFromResponse(response) {
      var selectedChannel = normalizeChannel(response.selected_channel || response.otp_channel || response.channel);
      var availableChannels = normalizeChannelList(response.available_channels || []);
      var fallbackChannels = normalizeChannelList(response.fallback_channels || []);
      var destinations = response.channel_destinations && typeof response.channel_destinations === 'object'
        ? response.channel_destinations
        : {};
      var retryAfterSeconds = response && response.retry_after_seconds
        ? parseInt(response.retry_after_seconds, 10) || 0
        : 0;

      if (selectedChannel && availableChannels.indexOf(selectedChannel) === -1) {
        availableChannels.unshift(selectedChannel);
      }

      if (selectedChannel && retryAfterSeconds > 0) {
        setChannelCooldown(selectedChannel, retryAfterSeconds);
      }

      otpContext = {
        selectedChannel: selectedChannel,
        otpChannel: normalizeChannel(response.otp_channel || response.channel || selectedChannel),
        availableChannels: availableChannels,
        fallbackChannels: fallbackChannels,
        channelDestinations: destinations,
        channelExplanation: String(response.channel_explanation || '').trim(),
        identifierType: String(response.identifier_type || '').trim(),
        normalizedIdentifier: String(response.normalized_identifier || '').trim()
      };
    }

    function updateOtpCopy(response) {
      var selectedChannel = normalizeChannel(response.selected_channel || response.otp_channel || response.channel);
      var destination = getMaskedDestinationForChannel(response, selectedChannel);
      var channelLabel = selectedChannel === 'sms' ? 'phone' : 'email address';

      if (elements.otpHeading) {
        elements.otpHeading.textContent = 'Enter your code';
      }

      if (elements.otpCopy) {
        elements.otpCopy.textContent = 'Enter the code we sent to ' + (destination || ('your ' + channelLabel)) + ' to use your saved details.';
      }

      if (elements.otpNote) {
        elements.otpNote.textContent = otpContext.channelExplanation || '';
        elements.otpNote.hidden = !otpContext.channelExplanation;
      }
    }

    function getFallbackChannel() {
      var selected = otpContext.selectedChannel;
      var preferredFallbacks = otpContext.fallbackChannels.filter(function (channel) {
        return channel && channel !== selected;
      });
      var alternateAvailableChannels = otpContext.availableChannels.filter(function (channel) {
        return channel && channel !== selected;
      });
      var candidates = preferredFallbacks.length
        ? preferredFallbacks
        : alternateAvailableChannels;

      return candidates.length ? candidates[0] : '';
    }

    function updateSwitchChannelCta() {
      var fallbackChannel = getFallbackChannel();
      var label = fallbackChannel === 'sms' ? 'SMS' : 'email';
      var fallbackCooldownRemaining = getChannelCooldownRemaining(fallbackChannel);

      if (!elements.otpSwitchCta || !elements.otpSwitchLink) {
        return;
      }

      if (
        !fallbackChannel ||
        !elements.otpPanel ||
        elements.otpPanel.hidden ||
        fallbackCooldownRemaining > 0
      ) {
        elements.otpSwitchCta.hidden = true;
        elements.otpSwitchLink.setAttribute('data-requested-channel', '');
        return;
      }

      elements.otpSwitchCta.hidden = false;
      elements.otpSwitchLink.setAttribute('data-requested-channel', fallbackChannel);
      elements.otpSwitchLink.textContent = 'Send code via ' + label + ' instead';
    }

    function updateRecoveryCta() {
      if (!elements.otpRecoveryCta) {
        return;
      }

      elements.otpRecoveryCta.hidden = !(elements.otpPanel && !elements.otpPanel.hidden);
    }

    function setRecoveryOption(option) {
      var fallbackChannel = getFallbackChannel();
      var buttonLabel = 'Open support';

      recoveryOption = option === 'alternate_channel' && fallbackChannel ? 'alternate_channel' : 'contact_support';

      Array.prototype.forEach.call(elements.recoveryOptions || [], function (button) {
        var isSelected = button.getAttribute('data-recovery-option') === recoveryOption;

        button.classList.toggle('is-selected', isSelected);
        button.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
      });

      if (elements.recoveryContinue) {
        if (recoveryOption === 'alternate_channel' && fallbackChannel) {
          buttonLabel = fallbackChannel === 'sms'
            ? 'Send code via SMS'
            : 'Send code via email';
        }

        elements.recoveryContinue.textContent = buttonLabel;
      }
    }

    function populateRecoveryPanel() {
      var fallbackChannel = getFallbackChannel();
      var destination = getMaskedDestinationForChannel({
        selected_channel: fallbackChannel,
        otp_channel: fallbackChannel,
        channel_destinations: otpContext.channelDestinations
      }, fallbackChannel);

      if (elements.recoveryPrimaryTitle) {
        elements.recoveryPrimaryTitle.textContent = 'Contact support';
      }

      if (elements.recoveryPrimaryCopy) {
        elements.recoveryPrimaryCopy.textContent = 'Connect with our security experts';
      }

      if (elements.recoveryCopy) {
        elements.recoveryCopy.textContent = fallbackChannel
          ? 'Try your other verified channel first, or contact support to continue with your checkout.'
          : 'Need help verifying your identity? Contact support to continue with your checkout.';
      }

      if (elements.recoveryAlternateOption) {
        elements.recoveryAlternateOption.hidden = !fallbackChannel;
      }

      if (elements.recoveryAlternateIcon) {
        elements.recoveryAlternateIcon.innerHTML = recoveryOptionIconMarkup(fallbackChannel || 'email');
      }

      if (elements.recoveryAlternateTitle) {
        elements.recoveryAlternateTitle.textContent = fallbackChannel === 'sms' ? 'Send code via SMS instead' : 'Send code via email instead';
      }

      if (elements.recoveryAlternateCopy) {
        elements.recoveryAlternateCopy.textContent = destination || 'Use your other verified channel';
      }

      setRecoveryOption(recoveryOption);
    }

    function showRecoveryPanel() {
      var $entryPanel = elements.otpEntryPanel ? $(elements.otpEntryPanel) : $();
      var $recoveryPanel = elements.recoveryPanel ? $(elements.recoveryPanel) : $();
      var fallbackChannel = getFallbackChannel();

      clearOtpError();
      populateRecoveryPanel();
      setRecoveryOption(fallbackChannel ? 'alternate_channel' : 'contact_support');
      trackAnalytics('passwordless_recovery_shown', {
        option: fallbackChannel ? 'alternate_channel' : 'contact_support'
      });

      if (elements.otpPanel) {
        toggleHidden(elements.otpPanel, false);
        elements.otpPanel.classList.add('is-recovery-active');
      }

      if (!elements.recoveryPanel) {
        return;
      }

      if (!$entryPanel.length || !$recoveryPanel.length) {
        toggleHidden(elements.recoveryPanel, false);
        return;
      }

      $entryPanel.stop(true, true);
      $recoveryPanel.stop(true, true);

      if ($recoveryPanel.is(':visible') && !$entryPanel.is(':visible')) {
        return;
      }

      toggleHidden(elements.recoveryPanel, false);

      if (!$entryPanel.is(':visible')) {
        $recoveryPanel.hide().slideDown(180, function () {
          $recoveryPanel.css('display', 'grid');
        });
        return;
      }

      $entryPanel.slideUp(160, function () {
        $recoveryPanel.hide().slideDown(180, function () {
          $recoveryPanel.css('display', 'grid');
        });
      });
    }

    function hideRecoveryPanel(skipReset) {
      var $entryPanel = elements.otpEntryPanel ? $(elements.otpEntryPanel) : $();
      var $recoveryPanel = elements.recoveryPanel ? $(elements.recoveryPanel) : $();

      if (!skipReset) {
        setRecoveryOption('contact_support');
      }

      if (elements.otpPanel) {
        elements.otpPanel.classList.remove('is-recovery-active');
      }

      if (!elements.recoveryPanel) {
        if ($entryPanel.length) {
          $entryPanel.stop(true, true).show();
        }
        return;
      }

      if (!$entryPanel.length || !$recoveryPanel.length || skipReset || !$recoveryPanel.is(':visible')) {
        toggleHidden(elements.recoveryPanel, true);
        $recoveryPanel.stop(true, true).hide();
        if ($entryPanel.length) {
          $entryPanel.stop(true, true).show();
        }
        return;
      }

      $entryPanel.stop(true, true);
      $recoveryPanel.stop(true, true).slideUp(160, function () {
        toggleHidden(elements.recoveryPanel, true);
        $entryPanel.slideDown(180);
      });
    }

    function handleRecoveryContinue() {
      var fallbackChannel = getFallbackChannel();
      var popup;

      if (recoveryOption === 'alternate_channel' && fallbackChannel) {
        hideRecoveryPanel(true);
        sendOtp(fallbackChannel);
        return;
      }

      popup = window.open(SUPPORT_URL, '_blank', 'noopener,noreferrer');
      if (popup) {
        popup.opener = null;
        return;
      }

      showOtpError('Allow pop-ups to open support in a new tab.');
    }

    function requestFingerprint(payload) {
      if (!payload) {
        return '';
      }

      return String(payload.identifier_type || '') + ':' + String(payload.normalized_identifier || '');
    }

    function requestFingerprintMatches(fingerprint) {
      var latest = requestFingerprint(resolveIdentifierPayload().payload);

      return !!fingerprint && !!latest && latest === fingerprint;
    }

    function finalizeRequestFailure() {
      stopRetryTimer();
      stopOnlineRetryWait();
      setLoading(false);
      releaseIdentifierInputLock();
    }

    function scheduleRequestRetry(attemptNumber, fingerprint, callback, message) {
      if (attemptNumber >= 1 || typeof callback !== 'function') {
        return false;
      }

      stopRetryTimer();
      setIdentifierStatus(message || 'Connection issue. Retrying…', false);
      retryTimerId = window.setTimeout(function () {
        retryTimerId = 0;

        if (!requestFingerprintMatches(fingerprint)) {
          finalizeRequestFailure();
          clearIdentifierStatus();
          return;
        }

        callback(attemptNumber + 1);
      }, 1200);

      return true;
    }

    function scheduleOnlineRetry(attemptNumber, fingerprint, callback) {
      if (attemptNumber >= 1 || typeof callback !== 'function') {
        return false;
      }

      stopRetryTimer();
      stopOnlineRetryWait();
      setIdentifierStatus("Connection lost. We'll retry when you're back online.", false);

      onlineRetryHandler = function () {
        onlineRetryHandler = null;

        if (!requestFingerprintMatches(fingerprint)) {
          finalizeRequestFailure();
          clearIdentifierStatus();
          return;
        }

        setIdentifierStatus('Back online. Retrying…', false);
        callback(attemptNumber + 1);
      };

      if (typeof window.addEventListener === 'function') {
        window.addEventListener('online', onlineRetryHandler, { once: true });
        return true;
      }

      return scheduleRequestRetry(attemptNumber, fingerprint, callback, 'Connection issue. Retrying…');
    }

    function refreshAuthenticatedCheckoutInPlace(response) {
      var rootElement = shellRoot || document.querySelector('.kp-legacy-checkout');
      var pageRequestAttemptCount = 0;
      var maxPageRefreshAttempts = 3;

      appendAuthDebug('smart-auth:refresh-start', {
        authenticated: !!(response && response.authenticated),
        response_status: response && typeof response.status !== 'undefined'
          ? parseInt(response.status, 10) || 0
          : 0
      });

      if (window.sessionStorage) {
        window.sessionStorage.setItem('login_status', '1');
      }

      otpFailureCount = 0;
      stopResendTimer();
      stopRetryTimer();
      stopOnlineRetryWait();
      stopCooldownTimer();
      clearOtpError();
      clearIdentifierError();
      setLoading(false);
      setRecognizedState(true);
      setUnrecognizedState(false);
      hideRecoveryPanel(true);
      hideOtpPanel();
      syncIdentifierFields(response);
      showVerified(
        response && response.message
          ? response.message
          : 'Your saved checkout details are ready. Loading the authenticated checkout…',
        true
      );
      setIdentifierStatus('Signed in. Loading your saved checkout details…', true);

      function buildCheckoutRefreshUrl() {
        if (typeof URL === 'function') {
          try {
            var refreshedUrl = new URL(window.location.href, window.location.origin);

            refreshedUrl.searchParams.set('krepling_refresh_ts', String(Date.now()));
            return refreshedUrl.toString();
          } catch (error) {
            // Fall through to the string fallback below.
          }
        }

        return window.location.href + (window.location.href.indexOf('?') === -1 ? '?' : '&') + 'krepling_refresh_ts=' + Date.now();
      }

      // Inside the drawer, re-render the panel in place (revealing the
      // authenticated/logged-in state) instead of reloading the page, which
      // would close the drawer. Falls through to the existing reload otherwise.
      if (
        response &&
        response.authenticated &&
        window.kreplingDrawer &&
        typeof window.kreplingDrawer.rerenderIfOpen === 'function' &&
        window.kreplingDrawer.rerenderIfOpen()
      ) {
        appendAuthDebug('smart-auth:navigate-refresh', {
          strategy: 'drawer-rerender'
        });
        return;
      }

      if (
        response &&
        response.authenticated &&
        window.location &&
        typeof window.location.assign === 'function'
      ) {
        appendAuthDebug('smart-auth:navigate-refresh', {
          strategy: 'full-page-reload'
        });
        setIdentifierStatus('Signed in. Refreshing your checkout…', true);
        window.setTimeout(function () {
          window.location.assign(buildCheckoutRefreshUrl());
        }, 180);
        return;
      }

      function replaceCheckoutMarkup(htmlMarkup) {
        var currentRoot = rootElement || document.querySelector('.kp-legacy-checkout');
        var parsedMarkup;
        var nextRoot;

        if (!currentRoot || !htmlMarkup) {
          appendAuthDebug('smart-auth:replace-skip', {
            reason: !currentRoot ? 'missing-current-root' : 'missing-html'
          });
          return false;
        }

        parsedMarkup = document.createElement('div');
        parsedMarkup.innerHTML = String(htmlMarkup);
        nextRoot = parsedMarkup.querySelector('.kp-legacy-checkout');

        if (!nextRoot) {
          appendAuthDebug('smart-auth:replace-skip', {
            reason: 'missing-next-root'
          });
          return false;
        }

        currentRoot.replaceWith(nextRoot);
        appendAuthDebug('smart-auth:replace-success', {
          source: 'markup'
        });

        if (
          typeof window.dispatchEvent === 'function' &&
          typeof window.CustomEvent === 'function'
        ) {
          window.dispatchEvent(new window.CustomEvent('krepling:login-success', {
            detail: $.extend({}, response || {}, {
              html: htmlMarkup
            })
          }));
        }

        return true;
      }

      function showRefreshFailure(message) {
        appendAuthDebug('smart-auth:refresh-failure', {
          message: message || 'Unable to load your saved checkout details.'
        });

        if (typeof window.location.reload === 'function') {
          setIdentifierStatus('Signed in. Refreshing your checkout…', true);
          window.setTimeout(function () {
            window.location.reload();
          }, 150);
          return;
        }

        clearIdentifierStatus();
        showIdentifierError(message || 'Unable to load your saved checkout details.');
      }

      function requestCurrentPageMarkup() {
        pageRequestAttemptCount += 1;
        appendAuthDebug('smart-auth:page-markup-request', {
          attempt: pageRequestAttemptCount
        });

        $.ajax({
          url: buildCheckoutRefreshUrl(),
          type: 'GET',
          dataType: 'html',
          cache: false
        }).done(function (htmlMarkup) {
          if (replaceCheckoutMarkup(htmlMarkup)) {
            return;
          }

          if (pageRequestAttemptCount < maxPageRefreshAttempts) {
            setIdentifierStatus('Signed in. Loading your saved checkout details…', true);
            window.setTimeout(requestCurrentPageMarkup, 450);
            return;
          }

          showRefreshFailure();
        }).fail(function () {
          appendAuthDebug('smart-auth:page-markup-failure', {
            attempt: pageRequestAttemptCount
          });

          if (pageRequestAttemptCount < maxPageRefreshAttempts) {
            setIdentifierStatus('Signed in. Loading your saved checkout details…', true);
            window.setTimeout(requestCurrentPageMarkup, 450);
            return;
          }

          showRefreshFailure();
        });
      }

      function requestLegacyControllerMarkup() {
        api.request('getLegacyAuthenticatedMarkup', {})
          .done(function (rawResponse) {
            var markupResponse = parseResponse(rawResponse);

            appendAuthDebug('smart-auth:legacy-markup-response', {
              status: parseInt(markupResponse.status, 10) || 0,
              has_html: !!markupResponse.html
            });

            if (
              parseInt(markupResponse.status, 10) === 1 &&
              markupResponse.html &&
              replaceCheckoutMarkup(markupResponse.html)
            ) {
              return;
            }

            requestCurrentPageMarkup();
          })
          .fail(function () {
            appendAuthDebug('smart-auth:legacy-markup-failure', {});
            requestCurrentPageMarkup();
          });
      }

      function requestSessionControllerMarkup() {
        api.request('getSessionAuthenticatedMarkup', {})
          .done(function (rawResponse) {
            var markupResponse = parseResponse(rawResponse);

            appendAuthDebug('smart-auth:session-markup-response', {
              status: parseInt(markupResponse.status, 10) || 0,
              has_html: !!markupResponse.html
            });

            if (
              parseInt(markupResponse.status, 10) === 1 &&
              markupResponse.html &&
              replaceCheckoutMarkup(markupResponse.html)
            ) {
              return;
            }

            requestLegacyControllerMarkup();
          })
          .fail(function () {
            appendAuthDebug('smart-auth:session-markup-failure', {});
            requestLegacyControllerMarkup();
          });
      }

      requestSessionControllerMarkup();
    }

    // In the drawer, the Sign in / Guest tabs decide whether the smart field
    // runs the account lookup + OTP. Guest checkout must NEVER trigger OTP — the
    // email/phone is just collected for the order. Outside the drawer there are
    // no tabs, so the original lookup behavior is preserved.
    function isGuestTabActive() {
      if (!elements.input || typeof elements.input.closest !== 'function') {
        return false;
      }
      if (!elements.input.closest('.kp-drawer')) {
        return false;
      }
      var tabRoot = elements.input.closest('[data-kp-checkout-tab]');
      return !!tabRoot && tabRoot.getAttribute('data-kp-checkout-tab') === 'guest';
    }

    function scheduleAutoSubmit() {
      var resolved;
      var fingerprint;

      // New checkout design (drawer): the email/phone field no longer
      // auto-submits — the shopper must click the Continue button to run the
      // account lookup + OTP. The verification-code field still auto-submits
      // (see bindOtpEvents). Outside the drawer the original auto-submit
      // behavior is preserved.
      if (elements.input && typeof elements.input.closest === 'function' && elements.input.closest('.kp-drawer')) {
        if (autoSubmitTimerId) {
          window.clearTimeout(autoSubmitTimerId);
          autoSubmitTimerId = 0;
        }
        return;
      }

      // Guest tab: do not look up the account or request an OTP.
      if (isGuestTabActive()) {
        if (autoSubmitTimerId) {
          window.clearTimeout(autoSubmitTimerId);
          autoSubmitTimerId = 0;
        }
        return;
      }

      resolved = resolveIdentifierPayload();
      fingerprint = requestFingerprint(resolved.payload);

      if (autoSubmitTimerId) {
        window.clearTimeout(autoSubmitTimerId);
        autoSubmitTimerId = 0;
      }

      if (
        !resolved.valid ||
        !fingerprint ||
        fingerprint === lastAutoSubmittedIdentifier ||
        fingerprint === suppressAutoSubmitFingerprint ||
        (elements.otpPanel && !elements.otpPanel.hidden) ||
        (elements.verifiedPanel && !elements.verifiedPanel.hidden)
      ) {
        return;
      }

      autoSubmitTimerId = window.setTimeout(function () {
        var latestFingerprint = requestFingerprint(resolveIdentifierPayload().payload);

        autoSubmitTimerId = 0;

        if (!latestFingerprint || latestFingerprint !== fingerprint || latestFingerprint === lastAutoSubmittedIdentifier) {
          return;
        }

        if (handleLookupAndSendOtp()) {
          lastAutoSubmittedIdentifier = latestFingerprint;
        }
      }, AUTO_SUBMIT_IDLE_MS);
    }

    // KRPL-783: the shopper is signed in to the store (WordPress / WooCommerce
    // account) but not to Krepling. The view model lists that account's emails.
    // Such a shopper (in every layout, including the drawer) is prefilled with their account email and, when no Krepling account matches
    // it, pays with their store account instead of being asked to create a
    // Krepling account. A Krepling account that does match still signs in by code.
    function getStoreAccountEmails() {
      var auth = (getState().viewModel || {}).auth || {};
      var emails = Array.isArray(auth.store_account_emails) ? auth.store_account_emails : [];

      // The drawer no longer shows Sign in / Guest tabs to a shopper signed in to
      // the store (payment-shell.php), so it gets the same prefill as the other layouts.
      if (auth.is_authenticated) {
        return [];
      }

      return emails
        .map(function (email) { return String(email || '').trim().toLowerCase(); })
        .filter(function (email) { return email !== ''; });
    }

    function isStoreAccountIdentifier(payload) {
      var email;

      if (!payload || String(payload.identifier_type || '') !== 'email') {
        return false;
      }

      email = String(payload.normalized_identifier || '').trim().toLowerCase();

      return email !== '' && getStoreAccountEmails().indexOf(email) !== -1;
    }

    function prefillStoreAccountEmail() {
      var emails;

      // Only once per page: if the shopper clears or changes the field, a later
      // re-render of WooCommerce's payment box must not put the email back.
      if (!elements.input || valueOf(elements.input) !== '' || namespace.__storeAccountPrefillDone) {
        return;
      }

      emails = getStoreAccountEmails();

      if (!emails.length) {
        return;
      }

      namespace.__storeAccountPrefillDone = true;
      elements.input.value = emails[0];
    }

    function handleLookupAndSendOtp() {
      // Guest tab never looks up the account or sends an OTP.
      if (isGuestTabActive()) {
        return false;
      }

      var resolved = resolveIdentifierPayload();
      var fingerprint = requestFingerprint(resolved.payload);
      // In the classic (inline) layout the panel sits in WooCommerce's payment box,
      // which WooCommerce re-renders on every order review update (e.g. after the
      // address is filled). The panel then boots again and this lookup runs again
      // for the same email: an email the shopper already verified for the new
      // account stays verified (KRPL-775). signup.js still only accepts it while
      // the email field holds that same address.
      var priorState = getState();
      var priorVerifiedEmail = priorState.signupEmailVerified
        ? String(priorState.signupVerifiedEmail || '').trim().toLowerCase()
        : '';

      if (autoSubmitTimerId) {
        window.clearTimeout(autoSubmitTimerId);
        autoSubmitTimerId = 0;
      }

      stopRetryTimer();
      stopOnlineRetryWait();
      stopCooldownTimer();
      clearIdentifierError();
      clearIdentifierStatus();
      hideVerified();
      hideRecoveryPanel();

      if (!resolved.valid || !resolved.payload) {
        showIdentifierError(resolved.message || 'Enter a valid email address or phone number.');
        return false;
      }

      syncIdentifierFields(resolved.payload);
      setLoading(true);
      setRecognizedState(false);
      setUnrecognizedState(false);
      setState({
        identifierPayload: resolved.payload,
        step: 'lookup',
        signupMode: '',
        signupIdentifierPayload: null,
        signupEmailVerified: false,
        signupVerifiedEmail: '',
        signupOtpSent: false,
        signupLastOtpEmail: ''
      });

      function attemptLookup(attemptNumber) {
        api.request('lookupSmartIdentifier', resolved.payload)
          .done(function (rawResponse) {
            var response = parseResponse(rawResponse);
            var responseStatus = parseInt(response.status, 10) || 0;
            var retryAfterSeconds = response && response.retry_after_seconds
              ? parseInt(response.retry_after_seconds, 10) || 0
              : 0;

            if (!requestFingerprintMatches(fingerprint)) {
              finalizeRequestFailure();
              clearIdentifierStatus();
              return;
            }

            if (responseStatus === 1) {
              trackAnalytics('passwordless_lookup_completed', {
                account_existed: !!response.recognized
              });
            }

            if (responseStatus === 1 && response.recognized) {
              stopRetryTimer();
              stopOnlineRetryWait();
              setRecognizedState(true);
              setUnrecognizedState(false);
              setIdentifierStatus(response.message || 'Account recognized. Sending verification code…', true);
              sendOtp();
              return;
            }

            finalizeRequestFailure();

            if (responseStatus === 1 && !response.recognized && isStoreAccountIdentifier(resolved.payload)) {
              // Signed in to the store with this email and no Krepling account
              // matches it: no Krepling sign-up / verification code (KRPL-783).
              suppressAutoSubmitFingerprint = fingerprint;
              setRecognizedState(false);
              setUnrecognizedState(false);
              setState({
                step: 'store_account',
                signupMode: 'store_account',
                signupIdentifierPayload: Object.assign({}, resolved.payload),
                signupEmailVerified: false,
                signupVerifiedEmail: '',
                signupOtpSent: false,
                signupLastOtpEmail: ''
              });
              resetOtpState();
              setIdentifierStatus('You’re signed in to this store with this email. Continue to payment.', true);
              trackAnalytics('store_account_checkout', {});
              return;
            }

            if (responseStatus === 1 && !response.recognized) {
              suppressAutoSubmitFingerprint = fingerprint;
              setRecognizedState(false);
              setUnrecognizedState(false);
              clearIdentifierStatus();
              setState({
                step: 'signup',
                signupMode: 'unrecognized',
                signupIdentifierPayload: Object.assign({}, resolved.payload),
                signupEmailVerified: priorVerifiedEmail !== '',
                signupVerifiedEmail: priorVerifiedEmail,
                signupOtpSent: false,
                signupLastOtpEmail: ''
              });
              resetOtpState();
              return;
            }

            if (responseStatus === 429 || retryAfterSeconds > 0) {
              startIdentifierCooldown(
                resolveCooldownSeconds(retryAfterSeconds),
                response.message || 'Please wait before requesting another code.'
              );
              return;
            }

            if (responseStatus >= 500 && scheduleRequestRetry(attemptNumber, fingerprint, attemptLookup, 'Connection issue. Retrying…')) {
              return;
            }

            showIdentifierError(response.message || 'Unable to verify this value right now.');
          })
          .fail(function () {
            if (typeof navigator !== 'undefined' && navigator && navigator.onLine === false) {
              if (scheduleOnlineRetry(attemptNumber, fingerprint, attemptLookup)) {
                return;
              }
            }

            if (scheduleRequestRetry(attemptNumber, fingerprint, attemptLookup, 'Connection issue. Retrying…')) {
              return;
            }

            finalizeRequestFailure();
            clearIdentifierStatus();
            showIdentifierError('Unable to verify this value right now.');
          });
      }

      attemptLookup(0);

      return true;
    }

    function sendOtp(requestedChannelOverride) {
      var state = getState();
      var currentResolvedIdentifier = resolveIdentifierPayload();
      var canonicalIdentifierPayload = currentResolvedIdentifier && currentResolvedIdentifier.valid
        ? currentResolvedIdentifier.payload
        : null;
      var resolvedPayload = state.identifierPayload || canonicalIdentifierPayload;
      var payload = Object.assign({}, resolvedPayload || {});
      var requestedChannel = normalizeChannel(requestedChannelOverride || '');
      var previousSelectedChannel = otpContext.selectedChannel;
      var isAlternateChannelRequest = !!(requestedChannel && previousSelectedChannel && requestedChannel !== previousSelectedChannel);
      var fingerprint;

      if (autoSubmitTimerId) {
        window.clearTimeout(autoSubmitTimerId);
        autoSubmitTimerId = 0;
      }

      stopRetryTimer();
      stopOnlineRetryWait();
      stopCooldownTimer();
      if (isAlternateChannelRequest) {
        stopResendTimer();
      }
      clearIdentifierError();
      clearIdentifierStatus();
      hideVerified();
      hideRecoveryPanel();
      resetOtpEntry();

      if (!payload || !payload.normalized_identifier) {
        setLoading(false);
        showIdentifierError('Enter a valid email address or phone number.');
        return;
      }

      if (requestedChannel) {
        payload.requested_channel = requestedChannel;
      }

      fingerprint = requestFingerprint(payload);
      syncIdentifierFields(payload);
      setLoading(true);
      if (elements.input) {
        elements.input.disabled = true;
      }

      updateClearButton();
      updateRequestButton();
      otpFailureCount = 0;
      updateRecoveryCta();

      function attemptSend(attemptNumber) {
        api.request('sendSmartIdentifierOtp', payload)
          .done(function (rawResponse) {
            var response = parseResponse(rawResponse);
            var responseStatus = parseInt(response.status, 10) || 0;
            var retryAfterSeconds = response && response.retry_after_seconds
              ? parseInt(response.retry_after_seconds, 10) || 0
              : 0;
            var responseRateLimited = responseStatus === 429 ||
              retryAfterSeconds > 0 ||
              String(response.reason || '').toUpperCase() === 'RATE_LIMITED' ||
              /too many otp requests/i.test(String(response.message || ''));
            var responseForUi = response;

            if (!requestFingerprintMatches(fingerprint)) {
              finalizeRequestFailure();
              clearIdentifierStatus();
              return;
            }

            if (responseStatus === 1) {
              var nextIdentifierPayload = buildNextOtpIdentifierPayload(
                response,
                payload,
                isAlternateChannelRequest ? canonicalIdentifierPayload : null
              );

              stopRetryTimer();
              stopOnlineRetryWait();
              setLoading(false);
              syncIdentifierFields({
                identifier_type: nextIdentifierPayload.identifier_type,
                normalized_identifier: nextIdentifierPayload.normalized_identifier,
                country_iso2: nextIdentifierPayload.country_iso2,
                identifier_dial_code: nextIdentifierPayload.identifier_dial_code
              });
              setState({
                step: 'otp',
                identifierPayload: nextIdentifierPayload
              });
              if (isAlternateChannelRequest && requestedChannel) {
                responseForUi = buildSuccessfulAlternateChannelResponse(response, requestedChannel);
              }
              updateOtpContextFromResponse(responseForUi);
              updateOtpCopy(responseForUi);
              showOtpPanel();
              startResendTimer(response.retry_after_seconds);
              setIdentifierStatus(response.message || 'Verification code sent.', true);
              analyticsState.otpEntered = false;
              trackAnalytics('passwordless_otp_sent', {
                channel: otpContext.selectedChannel || ''
              });
              return;
            }

            finalizeRequestFailure();

            if (
              isAlternateChannelRequest &&
              requestedChannel
            ) {
              if (responseRateLimited) {
                setChannelCooldown(requestedChannel, resolveCooldownSeconds(retryAfterSeconds));
                updateSwitchChannelCta();
              } else {
                responseForUi = Object.assign({}, response, {
                  selected_channel: response.selected_channel || response.otp_channel || response.channel || requestedChannel,
                  otp_channel: response.otp_channel || response.channel || response.selected_channel || requestedChannel,
                  available_channels: response.available_channels || otpContext.availableChannels,
                  fallback_channels: response.fallback_channels || otpContext.fallbackChannels,
                  channel_destinations: response.channel_destinations || otpContext.channelDestinations,
                  masked_destination: response.masked_destination || (
                    otpContext.channelDestinations && otpContext.channelDestinations[requestedChannel]
                      ? otpContext.channelDestinations[requestedChannel]
                      : ''
                  )
                });

                updateOtpContextFromResponse(responseForUi);
                updateOtpCopy(responseForUi);
                showOtpPanel();
                updateSwitchChannelCta();
                updateRecoveryCta();
              }
            }

            if (responseRateLimited) {
              if (isAlternateChannelRequest) {
                clearIdentifierStatus();
                releaseIdentifierInputLock();
                showIdentifierError(response.message || 'Unable to send the verification code.');
                return;
              }

              startIdentifierCooldown(
                resolveCooldownSeconds(retryAfterSeconds),
                response.message || 'Please wait before requesting another code.'
              );
              return;
            }

            if (responseStatus >= 500 && scheduleRequestRetry(attemptNumber, fingerprint, attemptSend, 'Connection issue. Retrying…')) {
              return;
            }

            showIdentifierError(response.message || 'Unable to send the verification code.');
          })
          .fail(function () {
            if (typeof navigator !== 'undefined' && navigator && navigator.onLine === false) {
              if (scheduleOnlineRetry(attemptNumber, fingerprint, attemptSend)) {
                return;
              }
            }

            if (scheduleRequestRetry(attemptNumber, fingerprint, attemptSend, 'Connection issue. Retrying…')) {
              return;
            }

            finalizeRequestFailure();
            clearIdentifierStatus();
            showIdentifierError('Unable to send the verification code.');
          });
      }

      attemptSend(0);
    }

    function verifyOtp() {
      var otpValue = valueOf(elements.otpInput).replace(/\D/g, '').slice(0, 6);

      clearOtpError();

      if (otpValue.length !== 6) {
        showOtpError('Enter 6-digit code');
        return;
      }

      if (elements.otpInput) {
        elements.otpInput.disabled = true;
      }

      api.request('verifySmartIdentifierOtp', {
        otp: otpValue,
        browser_name: window.navigator && window.navigator.userAgent
          ? window.navigator.userAgent.slice(0, 180)
          : 'Unknown Browser'
      }).done(function (rawResponse) {
        var response = parseResponse(rawResponse);
        var isAuthenticated = !!response.authenticated;

        appendAuthDebug('smart-auth:verify-otp-response', {
          status: parseInt(response.status, 10) || 0,
          authenticated: isAuthenticated
        });

        if (elements.otpInput) {
          elements.otpInput.disabled = false;
        }

        if (parseInt(response.status, 10) === 1) {
          otpFailureCount = 0;
          trackAnalytics('passwordless_otp_verified', {
            authenticated: isAuthenticated
          });
          stopResendTimer();
          hideRecoveryPanel();
          setRecognizedState(true);
          setUnrecognizedState(false);
          syncIdentifierFields({
            identifier_type: response.identifier_type || '',
            normalized_identifier: response.normalized_identifier || '',
            country_iso2: response.country_iso2 || '',
            identifier_dial_code: valueOf(elements.dialCodeField)
          });
          setState({
            step: 'verified',
            verificationResponse: response,
            signupMode: '',
            signupIdentifierPayload: null
          });

          if (isAuthenticated) {
            refreshAuthenticatedCheckoutInPlace(response);
            return;
          }

          hideOtpPanel();
          showVerified(
            'Continue below to confirm contact details, delivery address, and payment.',
            false
          );
          setIdentifierStatus(response.message || 'Verification succeeded.', true);

          return;
        }

        otpFailureCount += 1;
        updateRecoveryCta();
        trackAnalytics('passwordless_otp_failed', {
          reason: parseInt(response.status, 10) === 3 ? 'expired' : 'incorrect'
        });
        showOtpError(resolveOtpFailureMessage(response));

        window.setTimeout(function () {
          setOtpSelection(getOtpActiveIndex(otpValue), true);
        }, 0);
      }).fail(function () {
        appendAuthDebug('smart-auth:verify-otp-failure', {});

        if (elements.otpInput) {
          elements.otpInput.disabled = false;
        }

        otpFailureCount += 1;
        updateRecoveryCta();
        trackAnalytics('passwordless_otp_failed', {
          reason: 'network_error'
        });
        showOtpError('Unable to verify the code right now.');

        window.setTimeout(function () {
          setOtpSelection(getOtpActiveIndex(otpValue), true);
        }, 0);
      });
    }

    function clearAll() {
      if (autoSubmitTimerId) {
        window.clearTimeout(autoSubmitTimerId);
        autoSubmitTimerId = 0;
      }

      if (elements.input) {
        elements.input.value = '';
        elements.input.disabled = false;
      }

      if (emptyPhoneMaskResetTimerId) {
        window.clearTimeout(emptyPhoneMaskResetTimerId);
        emptyPhoneMaskResetTimerId = 0;
      }

      emptyPhoneMaskArmed = false;
      skipNextEmptyPhoneMaskReset = false;
      lastAutoSubmittedIdentifier = '';
      setGroupMode('unknown');
      setLoading(false);
      resetIdentifierState();
      updateClearButton();
      updateRequestButton();

      if (elements.input) {
        elements.input.focus();
      }
    }

    function shouldSwitchPhoneInputToEmail(insertedText) {
      var nextValue = String(insertedText || '');

      return /[A-Za-z@._%]/.test(nextValue) || /[^\d+\s()_-]/.test(nextValue);
    }

    function switchPhoneInputToEmail(insertedText) {
      // Locked to phone via the toggle — never auto-switch to email.
      if (manualMode === 'phone') {
        return;
      }

      var inputNode = elements.input;
      var rawValue = elements.input ? String(elements.input.value || '') : '';
      var selectionStart = inputNode && typeof inputNode.selectionStart === 'number' ? inputNode.selectionStart : rawValue.length;
      var selectionEnd = inputNode && typeof inputNode.selectionEnd === 'number' ? inputNode.selectionEnd : selectionStart;
      var nextToken = String(insertedText || '');
      var nextValue = stripPhoneFormattingForEmail(rawValue.slice(0, selectionStart)) +
        nextToken +
        stripPhoneFormattingForEmail(rawValue.slice(selectionEnd));
      var nextCaretPosition = stripPhoneFormattingForEmail(rawValue.slice(0, selectionStart)).length + nextToken.length;

      setGroupMode('email');

      if (elements.input) {
        elements.input.value = nextValue;
      }

      handleIdentifierInputChange();
      positionInputCaret(nextCaretPosition);
    }

    function handleIdentifierInputChange() {
      var previousMode = elements.input
        ? String(elements.input.getAttribute('data-krepling-smart-mode') || 'unknown')
        : 'unknown';
      var currentValue = elements.input ? elements.input.value : '';
      var nextMode = detectIdentifierMode(currentValue);
      var currentFingerprint;

      resetOtpState();
      clearIdentifierError();
      clearIdentifierStatus();
      hideVerified();
      stopRetryTimer();
      stopOnlineRetryWait();
      stopCooldownTimer();

      if (previousMode === 'phone' && isPhoneMaskShell(currentValue)) {
        nextMode = 'phone';
      }

      // Respect an explicit toggle choice — don't auto-switch the field type.
      if (manualMode === 'email' || manualMode === 'phone') {
        nextMode = manualMode;
      }

      if (nextMode === 'email' || nextMode === 'phone') {
        if (analyticsState.lastIdentifierEntered !== nextMode) {
          analyticsState.lastIdentifierEntered = nextMode;
          trackAnalytics('passwordless_identifier_entered', { type: nextMode });
        }
      } else {
        analyticsState.lastIdentifierEntered = '';
      }

      if (nextMode === 'phone') {
        if (previousMode !== 'phone') {
          activatePhoneMode(currentValue);
        }
      } else if (nextMode === 'email') {
        if (previousMode === 'phone') {
          deactivatePhoneMode('email');
        } else if (previousMode !== 'email') {
          setGroupMode('email');
        }
      } else if (previousMode !== 'unknown') {
        deactivatePhoneMode('unknown');
      }

      setRecognizedState(false);
      setUnrecognizedState(false);
      clearIdentifierFields();
      suppressAutoSubmitFingerprint = '';
      setState({
        signupMode: '',
        signupIdentifierPayload: null,
        signupEmailVerified: false,
        signupVerifiedEmail: '',
        signupOtpSent: false,
        signupLastOtpEmail: ''
      });
      syncEmptyPhoneMaskState(currentValue, nextMode);
      updateClearButton();
      updateRequestButton();
      currentFingerprint = requestFingerprint(resolveIdentifierPayload().payload);

      if (currentFingerprint !== lastAutoSubmittedIdentifier) {
        lastAutoSubmittedIdentifier = '';
      }

      // Guest tab: capture the email/phone for the order WITHOUT any account
      // lookup or OTP (the contact controller reads state.identifierPayload).
      // The Sign in tab keeps the full lookup + OTP flow via scheduleAutoSubmit.
      if (isGuestTabActive()) {
        var guestIdentifier = resolveIdentifierPayload();
        setState({ identifierPayload: guestIdentifier.valid ? guestIdentifier.payload : null });
        return;
      }

      scheduleAutoSubmit();
    }

    function bindIdentifierEvents() {
      if (!elements.input) {
        return;
      }

      function bindNativeEmptyPhoneMaskReset() {
        var inputNode = elements.input;
        var previousHandler = inputNode._kpEmptyPhoneMaskCaptureHandler;

        if (previousHandler) {
          inputNode.removeEventListener('keydown', previousHandler, true);
          inputNode.removeEventListener('beforeinput', previousHandler, true);
        }

        inputNode._kpEmptyPhoneMaskCaptureHandler = function (event) {
          var currentMode = String(inputNode.getAttribute('data-krepling-smart-mode') || 'unknown');
          var isDeleteKey = event.type === 'keydown' && (event.key === 'Backspace' || event.key === 'Delete');
          var inputType = typeof event.inputType === 'string' ? event.inputType : '';
          var isDeleteInput = event.type === 'beforeinput' && (inputType === 'deleteContentBackward' || inputType === 'deleteContentForward');
          var insertedText = event.type === 'beforeinput'
            ? (typeof event.data === 'string' ? event.data : '')
            : (typeof event.key === 'string' && event.key.length === 1 ? event.key : '');
          var unmaskedDigits;

          if ((!isDeleteKey && !isDeleteInput) || currentMode !== 'phone') {
            if (currentMode === 'phone' && insertedText && shouldSwitchPhoneInputToEmail(insertedText)) {
              event.preventDefault();
              switchPhoneInputToEmail(insertedText);
            }

            return;
          }

          unmaskedDigits = getPhoneUnmaskedValue().length;

          if (emptyPhoneMaskArmed && unmaskedDigits === 0) {
            event.preventDefault();
            scheduleEmptyPhoneMaskReset();
            return;
          }

          if (unmaskedDigits <= 1) {
            window.setTimeout(function () {
              if (
                elements.input &&
                String(elements.input.getAttribute('data-krepling-smart-mode') || 'unknown') === 'phone' &&
                getPhoneUnmaskedValue().length === 0
              ) {
                emptyPhoneMaskArmed = true;
                skipNextEmptyPhoneMaskReset = false;
              }
            }, 0);
          }
        };

        inputNode.addEventListener('keydown', inputNode._kpEmptyPhoneMaskCaptureHandler, true);
        inputNode.addEventListener('beforeinput', inputNode._kpEmptyPhoneMaskCaptureHandler, true);
      }

      function maybeResetEmptyPhoneMask(event) {
        if (!emptyPhoneMaskArmed || !isPhoneMaskShell()) {
          return false;
        }

        if (skipNextEmptyPhoneMaskReset) {
          skipNextEmptyPhoneMaskReset = false;
          return false;
        }

        if (event && typeof event.preventDefault === 'function') {
          event.preventDefault();
        }

        scheduleEmptyPhoneMaskReset();
        return true;
      }

      bindNativeEmptyPhoneMaskReset();

      $(elements.input)
        .off('.kreplingLegacySmart')
        .on('beforeinput.kreplingLegacySmart', function (event) {
          var originalEvent = event.originalEvent;
          var currentMode = String(elements.input.getAttribute('data-krepling-smart-mode') || 'unknown');
          var inputType = originalEvent && typeof originalEvent.inputType === 'string' ? originalEvent.inputType : '';
          var nextData = originalEvent && typeof originalEvent.data === 'string' ? originalEvent.data : '';

          if (
            (inputType === 'deleteContentBackward' || inputType === 'deleteContentForward') &&
            emptyPhoneMaskArmed &&
            isPhoneMaskShell()
          ) {
            if (maybeResetEmptyPhoneMask(event)) {
              return;
            }
          }

          if (currentMode === 'phone' && shouldSwitchPhoneInputToEmail(nextData)) {
            event.preventDefault();
            switchPhoneInputToEmail(nextData);
          }
        })
        .on('input.kreplingLegacySmart', function () {
          handleIdentifierInputChange();
        })
        .on('paste.kreplingLegacySmart', function (event) {
          var pastedText = '';
          var nextMode;

          event.preventDefault();

          if (event.originalEvent && event.originalEvent.clipboardData) {
            pastedText = event.originalEvent.clipboardData.getData('text');
          }

          elements.input.value = pastedText;
          nextMode = detectIdentifierMode(pastedText);

          // Respect an explicit toggle choice — don't auto-switch on paste.
          if (manualMode === 'email' || manualMode === 'phone') {
            nextMode = manualMode;
          }

          if (nextMode === 'phone') {
            activatePhoneMode(pastedText);
          } else if (nextMode === 'email') {
            setGroupMode('email');
            elements.input.value = sanitizeEmailInput(pastedText);
          } else {
            deactivatePhoneMode('unknown');
          }

          handleIdentifierInputChange();
        })
        .on('focusin.kreplingLegacySmart', function () {
          if (analyticsState.inputFocused) {
            return;
          }

          analyticsState.inputFocused = true;
          trackAnalytics('passwordless_input_focused', {});
        })
        .on('focusout.kreplingLegacySmart', function () {
          if (suppressBlur) {
            return;
          }
        })
        .on('keydown.kreplingLegacySmart', function (event) {
          var currentMode = String(elements.input.getAttribute('data-krepling-smart-mode') || 'unknown');

          if (
            (event.key === 'Backspace' || event.key === 'Delete') &&
            (emptyPhoneMaskArmed || shouldResetEmptyPhoneMask()) &&
            isPhoneMaskShell()
          ) {
            if (maybeResetEmptyPhoneMask(event)) {
              return;
            }
          }

          if (currentMode === 'phone' && event.key && event.key.length === 1 && shouldSwitchPhoneInputToEmail(event.key)) {
            event.preventDefault();
            switchPhoneInputToEmail(event.key);
            return;
          }

          if (event.key === 'Enter' && (!elements.otpPanel || elements.otpPanel.hidden)) {
            event.preventDefault();
            handleLookupAndSendOtp();
          }
        })
        .on('keyup.kreplingLegacySmart', function (event) {
          if ((event.key === 'Backspace' || event.key === 'Delete') && maybeResetEmptyPhoneMask(event)) {
            return;
          }
        })
        .on('countrychange.kreplingLegacySmart', function () {
          var currentFingerprint;
          var currentMode = String(elements.input.getAttribute('data-krepling-smart-mode') || 'unknown');

          if (currentMode === 'phone') {
            applyPhoneMask();
          }

          syncInputLayout(currentMode);
          clearIdentifierFields();
          setRecognizedState(false);
          setUnrecognizedState(false);
          updateRequestButton();
          currentFingerprint = requestFingerprint(resolveIdentifierPayload().payload);

          if (currentFingerprint !== lastAutoSubmittedIdentifier) {
            lastAutoSubmittedIdentifier = '';
          }

          scheduleAutoSubmit();
        });
    }

    function bindOtpEvents() {
      if (!elements.otpInput) {
        return;
      }

      $(elements.otpInput)
        .off('.kreplingLegacySmartOtp')
        .on('input.kreplingLegacySmartOtp', function () {
          var sanitized = valueOf(elements.otpInput).replace(/\D/g, '').slice(0, 6);

          elements.otpInput.value = sanitized;
          renderOtpBoxes(sanitized, false);
          clearOtpError();

          if (sanitized.length === 6) {
            if (!analyticsState.otpEntered) {
              analyticsState.otpEntered = true;
              trackAnalytics('passwordless_otp_entered', {});
            }

            verifyOtp();
          }
        })
        .on('paste.kreplingLegacySmartOtp', function (event) {
          var pastedText = '';

          if (event.originalEvent && event.originalEvent.clipboardData) {
            pastedText = event.originalEvent.clipboardData.getData('text');
          }

          elements.otpInput.value = String(pastedText || '').replace(/\D/g, '').slice(0, 6);
          renderOtpBoxes(elements.otpInput.value, false);

          if (elements.otpInput.value.length === 6) {
            if (!analyticsState.otpEntered) {
              analyticsState.otpEntered = true;
              trackAnalytics('passwordless_otp_entered', {});
            }

            verifyOtp();
          }
        })
        .on('focus.kreplingLegacySmartOtp click.kreplingLegacySmartOtp', function () {
          renderOtpBoxes(valueOf(elements.otpInput), false);
        });
    }

    function bind() {
      var currentAuth = (getState().viewModel || {}).auth || {};
      var currentValue;
      var currentMode;

      if (currentAuth.is_authenticated || !elements.input) {
        return;
      }

      clearIdentifierFields();
      ensurePhonePlugin();
      prefillStoreAccountEmail();
      currentValue = elements.input.value || '';
      currentMode = detectIdentifierMode(currentValue);

      // The field is an explicit email/phone toggle; default to email unless a
      // prefilled value is clearly a phone number.
      manualMode = currentMode === 'phone' ? 'phone' : 'email';

      if (manualMode === 'phone') {
        activatePhoneMode(currentValue);
      } else {
        setGroupMode('email');
      }

      updateModeUi();
      updateClearButton();
      updateRequestButton();
      renderOtpBoxes('', false);

      bindIdentifierEvents();
      bindOtpEvents();
      scheduleAutoSubmit();

      if (elements.requestButton) {
        $(elements.requestButton)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function (event) {
            event.preventDefault();
            handleLookupAndSendOtp();
          });
      }

      if (elements.clearButton) {
        $(elements.clearButton)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function (event) {
            event.preventDefault();
            clearAll();
          });
      }

      if (elements.modeToggle) {
        $(elements.modeToggle)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function (event) {
            event.preventDefault();
            setManualMode(manualMode === 'phone' ? 'email' : 'phone');
          });
      }

      if (elements.otpResendLink) {
        $(elements.otpResendLink)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function (event) {
            event.preventDefault();
            trackAnalytics('passwordless_resend_clicked', {
              channel: otpContext.selectedChannel || ''
            });
            sendOtp();
          });
      }

      if (elements.otpSwitchLink) {
        $(elements.otpSwitchLink)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function (event) {
            var requestedChannel = elements.otpSwitchLink.getAttribute('data-requested-channel') || '';

            event.preventDefault();

            if (!requestedChannel) {
              return;
            }

            trackAnalytics('passwordless_channel_switched', {
              from: otpContext.selectedChannel || '',
              to: requestedChannel
            });
            sendOtp(requestedChannel);
          });
      }

      if (elements.otpRecoveryLink) {
        $(elements.otpRecoveryLink)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function (event) {
            event.preventDefault();
            showRecoveryPanel();
          });
      }

      if (elements.otpContinueGuest) {
        $(elements.otpContinueGuest)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function () {
            continueAsGuest();
          });
      }

      Array.prototype.forEach.call(elements.recoveryOptions || [], function (button) {
        $(button)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function () {
            setRecoveryOption(button.getAttribute('data-recovery-option'));
          });
      });

      if (elements.recoveryContinue) {
        $(elements.recoveryContinue)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function () {
            handleRecoveryContinue();
          });
      }

      if (elements.recoveryBack) {
        $(elements.recoveryBack)
          .off('.kreplingLegacySmart')
          .on('click.kreplingLegacySmart', function () {
            hideRecoveryPanel();
          });
      }
    }

    return {
      bind: bind,
      handleLookupAndSendOtp: handleLookupAndSendOtp,
      normalizeIdentifier: resolveIdentifierPayload,
      sendOtp: sendOtp,
      selfManaged: true,
      verifyOtp: verifyOtp,
      // Validate the currently-active identifier (email OR phone — whichever mode
      // is enabled). With showErrors, the field's warning + message are surfaced.
      // Used by the payments controller's pay-button validation summary.
      validate: function (showErrors) {
        var resolved = resolveIdentifierPayload();
        if (showErrors) {
          if (!resolved || !resolved.valid) {
            showIdentifierError((resolved && resolved.message) || 'Enter your email address or mobile number.');
          } else {
            clearIdentifierError();
          }
        }
        return resolved || { valid: false };
      },
      clearError: clearIdentifierError
    };
  }

  namespace.createSmartIdentifierController = createSmartIdentifierController;
})(window, document, window.jQuery);
