/*
 * Send the tokenize request with an Authorization header. The hosted-fields SDK puts the
 * authorization in the request body, which the PCI gateway doesn't accept (403), so block
 * checkout card payments failed. Same behaviour as the classic checkout's patch in
 * assets/js/legacy-checkout/hosted-fields.js. Defined once per page.
 */
/*
 * Check the card values before they are sent, so an empty or malformed card shows a clear
 * message instead of reaching the card service (or the processor, for a short CVV).
 */
if (!window.kreplingValidateCardValues) {
    window.kreplingValidateCardValues = function (values) {
        var number = String(values.cardNumber || '').replace(/\D/g, '');
        var expiry = String(values.expiry || '').replace(/\D/g, '');
        var cvv = String(values.cvv || '').replace(/\D/g, '');
        if (!number && !expiry && !cvv) return 'Enter your card details';
        var sum = 0;
        for (var i = 0; i < number.length; i++) {
            var digit = Number(number.charAt(number.length - 1 - i));
            if (i % 2 === 1) { digit *= 2; if (digit > 9) digit -= 9; }
            sum += digit;
        }
        if (number.length < 12 || number.length > 19 || sum % 10 !== 0) return 'Enter a valid card number';
        if (expiry.length !== 4 && expiry.length !== 6) return 'Enter a valid expiration date';
        var month = Number(expiry.slice(0, 2));
        var year = Number(expiry.slice(2));
        if (year < 100) year += 2000;
        if (month < 1 || month > 12) return 'Enter a valid expiration date';
        var now = new Date();
        if (year < now.getFullYear() || (year === now.getFullYear() && month < now.getMonth() + 1)) return 'Your card has expired';
        var cvvLength = /^3[47]/.test(number) ? 4 : 3;
        if (cvv.length !== cvvLength) return 'Enter the ' + cvvLength + '-digit security code';
        return '';
    };
    window.kreplingTokenizeErrorMessage = function (result) {
        if (result && typeof result.message === 'string' && result.message) return result.message;
        if (result && typeof result.detail === 'string' && result.detail) return result.detail;
        // Field errors arrive as {"paymentMethod": ["CVV must contain 3 digits."]}.
        var first = function (value) {
            if (typeof value === 'string') return value;
            if (value && typeof value === 'object') {
                var keys = Object.keys(value);
                for (var i = 0; i < keys.length; i++) {
                    var found = first(value[keys[i]]);
                    if (found) return found;
                }
            }
            return '';
        };
        return first(result) || 'Check your card details and try again.';
    };
}

if (!window.kreplingUseHeaderAuthTokenize) {
    window.kreplingUseHeaderAuthTokenize = function (instance, iframeOrigin, tokenizationUrl, authorization) {
        if (!instance || !tokenizationUrl) {
            return instance;
        }
        instance.tokenize = function (payload) {
            return new Promise(function (resolve, reject) {
                var fields = ['cardNumber', 'expiry', 'cvv'];
                var collected = {};
                var remaining = fields.length;
                var listeners = [];
                var settled = false;
                function cleanup() {
                    listeners.forEach(function (l) { window.removeEventListener('message', l); });
                }
                fields.forEach(function (fieldName) {
                    var onMessage = function (event) {
                        if (settled || event.origin !== iframeOrigin) return;
                        var data = event.data;
                        if (!data || data.source !== 'krepling-field' || data.type !== 'value' || data.field !== fieldName) return;
                        collected[fieldName] = data.value;
                        if (--remaining > 0) return;
                        settled = true;
                        cleanup();
                        var cardError = window.kreplingValidateCardValues(collected);
                        if (cardError) {
                            reject(new Error(cardError));
                            return;
                        }
                        var body = Object.assign({}, payload || {});
                        body.paymentMethod = Object.assign({}, body.paymentMethod || {});
                        body.paymentMethod.cardNumber = collected.cardNumber || '';
                        body.paymentMethod.expiry = (collected.expiry || '').replace(/\s+/g, '');
                        body.paymentMethod.cvv = collected.cvv || '';
                        var headers = { 'Content-Type': 'application/json' };
                        if (authorization) headers.Authorization = authorization;
                        fetch(tokenizationUrl, { method: 'POST', headers: headers, body: JSON.stringify(body), credentials: 'omit' })
                            .then(function (response) {
                                return response.json().then(function (result) {
                                    if (!response.ok) reject(new Error(window.kreplingTokenizeErrorMessage(result)));
                                    else resolve(result);
                                });
                            })
                            .catch(reject);
                    };
                    window.addEventListener('message', onMessage);
                    listeners.push(onMessage);
                });
                document.querySelectorAll('iframe').forEach(function (iframe) {
                    try {
                        var match = (iframe.src || '').match(/[?&]field=([^&]+)/);
                        if (match && fields.indexOf(decodeURIComponent(match[1])) >= 0) {
                            iframe.contentWindow.postMessage({ source: 'krepling-sdk', type: 'getValue', field: decodeURIComponent(match[1]) }, iframeOrigin);
                        }
                    } catch (e) { /* cross-origin frame not ready */ }
                });
                setTimeout(function () {
                    if (!settled) { cleanup(); reject(new Error('Field timeout during tokenize')); }
                }, 5000);
            });
        };
        return instance;
    };
}

