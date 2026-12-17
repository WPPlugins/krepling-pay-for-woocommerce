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
    var smartIdentifier = options.smartIdentifier;
    var elements = {
      submitButton: paymentRoot ? paymentRoot.querySelector('[data-kp-payment-submit]') : null,
      error: paymentRoot ? paymentRoot.querySelector('[data-kp-payment-error]') : null,
      status: paymentRoot ? paymentRoot.querySelector('[data-kp-payment-status]') : null,
      // Layout feedback item 7: the "what still needs fixing" summary banner lives
      // at the top of the form (outside the payment section), so resolve it from
      // the whole checkout shell rather than the payment root.
      paymentValidation: shellRoot ? shellRoot.querySelector('[data-kp-payment-validation]') : null,
      savedCardsRoot: paymentRoot ? paymentRoot.querySelector('[data-kp-saved-cards-root]') : null,
      cardSummaryLine: paymentRoot ? paymentRoot.querySelector('[data-kp-card-summary-line]') : null,
      cardChangeToggle: paymentRoot ? paymentRoot.querySelector('[data-kp-card-change]') : null,
      savedCardButtons: paymentRoot ? paymentRoot.querySelectorAll('[data-kp-saved-card]') : [],
      savedCardDeleteButtons: paymentRoot ? paymentRoot.querySelectorAll('[data-kp-saved-card-delete]') : [],
      useNewCardButton: paymentRoot ? paymentRoot.querySelector('[data-kp-use-new-card]') : null,
      useSavedCardButton: paymentRoot ? paymentRoot.querySelector('[data-kp-use-saved-card]') : null,
      newCardPanel: paymentRoot ? paymentRoot.querySelector('[data-kp-new-card-panel]') : null,
      newCardCollapseRoot: paymentRoot ? paymentRoot.querySelector('[data-kp-card-collapse-root]') : null,
      newCardFields: paymentRoot ? paymentRoot.querySelector('[data-kp-card-fields]') : null,
      newCardSummary: paymentRoot ? paymentRoot.querySelector('[data-kp-newcard-summary]') : null,
      newCardSummaryLine: paymentRoot ? paymentRoot.querySelector('[data-kp-newcard-summary-line]') : null,
      newCardChange: paymentRoot ? paymentRoot.querySelector('[data-kp-newcard-change]') : null,
      savePaymentToggle: shellRoot ? shellRoot.querySelector('[data-kp-save-payment-toggle]') : null
    };
    // New-card "Pay with … / Change" collapse mirrors the guest-address one and is
    // drawer-only by design (the compact card visual lives in drawer.css). It is
    // purely visual: the hosted-field iframes stay mounted (collapsed via CSS, not
    // display:none / detach), and tokenization is never touched.
    var inDrawer = !!(paymentRoot && typeof paymentRoot.closest === 'function' && paymentRoot.closest('.kp-drawer'));
    var newCardCollapseEnabled = inDrawer &&
      !!elements.newCardCollapseRoot &&
      !!elements.newCardFields &&
      !!elements.newCardSummary;
    var newCardCollapseTimer = null;
    var newCardExpanding = false;
    var NEWCARD_COLLAPSE_DELAY = 3000;
    var defaultMode = elements.savedCardButtons && elements.savedCardButtons.length ? 'saved' : 'new';
    var submitButtonDefaultLabel = elements.submitButton
      ? String(elements.submitButton.tagName === 'INPUT' ? elements.submitButton.value : elements.submitButton.textContent || '').trim()
      : '';
    var isBusy = false;
    var lastReadinessState = null;
    // Observes the Sign in / Guest checkout tab attribute so validation warnings
    // can be cleared on a tab switch (layout feedback item 7).
    var tabObserver = null;

    function appendPaymentDebug(eventType, context) {
      if (namespace.api && typeof namespace.api.appendPaymentDebug === 'function') {
        namespace.api.appendPaymentDebug(eventType, context || {});
      }
    }

    function trackAnalytics(eventName, params) {
      if (namespace.analytics && typeof namespace.analytics.track === 'function') {
        namespace.analytics.track(eventName, params || {});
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

    // The label is re-applied on every hosted-field state change (e.g. the blur when the
    // shopper taps Pay). Rewriting it replaces the button's children mid-tap, and WebKit
    // (Safari / iOS) then drops the click, so only touch it when the text really changes.
    var initialModel = store.getState().viewModel;
    var currentSubmitButtonLabel = submitButtonDefaultLabel;

    function setSubmitButtonLabel(label) {
      if (!elements.submitButton) {
        return;
      }

      if (label === currentSubmitButtonLabel) {
        return;
      }
      currentSubmitButtonLabel = label;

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

    // A card saved with the store (My account → Payment methods), not on the Krepling account.
    function isStoreCard(savedCard) {
      return !!(savedCard && savedCard.source === 'store' && savedCard.wcTokenId);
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

      if (mode === 'saved' && isStoreCard(selectedSavedCard) && !auth.is_authenticated) {
        // Paying with a store card as a shopper not signed in to Krepling: the contact,
        // verification and delivery address are still needed (guest-style); no card fields.
        contactReady = !contact || typeof contact.isReadyForPayment !== 'function' || contact.isReadyForPayment();
        signupValidation = !signup || typeof signup.getSubmissionData !== 'function'
          ? {
              valid: true
            }
          : signup.getSubmissionData();
        addressReady = !addresses || typeof addresses.isReadyForPayment !== 'function' || addresses.isReadyForPayment();

        readiness = {
          ready: !!(contactReady && signupValidation.valid && addressReady),
          reason: !contactReady
            ? 'contact'
            : !signupValidation.valid
              ? 'signup-verification'
              : !addressReady
                ? 'address'
                : '',
          mode: mode,
          isBusy: isBusy,
          contactReady: contactReady,
          signupValidation: signupValidation,
          addressReady: addressReady,
          storeCard: true,
          selectedSavedCardId: selectedSavedCard.cardId || ''
        };

        lastReadinessState = readiness;
        return readiness;
      }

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

    /** Translated cart destination text (cart-destination.js), English fallback. */
    function destinationText(key, fallback) {
      var text = namespace.cartDestinationText || {};
      return text[key] || fallback;
    }

    /** @returns {string} */
    function payLabel() {
      if (isBusy) return 'Please wait...';
      var original = initialModel?.order_summary?.total;
      var state = store.getState();
      if (!original || state.deliveryBlocked === undefined) return submitButtonDefaultLabel;
      return submitButtonDefaultLabel.replace(original, state.viewModel.order_summary.total);
    }

    function syncSubmitButtonState() {
      if (!elements.submitButton) return;

      var readiness = getPaymentReadiness();
      // Layout feedback item 7: Pay stays clickable when the form isn't ready; pressing it
      // shows the validation summary (see submitPayment). Only a request in flight (ours,
      // or the cart destination update) disables it.
      var isDisabled = isBusy || store.getState().deliveryPending === true;

      elements.submitButton.disabled = !!isDisabled;
      elements.submitButton.classList.toggle('is-busy', !!isBusy);
      elements.submitButton.setAttribute('aria-busy', isBusy ? 'true' : 'false');
      elements.submitButton.setAttribute('aria-disabled', isDisabled ? 'true' : 'false');
      setSubmitButtonLabel(payLabel());

      // Not-ready is no longer a disabled state; keep the reason for debugging only.
      elements.submitButton.classList.remove('disabled');
      elements.submitButton.setAttribute(
        'data-kp-disabled-reason',
        !isBusy && !readiness.ready ? String(readiness.reason || 'unknown') : ''
      );
      elements.submitButton.title = '';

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
      // The new-card form REPLACES the saved-card list when opened (and "Cancel"
      // returns to the list): entering a new card is the payment choice, mutually
      // exclusive with picking a saved card, so only one is shown at a time.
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

      // Leaving new-card mode: cancel any pending collapse (the panel is hidden;
      // a fired timer would no-op anyway, but stop it cleanly).
      if (newCardCollapseEnabled && mode !== 'new') {
        clearNewCardCollapseTimer();
      }
    }

    function clearNewCardCollapseTimer() {
      if (newCardCollapseTimer) {
        window.clearTimeout(newCardCollapseTimer);
        newCardCollapseTimer = null;
      }
    }

    function isNewCardCollapsed() {
      return !!(
        newCardCollapseEnabled &&
        elements.newCardCollapseRoot.getAttribute('data-kp-card-collapsed') === 'true'
      );
    }

    // Focus (including a focused hosted-field iframe, whose element becomes the
    // document.activeElement) is still somewhere inside the card panel.
    function newCardHasFocus() {
      return !!(
        elements.newCardCollapseRoot &&
        elements.newCardCollapseRoot.contains(document.activeElement)
      );
    }

    // The card is ready for payment (all 3 hosted fields + cardholder valid).
    function isNewCardComplete() {
      return !!(
        hostedFields &&
        typeof hostedFields.validate === 'function' &&
        hostedFields.validate({ showErrors: false }).valid
      );
    }

    // Map a card brand to its logo SVG slug — only brands we actually ship a logo
    // for (assets/images/cardType/<slug>.svg). Empty string → no logo.
    function normalizeCardBrandSlug(brand) {
      var key = String(brand || '').toLowerCase().replace(/[^a-z]/g, '');
      var map = {
        visa: 'visa', vi: 'visa', v: 'visa',
        mastercard: 'mastercard', master: 'mastercard', mc: 'mastercard', m: 'mastercard',
        amex: 'amex', americanexpress: 'amex', x: 'amex', a: 'amex', ax: 'amex', ae: 'amex',
        discover: 'discover', r: 'discover',
        diners: 'diners', dinersclub: 'diners', d: 'diners',
        jcb: 'jcb', j: 'jcb',
        unionpay: 'unionpay', chinaunionpay: 'unionpay'
      };
      return map[key] || '';
    }

    // The brand-logo <img> for the collapsed card, or '' when there's no logo for
    // that brand (caller falls back to the brand text). The src is built from a
    // fixed, mapped slug only — no card data — so it is safe to inject as HTML.
    function cardBrandLogoMarkup(brand) {
      var slug = normalizeCardBrandSlug(brand);
      if (!slug) {
        return '';
      }

      var config = namespace.api && typeof namespace.api.getConfig === 'function' ? (namespace.api.getConfig() || {}) : {};
      var baseUrl = config.base_url || '';
      if (!baseUrl) {
        return '';
      }

      return '<img class="kp-legacy-checkout__card-brand-logo" src="' + baseUrl + 'assets/images/cardType/' + slug + '.svg" alt="">';
    }

    // Render a collapsed "Pay with" line as [brand logo] + masked digits. The logo
    // is injected as HTML (fixed slug only); the masked text is set via textContent,
    // so no card data ever goes into innerHTML. Unknown brands fall back to the
    // brand text + masked digits.
    function renderCardSummaryLine(node, brand, maskedText) {
      if (!node) {
        return;
      }

      var logo = cardBrandLogoMarkup(brand);

      if (logo) {
        node.innerHTML = logo + '<span class="kp-legacy-checkout__card-summary-text"></span>';
        var textNode = node.querySelector('.kp-legacy-checkout__card-summary-text');
        if (textNode) {
          textNode.textContent = maskedText;
        }
        return;
      }

      node.textContent = (brand ? brand + ' ' : '') + maskedText;
    }

    function getNewCardBrand() {
      var summary = (hostedFields && typeof hostedFields.getCardSummary === 'function')
        ? (hostedFields.getCardSummary() || {})
        : {};

      return summary.brand
        ? summary.brand.charAt(0).toUpperCase() + summary.brand.slice(1)
        : '';
    }

    // Masked digits only (no brand) for the new-card "Pay with" line.
    function buildNewCardMaskedText() {
      var summary = (hostedFields && typeof hostedFields.getCardSummary === 'function')
        ? (hostedFields.getCardSummary() || {})
        : {};

      // Show the real last4 only if the iframe SDK actually exposed it (PCI: it
      // usually does not pre-tokenization). Otherwise show a masked placeholder
      // ("•••• ••••") — display only, no digits are ever read.
      if (summary.last4) {
        var text = '•••• ' + summary.last4;

        if (summary.expiryMonth && summary.expiryYear) {
          var mm = ('0' + summary.expiryMonth).slice(-2);
          var yy = summary.expiryYear.slice(-2);
          text += ' · exp ' + mm + '/' + yy;
        }

        return text;
      }

      return '•••• ••••';
    }

    function updateNewCardSummaryText() {
      if (elements.newCardSummaryLine) {
        renderCardSummaryLine(elements.newCardSummaryLine, getNewCardBrand() || 'Card', buildNewCardMaskedText());
      }
    }

    // FLIP collapse/expand of the card fields (mirrors the guest-address one). The
    // iframes stay mounted the whole time — only max-height/opacity/visibility
    // change — so the hosted-fields SDK keeps its state.
    function setNewCardCollapsed(collapsed) {
      if (!newCardCollapseEnabled) {
        return;
      }

      clearNewCardCollapseTimer();

      var fields = elements.newCardFields;

      if (fields._kpNewCardTransitionEnd) {
        fields.removeEventListener('transitionend', fields._kpNewCardTransitionEnd);
        fields._kpNewCardTransitionEnd = null;
      }

      if (collapsed) {
        updateNewCardSummaryText();
        fields.style.overflow = 'hidden';
        fields.style.maxHeight = fields.scrollHeight + 'px';
        void fields.offsetHeight;
        elements.newCardCollapseRoot.setAttribute('data-kp-card-collapsed', 'true');
        fields.style.maxHeight = '0px';
      } else {
        elements.newCardCollapseRoot.setAttribute('data-kp-card-collapsed', 'false');
        fields.style.overflow = 'hidden';
        fields.style.maxHeight = '0px';
        void fields.offsetHeight;
        fields.style.maxHeight = fields.scrollHeight + 'px';

        var onTransitionEnd = function (event) {
          if (event && event.propertyName !== 'max-height') {
            return;
          }

          fields.style.maxHeight = 'none';
          fields.style.overflow = '';
          fields.removeEventListener('transitionend', onTransitionEnd);
          fields._kpNewCardTransitionEnd = null;
        };

        fields._kpNewCardTransitionEnd = onTransitionEnd;
        fields.addEventListener('transitionend', onTransitionEnd);
      }
    }

    // Arm the 3s grace countdown (only after focus has left the card panel).
    function scheduleNewCardCollapse() {
      if (newCardExpanding) {
        return;
      }

      clearNewCardCollapseTimer();

      if (
        !newCardCollapseEnabled ||
        isNewCardCollapsed() ||
        getCurrentMode() !== 'new' ||
        !isNewCardComplete()
      ) {
        return;
      }

      newCardCollapseTimer = window.setTimeout(function () {
        newCardCollapseTimer = null;

        if (
          newCardCollapseEnabled &&
          !isNewCardCollapsed() &&
          getCurrentMode() === 'new' &&
          !newCardHasFocus() &&
          isNewCardComplete()
        ) {
          setNewCardCollapsed(true);
        }
      }, NEWCARD_COLLAPSE_DELAY);
    }

    function expandNewCardForEditing() {
      if (!newCardCollapseEnabled) {
        return;
      }

      // Guard the expand so the summary card's button losing focus (it gets
      // hidden) doesn't immediately re-arm the countdown. No auto-focus: focus is
      // left for the shopper to click a hosted field (iframes can't be focused
      // programmatically from the parent).
      newCardExpanding = true;
      setNewCardCollapsed(false);

      window.setTimeout(function () {
        // Auto-focus the card number field (best-effort via the hosted-fields
        // SDK; the iframe can't be focused from the parent DOM). Keeping focus
        // inside the panel also prevents an immediate re-collapse.
        if (hostedFields && typeof hostedFields.focusField === 'function') {
          hostedFields.focusField('cardNumber');
        }

        clearNewCardCollapseTimer();
        window.setTimeout(function () {
          newCardExpanding = false;
        }, 60);
      }, 0);
    }

    function setCardsExpanded(expanded) {
      if (!elements.savedCardsRoot) {
        return;
      }

      // Measure the list's natural height so the expand/collapse can animate via
      // a max-height transition (drawer-only; scrollHeight ignores the collapsed
      // max-height cap, so this is the true content height).
      var list = elements.savedCardsRoot.querySelector('[data-kp-saved-cards-list]');
      if (expanded && list) {
        elements.savedCardsRoot.style.setProperty('--kp-cards-list-height', list.scrollHeight + 'px');
      }

      elements.savedCardsRoot.setAttribute('data-kp-cards-expanded', expanded ? 'true' : 'false');
    }

    // Update the compact "Pay with {card}" summary line from the selected card.
    function updateCardSummaryLine(button) {
      if (!elements.cardSummaryLine || !button) {
        return;
      }

      var type = String(button.getAttribute('data-kp-card-type') || 'Card').toLowerCase();
      type = type.charAt(0).toUpperCase() + type.slice(1);
      var last4 = button.getAttribute('data-kp-card-last4') || '';
      var expiry = button.getAttribute('data-kp-card-expiry') || '';

      var masked = last4 ? '•••• ' + last4 : '';
      if (expiry) {
        masked += (masked ? ' ' : '') + '· exp ' + expiry;
      }

      renderCardSummaryLine(elements.cardSummaryLine, type, masked);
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
        supportsSavedMethodCharge: selectedButton.getAttribute('data-kp-supports-saved-method-charge') === '1',
        source: selectedButton.getAttribute('data-kp-card-source') === 'store' ? 'store' : 'krepling',
        wcTokenId: parseInt(selectedButton.getAttribute('data-kp-wc-token-id') || '0', 10) || 0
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
      updateCardSummaryLine(selectedButton);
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

      if (isStoreCard(selectedSavedCard)) {
        // Only the WooCommerce token id: the server checks it is this customer's card and the
        // gateway charges the saved payment method.
        return {
          payment_source: 'store_saved_card',
          wc_token_id: String(selectedSavedCard.wcTokenId),
          card_holder_name: selectedSavedCard.cardName,
          payment_card_type: selectedSavedCard.cardType
        };
      }

      paymentData = {
        payment_source: 'saved_card',
        cardIdNum: selectedSavedCard.cardId,
        card_id: selectedSavedCard.cardId,
        cardName: selectedSavedCard.cardName,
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

      // Checkout Builder gift nudge: the server keeps it on the order.
      if ($('[data-kp-gift-checkbox]').filter(':checked').length) {
        requestPayload.kp_order_is_gift = '1';
      }

      // Delivery instructions use the same limit as KREPLING_CHECKOUT_STUDIO_NOTE_MAX.
      var customerNote = String($('[data-kp-customer-note]').val() || '');
      if (customerNote.trim()) {
        requestPayload.kp_customer_note = customerNote.slice(0, 500);
      }

      // Carry the Krepling subscription selection (the hidden inputs the
      // subscription UI maintains) so the server can capture it on the order.
      // Only when the section is present (legacy checkout); harmless otherwise.
      if ($('#kpSubscriptionSection').length) {
        requestPayload.subscription_mode = $('#kpSubscriptionMode').val() || 'one_time';
        requestPayload.subscription_plan_id = $('#kpSubscriptionPlanId').val() || '';
        requestPayload.subscription_plan_name = $('#kpSubscriptionPlanName').val() || '';
        requestPayload.subscription_plan_price_minor = $('#kpSubscriptionPlanPriceMinor').val() || 0;
        requestPayload.subscription_plan_interval_unit = $('#kpSubscriptionPlanIntervalUnit').val() || '';
        requestPayload.subscription_plan_interval_count = $('#kpSubscriptionPlanIntervalCount').val() || 1;
        requestPayload.subscription_plan_discount_rule = $('#kpSubscriptionPlanDiscountRule').val() || 0;
      }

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
      var selectedSavedCard = (store.getState() || {}).selectedSavedCard || {};

      if (mode === 'saved' && isStoreCard(selectedSavedCard)) {
        return 'legacyTokenizedPayment';
      }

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
        trackAnalytics('passwordless_checkout_completed', {
          order_id: response && response.order_id ? response.order_id : ''
        });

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

    function clearPaymentValidationSummary() {
      if (!elements.paymentValidation) {
        return;
      }
      elements.paymentValidation.hidden = true;
      elements.paymentValidation.innerHTML = '';
    }

    // Layout feedback item 7: warnings belong to the tab they were raised on.
    // When the shopper switches Sign in / Guest checkout, drop the summary banner
    // and clear field warning states + the shared identifier warning. (The guest
    // contact/address/card warnings sit in tab-hidden sections, so they don't
    // leak, but their state is cleared anyway; everything re-validates on the
    // next Pay press.)
    function clearValidationOnTabSwitch() {
      clearPaymentValidationSummary();
      if (!shellRoot) {
        return;
      }
      var errored = shellRoot.querySelectorAll('.is-error');
      Array.prototype.forEach.call(errored, function (el) {
        el.classList.remove('is-error');
      });
      var fieldErrors = shellRoot.querySelectorAll('[data-kp-field-error], [data-kp-addr-error]');
      Array.prototype.forEach.call(fieldErrors, function (el) {
        el.textContent = '';
        el.hidden = true;
      });
      var idError = shellRoot.querySelector('[data-kp-identifier-error]');
      if (idError) {
        idError.hidden = true;
      }
      if (smartIdentifier && typeof smartIdentifier.clearError === 'function') {
        smartIdentifier.clearError();
      }
    }

    // Show/hide a single card field's warning: toggles the red border on the
    // mount/input and fills its own message element (data-kp-field-error).
    function setCardFieldError(key, selector, invalid, message) {
      var target = paymentRoot ? paymentRoot.querySelector(selector) : null;
      if (target) {
        target.classList.toggle('is-error', !!invalid);
        target.classList.toggle('addErrorBorder', !!invalid);
      }
      var errorEl = paymentRoot ? paymentRoot.querySelector('[data-kp-field-error="' + key + '"]') : null;
      if (errorEl) {
        errorEl.textContent = invalid ? (message || '') : '';
        errorEl.hidden = !invalid;
      }
    }

    // A banner line: bold field name followed by its status — "is empty" when the
    // field has no value, "looks incomplete" when a value is present but invalid.
    function bannerLine(label, isEmpty) {
      return '<b>' + label + '</b> ' + (isEmpty ? 'is empty' : 'looks incomplete');
    }

    // Whether a plain input's value is blank (used to pick empty vs. incomplete).
    function fieldIsEmpty(selector) {
      var el = shellRoot ? shellRoot.querySelector(selector) : null;
      return !el || String(el.value || '').trim() === '';
    }

    // Toggle a non-card field's red border + its own inline message element, so
    // the payment-validation summary can show the reference wording directly
    // (rather than each module's default message).
    function markFieldError(inputSelector, errorSelector, invalid, message) {
      var input = shellRoot ? shellRoot.querySelector(inputSelector) : null;
      if (input) {
        input.classList.toggle('is-error', !!invalid);
      }
      var errorEl = shellRoot ? shellRoot.querySelector(errorSelector) : null;
      if (errorEl) {
        errorEl.textContent = invalid ? (message || '') : '';
        errorEl.hidden = !invalid;
      }
    }

    // Layout feedback item 7: pressing the always-clickable Pay button on an
    // incomplete form shows a summary of what still needs fixing AND asks each
    // visible section to surface its own inline field warnings (reusing the same
    // validators the real submit path uses). Returns true when problems were
    // found (so payment must not proceed).
    function showPaymentValidationSummary(readiness) {
      var mode = readiness && readiness.mode ? readiness.mode : getCurrentMode();
      var isAuthed = false;
      var problems = [];
      var reasonFallback;
      var heading;
      var listItems = '';
      var i;

      try {
        var viewModel = store.getState().viewModel || {};
        isAuthed = !!(viewModel.auth && viewModel.auth.is_authenticated);
      } catch (authLookupError) {
        isAuthed = false;
      }

      // On the Sign in tab the guest fields are hidden — the shopper must log in
      // or create an account (or switch to Guest checkout). Show a single
      // state-specific prompt instead of the guest field-by-field list.
      var checkoutTab = '';
      var authMode = 'signin';
      var tabView = shellRoot ? shellRoot.querySelector('[data-kp-checkout-tab]') : null;
      if (tabView) {
        checkoutTab = tabView.getAttribute('data-kp-checkout-tab') || '';
      }
      var authPanel = shellRoot ? shellRoot.querySelector('[data-kp-auth-verify-panel]') : null;
      if (authPanel) {
        authMode = authPanel.getAttribute('data-kp-auth-mode') || 'signin';
      }
      var storeCardGuest = mode === 'saved' && !isAuthed && isStoreCard((store.getState() || {}).selectedSavedCard);
      var guestChecks = mode !== 'saved' || storeCardGuest;
      var signinPrompt = (!isAuthed && guestChecks && checkoutTab === 'signin')
        ? (authMode === 'create'
          ? 'Please create an account before you pay the order, or you can pay as a guest.'
          : 'Please login before you pay the order, or you can pay as a guest.')
        : '';

      if (guestChecks && !signinPrompt) {
        // Full name (contact) — the contact module shows its own message but does
        // NOT put the red border on the input, so mark it here too.
        if (!isAuthed && contact && typeof contact.getSubmissionData === 'function') {
          var fullNameInvalid = contact.getSubmissionData().valid === false;
          var fullNameInput = shellRoot ? shellRoot.querySelector('#first_last') : null;
          if (fullNameInput) {
            fullNameInput.classList.toggle('is-error', fullNameInvalid);
          }
          if (fullNameInvalid) {
            problems.push(bannerLine('Full name', fieldIsEmpty('#first_last')));
          }
        }

        // Email / mobile number (the smart identifier). Only the active mode is
        // checked (email OR phone). The inline message uses the reference wording
        // for empty vs. email-invalid vs. mobile-too-short; the banner label +
        // status are unchanged. validate(false) checks without showing the
        // module's own message, so markFieldError sets the reference message.
        if (!isAuthed && smartIdentifier && typeof smartIdentifier.validate === 'function') {
          var identifierResult = smartIdentifier.validate(false);
          var identifierInput = shellRoot ? shellRoot.querySelector('#smartIdentifierInput') : null;
          // The group carries the border in phone mode (the intl-tel wrapper), so
          // mark it too — otherwise the red border wouldn't show for mobile.
          var identifierGroup = shellRoot ? shellRoot.querySelector('#smartIdentifierGroup') : null;
          var identifierIsPhone = !!(identifierInput && identifierInput.getAttribute('data-krepling-smart-mode') === 'phone');
          var identifierEmpty = !identifierInput || String(identifierInput.value || '').trim() === '';
          var identifierInvalid = !!(identifierResult && identifierResult.valid === false);
          // Only the phone (intl-tel) wrapper carries the border via the group; in
          // email mode the input itself has the border, so marking the group too
          // would double up the red box. So group-mark in phone mode only.
          if (identifierGroup) {
            identifierGroup.classList.toggle('is-error', identifierInvalid && identifierIsPhone);
          }
          if (identifierInvalid) {
            var identifierMsg = identifierEmpty
              ? 'Enter your email or mobile number — we send your receipt and order updates here.'
              : (identifierIsPhone
                ? 'Enter a valid mobile number, or switch to Email above.'
                : 'That email doesn’t look complete — it should look like name@email.com.');
            markFieldError('#smartIdentifierInput', '[data-kp-identifier-error]', true, identifierMsg);
            problems.push(bannerLine(identifierIsPhone ? 'Mobile number' : 'Email address', identifierEmpty));
          } else {
            markFieldError('#smartIdentifierInput', '[data-kp-identifier-error]', false, '');
          }
        }

        // Email / phone verification (sign-in / create-account flow).
        if (readiness && readiness.signupValidation && readiness.signupValidation.valid === false) {
          problems.push('<b>Email or phone</b> needs verifying');
        }

        // Delivery address (guest form). In search mode a single message is shown
        // under the Delivery Address search field; in manual-entry mode each field
        // (country / street / city / state / zip) is validated on its own with a
        // red border + inline message, matching the guest checkout style.
        if (!isAuthed && addresses && typeof addresses.getSubmissionData === 'function') {
          var searchAddrInput = shellRoot ? shellRoot.querySelector('#registerSearchAddress') : null;
          var searchAddrMode = !!(searchAddrInput && searchAddrInput.offsetParent !== null);

          if (searchAddrMode) {
            var searchAddrValid = addresses.getSubmissionData({ showErrors: false, syncState: false }).valid;
            if (searchAddrValid === false) {
              markFieldError('#registerSearchAddress', '[data-kp-address-error]', true,
                'Start typing your address and pick it from the list — or tap “Enter address manually”.');
              problems.push(bannerLine('Delivery address', fieldIsEmpty('#registerSearchAddress') && fieldIsEmpty('#address1')));
            } else {
              markFieldError('#registerSearchAddress', '[data-kp-address-error]', false, '');
            }
          } else {
            // Manual entry: validate each required field (all empty-checked, same
            // as the addresses module) — each empty field gets its own inline
            // warning AND its own line in the banner.
            var addrFieldDefs = [
              { selector: '#countryManually', key: 'country', label: 'Country / region', message: 'Select your country or region.' },
              { selector: '#address1', key: 'line1', label: 'Street address', message: 'Enter your street address.' },
              { selector: '#registerCity', key: 'city', label: 'City', message: 'Enter your city.' },
              { selector: '#registerState', key: 'state', label: 'State / Province / County', message: 'Enter your state, province, or county.' },
              { selector: '#registerZip', key: 'zip', label: 'Zip / Postcode', message: 'Enter your ZIP or postcode.' }
            ];
            for (var addrIndex = 0; addrIndex < addrFieldDefs.length; addrIndex++) {
              var addrDef = addrFieldDefs[addrIndex];
              var addrFieldEmpty = fieldIsEmpty(addrDef.selector);
              markFieldError(addrDef.selector, '[data-kp-addr-error="' + addrDef.key + '"]', addrFieldEmpty, addrDef.message);
              if (addrFieldEmpty) {
                problems.push(bannerLine(addrDef.label, true));
              }
            }
          }
        }

        // Card fields — validated field-by-field. Inline messages use the
        // reference wording for empty vs. incomplete; the banner is unchanged.
        // (The card iframes don't expose the typed value, so the reference's
        // dynamic "you've entered N digits" text is replaced with a static
        // equivalent.)
        if (mode !== 'saved' && hostedFields && typeof hostedFields.getFieldValidity === 'function') {
          var fieldValidity = hostedFields.getFieldValidity();
          var cardFieldDefs = [
            { key: 'cardNumber', selector: '#krepling-card-number', state: fieldValidity.cardNumber, label: 'Card number', emptyMsg: 'Enter the long number printed across the front of your card.', invalidMsg: 'This looks unfinished — enter the full card number printed on the front of your card.' },
            { key: 'expiry', selector: '#krepling-expiry', state: fieldValidity.expiry, label: 'Card expiry', emptyMsg: 'Add the expiry date printed on your card, e.g. 09/27.', invalidMsg: 'Check the expiry date — enter a month and year that hasn’t passed, e.g. 09/27.' },
            { key: 'cvv', selector: '#krepling-cvv', state: fieldValidity.cvv, label: 'Security code', emptyMsg: 'Enter the security code from the signature strip on the back of your card.', invalidMsg: 'That security code looks unfinished — it should be 3 digits (4 for American Express).' },
            { key: 'cardholder', selector: '#card_holder_name', state: fieldValidity.cardholder, label: 'Cardholder name', emptyMsg: 'Enter the name exactly as it’s printed on the card.', invalidMsg: 'Enter the name exactly as it’s printed on the card.' }
          ];
          cardFieldDefs.forEach(function (def) {
            var state = def.state || { empty: true, valid: false };
            var badField = !!state.empty || !state.valid;
            setCardFieldError(def.key, def.selector, badField, state.empty ? def.emptyMsg : def.invalidMsg);
            if (badField) {
              problems.push(bannerLine(def.label, !!state.empty));
            }
          });
        }
      }

      if (signinPrompt) {
        // The banner carries the state prompt, but the Sign in tab's own visible
        // fields still get their inline red border + message so the shopper sees
        // exactly what to fix (same styling + wording as the tab's own submit).
        if (authMode === 'create') {
          // Create-account state: Full name + Email (create mode forces email).
          var signupNameInput = shellRoot ? shellRoot.querySelector('#smartSignupName') : null;
          var signupNameVal = signupNameInput ? String(signupNameInput.value || '').trim() : '';
          var signupNameMsg = (namespace.nameUtils && typeof namespace.nameUtils.validateFullName === 'function')
            ? namespace.nameUtils.validateFullName(signupNameVal)
            : (signupNameVal ? '' : 'Enter your full name.');
          markFieldError('#smartSignupName', '[data-kp-signup-name-error]', signupNameMsg !== '', signupNameMsg);

          var createEmailInput = shellRoot ? shellRoot.querySelector('#smartIdentifierInput') : null;
          var createEmailVal = createEmailInput ? String(createEmailInput.value || '').trim() : '';
          var createEmailEmpty = createEmailVal === '';
          var createEmailInvalid = createEmailEmpty || !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(createEmailVal);
          markFieldError('#smartIdentifierInput', '[data-kp-identifier-error]', createEmailInvalid,
            createEmailEmpty
              ? 'Enter your email address — we send your receipt and order updates here.'
              : 'That email doesn’t look complete — it should look like name@email.com.');
        } else if (!isAuthed && smartIdentifier && typeof smartIdentifier.validate === 'function') {
          // Sign-in state: the shared email / mobile identifier field.
          var signinIdResult = smartIdentifier.validate(false);
          var signinIdInput = shellRoot ? shellRoot.querySelector('#smartIdentifierInput') : null;
          var signinIdGroup = shellRoot ? shellRoot.querySelector('#smartIdentifierGroup') : null;
          var signinIdIsPhone = !!(signinIdInput && signinIdInput.getAttribute('data-krepling-smart-mode') === 'phone');
          var signinIdEmpty = !signinIdInput || String(signinIdInput.value || '').trim() === '';
          var signinIdInvalid = !!(signinIdResult && signinIdResult.valid === false);
          // Only the phone (intl-tel) wrapper carries the border via the group.
          if (signinIdGroup) {
            signinIdGroup.classList.toggle('is-error', signinIdInvalid && signinIdIsPhone);
          }
          if (signinIdInvalid) {
            markFieldError('#smartIdentifierInput', '[data-kp-identifier-error]', true,
              signinIdIsPhone
                ? 'Enter the mobile number on your Krepling Pay account.'
                : 'Enter the email on your Krepling Pay account.');
          } else {
            markFieldError('#smartIdentifierInput', '[data-kp-identifier-error]', false, '');
          }
        }

        if (elements.paymentValidation) {
          elements.paymentValidation.innerHTML =
            '<div class="kp-legacy-checkout__pay-alert-title">' + signinPrompt + '</div>';
          elements.paymentValidation.hidden = false;
          if (typeof elements.paymentValidation.scrollIntoView === 'function') {
            try {
              elements.paymentValidation.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
            } catch (scrollError) {
              // Best-effort; ignore environments that reject the options object.
            }
          }
        }
        return true;
      }

      // Fill any remaining gap from the readiness reason (covers the saved-card
      // and authenticated paths, whose fields aren't inline-validated above).
      if (!problems.length && readiness && !readiness.ready) {
        reasonFallback = {
          'contact': 'Add your <b>contact details</b>',
          'signup-verification': 'Verify your <b>email or phone number</b>',
          'address': 'Add your <b>delivery address</b>',
          'selected-address': 'Select a <b>delivery address</b>',
          'new-card-fields': 'Complete your <b>card details</b>',
          'saved-card-selection': 'Select a <b>saved card</b>',
          'saved-card-unavailable': 'This <b>saved card</b> can’t be used — choose another'
        }[readiness.reason] || 'Complete the highlighted fields to continue';
        problems.push(reasonFallback);
      }

      if (!problems.length) {
        clearPaymentValidationSummary();
        return false;
      }

      if (elements.paymentValidation) {
        heading = problems.length === 1
          ? 'We can’t take payment yet — 1 thing needs fixing:'
          : 'We can’t take payment yet — ' + problems.length + ' things need fixing:';

        for (i = 0; i < problems.length; i++) {
          listItems += '<li>' + problems[i] + '</li>';
        }

        elements.paymentValidation.innerHTML =
          '<div class="kp-legacy-checkout__pay-alert-title">' + heading + '</div>' +
          '<ul class="kp-legacy-checkout__pay-alert-list">' + listItems + '</ul>';
        elements.paymentValidation.hidden = false;

        if (typeof elements.paymentValidation.scrollIntoView === 'function') {
          try {
            elements.paymentValidation.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
          } catch (scrollError) {
            // Best-effort; ignore environments that reject the options object.
          }
        }
      }

      return true;
    }

    /** @returns {string} */
    function paymentDestination() {
      var state = store.getState();
      return JSON.stringify([
        state.selectedAddressId, state.selectedAddress, state.manualAddress, state.viewModel.order_summary
      ]);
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

      // Layout feedback item 7: gate the (now always-clickable) Pay button. Run
      // the full validation display; it surfaces the summary banner + per-field
      // warnings and returns true when anything is missing (including the guest
      // email/mobile identifier, which isn't part of the readiness calc). Never
      // start a payment request with incomplete details.
      if (showPaymentValidationSummary(readiness) || !readiness.ready) {
        appendPaymentDebug('payment:blocked-incomplete', {
          mode: mode,
          reason: readiness.reason || ''
        });
        return;
      }
      clearPaymentValidationSummary();

      // The details are complete but the cart total isn't confirmed for this address yet
      // (no shipping method, update failed): say why instead of charging.
      if (currentState.deliveryBlocked) {
        appendPaymentDebug('payment:blocked-destination', {
          mode: mode,
          pending: !!currentState.deliveryPending
        });
        if (!currentState.deliveryPending) {
          showError(currentState.deliveryMessage || destinationText('failed', 'Unable to update shipping.'));
        }
        return;
      }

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

      submitNewCard(requestPayload);
    }

    /** @param {Record<string, unknown>} requestPayload @returns {void} */
    function submitNewCard(requestPayload) {
      var destination = paymentDestination();
      setBusy(true);
      showStatus('Securing your card details…');
      hostedFields.tokenize().then(function (paymentData) {
        if (paymentRoot.isConnected === false || store.getState().deliveryBlocked || destination !== paymentDestination()) {
          throw new Error(destinationText('changed', 'Your address or total changed. Review your order and try again.'));
        }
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
            // Collapse back to the compact "Pay with" summary after picking.
            setCardsExpanded(false);
          });
      });

      // "Change" toggles the compact summary <-> the saved-card list (design).
      if (elements.cardChangeToggle && elements.savedCardsRoot) {
        $(elements.cardChangeToggle)
          .off('.kreplingLegacyCardChange')
          .on('click.kreplingLegacyCardChange', function () {
            var expanded = elements.savedCardsRoot.getAttribute('data-kp-cards-expanded') === 'true';
            setCardsExpanded(!expanded);
          });
      }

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

      // Bind every "back to saved cards" / "Cancel" control (the header button
      // and the drawer's bottom Cancel button both carry data-kp-use-saved-card).
      var useSavedButtons = paymentRoot
        ? paymentRoot.querySelectorAll('[data-kp-use-saved-card]')
        : [];
      Array.prototype.forEach.call(useSavedButtons, function (useSavedButton) {
        $(useSavedButton)
          .off('.kreplingLegacySavedCard')
          .on('click.kreplingLegacySavedCard', function () {
            selectSavedCard(paymentRoot.querySelector('[data-kp-saved-card].is-active') || paymentRoot.querySelector('[data-kp-saved-card]'));
          });
      });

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
            if (!store.getState().deliveryPending) submitPayment();
          });
      }

      // Clear validation warnings whenever the Sign in / Guest checkout tab
      // changes (by click or programmatically) so they don't leak across tabs.
      if (tabObserver && typeof tabObserver.disconnect === 'function') {
        tabObserver.disconnect();
        tabObserver = null;
      }
      var checkoutTabView = shellRoot ? shellRoot.querySelector('[data-kp-checkout-tab]') : null;
      if (checkoutTabView && typeof window.MutationObserver === 'function') {
        tabObserver = new window.MutationObserver(function () {
          clearValidationOnTabSwitch();
        });
        tabObserver.observe(checkoutTabView, {
          attributes: true,
          attributeFilter: ['data-kp-checkout-tab']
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

            // Keep the collapsed "Pay with" summary text current as the brand /
            // fields change (best-effort; brand is the reliable part).
            if (newCardCollapseEnabled) {
              updateNewCardSummaryText();
            }
          });
      }

      if (newCardCollapseEnabled) {
        // Sole auto-collapse trigger: focus leaves the card panel and the card is
        // ready. Deferred so document.activeElement reflects where focus landed —
        // a focused hosted-field iframe is the activeElement (inside the panel),
        // so moving between card fields never collapses.
        $(elements.newCardCollapseRoot)
          .off('focusout.kreplingNewCardCollapse')
          .on('focusout.kreplingNewCardCollapse', function () {
            window.setTimeout(function () {
              if (!newCardHasFocus()) {
                scheduleNewCardCollapse();
              }
            }, 150);
          });

        if (elements.newCardChange) {
          $(elements.newCardChange)
            .off('.kreplingNewCardCollapse')
            .on('click.kreplingNewCardCollapse', function (event) {
              event.preventDefault();
              expandNewCardForEditing();
            });
        }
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
