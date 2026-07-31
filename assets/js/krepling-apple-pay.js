(function () {
    var config = window.kreplingApplePay || {};
    var doc = window.document;
    var wooEventsBound = false;
    var delegatedClassicClicksBound = false;
    var applePayVersionCandidates = [14, 13, 12, 11, 10, 9, 8, 7, 6, 5, 4, 3, 2, 1];

    function getString(key, fallback) {
        return typeof config[key] === 'string' && config[key] !== ''
            ? config[key]
            : fallback;
    }

    function canUseNativeApplePay() {
        try {
            return !!(
                window.ApplePaySession &&
                typeof window.ApplePaySession.canMakePayments === 'function' &&
                window.ApplePaySession.canMakePayments()
            );
        } catch (error) {
            return false;
        }
    }

    function setLastDebugState(payload) {
        window.kreplingApplePayLastDebug = payload || null;
    }

    function logApplePayDebug(stage, details) {
        setLastDebugState({
            stage: stage,
            details: details || null,
            timestamp: Date.now(),
        });

        if (window.console && typeof window.console.info === 'function') {
            window.console.info('[Krepling Apple Pay]', stage, details || '');
        }
    }

    function logApplePayError(stage, error, details) {
        var payload = {
            stage: stage,
            details: details || null,
            error: error && error.message ? error.message : String(error || ''),
            timestamp: Date.now(),
        };

        setLastDebugState(payload);

        if (window.console && typeof window.console.error === 'function') {
            window.console.error('[Krepling Apple Pay]', stage, error || '', details || '');
        }
    }

    function getSupportedApplePayVersion() {
        var index;
        var version;

        if (!window.ApplePaySession) {
            return 0;
        }

        if (typeof window.ApplePaySession.supportsVersion !== 'function') {
            return 1;
        }

        for (index = 0; index < applePayVersionCandidates.length; index += 1) {
            version = applePayVersionCandidates[index];

            try {
                if (window.ApplePaySession.supportsVersion(version)) {
                    return version;
                }
            } catch (error) {
                logApplePayError('supports-version-check-failed', error, {
                    version: version,
                });
                break;
            }
        }

        return 0;
    }

    function canStartNativeApplePay() {
        return canUseNativeApplePay() && !!config.merchant_validation_ready && getSupportedApplePayVersion() > 0;
    }

    function shouldUseFallbackButton() {
        return false;
    }

    function canMakePayment() {
        return !!config.enabled && canStartNativeApplePay();
    }

    function getNativeApplePayUnavailableReason() {
        if (!config.enabled) {
            return 'Debug: the Apple Pay express button is disabled in the plugin settings.';
        }

        if (!config.merchant_validation_ready) {
            return 'Debug: merchant_validation_ready=false. Check Merchant ID, Secret ID, and services configuration.';
        }

        if (!window.ApplePaySession) {
            return 'Debug: ApplePaySession is unavailable. Open this page in Safari on an Apple device.';
        }

        if (getSupportedApplePayVersion() < 1) {
            return 'Debug: ApplePaySession.supportsVersion() did not report a compatible Apple Pay session version.';
        }

        if (typeof window.ApplePaySession.canMakePayments !== 'function') {
            return 'Debug: this browser exposes ApplePaySession without canMakePayments().';
        }

        try {
            if (!window.ApplePaySession.canMakePayments()) {
                return 'Debug: ApplePaySession.canMakePayments()=false. Apple Pay is not available for this Safari profile/device.';
            }
        } catch (error) {
            return 'Debug: ApplePaySession.canMakePayments() threw an error.';
        }

        return '';
    }

    function normalizeContext(context) {
        return String(context || 'default').replace(/-/g, '_');
    }

    function getButtonType(context) {
        return config.button_type || 'plain';
    }

    function joinUrl(base, path) {
        return String(base || '').replace(/\/+$/, '') + '/' + String(path || '').replace(/^\/+/, '');
    }

    function injectStyles() {
        var style;

        if (!doc || doc.getElementById('krepling-apple-pay-inline-styles')) {
            return;
        }

        style = doc.createElement('style');
        style.id = 'krepling-apple-pay-inline-styles';
        style.textContent = [
            '.krepling-apple-pay{width:100%}',
            '.krepling-apple-pay__native{position:relative;display:block}',
            '.krepling-apple-pay__element{display:block;pointer-events:none;--apple-pay-button-width:100%;--apple-pay-button-height:48px;--apple-pay-button-border-radius:4px;--apple-pay-button-padding:0px;--apple-pay-button-box-sizing:border-box}',
            '.krepling-apple-pay__trigger{position:absolute;inset:0;z-index:2;width:100%;height:100%;padding:0;border:0;background:transparent;cursor:pointer;-webkit-appearance:none;appearance:none}',
            /* This invisible button sits directly over the native black Apple Pay button
             * to normalize click handling. Without an explicit override, the WooCommerce
             * theme's global button:hover/:focus rule (a hardcoded purple fill) paints
             * a solid color over it, hiding Apple Pay's required branding. */
            '.krepling-apple-pay__trigger:hover,.krepling-apple-pay__trigger:focus,.krepling-apple-pay__trigger:focus-visible{background:transparent;border-color:transparent;outline:none}',
            '.krepling-apple-pay__fallback{width:100%;min-height:48px;display:inline-flex;align-items:center;justify-content:center;padding:12px 18px;border:0;border-radius:4px;background:#000;color:#fff;font:600 16px/1 -apple-system,BlinkMacSystemFont,"Segoe UI",sans-serif;letter-spacing:-0.02em;cursor:pointer;-webkit-appearance:none;appearance:none}',
            '.krepling-apple-pay--classic .krepling-apple-pay__fallback{display:none}',
            '.krepling-apple-pay__fallback:hover,.krepling-apple-pay__fallback:focus{background:#000;color:#fff;outline:none}',
            '.krepling-apple-pay__status{margin-top:8px;font-size:13px;line-height:1.4;color:#4b5563}',
            '.krepling-apple-pay__status.is-error{color:#b91c1c}',
        ].join('');
        doc.head.appendChild(style);
    }

    function formatAmount(source) {
        var amount = source && source.display_total ? String(source.display_total) : '';

        if (amount === '') {
            amount = '0.00';
        }

        return amount;
    }

    function parsePriceText(value) {
        var normalized = String(value == null ? '' : value).trim();
        var hasComma;
        var hasDot;
        var decimalSeparator;
        var lastCommaIndex;
        var lastDotIndex;

        if (normalized === '') {
            return '';
        }

        normalized = normalized
            .replace(/\u00a0/g, '')
            .replace(/\s+/g, '')
            .replace(/[^0-9,.\-]/g, '');

        if (normalized === '' || normalized === '-' || normalized === '.' || normalized === ',') {
            return '';
        }

        hasComma = normalized.indexOf(',') !== -1;
        hasDot = normalized.indexOf('.') !== -1;

        if (hasComma && hasDot) {
            lastCommaIndex = normalized.lastIndexOf(',');
            lastDotIndex = normalized.lastIndexOf('.');
            decimalSeparator = lastCommaIndex > lastDotIndex ? ',' : '.';
        } else if (hasComma) {
            decimalSeparator = ',';
        } else {
            decimalSeparator = '.';
        }

        if (decimalSeparator === ',') {
            normalized = normalized.replace(/\./g, '').replace(',', '.');
        } else {
            normalized = normalized.replace(/,/g, '');
        }

        normalized = parseFloat(normalized);

        return isFinite(normalized) ? normalized.toFixed(2) : '';
    }

    function amountToNumber(value) {
        var parsed = parseFloat(parsePriceText(value));

        return isFinite(parsed) ? parsed : 0;
    }

    function parseApplePayDate(value) {
        var parsed;

        if (!value) {
            return null;
        }

        if (Object.prototype.toString.call(value) === '[object Date]') {
            return isNaN(value.getTime()) ? null : value;
        }

        if (typeof value !== 'string') {
            return null;
        }

        parsed = new Date(value);

        return isNaN(parsed.getTime()) ? null : parsed;
    }

    function parseSubscriptionData(rawValue) {
        var parsed;
        var regularBilling;
        var trialBilling;

        if (!rawValue || typeof rawValue !== 'string') {
            return null;
        }

        try {
            parsed = JSON.parse(rawValue);
        } catch (error) {
            logApplePayError('subscription-data-parse-failed', error, {
                rawValue: rawValue,
            });
            return null;
        }

        if (!parsed || typeof parsed !== 'object' || !parsed.is_subscription) {
            return null;
        }

        regularBilling = parsed.regularBilling && typeof parsed.regularBilling === 'object'
            ? parsed.regularBilling
            : {};
        trialBilling = parsed.trialBilling && typeof parsed.trialBilling === 'object'
            ? parsed.trialBilling
            : {};

        return {
            is_subscription: !!parsed.is_subscription,
            can_authorize_from_listing: !!parsed.can_authorize_from_listing,
            paymentDescription: typeof parsed.paymentDescription === 'string' ? parsed.paymentDescription : '',
            managementURL: typeof parsed.managementURL === 'string' ? parsed.managementURL : '',
            billingAgreement: typeof parsed.billingAgreement === 'string' ? parsed.billingAgreement : '',
            tokenNotificationURL: typeof parsed.tokenNotificationURL === 'string' ? parsed.tokenNotificationURL : '',
            regularBilling: {
                label: typeof regularBilling.label === 'string' ? regularBilling.label : '',
                amount: typeof regularBilling.amount === 'string' ? regularBilling.amount : '',
                recurringPaymentStartDate: typeof regularBilling.recurringPaymentStartDate === 'string'
                    ? regularBilling.recurringPaymentStartDate
                    : '',
                recurringPaymentIntervalUnit: typeof regularBilling.recurringPaymentIntervalUnit === 'string'
                    ? regularBilling.recurringPaymentIntervalUnit
                    : '',
                recurringPaymentIntervalCount: parseInt(regularBilling.recurringPaymentIntervalCount, 10) || 0,
            },
            trialBilling: {
                label: typeof trialBilling.label === 'string' ? trialBilling.label : '',
                amount: typeof trialBilling.amount === 'string' ? trialBilling.amount : '',
            },
        };
    }

    function normalizeCartSummary(summary) {
        var normalized;

        if (!summary || typeof summary !== 'object') {
            return null;
        }

        normalized = {
            subtotal: parsePriceText(summary.subtotal),
            discount: parsePriceText(summary.discount),
            shipping: parsePriceText(summary.shipping),
            tax: parsePriceText(summary.tax),
            total: parsePriceText(summary.total),
            currency_code: typeof summary.currency_code === 'string' ? summary.currency_code : '',
        };

        if (normalized.total === '') {
            return null;
        }

        return normalized;
    }

    function buildApplePayLineItems(summary) {
        var lineItems = [];
        var subtotal = summary ? amountToNumber(summary.subtotal) : 0;
        var discount = summary ? amountToNumber(summary.discount) : 0;
        var shipping = summary ? amountToNumber(summary.shipping) : 0;
        var tax = summary ? amountToNumber(summary.tax) : 0;

        if (!summary) {
            return lineItems;
        }

        if (subtotal !== 0) {
            lineItems.push({
                label: getString('line_item_subtotal_label', 'Subtotal'),
                amount: subtotal.toFixed(2),
            });
        }

        if (discount > 0) {
            lineItems.push({
                label: getString('line_item_discount_label', 'Discount'),
                amount: '-' + discount.toFixed(2),
            });
        }

        if (shipping !== 0) {
            lineItems.push({
                label: getString('line_item_shipping_label', 'Shipping'),
                amount: shipping.toFixed(2),
            });
        }

        if (tax !== 0) {
            lineItems.push({
                label: getString('line_item_tax_label', 'Tax'),
                amount: tax.toFixed(2),
            });
        }

        return lineItems;
    }

    function getConfiguredCartSummary() {
        return normalizeCartSummary(config.cart_summary);
    }

    function getStoreCartSummary() {
        var wpData = window.wp && window.wp.data ? window.wp.data : null;
        var wcBlocksData = window.wc && window.wc.wcBlocksData ? window.wc.wcBlocksData : null;
        var candidateKeys = [];
        var seen = {};
        var index;
        var key;
        var selector;
        var totals;
        var minorUnit;
        var total;
        var discount;
        var shipping;
        var tax;

        function formatMinorUnitAmount(value, digits) {
            var raw = parseInt(String(value == null ? '' : value), 10);

            if (!isFinite(raw)) {
                return '';
            }

            return (raw / Math.pow(10, digits)).toFixed(digits);
        }

        if (!wpData || typeof wpData.select !== 'function') {
            return null;
        }

        if (wcBlocksData && wcBlocksData.CART_STORE_KEY) {
            candidateKeys.push(wcBlocksData.CART_STORE_KEY);
        }

        candidateKeys.push('wc/store/cart');

        for (index = 0; index < candidateKeys.length; index += 1) {
            key = candidateKeys[index];

            if (!key || seen[key]) {
                continue;
            }

            seen[key] = true;

            try {
                selector = wpData.select(key);
            } catch (error) {
                selector = null;
            }

            if (!selector) {
                continue;
            }

            if (typeof selector.getCartTotals === 'function') {
                totals = selector.getCartTotals();
            }

            if (!totals && typeof selector.getCartData === 'function') {
                totals = selector.getCartData();
                totals = totals && typeof totals === 'object'
                    ? (totals.totals || totals.cartTotals || null)
                    : null;
            }

            if (!totals || typeof totals !== 'object') {
                continue;
            }

            minorUnit = parseInt(totals.currency_minor_unit, 10);
            minorUnit = minorUnit >= 0 ? minorUnit : 2;

            total = amountToNumber(formatMinorUnitAmount(totals.total_price, minorUnit));
            discount = amountToNumber(formatMinorUnitAmount(totals.total_discount, minorUnit));
            shipping = amountToNumber(formatMinorUnitAmount(totals.total_shipping, minorUnit));
            tax = amountToNumber(formatMinorUnitAmount(totals.total_tax, minorUnit));

            return normalizeCartSummary({
                subtotal: (total - shipping - tax + discount).toFixed(2),
                discount: discount.toFixed(2),
                shipping: shipping.toFixed(2),
                tax: tax.toFixed(2),
                total: total.toFixed(2),
                currency_code: totals.currency_code || config.currency_code || 'CAD',
            });
        }

        return null;
    }

    function getClassicCartSummaryFromDom() {
        var totalSelectors = [
            '.cart_totals .order-total .amount',
            '.woocommerce-checkout-review-order-table .order-total .amount',
            '.order-total .amount',
        ];
        var subtotalSelectors = [
            '.cart_totals .cart-subtotal .amount',
            '.woocommerce-checkout-review-order-table .cart-subtotal .amount',
            '.cart-subtotal .amount',
        ];
        var discountSelectors = [
            '.cart_totals .cart-discount .amount',
            '.woocommerce-checkout-review-order-table .cart-discount .amount',
            '.cart-discount .amount',
        ];
        var shippingSelectors = [
            '.cart_totals .shipping .amount',
            '.woocommerce-checkout-review-order-table .shipping .amount',
            '.shipping .amount',
        ];
        var taxSelectors = [
            '.cart_totals .tax-rate .amount',
            '.woocommerce-checkout-review-order-table .tax-rate .amount',
            '.tax-rate .amount',
        ];
        var index;
        var nodes;
        var nodeIndex;
        var value;
        var total = '';
        var subtotal = '';
        var discount = 0;
        var shipping = 0;
        var tax = 0;

        function getFirstMatchingAmount(selectors) {
            var selectorIndex;
            var node;
            var amount;

            if (!doc || typeof doc.querySelector !== 'function') {
                return '';
            }

            for (selectorIndex = 0; selectorIndex < selectors.length; selectorIndex += 1) {
                node = doc.querySelector(selectors[selectorIndex]);

                if (!node) {
                    continue;
                }

                amount = parsePriceText(node.textContent || '');

                if (amount !== '') {
                    return amount;
                }
            }

            return '';
        }

        function getAmountSum(selectors) {
            var selectorIndex;
            var totalAmount = 0;

            if (!doc || typeof doc.querySelectorAll !== 'function') {
                return 0;
            }

            for (selectorIndex = 0; selectorIndex < selectors.length; selectorIndex += 1) {
                nodes = doc.querySelectorAll(selectors[selectorIndex]);

                if (!nodes || !nodes.length) {
                    continue;
                }

                for (nodeIndex = 0; nodeIndex < nodes.length; nodeIndex += 1) {
                    value = parsePriceText(nodes[nodeIndex].textContent || '');

                    if (value !== '') {
                        totalAmount += amountToNumber(value);
                    }
                }

                break;
            }

            return totalAmount;
        }

        total = getFirstMatchingAmount(totalSelectors);

        if (total === '') {
            return null;
        }

        subtotal = getFirstMatchingAmount(subtotalSelectors);
        discount = Math.abs(getAmountSum(discountSelectors));
        shipping = Math.abs(getAmountSum(shippingSelectors));
        tax = Math.abs(getAmountSum(taxSelectors));

        if (subtotal === '') {
            subtotal = (amountToNumber(total) - shipping - tax + discount).toFixed(2);
        }

        return normalizeCartSummary({
            subtotal: subtotal,
            discount: discount.toFixed(2),
            shipping: shipping.toFixed(2),
            tax: tax.toFixed(2),
            total: total,
            currency_code: config.currency_code || 'CAD',
        });
    }

    function getCartSummaryFromSource(source) {
        return normalizeCartSummary(source && source.cart_summary);
    }

    function getCurrentProductUnitPrice() {
        var selectors = [
            '.single_variation_wrap .woocommerce-variation-price ins .amount',
            '.single_variation_wrap .woocommerce-variation-price .amount',
            '.single_variation .price ins .amount',
            '.single_variation .price .amount',
            '.summary .price ins .amount',
            '.summary .price .amount',
            '.product .summary .price ins .amount',
            '.product .summary .price .amount',
        ];
        var index;
        var node;
        var value;

        if (!doc || typeof doc.querySelector !== 'function') {
            return '';
        }

        for (index = 0; index < selectors.length; index += 1) {
            node = doc.querySelector(selectors[index]);

            if (!node) {
                continue;
            }

            value = parsePriceText(node.textContent || '');

            if (value !== '') {
                return value;
            }
        }

        return '';
    }

    function normalizeExpressSource(source) {
        var normalized = source && typeof source === 'object'
            ? Object.assign({}, source)
            : {};
        var quantity = Math.max(1, parseInt(normalized.quantity || '1', 10) || 1);
        var cartSummary;
        var unitPrice;
        var itemLabel;

        normalized.quantity = quantity;

        if (normalized.mode === 'cart') {
            cartSummary = getStoreCartSummary() ||
                getClassicCartSummaryFromDom() ||
                getCartSummaryFromSource(normalized) ||
                getConfiguredCartSummary();

            if (cartSummary) {
                normalized.cart_summary = cartSummary;
                normalized.display_total = cartSummary.total;
                normalized.currency_code = cartSummary.currency_code || normalized.currency_code || config.currency_code || 'CAD';
                normalized.line_items = buildApplePayLineItems(cartSummary);
            }

            return normalized;
        }

        if (normalized.mode === 'single_product') {
            if (normalized.subscription && normalized.subscription.is_subscription) {
                unitPrice = parsePriceText(normalized.display_total);
            } else {
                unitPrice = getCurrentProductUnitPrice() || parsePriceText(normalized.display_total);
            }

            if (unitPrice !== '') {
                normalized.display_total = (amountToNumber(unitPrice) * quantity).toFixed(2);
            }

            itemLabel = String(normalized.product_name || '').trim();

            if (itemLabel !== '' && normalized.display_total) {
                if (quantity > 1) {
                    itemLabel += ' x ' + quantity;
                }

                normalized.line_items = [
                    {
                        label: itemLabel,
                        amount: normalized.display_total,
                    },
                ];
            }
        }

        return normalized;
    }

    function normalizeErrorMessage(data, fallback) {
        if (data && typeof data.message === 'string' && data.message !== '') {
            return data.message;
        }

        if (
            data &&
            data.data &&
            typeof data.data.message === 'string' &&
            data.data.message !== ''
        ) {
            return data.data.message;
        }

        return fallback;
    }

    function getPositiveIntegerConfig(key, fallback) {
        var value = parseInt(config[key], 10);

        return value > 0 ? value : fallback;
    }

    function isEnabledConfig(key) {
        var value = config[key];

        if (value === true || value === 1) {
            return true;
        }

        if (typeof value === 'string') {
            return ['1', 'true', 'yes', 'on'].indexOf(value.toLowerCase()) !== -1;
        }

        return false;
    }

    function createTimeoutError(message, timeoutMs) {
        var error = new Error(message);

        error.kreplingTimeout = true;
        error.timeoutMs = timeoutMs;

        return error;
    }

    function createPaymentCodeExpiredError(message, details) {
        var error = new Error(message);

        error.kreplingPaymentCodeExpired = true;
        error.kreplingDetails = details || null;

        return error;
    }

    function postJson(url, payload, options) {
        var requestOptions = options || {};
        var timeoutMs = parseInt(requestOptions.timeoutMs, 10) || 0;
        var controller = typeof window.AbortController === 'function'
            ? new window.AbortController()
            : null;
        var timerId = 0;

        if (controller && timeoutMs > 0) {
            timerId = window.setTimeout(function () {
                controller.abort();
            }, timeoutMs);
        }

        return window.fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                'X-WP-Nonce': config.nonce || '',
            },
            body: JSON.stringify(payload || {}),
            signal: controller ? controller.signal : undefined,
        }).then(function (response) {
            return response
                .json()
                .catch(function () {
                    return {};
                })
                .then(function (data) {
                    return {
                        ok: response.ok,
                        status: response.status,
                        data: data,
                    };
                });
        }).catch(function (error) {
            if (controller && controller.signal && controller.signal.aborted) {
                throw createTimeoutError(
                    'The request timed out after ' + timeoutMs + 'ms.',
                    timeoutMs
                );
            }

            throw error;
        }).finally(function () {
            if (timerId) {
                window.clearTimeout(timerId);
            }
        });
    }

    function setInlineStatus(wrapper, message, type) {
        var status = wrapper ? wrapper.querySelector('.krepling-apple-pay__status') : null;

        if (!status) {
            return;
        }

        status.textContent = message || '';
        status.classList.toggle('is-error', type === 'error');
    }

    function setFallbackDebugState(fallbackButton, message) {
        if (!fallbackButton) {
            return;
        }

        if (message) {
            fallbackButton.setAttribute('title', message);
            fallbackButton.setAttribute('data-krepling-debug', message);
        } else {
            fallbackButton.removeAttribute('title');
            fallbackButton.removeAttribute('data-krepling-debug');
        }
    }

    function collectVariationData(form) {
        var variation = {};
        var fields;

        if (!form || typeof form.querySelectorAll !== 'function') {
            return variation;
        }

        fields = form.querySelectorAll('[name^="attribute_"]');
        Array.prototype.forEach.call(fields, function (field) {
            if (field && field.name && field.value) {
                variation[field.name] = field.value;
            }
        });

        return variation;
    }

    function buildClassicSource(wrapper) {
        var context = wrapper && wrapper.dataset ? wrapper.dataset.kreplingContext || 'default' : 'default';
        var isChangePaymentContext = context === 'subscription_change_payment';
        var source = {
            context: context,
            mode: isChangePaymentContext ? 'subscription_change_payment' : (context === 'cart' ? 'cart' : 'single_product'),
            display_total: wrapper.dataset.kreplingDisplayTotal || '',
            currency_code: wrapper.dataset.kreplingCurrencyCode || config.currency_code || 'CAD',
            product_id: parseInt(wrapper.dataset.kreplingProductId || '0', 10) || 0,
            product_name: wrapper.dataset.kreplingProductName || '',
            product_type: wrapper.dataset.kreplingProductType || '',
            product_url: wrapper.dataset.kreplingProductUrl || '',
            order_id: parseInt(wrapper.dataset.kreplingOrderId || '0', 10) || 0,
            order_key: wrapper.dataset.kreplingOrderKey || '',
            subscription: parseSubscriptionData(wrapper.dataset.kreplingSubscription || ''),
            quantity: 1,
            variation_id: 0,
            variation: {},
        };
        var form;
        var quantityField;
        var productIdField;
        var variationIdField;
        var hasVariationSelectors;

        if (context === 'cart') {
            source.mode = 'cart';
            source.cart_summary = {
                subtotal: wrapper.dataset.kreplingSubtotal || '',
                discount: wrapper.dataset.kreplingDiscount || '',
                shipping: wrapper.dataset.kreplingShipping || '',
                tax: wrapper.dataset.kreplingTax || '',
                total: wrapper.dataset.kreplingDisplayTotal || '',
                currency_code: wrapper.dataset.kreplingCurrencyCode || config.currency_code || 'CAD',
            };
            return source;
        }

        if (isChangePaymentContext) {
            if (!source.order_id) {
                return {
                    error: getString('generic_error', 'Apple Pay could not be started. Please try again or use another payment method.'),
                };
            }

            return source;
        }

        if (context === 'shop') {
            if (source.subscription && source.subscription.is_subscription) {
                if (source.subscription.can_authorize_from_listing) {
                    return source;
                }

                if (source.product_url) {
                    window.location.href = source.product_url;
                    return null;
                }

                return {
                    error: getString('product_page_required', 'Open the product page to choose options before using Apple Pay.'),
                };
            }

            if (
                source.product_type &&
                source.product_type !== 'simple' &&
                source.product_type !== 'variation'
            ) {
                if (source.product_url) {
                    window.location.href = source.product_url;
                    return null;
                }

                return {
                    error: getString('product_page_required', 'Open the product page to choose options before using Apple Pay.'),
                };
            }

            return source;
        }

        form = doc.querySelector('form.cart');

        if (!form) {
            return source;
        }

        quantityField = form.querySelector('input.qty');
        productIdField = form.querySelector('input[name="add-to-cart"], input[name="product_id"]');
        variationIdField = form.querySelector('input[name="variation_id"]');
        hasVariationSelectors = form.querySelector('[name^="attribute_"]');

        source.quantity = quantityField ? Math.max(1, parseInt(quantityField.value || '1', 10) || 1) : 1;
        source.product_id = productIdField
            ? parseInt(productIdField.value || '0', 10) || source.product_id
            : source.product_id;
        source.variation_id = variationIdField ? parseInt(variationIdField.value || '0', 10) || 0 : 0;
        source.variation = collectVariationData(form);

        if (hasVariationSelectors && !source.variation_id) {
            return {
                error: getString('product_selection_required', 'Select product options before using Apple Pay.'),
            };
        }

        return source;
    }

    function cleanContactValue(value) {
        return typeof value === 'string' ? value.trim() : '';
    }

    function normalizeContactLines(lines) {
        var normalized = [];

        if (!Array.isArray(lines)) {
            return normalized;
        }

        Array.prototype.forEach.call(lines, function (line) {
            var cleaned = cleanContactValue(line);

            if (cleaned !== '') {
                normalized.push(cleaned);
            }
        });

        return normalized;
    }

    function normalizeApplePayContact(contact) {
        return {
            givenName: cleanContactValue(contact && contact.givenName),
            familyName: cleanContactValue(contact && contact.familyName),
            emailAddress: cleanContactValue(contact && contact.emailAddress),
            phoneNumber: cleanContactValue(contact && contact.phoneNumber),
            addressLines: normalizeContactLines(contact && contact.addressLines),
            locality: cleanContactValue(contact && contact.locality),
            administrativeArea: cleanContactValue(contact && contact.administrativeArea),
            postalCode: cleanContactValue(contact && contact.postalCode),
            countryCode: cleanContactValue(contact && contact.countryCode),
            country: cleanContactValue(contact && contact.country),
            subAdministrativeArea: cleanContactValue(contact && contact.subAdministrativeArea),
            subLocality: cleanContactValue(contact && contact.subLocality),
            phoneticGivenName: cleanContactValue(contact && contact.phoneticGivenName),
            phoneticFamilyName: cleanContactValue(contact && contact.phoneticFamilyName),
        };
    }

    function cloneApplePayPayment(payment) {
        try {
            return JSON.parse(JSON.stringify(payment || {}));
        } catch (error) {
            return payment && typeof payment === 'object' ? payment : {};
        }
    }

    function normalizeAuthorizedPayment(payment) {
        var normalized = cloneApplePayPayment(payment);
        var billingContact = normalizeApplePayContact(normalized.billingContact);
        var shippingContact = normalizeApplePayContact(normalized.shippingContact);

        if (billingContact.emailAddress === '' && shippingContact.emailAddress !== '') {
            billingContact.emailAddress = shippingContact.emailAddress;
        }

        if (billingContact.phoneNumber === '' && shippingContact.phoneNumber !== '') {
            billingContact.phoneNumber = shippingContact.phoneNumber;
        }

        if (shippingContact.emailAddress === '' && billingContact.emailAddress !== '') {
            shippingContact.emailAddress = billingContact.emailAddress;
        }

        if (shippingContact.phoneNumber === '' && billingContact.phoneNumber !== '') {
            shippingContact.phoneNumber = billingContact.phoneNumber;
        }

        normalized.billingContact = billingContact;
        normalized.shippingContact = shippingContact;

        if (typeof normalized.transactionIdentifier !== 'string' || normalized.transactionIdentifier === '') {
            normalized.transactionIdentifier =
                normalized &&
                normalized.token &&
                typeof normalized.token.transactionIdentifier === 'string'
                    ? normalized.token.transactionIdentifier
                    : '';
        }

        return normalized;
    }

    function authorizeSource(source, payment, options) {
        var payload = {
            source: source,
            payment: payment,
        };
        var recurringPaymentRequest = buildRecurringPaymentRequest(source);

        if (recurringPaymentRequest) {
            payload.applePayRecurringContext = recurringPaymentRequest;
        }

        return postJson(joinUrl(config.rest_base, 'authorize'), payload, options).then(function (response) {
            if (!response.ok || !response.data || !response.data.success) {
                throw new Error(
                    normalizeErrorMessage(
                        response.data,
                        getString('generic_error', 'Apple Pay could not be started. Please try again or use another payment method.')
                    )
                );
            }

            return response.data;
        });
    }

    function buildRecurringPaymentRequest(source) {
        var subscription = source && source.subscription && typeof source.subscription === 'object'
            ? source.subscription
            : null;
        var recurringBilling;
        var trialBilling;
        var request;
        var recurringStartDate;
        var quantity;
        var recurringLabel;
        var recurringAmount;
        var trialAmount;
        var paymentDescription;
        var trialLabel;

        if (!subscription || !subscription.is_subscription) {
            return null;
        }

        recurringBilling = subscription.regularBilling && typeof subscription.regularBilling === 'object'
            ? subscription.regularBilling
            : {};
        trialBilling = subscription.trialBilling && typeof subscription.trialBilling === 'object'
            ? subscription.trialBilling
            : {};
        quantity = Math.max(1, parseInt(source && source.quantity, 10) || 1);
        recurringLabel = recurringBilling.label || source.product_name || config.display_name || 'Subscription';
        recurringAmount = recurringBilling.amount || formatAmount(source);
        trialAmount = trialBilling.amount || '';

        if (source && source.mode === 'single_product' && quantity > 1) {
            if (recurringLabel) {
                recurringLabel += ' x ' + quantity;
            }

            if (recurringAmount !== '') {
                recurringAmount = (amountToNumber(recurringAmount) * quantity).toFixed(2);
            }

            if (trialAmount !== '') {
                trialAmount = (amountToNumber(trialAmount) * quantity).toFixed(2);
            }
        }

        paymentDescription = subscription.paymentDescription || recurringLabel;
        trialLabel = trialBilling.label || recurringLabel;

        if (source && source.mode === 'single_product' && quantity > 1) {
            paymentDescription = recurringLabel;
            trialLabel = recurringLabel;
        }

        request = {
            paymentDescription: paymentDescription,
            managementURL: subscription.managementURL || config.subscription_management_url || window.location.href,
            regularBilling: {
                label: recurringLabel,
                amount: recurringAmount,
                paymentTiming: 'recurring',
                recurringPaymentIntervalUnit: recurringBilling.recurringPaymentIntervalUnit || 'month',
                recurringPaymentIntervalCount: recurringBilling.recurringPaymentIntervalCount || 1,
            },
        };

        if (subscription.billingAgreement) {
            request.billingAgreement = subscription.billingAgreement;
        }

        if (subscription.tokenNotificationURL) {
            request.tokenNotificationURL = subscription.tokenNotificationURL;
        }

        recurringStartDate = parseApplePayDate(recurringBilling.recurringPaymentStartDate);

        if (recurringStartDate) {
            request.regularBilling.recurringPaymentStartDate = recurringStartDate;
        }

        if (trialAmount !== '') {
            request.trialBilling = {
                label: trialLabel,
                amount: trialAmount,
                paymentTiming: 'recurring',
            };
        }

        return request;
    }

    function buildNativeRequest(source) {
        var request = {
            countryCode: config.country_code || 'CA',
            currencyCode: (source && source.currency_code) || config.currency_code || 'CAD',
            merchantCapabilities: config.merchant_capabilities || ['supports3DS'],
            supportedNetworks: config.supported_networks || ['visa', 'masterCard', 'amex', 'discover'],
            requiredBillingContactFields: ['name', 'email', 'phone', 'postalAddress'],
            requiredShippingContactFields: ['name', 'email', 'phone', 'postalAddress'],
            total: {
                label: config.display_name || 'Krepling',
                amount: formatAmount(source),
            },
        };
        var recurringPaymentRequest = buildRecurringPaymentRequest(source);

        if (source && Array.isArray(source.line_items) && source.line_items.length) {
            request.lineItems = source.line_items;
        }

        if (recurringPaymentRequest) {
            request.recurringPaymentRequest = recurringPaymentRequest;
        }

        return request;
    }

    function startNativeApplePay(source, callbacks) {
        return new Promise(function (resolve, reject) {
            var request;
            var session;
            var sessionVersion;
            var merchantValidationTimeoutMs = getPositiveIntegerConfig('merchant_validation_timeout_ms', 15000);
            var paymentAuthorizationTimeoutMs = getPositiveIntegerConfig('payment_authorization_timeout_ms', 30000);
            var minimumSessionRemainingMs = getPositiveIntegerConfig('merchant_session_minimum_remaining_ms', 5000);
            var forcePaymentCodeExpired = isEnabledConfig('debug_force_payment_code_expired');

            if (!canUseNativeApplePay()) {
                reject(new Error(getString('generic_error', 'Apple Pay could not be started. Please try again or use another payment method.')));
                return;
            }

            sessionVersion = getSupportedApplePayVersion();

            if (sessionVersion < 1) {
                reject(new Error('This Safari session does not support a compatible Apple Pay version.'));
                return;
            }

            request = buildNativeRequest(source);

            try {
                logApplePayDebug('native-session-creating', {
                    version: sessionVersion,
                    request: request,
                    source: source,
                });
                session = new window.ApplePaySession(sessionVersion, request);
            } catch (error) {
                logApplePayError('native-session-create-failed', error, {
                    version: sessionVersion,
                    request: request,
                });
                reject(
                    new Error(
                        error && error.message
                            ? 'Apple Pay session creation failed: ' + error.message
                            : 'Apple Pay session creation failed before the payment sheet could open.'
                    )
                );
                return;
            }

            session.onvalidatemerchant = function (event) {
                logApplePayDebug('merchant-validation-started', {
                    validationURL: event && event.validationURL ? event.validationURL : '',
                    timeoutMs: merchantValidationTimeoutMs,
                });

                postJson(joinUrl(config.rest_base, 'session'), {
                    validationURL: event.validationURL,
                    source: source,
                }, {
                    timeoutMs: merchantValidationTimeoutMs,
                })
                    .then(function (response) {
                        var merchantSession;
                        var expiresAt;
                        var remainingMs;

                        if (!response.ok || !response.data || !response.data.merchantSession) {
                            throw new Error(
                                normalizeErrorMessage(
                                    response.data,
                                    getString('generic_error', 'Apple Pay could not be started. Please try again or use another payment method.')
                                )
                            );
                        }

                        merchantSession = response.data.merchantSession;
                        expiresAt = parseInt(merchantSession.expiresAt, 10) || 0;
                        remainingMs = expiresAt > 0 ? expiresAt - Date.now() : 0;

                        logApplePayDebug('merchant-validation-session-received', {
                            status: response.status,
                            epochTimestamp: parseInt(merchantSession.epochTimestamp, 10) || 0,
                            expiresAt: expiresAt,
                            remainingMs: remainingMs,
                        });

                        if (forcePaymentCodeExpired) {
                            logApplePayDebug('payment-code-expiry-test-enabled', {
                                expiresAt: expiresAt,
                            });
                            remainingMs = 0;
                        }

                        if (forcePaymentCodeExpired || (expiresAt > 0 && remainingMs <= 0)) {
                            throw createPaymentCodeExpiredError(
                                'Apple Pay payment code expired. Please tap Apple Pay again to generate a new payment code.',
                                {
                                    expiresAt: expiresAt,
                                    remainingMs: remainingMs,
                                    forced: forcePaymentCodeExpired,
                                }
                            );
                        }

                        if (expiresAt > 0 && remainingMs <= minimumSessionRemainingMs) {
                            logApplePayError(
                                'payment-code-expiring-soon',
                                new Error('Apple Pay payment code is close to expiring.'),
                                {
                                    remainingMs: remainingMs,
                                    minimumRemainingMs: minimumSessionRemainingMs,
                                }
                            );
                            logApplePayError(
                                'merchant-validation-session-near-expiry',
                                new Error('Apple Pay merchant session is close to expiring.'),
                                {
                                    remainingMs: remainingMs,
                                    minimumRemainingMs: minimumSessionRemainingMs,
                                }
                            );
                        }

                        try {
                            session.completeMerchantValidation(merchantSession);
                            logApplePayDebug('merchant-validation-complete', {
                                status: response.status,
                            });
                        } catch (error) {
                            logApplePayError('merchant-validation-complete-failed', error, {
                                status: response.status,
                            });
                            throw error;
                        }
                    })
                    .catch(function (error) {
                        if (error && error.kreplingTimeout) {
                            logApplePayError('merchant-validation-timeout', error, {
                                timeoutMs: error.timeoutMs || merchantValidationTimeoutMs,
                            });
                        } else if (error && error.kreplingPaymentCodeExpired) {
                            logApplePayError('payment-code-expired', error, error.kreplingDetails || null);
                        } else {
                            logApplePayError('merchant-validation-failed', error);
                        }
                        session.abort();
                        reject(error);
                    });
            };

            session.onpaymentauthorized = function (event) {
                var normalizedPayment = normalizeAuthorizedPayment(event && event.payment ? event.payment : {});

                logApplePayDebug('payment-authorized', {
                    transactionIdentifier: normalizedPayment.transactionIdentifier || '',
                    hasBillingEmail: normalizedPayment.billingContact && normalizedPayment.billingContact.emailAddress ? true : false,
                    hasBillingPhone: normalizedPayment.billingContact && normalizedPayment.billingContact.phoneNumber ? true : false,
                    hasShippingEmail: normalizedPayment.shippingContact && normalizedPayment.shippingContact.emailAddress ? true : false,
                    hasShippingPhone: normalizedPayment.shippingContact && normalizedPayment.shippingContact.phoneNumber ? true : false,
                    timeoutMs: paymentAuthorizationTimeoutMs,
                });
                    authorizeSource(source, normalizedPayment, {
                    timeoutMs: paymentAuthorizationTimeoutMs,
                })
                    .then(function (result) {
                        session.completePayment(window.ApplePaySession.STATUS_SUCCESS);
                        logApplePayDebug('payment-complete-success', {
                            redirect_url: result && result.redirect_url ? result.redirect_url : '',
                        });
                        if (callbacks && typeof callbacks.onSuccess === 'function') {
                            callbacks.onSuccess(result);
                        }
                        resolve(result);
                        if (result && result.redirect_url) {
                            window.location.href = result.redirect_url;
                        }
                    })
                    .catch(function (error) {
                        session.completePayment(window.ApplePaySession.STATUS_FAILURE);
                        if (error && error.kreplingTimeout) {
                            logApplePayError('payment-authorization-timeout', error, {
                                timeoutMs: error.timeoutMs || paymentAuthorizationTimeoutMs,
                            });
                        } else {
                            logApplePayError('payment-complete-failed', error);
                        }
                        if (callbacks && typeof callbacks.onError === 'function') {
                            error.kreplingHandled = true;
                            callbacks.onError(error.message);
                        }
                        reject(error);
                    });
            };

            session.oncancel = function () {
                logApplePayDebug('payment-cancelled');
                if (callbacks && typeof callbacks.onCancel === 'function') {
                    callbacks.onCancel();
                }
                resolve({ cancelled: true });
            };

            try {
                logApplePayDebug('native-session-begin', {
                    version: sessionVersion,
                });
                session.begin();
            } catch (error) {
                logApplePayError('native-session-begin-failed', error, {
                    version: sessionVersion,
                });
                reject(
                    new Error(
                        error && error.message
                            ? 'Apple Pay could not open the payment sheet: ' + error.message
                            : 'Apple Pay could not open the payment sheet.'
                    )
                );
            }
        });
    }

    function startExpressCheckout(source, callbacks) {
        source = normalizeExpressSource(source);

        if (!canMakePayment()) {
            var reason = getNativeApplePayUnavailableReason();
            var error = new Error(
                reason !== ''
                    ? reason
                    : getString('generic_error', 'Apple Pay could not be started. Please try again or use another payment method.')
            );

            if (callbacks && typeof callbacks.onError === 'function') {
                error.kreplingHandled = true;
                callbacks.onError(error.message);
            }

            return Promise.reject(error);
        }

        if (canStartNativeApplePay()) {
            return startNativeApplePay(source, callbacks);
        }

        return Promise.reject(
            new Error(
                getNativeApplePayUnavailableReason() ||
                getString('generic_error', 'Apple Pay could not be started. Please try again or use another payment method.')
            )
        );
    }

    function handleClassicWrapperClick(wrapper, event) {
        var source;

        if (!wrapper || !wrapper.dataset) {
            return;
        }

        logApplePayDebug('classic-button-clicked', {
            context: wrapper.dataset.kreplingContext || 'default',
        });

        if (event && typeof event.preventDefault === 'function') {
            event.preventDefault();
        }

        source = buildClassicSource(wrapper);

        if (!source) {
            return;
        }

        if (source.error) {
            setInlineStatus(wrapper, source.error, 'error');
            return;
        }

        setInlineStatus(wrapper, '', '');

        startExpressCheckout(source, {
            onError: function (message) {
                setInlineStatus(wrapper, message, 'error');
            },
        }).catch(function (error) {
            setInlineStatus(
                wrapper,
                error && error.message
                    ? error.message
                    : getString('generic_error', 'Apple Pay could not be started. Please try again or use another payment method.'),
                'error'
            );
        });
    }

    function configureClassicWrapper(wrapper) {
        var nativeContainer;
        var officialButton;
        var triggerButton;
        var fallbackButton;

        if (!wrapper || !wrapper.dataset) {
            return;
        }

        nativeContainer = wrapper.querySelector('.krepling-apple-pay__native');
        officialButton = wrapper.querySelector('.krepling-apple-pay__element');
        triggerButton = wrapper.querySelector('.krepling-apple-pay__trigger');
        fallbackButton = wrapper.querySelector('.krepling-apple-pay__fallback');
        if (!canMakePayment()) {
            wrapper.style.display = 'none';
            return;
        }

        wrapper.style.display = '';

        if (nativeContainer) {
            nativeContainer.style.display = 'block';
        }

        if (officialButton) {
            officialButton.setAttribute(
                'type',
                getButtonType(wrapper.dataset.kreplingContext || 'default')
            );
        }

        if (fallbackButton) {
            fallbackButton.style.display = 'none';
            setFallbackDebugState(fallbackButton, '');
        }

        setInlineStatus(wrapper, '', '');

        if (wrapper.dataset.kreplingApplePayBound === 'yes') {
            return;
        }

        wrapper.dataset.kreplingApplePayBound = 'yes';

        if (triggerButton) {
            triggerButton.addEventListener('click', function (event) {
                handleClassicWrapperClick(wrapper, event);
            });
        }

        if (fallbackButton) {
            fallbackButton.addEventListener('click', function (event) {
                handleClassicWrapperClick(wrapper, event);
            });
        }
    }

    function bindClassicButtons(root) {
        var scope = root && typeof root.querySelectorAll === 'function' ? root : doc;
        var wrappers;

        if (!scope || typeof scope.querySelectorAll !== 'function') {
            return;
        }

        injectStyles();
        wrappers = scope.querySelectorAll('[data-krepling-apple-pay]');
        Array.prototype.forEach.call(wrappers, configureClassicWrapper);
    }

    function bindDelegatedClassicClicks() {
        if (delegatedClassicClicksBound || !doc || typeof doc.addEventListener !== 'function') {
            return;
        }

        delegatedClassicClicksBound = true;

        doc.addEventListener('click', function (event) {
            var target = event && event.target && typeof event.target.closest === 'function'
                ? event.target.closest('.krepling-apple-pay__trigger, .krepling-apple-pay__fallback')
                : null;
            var wrapper;

            if (!target) {
                return;
            }

            wrapper = typeof target.closest === 'function'
                ? target.closest('[data-krepling-apple-pay]')
                : null;

            if (!wrapper) {
                return;
            }

            if (wrapper.dataset && wrapper.dataset.kreplingApplePayBound === 'yes') {
                return;
            }

            configureClassicWrapper(wrapper);
            handleClassicWrapperClick(wrapper, event);
        });
    }

    function bindWooEvents() {
        var $;

        if (wooEventsBound || !window.jQuery) {
            return;
        }

        wooEventsBound = true;
        $ = window.jQuery;

        $(doc.body).on(
            'updated_wc_div updated_cart_totals wc_fragments_refreshed found_variation reset_data',
            function () {
                bindClassicButtons();
            }
        );
    }

    window.KreplingApplePay = {
        canMakePayment: canMakePayment,
        shouldUseFallbackButton: shouldUseFallbackButton,
        ensureStyles: injectStyles,
        getSupportedVersion: getSupportedApplePayVersion,
        getLastDebugState: function () {
            return window.kreplingApplePayLastDebug || null;
        },
        getButtonLabel: function () {
            return getString('button_label', 'Apple Pay');
        },
        getFallbackButtonLabel: function () {
            return getString('fallback_button_label', 'Express Checkout');
        },
        getButtonLocale: function () {
            return config.locale || 'en-US';
        },
        getButtonType: getButtonType,
        startExpressCheckout: startExpressCheckout,
        bindClassicButtons: bindClassicButtons,
    };

    if (doc) {
        injectStyles();

        if (doc.readyState === 'loading') {
            doc.addEventListener('DOMContentLoaded', function () {
                bindClassicButtons();
                bindDelegatedClassicClicks();
                bindWooEvents();
            });
        } else {
            bindClassicButtons();
            bindDelegatedClassicClicks();
            bindWooEvents();
        }

        window.addEventListener('pageshow', function () {
            bindClassicButtons();
            bindDelegatedClassicClicks();
        });
    }
})();