(function () {
    // Capitalize the first letter of every word in the cardholder name as the user types.
    // Delegated on document so it covers the field across re-renders and both checkouts;
    // guarded so it only binds once per page.
    if (window.__kreplingCardholderNameTitleCaseBound) {
        return;
    }
    window.__kreplingCardholderNameTitleCaseBound = true;

    function capitalizeCardholderWords(value) {
        return String(value).replace(/\S+/g, function (word) {
            return word.charAt(0).toUpperCase() + word.slice(1);
        });
    }

    document.addEventListener('input', function (event) {
        var node = event.target;

        if (!node || node.id !== 'card_holder_name') {
            return;
        }

        var start = node.selectionStart;
        var end = node.selectionEnd;
        var next = capitalizeCardholderWords(node.value);

        if (next === node.value) {
            return;
        }

        node.value = next;

        // Only letter case changes, so length is unchanged and the caret stays valid.
        try {
            node.setSelectionRange(start, end);
        } catch (error) {
            // Some input states disallow setSelectionRange; safe to ignore.
        }
    }, true);
})();

(function() {
    function initializeKreplingSubscriptionTokenSelector(root) {
        if (!root || root.dataset.kreplingSubscriptionTokenInitialized === '1') {
            return;
        }

        var hiddenField = root.querySelector('#wc-krepling-payment-token');
        var buttons = root.querySelectorAll('[data-krepling-token-button]');
        var fieldsWrapper = root.querySelector('[data-krepling-new-card-fields]');
        var newCardPanel = root.querySelector('[data-krepling-new-card-panel]');
        var fieldInputs = fieldsWrapper
            ? fieldsWrapper.querySelectorAll('input, select, textarea')
            : [];
        var resizeObserver = null;

        function getContentHeight(node) {
            if (!node) {
                return 0;
            }

            return Math.ceil(node.scrollHeight || node.offsetHeight || 0);
        }

        function syncExpandedHeight() {
            if (
                !fieldsWrapper ||
                !fieldsWrapper.classList.contains('is-expanded')
            ) {
                return;
            }

            fieldsWrapper.style.maxHeight = getContentHeight(fieldsWrapper) + 'px';
        }

        function toggleNewCardFields(showNewCard, animate) {
            var shouldAnimate = animate !== false;
            var nextHeight;

            if (!fieldsWrapper) {
                return;
            }

            fieldInputs.forEach(function(field) {
                field.disabled = !showNewCard;
            });

            fieldsWrapper.setAttribute('aria-hidden', showNewCard ? 'false' : 'true');

            if (!shouldAnimate) {
                fieldsWrapper.classList.toggle('is-expanded', showNewCard);
                fieldsWrapper.classList.toggle('is-collapsed', !showNewCard);
                fieldsWrapper.style.maxHeight = showNewCard
                    ? getContentHeight(fieldsWrapper) + 'px'
                    : '0px';
                return;
            }

            nextHeight = getContentHeight(fieldsWrapper);

            if (showNewCard) {
                fieldsWrapper.classList.remove('is-collapsed');
                fieldsWrapper.classList.add('is-expanded');
                fieldsWrapper.style.maxHeight = '0px';

                if (typeof window.requestAnimationFrame === 'function') {
                    window.requestAnimationFrame(function() {
                        fieldsWrapper.style.maxHeight = (getContentHeight(fieldsWrapper) || nextHeight) + 'px';
                    });
                } else {
                    fieldsWrapper.style.maxHeight = (getContentHeight(fieldsWrapper) || nextHeight) + 'px';
                }

                return;
            }

            fieldsWrapper.style.maxHeight = (nextHeight || getContentHeight(fieldsWrapper)) + 'px';

            if (typeof window.requestAnimationFrame === 'function') {
                window.requestAnimationFrame(function() {
                    fieldsWrapper.classList.remove('is-expanded');
                    fieldsWrapper.classList.add('is-collapsed');
                    fieldsWrapper.style.maxHeight = '0px';
                });
            } else {
                fieldsWrapper.classList.remove('is-expanded');
                fieldsWrapper.classList.add('is-collapsed');
                fieldsWrapper.style.maxHeight = '0px';
            }
        }

        function selectMode(mode, tokenId, animate) {
            var usingSavedToken = mode === 'saved' && tokenId !== '';

            if (hiddenField) {
                hiddenField.value = usingSavedToken ? tokenId : 'new';
            }

            buttons.forEach(function(button) {
                var isSelected = button.dataset.kreplingMode === mode &&
                    (mode !== 'saved' || button.dataset.kreplingTokenId === tokenId);

                button.classList.toggle('is-active', isSelected);
                button.classList.toggle('active_card', isSelected);
                button.setAttribute('aria-pressed', isSelected ? 'true' : 'false');
            });

            if (newCardPanel) {
                newCardPanel.classList.toggle('is-active', !usingSavedToken);
                newCardPanel.classList.toggle('active_card', !usingSavedToken);
            }

            toggleNewCardFields(!usingSavedToken, animate);

            if (
                typeof root.dispatchEvent === 'function' &&
                typeof window.CustomEvent === 'function'
            ) {
                root.dispatchEvent(new CustomEvent('krepling:card-mode-change', {
                    detail: {
                        mode: usingSavedToken ? 'saved' : 'new',
                        tokenId: usingSavedToken ? tokenId : ''
                    }
                }));
            }
        }

        buttons.forEach(function(button) {
            button.addEventListener('click', function(event) {
                event.preventDefault();
                selectMode(
                    button.dataset.kreplingMode || 'new',
                    button.dataset.kreplingTokenId || '',
                    true
                );
            });
        });

        if (
            typeof window.ResizeObserver === 'function' &&
            fieldsWrapper
        ) {
            resizeObserver = new window.ResizeObserver(function() {
                syncExpandedHeight();
            });

            resizeObserver.observe(fieldsWrapper);
        } else if (typeof window.addEventListener === 'function') {
            window.addEventListener('resize', syncExpandedHeight);
        }

        root.dataset.kreplingSubscriptionTokenInitialized = '1';

        if (hiddenField && hiddenField.value && hiddenField.value !== 'new') {
            selectMode('saved', hiddenField.value, false);
        } else {
            selectMode('new', '', false);
        }
    }

    function bootKreplingSubscriptionTokenSelectors() {
        document.querySelectorAll('[data-krepling-subscription-token-selector]').forEach(function(root) {
            initializeKreplingSubscriptionTokenSelector(root);
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootKreplingSubscriptionTokenSelectors);
    } else {
        bootKreplingSubscriptionTokenSelectors();
    }

    if (window.jQuery) {
        jQuery(document.body).on('updated_checkout', bootKreplingSubscriptionTokenSelectors);
    }
}());

(function() {
    var hostedFieldsScriptPromise = null;
    var hostedFieldsAuthorizationPromise = null;

    function parseRootConfig(root) {
        var raw = root ? root.getAttribute('data-krepling-change-payment-config') : '';

        if (!raw) {
            return {};
        }

        try {
            return JSON.parse(raw);
        } catch (error) {
            return {};
        }
    }

    function getHostedFieldsRoot(root) {
        return root ? root.querySelector('[data-krepling-hosted-fields="1"]') : null;
    }

    function getSubmitButton(form) {
        if (!form) {
            return null;
        }

        return form.querySelector('button[name="woocommerce_pay"]') ||
            form.querySelector('#place_order') ||
            form.querySelector('button[type="submit"]') ||
            form.querySelector('input[type="submit"]');
    }

    function getState(root) {
        if (!root) {
            return null;
        }

        if (!root.kreplingChangePaymentHostedFieldsState) {
            root.kreplingChangePaymentHostedFieldsState = {
                instance: null,
                initPromise: null,
                readyFields: {},
                fieldStates: {},
                initError: '',
                dirty: true,
            };
        }

        return root.kreplingChangePaymentHostedFieldsState;
    }

    function normalizeBrand(value) {
        // The hosted-fields SDK reports short codes ("v", "m", "a"…). Map them to
        // the logo slugs we ship (assets/images/cardType/<slug>.svg); unknown → ''.
        var key = String(value || '').trim().toLowerCase().replace(/[^a-z]/g, '');
        var map = {
            visa: 'visa', vi: 'visa', v: 'visa',
            mastercard: 'mastercard', master: 'mastercard', mc: 'mastercard', m: 'mastercard',
            amex: 'amex', americanexpress: 'amex', a: 'amex', ax: 'amex', ae: 'amex', x: 'amex',
            discover: 'discover', disc: 'discover', d: 'discover', r: 'discover',
            diners: 'diners', dinersclub: 'diners',
            jcb: 'jcb', j: 'jcb',
            unionpay: 'unionpay', chinaunionpay: 'unionpay'
        };

        return map[key] || '';
    }

    function getDefaultCardLogoMarkup() {
        return '<svg width="32" height="21" viewBox="0 0 32 21" fill="none" xmlns="http://www.w3.org/2000/svg">' +
            '<path d="M0 7H31.56V18.51C31.56 19.8852 30.4452 21 29.07 21H2.49C1.11481 21 0 19.8852 0 18.51V7Z" fill="#BBBBBB"/>' +
            '<path d="M0 2.49C0 1.11481 1.11481 0 2.49 0H29.07C30.4452 0 31.56 1.11481 31.56 2.49V4H0V2.49Z" fill="#BBBBBB"/>' +
            '<line x1="3" y1="17" x2="11.1562" y2="17" stroke="#EFEFEF" stroke-width="2"/>' +
            '<rect x="24" y="14" width="4.53125" height="4.53125" rx="1.5" fill="#EFEFEF"/>' +
            '</svg>';
    }

    function updateCardLogo(root, config, brand) {
        var cardLogo = root ? root.querySelector('#cardlogo') : null;
        var normalizedBrand = normalizeBrand(brand);
        var baseUrl = config && config.baseUrl ? String(config.baseUrl).trim() : '';

        if (!cardLogo) {
            return;
        }

        if (normalizedBrand && baseUrl) {
            cardLogo.innerHTML = '<img src="' + baseUrl + 'assets/images/cardType/' + normalizedBrand + '.svg" alt="">';
            return;
        }

        cardLogo.innerHTML = getDefaultCardLogoMarkup();
    }

    function getErrorNode(root) {
        return root ? root.querySelector('#cardDetailsError') : null;
    }

    function getCardholderErrorNode(root) {
        return root ? root.querySelector('#cardHolderNameError') : null;
    }

    function setValidationMessage(node, message) {
        if (!node) {
            return;
        }

        node.textContent = message || '';

        if (message) {
            node.classList.add('card_details_error');
            return;
        }

        node.classList.remove('card_details_error');
    }

    function clearValidationMessage(node) {
        if (!node) {
            return;
        }

        node.textContent = '';
        node.classList.remove('card_details_error');
    }

    function addErrorBorder(targets) {
        var list = Array.isArray(targets) ? targets : [targets];

        list.forEach(function(target) {
            if (target && target.classList) {
                target.classList.add('addErrorBorder');
            }
        });
    }

    function clearErrorBorder(targets) {
        var list = Array.isArray(targets) ? targets : [targets];

        list.forEach(function(target) {
            if (target && target.classList) {
                target.classList.remove('addErrorBorder');
            }
        });
    }

    function getFieldMount(root, fieldName) {
        if (!root) {
            return null;
        }

        if (fieldName === 'cardNumber') {
            return root.querySelector('#krepling-card-number');
        }

        if (fieldName === 'expiry') {
            return root.querySelector('#krepling-expiry');
        }

        if (fieldName === 'cvv') {
            return root.querySelector('#krepling-cvv');
        }

        return null;
    }

    function applyHostedFieldState(root, fieldName, payload) {
        var state = getState(root);
        var target = fieldName ? getFieldMount(root, fieldName) : null;
        var nextState = payload && typeof payload === 'object' ? payload : {};

        if (!state || !fieldName) {
            return;
        }

        state.fieldStates[fieldName] = Object.assign({}, state.fieldStates[fieldName] || {}, nextState);
        markDirty(root);

        if (target) {
            if (nextState && nextState.error && !nextState.empty) {
                addErrorBorder(target);
            } else if (nextState && nextState.empty === false) {
                clearErrorBorder(target);
            }
        }

        if (hostedFieldsOperational(state)) {
            clearValidationMessage(getErrorNode(root));
        }

        syncSubmitButtonState(root);
    }

    function scheduleSubmitButtonStateSync(root) {
        if (!root) {
            return;
        }

        if (root.kreplingHostedFieldsSyncTimer) {
            window.clearTimeout(root.kreplingHostedFieldsSyncTimer);
        }

        root.kreplingHostedFieldsSyncTimer = window.setTimeout(function() {
            syncSubmitButtonState(root);
            root.kreplingHostedFieldsSyncTimer = null;
        }, 80);
    }

    function loadHostedFieldsScript(config) {
        if (window.KreplingHostedFields && typeof window.KreplingHostedFields.create === 'function') {
            return Promise.resolve(window.KreplingHostedFields);
        }

        if (hostedFieldsScriptPromise) {
            return hostedFieldsScriptPromise;
        }

        hostedFieldsScriptPromise = new Promise(function(resolve, reject) {
            var existingScript = window.document.querySelector('script[data-krepling-hosted-fields-sdk="1"]');
            var script;

            function handleLoad() {
                if (window.KreplingHostedFields && typeof window.KreplingHostedFields.create === 'function') {
                    resolve(window.KreplingHostedFields);
                    return;
                }

                reject(new Error('Krepling hosted fields SDK loaded without an initializer.'));
            }

            function handleError() {
                reject(new Error('Card payment could not load. Check your connection or turn off content blockers for this page, then refresh.'));
            }

            if (existingScript) {
                existingScript.addEventListener('load', handleLoad, { once: true });
                existingScript.addEventListener('error', handleError, { once: true });

                if (window.KreplingHostedFields && typeof window.KreplingHostedFields.create === 'function') {
                    resolve(window.KreplingHostedFields);
                }

                return;
            }

            script = window.document.createElement('script');
            script.src = String(config.sdkUrl || '');
            script.async = true;
            script.dataset.kreplingHostedFieldsSdk = '1';
            script.addEventListener('load', handleLoad, { once: true });
            script.addEventListener('error', handleError, { once: true });
            window.document.head.appendChild(script);
        }).catch(function(error) {
            hostedFieldsScriptPromise = null;
            throw error;
        });

        return hostedFieldsScriptPromise;
    }

    function fetchHostedFieldsAuthorization(config) {
        if (hostedFieldsAuthorizationPromise) {
            return hostedFieldsAuthorizationPromise;
        }

        hostedFieldsAuthorizationPromise = window.fetch(String(config.authorizationEndpoint || ''), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json'
            }
        }).then(function(response) {
            if (!response.ok) {
                throw new Error('Card payments are unavailable right now. Please try again later or contact the store.');
            }

            return response.json();
        }).then(function(data) {
            if (!data || typeof data.authorization !== 'string' || !data.authorization) {
                throw new Error('Secure card fields authorization response was invalid.');
            }

            return data.authorization;
        }).catch(function(error) {
            hostedFieldsAuthorizationPromise = null;
            throw error;
        });

        return hostedFieldsAuthorizationPromise;
    }

    function clearTokenizedHiddenInputs(form) {
        if (!form) {
            return;
        }

        form.querySelectorAll('input[data-krepling-tokenized-input="1"]').forEach(function(node) {
            if (node && node.parentNode) {
                node.parentNode.removeChild(node);
            }
        });
    }

    function setTokenizedHiddenInput(form, name, value) {
        var selector = 'input[data-krepling-tokenized-input="1"][name="' + String(name).replace(/"/g, '\\"') + '"]';
        var input = form.querySelector(selector);

        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = name;
            input.dataset.kreplingTokenizedInput = '1';
            form.appendChild(input);
        }

        input.value = value;
    }

    function markDirty(root) {
        var state = getState(root);
        var form = root ? root.closest('form') : null;

        if (!state) {
            return;
        }

        state.dirty = true;
        clearTokenizedHiddenInputs(form);
    }

    function allHostedFieldsReady(state) {
        return !!(
            state &&
            state.readyFields &&
            state.readyFields.cardNumber &&
            state.readyFields.expiry &&
            state.readyFields.cvv
        );
    }

    function hasHostedFieldState(fieldState) {
        return !!(
            fieldState &&
            typeof fieldState === 'object' &&
            Object.prototype.hasOwnProperty.call(fieldState, 'empty')
        );
    }

    function hasHostedFieldSignals(state) {
        var fieldStates = state && state.fieldStates ? state.fieldStates : {};

        return hasHostedFieldState(fieldStates.cardNumber) &&
            hasHostedFieldState(fieldStates.expiry) &&
            hasHostedFieldState(fieldStates.cvv);
    }

    function hostedFieldsOperational(state) {
        return allHostedFieldsReady(state) || hasHostedFieldSignals(state);
    }

    function hostedFieldsMounted(root) {
        return !!(
            getFieldMount(root, 'cardNumber') &&
            getFieldMount(root, 'cardNumber').querySelector('iframe') &&
            getFieldMount(root, 'expiry') &&
            getFieldMount(root, 'expiry').querySelector('iframe') &&
            getFieldMount(root, 'cvv') &&
            getFieldMount(root, 'cvv').querySelector('iframe')
        );
    }

    function validateCardholder(root) {
        var cardholderField = root ? root.querySelector('#card_holder_name') : null;
        var cardholderError = getCardholderErrorNode(root);
        var value = cardholderField ? String(cardholderField.value || '').trim() : '';
        var namePattern = /^[a-zA-Z]+ [a-zA-Z]+$/;

        clearErrorBorder(cardholderField);
        clearValidationMessage(cardholderError);

        if (!cardholderField) {
            return true;
        }

        if (!value) {
            addErrorBorder(cardholderField);
            setValidationMessage(cardholderError, 'Enter a valid cardholder name');
            return false;
        }

        if (!namePattern.test(value)) {
            addErrorBorder(cardholderField);
            setValidationMessage(cardholderError, "Enter your name exactly as it's written on your card");
            return false;
        }

        return true;
    }

    function isCardholderReady(root) {
        var cardholderField = root ? root.querySelector('#card_holder_name') : null;
        var value = cardholderField ? String(cardholderField.value || '').trim() : '';
        var namePattern = /^[a-zA-Z]+ [a-zA-Z]+$/;

        if (!cardholderField) {
            return true;
        }

        return !!value && namePattern.test(value);
    }

    function isHostedFieldReady(fieldState, allowCvvFourDigits) {
        if (!fieldState || typeof fieldState !== 'object') {
            return false;
        }

        if (fieldState.empty) {
            return false;
        }

        if (fieldState.complete === false) {
            return false;
        }

        if (fieldState.isValid === false) {
            return false;
        }

        if (fieldState.error) {
            return false;
        }

        if (allowCvvFourDigits && fieldState.complete !== true) {
            return false;
        }

        return true;
    }

    function syncSubmitButtonState(root) {
        var form = root ? root.closest('form') : null;
        var submitButton = getSubmitButton(form);
        var state = getState(root);
        var useNewCard = shouldUseNewCard(root);
        var isReady = false;

        if (!submitButton || submitButton.classList.contains('is-busy')) {
            return;
        }

        if (!useNewCard) {
            if (submitButton.dataset.kreplingDisabled === 'true') {
                delete submitButton.dataset.kreplingDisabled;
            }

            submitButton.disabled = false;
            submitButton.removeAttribute('aria-disabled');
            return;
        }

        isReady = !!(
            state &&
            !state.initError &&
            state.instance &&
            hasHostedFieldSignals(state) &&
            isCardholderReady(root)
        );

        if (isReady) {
            if (submitButton.dataset.kreplingDisabled === 'true') {
                delete submitButton.dataset.kreplingDisabled;
            }

            submitButton.disabled = false;
            submitButton.removeAttribute('aria-disabled');
            return;
        }

        submitButton.disabled = true;
        submitButton.setAttribute('aria-disabled', 'true');
        submitButton.dataset.kreplingDisabled = 'true';
    }

    function validateHostedFields(root) {
        var state = getState(root);
        var errorNode = getErrorNode(root);
        var cardNumberState = state && state.fieldStates ? (state.fieldStates.cardNumber || {}) : {};
        var expiryState = state && state.fieldStates ? (state.fieldStates.expiry || {}) : {};
        var cvvState = state && state.fieldStates ? (state.fieldStates.cvv || {}) : {};
        var cardholderValid = validateCardholder(root);
        var mountedHostedFields = hostedFieldsMounted(root);
        var message = '';

        clearValidationMessage(errorNode);
        clearErrorBorder([
            getFieldMount(root, 'cardNumber'),
            getFieldMount(root, 'expiry'),
            getFieldMount(root, 'cvv'),
        ]);

        if (!cardholderValid) {
            return false;
        }

        if (!state || state.initError) {
            setValidationMessage(errorNode, state && state.initError ? state.initError : 'Secure card fields are unavailable right now.');
            addErrorBorder([
                getFieldMount(root, 'cardNumber'),
                getFieldMount(root, 'expiry'),
                getFieldMount(root, 'cvv'),
            ]);
            return false;
        }

        if (!hostedFieldsOperational(state)) {
            if (mountedHostedFields) {
                clearValidationMessage(errorNode);
                return true;
            }

            setValidationMessage(errorNode, 'Secure card fields are still loading.');
            addErrorBorder([
                getFieldMount(root, 'cardNumber'),
                getFieldMount(root, 'expiry'),
                getFieldMount(root, 'cvv'),
            ]);
            return false;
        }

        if ((cardNumberState.empty || typeof cardNumberState.empty === 'undefined') &&
            (expiryState.empty || typeof expiryState.empty === 'undefined') &&
            (cvvState.empty || typeof cvvState.empty === 'undefined')) {
            setValidationMessage(errorNode, 'Enter your card details');
            addErrorBorder([
                getFieldMount(root, 'cardNumber'),
                getFieldMount(root, 'expiry'),
                getFieldMount(root, 'cvv'),
            ]);
            return false;
        }

        if (cardNumberState.error) {
            message = String(cardNumberState.error).trim();
            addErrorBorder(getFieldMount(root, 'cardNumber'));
        } else if (cardNumberState.empty || cardNumberState.complete === false || cardNumberState.isValid === false) {
            message = 'Enter a valid card number';
            addErrorBorder(getFieldMount(root, 'cardNumber'));
        } else if (expiryState.error) {
            message = String(expiryState.error).trim();
            addErrorBorder(getFieldMount(root, 'expiry'));
        } else if (expiryState.empty || expiryState.complete === false || expiryState.isValid === false) {
            message = 'Enter a valid expiration date';
            addErrorBorder(getFieldMount(root, 'expiry'));
        } else if (cvvState.error) {
            message = String(cvvState.error).trim();
            addErrorBorder(getFieldMount(root, 'cvv'));
        } else if (cvvState.empty) {
            message = 'Enter the CVV or security code on the back of your card';
            addErrorBorder(getFieldMount(root, 'cvv'));
        } else if (cvvState.complete === false || cvvState.isValid === false) {
            message = 'Enter a valid CVV or security code';
            addErrorBorder(getFieldMount(root, 'cvv'));
        }

        if (message) {
            setValidationMessage(errorNode, message);
            return false;
        }

        return true;
    }

    function buildTokenizePayload(root, config) {
        var state = getState(root);
        var customer = config && config.customer && typeof config.customer === 'object'
            ? config.customer
            : {};
        var cardholderField = root ? root.querySelector('#card_holder_name') : null;
        var cardholderName = cardholderField ? String(cardholderField.value || '').trim() : '';
        var cardBrand = state && state.fieldStates && state.fieldStates.cardNumber
            ? (
                state.fieldStates.cardNumber.brand ||
                state.fieldStates.cardNumber.cardBrand ||
                state.fieldStates.cardNumber.cardType ||
                ''
            )
            : '';

        return {
            merchantId: String(config.merchantId || '').trim(),
            usage: 'off_session',
            source: String(config.source || 'woocommerce_iframe').trim(),
            woo: {
                siteUrl: window.location ? window.location.origin : ''
            },
            customer: {
                firstName: String(customer.firstName || '').trim(),
                lastName: String(customer.lastName || '').trim(),
                email: String(customer.email || '').trim(),
                phone: String(customer.phone || '').trim(),
                billingAddress: customer.billingAddress && typeof customer.billingAddress === 'object'
                    ? customer.billingAddress
                    : {}
            },
            paymentMethod: {
                cardholderName: cardholderName,
                cardType: normalizeBrand(cardBrand)
            },
            transactionContext: {
                type: 'payment_method_tokenize',
                initiator: 'customer',
                offSession: false
            },
            idempotencyKey: [
                'krepling',
                'change',
                'payment',
                'tokenize',
                Date.now().toString(36),
                Math.random().toString(36).slice(2, 10)
            ].join('_')
        };
    }

    function applyTokenizedResultToForm(form, root, result) {
        var config = parseRootConfig(root);
        var state = getState(root);
        var cardholderField = root ? root.querySelector('#card_holder_name') : null;
        var cardholderName = cardholderField ? String(cardholderField.value || '').trim() : '';
        var card = result && result.card && typeof result.card === 'object'
            ? result.card
            : {};
        var brand = normalizeBrand(
            card.brand ||
            card.cardBrand ||
            card.cardType ||
            (
                state &&
                state.fieldStates &&
                state.fieldStates.cardNumber &&
                (
                    state.fieldStates.cardNumber.brand ||
                    state.fieldStates.cardNumber.cardBrand ||
                    state.fieldStates.cardNumber.cardType
                )
            ) ||
            ''
        );

        clearTokenizedHiddenInputs(form);

        var currentPaymentMethodId = String(
            config && config.currentPaymentMethodId ? config.currentPaymentMethodId : ''
        ).trim();
        var replacementPaymentMethodId = String(
            result && result.paymentMethodId ? result.paymentMethodId : ''
        ).trim();

        setTokenizedHiddenInput(form, 'hosted_fields_tokenized', '1');
        setTokenizedHiddenInput(form, 'payment_source', 'new_card');
        setTokenizedHiddenInput(form, 'customerId', String(result && result.customerId ? result.customerId : '').trim());
        setTokenizedHiddenInput(form, 'newPaymentMethodId', replacementPaymentMethodId);
        setTokenizedHiddenInput(form, 'new_payment_method_id', replacementPaymentMethodId);
        setTokenizedHiddenInput(form, 'paymentMethodId', currentPaymentMethodId);
        setTokenizedHiddenInput(form, 'customer_id', String(result && result.customerId ? result.customerId : '').trim());
        setTokenizedHiddenInput(form, 'payment_method_id', currentPaymentMethodId);
        setTokenizedHiddenInput(form, 'card_holder_name', cardholderName);
        setTokenizedHiddenInput(form, 'krepling_customer_card_name', cardholderName);
        setTokenizedHiddenInput(form, 'payment_card_type', brand);
        setTokenizedHiddenInput(form, 'card_brand', brand);
        setTokenizedHiddenInput(form, 'card_last4', String(card.last4 || '').trim());
        setTokenizedHiddenInput(form, 'card_expiry_month', String(card.expiryMonth || '').trim());
        setTokenizedHiddenInput(form, 'card_expiry_year', String(card.expiryYear || '').trim());
    }

    function setSubmittingState(form, isSubmitting) {
        var submitButton;

        if (!form) {
            return;
        }

        submitButton = form.querySelector('button[name="woocommerce_pay"]') ||
            form.querySelector('#place_order') ||
            form.querySelector('button[type="submit"]') ||
            form.querySelector('input[type="submit"]');

        if (!submitButton) {
            return;
        }

        submitButton.disabled = !!isSubmitting;
        submitButton.classList.toggle('is-busy', !!isSubmitting);
    }

    function initializeHostedFields(root) {
        var hostedFieldsRoot = getHostedFieldsRoot(root);
        var config = parseRootConfig(root);
        var state = getState(root);

        if (!hostedFieldsRoot || !config.enabled) {
            return Promise.resolve(null);
        }

        if (state.instance) {
            return Promise.resolve(state.instance);
        }

        if (state.initPromise) {
            return state.initPromise;
        }

        state.initPromise = Promise.all([
            loadHostedFieldsScript(config),
            fetchHostedFieldsAuthorization(config)
        ]).then(function(values) {
            var sdk = values[0];
            var authorization = values[1];
            var instance = sdk.create({
                iframeOrigin: String(config.iframeOrigin || '').trim(),
                tokenizationUrl: String(config.tokenizationUrl || '').trim(),
                authorization: authorization,
                fieldHeight: parseInt(config.fieldHeight, 10) || 34
            });

            window.kreplingUseHeaderAuthTokenize(instance, String(config.iframeOrigin || '').trim(), String(config.tokenizationUrl || '').trim(), authorization);
            state.instance = instance;
            state.initError = '';
            state.readyFields = {};
            state.fieldStates = {};

            instance.on('ready', function(payload) {
                if (payload && payload.field) {
                    state.readyFields[payload.field] = true;
                    state.fieldStates[payload.field] = Object.assign({
                        empty: true,
                        complete: false,
                        isValid: false,
                        error: ''
                    }, state.fieldStates[payload.field] || {});
                }

                syncSubmitButtonState(root);
                scheduleSubmitButtonStateSync(root);
            });

            instance.on('change', function(payload) {
                applyHostedFieldState(root, payload && payload.field ? payload.field : '', payload);
            });

            instance.on('brandChange', function(payload) {
                updateCardLogo(root, config, payload && (payload.brand || payload.cardBrand || payload.cardType));
                applyHostedFieldState(root, payload && payload.field ? payload.field : 'cardNumber', payload);
            });

            instance.on('validityChange', function(payload) {
                applyHostedFieldState(root, payload && payload.field ? payload.field : '', payload);
            });

            instance.on('blur', function(payload) {
                applyHostedFieldState(root, payload && payload.field ? payload.field : '', payload);
            });

            instance.on('error', function(error) {
                state.initError = error && error.message ? String(error.message).trim() : 'Secure card tokenization failed.';
                setValidationMessage(getErrorNode(root), state.initError);
                syncSubmitButtonState(root);
                scheduleSubmitButtonStateSync(root);
            });

            instance.mount('cardNumber', '#krepling-card-number');
            instance.mount('expiry', '#krepling-expiry');
            instance.mount('cvv', '#krepling-cvv');
            updateCardLogo(root, config, '');

            return instance;
        }).catch(function(error) {
            state.initError = error && error.message ? String(error.message).trim() : 'Secure card fields are unavailable right now.';
            setValidationMessage(getErrorNode(root), state.initError);
            syncSubmitButtonState(root);
            scheduleSubmitButtonStateSync(root);
            throw error;
        });

        state.initPromise = state.initPromise.catch(function(error) {
            state.initPromise = null;
            throw error;
        });

        return state.initPromise;
    }

    function shouldUseNewCard(root) {
        var hiddenField = root ? root.querySelector('#wc-krepling-payment-token') : null;

        if (!hiddenField) {
            return true;
        }

        return String(hiddenField.value || '').trim() === '' ||
            String(hiddenField.value || '').trim() === 'new';
    }

    function tokenizeHostedFields(root, form) {
        var config = parseRootConfig(root);

        return initializeHostedFields(root).then(function(instance) {
            if (!instance) {
                throw new Error('Secure card fields are unavailable right now.');
            }

            if (!validateHostedFields(root)) {
                throw new Error('Validation failed');
            }

            setSubmittingState(form, true);
            clearValidationMessage(getErrorNode(root));

            return instance.tokenize(buildTokenizePayload(root, config)).then(function(result) {
                applyTokenizedResultToForm(form, root, result || {});
                clearValidationMessage(getErrorNode(root));
                clearValidationMessage(getCardholderErrorNode(root));
                clearErrorBorder([
                    getFieldMount(root, 'cardNumber'),
                    getFieldMount(root, 'expiry'),
                    getFieldMount(root, 'cvv'),
                    root.querySelector('#card_holder_name')
                ]);
                getState(root).dirty = false;
                return result;
            }).catch(function(error) {
                var message = error && error.message ? String(error.message).trim() : 'Secure card tokenization failed.';
                setValidationMessage(getErrorNode(root), message);
                throw error;
            }).finally(function() {
                setSubmittingState(form, false);
            });
        });
    }

    function bindHostedFieldsForm(root) {
        var form = root ? root.closest('form') : null;
        var cardholderField = root ? root.querySelector('#card_holder_name') : null;

        if (!form || form.dataset.kreplingChangePaymentHostedFieldsBound === '1') {
            return;
        }

        form.dataset.kreplingChangePaymentHostedFieldsBound = '1';

        form.addEventListener('submit', function(event) {
            if (form.dataset.kreplingChangePaymentBypassSubmit === '1') {
                form.dataset.kreplingChangePaymentBypassSubmit = '0';
                return;
            }

            if (!shouldUseNewCard(root)) {
                clearTokenizedHiddenInputs(form);
                clearValidationMessage(getErrorNode(root));
                clearValidationMessage(getCardholderErrorNode(root));
                clearErrorBorder([
                    getFieldMount(root, 'cardNumber'),
                    getFieldMount(root, 'expiry'),
                    getFieldMount(root, 'cvv'),
                    root.querySelector('#card_holder_name')
                ]);
                return;
            }

            if (!getHostedFieldsRoot(root)) {
                return;
            }

            event.preventDefault();
            clearValidationMessage(getErrorNode(root));
            clearValidationMessage(getCardholderErrorNode(root));
            clearErrorBorder([
                getFieldMount(root, 'cardNumber'),
                getFieldMount(root, 'expiry'),
                getFieldMount(root, 'cvv'),
                root.querySelector('#card_holder_name')
            ]);

            tokenizeHostedFields(root, form).then(function() {
                if (
                    window.HTMLFormElement &&
                    window.HTMLFormElement.prototype &&
                    typeof window.HTMLFormElement.prototype.submit === 'function'
                ) {
                    window.HTMLFormElement.prototype.submit.call(form);
                    return;
                }

                form.submit();
            }).catch(function(error) {
                if (
                    !error ||
                    (typeof error.message === 'string' && error.message !== 'Validation failed')
                ) {
                    setSubmittingState(form, false);
                }
            });
        });

        if (cardholderField) {
            ['input', 'change'].forEach(function(eventName) {
                cardholderField.addEventListener(eventName, function() {
                    markDirty(root);
                    clearErrorBorder(cardholderField);
                    clearValidationMessage(getErrorNode(root));
                    clearValidationMessage(getCardholderErrorNode(root));
                    syncSubmitButtonState(root);
                    scheduleSubmitButtonStateSync(root);
                });
            });
        }

        root.addEventListener('krepling:card-mode-change', function(event) {
            var detail = event && event.detail ? event.detail : {};

            clearTokenizedHiddenInputs(form);
            clearValidationMessage(getErrorNode(root));
            clearValidationMessage(getCardholderErrorNode(root));
            clearErrorBorder([
                getFieldMount(root, 'cardNumber'),
                getFieldMount(root, 'expiry'),
                getFieldMount(root, 'cvv'),
                root.querySelector('#card_holder_name')
            ]);

            if (detail.mode === 'new') {
                initializeHostedFields(root);
            }

            syncSubmitButtonState(root);
            scheduleSubmitButtonStateSync(root);
        });

        initializeHostedFields(root);
        syncSubmitButtonState(root);
        scheduleSubmitButtonStateSync(root);
    }

    function bootKreplingHostedChangePayment() {
        document.querySelectorAll('[data-krepling-change-payment-root="1"]').forEach(function(root) {
            if (getHostedFieldsRoot(root)) {
                bindHostedFieldsForm(root);
            }
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', bootKreplingHostedChangePayment);
    } else {
        bootKreplingHostedChangePayment();
    }

    if (window.jQuery) {
        jQuery(document.body).on('updated_checkout', bootKreplingHostedChangePayment);
    }
}());
