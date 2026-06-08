(function (window) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createSettingsViewController(options) {
    var rootElement = options.rootElement;
    var shellScroller = rootElement ? rootElement.querySelector('.kp-legacy-checkout__shell') : null;
    var checkoutView = rootElement ? rootElement.querySelector('[data-kp-checkout-view]') : null;
    var settingsView = rootElement ? rootElement.querySelector('[data-kp-settings-view]') : null;
    var settingsPages = rootElement ? rootElement.querySelectorAll('[data-kp-settings-page]') : [];

    function hasSettingsView() {
      return !!(rootElement && checkoutView && settingsView);
    }

    function resetScroller(node) {
      if (!node) {
        return;
      }

      node.scrollTop = 0;
    }

    function toggleHidden(node, hidden) {
      if (!node) {
        return;
      }

      node.hidden = !!hidden;
    }

    function setActiveView(viewName) {
      if (!rootElement) {
        return;
      }

      rootElement.setAttribute('data-kp-active-view', viewName === 'settings' ? 'settings' : 'checkout');
    }

    function setSettingsPage(pageName) {
      if (!rootElement) {
        return;
      }

      rootElement.setAttribute('data-kp-settings-page', pageName || 'home');

      Array.prototype.forEach.call(settingsPages || [], function (page) {
        toggleHidden(page, page.getAttribute('data-kp-settings-page') !== (pageName || 'home'));
      });
    }

    function openSettings(event) {
      if (!hasSettingsView()) {
        return;
      }

      if (event) {
        event.preventDefault();
      }

      setSettingsPage('home');
      setActiveView('settings');
      toggleHidden(checkoutView, true);
      toggleHidden(settingsView, false);
      resetScroller(settingsView);
      resetScroller(shellScroller || settingsView);
    }

    function closeSettings(event) {
      if (!hasSettingsView()) {
        return;
      }

      if (event) {
        event.preventDefault();
      }

      setSettingsPage('home');
      setActiveView('checkout');
      toggleHidden(settingsView, true);
      toggleHidden(checkoutView, false);
      resetScroller(checkoutView);
      resetScroller(shellScroller || checkoutView || rootElement);
    }

    function showHomePage(event) {
      if (!hasSettingsView()) {
        return;
      }

      if (event) {
        event.preventDefault();
      }

      setSettingsPage('home');
      resetScroller(settingsView);
      resetScroller(shellScroller || settingsView);
    }

    function showTargetPage(button, event) {
      var pageName = button ? button.getAttribute('data-kp-settings-target') : '';

      if (!hasSettingsView() || !pageName) {
        return;
      }

      if (event) {
        event.preventDefault();
      }

      setSettingsPage(pageName);
      setActiveView('settings');
      resetScroller(settingsView);
      resetScroller(shellScroller || settingsView);
    }

    function handleClick(event) {
      var openButton;
      var closeButton;
      var homeButton;
      var panelButton;

      if (!rootElement) {
        return;
      }

      openButton = event.target.closest('[data-kp-open-settings]');
      if (openButton && rootElement.contains(openButton)) {
        openSettings(event);
        return;
      }

      closeButton = event.target.closest('[data-kp-close-settings]');
      if (closeButton && rootElement.contains(closeButton)) {
        closeSettings(event);
        return;
      }

      homeButton = event.target.closest('[data-kp-settings-home]');
      if (homeButton && rootElement.contains(homeButton)) {
        showHomePage(event);
        return;
      }

      panelButton = event.target.closest('[data-kp-settings-target]');
      if (panelButton && rootElement.contains(panelButton)) {
        showTargetPage(panelButton, event);
      }
    }

    function bind() {
      if (!hasSettingsView()) {
        return;
      }

      if (rootElement.getAttribute('data-kp-settings-bound') === 'true') {
        return;
      }

      rootElement.setAttribute('data-kp-settings-bound', 'true');
      setActiveView('checkout');
      setSettingsPage('home');
      toggleHidden(checkoutView, false);
      toggleHidden(settingsView, true);
      rootElement.addEventListener('click', handleClick);
    }

    return {
      bind: bind,
      close: closeSettings,
      open: openSettings
    };
  }

  namespace.createSettingsViewController = createSettingsViewController;
})(window);
