(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createLoginController(options) {
    var authRoot = options.authRoot;
    var store = options.store;
    var api = options.api;
    var ui = options.ui;
    var elements = {
      verifyPanel: authRoot ? authRoot.querySelector('[data-kp-auth-verify-panel]') : null,
      loginRoot: authRoot ? authRoot.querySelector('[data-kp-login-root]') : null,
      showLoginButton: authRoot ? authRoot.querySelector('[data-kp-auth-show-login]') : null,
      showVerifyButton: authRoot ? authRoot.querySelector('[data-kp-auth-show-verify]') : null,
      loginPanels: authRoot ? authRoot.querySelectorAll('[data-kp-login-panel]') : [],
      showPanelButtons: authRoot ? authRoot.querySelectorAll('[data-kp-login-show-panel]') : [],
      loginEmail: authRoot ? authRoot.querySelector('[data-kp-login-email]') : null,
      loginPassword: authRoot ? authRoot.querySelector('[data-kp-login-password]') : null,
      forgotEmail: authRoot ? authRoot.querySelector('[data-kp-forgot-email]') : null,
      loginSubmit: authRoot ? authRoot.querySelector('[data-kp-login-submit]') : null,
      forgotSubmit: authRoot ? authRoot.querySelector('[data-kp-forgot-submit]') : null,
      error: authRoot ? authRoot.querySelector('[data-kp-login-error]') : null,
      status: authRoot ? authRoot.querySelector('[data-kp-login-status]') : null
    };

    function getState() {
      return store && typeof store.getState === 'function' ? (store.getState() || {}) : {};
    }

    function valueOf(node) {
      return node ? String(node.value || '').trim() : '';
    }

    function setText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
      node.hidden = !text;
    }

    function showError(message) {
      setText(elements.status, '');
      setText(elements.error, message || 'Unable to sign in right now.');
    }

    function showStatus(message) {
      setText(elements.error, '');
      setText(elements.status, message || '');
    }

    function clearFeedback() {
      setText(elements.error, '');
      setText(elements.status, '');

      [
        elements.loginEmail,
        elements.loginPassword,
        elements.forgotEmail
      ].forEach(function (node) {
        if (node) {
          node.classList.remove('is-error');
        }
      });
    }

    function setBusy(node, isBusy) {
      if (!node) {
        return;
      }

      node.disabled = !!isBusy;
      node.classList.toggle('is-busy', !!isBusy);
      node.setAttribute('aria-busy', isBusy ? 'true' : 'false');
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

    function setAuthPanel(panelName) {
      var nextPanel = panelName === 'login' ? 'login' : 'verify';

      if (elements.verifyPanel) {
        elements.verifyPanel.hidden = nextPanel !== 'verify';
      }

      if (elements.loginRoot) {
        elements.loginRoot.hidden = nextPanel !== 'login';
      }

      if (nextPanel === 'login') {
        prefillEmailFromVerificationState();
        setLoginPanel('login');
      }

      if (store && typeof store.setState === 'function') {
        store.setState({
          authPanel: nextPanel
        });
      }
    }

    function setLoginPanel(panelName) {
      var nextPanel = panelName === 'forgot' ? 'forgot' : 'login';
      var email = valueOf(elements.loginEmail);
      var forgotEmail = valueOf(elements.forgotEmail);

      if (nextPanel === 'forgot' && !forgotEmail && email && elements.forgotEmail) {
        elements.forgotEmail.value = email;
      }

      if (nextPanel === 'login' && !email && forgotEmail && elements.loginEmail) {
        elements.loginEmail.value = forgotEmail;
      }

      Array.prototype.forEach.call(elements.loginPanels, function (panel) {
        panel.hidden = panel.getAttribute('data-kp-login-panel') !== nextPanel;
      });

      if (store && typeof store.setState === 'function') {
        store.setState({
          loginPanel: nextPanel
        });
      }

      window.setTimeout(function () {
        if (nextPanel === 'forgot' && elements.forgotEmail) {
          elements.forgotEmail.focus();
          return;
        }

        if (elements.loginEmail) {
          elements.loginEmail.focus();
        }
      }, 0);
    }

    function prefillEmailFromVerificationState() {
      var state = getState();
      var identifierPayload = state.identifierPayload || {};
      var contact = state.contact || {};
      var emailCandidate = '';

      if (isValidEmail(valueOf(elements.loginEmail))) {
        return;
      }

      if (identifierPayload.identifier_type === 'email' && isValidEmail(identifierPayload.normalized_identifier)) {
        emailCandidate = identifierPayload.normalized_identifier;
      } else if (contact.email && isValidEmail(contact.email)) {
        emailCandidate = contact.email;
      } else if (ui && ui.elements && ui.elements.identifierInput) {
        emailCandidate = valueOf(ui.elements.identifierInput).toLowerCase();
      }

      if (!isValidEmail(emailCandidate)) {
        return;
      }

      if (elements.loginEmail) {
        elements.loginEmail.value = emailCandidate;
      }

      if (elements.forgotEmail && !valueOf(elements.forgotEmail)) {
        elements.forgotEmail.value = emailCandidate;
      }
    }

    function handleLoginSubmit() {
      var email = valueOf(elements.loginEmail).toLowerCase();
      var password = valueOf(elements.loginPassword);
      var browserName = window.navigator && window.navigator.userAgent
        ? window.navigator.userAgent.slice(0, 180)
        : 'Unknown Browser';

      clearFeedback();

      if (!isValidEmail(email)) {
        if (elements.loginEmail) {
          elements.loginEmail.classList.add('is-error');
          elements.loginEmail.focus();
        }

        showError('Enter your valid email address');
        return;
      }

      if (!password) {
        if (elements.loginPassword) {
          elements.loginPassword.classList.add('is-error');
          elements.loginPassword.focus();
        }

        showError('Enter your password');
        return;
      }

      setBusy(elements.loginSubmit, true);
      showStatus('Signing you in…');

      api.request('user_login', {
        user_email: email,
        user_password: password,
        browser_name: browserName
      }).done(function (rawResponse) {
        var response = parseResponse(rawResponse);

        if (parseInt(response.status, 10) === 1) {
          showStatus(response.message || 'Signed in successfully. Reloading…');

          // Inside the drawer, re-render in place (showing the logged-in state)
          // instead of reloading the page, which would close the drawer.
          if (
            window.kreplingDrawer &&
            typeof window.kreplingDrawer.rerenderIfOpen === 'function' &&
            window.kreplingDrawer.rerenderIfOpen()
          ) {
            return;
          }

          window.setTimeout(function () {
            window.location.reload();
          }, 700);
          return;
        }

        showError(response.message || 'Unable to sign in right now.');
      }).fail(function () {
        showError('Unable to sign in right now.');
      }).always(function () {
        setBusy(elements.loginSubmit, false);
      });
    }

    function handleForgotSubmit() {
      var email = valueOf(elements.forgotEmail).toLowerCase();

      clearFeedback();

      if (!isValidEmail(email)) {
        if (elements.forgotEmail) {
          elements.forgotEmail.classList.add('is-error');
          elements.forgotEmail.focus();
        }

        showError('Enter your valid email address');
        return;
      }

      setBusy(elements.forgotSubmit, true);
      showStatus('Sending reset link…');

      api.request('forgotAccountPassword', {
        email: email
      }).done(function (rawResponse) {
        var response = parseResponse(rawResponse);
        var responseStatus = parseInt(response.status, 10);

        if (responseStatus === 200 || responseStatus === 1) {
          if (elements.loginEmail) {
            elements.loginEmail.value = email;
          }

          setLoginPanel('login');
          showStatus(response.message || 'Password reset email sent.');
          return;
        }

        showError(response.message || 'Unable to send forgot password email.');
      }).fail(function () {
        showError('Unable to send forgot password email.');
      }).always(function () {
        setBusy(elements.forgotSubmit, false);
      });
    }

    function bind() {
      var viewModel = getState().viewModel || {};
      var auth = viewModel.auth || {};

      if (!authRoot || auth.is_authenticated) {
        return;
      }

      if (elements.showLoginButton) {
        $(elements.showLoginButton)
          .off('.kreplingLegacyLogin')
          .on('click.kreplingLegacyLogin', function () {
            clearFeedback();
            setAuthPanel('login');
          });
      }

      if (elements.showVerifyButton) {
        $(elements.showVerifyButton)
          .off('.kreplingLegacyLogin')
          .on('click.kreplingLegacyLogin', function () {
            clearFeedback();
            setAuthPanel('verify');
          });
      }

      Array.prototype.forEach.call(elements.showPanelButtons, function (button) {
        $(button)
          .off('.kreplingLegacyLogin')
          .on('click.kreplingLegacyLogin', function () {
            clearFeedback();
            setLoginPanel(button.getAttribute('data-kp-login-show-panel'));
          });
      });

      if (elements.loginSubmit) {
        $(elements.loginSubmit)
          .off('.kreplingLegacyLogin')
          .on('click.kreplingLegacyLogin', function () {
            handleLoginSubmit();
          });
      }

      if (elements.forgotSubmit) {
        $(elements.forgotSubmit)
          .off('.kreplingLegacyLogin')
          .on('click.kreplingLegacyLogin', function () {
            handleForgotSubmit();
          });
      }

      if (elements.loginPassword) {
        $(elements.loginPassword)
          .off('.kreplingLegacyLogin')
          .on('keydown.kreplingLegacyLogin', function (event) {
            if (event.key === 'Enter') {
              event.preventDefault();
              handleLoginSubmit();
            }
          });
      }

      if (elements.forgotEmail) {
        $(elements.forgotEmail)
          .off('.kreplingLegacyLogin')
          .on('keydown.kreplingLegacyLogin', function (event) {
            if (event.key === 'Enter') {
              event.preventDefault();
              handleForgotSubmit();
            }
          });
      }

      [
        elements.loginEmail,
        elements.loginPassword,
        elements.forgotEmail
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        $(node)
          .off('.kreplingLegacyLogin')
          .on('input.kreplingLegacyLogin change.kreplingLegacyLogin', function () {
            node.classList.remove('is-error');
            clearFeedback();
          });
      });

      setAuthPanel('verify');
      setLoginPanel('login');
    }

    return {
      bind: bind,
      setAuthPanel: setAuthPanel
    };
  }

  namespace.createLoginController = createLoginController;
})(window, window.jQuery);
