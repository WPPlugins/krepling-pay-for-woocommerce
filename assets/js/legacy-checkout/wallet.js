(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};
  var PASSWORD_PATTERN = /^(?=.*\d)(?=.*[a-z])(?=.*[!@#$%&*]).{6,}$/;

  function createWalletController(options) {
    var walletRoot = options.walletRoot;
    var api = options.api || namespace.api;
    var store = options.store;
    var pendingPhoneChange = null;
    var pendingEmailChange = null;
    var elements = {
      passwordError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-password-error]') : null,
      passwordStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-password-status]') : null,
      oldPassword: walletRoot ? walletRoot.querySelector('[data-kp-wallet-old-password]') : null,
      newPassword: walletRoot ? walletRoot.querySelector('[data-kp-wallet-new-password]') : null,
      confirmPassword: walletRoot ? walletRoot.querySelector('[data-kp-wallet-confirm-password]') : null,
      passwordSubmit: walletRoot ? walletRoot.querySelector('[data-kp-wallet-password-submit]') : null,
      forgotPassword: walletRoot ? walletRoot.querySelector('[data-kp-wallet-forgot-password]') : null,
      loginAlertsStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-login-alerts-status]') : null,
      loginAlertsError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-login-alerts-error]') : null,
      smsAlerts: walletRoot ? walletRoot.querySelector('[data-kp-wallet-sms-alerts]') : null,
      savePayment: walletRoot ? walletRoot.querySelector('[data-kp-wallet-save-payment]') : null,
      preferencesStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-preferences-status]') : null,
      preferencesError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-preferences-error]') : null,
      methodStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-method-status]') : null,
      methodError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-method-error]') : null,
      defaultButtons: walletRoot ? walletRoot.querySelectorAll('[data-kp-wallet-set-default]') : [],
      resendPhoneButton: walletRoot ? walletRoot.querySelector('[data-kp-wallet-resend-phone]') : null,
      changePhoneToggle: walletRoot ? walletRoot.querySelector('[data-kp-wallet-change-phone-toggle]') : null,
      phonePanel: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-panel]') : null,
      phoneError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-error]') : null,
      phoneStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-status]') : null,
      phoneCountryCode: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-country-code]') : null,
      phoneNumber: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-number]') : null,
      phoneSubmit: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-submit]') : null,
      phoneCancel: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-cancel]') : null,
      phoneOtpPanel: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-otp-panel]') : null,
      phoneTarget: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-target]') : null,
      phoneOtp: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-otp]') : null,
      phoneVerify: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-verify]') : null,
      phoneOtpResend: walletRoot ? walletRoot.querySelector('[data-kp-wallet-phone-resend]') : null,
      changeEmailToggle: walletRoot ? walletRoot.querySelector('[data-kp-wallet-change-email-toggle]') : null,
      emailPanel: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-panel]') : null,
      emailError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-error]') : null,
      emailStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-status]') : null,
      emailAddress: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-address]') : null,
      emailSubmit: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-submit]') : null,
      emailCancel: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-cancel]') : null,
      emailOtpPanel: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-otp-panel]') : null,
      emailTarget: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-target]') : null,
      emailOtp: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-otp]') : null,
      emailVerify: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-verify]') : null,
      emailOtpResend: walletRoot ? walletRoot.querySelector('[data-kp-wallet-email-resend]') : null,
      sessionsStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-sessions-status]') : null,
      sessionsError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-sessions-error]') : null,
      sessionList: walletRoot ? walletRoot.querySelector('[data-kp-wallet-session-list]') : null,
      sessionEmpty: walletRoot ? walletRoot.querySelector('[data-kp-wallet-session-empty]') : null,
      sessionSelectAll: walletRoot ? walletRoot.querySelector('[data-kp-wallet-session-select-all]') : null,
      sessionLogout: walletRoot ? walletRoot.querySelector('[data-kp-wallet-session-logout]') : null,
      logoutButton: walletRoot ? walletRoot.querySelector('[data-kp-wallet-logout]') : null,
      logoutStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-logout-status]') : null,
      logoutError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-logout-error]') : null,
      reviewStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-review-status]') : null,
      reviewError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-review-error]') : null,
      reviewRefresh: walletRoot ? walletRoot.querySelector('[data-kp-wallet-review-refresh]') : null,
      reviewList: walletRoot ? walletRoot.querySelector('[data-kp-wallet-review-list]') : null,
      reviewEmpty: walletRoot ? walletRoot.querySelector('[data-kp-wallet-review-empty]') : null,
      dangerStatus: walletRoot ? walletRoot.querySelector('[data-kp-wallet-danger-status]') : null,
      dangerError: walletRoot ? walletRoot.querySelector('[data-kp-wallet-danger-error]') : null,
      deleteAccount: walletRoot ? walletRoot.querySelector('[data-kp-wallet-delete-account]') : null
    };

    function setText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
      node.hidden = !text;
    }

    function escapeHtml(value) {
      return String(value || '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
    }

    function valueOf(node) {
      return node ? String(node.value || '').trim() : '';
    }

    function getViewModel() {
      var state = store && typeof store.getState === 'function' ? store.getState() : {};
      return state && state.viewModel ? state.viewModel : {};
    }

    function getRawViewModel() {
      var checkoutRoot = walletRoot ? walletRoot.closest('.kp-legacy-checkout') : null;
      var viewModelNode;

      if (!checkoutRoot) {
        return {};
      }

      viewModelNode = checkoutRoot.querySelector('[data-kp-view-model]');

      if (!viewModelNode) {
        return {};
      }

      try {
        return JSON.parse(viewModelNode.textContent || '{}');
      } catch (error) {
        return {};
      }
    }

    function getAccount() {
      return getViewModel().account || {};
    }

    function getWallet() {
      return getViewModel().wallet || {};
    }

    function normalizeIdentifier(value) {
      var normalized = String(value || '').trim();

      return normalized && normalized !== '0' ? normalized : '';
    }

    function firstAvailableIdentifier() {
      var index = 0;

      for (index = 0; index < arguments.length; index += 1) {
        var identifier = normalizeIdentifier(arguments[index]);

        if (identifier) {
          return identifier;
        }
      }

      return '';
    }

    function getUserEmail() {
      var wallet = getWallet();
      var account = getAccount();
      var auth = getViewModel().auth || {};

      return String(wallet.email || account.email || auth.login_email || '').trim();
    }

    function getUserId() {
      return Number(getAccount().user_id || 0);
    }

    function getAccountIdentifier() {
      var viewModel = getViewModel();
      var rawViewModel = getRawViewModel();
      var account = viewModel.account || {};
      var wallet = viewModel.wallet || {};
      var auth = viewModel.auth || {};
      var rawAccount = rawViewModel.account || {};
      var rawWallet = rawViewModel.wallet || {};
      var rawAuth = rawViewModel.auth || {};

      return firstAvailableIdentifier(
        account.effective_account_id,
        account.native_user_id,
        account.user_id,
        account.session_user_id,
        account.customer_id,
        wallet.effective_account_id,
        wallet.native_user_id,
        wallet.user_id,
        wallet.session_user_id,
        wallet.customer_id,
        auth.effective_account_id,
        auth.native_user_id,
        auth.user_id,
        auth.customer_id,
        rawAccount.effective_account_id,
        rawAccount.native_user_id,
        rawAccount.user_id,
        rawAccount.session_user_id,
        rawAccount.customer_id,
        rawWallet.effective_account_id,
        rawWallet.native_user_id,
        rawWallet.user_id,
        rawWallet.session_user_id,
        rawWallet.customer_id,
        rawAuth.effective_account_id,
        rawAuth.native_user_id,
        rawAuth.user_id,
        rawAuth.customer_id
      );
    }

    function normalizeDigits(value) {
      return String(value || '').replace(/\D/g, '');
    }

    function isValidEmail(value) {
      return /^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(String(value || '').trim().toLowerCase());
    }

    function isValidCountryCode(value) {
      return /^\+\d{1,4}$/.test(String(value || '').trim());
    }

    function isValidPhoneNumber(value) {
      return /^\d{6,14}$/.test(normalizeDigits(value));
    }

    function isValidOtp(value) {
      return /^\d{6}$/.test(normalizeDigits(value));
    }

    function clearFieldErrors() {
      [
        elements.oldPassword,
        elements.newPassword,
        elements.confirmPassword
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        node.classList.remove('is-error');
      });
    }

    function markField(node) {
      if (!node) {
        return;
      }

      node.classList.add('is-error');
    }

    function clearPasswordFeedback() {
      setText(elements.passwordError, '');
      setText(elements.passwordStatus, '');
      clearFieldErrors();
    }

    function clearLoginAlertsFeedback() {
      setText(elements.loginAlertsError, '');
      setText(elements.loginAlertsStatus, '');
    }

    function clearLogoutFeedback() {
      setText(elements.logoutError, '');
      setText(elements.logoutStatus, '');
    }

    function clearPreferencesFeedback() {
      setText(elements.preferencesError, '');
      setText(elements.preferencesStatus, '');
    }

    function clearMethodFeedback() {
      setText(elements.methodError, '');
      setText(elements.methodStatus, '');
    }

    function clearPhoneChangeFeedback() {
      setText(elements.phoneError, '');
      setText(elements.phoneStatus, '');

      [
        elements.phoneCountryCode,
        elements.phoneNumber,
        elements.phoneOtp
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        node.classList.remove('is-error');
      });
    }

    function clearEmailChangeFeedback() {
      setText(elements.emailError, '');
      setText(elements.emailStatus, '');

      [
        elements.emailAddress,
        elements.emailOtp
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        node.classList.remove('is-error');
      });
    }

    function clearSessionsFeedback() {
      setText(elements.sessionsError, '');
      setText(elements.sessionsStatus, '');
    }

    function clearReviewFeedback() {
      setText(elements.reviewError, '');
      setText(elements.reviewStatus, '');
    }

    function clearDangerFeedback() {
      setText(elements.dangerError, '');
      setText(elements.dangerStatus, '');
    }

    function setButtonBusy(node, busy, busyLabel, idleLabel) {
      if (!node) {
        return;
      }

      if (!node.getAttribute('data-kp-idle-label')) {
        node.setAttribute('data-kp-idle-label', idleLabel || node.textContent || '');
      }

      node.disabled = !!busy;
      node.setAttribute('aria-busy', busy ? 'true' : 'false');
      node.classList.toggle('is-busy', !!busy);
      node.textContent = busy
        ? (busyLabel || 'Please wait...')
        : (idleLabel || node.getAttribute('data-kp-idle-label') || '');
    }

    function togglePhonePanel(visible) {
      if (elements.phonePanel) {
        elements.phonePanel.hidden = !visible;
      }

      if (!visible && elements.phoneOtpPanel) {
        elements.phoneOtpPanel.hidden = true;
      }
    }

    function toggleEmailPanel(visible) {
      if (elements.emailPanel) {
        elements.emailPanel.hidden = !visible;
      }

      if (!visible && elements.emailOtpPanel) {
        elements.emailOtpPanel.hidden = true;
      }
    }

    function resetPhoneChangeFlow() {
      pendingPhoneChange = null;
      clearPhoneChangeFeedback();
      togglePhonePanel(false);

      if (elements.phoneNumber) {
        elements.phoneNumber.value = '';
      }

      if (elements.phoneOtp) {
        elements.phoneOtp.value = '';
      }

      if (elements.phoneTarget) {
        elements.phoneTarget.textContent = '';
      }
    }

    function resetEmailChangeFlow() {
      pendingEmailChange = null;
      clearEmailChangeFeedback();
      toggleEmailPanel(false);

      if (elements.emailAddress) {
        elements.emailAddress.value = '';
      }

      if (elements.emailOtp) {
        elements.emailOtp.value = '';
      }

      if (elements.emailTarget) {
        elements.emailTarget.textContent = '';
      }
    }

    function resetPasswordFields() {
      [
        elements.oldPassword,
        elements.newPassword,
        elements.confirmPassword
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        node.value = '';
        node.classList.remove('is-error');
      });
    }

    function validatePasswordForm() {
      var oldPassword = valueOf(elements.oldPassword);
      var newPassword = valueOf(elements.newPassword);
      var confirmPassword = valueOf(elements.confirmPassword);

      clearPasswordFeedback();

      if (!oldPassword) {
        markField(elements.oldPassword);
        return 'Enter your old password';
      }

      if (!newPassword) {
        markField(elements.newPassword);
        return 'Enter a new password';
      }

      if (!PASSWORD_PATTERN.test(newPassword)) {
        markField(elements.newPassword);
        return 'Password contains atleast 6 characters, which have special character(!@#$%&*) and alphanumeric.';
      }

      if (newPassword !== confirmPassword) {
        markField(elements.confirmPassword);
        return "The new and confirmation password doesn't match";
      }

      return '';
    }

    function normalizeDevices(devices) {
      if (!Array.isArray(devices)) {
        devices = devices ? [devices] : [];
      }

      return devices
        .map(function (device) {
          if (!device) {
            return null;
          }

          var id = Number(device.id || 0);
          if (id < 1) {
            return null;
          }

          return {
            id: id,
            device_name: String(device.device_name || device.deviceName || '').trim(),
            location: String(device.location || '').trim(),
            time: String(device.time || '').trim()
          };
        })
        .filter(Boolean);
    }

    function renderReviewDevices(devices) {
      var normalizedDevices = normalizeDevices(devices);

      if (elements.reviewList) {
        elements.reviewList.innerHTML = normalizedDevices
          .map(function (device) {
            var meta = [device.location, device.time].filter(Boolean).join(' • ');

            return '' +
              '<article class="kp-legacy-checkout__wallet-review-item" data-kp-wallet-device-id="' + escapeHtml(device.id) + '">' +
                '<div class="kp-legacy-checkout__wallet-review-copy">' +
                  '<strong>' + escapeHtml(device.device_name || 'Unknown device') + '</strong>' +
                  '<span>' + escapeHtml(meta) + '</span>' +
                '</div>' +
                '<div class="kp-legacy-checkout__wallet-inline-actions">' +
                  '<button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-wallet-device-action="logout" data-kp-wallet-device-id="' + escapeHtml(device.id) + '">This Wasn’t Me</button>' +
                  '<button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-wallet-device-action="trust" data-kp-wallet-device-id="' + escapeHtml(device.id) + '">This Was Me</button>' +
                '</div>' +
              '</article>';
          })
          .join('');
      }

      if (elements.reviewEmpty) {
        elements.reviewEmpty.hidden = normalizedDevices.length > 0;
      }

      if (store && typeof store.setState === 'function') {
        store.setState({
          walletReviewDevices: normalizedDevices
        });
      }

      renderSessionDevices(normalizedDevices);
    }

    function renderSessionDevices(devices) {
      var normalizedDevices = normalizeDevices(devices);

      if (elements.sessionList) {
        elements.sessionList.innerHTML = normalizedDevices
          .map(function (device) {
            var meta = [device.location, device.time].filter(Boolean).join(' • ');

            return '' +
              '<article class="kp-legacy-checkout__wallet-session-item" data-kp-wallet-device-id="' + escapeHtml(device.id) + '">' +
                '<div class="kp-legacy-checkout__wallet-review-copy">' +
                  '<strong>' + escapeHtml(device.device_name || 'Unknown device') + '</strong>' +
                  '<span>' + escapeHtml(meta) + '</span>' +
                '</div>' +
                '<label class="kp-legacy-checkout__wallet-session-check">' +
                  '<input type="checkbox" value="' + escapeHtml(device.id) + '" data-kp-wallet-session-checkbox>' +
                  '<span>Select</span>' +
                '</label>' +
              '</article>';
          })
          .join('');
      }

      if (elements.sessionEmpty) {
        elements.sessionEmpty.hidden = normalizedDevices.length > 0;
      }

      updateSessionSelectionState();
    }

    function selectedSessionDeviceIds() {
      if (!elements.sessionList) {
        return [];
      }

      return Array.prototype.slice.call(
        elements.sessionList.querySelectorAll('[data-kp-wallet-session-checkbox]:checked')
      ).map(function (node) {
        return Number(node.value || 0);
      }).filter(function (id) {
        return id > 0;
      });
    }

    function updateSessionSelectionState() {
      var checkboxes = elements.sessionList
        ? Array.prototype.slice.call(elements.sessionList.querySelectorAll('[data-kp-wallet-session-checkbox]'))
        : [];
      var selectedCount = selectedSessionDeviceIds().length;
      var allSelected = checkboxes.length > 0 && selectedCount === checkboxes.length;

      if (elements.sessionSelectAll) {
        elements.sessionSelectAll.textContent = allSelected ? 'Unselect all' : 'Select all';
        elements.sessionSelectAll.disabled = checkboxes.length === 0;
      }

      if (elements.sessionLogout) {
        elements.sessionLogout.disabled = selectedCount === 0;
      }
    }

    function reloadPage() {
      if (window.sessionStorage && typeof window.sessionStorage.clear === 'function') {
        window.sessionStorage.clear();
      }

      window.setTimeout(function () {
        window.location.reload();
      }, 1500);
    }

    function handlePasswordSubmit(event) {
      var message = validatePasswordForm();

      if (event) {
        event.preventDefault();
      }

      if (message) {
        setText(elements.passwordError, message);
        return;
      }

      setButtonBusy(elements.passwordSubmit, true, 'Please wait...');

      api.request('change_user_password', {
        OldPassword: valueOf(elements.oldPassword),
        NewPassword: valueOf(elements.newPassword),
        ReNewPassword: valueOf(elements.confirmPassword)
      })
        .done(function (response) {
          if (response && Number(response.status) === 1) {
            setText(elements.passwordStatus, response.message || 'Password updated. Signing out...');
            resetPasswordFields();
            reloadPage();
            return;
          }

          setText(elements.passwordError, response && response.message ? response.message : 'Unable to change password.');
        })
        .fail(function () {
          setText(elements.passwordError, 'Unable to change password.');
        })
        .always(function () {
          setButtonBusy(elements.passwordSubmit, false);
        });
    }

    function handleForgotPassword(event) {
      var email = getUserEmail();

      if (event) {
        event.preventDefault();
      }

      clearPasswordFeedback();

      if (!email) {
        setText(elements.passwordError, 'Enter your valid email address then click on forgot password link');
        return;
      }

      setButtonBusy(elements.forgotPassword, true, 'Please wait...');

      api.request('forgotAccountPassword', {
        email: email
      })
        .done(function (response) {
          if (response && Number(response.status) === 200) {
            setText(elements.passwordStatus, response.message || 'Password reset email sent. Signing out...');
            reloadPage();
            return;
          }

          setText(elements.passwordError, response && response.message ? response.message : 'Unable to send forgot password email.');
        })
        .fail(function () {
          setText(elements.passwordError, 'Unable to send forgot password email.');
        })
        .always(function () {
          setButtonBusy(elements.forgotPassword, false);
        });
    }

    function handleSmsAlertsChange() {
      var isChecked = !!(elements.smsAlerts && elements.smsAlerts.checked);

      clearLoginAlertsFeedback();

      if (!elements.smsAlerts) {
        return;
      }

      elements.smsAlerts.disabled = true;

      api.request('smsLoginAlerts', {
        login_alert_status: isChecked
      })
        .done(function (response) {
          if (response && Number(response.status) === 200) {
            setText(elements.loginAlertsStatus, response.message || 'Login alert preference updated.');
            return;
          }

          elements.smsAlerts.checked = !isChecked;
          setText(elements.loginAlertsError, response && response.message ? response.message : 'Unable to update login alert preference.');
        })
        .fail(function () {
          elements.smsAlerts.checked = !isChecked;
          setText(elements.loginAlertsError, 'Unable to update login alert preference.');
        })
        .always(function () {
          elements.smsAlerts.disabled = false;
        });
    }

    function handleSavePaymentToggle() {
      var isChecked = !!(elements.savePayment && elements.savePayment.checked);

      clearPreferencesFeedback();

      if (!elements.savePayment) {
        return;
      }

      elements.savePayment.disabled = true;

      api.request('manageEnableFastKrepling', {
        kreplingFast: isChecked
      })
        .done(function (response) {
          var statusCode = response ? Number(response.status) : NaN;

          if (statusCode === 1 || statusCode === 0) {
            setText(elements.preferencesStatus, response.message || 'Checkout preference updated.');
            return;
          }

          elements.savePayment.checked = !isChecked;
          setText(elements.preferencesError, response && response.message ? response.message : 'Unable to update the save-payment preference.');
        })
        .fail(function () {
          elements.savePayment.checked = !isChecked;
          setText(elements.preferencesError, 'Unable to update the save-payment preference.');
        })
        .always(function () {
          elements.savePayment.disabled = false;
        });
    }

    function handleSetDefault(event) {
      var button = event.currentTarget;

      event.preventDefault();
      clearMethodFeedback();
      setButtonBusy(button, true, 'Please wait...');

      api.request('setDefaultAction', {})
        .done(function (response) {
          if (response && Number(response.status) === 200) {
            setText(elements.methodStatus, response.message || 'Default verification method updated.');
            reloadPage();
            return;
          }

          setText(elements.methodError, response && response.message ? response.message : 'Unable to update the default verification method.');
        })
        .fail(function () {
          setText(elements.methodError, 'Unable to update the default verification method.');
        })
        .always(function () {
          setButtonBusy(button, false);
        });
    }

    function handleResendPhoneVerification(event) {
      event.preventDefault();
      clearMethodFeedback();
      setButtonBusy(elements.resendPhoneButton, true, 'Please wait...');

      api.request('resend_smsOtp_action', {})
        .done(function (response) {
          if (response && Number(response.status) === 2) {
            setText(
              elements.methodStatus,
              response.resendOtpData
                ? (response.message || 'Verification code sent.') + ' ' + response.resendOtpData
                : (response.message || 'Verification code sent.')
            );
            return;
          }

          setText(elements.methodError, response && response.message ? response.message : 'Unable to resend OTP.');
        })
        .fail(function () {
          setText(elements.methodError, 'Unable to resend OTP.');
        })
        .always(function () {
          setButtonBusy(elements.resendPhoneButton, false);
        });
    }

    function handlePhoneChangeToggle(event) {
      if (event) {
        event.preventDefault();
      }

      clearMethodFeedback();
      resetEmailChangeFlow();
      clearPhoneChangeFeedback();
      togglePhonePanel(true);

      if (elements.phoneCountryCode && !valueOf(elements.phoneCountryCode)) {
        elements.phoneCountryCode.value = String(getWallet().phone_country_code || '').trim();
      }

      if (elements.phoneNumber) {
        window.setTimeout(function () {
          elements.phoneNumber.focus();
        }, 0);
      }
    }

    function handlePhoneChangeCancel(event) {
      if (event) {
        event.preventDefault();
      }

      resetPhoneChangeFlow();
    }

    function validatePhoneChangePayload() {
      var countryCode = String(valueOf(elements.phoneCountryCode) || '').trim();
      var phoneNumber = normalizeDigits(valueOf(elements.phoneNumber));

      clearPhoneChangeFeedback();

      if (!isValidCountryCode(countryCode)) {
        if (elements.phoneCountryCode) {
          elements.phoneCountryCode.classList.add('is-error');
        }

        return {
          valid: false,
          message: 'Enter your country code'
        };
      }

      if (!isValidPhoneNumber(phoneNumber)) {
        if (elements.phoneNumber) {
          elements.phoneNumber.classList.add('is-error');
        }

        return {
          valid: false,
          message: 'Enter your phone number'
        };
      }

      return {
        valid: true,
        payload: {
          countryCode: countryCode,
          phone: phoneNumber
        }
      };
    }

    function requestPhoneChange(payload, button, buttonLabel) {
      setButtonBusy(button, true, 'Please wait...', buttonLabel);

      api.request('changePhoneNumber', payload)
        .done(function (response) {
          var targetLabel = [payload.countryCode, payload.phone].filter(Boolean).join(' ');

          if (response && Number(response.status) === 1) {
            pendingPhoneChange = {
              countryCode: payload.countryCode,
              phone: payload.phone
            };

            if (elements.phoneTarget) {
              elements.phoneTarget.textContent = targetLabel;
            }

            if (elements.phoneOtpPanel) {
              elements.phoneOtpPanel.hidden = false;
            }

            setText(elements.phoneStatus, response.message || 'Verification code sent.');

            if (elements.phoneOtp) {
              elements.phoneOtp.value = '';
              window.setTimeout(function () {
                elements.phoneOtp.focus();
              }, 0);
            }

            return;
          }

          setText(elements.phoneError, response && response.message ? response.message : 'Unable to send phone verification code.');
        })
        .fail(function () {
          setText(elements.phoneError, 'Unable to send phone verification code.');
        })
        .always(function () {
          setButtonBusy(button, false, 'Please wait...', buttonLabel);
        });
    }

    function handlePhoneChangeSubmit(event) {
      var validation = validatePhoneChangePayload();

      if (event) {
        event.preventDefault();
      }

      if (!validation.valid) {
        setText(elements.phoneError, validation.message);
        return;
      }

      requestPhoneChange(validation.payload, elements.phoneSubmit, 'Continue');
    }

    function handlePhoneOtpVerify(event) {
      var otp = normalizeDigits(valueOf(elements.phoneOtp));

      if (event) {
        event.preventDefault();
      }

      clearPhoneChangeFeedback();

      if (!pendingPhoneChange) {
        setText(elements.phoneError, 'Request a verification code first.');
        return;
      }

      if (!isValidOtp(otp)) {
        if (elements.phoneOtp) {
          elements.phoneOtp.classList.add('is-error');
        }

        setText(elements.phoneError, 'Enter 6-digit code');
        return;
      }

      setButtonBusy(elements.phoneVerify, true, 'Please wait...', 'Verify phone');

      api.request('verifyOtpPhoneNumber', {
        otp: otp,
        phone: pendingPhoneChange.phone,
        countryCode: pendingPhoneChange.countryCode
      })
        .done(function (response) {
          if (response && Number(response.status) === 1) {
            setText(elements.phoneStatus, response.message || 'Phone number verified.');
            reloadPage();
            return;
          }

          setText(elements.phoneError, response && response.message ? response.message : 'Phone verification failed.');
        })
        .fail(function () {
          setText(elements.phoneError, 'Phone verification failed.');
        })
        .always(function () {
          setButtonBusy(elements.phoneVerify, false, 'Please wait...', 'Verify phone');
        });
    }

    function handlePhoneOtpResend(event) {
      if (event) {
        event.preventDefault();
      }

      clearPhoneChangeFeedback();

      if (!pendingPhoneChange) {
        setText(elements.phoneError, 'Request a verification code first.');
        return;
      }

      requestPhoneChange(pendingPhoneChange, elements.phoneOtpResend, 'Send code again');
    }

    function handleEmailChangeToggle(event) {
      if (event) {
        event.preventDefault();
      }

      clearMethodFeedback();
      resetPhoneChangeFlow();
      clearEmailChangeFeedback();
      toggleEmailPanel(true);

      if (elements.emailAddress) {
        window.setTimeout(function () {
          elements.emailAddress.focus();
        }, 0);
      }
    }

    function handleEmailChangeCancel(event) {
      if (event) {
        event.preventDefault();
      }

      resetEmailChangeFlow();
    }

    function validateEmailChangePayload() {
      var email = String(valueOf(elements.emailAddress) || '').trim();

      clearEmailChangeFeedback();

      if (!isValidEmail(email)) {
        if (elements.emailAddress) {
          elements.emailAddress.classList.add('is-error');
        }

        return {
          valid: false,
          message: 'Enter your valid email address'
        };
      }

      return {
        valid: true,
        payload: {
          email: email
        }
      };
    }

    function requestEmailChange(payload, button, buttonLabel) {
      setButtonBusy(button, true, 'Please wait...', buttonLabel);

      api.request('changeEmailAddress', payload)
        .done(function (response) {
          if (response && Number(response.status) === 1) {
            pendingEmailChange = {
              email: payload.email
            };

            if (elements.emailTarget) {
              elements.emailTarget.textContent = payload.email;
            }

            if (elements.emailOtpPanel) {
              elements.emailOtpPanel.hidden = false;
            }

            setText(elements.emailStatus, response.message || 'Verification code sent.');

            if (elements.emailOtp) {
              elements.emailOtp.value = '';
              window.setTimeout(function () {
                elements.emailOtp.focus();
              }, 0);
            }

            return;
          }

          setText(elements.emailError, response && response.message ? response.message : 'Unable to send email verification code.');
        })
        .fail(function () {
          setText(elements.emailError, 'Unable to send email verification code.');
        })
        .always(function () {
          setButtonBusy(button, false, 'Please wait...', buttonLabel);
        });
    }

    function handleEmailChangeSubmit(event) {
      var validation = validateEmailChangePayload();

      if (event) {
        event.preventDefault();
      }

      if (!validation.valid) {
        setText(elements.emailError, validation.message);
        return;
      }

      requestEmailChange(validation.payload, elements.emailSubmit, 'Continue');
    }

    function handleEmailOtpVerify(event) {
      var otp = normalizeDigits(valueOf(elements.emailOtp));

      if (event) {
        event.preventDefault();
      }

      clearEmailChangeFeedback();

      if (!pendingEmailChange) {
        setText(elements.emailError, 'Request a verification code first.');
        return;
      }

      if (!isValidOtp(otp)) {
        if (elements.emailOtp) {
          elements.emailOtp.classList.add('is-error');
        }

        setText(elements.emailError, 'Enter 6-digit code');
        return;
      }

      setButtonBusy(elements.emailVerify, true, 'Please wait...', 'Verify email');

      api.request('verifyOtpEmailAddress', {
        otp: otp,
        email: pendingEmailChange.email
      })
        .done(function (response) {
          if (response && Number(response.status) === 1) {
            setText(elements.emailStatus, response.message || 'Email verified.');
            reloadPage();
            return;
          }

          setText(elements.emailError, response && response.message ? response.message : 'Email verification failed.');
        })
        .fail(function () {
          setText(elements.emailError, 'Email verification failed.');
        })
        .always(function () {
          setButtonBusy(elements.emailVerify, false, 'Please wait...', 'Verify email');
        });
    }

    function handleEmailOtpResend(event) {
      if (event) {
        event.preventDefault();
      }

      clearEmailChangeFeedback();

      if (!pendingEmailChange) {
        setText(elements.emailError, 'Request a verification code first.');
        return;
      }

      requestEmailChange(pendingEmailChange, elements.emailOtpResend, 'Send code again');
    }

    function handleSessionCheckboxChange() {
      clearSessionsFeedback();
      updateSessionSelectionState();
    }

    function handleSessionSelectAll(event) {
      var checkboxes;
      var shouldSelect;

      if (event) {
        event.preventDefault();
      }

      if (!elements.sessionList) {
        return;
      }

      clearSessionsFeedback();
      checkboxes = Array.prototype.slice.call(elements.sessionList.querySelectorAll('[data-kp-wallet-session-checkbox]'));
      shouldSelect = selectedSessionDeviceIds().length !== checkboxes.length;

      checkboxes.forEach(function (node) {
        node.checked = shouldSelect;
      });

      updateSessionSelectionState();
    }

    function handleSessionLogout(event) {
      var selectedIds = selectedSessionDeviceIds();

      if (event) {
        event.preventDefault();
      }

      clearSessionsFeedback();

      if (!selectedIds.length) {
        setText(elements.sessionsError, 'Select at least one device.');
        return;
      }

      setButtonBusy(elements.sessionLogout, true, 'Please wait...');

      api.request('logoutSelectedDevices', {
        devices: selectedIds
      })
        .done(function (response) {
          if (response && response.logoutDevices) {
            setText(elements.sessionsStatus, 'Selected devices logged out.');
            loadReviewDevices(true);
            return;
          }

          setText(elements.sessionsError, response && response.message ? response.message : 'Unable to log out selected devices.');
        })
        .fail(function () {
          setText(elements.sessionsError, 'Unable to log out selected devices.');
        })
        .always(function () {
          setButtonBusy(elements.sessionLogout, false);
        });
    }

    function handleLogout(event) {
      if (event) {
        event.preventDefault();
      }

      clearLogoutFeedback();

      setButtonBusy(elements.logoutButton, true, 'Please wait...');

      api.request('userLogout', {})
        .done(function (response) {
          if (response && Number(response.status) === 1) {
            setText(elements.logoutStatus, response.message || "You've been signed out");
            // Inside the drawer, re-render in place (showing the Sign in tab)
            // instead of reloading the page, which would close the drawer.
            if (
              window.kreplingDrawer &&
              typeof window.kreplingDrawer.rerenderIfOpen === 'function' &&
              window.kreplingDrawer.rerenderIfOpen({ selectTab: 'signin' })
            ) {
              return;
            }
            reloadPage();
            return;
          }

          setText(elements.logoutError, response && response.message ? response.message : 'Unable to log out.');
        })
        .fail(function () {
          setText(elements.logoutError, 'Unable to log out.');
        })
        .always(function () {
          setButtonBusy(elements.logoutButton, false);
        });
    }

    function handleDeleteAccount(event) {
      var accountIdentifier = getAccountIdentifier();

      if (event) {
        event.preventDefault();
      }

      clearDangerFeedback();

      setButtonBusy(elements.deleteAccount, true, 'Please wait...');

      api.request('deleteUserAccount', {
        user_id: accountIdentifier
      })
        .done(function (response) {
          if (response && Number(response.status) === 1) {
            setText(elements.dangerStatus, response.message || 'Account deleted. Signing out...');
            reloadPage();
            return;
          }

          setText(elements.dangerError, response && response.message ? response.message : 'Unable to delete account.');
        })
        .fail(function () {
          setText(elements.dangerError, 'Unable to delete account.');
        })
        .always(function () {
          setButtonBusy(elements.deleteAccount, false);
        });
    }

    function loadReviewDevices(silent) {
      var accountIdentifier = getAccountIdentifier();

      if (!silent) {
        clearReviewFeedback();
      }

      setButtonBusy(elements.reviewRefresh, true, 'Refreshing...', 'Refresh devices');

      api.request('getReviewDevices', {
        user_id: accountIdentifier
      })
        .done(function (response) {
          if (response && response.message && typeof response.logoutDevices === 'undefined') {
            if (!silent) {
              setText(elements.reviewError, response.message || 'Unable to load review devices.');
            }
            return;
          }

          renderReviewDevices(response && response.logoutDevices ? response.logoutDevices : []);

          if (!silent) {
            setText(elements.reviewStatus, 'Review devices updated.');
          }
        })
        .fail(function () {
          if (!silent) {
            setText(elements.reviewError, 'Unable to load review devices.');
          }
        })
        .always(function () {
          setButtonBusy(elements.reviewRefresh, false, 'Refreshing...', 'Refresh devices');
        });
    }

    function handleReviewAction(event) {
      var button = event.target.closest('[data-kp-wallet-device-action]');
      var requestAction;
      var actionLabel;
      var deviceId;

      if (!button) {
        return;
      }

      event.preventDefault();
      clearReviewFeedback();

      deviceId = Number(button.getAttribute('data-kp-wallet-device-id') || 0);
      if (deviceId < 1) {
        setText(elements.reviewError, 'Select at least one device.');
        return;
      }

      requestAction = button.getAttribute('data-kp-wallet-device-action') === 'trust'
        ? 'thisDeviceWasMe'
        : 'logoutSelectedDevices';
      actionLabel = requestAction === 'thisDeviceWasMe' ? 'This Was Me' : 'This Wasn’t Me';

      setButtonBusy(button, true, 'Please wait...', actionLabel);

      api.request(requestAction, {
        devices: [deviceId]
      })
        .done(function (response) {
          if (response && response.logoutDevices) {
            setText(
              elements.reviewStatus,
              requestAction === 'thisDeviceWasMe'
                ? 'Device marked as recognized.'
                : 'Device logged out.'
            );
            loadReviewDevices(true);
            return;
          }

          setText(elements.reviewError, response && response.message ? response.message : 'Unable to update review device.');
        })
        .fail(function () {
          setText(elements.reviewError, 'Unable to update review device.');
        })
        .always(function () {
          setButtonBusy(button, false, 'Please wait...', actionLabel);
        });
    }

    function bind() {
      if (!walletRoot) {
        return;
      }

      renderReviewDevices(getWallet().review_devices || []);
      resetPhoneChangeFlow();
      resetEmailChangeFlow();

      if (elements.passwordSubmit) {
        $(elements.passwordSubmit)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handlePasswordSubmit);
      }

      if (elements.forgotPassword) {
        $(elements.forgotPassword)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleForgotPassword);
      }

      if (elements.smsAlerts) {
        $(elements.smsAlerts)
          .off('.kreplingLegacyWallet')
          .on('change.kreplingLegacyWallet', handleSmsAlertsChange);
      }

      if (elements.savePayment) {
        $(elements.savePayment)
          .off('.kreplingLegacyWallet')
          .on('change.kreplingLegacyWallet', handleSavePaymentToggle);
      }

      if (elements.defaultButtons && elements.defaultButtons.length) {
        $(elements.defaultButtons)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleSetDefault);
      }

      if (elements.resendPhoneButton) {
        $(elements.resendPhoneButton)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleResendPhoneVerification);
      }

      if (elements.changePhoneToggle) {
        $(elements.changePhoneToggle)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handlePhoneChangeToggle);
      }

      if (elements.phoneCancel) {
        $(elements.phoneCancel)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handlePhoneChangeCancel);
      }

      if (elements.phoneSubmit) {
        $(elements.phoneSubmit)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handlePhoneChangeSubmit);
      }

      if (elements.phoneVerify) {
        $(elements.phoneVerify)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handlePhoneOtpVerify);
      }

      if (elements.phoneOtpResend) {
        $(elements.phoneOtpResend)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handlePhoneOtpResend);
      }

      if (elements.changeEmailToggle) {
        $(elements.changeEmailToggle)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleEmailChangeToggle);
      }

      if (elements.emailCancel) {
        $(elements.emailCancel)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleEmailChangeCancel);
      }

      if (elements.emailSubmit) {
        $(elements.emailSubmit)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleEmailChangeSubmit);
      }

      if (elements.emailVerify) {
        $(elements.emailVerify)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleEmailOtpVerify);
      }

      if (elements.emailOtpResend) {
        $(elements.emailOtpResend)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleEmailOtpResend);
      }

      if (elements.sessionList) {
        $(elements.sessionList)
          .off('change.kreplingLegacyWallet')
          .on('change.kreplingLegacyWallet', '[data-kp-wallet-session-checkbox]', handleSessionCheckboxChange);
      }

      if (elements.sessionSelectAll) {
        $(elements.sessionSelectAll)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleSessionSelectAll);
      }

      if (elements.sessionLogout) {
        $(elements.sessionLogout)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleSessionLogout);
      }

      [
        elements.phoneCountryCode,
        elements.phoneNumber,
        elements.phoneOtp
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        $(node)
          .off('.kreplingLegacyWalletField')
          .on('input.kreplingLegacyWalletField change.kreplingLegacyWalletField', function () {
            node.classList.remove('is-error');
            setText(elements.phoneError, '');
          });
      });

      [
        elements.emailAddress,
        elements.emailOtp
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        $(node)
          .off('.kreplingLegacyWalletField')
          .on('input.kreplingLegacyWalletField change.kreplingLegacyWalletField', function () {
            node.classList.remove('is-error');
            setText(elements.emailError, '');
          });
      });

      if (elements.logoutButton) {
        $(elements.logoutButton)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleLogout);
      }

      // "Log out" in the authenticated welcome bar (rendered in the header,
      // outside walletRoot) reuses the same logout flow.
      var welcomeLogout = document.querySelector('[data-kp-welcome-logout]');
      if (welcomeLogout) {
        $(welcomeLogout)
          .off('.kreplingLegacyWalletWelcome')
          .on('click.kreplingLegacyWalletWelcome', handleLogout);
      }

      if (elements.reviewRefresh) {
        $(elements.reviewRefresh)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', function (event) {
            event.preventDefault();
            loadReviewDevices(false);
          });
      }

      if (elements.reviewList) {
        $(elements.reviewList)
          .off('click.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', '[data-kp-wallet-device-action]', handleReviewAction);
      }

      if (elements.deleteAccount) {
        $(elements.deleteAccount)
          .off('.kreplingLegacyWallet')
          .on('click.kreplingLegacyWallet', handleDeleteAccount);
      }

      if (getAccountIdentifier() && (!getWallet().review_devices || !getWallet().review_devices.length)) {
        loadReviewDevices(true);
      }
    }

    return {
      bind: bind
    };
  }

  namespace.createWalletController = createWalletController;
})(window, window.jQuery);
