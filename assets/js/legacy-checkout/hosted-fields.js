(function (window, document) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};
  var sdkPromise = null;
  var authorizationPromise = null;
  var SUPPORTED_CARD_BRANDS = ['visa', 'amex', 'mastercard', 'discover', 'jcb', 'diners'];

  function normalizeBrand(value) {
    var brand = String(value || '').trim().toLowerCase();

    if (brand === 'v' || brand === 'vi') {
      return 'visa';
    }

    if (brand === 'm' || brand === 'mc' || brand === 'master') {
      return 'mastercard';
    }

    if (brand === 'a' || brand === 'ax' || brand === 'ae') {
      return 'amex';
    }

    if (brand === 'd' || brand === 'disc') {
      return 'discover';
    }

    if (brand === 'j') {
      return 'jcb';
    }

    if (brand === 'americanexpress' || brand === 'american_express' || brand === 'american-express') {
      return 'amex';
    }

    if (brand === 'master card') {
      return 'mastercard';
    }

    if (brand === 'dinersclub' || brand === 'diners-club') {
      return 'diners';
    }

    return brand;
  }

  function getDefaultCardLogoMarkup() {
    return '<svg width="32" height="21" viewBox="0 0 32 21" fill="none" xmlns="http://www.w3.org/2000/svg">' +
      '<path d="M0 7H31.56V18.51C31.56 19.8852 30.4452 21 29.07 21H2.49C1.11481 21 0 19.8852 0 18.51V7Z" fill="#BBBBBB"/>' +
      '<path d="M0 2.49C0 1.11481 1.11481 0 2.49 0H29.07C30.4452 0 31.56 1.11481 31.56 2.49V4H0V2.49Z" fill="#BBBBBB"/>' +
      '<line x1="3" y1="17" x2="11.1562" y2="17" stroke="#EFEFEF" stroke-width="2"/>' +
      '<rect x="24" y="14" width="4.53125" height="4.53125" rx="1.5" fill="#EFEFEF"/>' +
      '</svg>';
  }

  function getCustomerFieldValue(selectors) {
    var index;
    var node;

    for (index = 0; index < selectors.length; index += 1) {
      node = document.querySelector(selectors[index]);

      if (node && String(node.value || '').trim() !== '') {
        return String(node.value || '').trim();
      }
    }

    return '';
  }

  function createHostedFieldsController(options) {
    var paymentRoot = options.paymentRoot;
    var store = options.store;
    var state = {
      instance: null,
      readyFields: {},
      fieldStates: {},
      initPromise: null,
      tokenizePromise: null,
      lastTokenizedPaymentData: null,
      dirty: true,
      initError: '',
      cardholderEventsBound: false
    };

    // TODO: remove legacy hosted-fields debug logging after iframe card-field validation is stable.
    function appendPaymentDebug(eventType, context) {
      if (namespace.api && typeof namespace.api.appendPaymentDebug === 'function') {
        namespace.api.appendPaymentDebug(eventType, context || {});
      }
    }

    function getConfig() {
      var config = namespace.api.getConfig();

      return config && config.hosted_fields ? config.hosted_fields : {};
    }

    function isEnabled() {
      var config = getConfig();

      return !!(
        paymentRoot &&
        config &&
        config.enabled &&
        config.sdk_url &&
        config.iframe_origin &&
        config.authorization_endpoint &&
        config.tokenization_url &&
        config.merchant_id
      );
    }

    function getTargets() {
      return {
        cardNumber: paymentRoot ? paymentRoot.querySelector('#krepling-card-number') : null,
        expiry: paymentRoot ? paymentRoot.querySelector('#krepling-expiry') : null,
        cvv: paymentRoot ? paymentRoot.querySelector('#krepling-cvv') : null,
        cardholderName: paymentRoot ? paymentRoot.querySelector('#card_holder_name') : null,
        cardLogo: paymentRoot ? paymentRoot.querySelector('#cardlogo') : null,
        cardTypeText: paymentRoot ? paymentRoot.querySelector('#credit-card-type-text') : null,
        cardDetailsError: paymentRoot ? paymentRoot.querySelector('#cardDetailsError') : null,
        cardHolderNameError: paymentRoot ? paymentRoot.querySelector('#cardHolderNameError') : null
      };
    }

    function getFieldDebugMeta(fieldName) {
      var meta = getFieldMeta(fieldName);

      return {
        hasState: !!meta.hasState,
        complete: !!meta.complete,
        empty: !!meta.empty,
        valid: !!meta.valid,
        brand: meta.brand || '',
        message: meta.message || ''
      };
    }

    function getHostedFieldsDebugSnapshot() {
      var targets = getTargets();
      var cardholderName = targets.cardholderName ? String(targets.cardholderName.value || '').trim() : '';

      return {
        enabled: !!isEnabled(),
        initError: state.initError || '',
        dirty: !!state.dirty,
        hasInstance: !!state.instance,
        initInFlight: !!state.initPromise,
        tokenizeInFlight: !!state.tokenizePromise,
        hasCachedTokenizedPaymentData: !!state.lastTokenizedPaymentData,
        readyFields: {
          cardNumber: !!state.readyFields.cardNumber,
          expiry: !!state.readyFields.expiry,
          cvv: !!state.readyFields.cvv
        },
        fields: {
          cardNumber: getFieldDebugMeta('cardNumber'),
          expiry: getFieldDebugMeta('expiry'),
          cvv: getFieldDebugMeta('cvv')
        },
        cardholderName: {
          present: cardholderName !== '',
          length: cardholderName.length,
          valid: cardholderName === '' ? false : isValidLegacyCardholderName(cardholderName)
        }
      };
    }

    function exposeDebugState() {
      if (!window.KreplingLegacyCheckoutDebug) {
        window.KreplingLegacyCheckoutDebug = {};
      }

      window.KreplingLegacyCheckoutDebug.hostedFields = function () {
        return getHostedFieldsDebugSnapshot();
      };
    }

    function setText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
    }

    function setValidationText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
      node.classList.toggle('card_details_error', !!text);
    }

    function dispatchStateChange() {
      if (!paymentRoot || typeof window.CustomEvent !== 'function') {
        return;
      }

      paymentRoot.dispatchEvent(new window.CustomEvent('krepling:hosted-fields-state-change', {
        bubbles: true
      }));
    }

    function toggleErrorClass(node, hasError) {
      if (!node || !node.classList) {
        return;
      }

      node.classList.toggle('is-error', !!hasError);
      node.classList.toggle('addErrorBorder', !!hasError);
    }

    function isSupportedBrand(brand) {
      return SUPPORTED_CARD_BRANDS.indexOf(normalizeBrand(brand)) !== -1;
    }

    function isValidLegacyCardholderName(value) {
      return /^[a-zA-Z]+ [a-zA-Z]+$/.test(String(value || '').trim());
    }

    function getTokenizedExpiryValidation(monthValue, yearValue) {
      var monthDigits = String(monthValue || '').replace(/\D+/g, '');
      var yearDigits = String(yearValue || '').replace(/\D+/g, '');
      var month = parseInt(monthDigits, 10);
      var fullYear = 0;
      var currentMonth = new Date().getMonth() + 1;
      var currentYear = new Date().getFullYear();
      var maxYear = currentYear + 25;

      if (monthDigits === '' || yearDigits === '') {
        return {
          valid: false,
          message: 'Enter a valid expiration date'
        };
      }

      if (yearDigits.length === 2) {
        fullYear = 2000 + parseInt(yearDigits, 10);
      } else if (yearDigits.length === 4) {
        fullYear = parseInt(yearDigits, 10);
      } else {
        return {
          valid: false,
          message: 'Enter a valid expiration year'
        };
      }

      if (month < 1 || month > 12) {
        return {
          valid: false,
          message: 'Enter a valid expiration date'
        };
      }

      if (fullYear < currentYear || fullYear > maxYear) {
        return {
          valid: false,
          message: 'Enter a valid expiration year'
        };
      }

      if (fullYear === currentYear && month < currentMonth) {
        return {
          valid: false,
          message: 'Enter a valid expiration date'
        };
      }

      return {
        valid: true,
        message: ''
      };
    }

    function updateCardLogo(brand) {
      var targets = getTargets();
      var config = namespace.api.getConfig();
      var normalizedBrand = normalizeBrand(brand);
      var baseUrl = config && config.base_url ? config.base_url : '';

      if (!targets.cardLogo) {
        return;
      }

      if (normalizedBrand && baseUrl) {
        targets.cardLogo.innerHTML = '<img src="' + baseUrl + 'assets/images/cardType/' + normalizedBrand + '.svg" alt="">';
        return;
      }

      targets.cardLogo.innerHTML = getDefaultCardLogoMarkup();
    }

    function clearMountErrors() {
      var targets = getTargets();

      ['cardNumber', 'expiry', 'cvv'].forEach(function (fieldName) {
        if (targets[fieldName]) {
          toggleErrorClass(targets[fieldName], false);
        }
      });

      setValidationText(targets.cardDetailsError, '');
      setValidationText(targets.cardHolderNameError, '');
      dispatchStateChange();
    }

    function setMountError(fieldName, message, extraTargets) {
      var targets = getTargets();
      var relatedTargets = Array.isArray(extraTargets) ? extraTargets : (extraTargets ? [extraTargets] : []);

      if (targets[fieldName]) {
        toggleErrorClass(targets[fieldName], true);
      }

      relatedTargets.forEach(function (target) {
        toggleErrorClass(target, true);
      });

      setValidationText(targets.cardDetailsError, message || '');
    }

    function setMountErrors(fieldNames, message) {
      var targets = getTargets();

      (Array.isArray(fieldNames) ? fieldNames : [fieldNames]).forEach(function (fieldName) {
        if (targets[fieldName]) {
          toggleErrorClass(targets[fieldName], true);
        }
      });

      setValidationText(targets.cardDetailsError, message || '');
    }

    function clearCardholderError() {
      var targets = getTargets();

      if (targets.cardholderName) {
        toggleErrorClass(targets.cardholderName, false);
      }

      setValidationText(targets.cardHolderNameError, '');
      dispatchStateChange();
    }

    function setCardholderError(message) {
      var targets = getTargets();

      if (targets.cardholderName) {
        toggleErrorClass(targets.cardholderName, !!message);
      }

      setValidationText(targets.cardHolderNameError, message || '');
    }

    function loadSdk() {
      var config = getConfig();

      if (window.KreplingHostedFields && typeof window.KreplingHostedFields.create === 'function') {
        appendPaymentDebug('hosted-fields:sdk-ready', {
          source: 'window'
        });
        return Promise.resolve(window.KreplingHostedFields);
      }

      if (sdkPromise) {
        appendPaymentDebug('hosted-fields:sdk-load-reused', {});
        return sdkPromise;
      }

      appendPaymentDebug('hosted-fields:sdk-load-start', {
        sdk_url_present: !!config.sdk_url
      });

      sdkPromise = new Promise(function (resolve, reject) {
        var existingScript = document.querySelector('script[data-krepling-hosted-fields-sdk="1"]');
        var script;

        function handleLoad() {
          if (window.KreplingHostedFields && typeof window.KreplingHostedFields.create === 'function') {
            appendPaymentDebug('hosted-fields:sdk-load-success', {});
            resolve(window.KreplingHostedFields);
            return;
          }

          reject(new Error('Krepling hosted fields SDK loaded without an initializer.'));
        }

        function handleError() {
          appendPaymentDebug('hosted-fields:sdk-load-failure', {});
          reject(new Error('Unable to load the Krepling hosted fields SDK.'));
        }

        if (existingScript) {
          existingScript.addEventListener('load', handleLoad, { once: true });
          existingScript.addEventListener('error', handleError, { once: true });

          if (window.KreplingHostedFields && typeof window.KreplingHostedFields.create === 'function') {
            resolve(window.KreplingHostedFields);
          }

          return;
        }

        script = document.createElement('script');
        script.src = config.sdk_url;
        script.async = true;
        script.dataset.kreplingHostedFieldsSdk = '1';
        script.addEventListener('load', handleLoad, { once: true });
        script.addEventListener('error', handleError, { once: true });
        document.head.appendChild(script);
      }).catch(function (error) {
        sdkPromise = null;
        appendPaymentDebug('hosted-fields:sdk-load-error', {
          message: error && error.message ? String(error.message).trim() : 'Unable to load the Krepling hosted fields SDK.'
        });
        throw error;
      });

      return sdkPromise;
    }

    function fetchAuthorization() {
      var config = getConfig();

      if (authorizationPromise) {
        appendPaymentDebug('hosted-fields:authorization-reused', {});
        return authorizationPromise;
      }

      appendPaymentDebug('hosted-fields:authorization-start', {
        endpoint_present: !!config.authorization_endpoint
      });

      authorizationPromise = window.fetch(config.authorization_endpoint, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
          'Accept': 'application/json'
        }
      }).then(function (response) {
        if (!response.ok) {
          throw new Error('Unable to authorize secure card fields.');
        }

        return response.json();
      }).then(function (data) {
        if (!data || typeof data.authorization !== 'string' || !data.authorization) {
          throw new Error('Secure card fields authorization response was invalid.');
        }

        appendPaymentDebug('hosted-fields:authorization-success', {
          authorization_present: true
        });

        return data.authorization;
      }).catch(function (error) {
        authorizationPromise = null;
        appendPaymentDebug('hosted-fields:authorization-failure', {
          message: error && error.message ? String(error.message).trim() : 'Unable to authorize secure card fields.'
        });
        throw error;
      });

      return authorizationPromise;
    }

    function allFieldsReady() {
      return !!(
        state.readyFields.cardNumber &&
        state.readyFields.expiry &&
        state.readyFields.cvv
      );
    }

    function updateFieldState(fieldName, payload) {
      var targets = getTargets();
      var complete;
      var empty;
      var valid;

      if (!fieldName) {
        return;
      }

      state.fieldStates[fieldName] = payload || {};
      state.dirty = true;
      state.lastTokenizedPaymentData = null;

      complete = payload && (
        payload.complete === true ||
        payload.isComplete === true
      );
      empty = payload && (
        payload.empty === true ||
        payload.isEmpty === true
      );
      valid = payload && (
        payload.valid === true ||
        payload.isValid === true
      );

      if (targets[fieldName]) {
        targets[fieldName].classList.toggle('is-complete', !!(complete && valid && !empty));
        targets[fieldName].classList.toggle('is-error', !!(empty === false && valid === false));
      }

      if (fieldName === 'cardNumber' && targets.cardTypeText) {
        setText(targets.cardTypeText, normalizeBrand(payload && (payload.brand || payload.cardBrand || payload.cardType || '')));
      }

      updateCardLogo(payload && (payload.brand || payload.cardBrand || payload.cardType || ''));
      dispatchStateChange();
    }

    function getFieldMeta(fieldName) {
      var fieldState = state.fieldStates[fieldName] || {};
      var hasState = false;

      if (fieldState && typeof fieldState === 'object') {
        hasState = (
          Object.prototype.hasOwnProperty.call(fieldState, 'complete') ||
          Object.prototype.hasOwnProperty.call(fieldState, 'isComplete') ||
          Object.prototype.hasOwnProperty.call(fieldState, 'empty') ||
          Object.prototype.hasOwnProperty.call(fieldState, 'isEmpty') ||
          Object.prototype.hasOwnProperty.call(fieldState, 'valid') ||
          Object.prototype.hasOwnProperty.call(fieldState, 'isValid')
        );
      }

      return {
        raw: fieldState,
        hasState: hasState,
        complete: fieldState.complete === true || fieldState.isComplete === true,
        empty: fieldState.empty === true || fieldState.isEmpty === true,
        valid: fieldState.valid === true || fieldState.isValid === true,
        brand: normalizeBrand(fieldState.brand || fieldState.cardBrand || fieldState.cardType || ''),
        message: String(fieldState.message || fieldState.error || '').trim()
      };
    }

    function bindCardholderInput() {
      var targets = getTargets();

      if (!targets.cardholderName || state.cardholderEventsBound) {
        return;
      }

      targets.cardholderName.addEventListener('input', function () {
        state.dirty = true;
        state.lastTokenizedPaymentData = null;
        clearCardholderError();
        dispatchStateChange();
      });

      targets.cardholderName.addEventListener('blur', function () {
        appendPaymentDebug('hosted-fields:cardholder-blur', {
          present: String(targets.cardholderName.value || '').trim() !== '',
          length: String(targets.cardholderName.value || '').trim().length,
          valid: isValidLegacyCardholderName(targets.cardholderName.value || '')
        });
      });

      state.cardholderEventsBound = true;
    }

    function getViewModel() {
      return store && typeof store.getState === 'function'
        ? (store.getState().viewModel || {})
        : {};
    }

    function buildTokenizePayload() {
      var viewModel = getViewModel();
      var checkoutData = viewModel.checkout || {};
      var targets = getTargets();
      var cardholderName = targets.cardholderName ? String(targets.cardholderName.value || '').trim() : '';
      var fieldState = state.fieldStates.cardNumber || {};
      var firstName = getCustomerFieldValue(['#billing_first_name']);
      var lastName = getCustomerFieldValue(['#billing_last_name']);
      var email = getCustomerFieldValue(['#billing_email']);
      var phone = getCustomerFieldValue(['#billing_phone']);

      return {
        merchantId: String(getConfig().merchant_id || '').trim(),
        usage: 'off_session',
        source: String(getConfig().source || 'woocommerce_iframe').trim(),
        woo: {
          siteUrl: window.location ? window.location.origin : ''
        },
        customer: {
          firstName: firstName,
          lastName: lastName,
          email: email,
          phone: phone,
          billingAddress: {
            line1: getCustomerFieldValue(['#billing_address_1']),
            line2: getCustomerFieldValue(['#billing_address_2']),
            city: getCustomerFieldValue(['#billing_city']),
            state: getCustomerFieldValue(['#billing_state']),
            postalCode: getCustomerFieldValue(['#billing_postcode']),
            country: getCustomerFieldValue(['#billing_country'])
          }
        },
        paymentMethod: {
          cardholderName: cardholderName,
          cardType: normalizeBrand(fieldState.brand || fieldState.cardBrand || fieldState.cardType || '')
        },
        transactionContext: {
          type: 'payment_method_tokenize',
          initiator: 'customer',
          offSession: false
        },
        metadata: {
          payOrderId: checkoutData.pay_order_id || 0
        },
        idempotencyKey: [
          'krepling',
          'legacy',
          'tokenize',
          Date.now().toString(36),
          Math.random().toString(36).slice(2, 10)
        ].join('_')
      };
    }

    function getTokenizePayloadDebug(payload) {
      var customer = payload && payload.customer ? payload.customer : {};
      var billingAddress = customer && customer.billingAddress ? customer.billingAddress : {};
      var paymentMethod = payload && payload.paymentMethod ? payload.paymentMethod : {};

      return {
        merchant_id_present: !!(payload && payload.merchantId),
        source: String(payload && payload.source ? payload.source : ''),
        usage: String(payload && payload.usage ? payload.usage : ''),
        customer: {
          first_name_present: !!String(customer.firstName || '').trim(),
          last_name_present: !!String(customer.lastName || '').trim(),
          email_present: !!String(customer.email || '').trim(),
          phone_present: !!String(customer.phone || '').trim(),
          billing_line1_present: !!String(billingAddress.line1 || '').trim(),
          billing_line2_present: !!String(billingAddress.line2 || '').trim(),
          billing_city_present: !!String(billingAddress.city || '').trim(),
          billing_state_present: !!String(billingAddress.state || '').trim(),
          billing_postal_present: !!String(billingAddress.postalCode || '').trim(),
          billing_country: String(billingAddress.country || '').trim()
        },
        payment_method: {
          cardholder_name_present: !!String(paymentMethod.cardholderName || '').trim(),
          cardholder_name_length: String(paymentMethod.cardholderName || '').trim().length,
          card_type: String(paymentMethod.cardType || '').trim()
        }
      };
    }

    function mapResultToPaymentData(result) {
      var card = result && result.card && typeof result.card === 'object'
        ? result.card
        : {};
      var targets = getTargets();
      var cardholderName = targets.cardholderName ? String(targets.cardholderName.value || '').trim() : '';
      var brand = normalizeBrand(
        card.brand ||
        card.cardBrand ||
        card.cardType ||
        (
          state.fieldStates.cardNumber &&
          (state.fieldStates.cardNumber.brand || state.fieldStates.cardNumber.cardBrand || state.fieldStates.cardNumber.cardType)
        ) ||
        ''
      );

      return {
        payment_source: 'new_card',
        hosted_fields_tokenized: '1',
        customerId: String(result && result.customerId ? result.customerId : '').trim(),
        paymentMethodId: String(result && result.paymentMethodId ? result.paymentMethodId : '').trim(),
        customer_id: String(result && result.customerId ? result.customerId : '').trim(),
        payment_method_id: String(result && result.paymentMethodId ? result.paymentMethodId : '').trim(),
        card_holder_name: cardholderName,
        krepling_customer_card_name: cardholderName,
        payment_card_type: brand,
        card_brand: brand,
        card_last4: String(card.last4 || '').trim(),
        card_expiry_month: String(card.expiryMonth || '').trim(),
        card_expiry_year: String(card.expiryYear || '').trim()
      };
    }

    function initialize() {
      var targets = getTargets();
      var config = getConfig();

      if (!isEnabled()) {
        appendPaymentDebug('hosted-fields:initialize-skipped', {
          reason: 'disabled'
        });
        return Promise.reject(new Error('Secure card fields are unavailable right now.'));
      }

      if (state.instance) {
        appendPaymentDebug('hosted-fields:initialize-reused', getHostedFieldsDebugSnapshot());
        return Promise.resolve(state.instance);
      }

      if (state.initPromise) {
        appendPaymentDebug('hosted-fields:initialize-in-flight', {});
        return state.initPromise;
      }

      if (!targets.cardNumber || !targets.expiry || !targets.cvv) {
        appendPaymentDebug('hosted-fields:initialize-skipped', {
          reason: 'missing-mount-targets'
        });
        return Promise.reject(new Error('Secure card fields could not be mounted.'));
      }

      bindCardholderInput();
      appendPaymentDebug('hosted-fields:initialize-start', {
        field_height: parseInt(config.field_height, 10) || 34,
        field_url_present: !!config.field_url,
        iframe_origin_present: !!config.iframe_origin,
        merchant_id_present: !!config.merchant_id
      });

      state.initPromise = Promise.all([
        loadSdk(),
        fetchAuthorization()
      ]).then(function (values) {
        var HostedFields = values[0];
        var authorization = values[1];
        var instance = HostedFields.create({
          iframeOrigin: config.iframe_origin,
          fieldUrl: config.field_url,
          tokenizationUrl: config.tokenization_url,
          authorization: authorization,
          fieldHeight: parseInt(config.field_height, 10) || 34,
          allowedParentOrigin: window.location ? window.location.origin : ''
        });

        instance.on('ready', function (payload) {
          var fieldName = payload && payload.field ? String(payload.field) : '';
          if (fieldName) {
            state.readyFields[fieldName] = true;
            appendPaymentDebug('hosted-fields:field-ready', {
              field: fieldName
            });
            dispatchStateChange();
          }
        });

        instance.on('change', function (payload) {
          updateFieldState(payload && payload.field ? String(payload.field) : '', payload);
          clearMountErrors();
        });

        instance.on('brandChange', function (payload) {
          updateFieldState(payload && payload.field ? String(payload.field) : 'cardNumber', payload);
        });

        instance.on('validityChange', function (payload) {
          var fieldName = payload && payload.field ? String(payload.field) : '';

          updateFieldState(fieldName, payload);
          appendPaymentDebug('hosted-fields:validity-change', {
            field: fieldName,
            meta: getFieldDebugMeta(fieldName)
          });
        });

        instance.on('blur', function (payload) {
          var fieldName = payload && payload.field ? String(payload.field) : '';

          updateFieldState(fieldName, payload);
          appendPaymentDebug('hosted-fields:field-blur', {
            field: fieldName,
            meta: getFieldDebugMeta(fieldName)
          });
        });

        instance.on('error', function (error) {
          state.initError = error && error.message ? String(error.message).trim() : 'Secure card fields are unavailable right now.';
          setMountError('cardNumber', state.initError);
          appendPaymentDebug('hosted-fields:iframe-error', {
            message: state.initError
          });
          dispatchStateChange();
        });

        instance.mount('cardNumber', targets.cardNumber);
        instance.mount('expiry', targets.expiry);
        instance.mount('cvv', targets.cvv);
        updateCardLogo('');

        state.instance = instance;
        state.initError = '';
        appendPaymentDebug('hosted-fields:initialize-success', getHostedFieldsDebugSnapshot());
        dispatchStateChange();

        return instance;
      }).catch(function (error) {
        state.initError = error && error.message ? String(error.message).trim() : 'Secure card fields are unavailable right now.';
        appendPaymentDebug('hosted-fields:initialize-failure', {
          message: state.initError
        });
        dispatchStateChange();
        throw error;
      }).then(function (instance) {
        state.initPromise = null;
        return instance;
      }, function (error) {
        state.initPromise = null;
        throw error;
      });

      return state.initPromise;
    }

    function validate(options) {
      var config = options || {};
      var showErrors = config.showErrors !== false;
      var targets = getTargets();
      var cardholderName = targets.cardholderName ? String(targets.cardholderName.value || '').trim() : '';
      var cardNumberState;
      var expiryState;
      var cvvState;
      var cardNumberEmpty;
      var expiryEmpty;
      var cvvEmpty;
      var possibleUnsupportedBrand = '';

      if (showErrors) {
        clearMountErrors();
        clearCardholderError();
      }

      if (state.initError) {
        if (showErrors) {
          setMountErrors(['cardNumber', 'expiry', 'cvv'], state.initError);
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'init-error',
            message: state.initError
          });
        }

        return {
          valid: false,
          message: state.initError
        };
      }

      if (!allFieldsReady()) {
        if (showErrors) {
          setMountErrors(['cardNumber', 'expiry', 'cvv'], 'Secure card fields are still loading.');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'not-ready',
            snapshot: getHostedFieldsDebugSnapshot()
          });
        }

        return {
          valid: false,
          message: 'Secure card fields are still loading.'
        };
      }

      cardNumberState = getFieldMeta('cardNumber');
      expiryState = getFieldMeta('expiry');
      cvvState = getFieldMeta('cvv');

      cardNumberEmpty = !cardNumberState.hasState || cardNumberState.empty;
      expiryEmpty = !expiryState.hasState || expiryState.empty;
      cvvEmpty = !cvvState.hasState || cvvState.empty;
      possibleUnsupportedBrand = cardNumberState.brand;

      if (cardNumberEmpty && expiryEmpty && cvvEmpty) {
        if (showErrors) {
          setMountErrors(['cardNumber', 'expiry', 'cvv'], 'Enter your card details');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'all-card-fields-empty'
          });
        }

        return {
          valid: false,
          message: 'Enter your card details'
        };
      }

      if (expiryEmpty && cvvEmpty) {
        if (showErrors) {
          setMountErrors(['expiry', 'cvv'], 'Enter a valid expiration date and the CVV or security code on the back of your card');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'expiry-and-cvv-empty'
          });
        }

        return {
          valid: false,
          message: 'Enter a valid expiration date and the CVV or security code on the back of your card'
        };
      }

      if (cardNumberEmpty) {
        if (showErrors) {
          setMountError('cardNumber', 'Enter a valid card number');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'card-number-empty'
          });
        }

        return {
          valid: false,
          message: 'Enter a valid card number'
        };
      }

      if (possibleUnsupportedBrand && !isSupportedBrand(possibleUnsupportedBrand)) {
        if (showErrors) {
          setMountError('cardNumber', 'We accept only: Visa, American Express, MasterCard, Discover, JCB, Diners Club.');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'unsupported-brand',
            brand: possibleUnsupportedBrand
          });
        }

        return {
          valid: false,
          message: 'We accept only: Visa, American Express, MasterCard, Discover, JCB, Diners Club.'
        };
      }

      if (!cardNumberState.complete || !cardNumberState.valid) {
        if (showErrors) {
          setMountError('cardNumber', 'Enter a valid card number');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'card-number-invalid',
            meta: getFieldDebugMeta('cardNumber')
          });
        }

        return {
          valid: false,
          message: 'Enter a valid card number'
        };
      }

      if (expiryEmpty) {
        if (showErrors) {
          setMountError('expiry', 'Enter a valid expiration date');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'expiry-empty'
          });
        }

        return {
          valid: false,
          message: 'Enter a valid expiration date'
        };
      }

      if (!expiryState.complete || !expiryState.valid) {
        if (showErrors) {
          setMountError('expiry', expiryState.message && /year/i.test(expiryState.message) ? 'Enter a valid expiration year' : 'Enter a valid expiration date');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'expiry-invalid',
            meta: getFieldDebugMeta('expiry')
          });
        }

        return {
          valid: false,
          message: expiryState.message && /year/i.test(expiryState.message) ? 'Enter a valid expiration year' : 'Enter a valid expiration date'
        };
      }

      if (cvvEmpty) {
        if (showErrors) {
          setMountError('cvv', 'Enter the CVV or security code on the back of your card', targets.cvv);
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'cvv-empty'
          });
        }

        return {
          valid: false,
          message: 'Enter the CVV or security code on the back of your card'
        };
      }

      if (!cvvState.complete || !cvvState.valid) {
        if (showErrors) {
          setMountError('cvv', 'Enter a valid CVV or security code', targets.cvv);
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'cvv-invalid',
            meta: getFieldDebugMeta('cvv')
          });
        }

        return {
          valid: false,
          message: 'Enter a valid CVV or security code'
        };
      }

      if (cardholderName === '') {
        if (showErrors) {
          setCardholderError('Enter a valid cardholder name');
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'cardholder-empty'
          });
        }

        return {
          valid: false,
          message: 'Enter a valid cardholder name'
        };
      }

      if (!isValidLegacyCardholderName(cardholderName)) {
        if (showErrors) {
          setCardholderError("Enter your name exactly as it's written on your card");
          appendPaymentDebug('hosted-fields:validate-failure', {
            reason: 'cardholder-invalid',
            length: cardholderName.length
          });
        }

        return {
          valid: false,
          message: "Enter your name exactly as it's written on your card"
        };
      }

      if (showErrors) {
        appendPaymentDebug('hosted-fields:validate-success', getHostedFieldsDebugSnapshot());
      }

      return {
        valid: true,
        message: ''
      };
    }

    function tokenize() {
      if (state.lastTokenizedPaymentData && state.dirty === false) {
        appendPaymentDebug('hosted-fields:tokenize-cache-hit', {
          snapshot: getHostedFieldsDebugSnapshot()
        });
        return Promise.resolve(state.lastTokenizedPaymentData);
      }

      if (state.tokenizePromise) {
        appendPaymentDebug('hosted-fields:tokenize-in-flight', {});
        return state.tokenizePromise;
      }

      state.tokenizePromise = initialize().then(function (instance) {
        var tokenizePayload = buildTokenizePayload();

        appendPaymentDebug('hosted-fields:tokenize-start', {
          snapshot: getHostedFieldsDebugSnapshot(),
          payload: getTokenizePayloadDebug(tokenizePayload)
        });

        if (!validate({
          showErrors: true
        }).valid) {
          throw new Error('Validation failed');
        }

        return instance.tokenize(tokenizePayload);
      }).then(function (result) {
        var paymentData = mapResultToPaymentData(result);
        var expiryValidation = getTokenizedExpiryValidation(
          paymentData.card_expiry_month,
          paymentData.card_expiry_year
        );

        if (!paymentData.customerId || !paymentData.paymentMethodId) {
          throw new Error('Secure card tokenization did not return reusable payment identifiers.');
        }

        if (!expiryValidation.valid) {
          setMountError('expiry', expiryValidation.message);
          appendPaymentDebug('hosted-fields:tokenize-invalid-expiry', {
            expiry_month: paymentData.card_expiry_month || '',
            expiry_year: paymentData.card_expiry_year || '',
            message: expiryValidation.message
          });
          throw new Error(expiryValidation.message);
        }

        state.lastTokenizedPaymentData = paymentData;
        state.dirty = false;
        clearMountErrors();
        updateCardLogo(paymentData.card_brand);
        appendPaymentDebug('hosted-fields:tokenize-success', {
          card_brand: paymentData.card_brand || '',
          card_last4: paymentData.card_last4 || '',
          payment_method_id_present: !!paymentData.paymentMethodId,
          customer_id_present: !!paymentData.customerId
        });

        return paymentData;
      }).then(function (paymentData) {
        state.tokenizePromise = null;
        return paymentData;
      }, function (error) {
        state.tokenizePromise = null;

        if (!error || error.message !== 'Validation failed') {
          setMountError('cardNumber', error && error.message ? String(error.message).trim() : 'Secure card tokenization failed.');
        }

        appendPaymentDebug('hosted-fields:tokenize-failure', {
          message: error && error.message ? String(error.message).trim() : 'Secure card tokenization failed.',
          snapshot: getHostedFieldsDebugSnapshot()
        });

        throw error;
      });

      return state.tokenizePromise;
    }

    exposeDebugState();

    return {
      invalidateTokenizedState: function () {
        state.lastTokenizedPaymentData = null;
        state.dirty = true;
        dispatchStateChange();
      },
      initialize: initialize,
      isEnabled: isEnabled,
      validate: validate,
      tokenize: tokenize
    };
  }

  namespace.createHostedFieldsController = createHostedFieldsController;
})(window, document);
