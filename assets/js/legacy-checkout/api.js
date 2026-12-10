(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};
  var AUTH_DEBUG_ACTIONS = {
    lookupSmartIdentifier: true,
    sendSmartIdentifierOtp: true,
    verifySmartIdentifierOtp: true,
    getUserDetails: true,
    getSessionAuthenticatedMarkup: true,
    getLegacyAuthenticatedMarkup: true,
    user_login: true,
    userLogout: true
  };
  var PAYMENT_DEBUG_ACTIONS = {
    pay: true,
    legacyTokenizedPayment: true,
    wcBlockPayment: true,
    deletCard: true
  };
  var AUTH_DEBUG_STORAGE_KEY = 'kpLegacyAuthDebugLog';
  var PAYMENT_DEBUG_STORAGE_KEY = 'kpLegacyPaymentDebugLog';
  var authDebugLog = [];
  var paymentDebugLog = [];

  function loadPersistedLog(storageKey, maxEntries) {
    var rawValue;
    var parsedValue;

    if (!window.sessionStorage) {
      return [];
    }

    try {
      rawValue = window.sessionStorage.getItem(storageKey);
      if (!rawValue) {
        return [];
      }

      parsedValue = JSON.parse(rawValue);
      if (!Array.isArray(parsedValue)) {
        return [];
      }

      return parsedValue.slice(-1 * Math.max(0, maxEntries || 0));
    } catch (error) {
      return [];
    }
  }

  function persistLog(storageKey, logEntries, maxEntries) {
    if (!window.sessionStorage) {
      return;
    }

    try {
      window.sessionStorage.setItem(
        storageKey,
        JSON.stringify((logEntries || []).slice(-1 * Math.max(0, maxEntries || 0)))
      );
    } catch (error) {
      return;
    }
  }

  authDebugLog = loadPersistedLog(AUTH_DEBUG_STORAGE_KEY, 100);
  paymentDebugLog = loadPersistedLog(PAYMENT_DEBUG_STORAGE_KEY, 150);

  function getDebugNamespace() {
    if (!window.KreplingLegacyCheckoutDebug) {
      window.KreplingLegacyCheckoutDebug = {};
    }

    return window.KreplingLegacyCheckoutDebug;
  }

  function maskEmail(value) {
    var normalized = String(value || '').trim();
    var parts;

    if (!normalized || normalized.indexOf('@') === -1) {
      return normalized;
    }

    parts = normalized.split('@');

    return (parts[0].slice(0, 2) || '*') + '***@' + parts[1];
  }

  function maskPhone(value) {
    var digits = String(value || '').replace(/\D/g, '');

    if (!digits) {
      return '';
    }

    if (digits.length <= 4) {
      return '***' + digits;
    }

    return '***' + digits.slice(-4);
  }

  // Keys whose values never go to the console or sessionStorage: secrets, and card / payment-method
  // identifiers (the hosted-fields token, Krepling customer and card ids, last 4, expiry).
  var REDACTED_KEY_PARTS = [
    'password', 'otp', 'nonce', 'token', 'secret', 'authorization',
    'cvv', 'cvc', 'security', 'cardnum', 'card_num', 'cardnumber', 'card_number', 'last4', 'expiry', 'expdate', 'cardexp', 'exp_month', 'exp_year',
    'paymentmethod', 'payment_method_id', 'customerid', 'customer_id', 'cardid', 'card_id'
  ];

  function isRedactedKey(lowerKey) {
    for (var i = 0; i < REDACTED_KEY_PARTS.length; i++) {
      if (lowerKey.indexOf(REDACTED_KEY_PARTS[i]) !== -1) {
        return true;
      }
    }

    return false;
  }

  function sanitizeScalar(key, value) {
    var stringValue = String(value == null ? '' : value);
    var lowerKey = String(key || '').toLowerCase();

    if (typeof value === 'boolean') {
      return value;
    }

    if (isRedactedKey(lowerKey)) {
      return '***redacted***';
    }

    if (lowerKey.indexOf('email') !== -1) {
      return maskEmail(stringValue);
    }

    if (lowerKey.indexOf('phone') !== -1 || lowerKey.indexOf('mobile') !== -1) {
      return maskPhone(stringValue);
    }

    return stringValue;
  }

  function sanitizePayload(payload) {
    var sanitized = {};

    Object.keys(payload || {}).forEach(function (key) {
      var value = payload[key];

      if (value && typeof value === 'object' && !Array.isArray(value)) {
        sanitized[key] = sanitizePayload(value);
        return;
      }

      sanitized[key] = sanitizeScalar(key, value);
    });

    return sanitized;
  }

  function appendAuthDebug(eventType, context) {
    // Every entry is sanitized here, so no caller can log a token or card detail by mistake.
    var entry = $.extend({
      timestamp: new Date().toISOString(),
      event: eventType
    }, sanitizePayload(context || {}));

    authDebugLog.push(entry);

    if (authDebugLog.length > 100) {
      authDebugLog.shift();
    }

    persistLog(AUTH_DEBUG_STORAGE_KEY, authDebugLog, 100);

    if (window.console && typeof window.console.info === 'function') {
      window.console.info('[Krepling Legacy Auth]', entry);
    }
  }

  function appendPaymentDebug(eventType, context) {
    // Every entry is sanitized here, so no caller can log a token or card detail by mistake.
    var entry = $.extend({
      timestamp: new Date().toISOString(),
      event: eventType
    }, sanitizePayload(context || {}));

    paymentDebugLog.push(entry);

    if (paymentDebugLog.length > 150) {
      paymentDebugLog.shift();
    }

    persistLog(PAYMENT_DEBUG_STORAGE_KEY, paymentDebugLog, 150);

    if (window.console && typeof window.console.info === 'function') {
      window.console.info('[Krepling Legacy Payment]', entry);
    }
  }

  function parseResponseText(text) {
    if (!text || typeof text !== 'string') {
      return '';
    }

    try {
      return JSON.parse(text);
    } catch (error) {
      return text.slice(0, 500);
    }
  }

  function shouldDebugAction(requestAction) {
    return !!AUTH_DEBUG_ACTIONS[requestAction];
  }

  function shouldDebugPaymentAction(requestAction) {
    return !!PAYMENT_DEBUG_ACTIONS[requestAction];
  }

  function exposeDebugApi() {
    var debugNamespace = getDebugNamespace();

    debugNamespace.auth = function () {
      return authDebugLog.slice();
    };

    debugNamespace.clearAuth = function () {
      authDebugLog = [];
      persistLog(AUTH_DEBUG_STORAGE_KEY, authDebugLog, 100);
      return true;
    };

    debugNamespace.paymentLog = function () {
      return paymentDebugLog.slice();
    };

    debugNamespace.clearPayment = function () {
      paymentDebugLog = [];
      persistLog(PAYMENT_DEBUG_STORAGE_KEY, paymentDebugLog, 150);
      return true;
    };

    namespace.appendAuthDebug = appendAuthDebug;
    namespace.appendPaymentDebug = appendPaymentDebug;
  }

  function getConfig() {
    return window.kreplingNewLegacyConfig || {};
  }

  function request(requestAction, payload) {
    var config = getConfig();
    var requestData = $.extend({}, payload || {}, {
      action: config.ajax_action || 'krepling_dispatch',
      krepling_action: requestAction,
      _wpnonce: config.krepling_nonce || config.csrf_nonce || ''
    });
    var jqxhr;

    if (shouldDebugAction(requestAction)) {
      appendAuthDebug('request:start', {
        action: requestAction,
        payload: sanitizePayload(requestData)
      });
    }

    if (shouldDebugPaymentAction(requestAction)) {
      appendPaymentDebug('request:start', {
        action: requestAction,
        payload: sanitizePayload(requestData)
      });
    }

    jqxhr = $.ajax({
      url: config.ajax_url || '',
      type: 'POST',
      dataType: 'json',
      data: requestData
    });

    if (shouldDebugAction(requestAction)) {
      jqxhr.done(function (response) {
        appendAuthDebug('request:success', {
          action: requestAction,
          response: sanitizePayload(response || {})
        });
      });

      jqxhr.fail(function (xhr, textStatus, errorThrown) {
        appendAuthDebug('request:failure', {
          action: requestAction,
          status: xhr && typeof xhr.status !== 'undefined' ? xhr.status : 0,
          text_status: textStatus || '',
          error: errorThrown || '',
          response: sanitizePayload(parseResponseText(xhr && xhr.responseText ? xhr.responseText : ''))
        });
      });
    }

    if (shouldDebugPaymentAction(requestAction)) {
      jqxhr.done(function (response) {
        appendPaymentDebug('request:success', {
          action: requestAction,
          response: sanitizePayload(response || {})
        });
      });

      jqxhr.fail(function (xhr, textStatus, errorThrown) {
        appendPaymentDebug('request:failure', {
          action: requestAction,
          status: xhr && typeof xhr.status !== 'undefined' ? xhr.status : 0,
          text_status: textStatus || '',
          error: errorThrown || '',
          response: sanitizePayload(parseResponseText(xhr && xhr.responseText ? xhr.responseText : ''))
        });
      });
    }

    return jqxhr;
  }

  namespace.api = {
    getConfig: getConfig,
    request: request,
    appendAuthDebug: appendAuthDebug,
    appendPaymentDebug: appendPaymentDebug,
    getAuthDebugLog: function () {
      return authDebugLog.slice();
    },
    getPaymentDebugLog: function () {
      return paymentDebugLog.slice();
    }
  };

  exposeDebugApi();
})(window, window.jQuery);
