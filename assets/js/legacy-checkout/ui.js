(function (window) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createUi(rootElement) {
    var elements = {
      identifierInput: rootElement.querySelector('[data-kp-identifier-input]'),
      identifierButton: rootElement.querySelector('[data-kp-identifier-submit]'),
      identifierError: rootElement.querySelector('[data-kp-identifier-error]'),
      identifierStatus: rootElement.querySelector('[data-kp-identifier-status]'),
      otpPanel: rootElement.querySelector('[data-kp-otp-panel]'),
      otpInput: rootElement.querySelector('[data-kp-otp-input]'),
      otpButton: rootElement.querySelector('[data-kp-otp-submit]'),
      otpResendButton: rootElement.querySelector('[data-kp-otp-resend]'),
      otpError: rootElement.querySelector('[data-kp-otp-error]'),
      verifiedPanel: rootElement.querySelector('[data-kp-verified-panel]')
    };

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
      if (elements.identifierInput) {
        elements.identifierInput.classList.add('is-error');
        elements.identifierInput.classList.remove('is-success');
      }

      setText(elements.identifierError, message);
      toggleHidden(elements.identifierError, !message);
    }

    function clearIdentifierError() {
      if (elements.identifierInput) {
        elements.identifierInput.classList.remove('is-error');
      }

      setText(elements.identifierError, '');
      toggleHidden(elements.identifierError, true);
    }

    function setIdentifierStatus(message) {
      if (elements.identifierInput && message) {
        elements.identifierInput.classList.add('is-success');
      }

      setText(elements.identifierStatus, message);
      toggleHidden(elements.identifierStatus, !message);
    }

    function clearIdentifierStatus() {
      if (elements.identifierInput) {
        elements.identifierInput.classList.remove('is-success');
      }

      setText(elements.identifierStatus, '');
      toggleHidden(elements.identifierStatus, true);
    }

    function showOtpPanel() {
      toggleHidden(elements.otpPanel, false);

      if (elements.otpInput) {
        window.setTimeout(function () {
          elements.otpInput.focus();
        }, 0);
      }
    }

    function hideOtpPanel() {
      toggleHidden(elements.otpPanel, true);
    }

    function showOtpError(message) {
      if (elements.otpInput) {
        elements.otpInput.classList.add('is-error');
      }

      setText(elements.otpError, message);
      toggleHidden(elements.otpError, !message);
    }

    function clearOtpError() {
      if (elements.otpInput) {
        elements.otpInput.classList.remove('is-error');
      }

      setText(elements.otpError, '');
      toggleHidden(elements.otpError, true);
    }

    function showVerified(message) {
      if (elements.verifiedPanel) {
        var paragraph = elements.verifiedPanel.querySelector('p');
        if (paragraph && message) {
          paragraph.textContent = message;
        }
      }

      toggleHidden(elements.verifiedPanel, false);
    }

    function hideVerified() {
      toggleHidden(elements.verifiedPanel, true);
    }

    function setBusy(node, busy) {
      if (!node) {
        return;
      }

      node.disabled = !!busy;
      node.setAttribute('aria-busy', busy ? 'true' : 'false');
      node.classList.toggle('is-busy', !!busy);
    }

    return {
      elements: elements,
      clearIdentifierError: clearIdentifierError,
      clearIdentifierStatus: clearIdentifierStatus,
      clearOtpError: clearOtpError,
      hideOtpPanel: hideOtpPanel,
      hideVerified: hideVerified,
      setBusy: setBusy,
      setIdentifierStatus: setIdentifierStatus,
      showIdentifierError: showIdentifierError,
      showOtpError: showOtpError,
      showOtpPanel: showOtpPanel,
      showVerified: showVerified
    };
  }

  namespace.createUi = createUi;
})(window);
