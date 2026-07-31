(function (window, document) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};
  var postPaymentEphemeralStorageKey = 'kpPostPaymentEphemeralAuthPending';

  function consumePostPaymentEphemeralAuthPending() {
    var pendingValue = '';

    if (!window.sessionStorage) {
      return '';
    }

    try {
      pendingValue = String(window.sessionStorage.getItem(postPaymentEphemeralStorageKey) || '');
      if (pendingValue) {
        window.sessionStorage.removeItem(postPaymentEphemeralStorageKey);
      }
    } catch (error) {
      return '';
    }

    return pendingValue;
  }

  function readPostPaymentEphemeralAuthPending() {
    if (!window.sessionStorage) {
      return '';
    }

    try {
      return String(window.sessionStorage.getItem(postPaymentEphemeralStorageKey) || '');
    } catch (error) {
      return '';
    }
  }

  function shouldForceReloadForEphemeralReturn(event) {
    var navigationEntries;
    var navigationType = '';

    if (event && event.persisted) {
      return true;
    }

    if (!window.performance || typeof window.performance.getEntriesByType !== 'function') {
      return false;
    }

    try {
      navigationEntries = window.performance.getEntriesByType('navigation');
      navigationType = navigationEntries && navigationEntries[0] && navigationEntries[0].type
        ? String(navigationEntries[0].type)
        : '';
    } catch (error) {
      return false;
    }

    return navigationType === 'back_forward';
  }

  function bindEphemeralPostPaymentReturnGuard() {
    if (namespace.__ephemeralPostPaymentReturnGuardBound) {
      return;
    }

    namespace.__ephemeralPostPaymentReturnGuardBound = true;
    window.addEventListener('pageshow', function (event) {
      var pendingOrderId = consumePostPaymentEphemeralAuthPending();

      if (!pendingOrderId) {
        return;
      }

      if (!shouldForceReloadForEphemeralReturn(event)) {
        return;
      }

      window.location.reload();
    });
  }

  function maybeForceReloadForStaleSavedCards() {
    var pendingOrderId = readPostPaymentEphemeralAuthPending();
    var hasSavedCards = !!document.querySelector('[data-kp-card-id]');

    if (!pendingOrderId || !hasSavedCards) {
      return;
    }

    consumePostPaymentEphemeralAuthPending();
    window.location.reload();
  }

  function logControllerError(label, error) {
    if (!window.console || typeof window.console.error !== 'function') {
      return;
    }

    window.console.error('[Krepling Legacy Checkout] ' + label, error);
  }

  function safeCreate(label, factory, options) {
    if (typeof factory !== 'function') {
      logControllerError(label + ' factory is missing.', null);
      return null;
    }

    try {
      return factory(options || {});
    } catch (error) {
      logControllerError('Failed to create ' + label + '.', error);
      return null;
    }
  }

  function safeBind(label, controller) {
    if (!controller || typeof controller.bind !== 'function') {
      return;
    }

    try {
      controller.bind();
    } catch (error) {
      logControllerError('Failed to bind ' + label + '.', error);
    }
  }

  function parseViewModel(rootElement) {
    var node = rootElement.querySelector('[data-kp-view-model]');

    if (!node) {
      return {};
    }

    try {
      return JSON.parse(node.textContent || '{}');
    } catch (error) {
      return {};
    }
  }

  function syncBodyActiveState() {
    return;
  }

  function getPersistedRuntimeState() {
    return namespace.__runtimeState && typeof namespace.__runtimeState === 'object'
      ? namespace.__runtimeState
      : {};
  }

  function persistRuntimeState(state) {
    namespace.__runtimeState = Object.assign({}, namespace.__runtimeState || {}, state || {});
  }

  function releaseDocumentScrollLock() {
    var modalOpen = document.querySelector('.modal.in, .modal.show, .modal[style*="display: block"]');

    if (!document.body || modalOpen) {
      return;
    }

    document.body.classList.remove('kp-legacy-checkout-active', 'krepling-modal-open', 'modal-open');
    document.body.style.removeProperty('overflow');
    document.body.style.removeProperty('overflow-x');
    document.body.style.removeProperty('overflow-y');
    document.body.style.removeProperty('position');
    document.body.style.removeProperty('top');
    document.body.style.removeProperty('width');
    document.body.style.removeProperty('padding-right');

    if (document.documentElement) {
      document.documentElement.style.removeProperty('overflow');
      document.documentElement.style.removeProperty('overflow-x');
      document.documentElement.style.removeProperty('overflow-y');
      document.documentElement.style.removeProperty('padding-right');
    }
  }

  function bindShellChrome(rootElement) {
    var summaryRoot = rootElement.querySelector('.kp-legacy-checkout__section--summary');
    var summaryToggle = rootElement.querySelector('[data-kp-summary-toggle]');
    var summaryPanel = rootElement.querySelector('[data-kp-summary-panel]');

    function refreshSummaryHeight() {
      if (!summaryPanel) {
        return;
      }

      summaryPanel.style.setProperty('--kp-summary-panel-height', summaryPanel.scrollHeight + 'px');
    }

    function setSummaryExpanded(isExpanded) {
      if (!summaryRoot || !summaryToggle || !summaryPanel) {
        return;
      }

      refreshSummaryHeight();
      summaryRoot.setAttribute('data-kp-summary-expanded', isExpanded ? 'true' : 'false');
      summaryToggle.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
    }

    function toggleSummary() {
      if (!summaryToggle || !summaryPanel) {
        return;
      }

      setSummaryExpanded(summaryToggle.getAttribute('aria-expanded') !== 'true');
    }

    if (rootElement.getAttribute('data-kp-shell-chrome-bound') === 'true') {
      return;
    }

    rootElement.setAttribute('data-kp-shell-chrome-bound', 'true');

    if (summaryToggle && summaryPanel) {
      refreshSummaryHeight();
    }

    if (summaryToggle && summaryPanel && !summaryToggle.hasAttribute('aria-expanded')) {
      setSummaryExpanded(false);
    } else if (summaryRoot && summaryToggle) {
      summaryRoot.setAttribute(
        'data-kp-summary-expanded',
        summaryToggle.getAttribute('aria-expanded') === 'true' ? 'true' : 'false'
      );
    }

    rootElement.addEventListener('click', function (event) {
      var summaryButton = event.target.closest('[data-kp-summary-toggle]');

      if (summaryButton && rootElement.contains(summaryButton)) {
        toggleSummary();
      }
    });

    rootElement.addEventListener('keydown', function (event) {
      var summaryButton;

      if (event.key !== 'Enter' && event.key !== ' ') {
        return;
      }

      summaryButton = event.target.closest('[data-kp-summary-toggle]');

      if (!summaryButton || !rootElement.contains(summaryButton)) {
        return;
      }

      event.preventDefault();
      toggleSummary();
    });

    window.addEventListener('resize', refreshSummaryHeight);
  }

  function bootRoot(rootElement) {
    var viewModel = parseViewModel(rootElement);
    var persistedState = getPersistedRuntimeState();
    var initialContactState = persistedState.contact || (viewModel && viewModel.contact ? viewModel.contact : null);
    var authDebugSnapshot = viewModel && viewModel.auth && viewModel.auth.debug_snapshot
      ? viewModel.auth.debug_snapshot
      : null;
    var paymentBox = rootElement.closest('.payment_box');
    var paymentMethodItem = rootElement.closest('.wc_payment_method');
    var summaryRoot = rootElement.querySelector('.kp-legacy-checkout__section--summary');
    var contactRoot = rootElement.querySelector('[data-kp-contact-root]');
    var addressRoot = rootElement.querySelector('[data-kp-address-root]');
    var walletRoot = rootElement.querySelector('[data-kp-wallet-root]');
    var paymentRoot = rootElement.querySelector('[data-kp-payment-root]');

    bindShellChrome(rootElement);

    if (authDebugSnapshot && typeof namespace.appendAuthDebug === 'function') {
      namespace.appendAuthDebug('bootstrap:auth-snapshot', authDebugSnapshot);
    }

    var store = namespace.createStore({
      step: persistedState.step || 'entry',
      contact: initialContactState,
      selectedAddressId: persistedState.selectedAddressId || 0,
      selectedAddress: persistedState.selectedAddress || null,
      manualAddress: persistedState.manualAddress || null,
      manualAddressAffectsCheckout: persistedState.manualAddressAffectsCheckout !== false,
      paymentMode: persistedState.paymentMode || 'new',
      signupEmailVerified: !!persistedState.signupEmailVerified,
      signupVerifiedEmail: persistedState.signupVerifiedEmail || '',
      signupOtpSent: !!persistedState.signupOtpSent,
      viewModel: viewModel
    });
    var ui = namespace.createUi(rootElement);
    var summary = safeCreate('summary controller', namespace.createSummaryController, {
      summaryRoot: summaryRoot,
      store: store,
      api: namespace.api
    });
    var smartIdentifier = safeCreate('smart identifier controller', namespace.createSmartIdentifierController, {
      api: namespace.api,
      store: store,
      ui: ui
    });
    var identity = safeCreate('identity controller', namespace.createIdentityController, {
      smartIdentifier: smartIdentifier,
      ui: ui,
      store: store
    });
    var authMode = safeCreate('auth mode controller', namespace.createAuthModeController, {
      rootElement: rootElement
    });
    var login = safeCreate('login controller', namespace.createLoginController, {
      authRoot: rootElement.querySelector('[data-kp-auth-root]'),
      store: store,
      api: namespace.api,
      ui: ui
    });
    var contact = safeCreate('contact controller', namespace.createContactController, {
      contactRoot: contactRoot,
      store: store
    });
    var signup = safeCreate('signup controller', namespace.createSignupController, {
      contactRoot: contactRoot,
      store: store,
      api: namespace.api,
      contact: contact
    });
    var addresses = safeCreate('addresses controller', namespace.createAddressesController, {
      addressRoot: addressRoot,
      store: store,
      api: namespace.api
    });
    var settingsView = safeCreate('settings view controller', namespace.createSettingsViewController, {
      rootElement: rootElement,
      store: store
    });
    var wallet = safeCreate('wallet controller', namespace.createWalletController, {
      walletRoot: walletRoot,
      store: store,
      api: namespace.api
    });
    var hostedFields = safeCreate('hosted fields controller', namespace.createHostedFieldsController, {
      paymentRoot: paymentRoot,
      store: store
    });
    var payments = safeCreate('payments controller', namespace.createPaymentsController, {
      paymentRoot: paymentRoot,
      store: store,
      hostedFields: hostedFields,
      addresses: addresses,
      contact: contact,
      signup: signup,
      smartIdentifier: smartIdentifier
    });
    var checkoutBridge = safeCreate('checkout bridge controller', namespace.createCheckoutBridgeController, {
      store: store,
      paymentRoot: paymentRoot,
      hostedFields: hostedFields,
      addresses: addresses,
      contact: contact,
      signup: signup
    });

    rootElement.setAttribute('data-kp-legacy-booted', 'true');

    if (paymentBox) {
      paymentBox.classList.add('kp-legacy-checkout-host');
    }

    if (paymentMethodItem) {
      paymentMethodItem.classList.add('kp-legacy-checkout-item');
    }

    safeBind('summary controller', summary);
    safeBind('smart identifier controller', smartIdentifier);
    safeBind('identity controller', identity);
    safeBind('auth mode controller', authMode);
    safeBind('login controller', login);
    safeBind('contact controller', contact);
    safeBind('signup controller', signup);
    safeBind('addresses controller', addresses);
    safeBind('settings view controller', settingsView);
    safeBind('wallet controller', wallet);
    safeBind('payments controller', payments);
    safeBind('checkout bridge controller', checkoutBridge);

    if (store && typeof store.subscribe === 'function') {
      store.subscribe(function (state) {
        persistRuntimeState({
          step: state && state.step ? state.step : 'entry',
          contact: state && state.contact ? state.contact : null,
          selectedAddressId: state && state.selectedAddressId ? state.selectedAddressId : 0,
          selectedAddress: state && state.selectedAddress ? state.selectedAddress : null,
          manualAddress: state && state.manualAddress ? state.manualAddress : null,
          manualAddressAffectsCheckout: state && state.manualAddressAffectsCheckout !== false,
          paymentMode: state && state.paymentMode ? state.paymentMode : 'new',
          signupEmailVerified: !!(state && state.signupEmailVerified),
          signupVerifiedEmail: state && state.signupVerifiedEmail ? state.signupVerifiedEmail : '',
          signupOtpSent: !!(state && state.signupOtpSent)
        });
      });
    }
  }

  function boot() {
    var roots = document.querySelectorAll('.kp-legacy-checkout');
    var index;

    if (!roots.length) {
      releaseDocumentScrollLock();
      return;
    }

    releaseDocumentScrollLock();
    syncBodyActiveState(true);

    for (index = 0; index < roots.length; index += 1) {
      var rootElement = roots[index];

      if (rootElement.getAttribute('data-kp-legacy-booted') === 'true') {
        continue;
      }

      try {
        bootRoot(rootElement);
      } catch (error) {
        logControllerError('Failed to boot checkout shell.', error);
      }
    }
  }

  function scheduleBoot() {
    window.setTimeout(function () {
      boot();
    }, 0);
  }

  function bindCheckoutLifecycle() {
    var $ = window.jQuery;

    if (!$ || typeof $.fn !== 'object') {
      return;
    }

    $(document.body)
      .off('.kreplingLegacyCheckoutBoot')
      .on('updated_checkout.kreplingLegacyCheckoutBoot init_checkout.kreplingLegacyCheckoutBoot payment_method_selected.kreplingLegacyCheckoutBoot', function () {
        scheduleBoot();
      });
  }

  function bindCheckoutObserver() {
    if (typeof window.MutationObserver !== 'function' || document.body.getAttribute('data-kp-legacy-observer-bound') === 'true') {
      return;
    }

    document.body.setAttribute('data-kp-legacy-observer-bound', 'true');

    var observer = new window.MutationObserver(function (mutations) {
      var shouldBoot = false;

      Array.prototype.forEach.call(mutations || [], function (mutation) {
        Array.prototype.forEach.call(mutation.addedNodes || [], function (node) {
          if (shouldBoot || !node || node.nodeType !== 1) {
            return;
          }

          if (
            (typeof node.matches === 'function' && node.matches('.kp-legacy-checkout')) ||
            (typeof node.querySelector === 'function' && node.querySelector('.kp-legacy-checkout'))
          ) {
            shouldBoot = true;
          }
        });
      });

      if (shouldBoot) {
        scheduleBoot();
      }
    });

    observer.observe(document.body, {
      childList: true,
      subtree: true
    });
  }

  bindCheckoutLifecycle();
  bindCheckoutObserver();
  bindEphemeralPostPaymentReturnGuard();
  maybeForceReloadForStaleSavedCards();

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', function () {
      boot();
      bindCheckoutLifecycle();
      bindCheckoutObserver();
      maybeForceReloadForStaleSavedCards();
    });
  } else {
    boot();
    bindCheckoutLifecycle();
    bindCheckoutObserver();
  }
})(window, document);
