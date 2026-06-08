(function (window, document, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createPaymentsController(options) {
    var paymentRoot = options.paymentRoot;
    var shellRoot = paymentRoot ? paymentRoot.closest('.kp-legacy-checkout') : null;
    var store = options.store;
    var hostedFields = options.hostedFields;
    var addresses = options.addresses;
    var contact = options.contact;
    var signup = options.signup;
    var elements = {
      submitButton: paymentRoot ? paymentRoot.querySelector('[data-kp-payment-submit]') : null,
      error: paymentRoot ? paymentRoot.querySelector('[data-kp-payment-error]') : null,
      status: paymentRoot ? paymentRoot.querySelector('[data-kp-payment-status]') : null,
      savedCardsRoot: paymentRoot ? paymentRoot.querySelector('[data-kp-saved-cards-root]') : null,
      savedCardButtons: paymentRoot ? paymentRoot.querySelectorAll('[data-kp-saved-card]') : [],
      savedCardDeleteButtons: paymentRoot ? paymentRoot.querySelectorAll('[data-kp-saved-card-delete]') : [],
      useNewCardButton: paymentRoot ? paymentRoot.querySelector('[data-kp-use-new-card]') : null,
      useSavedCardButton: paymentRoot ? paymentRoot.querySelector('[data-kp-use-saved-card]') : null,
      newCardPanel: paymentRoot ? paymentRoot.querySelector('[data-kp-new-card-panel]') : null,
      savePaymentToggle: shellRoot ? shellRoot.querySelector('[data-kp-save-payment-toggle]') : null
    };
    var defaultMode = elements.savedCardButtons && elements.savedCardButtons.length ? 'saved' : 'new';
    var submitButtonDefaultLabel = elements.submitButton
      ? String(elements.submitButton.tagName === 'INPUT' ? elements.submitButton.value : elements.submitButton.textContent || '').trim()
      : '';
    var isBusy = false;
    var lastReadinessState = null;

    function appendPaymentDebug(eventType, context) {
      if (namespace.api && typeof namespace.api.appendPaymentDebug === 'function') {
        namespace.api.appendPaymentDebug(eventType, context || {});
      }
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
      setText(elements.error, message || 'Payment failed. Please try again.');
    }

    function showStatus(message) {
      setText(elements.error, '');
      setText(elements.status, message || '');
    }

    function clearMessages() {
      setText(elements.error, '');
      setText(elements.status, '');
    }

    function setSubmitButtonLabel(label) {
      if (!elements.submitButton) {
        return;
      }

      if (elements.submitButton.tagName === 'INPUT') {
        elements.submitButton.value = label;
        return;
      }

      elements.submitButton.textContent = label;
    }

    function setSavedCardError(message) {
      if (message) {
        showError(message);
      }
    }

    function clearSavedCardError() {
      return;
    }

    function getPaymentReadiness() {
      var currentState = store.getState() || {};
      var viewModel = currentState.viewModel || {};
      var checkout = viewModel.checkout || {};
      var auth = viewModel.auth || {};
      var mode = getCurrentMode();
      var selectedSavedCard = currentState.selectedSavedCard || {};
      var requiresAddressSelection = checkout.show_address_section !== false;
      var savedAddressesCount = parseInt(auth.saved_addresses_count || '0', 10) || 0;
      var selectedAddressReady = !requiresAddressSelection || !auth.is_authenticated || savedAddressesCount <= 0 || !!currentState.selectedAddressId;
      var hostedValidation;
      var signupValidation;
      var contactReady;
      var addressReady;
      var readiness;

      if (mode === 'saved') {
        readiness = {
          ready: !!(
            selectedSavedCard.cardId &&
            selectedSavedCard.cardName &&
            !!selectedSavedCard.supportsSavedMethodCharge &&
            selectedAddressReady
          ),
          reason: !selectedSavedCard.cardId || !selectedSavedCard.cardName
            ? 'saved-card-selection'
            : !selectedSavedCard.supportsSavedMethodCharge
              ? 'saved-card-unavailable'
            : !selectedAddressReady
              ? 'selected-address'
              : '',
          mode: mode,
          isBusy: isBusy,
          requiresAddressSelection: requiresAddressSelection,
          selectedAddressId: currentState.selectedAddressId || 0,
          savedAddressesCount: savedAddressesCount,
          selectedSavedCardId: selectedSavedCard.cardId || ''
        };

        lastReadinessState = readiness;
        return readiness;
      }

      if (auth.is_authenticated) {
        hostedValidation = hostedFields && typeof hostedFields.validate === 'function'
          ? hostedFields.validate({
              showErrors: false
            })
          : {
              valid: false
            };

        readiness = {
          ready: !!(selectedAddressReady && hostedValidation.valid),
          reason: !selectedAddressReady ? 'selected-address' : hostedValidation.valid ? '' : 'new-card-fields',
          mode: mode,
          isBusy: isBusy,
          requiresAddressSelection: requiresAddressSelection,
          selectedAddressId: currentState.selectedAddressId || 0,
          savedAddressesCount: savedAddressesCount,
          hostedValidation: hostedValidation
        };

        lastReadinessState = readiness;
        return readiness;
      }

      contactReady = !contact || typeof contact.isReadyForPayment !== 'function' || contact.isReadyForPayment();
      signupValidation = !signup || typeof signup.getSubmissionData !== 'function'
        ? {
            valid: true
          }
        : signup.getSubmissionData();
      addressReady = !addresses || typeof addresses.isReadyForPayment !== 'function' || addresses.isReadyForPayment();
      hostedValidation = hostedFields && typeof hostedFields.validate === 'function'
        ? hostedFields.validate({
            showErrors: false
          })
        : {
            valid: false
          };

      readiness = {
        ready: !!(contactReady && signupValidation.valid && addressReady && hostedValidation.valid),
        reason: !contactReady
          ? 'contact'
          : !signupValidation.valid
            ? 'signup-verification'
            : !addressReady
              ? 'address'
              : !hostedValidation.valid
                ? 'new-card-fields'
                : '',
        mode: mode,
        isBusy: isBusy,
        contactReady: contactReady,
        signupValidation: signupValidation,
        addressReady: addressReady,
        hostedValidation: hostedValidation
      };

      lastReadinessState = readiness;
      return readiness;
    }

    function exposeDebugState() {
      if (!window.KreplingLegacyCheckoutDebug) {
        window.KreplingLegacyCheckoutDebug = {};
      }

      window.KreplingLegacyCheckoutDebug.payment = function () {
        return {
          readiness: lastReadinessState || getPaymentReadiness(),
          state: store && typeof store.getState === 'function' ? store.getState() : {},
          paymentMode: getCurrentMode(),
          submitDisabled: !!(elements.submitButton && elements.submitButton.disabled),
          submitAriaDisabled: elements.submitButton ? elements.submitButton.getAttribute('aria-disabled') : null,
          submitReason: elements.submitButton ? (elements.submitButton.getAttribute('data-kp-disabled-reason') || '') : ''
        };
      };
    }

    function syncSubmitButtonState() {
      var readiness;
      var currentState;
      var selectedSavedCard;
      var isDisabled;

      if (!elements.submitButton) {
        return;
      }

      readiness = getPaymentReadiness();
      currentState = store.getState();
      selectedSavedCard = currentState && currentState.selectedSavedCard ? currentState.selectedSavedCard : null;
      isDisabled = isBusy || !readiness.ready;

      elements.submitButton.disabled = !!isDisabled;
      elements.submitButton.classList.toggle('is-busy', !!isBusy);
      elements.submitButton.setAttribute('aria-busy', isBusy ? 'true' : 'false');
      elements.submitButton.setAttribute('aria-disabled', isDisabled ? 'true' : 'false');
      setSubmitButtonLabel(isBusy ? 'Please wait...' : submitButtonDefaultLabel);

      elements.submitButton.classList.toggle(
        'disabled',
        !isBusy && !readiness.ready
      );
      elements.submitButton.setAttribute(
        'data-kp-disabled-reason',
        !isBusy && !readiness.ready ? String(readiness.reason || 'unknown') : ''
      );
      elements.submitButton.title = !isBusy && !readiness.ready
        ? 'Disabled: ' + String(readiness.reason || 'unknown')
        : '';

      if (getCurrentMode() === 'saved' && !selectedSavedCard) {
        elements.submitButton.classList.remove('disabled');
      }

      exposeDebugState();
    }

    function setBusy(nextBusy) {
      isBusy = !!nextBusy;
      syncSubmitButtonState();
    }

    function handleExpiredSession(message) {
      appendPaymentDebug('payment:session-expired', {
        message: message || 'Your Krepling session has expired. Please sign in again.'
      });

      showError(message || 'Your Krepling session has expired. Please sign in again.');

      if (typeof window.setTimeout === 'function' && typeof window.location.reload === 'function') {
        window.setTimeout(function () {
          window.location.reload();
        }, 1500);
      }
    }

    function setDeleteButtonsBusy(isBusy, activeButton) {
      Array.prototype.forEach.call(elements.savedCardDeleteButtons, function (deleteButton) {
        var isActiveButton = activeButton && deleteButton === activeButton;

        deleteButton.disabled = !!isBusy;
        deleteButton.classList.toggle('is-busy', !!isBusy && isActiveButton);
        deleteButton.setAttribute('aria-busy', !!isBusy && isActiveButton ? 'true' : 'false');
      });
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

    function getCurrentMode() {
      var currentState = store.getState();
      return currentState && currentState.paymentMode ? currentState.paymentMode : defaultMode;
    }

    function togglePanels(mode) {
      if (paymentRoot) {
        paymentRoot.setAttribute('data-kp-payment-mode', mode === 'new' ? 'new' : 'saved');
        paymentRoot.classList.toggle('kp-legacy-checkout__section--payment-saved', mode !== 'new');
      }

      if (elements.savedCardsRoot) {
        elements.savedCardsRoot.hidden = mode !== 'saved';
      }

      if (elements.newCardPanel) {
        elements.newCardPanel.hidden = mode !== 'new';
      }
    }

    function selectSavedCard(button) {
      var selectedButton = button;
      var nextSelectedSavedCard;

      if (!selectedButton && elements.savedCardButtons && elements.savedCardButtons.length) {
        selectedButton = elements.savedCardButtons[0];
      }

      if (!selectedButton) {
        return;
      }

      Array.prototype.forEach.call(elements.savedCardButtons, function (savedCardButton) {
        var isActive = savedCardButton === selectedButton;

        savedCardButton.classList.toggle('is-active', isActive);
        savedCardButton.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      });

      if (hostedFields && typeof hostedFields.invalidateTokenizedState === 'function') {
        hostedFields.invalidateTokenizedState();
      }

      clearSavedCardError();
      nextSelectedSavedCard = {
        cardId: selectedButton.getAttribute('data-kp-card-id') || '',
        cardName: selectedButton.getAttribute('data-kp-card-name') || '',
        cardType: selectedButton.getAttribute('data-kp-card-type') || '',
        cardExpiry: selectedButton.getAttribute('data-kp-card-expiry') || '',
        supportsSavedMethodCharge: selectedButton.getAttribute('data-kp-supports-saved-method-charge') === '1'
      };

      // TODO: remove legacy hosted-fields/payment-mode debug logging after iframe card-field validation is stable.
      appendPaymentDebug('payment:mode-selected', {
        mode: 'saved',
        selected_saved_card_id: selectedButton.getAttribute('data-kp-card-id') || '',
        supports_saved_method_charge: nextSelectedSavedCard.supportsSavedMethodCharge
      });
      store.setState({
        paymentMode: 'saved',
        selectedSavedCard: nextSelectedSavedCard
      });
      clearMessages();
      if (!nextSelectedSavedCard.supportsSavedMethodCharge) {
        showError('This saved card is no longer supported. Please remove it and save it again before paying.');
      }
      togglePanels('saved');
      syncSubmitButtonState();
    }

    function selectNewCard() {
      Array.prototype.forEach.call(elements.savedCardButtons, function (savedCardButton) {
        savedCardButton.classList.remove('is-active');
        savedCardButton.setAttribute('aria-pressed', 'false');
      });

      clearMessages();
      clearSavedCardError();
      // TODO: remove legacy hosted-fields/payment-mode debug logging after iframe card-field validation is stable.
      appendPaymentDebug('payment:mode-selected', {
        mode: 'new',
        hosted_fields_enabled: !!(hostedFields && hostedFields.isEnabled && hostedFields.isEnabled())
      });
      store.setState({
        paymentMode: 'new'
      });
      togglePanels('new');
      syncSubmitButtonState();

      if (hostedFields && typeof hostedFields.invalidateTokenizedState === 'function') {
        hostedFields.invalidateTokenizedState();
      }

      if (hostedFields && typeof hostedFields.initialize === 'function' && hostedFields.isEnabled()) {
        hostedFields.initialize().catch(function () {
          showError('Secure card fields are unavailable right now.');
        });
      }
    }

    function buildSavedCardPaymentData() {
      var currentState = store.getState();
      var selectedSavedCard = currentState.selectedSavedCard || {};
      var paymentData;

      clearSavedCardError();

      if (!selectedSavedCard.cardId || !selectedSavedCard.cardName) {
        setSavedCardError('Invalid payment card selected.');
        return null;
      }

      if (!selectedSavedCard.supportsSavedMethodCharge) {
        setSavedCardError('This saved card is no longer supported. Please remove it and save it again before paying.');
        return null;
      }

      paymentData = {
        payment_source: 'saved_card',
        cardIdNum: selectedSavedCard.cardId,
        card_id: selectedSavedCard.cardId,
        cardName: selectedSavedCard.cardName,
        cardExpDate: selectedSavedCard.cardExpiry || '',
        card_holder_name: selectedSavedCard.cardName,
        payment_card_type: selectedSavedCard.cardType,
        paymentCardType: selectedSavedCard.cardType
      };

      return paymentData;
    }

    function deleteSavedCard(deleteButton) {
      var cardId = deleteButton ? deleteButton.getAttribute('data-kp-card-id') || '' : '';
      var cardLabel = deleteButton ? deleteButton.getAttribute('data-kp-card-label') || '' : '';
      var shouldRestoreControls = true;

      if (!cardId) {
        showError('Invalid payment card selected.');
        return;
      }

      if (!window.confirm(cardLabel ? 'Remove saved card ' + cardLabel + '?' : 'Remove this saved card?')) {
        return;
      }

      clearMessages();
      clearSavedCardError();
      setBusy(true);
      setDeleteButtonsBusy(true, deleteButton);
      showStatus('Removing saved card...');

      namespace.api.request('deletCard', {
        card_id: cardId
      }).then(function (rawResponse) {
        var response = parseResponse(rawResponse);

        if (parseInt(response.status, 10) === 1) {
          shouldRestoreControls = false;
          showStatus(response.message || 'Saved card removed. Refreshing...');
          window.setTimeout(function () {
            window.location.reload();
          }, 500);
          return;
        }

        showError(response.message || 'Unable to remove saved card.');
      }).catch(function (errorResponse) {
        handleError(errorResponse);
      }).always(function () {
        if (!shouldRestoreControls) {
          return;
        }

        setBusy(false);
        setDeleteButtonsBusy(false);
      });
    }

    function buildLegacyRequestPayload(paymentData, currentState, checkout, auth, options) {
      var config = options || {};
      var requiresAddressSelection = checkout.show_address_section !== false;
      var requestPayload = $.extend({}, paymentData, {
        order_id: config.orderId || parseInt(checkout.pay_order_id || '0', 10) || 0
      });
      var contactSubmission;
      var signupSubmission;
      var manualAddressSubmission;

      if (
        requiresAddressSelection &&
        auth.is_authenticated &&
        parseInt(auth.saved_addresses_count || 0, 10) > 0 &&
        !currentState.selectedAddressId
      ) {
        showError('Select the delivery address to make payment.');
        return null;
      }

      if (contact && typeof contact.getSubmissionData === 'function') {
        contactSubmission = contact.getSubmissionData();

        if (!contactSubmission.valid) {
          return null;
        }

        requestPayload = $.extend({}, requestPayload, contactSubmission.payload || {});
      }

      if (signup && typeof signup.getSubmissionData === 'function') {
        signupSubmission = signup.getSubmissionData();

        if (!signupSubmission.valid) {
          showError(signupSubmission.message || 'Verify your email address before continuing.');
          return null;
        }

        requestPayload = $.extend({}, requestPayload, signupSubmission.payload || {});
      }

      if (currentState.selectedAddressId) {
        requestPayload.addressId = currentState.selectedAddressId;
        return requestPayload;
      }

      if (addresses && typeof addresses.getSubmissionData === 'function') {
        manualAddressSubmission = addresses.getSubmissionData({
          shippingOnly: !!config.shippingOnly
        });

        if (!manualAddressSubmission.valid) {
          return null;
        }

        requestPayload = $.extend({}, requestPayload, manualAddressSubmission.payload || {});
      }

      return requestPayload;
    }

    function resolvePaymentRequestAction(mode, auth, checkout) {
      if (
        mode === 'saved' &&
        auth &&
        auth.is_authenticated &&
        checkout &&
        !checkout.uses_standard_checkout &&
        !checkout.is_subscription_order &&
        !checkout.is_subscription_change_payment
      ) {
        return 'pay';
      }

      return 'legacyTokenizedPayment';
    }

    function requestLegacyPayment(requestPayload, statusText, requestAction) {
      appendPaymentDebug('payment:request-dispatch', {
        action: requestAction || 'legacyTokenizedPayment',
        status_text: statusText || ''
      });

      showStatus(statusText);
      return namespace.api.request(requestAction || 'legacyTokenizedPayment', requestPayload);
    }

    function handleResponse(rawResponse) {
      var response = parseResponse(rawResponse);
      var status = parseInt(response.status, 10);

      appendPaymentDebug('payment:response', {
        status: status || 0,
        message: response && response.message ? String(response.message) : '',
        thankyou_url: response && response.thankyou_url ? String(response.thankyou_url) : '',
        order_id: response && response.order_id ? parseInt(response.order_id, 10) || 0 : 0
      });

      setBusy(false);
      syncSubmitButtonState();

      if (status === 1) {
        showStatus(response.message || 'Payment successful. Redirecting…');

        if (response.thankyou_url) {
          window.location.assign(response.thankyou_url);
          return;
        }

        return;
      }

      if (status === 401) {
        handleExpiredSession(response.message);
        return;
      }

      showError(response.message || 'Payment failed. Please try again.');
    }

    function handleError(errorResponse) {
      var message = 'Payment failed. Please try again.';
      var status = 0;

      setBusy(false);
      syncSubmitButtonState();

      if (errorResponse && errorResponse.responseJSON && errorResponse.responseJSON.message) {
        message = String(errorResponse.responseJSON.message);
        status = parseInt(errorResponse.responseJSON.status, 10) || status;
      } else if (
        errorResponse &&
        errorResponse.responseText &&
        typeof errorResponse.responseText === 'string'
      ) {
        try {
          var parsedError = JSON.parse(errorResponse.responseText);

          message = parsedError.message || message;
          status = parseInt(parsedError.status, 10) || status;
        } catch (error) {
          message = message;
        }
      } else if (errorResponse && errorResponse.message && errorResponse.message !== 'Validation failed') {
        message = String(errorResponse.message);
      }

      appendPaymentDebug('payment:error', {
        status: status || 0,
        message: message
      });

      if (status === 401) {
        handleExpiredSession(message);
        return;
      }

      showError(message);
    }

    function submitPayment() {
      var currentState = store.getState();
      var viewModel = currentState.viewModel || {};
      var checkout = viewModel.checkout || {};
      var auth = viewModel.auth || {};
      var orderId = elements.submitButton
        ? parseInt(elements.submitButton.getAttribute('data-kp-payment-order-id') || '0', 10) || 0
        : 0;
      var mode = getCurrentMode();
      var requestAction = resolvePaymentRequestAction(mode, auth, checkout);
      var prevalidatedPayload;
      var requestPayload;
      var cardValidation;
      var readiness = getPaymentReadiness();

      clearMessages();
      clearSavedCardError();

      appendPaymentDebug('payment:submit-attempt', {
        mode: mode,
        request_action: requestAction,
        readiness: {
          ready: !!readiness.ready,
          reason: readiness.reason || '',
          selected_address_id: readiness.selectedAddressId || 0,
          saved_addresses_count: readiness.savedAddressesCount || 0,
          selected_saved_card_id: readiness.selectedSavedCardId || ''
        }
      });

      if (addresses && typeof addresses.clearError === 'function') {
        addresses.clearError();
      }

      if (contact && typeof contact.clearError === 'function') {
        contact.clearError();
      }

      prevalidatedPayload = buildLegacyRequestPayload({}, currentState, checkout, auth, {
        orderId: orderId,
        shippingOnly: true
      });

      if (!prevalidatedPayload) {
        appendPaymentDebug('payment:prevalidation-failed', {
          stage: 'shipping-only'
        });
        syncSubmitButtonState();
        return;
      }

      if (mode === 'saved') {
        var savedCardPaymentData = buildSavedCardPaymentData();

        if (!savedCardPaymentData) {
          appendPaymentDebug('payment:prevalidation-failed', {
            stage: 'saved-card'
          });
          syncSubmitButtonState();
          return;
        }

        requestPayload = buildLegacyRequestPayload(savedCardPaymentData, currentState, checkout, auth, {
          orderId: orderId
        });

        if (!requestPayload) {
          appendPaymentDebug('payment:prevalidation-failed', {
            stage: 'saved-card-address'
          });
          syncSubmitButtonState();
          return;
        }

        if (requestAction === 'pay') {
          requestPayload.krpAmount = String(
            (((viewModel.order_summary || {}).total) || '')
          );
          requestPayload.currencyName = String(
            (((viewModel.order_summary || {}).currency) || '')
          );
          requestPayload.currencySymbol = String(
            (((viewModel.order_summary || {}).currency_symbol) || '')
          );
        }

        setBusy(true);
        requestLegacyPayment(
          requestPayload,
          requestAction === 'pay' ? 'Submitting payment…' : 'Submitting saved-card payment…',
          requestAction
        )
          .then(handleResponse)
          .catch(handleError);
        return;
      }

      if (!hostedFields || typeof hostedFields.validate !== 'function' || !hostedFields.isEnabled()) {
        appendPaymentDebug('payment:hosted-fields-unavailable', {});
        showError('Secure card fields are unavailable right now.');
        return;
      }

      cardValidation = hostedFields.validate({
        showErrors: true
      });

      if (!cardValidation.valid) {
        appendPaymentDebug('payment:prevalidation-failed', {
          stage: 'hosted-fields',
          card_validation: cardValidation
        });
        return;
      }

      requestPayload = buildLegacyRequestPayload({
        payment_source: 'new_card'
      }, currentState, checkout, auth, {
        orderId: orderId
      });

      if (!requestPayload) {
        appendPaymentDebug('payment:prevalidation-failed', {
          stage: 'new-card-address'
        });
        return;
      }

      setBusy(true);
      showStatus('Securing your card details…');

      hostedFields.tokenize().then(function (paymentData) {
        return requestLegacyPayment($.extend({}, requestPayload, paymentData, {
          payment_source: 'new_card'
        }), 'Submitting secure payment…');
      }).then(handleResponse).catch(handleError);
    }

    function bind() {
      store.setState({
        paymentMode: defaultMode
      });

      Array.prototype.forEach.call(elements.savedCardButtons, function (savedCardButton) {
        $(savedCardButton)
          .off('.kreplingLegacySavedCard')
          .on('click.kreplingLegacySavedCard', function () {
            selectSavedCard(savedCardButton);
          });
      });

      Array.prototype.forEach.call(elements.savedCardDeleteButtons, function (deleteButton) {
        $(deleteButton)
          .off('.kreplingLegacySavedCardDelete')
          .on('click.kreplingLegacySavedCardDelete', function () {
            deleteSavedCard(deleteButton);
          });
      });

      if (elements.useNewCardButton) {
        $(elements.useNewCardButton)
          .off('.kreplingLegacySavedCard')
          .on('click.kreplingLegacySavedCard', function () {
            selectNewCard();
          });
      }

      if (elements.useSavedCardButton) {
        $(elements.useSavedCardButton)
          .off('.kreplingLegacySavedCard')
          .on('click.kreplingLegacySavedCard', function () {
            selectSavedCard(paymentRoot.querySelector('[data-kp-saved-card].is-active') || paymentRoot.querySelector('[data-kp-saved-card]'));
          });
      }

      if (elements.savePaymentToggle) {
        $(elements.savePaymentToggle)
          .off('.kreplingLegacyPaymentToggle')
          .on('change.kreplingLegacyPaymentToggle', function () {
            syncSubmitButtonState();
          });
      }

      if (defaultMode === 'saved' && elements.savedCardButtons.length) {
        selectSavedCard(paymentRoot.querySelector('[data-kp-saved-card].is-active') || elements.savedCardButtons[0]);
      } else if (hostedFields && hostedFields.isEnabled()) {
        selectNewCard();
      } else {
        togglePanels('saved');
      }

      syncSubmitButtonState();

      if (elements.submitButton) {
        $(elements.submitButton)
          .off('.kreplingLegacyPayment')
          .on('click.kreplingLegacyPayment', function () {
            submitPayment();
          });
      }

      if (paymentRoot) {
        $(paymentRoot)
          .off('.kreplingLegacyHostedFieldsState')
          .on('krepling:hosted-fields-state-change.kreplingLegacyHostedFieldsState', function () {
            appendPaymentDebug('payment:hosted-fields-state-change', {
              mode: getCurrentMode()
            });
            syncSubmitButtonState();
          });
      }

      if (store && typeof store.subscribe === 'function') {
        store.subscribe(function () {
          syncSubmitButtonState();
        });
      }

      exposeDebugState();
    }

    return {
      bind: bind
    };
  }

  namespace.createPaymentsController = createPaymentsController;
})(window, document, window.jQuery);
