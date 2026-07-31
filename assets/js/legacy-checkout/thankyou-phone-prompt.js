(function (window, document) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};
  var postPaymentEphemeralStorageKey = 'kpPostPaymentEphemeralAuthPending';

  function markPostPaymentEphemeralAuthPending(orderId) {
    if (!window.sessionStorage || !orderId) {
      return;
    }

    try {
      window.sessionStorage.setItem(postPaymentEphemeralStorageKey, String(orderId));
    } catch (error) {
      return;
    }
  }

  function trackAnalytics(eventName, params) {
    if (namespace.analytics && typeof namespace.analytics.track === 'function') {
      namespace.analytics.track(eventName, params || {});
    }
  }

  function createThankYouPhonePrompt(root, config) {
    var api = namespace.api;
    var $ = window.jQuery;
    var pendingPhoneChange = null;
    var phoneFieldInitialized = false;
    var phoneModeActive = false;
    var emptyPhoneMaskAwaitingClear = false;
    var lastPhoneDeleteIntent = false;
    var emptyPhoneMaskArmed = false;
    var skipNextEmptyPhoneMaskReset = false;
    var emptyPhoneMaskResetTimerId = 0;
    var otpSuccessTransitionTimerId = 0;
    var autoCloseTimerId = 0;
    var dismissTransitionTimerId = 0;
    var steps = {};
    var elements = {
      start: root.querySelector('[data-kp-thankyou-start]'),
      dismissButtons: root.querySelectorAll('[data-kp-thankyou-dismiss]'),
      back: root.querySelector('[data-kp-thankyou-back]'),
      submit: root.querySelector('[data-kp-thankyou-submit]'),
      phoneGroup: root.querySelector('[data-kp-thankyou-phone-group]'),
      phoneInput: root.querySelector('[data-kp-thankyou-phone-input]'),
      phoneClear: root.querySelector('[data-kp-thankyou-phone-clear]'),
      entryStatus: root.querySelector('[data-kp-thankyou-entry-status]'),
      entryError: root.querySelector('[data-kp-thankyou-entry-error]'),
      otpTarget: root.querySelector('[data-kp-thankyou-otp-target]'),
      otpStage: root.querySelector('[data-kp-thankyou-otp-stage]'),
      otpSuccess: root.querySelector('[data-kp-thankyou-otp-success]'),
      otpShell: root.querySelector('[data-kp-thankyou-otp-shell]'),
      otp: root.querySelector('[data-kp-thankyou-otp]'),
      otpBoxes: root.querySelectorAll('[data-kp-thankyou-otp-box]'),
      otpStatus: root.querySelector('[data-kp-thankyou-otp-status]'),
      otpError: root.querySelector('[data-kp-thankyou-otp-error]'),
      verify: root.querySelector('[data-kp-thankyou-verify]'),
      resend: root.querySelector('[data-kp-thankyou-resend]'),
      successClose: root.querySelector('[data-kp-thankyou-success-close]')
    };
    var storageKey = 'kpThankyouPhonePromptState:' + String(config.order_id || '0');

    Array.prototype.slice.call(root.querySelectorAll('[data-kp-thankyou-step]')).forEach(function (node) {
      steps[node.getAttribute('data-kp-thankyou-step')] = node;
    });

    function readStoredState() {
      if (!window.localStorage) {
        return '';
      }

      try {
        return String(window.localStorage.getItem(storageKey) || '');
      } catch (error) {
        return '';
      }
    }

    function writeStoredState(value) {
      if (!window.localStorage) {
        return;
      }

      try {
        window.localStorage.setItem(storageKey, String(value || ''));
      } catch (error) {
        return;
      }
    }

    function setText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
      node.hidden = !text;
    }

    function valueOf(node) {
      return node ? String(node.value || '').trim() : '';
    }

    function isSuccessStatus(status) {
      var normalizedStatus = parseInt(status, 10) || 0;

      return normalizedStatus === 1 || [200, 201, 202, 204].indexOf(normalizedStatus) !== -1;
    }

    function normalizeDigits(value) {
      return String(value || '').replace(/\D/g, '');
    }

    function sanitizePhoneSeedValue(value) {
      var rawValue = String(value || '').trim();
      var hasLeadingPlus = rawValue.charAt(0) === '+';
      var digits = normalizeDigits(rawValue);

      return hasLeadingPlus ? ('+' + digits) : digits;
    }

    function isValidOtp(value) {
      return /^\d{6}$/.test(normalizeDigits(value));
    }

    function getOtpDigits(value) {
      return normalizeDigits(value).slice(0, 6);
    }

    function getOtpActiveIndex(value) {
      var digits = getOtpDigits(typeof value === 'undefined' ? valueOf(elements.otp) : value);
      var fallbackIndex = digits.length < 6 ? digits.length : 5;

      if (
        elements.otp &&
        document.activeElement === elements.otp &&
        typeof elements.otp.selectionStart === 'number'
      ) {
        return Math.max(0, Math.min(5, elements.otp.selectionStart));
      }

      return fallbackIndex;
    }

    function renderOtpBoxes(value, hasError, activeIndex) {
      var digits = getOtpDigits(value);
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

    function resetOtpSuccessState() {
      if (otpSuccessTransitionTimerId) {
        window.clearTimeout(otpSuccessTransitionTimerId);
        otpSuccessTransitionTimerId = 0;
      }

      if (autoCloseTimerId) {
        window.clearTimeout(autoCloseTimerId);
        autoCloseTimerId = 0;
      }

      if (elements.otpStage) {
        elements.otpStage.hidden = false;
        elements.otpStage.classList.remove('is-leaving');
      }

      if (elements.otpSuccess) {
        elements.otpSuccess.hidden = true;
      }
    }

    function cancelDismissTransition() {
      if (dismissTransitionTimerId) {
        window.clearTimeout(dismissTransitionTimerId);
        dismissTransitionTimerId = 0;
      }

      root.classList.remove('is-closing');
    }

    function closePromptWithFade(stateValue) {
      cancelDismissTransition();
      root.classList.add('is-closing');
      dismissTransitionTimerId = window.setTimeout(function () {
        dismissTransitionTimerId = 0;
        root.classList.remove('is-closing');
        closePrompt(stateValue);
      }, 260);
    }

    function showOtpSuccessState() {
      resetOtpSuccessState();

      if (!elements.otpStage || !elements.otpSuccess) {
        return;
      }

      trackAnalytics('passwordless_phone_added_post_purchase', {
        order_id: config && config.order_id ? config.order_id : ''
      });

      setText(elements.otpStatus, '');
      setText(elements.otpError, '');
      elements.otpStage.classList.add('is-leaving');

      otpSuccessTransitionTimerId = window.setTimeout(function () {
        otpSuccessTransitionTimerId = 0;
        elements.otpStage.hidden = true;
        elements.otpStage.classList.remove('is-leaving');
        elements.otpSuccess.hidden = false;
        autoCloseTimerId = window.setTimeout(function () {
          autoCloseTimerId = 0;
          closePromptWithFade('completed');
        }, 20000);
      }, 170);
    }

    function resetOtpEntry() {
      if (elements.otp) {
        elements.otp.value = '';
        elements.otp.disabled = false;
        elements.otp.classList.remove('is-error');
      }

      clearOtpFeedback();
      resetOtpSuccessState();
      renderOtpBoxes('', false);
    }

    function clearFieldState() {
      [
        elements.phoneInput,
        elements.otp
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        node.classList.remove('is-error');
      });
    }

    function clearEntryFeedback() {
      clearFieldState();
      setText(elements.entryStatus, '');
      setText(elements.entryError, '');
    }

    function clearOtpFeedback() {
      clearFieldState();
      setText(elements.otpStatus, '');
      setText(elements.otpError, '');
      renderOtpBoxes(valueOf(elements.otp), false);
    }

    function setButtonBusy(button, isBusy, busyLabel) {
      var defaultLabel;

      if (!button) {
        return;
      }

      defaultLabel = button.getAttribute('data-kp-default-label');

      if (!defaultLabel) {
        defaultLabel = button.textContent;
        button.setAttribute('data-kp-default-label', defaultLabel);
      }

      button.disabled = !!isBusy;
      button.textContent = isBusy ? busyLabel : defaultLabel;
    }

    function showStep(stepName) {
      Object.keys(steps).forEach(function (name) {
        steps[name].hidden = name !== stepName;
      });
    }

    function focusNode(node) {
      if (!node) {
        return;
      }

      window.setTimeout(function () {
        node.focus();
      }, 0);
    }

    function closePrompt(stateValue) {
      if (stateValue) {
        writeStoredState(stateValue);
      }

      root.hidden = true;
    }

    function formatTarget(countryCode, phoneNumber, phoneDisplay) {
      if (phoneDisplay) {
        return String(phoneDisplay);
      }

      return [String(countryCode || '').trim(), normalizeDigits(phoneNumber)].filter(Boolean).join(' ');
    }

    function findCountryFromDialCode(rawValue, preferredIso2) {
      var digits = normalizeDigits(rawValue);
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

    function getPhoneWrapper() {
      var $input = $(elements.phoneInput);

      return $input.length ? $input.closest('.intl-tel-input, .iti').first() : $();
    }

    function getSelectedCountryData() {
      var $input = $(elements.phoneInput);

      if (!$input.length || typeof $input.intlTelInput !== 'function' || !$input.data('plugin_intlTelInput')) {
        return {};
      }

      try {
        return $input.intlTelInput('getSelectedCountryData') || {};
      } catch (error) {
        return {};
      }
    }

    function getPhonePickerWidth() {
      var $wrapper = getPhoneWrapper();
      var pickerNode = $wrapper.length ? $wrapper.find('.selected-flag, .iti__selected-flag').get(0) : null;

      return pickerNode && pickerNode.offsetWidth ? Math.ceil(pickerNode.offsetWidth) : 72;
    }

    function syncPhoneInputLayout() {
      var inputNode = elements.phoneInput;
      var pickerWidth;

      if (!inputNode || !elements.phoneGroup) {
        return;
      }

      pickerWidth = getPhonePickerWidth();
      elements.phoneGroup.style.setProperty('--kp-thankyou-phone-picker-width', pickerWidth + 'px');
      inputNode.style.setProperty('padding-left', '14px', 'important');
      inputNode.style.setProperty('padding-right', phoneModeActive ? (pickerWidth + 44) + 'px' : '44px', 'important');
      inputNode.style.setProperty('text-align', 'left', 'important');
    }

    function setPhoneGroupMode(isActive) {
      phoneModeActive = !!isActive;

      if (!elements.phoneGroup || !elements.phoneInput) {
        return;
      }

      elements.phoneGroup.classList.toggle('is-phone-active', phoneModeActive);
      elements.phoneInput.setAttribute('placeholder', phoneModeActive ? '(555) 123-4567' : '');
      syncPhoneInputLayout();
    }

    function destroyPhoneMask() {
      var $input = $(elements.phoneInput);

      if (!$input.length || typeof $input.inputmask !== 'function') {
        return;
      }

      try {
        $input.inputmask('remove');
      } catch (error) {
        return;
      }
    }

    function setMaskedPhoneValue(rawValue) {
      var $input = $(elements.phoneInput);
      var sanitizedValue = normalizeDigits(rawValue);

      if (!$input.length) {
        return;
      }

      try {
        $input.inputmask('setvalue', sanitizedValue);
        return;
      } catch (error) {
        // Fall through to the raw value fallback below.
      }

      $input.val(sanitizedValue);
    }

    function applyPhoneMask() {
      var $input = $(elements.phoneInput);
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
        syncPhoneInputLayout();
      } catch (error) {
        return;
      }
    }

    function positionCaretAtNextMaskSlot() {
      [0, 16, 48].forEach(function (delay) {
        window.setTimeout(function () {
          var inputNode = elements.phoneInput;
          var value;
          var underscoreIndex;
          var nextPosition;

          if (!inputNode) {
            return;
          }

          value = String(inputNode.value || '');
          underscoreIndex = value.indexOf('_');
          nextPosition = underscoreIndex !== -1 ? underscoreIndex : value.length;
          inputNode.focus();

          try {
            inputNode.setSelectionRange(nextPosition, nextPosition);
          } catch (error) {
            return;
          }
        }, delay);
      });
    }

    function getPhoneUnmaskedValue() {
      var $input = $(elements.phoneInput);
      var inputNode = elements.phoneInput;

      if (!inputNode) {
        return '';
      }

      if (inputNode.inputmask && typeof inputNode.inputmask.unmaskedvalue === 'function') {
        try {
          return String(inputNode.inputmask.unmaskedvalue() || '');
        } catch (error) {
          // Fall through to the jQuery plugin check.
        }
      }

      if ($input.length && typeof $input.inputmask === 'function') {
        try {
          return String($input.inputmask('unmaskedvalue') || '');
        } catch (error) {
          // Fall through to raw digit extraction.
        }
      }

      return normalizeDigits(inputNode.value || '');
    }

    function getPhoneDigitCount(value) {
      return normalizeDigits(typeof value === 'undefined' ? (elements.phoneInput ? elements.phoneInput.value : '') : value).length;
    }

    function isPhoneMaskShell(value) {
      var rawValue = String(typeof value === 'undefined' ? (elements.phoneInput ? elements.phoneInput.value : '') : value);

      return getPhoneDigitCount(rawValue) === 0 && (/[ _()\-]/.test(rawValue) || getPhoneUnmaskedValue() === '');
    }

    function syncEmptyPhoneMaskState(value) {
      var nextArmedState = !!phoneModeActive && getPhoneDigitCount(value) === 0;

      if (nextArmedState && !emptyPhoneMaskArmed) {
        skipNextEmptyPhoneMaskReset = true;
      }

      if (!nextArmedState) {
        skipNextEmptyPhoneMaskReset = false;
      }

      emptyPhoneMaskArmed = nextArmedState;
    }

    function scheduleEmptyPhoneMaskReset() {
      if (emptyPhoneMaskResetTimerId) {
        return;
      }

      emptyPhoneMaskResetTimerId = window.setTimeout(function () {
        emptyPhoneMaskResetTimerId = 0;

        if (!emptyPhoneMaskArmed || !isPhoneMaskShell()) {
          return;
        }

        setInactivePhoneValue('');
        focusNode(elements.phoneInput);
      }, 0);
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

    function isPhoneInputComplete() {
      var $input = $(elements.phoneInput);
      var inputNode = elements.phoneInput;
      var currentValue = String(($input.length ? $input.val() : '') || '');

      if (!currentValue || currentValue.indexOf('_') !== -1) {
        return false;
      }

      if (inputNode && inputNode.inputmask && typeof inputNode.inputmask.isComplete === 'function') {
        try {
          return !!inputNode.inputmask.isComplete();
        } catch (error) {
          // Fall through to the jQuery plugin check.
        }
      }

      if ($input.length && typeof $input.inputmask === 'function') {
        try {
          return !!$input.inputmask('isComplete');
        } catch (error) {
          // Fall through to a conservative string check.
        }
      }

      return /\d/.test(currentValue);
    }

    function updateClearButton() {
      var rawValue = String(elements.phoneInput ? elements.phoneInput.value : '');
      var hasValue = phoneModeActive
        ? getPhoneDigitCount(rawValue) > 0
        : rawValue.trim().length > 0;

      if (!elements.phoneClear) {
        return;
      }

      elements.phoneClear.hidden = !hasValue;
    }

    function setInactivePhoneValue(rawValue) {
      if (emptyPhoneMaskResetTimerId) {
        window.clearTimeout(emptyPhoneMaskResetTimerId);
        emptyPhoneMaskResetTimerId = 0;
      }

      emptyPhoneMaskAwaitingClear = false;
      lastPhoneDeleteIntent = false;
      emptyPhoneMaskArmed = false;
      skipNextEmptyPhoneMaskReset = false;
      destroyPhoneMask();
      setPhoneGroupMode(false);

      if (elements.phoneInput) {
        elements.phoneInput.value = sanitizePhoneSeedValue(rawValue);
      }

      updateClearButton();
    }

    function setPhoneValueFromInternational(rawValue) {
      var $input = $(elements.phoneInput);
      var currentCountry = getSelectedCountryData();
      var matchedCountry = findCountryFromDialCode(rawValue, currentCountry.iso2);
      var digits = normalizeDigits(rawValue);
      var localDigits = digits;

      if (!$input.length || typeof $input.intlTelInput !== 'function' || !$input.data('plugin_intlTelInput')) {
        return;
      }

      if (matchedCountry && matchedCountry.iso2) {
        $input.intlTelInput('setCountry', matchedCountry.iso2);
      }

      setPhoneGroupMode(true);
      applyPhoneMask();

      if (matchedCountry && matchedCountry.dialCode && digits.indexOf(matchedCountry.dialCode) === 0) {
        localDigits = digits.slice(matchedCountry.dialCode.length);
      }

      setMaskedPhoneValue(localDigits);
      syncEmptyPhoneMaskState(elements.phoneInput ? elements.phoneInput.value : '');
      updateClearButton();
    }

    function getInitialPhoneSeed() {
      var rawPhone = String(config.phone_number || '').trim();
      var rawCountryCode = String(config.phone_country_code || '').trim();

      if (rawPhone && rawCountryCode) {
        return rawCountryCode + rawPhone;
      }

      return rawPhone || '';
    }

    function activatePhoneMode(rawValue, preferredIso2) {
      var $input = $(elements.phoneInput);
      var digits = normalizeDigits(rawValue);
      var currentCountry = getSelectedCountryData();
      var nextCountry = preferredIso2 || currentCountry.iso2 || 'us';

      if (!$input.length || typeof $input.intlTelInput !== 'function' || !$input.data('plugin_intlTelInput')) {
        return;
      }

      try {
        $input.intlTelInput('setCountry', nextCountry);
      } catch (error) {
        // Ignore country changes and continue with the current plugin state.
      }

      setPhoneGroupMode(true);
      applyPhoneMask();
      setMaskedPhoneValue(digits);
      syncEmptyPhoneMaskState(elements.phoneInput ? elements.phoneInput.value : '');
      updateClearButton();
    }

    function bindNativeEmptyPhoneMaskReset() {
      var inputNode = elements.phoneInput;
      var previousHandler;

      if (!inputNode) {
        return;
      }

      previousHandler = inputNode._kpThankyouEmptyPhoneMaskCaptureHandler;

      if (previousHandler) {
        inputNode.removeEventListener('keydown', previousHandler, true);
        inputNode.removeEventListener('beforeinput', previousHandler, true);
      }

      inputNode._kpThankyouEmptyPhoneMaskCaptureHandler = function (event) {
        var isDeleteKey = event.type === 'keydown' && (event.key === 'Backspace' || event.key === 'Delete');
        var inputType = typeof event.inputType === 'string' ? event.inputType : '';
        var isDeleteInput = event.type === 'beforeinput' && (inputType === 'deleteContentBackward' || inputType === 'deleteContentForward');
        var unmaskedDigits;

        if ((!isDeleteKey && !isDeleteInput) || !phoneModeActive) {
          lastPhoneDeleteIntent = false;
          return;
        }

        lastPhoneDeleteIntent = true;

        if (emptyPhoneMaskAwaitingClear && isPhoneMaskShell() && getPhoneUnmaskedValue().length === 0) {
          event.preventDefault();
          setInactivePhoneValue('');
          focusNode(elements.phoneInput);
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
            if (phoneModeActive && getPhoneUnmaskedValue().length === 0) {
              emptyPhoneMaskArmed = true;
              skipNextEmptyPhoneMaskReset = false;
            }
          }, 0);
        }
      };

      inputNode.addEventListener('keydown', inputNode._kpThankyouEmptyPhoneMaskCaptureHandler, true);
      inputNode.addEventListener('beforeinput', inputNode._kpThankyouEmptyPhoneMaskCaptureHandler, true);
    }

    function initializePhoneField() {
      var $input;
      var initialPhoneSeed;
      var configuredCountry;

      if (phoneFieldInitialized || !elements.phoneInput || !$) {
        return;
      }

      $input = $(elements.phoneInput);

      if (!$input.length || typeof $input.intlTelInput !== 'function') {
        return;
      }

      $input.intlTelInput({
        autoHideDialCode: true,
        autoPlaceholder: 'off',
        dropdownContainer: document.body,
        formatOnDisplay: true,
        initialCountry: 'us',
        nationalMode: true,
        placeholderNumberType: 'MOBILE',
        preferredCountries: [],
        separateDialCode: true
      });

      phoneFieldInitialized = true;
      configuredCountry = findCountryFromDialCode(String(config.phone_country_code || ''), '');

      if (configuredCountry && configuredCountry.iso2) {
        try {
          $input.intlTelInput('setCountry', configuredCountry.iso2);
        } catch (error) {
          // Ignore country override failures.
        }
      }

      initialPhoneSeed = getInitialPhoneSeed();
      setInactivePhoneValue('');

      if (initialPhoneSeed) {
        if (String(initialPhoneSeed).trim().charAt(0) === '+') {
          setPhoneValueFromInternational(initialPhoneSeed);
        } else {
          activatePhoneMode(initialPhoneSeed, 'us');
        }
      }

      bindNativeEmptyPhoneMaskReset();

      $input.on('countrychange', function () {
        var existingDigits = getPhoneUnmaskedValue();

        if (!phoneModeActive) {
          return;
        }

        applyPhoneMask();

        if (existingDigits) {
          setMaskedPhoneValue(existingDigits);
        }

        syncEmptyPhoneMaskState(elements.phoneInput ? elements.phoneInput.value : '');
        syncPhoneInputLayout();
        updateClearButton();
        clearEntryFeedback();
      });

      $input.on('beforeinput', function (event) {
        var originalEvent = event.originalEvent;
        var inputType = originalEvent && typeof originalEvent.inputType === 'string' ? originalEvent.inputType : '';

        if (
          phoneModeActive &&
          (inputType === 'deleteContentBackward' || inputType === 'deleteContentForward') &&
          emptyPhoneMaskArmed &&
          isPhoneMaskShell()
        ) {
          maybeResetEmptyPhoneMask(event);
        }
      });

      $input.on('input', function () {
        var rawValue = sanitizePhoneSeedValue(elements.phoneInput ? elements.phoneInput.value : '');
        var currentShellState = isPhoneMaskShell(elements.phoneInput ? elements.phoneInput.value : '');
        var matchedCountry;

        clearEntryFeedback();

        if (phoneModeActive && currentShellState) {
          if (emptyPhoneMaskAwaitingClear) {
            setInactivePhoneValue('');
            focusNode(elements.phoneInput);
            return;
          }

          if (lastPhoneDeleteIntent) {
            emptyPhoneMaskAwaitingClear = true;
          }

          lastPhoneDeleteIntent = false;
          syncEmptyPhoneMaskState(elements.phoneInput ? elements.phoneInput.value : '');
          updateClearButton();
          return;
        }

        if (!rawValue) {
          setInactivePhoneValue('');
          return;
        }

        if (rawValue.charAt(0) === '+') {
          matchedCountry = findCountryFromDialCode(rawValue, getSelectedCountryData().iso2);

          if (!matchedCountry) {
            setInactivePhoneValue(rawValue);
            return;
          }

          setPhoneValueFromInternational(rawValue);
          positionCaretAtNextMaskSlot();
          return;
        }

        if (!phoneModeActive) {
          activatePhoneMode(rawValue, 'us');
          positionCaretAtNextMaskSlot();
          return;
        }

        emptyPhoneMaskAwaitingClear = false;
        lastPhoneDeleteIntent = false;
        syncEmptyPhoneMaskState(elements.phoneInput ? elements.phoneInput.value : '');
        updateClearButton();
      });
    }

    function getPhonePayload() {
      var $input = $(elements.phoneInput);
      var selectedCountry = getSelectedCountryData();
      var countryCode = selectedCountry.dialCode ? '+' + String(selectedCountry.dialCode) : '';
      var phoneDigits = getPhoneUnmaskedValue();
      var phoneDisplay = '';
      var phoneInternational = '';

      if (
        $input.length &&
        typeof $input.intlTelInput === 'function' &&
        $input.data('plugin_intlTelInput') &&
        isPhoneInputComplete()
      ) {
        try {
          phoneInternational = $input.intlTelInput('getNumber') || '';
        } catch (error) {
          phoneInternational = '';
        }
      }

      phoneDisplay = [countryCode, String(elements.phoneInput ? elements.phoneInput.value : '').trim()].filter(Boolean).join(' ');

      return {
        countryCode: countryCode,
        phone: phoneDigits,
        phoneDisplay: phoneDisplay,
        phoneInternational: phoneInternational,
        valid: !!(countryCode && isPhoneInputComplete() && /^\d{4,15}$/.test(phoneDigits))
      };
    }

    function showEntryStep() {
      clearEntryFeedback();
      resetOtpEntry();
      cancelDismissTransition();
      initializePhoneField();
      showStep('entry');
      syncPhoneInputLayout();
      updateClearButton();

      if (!normalizeDigits(elements.phoneInput && elements.phoneInput.value)) {
        focusNode(elements.phoneInput);
        return;
      }

      focusNode(elements.phoneInput);

      if (phoneModeActive) {
        positionCaretAtNextMaskSlot();
      }
    }

    function validatePhonePayload() {
      var payload = getPhonePayload();

      clearEntryFeedback();

      if (!payload.valid) {
        if (elements.phoneInput) {
          elements.phoneInput.classList.add('is-error');
        }

        return {
          valid: false,
          message: 'Enter a valid phone number.'
        };
      }

      return {
        valid: true,
        payload: payload
      };
    }

    function requestPhoneChange(payload, button, buttonLabel) {
      setButtonBusy(button, true, 'Please wait...');

      api.request('changePhoneNumber', {
        countryCode: payload.countryCode,
        phone: payload.phone
      })
        .done(function (response) {
          if (response && isSuccessStatus(response.status)) {
            pendingPhoneChange = {
              countryCode: payload.countryCode,
              phone: payload.phone,
              phoneDisplay: payload.phoneDisplay,
              phoneInternational: payload.phoneInternational
            };

            if (elements.otpTarget) {
              elements.otpTarget.textContent = formatTarget(
                payload.countryCode,
                payload.phone,
                payload.phoneDisplay || payload.phoneInternational
              );
            }

            resetOtpEntry();
            setText(elements.otpStatus, response.message || 'Verification code sent.');
            showStep('otp');
            focusNode(elements.otp);
            return;
          }

          setText(
            elements.entryError,
            response && response.message ? response.message : 'Unable to send phone verification code.'
          );
        })
        .fail(function () {
          setText(elements.entryError, 'Unable to send phone verification code.');
        })
        .always(function () {
          setButtonBusy(button, false, buttonLabel);
        });
    }

    function handleSubmit(event) {
      var validation;

      if (event) {
        event.preventDefault();
      }

      validation = validatePhonePayload();

      if (!validation.valid) {
        setText(elements.entryError, validation.message);
        return;
      }

      requestPhoneChange(validation.payload, elements.submit, 'Continue');
    }

    function handleVerify(event) {
      var otpValue = normalizeDigits(elements.otp ? elements.otp.value : '');

      if (event) {
        event.preventDefault();
      }

      clearOtpFeedback();

      if (!pendingPhoneChange) {
        setText(elements.otpError, 'Request a verification code first.');
        return;
      }

      if (!isValidOtp(otpValue)) {
        if (elements.otp) {
          elements.otp.classList.add('is-error');
        }

        setText(elements.otpError, 'Enter 6-digit code');
        renderOtpBoxes(valueOf(elements.otp), true);
        return;
      }

      setButtonBusy(elements.verify, true, 'Please wait...');

      api.request('verifyOtpPhoneNumber', {
        otp: otpValue,
        phone: pendingPhoneChange.phone,
        countryCode: pendingPhoneChange.countryCode
      })
        .done(function (response) {
          if (response && isSuccessStatus(response.status)) {
            writeStoredState('completed');
            showOtpSuccessState();
            return;
          }

          setText(
            elements.otpError,
            response && response.message ? response.message : 'Phone verification failed.'
          );
        })
        .fail(function () {
          setText(elements.otpError, 'Phone verification failed.');
        })
        .always(function () {
          setButtonBusy(elements.verify, false, 'Verify phone');
        });
    }

    function handleResend(event) {
      if (event) {
        event.preventDefault();
      }

      clearOtpFeedback();

      if (!pendingPhoneChange) {
        setText(elements.otpError, 'Request a verification code first.');
        return;
      }

      requestPhoneChange(pendingPhoneChange, elements.resend, 'Send code again');
    }

    function bindEvents() {
      if (elements.start) {
        elements.start.addEventListener('click', showEntryStep);
      }

      Array.prototype.slice.call(elements.dismissButtons).forEach(function (button) {
        button.addEventListener('click', function (event) {
          if (event) {
            event.preventDefault();
          }

          closePromptWithFade('dismissed');
        });
      });

      if (elements.back) {
        elements.back.addEventListener('click', function (event) {
          if (event) {
            event.preventDefault();
          }

          showStep('prompt');
        });
      }

      if (elements.phoneClear) {
        elements.phoneClear.addEventListener('click', function (event) {
          if (event) {
            event.preventDefault();
          }

          clearEntryFeedback();
          initializePhoneField();
          setInactivePhoneValue('');
          focusNode(elements.phoneInput);
        });
      }

      if (elements.phoneInput) {
        elements.phoneInput.addEventListener('focus', function () {
          initializePhoneField();
        });

        elements.phoneInput.addEventListener('keydown', function (event) {
          var key = event && event.key ? String(event.key) : '';

          if (
            !phoneModeActive ||
            (key !== 'Backspace' && key !== 'Delete') ||
            !(emptyPhoneMaskAwaitingClear || emptyPhoneMaskArmed || isPhoneMaskShell()) ||
            !isPhoneMaskShell()
          ) {
            if (key !== 'Backspace' && key !== 'Delete') {
              lastPhoneDeleteIntent = false;
            }
            return;
          }

          if (emptyPhoneMaskAwaitingClear && getPhoneUnmaskedValue().length === 0) {
            event.preventDefault();
            clearEntryFeedback();
            setInactivePhoneValue('');
            focusNode(elements.phoneInput);
            return;
          }

          lastPhoneDeleteIntent = true;
          clearEntryFeedback();
          maybeResetEmptyPhoneMask(event);
        });

        elements.phoneInput.addEventListener('keyup', function (event) {
          var key = event && event.key ? String(event.key) : '';

          if (
            !phoneModeActive ||
            (key !== 'Backspace' && key !== 'Delete') ||
            !isPhoneMaskShell() ||
            getPhoneUnmaskedValue().length !== 0
          ) {
            if (key !== 'Backspace' && key !== 'Delete') {
              lastPhoneDeleteIntent = false;
              emptyPhoneMaskAwaitingClear = false;
            }
            return;
          }

          if (emptyPhoneMaskAwaitingClear) {
            clearEntryFeedback();
            setInactivePhoneValue('');
            focusNode(elements.phoneInput);
            return;
          }

          emptyPhoneMaskAwaitingClear = true;
        });
      }

      if (elements.submit) {
        elements.submit.addEventListener('click', handleSubmit);
      }

      if (elements.verify) {
        elements.verify.addEventListener('click', handleVerify);
      }

      if (elements.resend) {
        elements.resend.addEventListener('click', handleResend);
      }

      if (elements.otpShell) {
        elements.otpShell.addEventListener('click', function () {
          focusNode(elements.otp);
        });
      }

      if (elements.otp) {
        elements.otp.addEventListener('input', function () {
          var sanitized = getOtpDigits(valueOf(elements.otp));

          elements.otp.value = sanitized;
          renderOtpBoxes(sanitized, elements.otp.classList.contains('is-error'));
          clearOtpFeedback();
        });

        elements.otp.addEventListener('focus', function () {
          renderOtpBoxes(valueOf(elements.otp), elements.otp.classList.contains('is-error'));
        });

        elements.otp.addEventListener('click', function () {
          renderOtpBoxes(valueOf(elements.otp), elements.otp.classList.contains('is-error'));
        });

        elements.otp.addEventListener('keyup', function () {
          renderOtpBoxes(valueOf(elements.otp), elements.otp.classList.contains('is-error'));
        });

        elements.otp.addEventListener('blur', function () {
          renderOtpBoxes(valueOf(elements.otp), elements.otp.classList.contains('is-error'));
        });
      }

      if (elements.successClose) {
        elements.successClose.addEventListener('click', function (event) {
          if (event) {
            event.preventDefault();
          }

          closePromptWithFade('completed');
        });
      }
    }

    function init() {
      if (!api || typeof api.request !== 'function' || !$) {
        return;
      }

      if (readStoredState()) {
        root.hidden = true;
        return;
      }

      cancelDismissTransition();
      bindEvents();
      showStep('prompt');
      resetOtpEntry();
      root.hidden = false;
      initializePhoneField();
    }

    return {
      init: init
    };
  }

  function boot() {
    var root = document.querySelector('[data-kp-thankyou-phone-prompt]');
    var config = window.kreplingThankYouPhonePromptConfig || {};
    var controller;

    if (!root || !config || !config.order_id) {
      return;
    }

    markPostPaymentEphemeralAuthPending(config.order_id);
    controller = createThankYouPhonePrompt(root, config);
    controller.init();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot);
  } else {
    boot();
  }
}(window, document));
