/*
 * Block checkout card entry (hosted fields v2, KRPL-559).
 *
 * Card data is typed into the Krepling hosted-field iframes and tokenized from
 * inside the iframe origin; this page only ever receives the token, brand,
 * last 4 and expiry month/year. Nothing in this file reads, validates or
 * forwards card numbers or security codes — the SDK's own tokenize() does it
 * inside the iframe. Only protocol 2 is accepted (fail closed otherwise, see
 * assets/js/hosted-fields-protocol.js).
 */
(function (window) {
    var namespace = window.KreplingBlockCheckout = window.KreplingBlockCheckout || {};
    var hostedFieldsScriptPromise = null;
    var hostedFieldsAuthorizationPromise = null;

    function getHostedFieldsConfig() {
        var config = namespace.state && namespace.state.config
            ? namespace.state.config
            : {};

        return config &&
            config.hosted_fields &&
            typeof config.hosted_fields === 'object'
            ? config.hosted_fields
            : {};
    }

    function isHostedFieldsEnabled() {
        var config = getHostedFieldsConfig();

        return !!(
            config &&
            config.enabled &&
            config.sdk_url &&
            config.iframe_origin &&
            config.authorization_endpoint &&
            config.tokenization_url &&
            config.merchant_id
        );
    }

    function hasHostedFields(root) {
        return !!(
            root &&
            typeof root.querySelector === 'function' &&
            root.querySelector('[data-krepling-hosted-fields="1"]')
        );
    }

    function isHostedFieldsCheckoutRoot(root) {
        return isHostedFieldsEnabled() && hasHostedFields(root);
    }

    function getHostedFieldsState(root) {
        if (!root) {
            return null;
        }

        if (!root.kreplingHostedFieldsState) {
            root.kreplingHostedFieldsState = {
                instance: null,
                readyFields: {},
                fieldStates: {},
                isInitializing: false,
                initPromise: null,
                tokenizePromise: null,
                lastTokenizedPaymentData: null,
                dirty: true,
                initError: '',
            };
        }

        return root.kreplingHostedFieldsState;
    }

    function clearHostedFieldsTokenState(root) {
        var state = getHostedFieldsState(root);

        if (!state) {
            return;
        }

        state.lastTokenizedPaymentData = null;
        state.dirty = true;
    }

    function getHostedFieldsExpiryValidation(monthValue, yearValue) {
        var monthDigits = String(monthValue || '').replace(/\D+/g, '');
        var yearDigits = String(yearValue || '').replace(/\D+/g, '');
        var month = parseInt(monthDigits, 10);
        var fullYear = 0;
        var currentMonth = new Date().getMonth() + 1;
        var currentYear = new Date().getFullYear();
        var maxYear = currentYear + 25;

        if (monthDigits === '' || yearDigits === '') {
            return {
                valid: false,
                message: 'Enter a valid expiration date',
            };
        }

        if (yearDigits.length === 2) {
            fullYear = 2000 + parseInt(yearDigits, 10);
        } else if (yearDigits.length === 4) {
            fullYear = parseInt(yearDigits, 10);
        } else {
            return {
                valid: false,
                message: 'Enter a valid expiration year',
            };
        }

        if (month < 1 || month > 12) {
            return {
                valid: false,
                message: 'Enter a valid expiration date',
            };
        }

        if (fullYear < currentYear || fullYear > maxYear) {
            return {
                valid: false,
                message: 'Enter a valid expiration year',
            };
        }

        if (fullYear === currentYear && month < currentMonth) {
            return {
                valid: false,
                message: 'Enter a valid expiration date',
            };
        }

        return {
            valid: true,
            message: '',
        };
    }

    function normalizeHostedFieldBrand(value) {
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

    function updateHostedFieldsCardLogo(root, brand) {
        var cardLogo = root ? root.querySelector('#cardlogo') : null;
        var normalizedBrand = normalizeHostedFieldBrand(brand);
        var baseUrl = namespace.state && namespace.state.config && namespace.state.config.base_url
            ? namespace.state.config.base_url
            : '';

        if (!cardLogo) {
            return;
        }

        if (normalizedBrand && baseUrl) {
            cardLogo.innerHTML = '<img src="' + baseUrl + 'assets/images/cardType/' + normalizedBrand + '.svg" alt="">';
            return;
        }

        cardLogo.innerHTML = namespace.getDefaultCardLogoMarkup();
    }

    function loadHostedFieldsScript() {
        var config = getHostedFieldsConfig();

        if (window.KreplingHostedFieldsProtocol.isSupported(window.KreplingHostedFields)) {
            return Promise.resolve(window.KreplingHostedFields);
        }

        if (hostedFieldsScriptPromise) {
            return hostedFieldsScriptPromise;
        }

        hostedFieldsScriptPromise = new Promise(function (resolve, reject) {
            var existingScript = window.document.querySelector('script[data-krepling-hosted-fields-sdk="1"]');
            var script;

            function handleLoad() {
                if (window.KreplingHostedFieldsProtocol.isSupported(window.KreplingHostedFields)) {
                    resolve(window.KreplingHostedFields);
                    return;
                }

                // Old (v1) SDK or no initializer: fail closed rather than fall back
                // to a flow where card values pass through this page.
                handleError();
            }

            function handleError() {
                reject(new Error(window.KreplingHostedFieldsProtocol.UNAVAILABLE_MESSAGE));
            }

            if (existingScript) {
                existingScript.addEventListener('load', handleLoad, { once: true });
                existingScript.addEventListener('error', handleError, { once: true });

                if (window.KreplingHostedFieldsProtocol.isSupported(window.KreplingHostedFields)) {
                    resolve(window.KreplingHostedFields);
                }

                return;
            }

            script = window.document.createElement('script');
            script.src = config.sdk_url;
            script.async = true;
            script.dataset.kreplingHostedFieldsSdk = '1';
            script.addEventListener('load', handleLoad, { once: true });
            script.addEventListener('error', handleError, { once: true });
            window.document.head.appendChild(script);
        });

        hostedFieldsScriptPromise = hostedFieldsScriptPromise.catch(function (error) {
            hostedFieldsScriptPromise = null;
            throw error;
        });

        return hostedFieldsScriptPromise;
    }

    function fetchHostedFieldsAuthorization() {
        var config = getHostedFieldsConfig();

        if (hostedFieldsAuthorizationPromise) {
            return hostedFieldsAuthorizationPromise;
        }

        hostedFieldsAuthorizationPromise = window.fetch(config.authorization_endpoint, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
            },
        }).then(function (response) {
            if (!response.ok) {
                throw new Error('Card payments are unavailable right now. Please try again later or contact the store.');
            }

            return response.json();
        }).then(function (data) {
            if (!data || typeof data.authorization !== 'string' || !data.authorization) {
                throw new Error('Secure card fields authorization response was invalid.');
            }

            return data.authorization;
        });

        hostedFieldsAuthorizationPromise = hostedFieldsAuthorizationPromise.catch(function (error) {
            hostedFieldsAuthorizationPromise = null;
            throw error;
        });

        return hostedFieldsAuthorizationPromise;
    }

    function getHostedFieldTargets(root) {
        return {
            cardNumber: root ? root.querySelector('#krepling-card-number') : null,
            expiry: root ? root.querySelector('#krepling-expiry') : null,
            cvv: root ? root.querySelector('#krepling-cvv') : null,
        };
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

    function getHostedFieldErrorTargets(root, state) {
        var targets = getHostedFieldTargets(root);
        var fieldStates = state && state.fieldStates ? state.fieldStates : {};
        var failedTargets = [];

        ['cardNumber', 'expiry', 'cvv'].forEach(function (fieldName) {
            var fieldState = fieldStates[fieldName] || {};
            var complete = fieldState.complete;
            var empty = fieldState.empty;
            var valid = fieldState.valid;

            if (complete === false || valid === false || empty === true) {
                if (targets[fieldName]) {
                    failedTargets.push(targets[fieldName]);
                }
            }
        });

        return failedTargets.length ? failedTargets : [
            targets.cardNumber,
            targets.expiry,
            targets.cvv,
        ];
    }

    function showHostedFieldsExpiryError(root, message) {
        showHostedFieldError(root, 'expiry', message);
    }

    // error.field from the SDK ('cardNumber' | 'expiry' | 'cvv') → that field's border.
    function showHostedFieldError(root, fieldName, message) {
        var cardDetailsError = root ? root.querySelector('#cardDetailsError') : null;
        var expiryTarget = getHostedFieldTargets(root)[fieldName] || null;

        if (
            namespace.validation &&
            typeof namespace.validation.clearBlockCardValidationErrors === 'function'
        ) {
            namespace.validation.clearBlockCardValidationErrors(root);
        }

        if (
            expiryTarget &&
            namespace.validation &&
            typeof namespace.validation.addErrorBorder === 'function'
        ) {
            namespace.validation.addErrorBorder(expiryTarget);
        }

        if (
            namespace.validation &&
            typeof namespace.validation.setValidationMessage === 'function'
        ) {
            namespace.validation.setValidationMessage(cardDetailsError, message);
        }
    }

    function buildHostedFieldsBillingAddressPayload(billingAddress) {
        return {
            line1: String(billingAddress.address_1 || billingAddress.address1 || '').trim(),
            line2: String(billingAddress.address_2 || billingAddress.address2 || '').trim(),
            city: String(billingAddress.city || '').trim(),
            state: String(billingAddress.state || '').trim(),
            postalCode: String(billingAddress.postcode || billingAddress.postalCode || '').trim(),
            country: String(billingAddress.country || '').trim(),
        };
    }

    function buildHostedFieldsTokenizePayload(root) {
        var config = getHostedFieldsConfig();
        var billingAddress = namespace.state && namespace.state.blockData && namespace.state.blockData.billingAddress
            ? namespace.state.blockData.billingAddress
            : {};
        var cardholderName = namespace.getTrimmedValue(root, '#card_holder_name');
        var nameParts = cardholderName.split(/\s+/);
        var state = getHostedFieldsState(root);
        var brand = state && state.fieldStates && state.fieldStates.cardNumber
            ? (
                state.fieldStates.cardNumber.brand ||
                state.fieldStates.cardNumber.cardBrand ||
                state.fieldStates.cardNumber.cardType ||
                ''
            )
            : '';

        return {
            merchantId: String(config.merchant_id || '').trim(),
            usage: 'off_session',
            source: String(config.source || 'woocommerce_iframe').trim(),
            woo: {
                siteUrl: window.location ? window.location.origin : '',
            },
            customer: {
                firstName: String(
                    billingAddress.first_name ||
                    billingAddress.firstName ||
                    nameParts[0] ||
                    ''
                ).trim(),
                lastName: String(
                    billingAddress.last_name ||
                    billingAddress.lastName ||
                    nameParts.slice(1).join(' ') ||
                    ''
                ).trim(),
                email: String(billingAddress.email || '').trim(),
                phone: String(billingAddress.phone || '').trim(),
                billingAddress: buildHostedFieldsBillingAddressPayload(billingAddress),
            },
            paymentMethod: {
                cardholderName: cardholderName,
                cardType: normalizeHostedFieldBrand(brand),
            },
            transactionContext: {
                type: 'payment_method_tokenize',
                initiator: 'customer',
                offSession: false,
            },
            idempotencyKey: [
                'krepling',
                'hosted',
                'tokenize',
                Date.now().toString(36),
                Math.random().toString(36).slice(2, 10),
            ].join('_'),
        };
    }

    function mapHostedFieldsResultToPaymentData(root, result) {
        var state = getHostedFieldsState(root);
        var cardData = result && result.card && typeof result.card === 'object'
            ? result.card
            : {};
        var cardHolderName = namespace.getTrimmedValue(root, '#card_holder_name');
        var cardBrand = normalizeHostedFieldBrand(
            cardData.brand ||
            cardData.cardBrand ||
            cardData.cardType ||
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

        return {
            krepling_action: 'wcBlockPayment',
            payment_source: 'new_card',
            hosted_fields_tokenized: '1',
            customerId: String(result && result.customerId ? result.customerId : '').trim(),
            paymentMethodId: String(result && result.paymentMethodId ? result.paymentMethodId : '').trim(),
            customer_id: String(result && result.customerId ? result.customerId : '').trim(),
            payment_method_id: String(result && result.paymentMethodId ? result.paymentMethodId : '').trim(),
            card_holder_name: cardHolderName,
            krepling_customer_card_name: cardHolderName,
            payment_card_type: cardBrand,
            card_brand: cardBrand,
            card_last4: String(cardData.last4 || '').trim(),
            card_expiry_month: String(cardData.expiryMonth || '').trim(),
            card_expiry_year: String(cardData.expiryYear || '').trim(),
        };
    }

    function mapHostedFieldsErrorMessage(error) {
        if (!error) {
            return 'Enter your card details';
        }

        if (typeof error.message === 'string' && error.message.trim() !== '') {
            // Browser network errors ("Failed to fetch", "NetworkError…", Safari's "Load failed")
            // mean the card never reached Krepling: say so instead of showing the raw text.
            if (/^(failed to fetch|load failed|networkerror|network error)/i.test(error.message.trim()) || error.name === 'TypeError') {
                return 'We couldn\u2019t reach the secure card service. Check your connection and try again \u2014 your card wasn\u2019t charged.';
            }
            return error.message.trim();
        }

        return 'Enter your card details';
    }

    function clearValidationErrors(root) {
        if (
            namespace.validation &&
            typeof namespace.validation.clearBlockCardValidationErrors === 'function'
        ) {
            namespace.validation.clearBlockCardValidationErrors(root);
        }
    }

    function syncCheckoutReadiness(root, setCheckoutReadiness, options) {
        if (
            namespace.runtime &&
            typeof namespace.runtime.syncCheckoutReadiness === 'function'
        ) {
            return namespace.runtime.syncCheckoutReadiness(
                root,
                setCheckoutReadiness,
                options
            );
        }

        return {
            isReady: true,
            message: '',
        };
    }

    function initializeHostedFields(root, setCheckoutReadiness) {
        var state = getHostedFieldsState(root);
        var config = getHostedFieldsConfig();
        var targets;

        if (!isHostedFieldsCheckoutRoot(root) || !state) {
            return Promise.resolve(null);
        }

        if (state.instance) {
            return Promise.resolve(state.instance);
        }

        if (state.initPromise) {
            return state.initPromise;
        }

        targets = getHostedFieldTargets(root);
        if (!targets.cardNumber || !targets.expiry || !targets.cvv) {
            state.initError = 'Secure card fields could not be mounted.';
            return Promise.reject(new Error(state.initError));
        }

        state.isInitializing = true;
        state.initPromise = Promise.all([
            loadHostedFieldsScript(),
            fetchHostedFieldsAuthorization(),
        ]).then(function (results) {
            var HostedFields = results[0];
            var authorization = results[1];
            var instance = HostedFields.create({
                iframeOrigin: config.iframe_origin,
                fieldUrl: config.field_url,
                tokenizationUrl: config.tokenization_url,
                authorization: authorization,
                fieldHeight: parseInt(config.field_height, 10) || 34,
                allowedParentOrigin: window.location ? window.location.origin : '',
            });

            instance.on('ready', function (payload) {
                var fieldName = payload && payload.field ? String(payload.field) : '';

                if (fieldName) {
                    state.readyFields[fieldName] = true;
                }

                syncCheckoutReadiness(root, setCheckoutReadiness);
            });

            instance.on('change', function (payload) {
                var fieldName = payload && payload.field ? String(payload.field) : '';

                if (fieldName) {
                    state.fieldStates[fieldName] = payload || {};
                }

                state.fieldStates.error = {};

                updateHostedFieldsCardLogo(
                    root,
                    payload && (
                        payload.brand ||
                        payload.cardBrand ||
                        payload.cardType
                    )
                );

                clearHostedFieldsTokenState(root);
                clearValidationErrors(root);
                syncCheckoutReadiness(root, setCheckoutReadiness);
            });

            instance.on('error', function (payload) {
                state.fieldStates.error = payload || {};
            });

            instance.mount('cardNumber', targets.cardNumber);
            instance.mount('expiry', targets.expiry);
            instance.mount('cvv', targets.cvv);

            updateHostedFieldsCardLogo(root, '');

            state.instance = instance;
            state.initError = '';

            return instance;
        }).catch(function (error) {
            state.initError = mapHostedFieldsErrorMessage(error);
            throw error;
        });

        state.initPromise = state.initPromise.then(function (instance) {
            state.isInitializing = false;
            state.initPromise = null;
            return instance;
        }, function (error) {
            state.isInitializing = false;
            state.initPromise = null;
            throw error;
        });

        return state.initPromise;
    }

    function tokenizeHostedFields(root, setCheckoutReadiness) {
        var state = getHostedFieldsState(root);

        if (!state) {
            return Promise.reject(new Error('Secure card fields are unavailable.'));
        }

        if (
            state.lastTokenizedPaymentData &&
            state.dirty === false
        ) {
            return Promise.resolve(state.lastTokenizedPaymentData);
        }

        if (state.tokenizePromise) {
            return state.tokenizePromise;
        }

        state.tokenizePromise = initializeHostedFields(root, setCheckoutReadiness).then(function (instance) {
            state.fieldStates.error = {};
            return instance.tokenize(buildHostedFieldsTokenizePayload(root));
        }).then(function (result) {
            var paymentData = mapHostedFieldsResultToPaymentData(root, result);
            var expiryValidation = getHostedFieldsExpiryValidation(
                paymentData.card_expiry_month,
                paymentData.card_expiry_year
            );

            if (!paymentData.customerId || !paymentData.paymentMethodId) {
                throw new Error('Secure card tokenization did not return reusable payment identifiers.');
            }

            if (!expiryValidation.valid) {
                showHostedFieldsExpiryError(root, expiryValidation.message);
                throw new Error(expiryValidation.message);
            }

            state.lastTokenizedPaymentData = paymentData;
            state.dirty = false;
            updateHostedFieldsCardLogo(root, paymentData.card_brand);

            return paymentData;
        });

        state.tokenizePromise = state.tokenizePromise.then(function (paymentData) {
            state.tokenizePromise = null;
            syncCheckoutReadiness(root, setCheckoutReadiness);
            return paymentData;
        }, function (error) {
            state.tokenizePromise = null;
            if (error && typeof error.field === 'string' && error.field) {
                showHostedFieldError(root, error.field, mapHostedFieldsErrorMessage(error));
            }
            syncCheckoutReadiness(root, setCheckoutReadiness);
            throw error;
        });

        return state.tokenizePromise;
    }

    namespace.hostedFields = {
        getConfig: getHostedFieldsConfig,
        isEnabled: isHostedFieldsEnabled,
        hasHostedFields: hasHostedFields,
        isCheckoutRoot: isHostedFieldsCheckoutRoot,
        getState: getHostedFieldsState,
        clearTokenState: clearHostedFieldsTokenState,
        normalizeBrand: normalizeHostedFieldBrand,
        updateCardLogo: updateHostedFieldsCardLogo,
        loadScript: loadHostedFieldsScript,
        fetchAuthorization: fetchHostedFieldsAuthorization,
        getFieldTargets: getHostedFieldTargets,
        allReady: allHostedFieldsReady,
        getFieldErrorTargets: getHostedFieldErrorTargets,
        showFieldError: showHostedFieldError,
        buildBillingAddressPayload: buildHostedFieldsBillingAddressPayload,
        buildTokenizePayload: buildHostedFieldsTokenizePayload,
        mapResultToPaymentData: mapHostedFieldsResultToPaymentData,
        mapErrorMessage: mapHostedFieldsErrorMessage,
        initialize: initializeHostedFields,
        tokenize: tokenizeHostedFields,
    };
})(window);
