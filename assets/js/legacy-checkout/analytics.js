(function (window) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  // Allow-list of event parameters that may ever leave the browser. Anything not
  // listed here (identifier, email, phone, masked destination, etc.) is dropped
  // before the event is pushed/sent. PII must never reach Google Analytics.
  var ALLOWED_PARAMS = {
    type: true,            // 'email' | 'phone'
    account_existed: true, // bool
    channel: true,         // 'sms' | 'email'
    reason: true,          // short failure code/message (no PII)
    from: true,            // channel switched from
    to: true,              // channel switched to
    option: true,          // recovery option
    authenticated: true,   // bool
    order_id: true,        // post-purchase
    step: true             // funnel step label
  };

  var SOURCE = 'legacy_checkout';
  var initialized = false;
  var ownsGtag = false;
  var consentState = '';

  function getConfig() {
    return window.kreplingNewLegacyConfig || window.kreplingConfig || {};
  }

  function getAnalyticsConfig() {
    var config = getConfig();

    return config && config.analytics && typeof config.analytics === 'object'
      ? config.analytics
      : {};
  }

  function getMeasurementId() {
    return String(getAnalyticsConfig().measurement_id || '').trim();
  }

  function getMerchantId() {
    return String(getConfig().merchant_id || '').trim();
  }

  function isDebug() {
    return !!getAnalyticsConfig().debug;
  }

  // When consent_mode is disabled in config, events are sent to GA immediately
  // without waiting for a consent signal.
  function isConsentRequired() {
    return getAnalyticsConfig().consent_mode !== false;
  }

  // Initial consent stance: 'granted' (send by default, revocable) or 'denied'.
  function getConsentDefault() {
    return String(getAnalyticsConfig().consent_default || 'granted').toLowerCase() === 'denied'
      ? 'denied'
      : 'granted';
  }

  // Global Privacy Control: a browser-level opt-out signal (required by CCPA).
  function isGpcEnabled() {
    try {
      return !!(window.navigator && window.navigator.globalPrivacyControl === true);
    } catch (error) {
      return false;
    }
  }

  // Persisted choice from the built-in consent banner (shared across pages).
  function getStoredConsent() {
    try {
      var match = String(window.document.cookie || '')
        .match(/(?:^|;\s*)krepling_analytics_consent=(granted|denied)/);

      return match ? match[1] : '';
    } catch (error) {
      return '';
    }
  }

  // Resolve the starting consent stance. Priority: GPC opt-out → a stored banner
  // choice → the configured default.
  function resolveInitialConsent() {
    var stored;

    if (isGpcEnabled()) {
      return 'denied';
    }

    stored = getStoredConsent();
    if (stored) {
      return stored;
    }

    return getConsentDefault();
  }

  function ensureDataLayer() {
    window.dataLayer = window.dataLayer || [];

    return window.dataLayer;
  }

  function gtag() {
    // Standard gtag shim: forwards arguments to the dataLayer.
    ensureDataLayer().push(arguments);
  }

  function loadGtagScript(measurementId) {
    var script = window.document.createElement('script');

    script.async = true;
    script.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(measurementId);

    // No onload gate needed: gtag('event', …) calls made before the library
    // finishes loading are queued in dataLayer and flushed once it loads.
    (window.document.head || window.document.body).appendChild(script);
  }

  function ensureInitialized() {
    var measurementId;
    var consentDefaults;

    if (initialized) {
      return;
    }

    initialized = true;
    ensureDataLayer();

    measurementId = getMeasurementId();

    // No Measurement ID yet: stay a dataLayer-only no-op. Events are still
    // pushed to window.dataLayer so the funnel is fully testable before an ID
    // exists; nothing is sent to Google.
    if (!measurementId) {
      return;
    }

    // Only manage gtag/consent when we are the ones bootstrapping it. If the
    // merchant's site already loaded gtag (their own GA/GTM), don't override
    // their consent configuration — just send our events with explicit send_to.
    ownsGtag = typeof window.gtag !== 'function';

    // Resolve the initial stance: configured default, forced to 'denied' when
    // the browser sends a GPC (Global Privacy Control) opt-out signal.
    if (isConsentRequired()) {
      consentState = resolveInitialConsent();
    }

    if (ownsGtag) {
      window.gtag = gtag;
      gtag('js', new window.Date());

      if (isConsentRequired()) {
        consentDefaults = {
          ad_storage: 'denied',
          ad_user_data: 'denied',
          ad_personalization: 'denied',
          analytics_storage: consentState === 'granted' ? 'granted' : 'denied'
        };
        gtag('consent', 'default', consentDefaults);
      }
    }

    // Configure our stream only; page views are owned by the merchant's setup.
    window.gtag('config', measurementId, {
      send_page_view: false,
      debug_mode: isDebug()
    });

    loadGtagScript(measurementId);
  }

  function sanitizeParams(params) {
    var clean = {};
    var key;
    var value;

    if (!params || typeof params !== 'object') {
      return clean;
    }

    for (key in params) {
      if (!Object.prototype.hasOwnProperty.call(params, key) || !ALLOWED_PARAMS[key]) {
        continue;
      }

      value = params[key];

      if (value === null || typeof value === 'undefined') {
        continue;
      }

      if (typeof value === 'object') {
        // Never forward nested objects — they may smuggle PII.
        continue;
      }

      clean[key] = value;
    }

    return clean;
  }

  function assign(target, source) {
    var key;

    for (key in source) {
      if (Object.prototype.hasOwnProperty.call(source, key)) {
        target[key] = source[key];
      }
    }

    return target;
  }

  function track(eventName, params) {
    var payload;
    var measurementId;

    if (!eventName) {
      return;
    }

    ensureInitialized();

    payload = sanitizeParams(params);
    payload.merchant_id = getMerchantId();
    payload.source = SOURCE;

    // Always record to the dataLayer (works with no Measurement ID).
    ensureDataLayer().push(assign({ event: eventName }, payload));

    measurementId = getMeasurementId();

    // Forward to GA only when configured. gtag('event', …) issued before the
    // library loads is queued in dataLayer and sent once it's ready.
    if (!measurementId || typeof window.gtag !== 'function') {
      return;
    }

    // Honor GPC as a hard opt-out for our stream, without touching the
    // merchant's own GA consent state. Everything else is governed by Google
    // Consent Mode v2 — so any certified consent banner/CMP already on the page
    // controls our events automatically; we deliberately do not double-gate.
    if (isConsentRequired() && isGpcEnabled() && consentState !== 'granted') {
      return;
    }

    window.gtag('event', eventName, assign({ send_to: measurementId }, payload));
  }

  function grantConsent() {
    ensureInitialized();
    consentState = 'granted';

    if (typeof window.gtag === 'function' && isConsentRequired()) {
      window.gtag('consent', 'update', {
        analytics_storage: 'granted'
      });
    }
  }

  function revokeConsent() {
    ensureInitialized();
    consentState = 'denied';

    if (typeof window.gtag === 'function' && isConsentRequired()) {
      window.gtag('consent', 'update', {
        analytics_storage: 'denied'
      });
    }
  }

  namespace.analytics = {
    track: track,
    grantConsent: grantConsent,
    revokeConsent: revokeConsent,
    isConsentGranted: function () {
      return consentState === 'granted';
    }
  };

  // Allow a merchant's consent banner / plugin to enable analytics.
  window.kreplingGrantAnalyticsConsent = grantConsent;
  window.kreplingRevokeAnalyticsConsent = revokeConsent;
})(window);
