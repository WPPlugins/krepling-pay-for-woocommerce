(function (window, document) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  var COOKIE_NAME = 'krepling_analytics_consent';
  var COOKIE_MAX_AGE = 60 * 60 * 24 * 180; // 180 days

  function analytics() {
    return namespace.analytics && typeof namespace.analytics.track === 'function'
      ? namespace.analytics
      : null;
  }

  function getConfig() {
    var config = window.kreplingNewLegacyConfig || window.kreplingConfig || {};

    return config.analytics && typeof config.analytics === 'object' ? config.analytics : {};
  }

  function isBannerEnabled() {
    return !!getConfig().banner;
  }

  function isGpcEnabled() {
    try {
      return !!(window.navigator && window.navigator.globalPrivacyControl === true);
    } catch (error) {
      return false;
    }
  }

  function readChoice() {
    var match = String(document.cookie || '').match(/(?:^|;\s*)krepling_analytics_consent=(granted|denied)/);

    return match ? match[1] : '';
  }

  function storeChoice(value) {
    try {
      document.cookie = COOKIE_NAME + '=' + value + '; max-age=' + COOKIE_MAX_AGE + '; path=/; SameSite=Lax';
    } catch (error) {
      // Ignore cookie write failures (e.g. disabled cookies).
    }
  }

  function grant() {
    storeChoice('granted');

    if (analytics()) {
      analytics().grantConsent();
    }
  }

  function revoke() {
    storeChoice('denied');

    if (analytics()) {
      analytics().revokeConsent();
    }
  }

  // Testing aid: force a region with ?kp_consent_region=eu|ca|none.
  function getRegionOverride() {
    try {
      var match = String(window.location.search || '').match(/[?&]kp_consent_region=(eu|ca|none)/i);
      var value = match ? match[1].toLowerCase() : '';

      if (value === 'eu') {
        return 'opt_in';
      }

      if (value === 'ca') {
        return 'opt_out';
      }

      return value === 'none' ? 'none' : '';
    } catch (error) {
      return '';
    }
  }

  // Region is resolved server-side (WooCommerce geolocation) and passed in the
  // config — no client-side geo request, so no rate limit or CORS issues.
  function resolveRegion(callback) {
    var override = getRegionOverride();
    var region;

    if (override) {
      callback(override);
      return;
    }

    region = String(getConfig().consent_region || '').toLowerCase();

    if (region === 'opt_in' || region === 'opt_out' || region === 'none') {
      callback(region);
      return;
    }

    // Region unknown (geolocation unavailable) → fail safe to opt-in.
    callback('opt_in');
  }

  function injectStylesOnce() {
    if (document.getElementById('kp-analytics-consent-style')) {
      return;
    }

    var style = document.createElement('style');
    style.id = 'kp-analytics-consent-style';
    style.textContent = [
      '.kp-analytics-consent{position:fixed;left:16px;right:16px;bottom:16px;z-index:99999;',
      'max-width:760px;margin:0 auto;background:#1f2330;color:#fff;border-radius:12px;',
      'padding:16px 18px;box-shadow:0 8px 30px rgba(0,0,0,.25);display:flex;gap:14px;',
      'align-items:center;flex-wrap:wrap;font-size:13px;line-height:1.45;}',
      '.kp-analytics-consent__text{flex:1 1 280px;}',
      '.kp-analytics-consent__actions{display:flex;gap:8px;flex:0 0 auto;}',
      '.kp-analytics-consent__btn{border:0;border-radius:8px;padding:9px 16px;font-size:13px;',
      'font-weight:600;cursor:pointer;}',
      '.kp-analytics-consent__btn--accept{background:#7700e2;color:#fff;}',
      '.kp-analytics-consent__btn--reject{background:transparent;color:#cfd2dc;',
      'border:1px solid rgba(255,255,255,.35);}'
    ].join('');
    (document.head || document.body).appendChild(style);
  }

  function showBanner(mode) {
    var copy = mode === 'opt_out'
      ? 'Krepling collects anonymous checkout analytics (no personal data). You can opt out.'
      : 'Krepling would like to collect anonymous checkout analytics (no personal data) to improve checkout.';
    var acceptLabel = mode === 'opt_out' ? 'Got it' : 'Accept';
    var rejectLabel = mode === 'opt_out' ? 'Opt out' : 'Reject';
    var banner;

    injectStylesOnce();

    banner = document.createElement('div');
    banner.className = 'kp-analytics-consent';
    banner.setAttribute('role', 'dialog');
    banner.setAttribute('aria-live', 'polite');
    banner.innerHTML = [
      '<div class="kp-analytics-consent__text">' + copy + '</div>',
      '<div class="kp-analytics-consent__actions">',
      '<button type="button" class="kp-analytics-consent__btn kp-analytics-consent__btn--reject">' + rejectLabel + '</button>',
      '<button type="button" class="kp-analytics-consent__btn kp-analytics-consent__btn--accept">' + acceptLabel + '</button>',
      '</div>'
    ].join('');

    function close() {
      if (banner && banner.parentNode) {
        banner.parentNode.removeChild(banner);
      }
    }

    banner.querySelector('.kp-analytics-consent__btn--accept').addEventListener('click', function () {
      grant();
      close();
    });
    banner.querySelector('.kp-analytics-consent__btn--reject').addEventListener('click', function () {
      revoke();
      close();
    });

    document.body.appendChild(banner);
  }

  function init() {
    var choice;

    if (!isBannerEnabled()) {
      return;
    }

    // A stored choice (or GPC) is already applied by analytics.js — no banner.
    choice = readChoice();
    if (choice === 'granted' || choice === 'denied' || isGpcEnabled()) {
      return;
    }

    // No decision yet: hold analytics in the denied state until the visitor's
    // region is resolved, so EU visitors aren't tracked before opting in.
    if (analytics()) {
      analytics().revokeConsent();
    }

    resolveRegion(function (region) {
      if (region === 'opt_in') {
        showBanner('opt_in'); // stays denied until Accept
        return;
      }

      if (region === 'opt_out') {
        // Opt-out region: analytics is on by default, but DON'T persist a choice
        // until the visitor acts, so the opt-out notice stays available and the
        // banner keeps showing until acknowledged.
        if (analytics()) {
          analytics().grantConsent();
        }

        showBanner('opt_out');
        return;
      }

      // Other regions: implicit consent for this session only. No cookie is
      // written — the region is resolved server-side on every load, so there's
      // nothing to cache, and only an explicit user choice should persist.
      if (analytics()) {
        analytics().grantConsent();
      }
    });
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})(window, document);
