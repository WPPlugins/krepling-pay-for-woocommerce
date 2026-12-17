(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createCheckoutBridgeController(options) {
    var store = options.store;
    var paymentRoot = options.paymentRoot;
    var hostedFields = options.hostedFields;
    var addresses = options.addresses;
    var contact = options.contact;
    var signup = options.signup;
    var syncTimer = 0;
    var submitInFlight = false;
    var lastSyncFingerprint = '';
    var lastRefreshFingerprint = '';
    var suppressNextRefresh = false;
    var isApplyingWooSync = false;
    var tokenizedInputSelector = 'input[data-krepling-legacy-tokenized-input="1"]';

    function getState() {
      return store && typeof store.getState === 'function' ? store.getState() || {} : {};
    }

    function getViewModel() {
      return getState().viewModel || {};
    }

    function getCheckoutConfig() {
      return getViewModel().checkout || {};
    }

    function getAuthConfig() {
      return getViewModel().auth || {};
    }

    function getPaymentErrorNode() {
      return paymentRoot ? paymentRoot.querySelector('[data-kp-payment-error]') : null;
    }

    function getPaymentStatusNode() {
      return paymentRoot ? paymentRoot.querySelector('[data-kp-payment-status]') : null;
    }

    function setText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
      node.hidden = !text;
    }

    function showPaymentError(message) {
      setText(getPaymentStatusNode(), '');
      setText(getPaymentErrorNode(), message || 'Unable to continue with checkout.');
    }

    // KRPL-501: the contact, address and card checks already put their message under the field
    // that needs fixing. Repeating it in the payment section's line (right under the cardholder
    // name) made it look like that field's error. When a field shows its own message, scroll to
    // the first one instead; the payment line is only for problems that belong to no field.
    var FIELD_MESSAGES = '[data-kp-field-error], [data-kp-contact-error], [data-kp-addr-error], ' +
      '[data-kp-address-error], [data-kp-identifier-error], [data-kp-signup-error], [data-kp-signup-name-error], #searchAddressError';

    function firstVisibleFieldMessage() {
      var root = (paymentRoot && paymentRoot.closest && paymentRoot.closest('.kp-legacy-checkout')) || paymentRoot || document;
      var nodes = root.querySelectorAll(FIELD_MESSAGES);
      for (var i = 0; i < nodes.length; i++) {
        if (!nodes[i].hidden && String(nodes[i].textContent || '').trim() && nodes[i].offsetParent !== null) {
          return nodes[i];
        }
      }
      return null;
    }

    function showFormProblem(message) {
      var fieldMessage = firstVisibleFieldMessage();

      if (!fieldMessage) {
        showPaymentError(message);
        return;
      }

      clearPaymentMessages();
      var field = fieldMessage.parentElement && fieldMessage.parentElement.querySelector('input, select, textarea, .krepling-hosted-field__mount');
      (field || fieldMessage).scrollIntoView({ block: 'center', behavior: 'smooth' });
    }

    function showPaymentStatus(message) {
      setText(getPaymentErrorNode(), '');
      setText(getPaymentStatusNode(), message || '');
    }

    function clearPaymentMessages() {
      setText(getPaymentErrorNode(), '');
      setText(getPaymentStatusNode(), '');
    }

    function setFieldValue(selector, value, triggerChange) {
      var $field = $(selector).first();
      var normalizedValue;
      var currentValue;

      function refreshEnhancedField() {
        if (!$field.is('select')) {
          return;
        }

        $field.trigger('change.select2');
        $field.trigger('change.selectWoo');
      }

      if (!$field.length) {
        return false;
      }

      if (triggerChange !== false) {
        triggerChange = true;
      }

      normalizedValue = value == null ? '' : String(value);
      currentValue = $field.val();

      if (Array.isArray(currentValue)) {
        currentValue = currentValue[0] || '';
      }

      currentValue = currentValue == null ? '' : String(currentValue);

      if (currentValue === normalizedValue) {
        refreshEnhancedField();
        return false;
      }

      $field.val(normalizedValue);

      if (triggerChange) {
        $field.trigger('change');
      }

      refreshEnhancedField();

      return true;
    }

    function setCheckboxValue(selector, isChecked, triggerChange) {
      var $field = $(selector).first();
      var nextValue = !!isChecked;

      if (!$field.length) {
        return false;
      }

      if (triggerChange !== false) {
        triggerChange = true;
      }

      if ($field.prop('checked') === nextValue) {
        return false;
      }

      $field.prop('checked', nextValue);

      if (triggerChange) {
        $field.trigger('change');
      }

      return true;
    }

    function normalizeAddress(address) {
      var source = address || {};

      return {
        line1: String(source.line1 || '').trim(),
        line2: String(source.line2 || '').trim(),
        city: String(source.city || '').trim(),
        state: String(source.state || '').trim(),
        zip: String(source.zip || '').trim(),
        country: String(source.country || '').trim().toUpperCase()
      };
    }

    function normalizeCountryForWoo(selector, countryValue) {
      var $field = $(selector).first();
      var normalizedValue = String(countryValue || '').trim();
      var compactValue;
      var resolved = '';
      var bestScore = -1;

      if (!normalizedValue) {
        return '';
      }

      compactValue = normalizedValue.toLowerCase().replace(/[^a-z]/g, '');

      if (normalizedValue.length === 2) {
        normalizedValue = normalizedValue.toUpperCase();
      }

      if (!$field.length || !$field.is('select')) {
        return normalizedValue;
      }

      $field.find('option').each(function () {
        var $option = $(this);
        var optionValue = String($option.attr('value') || '').trim();
        var optionText = String($option.text() || '').trim();
        var compactOptionText = optionText.toLowerCase().replace(/[^a-z]/g, '');
        var score = -1;

        if (!optionValue) {
          return;
        }

        if (optionValue.toUpperCase() === normalizedValue.toUpperCase()) {
          score = 100;
        } else if (optionText.toLowerCase() === normalizedValue.toLowerCase()) {
          score = 90;
        } else if (compactValue && compactOptionText === compactValue) {
          score = 80;
        } else if (compactValue.length >= 4 && compactOptionText.indexOf(compactValue) === 0) {
          score = 70;
        } else if (compactOptionText.length >= 4 && compactValue.indexOf(compactOptionText) === 0) {
          score = 60;
        }

        if (score > bestScore) {
          bestScore = score;
          resolved = optionValue;
        }
      });

      return resolved || '';
    }

    function normalizeStateForWoo(selector, stateValue, countryCode) {
      var $field = $(selector).first();
      var normalizedValue = String(stateValue || '').trim();
      var compactValue;
      var resolved = '';

      if (!normalizedValue) {
        return '';
      }

      compactValue = normalizedValue.toLowerCase().replace(/[^a-z]/g, '');

      if (!$field.length || !$field.is('select')) {
        return normalizedValue;
      }

      $field.find('option').each(function () {
        var $option = $(this);
        var optionValue = String($option.attr('value') || '').trim();
        var optionText = String($option.text() || '').trim();
        var compactOptionText = optionText.toLowerCase().replace(/[^a-z]/g, '');

        if (!optionValue) {
          return;
        }

        if (
          optionValue.toUpperCase() === normalizedValue.toUpperCase() ||
          optionText.toLowerCase() === normalizedValue.toLowerCase() ||
          (compactValue && compactOptionText === compactValue) ||
          (compactValue && compactOptionText && (
            compactOptionText.indexOf(compactValue) === 0 ||
            compactValue.indexOf(compactOptionText) === 0
          ))
        ) {
          resolved = optionValue;
          return false;
        }
      });

      return resolved || normalizedValue;
    }

    function addressesMatch(left, right) {
      var keys = ['line1', 'line2', 'city', 'state', 'zip', 'country'];

      return keys.every(function (key) {
        return String((left && left[key]) || '').trim() === String((right && right[key]) || '').trim();
      });
    }

    function addressIsEmpty(address) {
      var keys = ['line1', 'line2', 'city', 'state', 'zip', 'country'];

      return !address || keys.every(function (key) {
        return String((address && address[key]) || '').trim() === '';
      });
    }

    function addressHasRequiredCheckoutFields(address) {
      var keys = ['line1', 'city', 'state', 'zip', 'country'];

      return !!address && keys.every(function (key) {
        return String((address && address[key]) || '').trim() !== '';
      });
    }

    function getAddressState() {
      var state = getState();
      var checkout = getCheckoutConfig();
      var selectedAddress = state.selectedAddress || null;
      var manualAddress = state.manualAddress || null;
      var manualAddressAffectsCheckout = state.manualAddressAffectsCheckout !== false;
      var hasManualShipping = !!(manualAddressAffectsCheckout && manualAddress && !addressIsEmpty(manualAddress.shipping));
      var hasManualBilling = !!(manualAddressAffectsCheckout && manualAddress && !addressIsEmpty(manualAddress.billing));
      var shipping;
      var billing;
      var sameBillingShipping;

      if (checkout.show_address_section === false) {
        return null;
      }

      if (hasManualShipping || hasManualBilling) {
        shipping = normalizeAddress(hasManualShipping ? manualAddress.shipping : (selectedAddress ? selectedAddress.shipping : null));
        billing = normalizeAddress(hasManualBilling ? manualAddress.billing : (selectedAddress ? selectedAddress.billing : null));
        sameBillingShipping = !!manualAddress.sameBillingShipping;
      } else if (selectedAddress) {
        shipping = normalizeAddress(selectedAddress.shipping);
        billing = normalizeAddress(selectedAddress.billing);
      } else {
        return null;
      }

      if (!sameBillingShipping) {
        sameBillingShipping = addressIsEmpty(billing) || addressesMatch(shipping, billing);
      }

      if (sameBillingShipping) {
        billing = normalizeAddress(shipping);
      }

      if (
        (hasManualShipping || hasManualBilling) &&
        (
          !addressHasRequiredCheckoutFields(shipping) ||
          (!sameBillingShipping && !addressHasRequiredCheckoutFields(billing))
        )
      ) {
        if (selectedAddress) {
          shipping = normalizeAddress(selectedAddress.shipping);
          billing = normalizeAddress(selectedAddress.billing);
          sameBillingShipping = addressIsEmpty(billing) || addressesMatch(shipping, billing);

          if (sameBillingShipping) {
            billing = normalizeAddress(shipping);
          }
        } else {
          return null;
        }
      }

      return {
        shipping: shipping,
        billing: billing,
        sameBillingShipping: sameBillingShipping
      };
    }

    function syncContactFields(triggerChange) {
      var state = getState();
      var currentContact = state.contact || {};

      setFieldValue('#billing_first_name', currentContact.firstName || '', triggerChange);
      setFieldValue('#billing_last_name', currentContact.lastName || '', triggerChange);
      setFieldValue('#billing_email', currentContact.email || '', triggerChange);
      setFieldValue('#billing_phone', currentContact.phone || '', triggerChange);
      setFieldValue('#billing_company', currentContact.company || '', triggerChange);
    }

    function syncAddressFields(triggerChange) {
      var addressState = getAddressState();
      var shipping;
      var wooAddress;
      var billingCountry;
      var shippingCountry;
      var billingCountryChanged;
      var shippingCountryChanged;
      var $billingCountryField;
      var $shippingCountryField;

      function applyStateValues(stateTriggerChange) {
        var nextBillingState = normalizeStateForWoo('#billing_state', wooAddress.state, billingCountry);
        var nextShippingState = normalizeStateForWoo('#shipping_state', shipping.state, shippingCountry);

        setFieldValue('#billing_state', nextBillingState, stateTriggerChange);
        setFieldValue('#shipping_state', nextShippingState, stateTriggerChange);
      }

      if (!addressState) {
        return;
      }

      isApplyingWooSync = true;
      shipping = addressState.shipping;
      wooAddress = shipping;
      billingCountry = normalizeCountryForWoo('#billing_country', wooAddress.country);
      shippingCountry = normalizeCountryForWoo('#shipping_country', shipping.country);
      $billingCountryField = $('#billing_country').first();
      $shippingCountryField = $('#shipping_country').first();

      setFieldValue('#billing_address_1', wooAddress.line1, false);
      setFieldValue('#billing_address_2', wooAddress.line2, false);
      setFieldValue('#billing_city', wooAddress.city, false);
      setFieldValue('#billing_postcode', wooAddress.zip, false);
      billingCountryChanged = setFieldValue('#billing_country', billingCountry, false);

      setCheckboxValue('#ship-to-different-address-checkbox', false, false);

      setFieldValue('#shipping_address_1', shipping.line1, false);
      setFieldValue('#shipping_address_2', shipping.line2, false);
      setFieldValue('#shipping_city', shipping.city, false);
      setFieldValue('#shipping_postcode', shipping.zip, false);
      shippingCountryChanged = setFieldValue('#shipping_country', shippingCountry, false);

      if (triggerChange) {
        if (billingCountryChanged && $billingCountryField.length) {
          $billingCountryField.trigger('change');
        }

        if (shippingCountryChanged && $shippingCountryField.length) {
          $shippingCountryField.trigger('change');
        }
      }

      applyStateValues(false);

      if (billingCountryChanged || shippingCountryChanged) {
        window.setTimeout(function () {
          applyStateValues(false);
        }, 0);

        window.setTimeout(function () {
          applyStateValues(false);
        }, 120);
      }

      isApplyingWooSync = false;
    }

    function getWooFieldValue(selector) {
      var $field = $(selector).first();
      var currentValue;

      if (!$field.length) {
        return '';
      }

      currentValue = $field.val();

      if (Array.isArray(currentValue)) {
        currentValue = currentValue[0] || '';
      }

      return String(currentValue == null ? '' : currentValue).trim();
    }

    function syncStoreFromWooFields() {
      var currentState;
      var currentAddressState;
      var existingBilling;
      var sameBillingShipping;
      var shipping;
      var billing;
      var nextManualAddress;

      if (!store || typeof store.setState !== 'function' || isApplyingWooSync) {
        return;
      }

      currentState = getState();
      currentAddressState = getAddressState();
      existingBilling = currentAddressState ? normalizeAddress(currentAddressState.billing) : normalizeAddress(null);
      sameBillingShipping = currentAddressState ? !!currentAddressState.sameBillingShipping : true;
      shipping = normalizeAddress({
        line1: getWooFieldValue('#billing_address_1'),
        line2: getWooFieldValue('#billing_address_2'),
        city: getWooFieldValue('#billing_city'),
        state: getWooFieldValue('#billing_state'),
        zip: getWooFieldValue('#billing_postcode'),
        country: getWooFieldValue('#billing_country')
      });

      if (addressIsEmpty(shipping)) {
        return;
      }

      billing = sameBillingShipping ? normalizeAddress(shipping) : existingBilling;
      nextManualAddress = {
        sameBillingShipping: sameBillingShipping,
        shipping: shipping,
        billing: billing
      };

      if (JSON.stringify(currentState.manualAddress || null) === JSON.stringify(nextManualAddress)) {
        return;
      }

      suppressNextRefresh = true;
      store.setState({
        selectedAddressId: currentState.selectedAddressId || 0,
        selectedAddress: currentState.selectedAddress || null,
        manualAddress: nextManualAddress,
        deferWooRefresh: false
      });
    }

    function getEnclosingForm() {
      var $form = paymentRoot ? $(paymentRoot).closest('form') : $();

      if ($form.length) {
        return $form.first();
      }

      return $('.kp-legacy-checkout').first().closest('form');
    }

    function isAjaxCheckoutForm($form) {
      return !!(
        $form &&
        $form.length &&
        $form.hasClass('checkout') &&
        !getCheckoutConfig().is_pay_page
      );
    }

    function isDirectPayForm($form) {
      return !!(
        $form &&
        $form.length &&
        (
          !!getCheckoutConfig().is_pay_page ||
          $form.find('button[name="woocommerce_pay"], input[name="woocommerce_pay"], input[name="woocommerce_change_payment"]').length > 0
        )
      );
    }

    function triggerCheckoutRefresh() {
      if (isAjaxCheckoutForm(getEnclosingForm())) {
        $(document.body).trigger('update_checkout');
      }
    }

    function performSync(triggerRefresh) {
      syncContactFields(triggerRefresh);
      syncAddressFields(triggerRefresh);

      if (triggerRefresh) {
        triggerCheckoutRefresh();
      }
    }

    function getSyncFingerprint() {
      var state = getState();
      var contactState = state.contact || {};
      var addressState = getAddressState();

      return JSON.stringify({
        deferWooRefresh: !!state.deferWooRefresh,
        contact: {
          firstName: String(contactState.firstName || ''),
          lastName: String(contactState.lastName || ''),
          email: String(contactState.email || ''),
          phone: String(contactState.phone || ''),
          company: String(contactState.company || '')
        },
        address: addressState ? {
          shipping: addressState.shipping || {}
        } : null
      });
    }

    function getRefreshFingerprint() {
      var addressState = getAddressState();

      return JSON.stringify({
        address: addressState ? {
          shipping: {
            line1: String((addressState.shipping && addressState.shipping.line1) || ''),
            city: String((addressState.shipping && addressState.shipping.city) || ''),
            state: String((addressState.shipping && addressState.shipping.state) || ''),
            zip: String((addressState.shipping && addressState.shipping.zip) || ''),
            country: String((addressState.shipping && addressState.shipping.country) || '')
          }
        } : null
      });
    }

    function scheduleSync(triggerRefresh) {
      window.clearTimeout(syncTimer);
      syncTimer = window.setTimeout(function () {
        performSync(triggerRefresh);
      }, 160);
    }

    function standardCheckoutBridgeEnabled() {
      var checkout = getCheckoutConfig();

      return !!checkout.uses_standard_checkout;
    }

    function selectedSavedAddressSkipsWooRefresh(state) {
      var currentState = state || getState();
      var selectedAddressId = parseInt(currentState.selectedAddressId || '0', 10) || 0;

      return !!(
        selectedAddressId > 0 &&
        currentState.manualAddressAffectsCheckout === false
      );
    }

    function clearTokenizedHiddenInputs($form) {
      if (!$form || !$form.length) {
        return;
      }

      $form.find(tokenizedInputSelector).remove();
    }

    function setTokenizedHiddenInput($form, name, value) {
      var selector;
      var $input;

      if (!$form || !$form.length || !name) {
        return;
      }

      selector = tokenizedInputSelector + '[name="' + String(name).replace(/"/g, '\\"') + '"]';
      $input = $form.find(selector).first();

      if (!$input.length) {
        $input = $('<input>', {
          type: 'hidden',
          name: name
        });
        $input.attr('data-krepling-legacy-tokenized-input', '1');
        $form.append($input);
      }

      $input.val(value == null ? '' : String(value));
    }

    function setPlaceOrderBusy(isBusy) {
      var $submitButton = getEnclosingForm().find('button#place_order, button[name="woocommerce_pay"], input[type="submit"]').first();

      if (!$submitButton.length) {
        return;
      }

      $submitButton.prop('disabled', !!isBusy);
      $submitButton.toggleClass('is-busy', !!isBusy);
      $submitButton.attr('aria-busy', isBusy ? 'true' : 'false');
    }

    function buildStandardCheckoutFormState() {
      var currentState = getState();
      var checkout = getCheckoutConfig();
      var auth = getAuthConfig();
      var contactSubmission;
      var manualAddressSubmission;
      var signupSubmission;
      var selectedAddressId = parseInt(currentState.selectedAddressId || '0', 10) || 0;

      if (contact && typeof contact.getSubmissionData === 'function') {
        contactSubmission = contact.getSubmissionData();

        if (!contactSubmission.valid) {
          return {
            valid: false,
            message: contactSubmission.message || 'Enter valid contact details.'
          };
        }
      }

      if (checkout.show_address_section !== false && addresses && typeof addresses.getSubmissionData === 'function') {
        if (
          auth.is_authenticated &&
          parseInt(auth.saved_addresses_count || 0, 10) > 0 &&
          !selectedAddressId
        ) {
          return {
            valid: false,
            message: 'Select the delivery address to make payment.'
          };
        }

        if (!selectedAddressId) {
          manualAddressSubmission = addresses.getSubmissionData();

          if (!manualAddressSubmission.valid) {
            return {
              valid: false,
              message: manualAddressSubmission.message || 'Enter a valid address.'
            };
          }
        }
      }

      if (signup && typeof signup.getSubmissionData === 'function') {
        signupSubmission = signup.getSubmissionData();

        if (!signupSubmission.valid) {
          return {
            valid: false,
            message: signupSubmission.message || 'Verify your email address before continuing.'
          };
        }
      }

      performSync(false);

      return {
        valid: true,
        signupPayload: signupSubmission ? (signupSubmission.payload || {}) : {}
      };
    }

    function applyTokenizedPaymentDataToForm($form, paymentData) {
      var values = paymentData || {};

      clearTokenizedHiddenInputs($form);

      setTokenizedHiddenInput($form, 'hosted_fields_tokenized', '1');
      setTokenizedHiddenInput($form, 'payment_source', 'new_card');
      setTokenizedHiddenInput($form, 'wc-krepling-payment-token', 'new');
      setTokenizedHiddenInput($form, 'customerId', values.customerId || values.customer_id || '');
      setTokenizedHiddenInput($form, 'customer_id', values.customer_id || values.customerId || '');
      setTokenizedHiddenInput($form, 'paymentMethodId', values.paymentMethodId || values.payment_method_id || '');
      setTokenizedHiddenInput($form, 'payment_method_id', values.payment_method_id || values.paymentMethodId || '');
      setTokenizedHiddenInput($form, 'newPaymentMethodId', values.paymentMethodId || values.payment_method_id || '');
      setTokenizedHiddenInput($form, 'new_payment_method_id', values.payment_method_id || values.paymentMethodId || '');
      setTokenizedHiddenInput($form, 'card_holder_name', values.card_holder_name || '');
      setTokenizedHiddenInput($form, 'krepling_customer_card_name', values.krepling_customer_card_name || values.card_holder_name || '');
      setTokenizedHiddenInput($form, 'payment_card_type', values.payment_card_type || values.card_brand || '');
      setTokenizedHiddenInput($form, 'card_brand', values.card_brand || values.payment_card_type || '');
      setTokenizedHiddenInput($form, 'card_last4', values.card_last4 || '');
      setTokenizedHiddenInput($form, 'card_expiry_month', values.card_expiry_month || '');
      setTokenizedHiddenInput($form, 'card_expiry_year', values.card_expiry_year || '');
    }

    function applySignupDataToForm($form, signupPayload) {
      var payload = signupPayload || {};

      setTokenizedHiddenInput($form, 'signup_required', payload.signup_required || '');
      setTokenizedHiddenInput($form, 'signup_email_verified', payload.signup_email_verified || '');
      setTokenizedHiddenInput($form, 'signup_verified_email', payload.signup_verified_email || '');
      setTokenizedHiddenInput($form, 'signup_identifier_type', payload.signup_identifier_type || '');
      setTokenizedHiddenInput($form, 'signup_normalized_identifier', payload.signup_normalized_identifier || '');
      setTokenizedHiddenInput($form, 'signup_country_iso2', payload.signup_country_iso2 || '');
    }

    function continueWooSubmit($form, submitMode) {
      submitInFlight = false;
      setPlaceOrderBusy(false);
      showPaymentStatus('Secure card details ready. Completing checkout…');

      if (submitMode === 'ajax-checkout') {
        $form.data('kreplingLegacyBypassSubmit', '1');
        $form.trigger('submit');
        return;
      }

      if (
        window.HTMLFormElement &&
        window.HTMLFormElement.prototype &&
        typeof window.HTMLFormElement.prototype.submit === 'function'
      ) {
        window.HTMLFormElement.prototype.submit.call($form.get(0));
        return;
      }

      $form.get(0).submit();
    }

    function handleStandardCheckoutSubmit($form, submitMode) {
      var currentState = getState();
      var mode = currentState.paymentMode || 'new';
      var currentFormState;

      if (!$form || !$form.length) {
        return true;
      }

      if ($form.data('kreplingLegacyBypassSubmit') === '1') {
        $form.data('kreplingLegacyBypassSubmit', '0');
        return true;
      }

      if (!standardCheckoutBridgeEnabled()) {
        return true;
      }

      if (submitInFlight) {
        return false;
      }

      clearTokenizedHiddenInputs($form);
      currentFormState = buildStandardCheckoutFormState();

      if (!currentFormState.valid) {
        showFormProblem(currentFormState.message);
        return false;
      }

      if (mode !== 'new') {
        showPaymentError('This subscription checkout requires a newly tokenized card. Switch to the new-card entry above.');
        return false;
      }

      if (!hostedFields || typeof hostedFields.isEnabled !== 'function' || !hostedFields.isEnabled()) {
        showPaymentError('Secure card fields are unavailable right now.');
        return false;
      }

      submitInFlight = true;
      clearPaymentMessages();
      showPaymentStatus('Securing your card details…');
      setPlaceOrderBusy(true);

      hostedFields.tokenize().then(function (paymentData) {
        applyTokenizedPaymentDataToForm($form, paymentData);
        applySignupDataToForm($form, currentFormState.signupPayload || {});
        continueWooSubmit($form, submitMode);
      }).catch(function (error) {
        submitInFlight = false;
        setPlaceOrderBusy(false);
        if (!error || error.message !== 'Validation failed') {
          showFormProblem(error && error.message ? String(error.message).trim() : 'Secure card tokenization failed.');
        }
      });

      return false;
    }

    function bindStandardCheckoutSubmitBridge() {
      var $form = getEnclosingForm();

      if (!$form.length) {
        return;
      }

      $form.off('.kreplingLegacyStandardCheckoutBridge');

      if (isAjaxCheckoutForm($form)) {
        $form.on('checkout_place_order_krepling.kreplingLegacyStandardCheckoutBridge', function () {
          return handleStandardCheckoutSubmit($form, 'ajax-checkout');
        });
      }

      if (standardCheckoutBridgeEnabled() && isDirectPayForm($form)) {
        $form.on('submit.kreplingLegacyStandardCheckoutBridge', function (event) {
          var result;

          if ($form.data('kreplingLegacyBypassSubmit') === '1') {
            $form.data('kreplingLegacyBypassSubmit', '0');
            return true;
          }

          result = handleStandardCheckoutSubmit($form, 'direct-pay');

          if (result === false) {
            event.preventDefault();
          }

          return result;
        });
      }
    }

    function bindWooFieldSyncEvents() {
      // "Hide Address": WooCommerce's own fields own the destination, so never sync it or hold Pay for it.
      if (getCheckoutConfig().show_address_section !== false && !standardCheckoutBridgeEnabled() && !getEnclosingForm().length) {
        namespace.bindCartDestination(paymentRoot, store, getAddressState, options.summary);
      }
      $(document.body)
        .off('.kreplingLegacyCheckoutBridgeSync')
        .on(
          'updated_checkout.kreplingLegacyCheckoutBridgeSync init_checkout.kreplingLegacyCheckoutBridgeSync country_to_state_changed.kreplingLegacyCheckoutBridgeSync',
          function () {
            scheduleSync(false);
          }
        );

      $(document)
        .off('.kreplingLegacyCheckoutBridgeWooFields')
        .on(
          'change.kreplingLegacyCheckoutBridgeWooFields',
          '#billing_address_1, #billing_address_2, #billing_city, #billing_state, #billing_postcode, #billing_country',
          function () {
            if (isApplyingWooSync) {
              return;
            }

            syncStoreFromWooFields();
          }
        );
    }

    function bind() {
      lastSyncFingerprint = getSyncFingerprint();
      lastRefreshFingerprint = getRefreshFingerprint();
      performSync(false);
      bindStandardCheckoutSubmitBridge();
      bindWooFieldSyncEvents();

      if (store && typeof store.subscribe === 'function') {
        store.subscribe(function () {
          var currentState = getState();
          var deferWooRefresh = !!currentState.deferWooRefresh;
          var skipWooRefresh = selectedSavedAddressSkipsWooRefresh(currentState);
          var nextFingerprint = getSyncFingerprint();
          var nextRefreshFingerprint = getRefreshFingerprint();
          var shouldTriggerRefresh;

          if (nextFingerprint === lastSyncFingerprint) {
            return;
          }

          shouldTriggerRefresh = !deferWooRefresh && !skipWooRefresh && nextRefreshFingerprint !== lastRefreshFingerprint;

          if (suppressNextRefresh) {
            shouldTriggerRefresh = false;
          }

          lastSyncFingerprint = nextFingerprint;

          if (!deferWooRefresh || suppressNextRefresh || skipWooRefresh) {
            lastRefreshFingerprint = nextRefreshFingerprint;
          }

          suppressNextRefresh = false;

          scheduleSync(shouldTriggerRefresh);
        });
      }
    }

    return {
      bind: bind
    };
  }

  namespace.createCheckoutBridgeController = createCheckoutBridgeController;
})(window, window.jQuery);
