(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createAddressesController(options) {
    var addressRoot = options.addressRoot;
    var checkoutView = addressRoot ? addressRoot.closest('[data-kp-checkout-view]') : document;
    var api = options.api || namespace.api;
    var store = options.store;
    var manageMode = 'add';
    var editAddressId = 0;

    function queryWithinCheckout(selector) {
      var node = addressRoot ? addressRoot.querySelector(selector) : null;

      if (node) {
        return node;
      }

      return checkoutView ? checkoutView.querySelector(selector) : null;
    }

    var elements = {
      toggle: addressRoot ? addressRoot.querySelector('[data-kp-address-toggle]') : null,
      panel: addressRoot ? addressRoot.querySelector('[data-kp-address-panel]') : null,
      cards: addressRoot ? addressRoot.querySelectorAll('[data-kp-address-card]') : [],
      shippingSummary: addressRoot ? addressRoot.querySelector('[data-kp-address-shipping-summary]') : null,
      billingSummary: addressRoot ? addressRoot.querySelector('[data-kp-address-billing-summary]') : null,
      error: addressRoot ? addressRoot.querySelector('[data-kp-address-error]') : null,
      status: addressRoot ? addressRoot.querySelector('[data-kp-address-status]') : null,
      manualForm: addressRoot ? addressRoot.querySelector('[data-kp-manual-address-form]') : null,
      manageForm: addressRoot ? addressRoot.querySelector('[data-kp-address-manage-form]') : null,
      manualBillingPanel: queryWithinCheckout('[data-kp-manual-billing-panel]'),
      sameBilling: queryWithinCheckout('[data-kp-same-billing]'),
      addButton: addressRoot ? addressRoot.querySelector('[data-kp-address-add]') : null,
      editButton: addressRoot ? addressRoot.querySelector('[data-kp-address-edit]') : null,
      saveButton: addressRoot ? addressRoot.querySelector('[data-kp-address-save]') : null,
      saveLabel: addressRoot ? addressRoot.querySelector('[data-kp-address-save-label]') : null,
      cancelButton: addressRoot ? addressRoot.querySelector('[data-kp-address-cancel]') : null,
      setDefaultButton: addressRoot ? addressRoot.querySelector('[data-kp-address-set-default]') : null,
      removeButton: addressRoot ? addressRoot.querySelector('[data-kp-address-remove]') : null,
      manageTitle: addressRoot ? addressRoot.querySelector('[data-kp-address-manage-title]') : null,
      manageCopy: addressRoot ? addressRoot.querySelector('[data-kp-address-manage-copy]') : null,
      shippingLine1: addressRoot ? addressRoot.querySelector('[data-kp-shipping-line1]') : null,
      shippingLine2Field: addressRoot ? addressRoot.querySelector('[data-kp-shipping-line2-field]') : null,
      shippingLine2Toggle: addressRoot ? addressRoot.querySelector('[data-kp-shipping-line2-toggle]') : null,
      shippingLine2ToggleRow: addressRoot ? addressRoot.querySelector('[data-kp-shipping-line2-toggle-row]') : null,
      shippingLine2: addressRoot ? addressRoot.querySelector('[data-kp-shipping-line2]') : null,
      guestSearchForm: addressRoot ? addressRoot.querySelector('#address-form') : null,
      guestSearchInput: addressRoot ? addressRoot.querySelector('#registerSearchAddress') : null,
      guestSearchLine2Field: addressRoot ? addressRoot.querySelector('#additional_information') : null,
      guestSearchLine2: addressRoot ? addressRoot.querySelector('#registerUnitAddress') : null,
      guestSearchLine2Toggle: addressRoot ? addressRoot.querySelector('#addinformation_button') : null,
      guestSearchLine2ToggleRow: addressRoot ? addressRoot.querySelector('.add_additional_unitAddress') : null,
      guestManualForm: addressRoot ? addressRoot.querySelector('#address-form2') : null,
      guestManualModeEnter: addressRoot ? addressRoot.querySelector('#cantFind-button') : null,
      guestManualModeSearch: addressRoot ? addressRoot.querySelector('#searchAddress') : null,
      shippingCity: addressRoot ? addressRoot.querySelector('[data-kp-shipping-city]') : null,
      shippingState: addressRoot ? addressRoot.querySelector('[data-kp-shipping-state]') : null,
      shippingZip: addressRoot ? addressRoot.querySelector('[data-kp-shipping-zip]') : null,
      shippingCountry: addressRoot ? addressRoot.querySelector('[data-kp-shipping-country]') : null,
      billingLine1: queryWithinCheckout('[data-kp-billing-line1]'),
      billingLine2Field: queryWithinCheckout('[data-kp-billing-line2-field]'),
      billingLine2Toggle: queryWithinCheckout('[data-kp-billing-line2-toggle]'),
      billingLine2ToggleRow: queryWithinCheckout('[data-kp-billing-line2-toggle-row]'),
      billingLine2: queryWithinCheckout('[data-kp-billing-line2]'),
      billingCity: queryWithinCheckout('[data-kp-billing-city]'),
      billingState: queryWithinCheckout('[data-kp-billing-state]'),
      billingZip: queryWithinCheckout('[data-kp-billing-zip]'),
      billingCountry: queryWithinCheckout('[data-kp-billing-country]')
    };

    if (elements.guestManualForm) {
      elements.manualForm = elements.guestManualForm;
      elements.shippingLine1 = elements.guestManualForm.querySelector('[data-kp-shipping-line1]') || elements.shippingLine1;
      elements.shippingLine2Field = elements.guestManualForm.querySelector('[data-kp-shipping-line2-field]') || elements.shippingLine2Field;
      elements.shippingLine2Toggle = elements.guestManualForm.querySelector('[data-kp-shipping-line2-toggle]') || elements.shippingLine2Toggle;
      elements.shippingLine2ToggleRow = elements.guestManualForm.querySelector('[data-kp-shipping-line2-toggle-row]') || elements.shippingLine2ToggleRow;
      elements.shippingLine2 = elements.guestManualForm.querySelector('[data-kp-shipping-line2]') || elements.shippingLine2;
      elements.shippingCity = elements.guestManualForm.querySelector('[data-kp-shipping-city]') || elements.shippingCity;
      elements.shippingState = elements.guestManualForm.querySelector('[data-kp-shipping-state]') || elements.shippingState;
      elements.shippingZip = elements.guestManualForm.querySelector('[data-kp-shipping-zip]') || elements.shippingZip;
      elements.shippingCountry = elements.guestManualForm.querySelector('[data-kp-shipping-country]') || elements.shippingCountry;
    }

    if (elements.manualBillingPanel) {
      elements.billingLine1 = elements.manualBillingPanel.querySelector('[data-kp-billing-line1]') || elements.billingLine1;
      elements.billingLine2Field = elements.manualBillingPanel.querySelector('[data-kp-billing-line2-field]') || elements.billingLine2Field;
      elements.billingLine2Toggle = elements.manualBillingPanel.querySelector('[data-kp-billing-line2-toggle]') || elements.billingLine2Toggle;
      elements.billingLine2ToggleRow = elements.manualBillingPanel.querySelector('[data-kp-billing-line2-toggle-row]') || elements.billingLine2ToggleRow;
      elements.billingLine2 = elements.manualBillingPanel.querySelector('[data-kp-billing-line2]') || elements.billingLine2;
      elements.billingCity = elements.manualBillingPanel.querySelector('[data-kp-billing-city]') || elements.billingCity;
      elements.billingState = elements.manualBillingPanel.querySelector('[data-kp-billing-state]') || elements.billingState;
      elements.billingZip = elements.manualBillingPanel.querySelector('[data-kp-billing-zip]') || elements.billingZip;
      elements.billingCountry = elements.manualBillingPanel.querySelector('[data-kp-billing-country]') || elements.billingCountry;
    }

    function syncPanelHeight() {
      if (!elements.panel) {
        return;
      }

      elements.panel.style.setProperty('--kp-address-panel-height', elements.panel.scrollHeight + 'px');
    }

    function setExpanded(isExpanded) {
      if (!elements.toggle || !elements.panel || !addressRoot) {
        return;
      }

      addressRoot.setAttribute('data-kp-address-expanded', isExpanded ? 'true' : 'false');
      elements.toggle.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
      syncPanelHeight();
    }

    function toggleExpanded() {
      if (!elements.toggle) {
        return;
      }

      setExpanded(elements.toggle.getAttribute('aria-expanded') !== 'true');
    }

    function parseJsonAttribute(value) {
      if (!value) {
        return {};
      }

      try {
        return JSON.parse(value);
      } catch (error) {
        return {};
      }
    }

    function buildSummary(address) {
      var lines = [
        String(address.line1 || '').trim(),
        String(address.line2 || '').trim(),
        String(address.city || '').trim(),
        String(address.state || '').trim(),
        String(address.country || '').trim(),
        String(address.zip || '').trim()
      ];

      return lines.filter(function (part) {
        return part !== '';
      }).join(', ');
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
      setText(elements.error, message || 'Enter a valid address.');
    }

    function clearError() {
      setText(elements.error, '');
    }

    function showStatus(message) {
      clearError();
      setText(elements.status, message || '');
    }

    function clearStatus() {
      setText(elements.status, '');
    }

    function isSuccessfulAddressResponse(response) {
      var status = parseInt(response && response.status, 10);

      return status === 1 || status === 200 || status === 201 || status === 204;
    }

    function valueOf(node) {
      return node ? String(node.value || '').trim() : '';
    }

    function isAuthenticated() {
      var state = store.getState();
      var viewModel = state && state.viewModel ? state.viewModel : {};
      var auth = viewModel.auth || {};

      return !!auth.is_authenticated;
    }

    function manualAddressAffectsCheckout() {
      return !(isAuthenticated() && !!elements.manageForm);
    }

    function getShippingAddress() {
      return {
        line1: valueOf(elements.shippingLine1) || valueOf(elements.guestSearchInput),
        line2: valueOf(elements.shippingLine2) || valueOf(elements.guestSearchLine2),
        city: valueOf(elements.shippingCity),
        state: valueOf(elements.shippingState),
        zip: valueOf(elements.shippingZip),
        country: valueOf(elements.shippingCountry).toUpperCase()
      };
    }

    function getBillingAddress() {
      return {
        line1: valueOf(elements.billingLine1),
        line2: valueOf(elements.billingLine2),
        city: valueOf(elements.billingCity),
        state: valueOf(elements.billingState),
        zip: valueOf(elements.billingZip),
        country: valueOf(elements.billingCountry).toUpperCase()
      };
    }

    function setValue(node, value) {
      if (!node) {
        return;
      }

      node.value = value || '';
    }

    function syncShippingLine1Mirror(sourceNode) {
      var sourceValue = valueOf(sourceNode);

      if (sourceNode !== elements.guestSearchInput && elements.guestSearchInput && valueOf(elements.guestSearchInput) !== sourceValue) {
        elements.guestSearchInput.value = sourceValue;
      }

      if (sourceNode !== elements.shippingLine1 && elements.shippingLine1 && valueOf(elements.shippingLine1) !== sourceValue) {
        elements.shippingLine1.value = sourceValue;
      }
    }

    function syncShippingLine2Mirror(sourceNode) {
      var sourceValue = valueOf(sourceNode);

      if (sourceNode !== elements.guestSearchLine2 && elements.guestSearchLine2 && valueOf(elements.guestSearchLine2) !== sourceValue) {
        elements.guestSearchLine2.value = sourceValue;
      }

      if (sourceNode !== elements.shippingLine2 && elements.shippingLine2 && valueOf(elements.shippingLine2) !== sourceValue) {
        elements.shippingLine2.value = sourceValue;
      }
    }

    function applyShippingAddressValues(shipping) {
      var nextShipping = shipping || {};

      setValue(elements.guestSearchInput, String(nextShipping.line1 || '').trim());
      setValue(elements.guestSearchLine2, String(nextShipping.line2 || '').trim());
      setValue(elements.shippingLine1, String(nextShipping.line1 || '').trim());
      setValue(elements.shippingLine2, String(nextShipping.line2 || '').trim());
      setValue(elements.shippingCity, String(nextShipping.city || '').trim());
      setValue(elements.shippingState, String(nextShipping.state || '').trim());
      setValue(elements.shippingZip, String(nextShipping.zip || '').trim());
      setValue(elements.shippingCountry, String(nextShipping.country || '').trim().toUpperCase());
    }

    function applyBillingAddressValues(billing) {
      var nextBilling = billing || {};

      setValue(elements.billingLine1, String(nextBilling.line1 || '').trim());
      setValue(elements.billingLine2, String(nextBilling.line2 || '').trim());
      setValue(elements.billingCity, String(nextBilling.city || '').trim());
      setValue(elements.billingState, String(nextBilling.state || '').trim());
      setValue(elements.billingZip, String(nextBilling.zip || '').trim());
      setValue(elements.billingCountry, String(nextBilling.country || '').trim().toUpperCase());
    }

    function isShippingSourceNode(node) {
      return !!(
        node &&
        (
          node === elements.guestSearchInput ||
          node === elements.guestSearchLine2 ||
          node === elements.shippingLine1 ||
          node === elements.shippingLine2 ||
          node === elements.shippingCity ||
          node === elements.shippingState ||
          node === elements.shippingZip ||
          node === elements.shippingCountry
        )
      );
    }

    function isBillingSourceNode(node) {
      return !!(
        node &&
        (
          node === elements.billingLine1 ||
          node === elements.billingLine2 ||
          node === elements.billingCity ||
          node === elements.billingState ||
          node === elements.billingZip ||
          node === elements.billingCountry
        )
      );
    }

    function sameAddress(left, right) {
      var keys = ['line1', 'line2', 'city', 'state', 'zip', 'country'];

      return keys.every(function (key) {
        return String((left && left[key]) || '').trim() === String((right && right[key]) || '').trim();
      });
    }

    function addressIsEmpty(address) {
      return !address || ['line1', 'line2', 'city', 'state', 'zip', 'country'].every(function (key) {
        return String(address[key] || '').trim() === '';
      });
    }

    function markField(node, hasError) {
      if (!node) {
        return;
      }

      node.classList.toggle('is-error', !!hasError);
    }

    function clearFieldErrors() {
      [
        elements.shippingLine1,
        elements.guestSearchInput,
        elements.shippingCity,
        elements.shippingState,
        elements.shippingZip,
        elements.shippingCountry,
        elements.billingLine1,
        elements.billingCity,
        elements.billingState,
        elements.billingZip,
        elements.billingCountry
      ].forEach(function (node) {
        markField(node, false);
      });
    }

    function syncOptionalLine2Fields() {
      if (elements.shippingLine2Field) {
        elements.shippingLine2Field.hidden = valueOf(elements.shippingLine2) === '' && elements.shippingLine2Field.hidden !== false;
      }

      if (elements.billingLine2Field) {
        elements.billingLine2Field.hidden = valueOf(elements.billingLine2) === '' && elements.billingLine2Field.hidden !== false;
      }
    }

    function showOptionalLine2(fieldNode, inputNode, toggleRowNode) {
      if (!fieldNode) {
        return;
      }

      fieldNode.hidden = false;
      fieldNode.style.display = 'block';
      if (toggleRowNode) {
        toggleRowNode.hidden = true;
      }
      window.setTimeout(function () {
        if (inputNode) {
          inputNode.focus();
        }
      }, 0);
      syncPanelHeight();
    }

    function setDisplay(node, value) {
      if (!node) {
        return;
      }

      node.style.display = value;
    }

    function isVisible(node) {
      return !!(node && window.getComputedStyle(node).display !== 'none');
    }

    function enterGuestManualAddressMode() {
      if (!elements.guestSearchForm || !elements.guestManualForm) {
        return;
      }

      setDisplay(elements.guestSearchForm, 'none');
      setDisplay(elements.guestManualForm, 'block');
      elements.guestManualForm.style.marginBottom = '21px';
      setDisplay(elements.guestManualModeEnter, 'none');
      setDisplay(elements.guestManualModeSearch, 'block');

      setValue(elements.shippingLine1, valueOf(elements.guestSearchInput));
      setValue(elements.shippingLine2, valueOf(elements.guestSearchLine2));
      updateManualState(null, {
        deferWooRefresh: true
      });
      syncPanelHeight();
    }

    function enterGuestSearchAddressMode() {
      if (!elements.guestSearchForm || !elements.guestManualForm) {
        return;
      }

      setValue(elements.guestSearchInput, valueOf(elements.shippingLine1));
      setValue(elements.guestSearchLine2, valueOf(elements.shippingLine2));
      setDisplay(elements.guestManualForm, 'none');
      setDisplay(elements.guestSearchForm, 'block');
      setDisplay(elements.guestManualModeEnter, 'block');
      setDisplay(elements.guestManualModeSearch, 'none');
      updateManualState(null, {
        deferWooRefresh: true
      });
      syncPanelHeight();
    }

    function syncGuestAddressVisibility() {
      if (valueOf(elements.guestSearchLine2) !== '') {
        setDisplay(elements.guestSearchLine2Field, 'block');
        setDisplay(elements.guestSearchLine2ToggleRow, 'none');
      }

      if (isVisible(elements.guestManualForm)) {
        setDisplay(elements.guestSearchForm, 'none');
        setDisplay(elements.guestManualModeEnter, 'none');
        setDisplay(elements.guestManualModeSearch, 'block');
      } else {
        setDisplay(elements.guestSearchForm, 'block');
        setDisplay(elements.guestManualModeEnter, 'block');
        setDisplay(elements.guestManualModeSearch, 'none');
      }
    }

    function toggleBillingPanel() {
      var currentState = store.getState ? (store.getState() || {}) : {};
      var previousSameBilling = currentState.manualAddress
        ? !!currentState.manualAddress.sameBillingShipping
        : true;
      var isSameBilling = !!(elements.sameBilling && elements.sameBilling.checked);

      if (!isSameBilling && previousSameBilling) {
        applyBillingAddressValues(getShippingAddress());
      }

      if (elements.manualBillingPanel) {
        elements.manualBillingPanel.hidden = isSameBilling;
      }

      updateManualState(null, {
        deferWooRefresh: true
      });
      syncOptionalLine2Fields();
      syncPanelHeight();
    }

    function updateManualState(sourceNode, options) {
      var currentState = store.getState ? (store.getState() || {}) : {};
      var currentManualAddress = currentState.manualAddress || {};
      var nextOptions = options || {};
      var nextDeferWooRefresh = !!nextOptions.deferWooRefresh;
      var nextManualAddressAffectsCheckout = manualAddressAffectsCheckout();
      var sameBillingShipping = !!(elements.sameBilling && elements.sameBilling.checked);
      var shippingFromDom = getShippingAddress();
      var billingFromDom = getBillingAddress();
      var shipping = shippingFromDom;
      var billing = billingFromDom;
      var nextSelectedAddressId = isAuthenticated()
        ? (currentState.selectedAddressId || 0)
        : 0;
      var nextSelectedAddress = isAuthenticated()
        ? (currentState.selectedAddress || null)
        : null;
      var nextManualAddress;

      if (isBillingSourceNode(sourceNode) && !sameBillingShipping && currentManualAddress.shipping) {
        shipping = currentManualAddress.shipping;
        applyShippingAddressValues(shipping);
      }

      if (isShippingSourceNode(sourceNode) && !sameBillingShipping && currentManualAddress.billing) {
        billing = currentManualAddress.billing;
        applyBillingAddressValues(billing);
      }

      if (sameBillingShipping) {
        billing = {
          line1: shipping.line1,
          line2: shipping.line2,
          city: shipping.city,
          state: shipping.state,
          zip: shipping.zip,
          country: shipping.country
        };
      }

      nextManualAddress = {
        sameBillingShipping: sameBillingShipping,
        shipping: shipping,
        billing: billing
      };

      if (
        currentState.selectedAddressId === nextSelectedAddressId &&
        currentState.selectedAddress === nextSelectedAddress &&
        JSON.stringify(currentState.manualAddress || null) === JSON.stringify(nextManualAddress) &&
        !!currentState.deferWooRefresh === nextDeferWooRefresh &&
        (currentState.manualAddressAffectsCheckout !== false) === nextManualAddressAffectsCheckout
      ) {
        return;
      }

      store.setState({
        selectedAddressId: nextSelectedAddressId,
        selectedAddress: nextSelectedAddress,
        manualAddress: nextManualAddress,
        deferWooRefresh: nextDeferWooRefresh,
        manualAddressAffectsCheckout: nextManualAddressAffectsCheckout
      });
    }

    function validateAddress(address, fields, label, shouldShowErrors) {
      var shippingSearchInput = label === 'shipping' ? elements.guestSearchInput : null;

      if (!address.line1) {
        if (shouldShowErrors) {
          markField(shippingSearchInput || fields.line1, true);
        }
        return label === 'shipping' && shippingSearchInput
          ? 'Enter your shipping address.'
          : 'Enter your ' + label + ' address.';
      }

      if (!address.city) {
        if (shouldShowErrors) {
          markField(fields.city, true);
        }
        return 'Enter your city.';
      }

      if (!address.country) {
        if (shouldShowErrors) {
          markField(fields.country, true);
        }
        return 'Select your country.';
      }

      if (!address.zip) {
        if (shouldShowErrors) {
          markField(fields.zip, true);
        }
        return 'Enter your zip code.';
      }

      if (!address.state) {
        if (shouldShowErrors) {
          markField(fields.state, true);
        }
        return 'Select your state.';
      }

      return '';
    }

    function getSubmissionData(options) {
      var config = options || {};
      var showErrors = config.showErrors !== false;
      var syncState = config.syncState !== false;
      var isSameBilling;
      var shipping;
      var billing;
      var validationMessage;

      if (!elements.manualForm) {
        return {
          valid: true,
          payload: {}
        };
      }

      if (showErrors) {
        clearError();
        clearStatus();
        clearFieldErrors();
      }

      shipping = getShippingAddress();
      isSameBilling = !!(elements.sameBilling && elements.sameBilling.checked);
      billing = isSameBilling
        ? {
            line1: shipping.line1,
            line2: shipping.line2,
            city: shipping.city,
            state: shipping.state,
            zip: shipping.zip,
            country: shipping.country
          }
        : getBillingAddress();

      validationMessage = validateAddress(shipping, {
        line1: elements.shippingLine1,
        city: elements.shippingCity,
        state: elements.shippingState,
        zip: elements.shippingZip,
        country: elements.shippingCountry
      }, 'shipping', showErrors);

      if (!validationMessage && !isSameBilling && !config.shippingOnly) {
        validationMessage = validateAddress(billing, {
          line1: elements.billingLine1,
          city: elements.billingCity,
          state: elements.billingState,
          zip: elements.billingZip,
          country: elements.billingCountry
        }, 'billing', showErrors);
      }

      if (validationMessage) {
        if (showErrors) {
          showError(validationMessage);
        }

        return {
          valid: false,
          message: validationMessage
        };
      }

      if (syncState) {
        updateManualState();
      }

      return {
        valid: true,
        payload: {
          delivery_address_1: shipping.line1,
          delivery_address_2: shipping.line2,
          city: shipping.city,
          state: shipping.state,
          countryManually: shipping.country,
          zip_code: shipping.zip,
          is_sameBillingShipping: isSameBilling ? '1' : '0',
          billingAddress: billing.line1,
          billingAddress1: billing.line2,
          billingCity: billing.city,
          billingState: billing.state,
          billingCountry: billing.country,
          billingZip: billing.zip
        }
      };
    }

    function resetForm() {
      if (!elements.manualForm) {
        return;
      }

      [
        elements.guestSearchLine2,
        elements.shippingLine1,
        elements.shippingLine2,
        elements.shippingCity,
        elements.shippingState,
        elements.shippingZip,
        elements.shippingCountry,
        elements.billingLine1,
        elements.billingLine2,
        elements.billingCity,
        elements.billingState,
        elements.billingZip,
        elements.billingCountry
      ].forEach(function (node) {
        if (!node) {
          return;
        }

        node.value = '';
        markField(node, false);
      });

      if (elements.sameBilling) {
        elements.sameBilling.checked = true;
      }

      if (elements.shippingLine2Field) {
        elements.shippingLine2Field.hidden = true;
      }

      if (elements.shippingLine2ToggleRow) {
        elements.shippingLine2ToggleRow.hidden = false;
      }

      if (elements.billingLine2Field) {
        elements.billingLine2Field.hidden = true;
      }

      if (elements.billingLine2ToggleRow) {
        elements.billingLine2ToggleRow.hidden = false;
      }

      toggleBillingPanel();
    }

    function populateForm(address, explicitSameBilling) {
      var shipping = address && address.shipping ? address.shipping : {};
      var billing = address && address.billing ? address.billing : {};
      var useSameBilling = typeof explicitSameBilling === 'boolean'
        ? explicitSameBilling
        : (addressIsEmpty(billing) || sameAddress(shipping, billing));

      setValue(elements.guestSearchInput, String(shipping.line1 || '').trim());
      setValue(elements.guestSearchLine2, String(shipping.line2 || '').trim());
      setValue(elements.shippingLine1, String(shipping.line1 || '').trim());
      setValue(elements.shippingLine2, String(shipping.line2 || '').trim());
      setValue(elements.shippingCity, String(shipping.city || '').trim());
      setValue(elements.shippingState, String(shipping.state || '').trim());
      setValue(elements.shippingZip, String(shipping.zip || '').trim());
      setValue(elements.shippingCountry, String(shipping.country || '').trim().toUpperCase());

      setValue(elements.billingLine1, useSameBilling ? String(shipping.line1 || '').trim() : String(billing.line1 || '').trim());
      setValue(elements.billingLine2, useSameBilling ? String(shipping.line2 || '').trim() : String(billing.line2 || '').trim());
      setValue(elements.billingCity, useSameBilling ? String(shipping.city || '').trim() : String(billing.city || '').trim());
      setValue(elements.billingState, useSameBilling ? String(shipping.state || '').trim() : String(billing.state || '').trim());
      setValue(elements.billingZip, useSameBilling ? String(shipping.zip || '').trim() : String(billing.zip || '').trim());
      setValue(elements.billingCountry, useSameBilling ? String(shipping.country || '').trim().toUpperCase() : String(billing.country || '').trim().toUpperCase());

      if (elements.sameBilling) {
        elements.sameBilling.checked = useSameBilling;
      }

      if (elements.shippingLine2Field) {
        elements.shippingLine2Field.hidden = valueOf(elements.shippingLine2) === '';
      }

      if (elements.shippingLine2ToggleRow) {
        elements.shippingLine2ToggleRow.hidden = valueOf(elements.shippingLine2) !== '';
      }

      if (elements.billingLine2Field) {
        elements.billingLine2Field.hidden = valueOf(elements.billingLine2) === '';
      }

      if (elements.billingLine2ToggleRow) {
        elements.billingLine2ToggleRow.hidden = valueOf(elements.billingLine2) !== '';
      }

      clearFieldErrors();
      toggleBillingPanel();
    }

    function setManageMode(nextMode, selectedAddress) {
      var isEdit = nextMode === 'edit';

      manageMode = isEdit ? 'edit' : 'add';
      editAddressId = isEdit && selectedAddress ? parseInt(selectedAddress.id || '0', 10) || 0 : 0;

      setText(
        elements.manageTitle,
        isEdit ? 'Edit selected address' : 'Add a new address'
      );
      setText(
        elements.manageCopy,
        isEdit
          ? 'Update the selected saved address.'
          : 'Save a new address to this account.'
      );
      setText(
        elements.saveLabel,
        isEdit ? 'Update address' : 'Save address'
      );
    }

    function toggleManageForm(forceVisible) {
      var shouldShow = typeof forceVisible === 'boolean'
        ? forceVisible
        : !!(elements.manageForm && elements.manageForm.hidden);

      if (elements.manageForm) {
        elements.manageForm.hidden = !shouldShow;
      }

      if (elements.addButton) {
        elements.addButton.hidden = !!shouldShow;
      }

      if (elements.editButton) {
        elements.editButton.hidden = !!shouldShow;
      }

      if (shouldShow && elements.shippingLine1) {
        window.setTimeout(function () {
          elements.shippingLine1.focus();
        }, 0);
      }

      if (shouldShow) {
        setExpanded(true);
      } else {
        syncPanelHeight();
      }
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

    function setButtonBusy(node, isBusy) {
      if (!node) {
        return;
      }

      node.disabled = !!isBusy;
      node.classList.toggle('is-busy', !!isBusy);
      node.setAttribute('aria-busy', isBusy ? 'true' : 'false');
    }

    function buildAddressBookPayload() {
      var submission = getSubmissionData();
      var payload;

      if (!submission.valid) {
        return submission;
      }

      payload = submission.payload || {};

      return {
        valid: true,
        payload: {
          StreetAddress1: payload.delivery_address_1 || '',
          StreetAddress2: payload.delivery_address_2 || '',
          newCity: payload.city || '',
          newState: payload.state || '',
          newCountry: payload.countryManually || '',
          newZip: payload.zip_code || '',
          is_sameBillingShipping: payload.is_sameBillingShipping || '0',
          billingAddress: payload.billingAddress || '',
          billingAddress1: payload.billingAddress1 || '',
          billingCity: payload.billingCity || '',
          billingState: payload.billingState || '',
          billingCountry: payload.billingCountry || '',
          billingZip: payload.billingZip || ''
        }
      };
    }

    function reloadAfterSuccess(message) {
      showStatus(message || 'Address updated. Reloading…');

      window.setTimeout(function () {
        window.location.reload();
      }, 450);
    }

    function saveAddress() {
      var submission;
      var action;
      var payload;

      if (!isAuthenticated() || !api || typeof api.request !== 'function') {
        return;
      }

      submission = buildAddressBookPayload();

      if (!submission.valid) {
        return;
      }

      clearStatus();
      setButtonBusy(elements.saveButton, true);
      action = manageMode === 'edit' ? 'updateAddress' : 'addAddress';
      payload = $.extend({}, submission.payload);

      if (manageMode === 'edit') {
        payload = {
          addressID: editAddressId,
          newstreetaddress1: payload.StreetAddress1 || '',
          newstreetaddress2: payload.StreetAddress2 || '',
          ucity: payload.newCity || '',
          ustate: payload.newState || '',
          ucountry: payload.newCountry || '',
          uzip: payload.newZip || '',
          is_sameBillingShipping: payload.is_sameBillingShipping || '0',
          billingAddress: payload.billingAddress || '',
          billingAddress1: payload.billingAddress1 || '',
          billingCity: payload.billingCity || '',
          billingState: payload.billingState || '',
          billingCountry: payload.billingCountry || '',
          billingZip: payload.billingZip || ''
        };
      }

      api.request(action, payload)
        .done(function (rawResponse) {
          var response = parseResponse(rawResponse);

          setButtonBusy(elements.saveButton, false);

          if (isSuccessfulAddressResponse(response)) {
            reloadAfterSuccess(
              response.message || (
                manageMode === 'edit'
                  ? 'Address updated successfully.'
                  : 'Address saved successfully.'
              )
            );
            return;
          }

          showError(
            response.message || (
              manageMode === 'edit'
                ? 'Unable to update address.'
                : 'Unable to add address.'
            )
          );
        })
        .fail(function () {
          setButtonBusy(elements.saveButton, false);
          showError(manageMode === 'edit' ? 'Unable to update address.' : 'Unable to add address.');
        });
    }

    function setDefaultAddress() {
      var currentState = store.getState();

      if (!isAuthenticated() || !currentState.selectedAddressId || !api || typeof api.request !== 'function') {
        showError('Select the address you want to set as default.');
        return;
      }

      clearStatus();
      setButtonBusy(elements.setDefaultButton, true);

      api.request('setDefaultAddress', {
        addressID: currentState.selectedAddressId
      }).done(function (rawResponse) {
        var response = parseResponse(rawResponse);

        setButtonBusy(elements.setDefaultButton, false);

        if (isSuccessfulAddressResponse(response)) {
          reloadAfterSuccess(response.message || 'Default address updated.');
          return;
        }

        showError(response.message || 'Unable to set default address.');
      }).fail(function () {
        setButtonBusy(elements.setDefaultButton, false);
        showError('Unable to set default address.');
      });
    }

    function removeAddress() {
      var currentState = store.getState();

      if (!isAuthenticated() || !currentState.selectedAddressId || !api || typeof api.request !== 'function') {
        showError('Select the address you want to remove.');
        return;
      }

      if (!window.confirm('Remove the selected saved address?')) {
        return;
      }

      clearStatus();
      setButtonBusy(elements.removeButton, true);

      api.request('removeAddress', {
        addressID: currentState.selectedAddressId
      }).done(function (rawResponse) {
        var response = parseResponse(rawResponse);

        setButtonBusy(elements.removeButton, false);

        if (isSuccessfulAddressResponse(response)) {
          reloadAfterSuccess(response.message || 'Address removed successfully.');
          return;
        }

        showError(response.message || 'Unable to remove address.');
      }).fail(function () {
        setButtonBusy(elements.removeButton, false);
        showError('Unable to remove address.');
      });
    }

    function updateSummaries(selectedAddress) {
      var shippingAddress;
      var billingAddress;
      var billingSummaryAddress;

      if (!selectedAddress) {
        return;
      }

      shippingAddress = selectedAddress.shipping || {};
      billingAddress = selectedAddress.billing || {};
      billingSummaryAddress = addressIsEmpty(billingAddress) || sameAddress(shippingAddress, billingAddress)
        ? shippingAddress
        : billingAddress;

      if (elements.shippingSummary) {
        elements.shippingSummary.textContent = buildSummary(shippingAddress);
      }

      if (elements.billingSummary) {
        elements.billingSummary.textContent = buildSummary(billingSummaryAddress);
      }

      syncPanelHeight();
    }

    function selectCard(cardNode, options) {
      var currentState;
      var preserveManualAddress;
      var nextManualAddress;
      var selectedAddress;

      if (!cardNode) {
        return;
      }

      currentState = store.getState ? (store.getState() || {}) : {};
      preserveManualAddress = !!(options && options.preserveManualAddress);
      nextManualAddress = preserveManualAddress ? (currentState.manualAddress || null) : null;

      Array.prototype.forEach.call(elements.cards, function (node) {
        var isActive = node === cardNode;

        node.classList.toggle('is-active', isActive);
        node.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      });

      selectedAddress = {
        id: parseInt(cardNode.getAttribute('data-kp-address-id') || '0', 10) || 0,
        label: cardNode.getAttribute('data-kp-address-label') || '',
        shipping: parseJsonAttribute(cardNode.getAttribute('data-kp-address-shipping')),
        billing: parseJsonAttribute(cardNode.getAttribute('data-kp-address-billing'))
      };

      updateSummaries(selectedAddress);
      store.setState({
        selectedAddressId: selectedAddress.id,
        selectedAddress: selectedAddress,
        manualAddress: nextManualAddress,
        manualAddressAffectsCheckout: false
      });

      if (!preserveManualAddress && elements.manageForm && !elements.manageForm.hidden && manageMode === 'edit') {
        setManageMode('edit', selectedAddress);
        populateForm(selectedAddress);
      }
    }

    function bind() {
      if (elements.cards && elements.cards.length) {
        var currentState = store.getState ? (store.getState() || {}) : {};
        var preferredCard = null;
        var preserveManualAddress = !!(
          currentState.manualAddress &&
          (
            !addressIsEmpty(currentState.manualAddress.shipping) ||
            !addressIsEmpty(currentState.manualAddress.billing)
          )
        );

        Array.prototype.forEach.call(elements.cards, function (cardNode) {
          $(cardNode)
            .off('.kreplingLegacyAddress')
            .on('click.kreplingLegacyAddress', function () {
              clearStatus();
              clearError();
              selectCard(cardNode);
            });

          if (
            !preferredCard &&
            currentState.selectedAddressId &&
            parseInt(cardNode.getAttribute('data-kp-address-id') || '0', 10) === currentState.selectedAddressId
          ) {
            preferredCard = cardNode;
          }
        });

        selectCard(
          preferredCard ||
          addressRoot.querySelector('[data-kp-address-card].is-active') ||
          elements.cards[0],
          {
            preserveManualAddress: preserveManualAddress
          }
        );
      }

      if (elements.toggle) {
        $(elements.toggle)
          .off('.kreplingLegacyAddressAccordion')
          .on('click.kreplingLegacyAddressAccordion', function (event) {
            event.preventDefault();
            toggleExpanded();
          })
          .on('keydown.kreplingLegacyAddressAccordion', function (event) {
            if (event.key === 'Enter' || event.key === ' ') {
              event.preventDefault();
              toggleExpanded();
            }
          });
      }

      if (elements.manualForm) {
        var currentState = store.getState ? (store.getState() || {}) : {};

        [
          elements.guestSearchInput,
          elements.guestSearchLine2,
          elements.shippingLine1,
          elements.shippingLine2,
          elements.shippingCity,
          elements.shippingState,
          elements.shippingZip,
          elements.shippingCountry,
          elements.billingLine1,
          elements.billingLine2,
          elements.billingCity,
          elements.billingState,
          elements.billingZip,
          elements.billingCountry
        ].forEach(function (node) {
          if (!node) {
            return;
          }

          $(node)
            .off('.kreplingLegacyManualAddress')
            .on('input.kreplingLegacyManualAddress', function () {
              clearStatus();
              clearError();
              markField(node, false);

              if (node === elements.guestSearchInput || node === elements.shippingLine1) {
                syncShippingLine1Mirror(node);
              }

              if (node === elements.guestSearchLine2 || node === elements.shippingLine2) {
                syncShippingLine2Mirror(node);
              }

              updateManualState(node, {
                deferWooRefresh: true
              });
            })
            .on('change.kreplingLegacyManualAddress', function () {
              clearStatus();
              clearError();
              markField(node, false);

              if (node === elements.guestSearchInput || node === elements.shippingLine1) {
                syncShippingLine1Mirror(node);
              }

              if (node === elements.guestSearchLine2 || node === elements.shippingLine2) {
                syncShippingLine2Mirror(node);
              }

              updateManualState(node, {
                deferWooRefresh: false
              });
            });
        });

        if (elements.sameBilling) {
          $(elements.sameBilling)
            .off('.kreplingLegacyManualAddress')
            .on('change.kreplingLegacyManualAddress', function () {
              clearStatus();
              clearError();
              clearFieldErrors();
              toggleBillingPanel();
              updateManualState(null, {
                deferWooRefresh: false
              });
            });
        }

        if (elements.shippingLine2Toggle) {
          $(elements.shippingLine2Toggle)
            .off('.kreplingLegacyManualAddressToggle')
            .on('click.kreplingLegacyManualAddressToggle', function (event) {
              event.preventDefault();
              showOptionalLine2(elements.shippingLine2Field, elements.shippingLine2, elements.shippingLine2ToggleRow);
            });
        }

        if (elements.guestSearchLine2Toggle) {
          $(elements.guestSearchLine2Toggle)
            .off('.kreplingLegacyGuestSearchLine2')
            .on('click.kreplingLegacyGuestSearchLine2', function (event) {
              event.preventDefault();
              showOptionalLine2(elements.guestSearchLine2Field, elements.guestSearchLine2, elements.guestSearchLine2ToggleRow);
            });
        }

        if (elements.guestManualModeEnter) {
          $(elements.guestManualModeEnter)
            .off('.kreplingLegacyGuestManualMode')
            .on('click.kreplingLegacyGuestManualMode', function (event) {
              event.preventDefault();
              enterGuestManualAddressMode();
            });
        }

        if (elements.guestManualModeSearch) {
          $(elements.guestManualModeSearch)
            .off('.kreplingLegacyGuestManualMode')
            .on('click.kreplingLegacyGuestManualMode', function (event) {
              event.preventDefault();
              enterGuestSearchAddressMode();
            });
        }

        if (elements.billingLine2Toggle) {
          $(elements.billingLine2Toggle)
            .off('.kreplingLegacyManualAddressToggle')
            .on('click.kreplingLegacyManualAddressToggle', function (event) {
              event.preventDefault();
              showOptionalLine2(elements.billingLine2Field, elements.billingLine2, elements.billingLine2ToggleRow);
            });
        }

        if (currentState.manualAddress) {
          populateForm(currentState.manualAddress, !!currentState.manualAddress.sameBillingShipping);
        }

        syncGuestAddressVisibility();
        toggleBillingPanel();
      }

      if (elements.addButton) {
        $(elements.addButton)
          .off('.kreplingLegacyAddressManage')
            .on('click.kreplingLegacyAddressManage', function () {
              clearStatus();
              clearError();
              setManageMode('add');
              resetForm();
              toggleManageForm(true);
            });
      }

      if (elements.editButton) {
        $(elements.editButton)
          .off('.kreplingLegacyAddressManage')
          .on('click.kreplingLegacyAddressManage', function () {
            var currentState = store.getState();
            var selectedAddress = currentState.selectedAddress;

            if (!selectedAddress || !currentState.selectedAddressId) {
              showError('Select the address you want to edit.');
              return;
            }

            clearStatus();
            clearError();
            setManageMode('edit', selectedAddress);
            populateForm(selectedAddress);
            toggleManageForm(true);
          });
      }

      if (elements.cancelButton) {
        $(elements.cancelButton)
          .off('.kreplingLegacyAddressManage')
          .on('click.kreplingLegacyAddressManage', function () {
            clearStatus();
            clearError();
            setManageMode('add');
            toggleManageForm(false);
          });
      }

      if (elements.saveButton) {
        $(elements.saveButton)
          .off('.kreplingLegacyAddressManage')
          .on('click.kreplingLegacyAddressManage', function () {
            saveAddress();
          });
      }

      if (elements.setDefaultButton) {
        $(elements.setDefaultButton)
          .off('.kreplingLegacyAddressManage')
          .on('click.kreplingLegacyAddressManage', function () {
            setDefaultAddress();
          });
      }

      if (elements.removeButton) {
        $(elements.removeButton)
          .off('.kreplingLegacyAddressManage')
          .on('click.kreplingLegacyAddressManage', function () {
            removeAddress();
          });
      }

      setManageMode('add');
      syncPanelHeight();
    }

    return {
      bind: bind,
      clearError: clearError,
      getSubmissionData: getSubmissionData,
      isReadyForPayment: function (options) {
        return getSubmissionData($.extend({}, options || {}, {
          showErrors: false,
          syncState: false
        })).valid;
      }
    };
  }

  namespace.createAddressesController = createAddressesController;
})(window, window.jQuery);
