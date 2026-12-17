(function (window, $) {
  var namespace = window.KreplingLegacyCheckout = window.KreplingLegacyCheckout || {};

  function createSummaryController(options) {
    var scope = options.rootElement.closest('.kp-fullpage-grid') || options.rootElement;
    var summaryRoot = scope.querySelector('.kp-legacy-checkout__section--summary');
    var api = options.api || namespace.api;
    var store = options.store;
    var elements = {
      currencySelect: scope.querySelector('[data-kp-summary-currency]') || document.querySelector('[data-kp-summary-currency]'),
      currencyControl: document.querySelector('[data-kp-summary-currency-control]'),
      currencyToggle: document.querySelector('[data-kp-summary-currency-toggle]'),
      currencyMenu: document.querySelector('[data-kp-summary-currency-menu]'),
      currencySearch: document.querySelector('[data-kp-summary-currency-search]'),
      currencyDivider: document.querySelector('[data-kp-summary-currency-divider]'),
      currencyDisplay: document.querySelector('[data-kp-summary-currency-display]'),
      toggle: summaryRoot ? summaryRoot.querySelector('[data-kp-summary-toggle]') : null,
      panel: summaryRoot ? summaryRoot.querySelector('[data-kp-summary-panel]') : null,
      status: summaryRoot ? summaryRoot.querySelector('[data-kp-summary-status]') : null,
      error: summaryRoot ? summaryRoot.querySelector('[data-kp-summary-error]') : null,
      totalCurrency: summaryRoot ? summaryRoot.querySelector('[data-kp-summary-total-currency]') : null,
      totalValue: summaryRoot ? summaryRoot.querySelector('[data-kp-summary-total-value]') : null
    };

    elements.currencyOptions = elements.currencyMenu
      ? Array.prototype.slice.call(elements.currencyMenu.querySelectorAll('[data-kp-summary-currency-option]'))
      : [];

    function setText(node, text) {
      if (!node) {
        return;
      }

      node.textContent = text || '';
      node.hidden = !text;
    }

    function showStatus(message) {
      setText(elements.error, '');
      setText(elements.status, message || '');
    }

    function showError(message) {
      setText(elements.status, '');
      setText(elements.error, message || 'Unable to update currency.');
    }

    function clearMessages() {
      setText(elements.status, '');
      setText(elements.error, '');
    }

    function setExpanded(isExpanded) {
      if (!elements.toggle || !elements.panel) {
        return;
      }

      elements.toggle.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
      elements.panel.hidden = !isExpanded;
    }

    function togglePanel() {
      if (!elements.toggle || !elements.panel) {
        return;
      }

      setExpanded(elements.toggle.getAttribute('aria-expanded') !== 'true');
    }

    function updateCurrencyDisplay(label) {
      if (!elements.currencyDisplay) {
        return;
      }

      elements.currencyDisplay.textContent = label || '';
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

    function setBusy(isBusy) {
      if (elements.currencySelect) {
        elements.currencySelect.disabled = !!isBusy;
        elements.currencySelect.setAttribute('aria-busy', isBusy ? 'true' : 'false');
      }

      if (elements.currencyToggle) {
        elements.currencyToggle.disabled = !!isBusy;
        elements.currencyToggle.setAttribute('aria-busy', isBusy ? 'true' : 'false');
      }

      elements.currencyOptions.forEach(function (optionButton) {
        optionButton.disabled = !!isBusy;
      });
    }

    function updateCurrencyNodes(symbol) {
      var currentSymbol = symbol || '$';
      var nodes = summaryRoot.querySelectorAll(
        '[data-kp-summary-total-currency],[data-kp-summary-row-currency],[data-kp-summary-item-currency]'
      );

      Array.prototype.forEach.call(nodes, function (node) {
        node.textContent = currentSymbol;
      });
    }

    function updateValue(selector, value) {
      var node = summaryRoot.querySelector(selector);

      if (!node) {
        return;
      }

      node.textContent = value || '0.00';
    }

    function updateItems(items, symbol) {
      if (!Array.isArray(items)) {
        return;
      }

      updateCurrencyNodes(symbol);

      items.forEach(function (item, index) {
        var quantity = parseInt(item.product_qty || '0', 10) || 0;
        var unitPrice = item.product_price != null ? String(item.product_price) : '0.00';
        var total = (quantity * parseFloat(unitPrice || '0')).toFixed(2);

        updateValue('[data-kp-summary-item-unit="' + index + '"]', unitPrice);
        updateValue('[data-kp-summary-item-total="' + index + '"]', total);
      });

      syncPanelHeight();
    }

    function updateTotals(convertedAmount, symbol) {
      var keys = ['subtotal', 'discount', 'shipping', 'tax', 'total'];

      updateCurrencyNodes(symbol);

      keys.forEach(function (key) {
        if (!convertedAmount || convertedAmount[key] == null) {
          return;
        }

        updateValue('[data-kp-summary-row-value="' + key + '"]', String(convertedAmount[key]));
      });

      if (elements.totalValue && convertedAmount && convertedAmount.total != null) {
        elements.totalValue.textContent = String(convertedAmount.total);
      }

      syncPanelHeight();
    }

    /** @param {string} amount @returns {void} */
    function showShipping(amount) {
      var charge = summaryRoot.querySelector('[data-kp-summary-row-value="shipping"]');
      var free = summaryRoot.querySelector('[data-kp-summary-row-free="shipping"]');
      free.hidden = Number(amount) !== 0;
      charge.hidden = !free.hidden;
      charge.previousElementSibling.hidden = !free.hidden || amount === '—';
      charge.textContent = amount;
    }

    /** @param {Record<string, string>} amounts @returns {void} */
    function showCartTotals(amounts) {
      ['tax', 'discount'].forEach(function (key) {
        var value = summaryRoot.querySelector('[data-kp-summary-row-value="' + key + '"]');
        value.closest('div').hidden = Number(amounts[key]) === 0;
      });
      showShipping(amounts.shipping);
      updateTotals(amounts, elements.totalCurrency.textContent);

      // The full-page layout moves the amount and summary out of the form together.
      var section = summaryRoot.closest('[data-kp-fullpage-summary], .kp-legacy-checkout');
      var hero = section?.querySelector('[data-kp-amount-hero]');
      if (!hero) return;
      var fraction = hero.querySelector('.kp-legacy-checkout__amount-frac');
      var parts = amounts.total.split('.');
      hero.querySelector('.kp-legacy-checkout__amount-whole').textContent = fraction ? parts[0] : amounts.total;
      if (fraction) fraction.textContent = parts[1] ? '.' + parts[1] : '';
    }

    function syncPanelHeight() {
      if (!elements.panel) {
        return;
      }

      elements.panel.style.setProperty('--kp-summary-panel-height', elements.panel.scrollHeight + 'px');
    }

    function updateStoreCurrency(currencyName, symbol, displayLabel) {
      var state = store.getState();
      var viewModel = state && state.viewModel ? state.viewModel : {};
      var orderSummary = viewModel.order_summary || {};

      store.setState({
        viewModel: Object.assign({}, viewModel, {
          order_summary: Object.assign({}, orderSummary, {
            currency: currencyName,
            currency_symbol: symbol,
            currency_label: currencyName + '(' + symbol + ')',
            currency_display_label: displayLabel || (currencyName + '(' + symbol + ')')
          })
        })
      });
    }

    function getSelectedOption() {
      if (!elements.currencySelect) {
        return null;
      }

      return elements.currencySelect.options[elements.currencySelect.selectedIndex] || null;
    }

    function syncCustomSelectionFromSelect() {
      var selectedOption = getSelectedOption();
      var selectedValue = selectedOption ? String(selectedOption.value || '').trim().toUpperCase() : '';
      var selectedSymbol = selectedOption
        ? String(selectedOption.getAttribute('data-kp-currency-symbol') || '').trim()
        : '';
      var displayLabel = selectedOption
        ? String(selectedOption.getAttribute('data-kp-currency-display') || selectedOption.textContent || '').trim()
        : '';

      updateCurrencyDisplay(displayLabel);

      elements.currencyOptions.forEach(function (optionButton) {
        var optionValue = String(optionButton.getAttribute('data-kp-currency-value') || '').trim().toUpperCase();
        var optionSymbol = String(optionButton.getAttribute('data-kp-currency-symbol') || '').trim();
        var isActive = optionValue === selectedValue && optionSymbol === selectedSymbol;

        optionButton.classList.toggle('is-active', isActive);
        optionButton.setAttribute('aria-selected', isActive ? 'true' : 'false');
      });
    }

    function closeCurrencyMenu() {
      if (!elements.currencyMenu || !elements.currencyToggle) {
        return;
      }

      elements.currencyMenu.hidden = true;
      elements.currencyToggle.setAttribute('aria-expanded', 'false');
      elements.currencyControl && elements.currencyControl.classList.remove('is-open');

      if (elements.currencySearch) {
        elements.currencySearch.value = '';
        filterCurrencyOptions('');
      }
    }

    function openCurrencyMenu() {
      if (!elements.currencyMenu || !elements.currencyToggle) {
        return;
      }

      elements.currencyMenu.hidden = false;
      elements.currencyToggle.setAttribute('aria-expanded', 'true');
      elements.currencyControl && elements.currencyControl.classList.add('is-open');

      if (elements.currencySearch) {
        window.setTimeout(function () {
          elements.currencySearch.focus();
        }, 0);
      }
    }

    function toggleCurrencyMenu() {
      if (!elements.currencyMenu || !elements.currencyToggle) {
        return;
      }

      if (elements.currencyMenu.hidden) {
        openCurrencyMenu();
      } else {
        closeCurrencyMenu();
      }
    }

    function filterCurrencyOptions(query) {
      var normalizedQuery = String(query || '').trim().toLowerCase();
      var visibleOptions = 0;

      elements.currencyOptions.forEach(function (optionButton) {
        var label = String(optionButton.textContent || '').trim().toLowerCase();
        var shouldShow = normalizedQuery === '' || label.indexOf(normalizedQuery) !== -1;
        var item = optionButton.closest('.kp-legacy-checkout__currency-item');

        if (item) {
          item.hidden = !shouldShow;
        }

        if (shouldShow) {
          visibleOptions += 1;
        }
      });

      if (elements.currencyDivider) {
        elements.currencyDivider.hidden = normalizedQuery !== '' || visibleOptions <= 1;
      }
    }

    function handleCurrencyChange() {
      var selectedOption;
      var currencyName;
      var symbol;
      var displayLabel;

      if (!elements.currencySelect || !api || typeof api.request !== 'function') {
        return;
      }

      selectedOption = getSelectedOption();
      currencyName = selectedOption ? String(selectedOption.value || '').trim() : '';
      symbol = selectedOption
        ? String(selectedOption.getAttribute('data-kp-currency-symbol') || '').trim()
        : '';
      displayLabel = selectedOption ? String(selectedOption.getAttribute('data-kp-currency-display') || selectedOption.textContent || '').trim() : '';

      updateCurrencyDisplay(displayLabel);

      if (!currencyName || !symbol) {
        return;
      }

      clearMessages();
      setBusy(true);
      showStatus('Updating currency...');

      api.request('changeCurrency', {
        newCurrency: currencyName,
        symbol: symbol
      }).done(function (rawResponse) {
        var response = parseResponse(rawResponse);

        if (String(response.status) !== 'success') {
          showError(response.message || 'Unable to update currency.');
          return;
        }

        updateTotals(response.convertedAmount || {}, response.symbol || symbol);
        updateItems(response.product_convertedPrices || [], response.symbol || symbol);
        updateStoreCurrency(currencyName, response.symbol || symbol, displayLabel);
        syncCustomSelectionFromSelect();
        closeCurrencyMenu();
        showStatus('Currency updated.');
      }).fail(function () {
        showError('Unable to update currency.');
      }).always(function () {
        setBusy(false);
      });
    }

    function bindCustomCurrencyDropdown() {
      if (!elements.currencyControl || !elements.currencyToggle || !elements.currencyMenu || !elements.currencySelect) {
        return;
      }

      $(elements.currencyToggle)
        .off('.kreplingLegacyCurrency')
        .on('click.kreplingLegacyCurrency', function (event) {
          event.preventDefault();
          event.stopPropagation();
          toggleCurrencyMenu();
        });

      if (elements.currencySearch) {
        $(elements.currencySearch)
          .off('.kreplingLegacyCurrency')
          .on('input.kreplingLegacyCurrency', function () {
            filterCurrencyOptions(this.value);
          })
          .on('keydown.kreplingLegacyCurrency', function (event) {
            if (event.key === 'Escape') {
              closeCurrencyMenu();
              elements.currencyToggle.focus();
            }
          });
      }

      $(elements.currencyOptions)
        .off('.kreplingLegacyCurrency')
        .on('click.kreplingLegacyCurrency', function (event) {
          var optionButton = event.currentTarget;
          var optionValue = String(optionButton.getAttribute('data-kp-currency-value') || '').trim();
          var optionSymbol = String(optionButton.getAttribute('data-kp-currency-symbol') || '').trim();
          var index = -1;

          event.preventDefault();

          Array.prototype.some.call(elements.currencySelect.options, function (nativeOption, optionIndex) {
            if (
              String(nativeOption.value || '').trim() === optionValue &&
              String(nativeOption.getAttribute('data-kp-currency-symbol') || '').trim() === optionSymbol
            ) {
              index = optionIndex;
              return true;
            }

            return false;
          });

          if (index < 0) {
            return;
          }

          elements.currencySelect.selectedIndex = index;
          syncCustomSelectionFromSelect();
          handleCurrencyChange();
        });

      $(document)
        .off('click.kreplingLegacyCurrency')
        .on('click.kreplingLegacyCurrency', function (event) {
          if (!elements.currencyControl || elements.currencyMenu.hidden) {
            return;
          }

          if (elements.currencyControl.contains(event.target)) {
            return;
          }

          closeCurrencyMenu();
        });
    }

    function bind() {
      if (!summaryRoot) {
        return;
      }

      store.subscribe(function (state) {
        if (state.deliveryBlocked) showShipping('—');
      });
      syncPanelHeight();

      if (!elements.currencySelect) {
        return;
      }

      syncCustomSelectionFromSelect();
      bindCustomCurrencyDropdown();

      $(elements.currencySelect)
        .off('.kreplingLegacySummary')
        .on('change.kreplingLegacySummary', function () {
          syncCustomSelectionFromSelect();
          handleCurrencyChange();
        });
    }

    return {
      bind: bind,
      showCartTotals: showCartTotals
    };
  }

  namespace.createSummaryController = createSummaryController;
})(window, window.jQuery);
