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

(function (window) {
    var namespace = window.KreplingBlockCheckout = window.KreplingBlockCheckout || {};
    var wp = window.wp || {};
    var element = wp.element || {};
    var createElement = element.createElement;
    var useEffect = element.useEffect;
    var useRef = element.useRef;
    var useState = element.useState;
    var RawHTML = element.RawHTML;

    if (
        typeof createElement !== 'function' ||
        typeof useEffect !== 'function' ||
        typeof useRef !== 'function' ||
        typeof useState !== 'function'
    ) {
        namespace.component = namespace.component || {};
        return;
    }

    function bindSubscriptionChangePaymentValidation(root) {
        var hostedFields = namespace.hostedFields || {};
        var validation = namespace.validation || {};
        var form;
        var fieldsWrapper;
        var hiddenField;
        var submitButton;
        var listeners;
        var clearHandler;
        var syncSubmitState;

        if (
            !root ||
            root.dataset.kreplingSubscriptionChangeValidationBound === '1'
        ) {
            return;
        }

        if (
            root.hasAttribute('data-krepling-change-payment-root') &&
            hostedFields.isCheckoutRoot &&
            hostedFields.isCheckoutRoot(root) &&
            root.querySelector('[data-krepling-hosted-fields="1"]')
        ) {
            root.dataset.kreplingSubscriptionChangeValidationBound = '1';
            return;
        }

        form = root.closest('form');
        fieldsWrapper = root.querySelector('[data-krepling-new-card-fields]');
        hiddenField = root.querySelector('#wc-krepling-payment-token');
        submitButton = form
            ? (
                form.querySelector('#place_order') ||
                form.querySelector('button[name="woocommerce_pay"]') ||
                form.querySelector('button[type="submit"]') ||
                form.querySelector('input[type="submit"]')
            )
            : null;

        if (
            !form ||
            !fieldsWrapper ||
            !validation.validateGuestCardFields ||
            !validation.clearBlockCardValidationErrors
        ) {
            return;
        }

        listeners = [];
        syncSubmitState = function () {
            var useNewCard;
            var readiness;

            if (!submitButton) {
                return;
            }

            useNewCard = !hiddenField || hiddenField.value === 'new';

            if (!useNewCard) {
                if (submitButton.dataset.kreplingDisabled === 'true') {
                    delete submitButton.dataset.kreplingDisabled;
                    submitButton.disabled = false;
                    submitButton.removeAttribute('aria-disabled');
                }
                return;
            }

            readiness = validation.validateGuestCardFields(fieldsWrapper, {
                showErrors: false,
            });

            if (readiness.isReady) {
                if (submitButton.dataset.kreplingDisabled === 'true') {
                    delete submitButton.dataset.kreplingDisabled;
                    submitButton.disabled = false;
                    submitButton.removeAttribute('aria-disabled');
                }
                return;
            }

            submitButton.disabled = true;
            submitButton.setAttribute('aria-disabled', 'true');
            submitButton.dataset.kreplingDisabled = 'true';
        };

        clearHandler = function () {
            validation.clearBlockCardValidationErrors(fieldsWrapper);
            syncSubmitState();
        };

        [
            '#card',
            '#cardvalidityDateId',
            '#txtcvvNumberId',
            '#card_holder_name',
            '[data-krepling-token-button]',
        ].forEach(function (selector) {
            var nodes = root.querySelectorAll(selector);

            Array.prototype.forEach.call(nodes, function (node) {
                if (!node || typeof node.addEventListener !== 'function') {
                    return;
                }

                node.addEventListener('input', clearHandler);
                node.addEventListener('change', clearHandler);
                node.addEventListener('click', clearHandler);
                listeners.push(node);
            });
        });

        form.addEventListener('submit', function (event) {
            var useNewCard;
            var validationResult;

            useNewCard = !hiddenField || hiddenField.value === 'new';

            if (!useNewCard) {
                validation.clearBlockCardValidationErrors(fieldsWrapper);
                syncSubmitState();
                return;
            }

            validationResult = validation.validateGuestCardFields(fieldsWrapper, {
                showErrors: true,
            });

            if (validationResult.isReady) {
                return;
            }

            event.preventDefault();
            event.stopPropagation();
            syncSubmitState();

            if (typeof validation.focusFirstSubscriptionChangePaymentError === 'function') {
                validation.focusFirstSubscriptionChangePaymentError(fieldsWrapper);
            }
        });

        syncSubmitState();
        root.dataset.kreplingSubscriptionChangeValidationBound = '1';
        root.kreplingSubscriptionChangeValidationListeners = listeners;
    }

    function bootSubscriptionChangePaymentValidation() {
        if (!window.document || !window.document.querySelectorAll) {
            return;
        }

        Array.prototype.forEach.call(
            window.document.querySelectorAll('.krepling-subscription-change-payment-block'),
            bindSubscriptionChangePaymentValidation
        );
    }

    if (window.document) {
        if (window.document.readyState === 'loading') {
            window.document.addEventListener(
                'DOMContentLoaded',
                bootSubscriptionChangePaymentValidation
            );
        } else {
            bootSubscriptionChangePaymentValidation();
        }
    }

    if (window.jQuery) {
        window.jQuery(document.body).on(
            'updated_checkout',
            bootSubscriptionChangePaymentValidation
        );
    }

    function getGuestCardPaymentData(root) {
        var hostedFields = namespace.hostedFields || {};
        var state;
        var cardNumber;
        var expiry;
        var cvv;
        var cardHolderName;
        var cardType;

        if (hostedFields.isCheckoutRoot && hostedFields.isCheckoutRoot(root)) {
            state = hostedFields.getState ? hostedFields.getState(root) : null;

            return state ? state.lastTokenizedPaymentData : null;
        }

        cardNumber = namespace.getDigitsOnly(namespace.getTrimmedValue(root, '#card'));
        expiry = namespace.getTrimmedValue(root, '#cardvalidityDateId');
        cvv = namespace.getDigitsOnly(namespace.getTrimmedValue(root, '#txtcvvNumberId'));
        cardHolderName = namespace.getTrimmedValue(root, '#card_holder_name');
        cardType = namespace.validation && namespace.validation.detectCompleteCardType
            ? namespace.validation.detectCompleteCardType(cardNumber)
            : '';

        if (!cardNumber || !expiry || !cvv || !cardHolderName) {
            return null;
        }

        return {
            krepling_action: 'wcBlockPayment',
            payment_source: 'new_card',
            krepling_customer_card_num: cardNumber,
            krepling_customer_card_expiry: expiry,
            krepling_customer_card_cvv: cvv,
            krepling_customer_card_name: cardHolderName,
            card_number: cardNumber,
            card_validity_date: expiry,
            card_cvv_number: cvv,
            card_holder_name: cardHolderName,
            payment_card_type: cardType,
        };
    }

    function prepareBlockPaymentMethodData(root, setCheckoutReadiness) {
        var hostedFields = namespace.hostedFields || {};

        if (!root) {
            return Promise.resolve(null);
        }

        if (hostedFields.isCheckoutRoot && hostedFields.isCheckoutRoot(root)) {
            return hostedFields.tokenize(root, setCheckoutReadiness);
        }

        return Promise.resolve(getGuestCardPaymentData(root));
    }

    function evaluateKreplingCheckoutReadiness(root, options) {
        if (!root || !namespace.isElementVisible(root)) {
            return {
                isReady: true,
                message: '',
            };
        }

        return namespace.validation.validateGuestCardFields(root, options || {});
    }

    function syncKreplingCheckoutReadiness(root, setCheckoutReadiness, options) {
        var nextReadiness = evaluateKreplingCheckoutReadiness(root, options);

        if (typeof setCheckoutReadiness === 'function') {
            setCheckoutReadiness(function (previousReadiness) {
                if (
                    previousReadiness &&
                    previousReadiness.isReady === nextReadiness.isReady &&
                    previousReadiness.message === nextReadiness.message
                ) {
                    return previousReadiness;
                }

                return nextReadiness;
            });
        }

        namespace.updatePlaceOrderButtonState(root, nextReadiness);

        return nextReadiness;
    }

    namespace.runtime.syncCheckoutReadiness = syncKreplingCheckoutReadiness;

    function observeKreplingCheckoutReadiness(root, setCheckoutReadiness) {
        var rootObserver = null;
        var bodyObserver = null;
        var scheduledSync = namespace.createRafScheduler(function () {
            syncKreplingCheckoutReadiness(root, setCheckoutReadiness);
        });

        function removeDocumentListener() {
            if (
                window.document &&
                typeof window.document.removeEventListener === 'function'
            ) {
                window.document.removeEventListener('visibilitychange', scheduledSync);
            }
        }

        function removeWindowListener() {
            if (typeof window.removeEventListener === 'function') {
                window.removeEventListener('resize', scheduledSync);
            }
        }

        scheduledSync();

        if (typeof window.MutationObserver === 'function' && root) {
            rootObserver = new window.MutationObserver(scheduledSync);
            rootObserver.observe(root, {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: ['class', 'style', 'hidden', 'aria-hidden'],
            });
        }

        if (
            typeof window.MutationObserver === 'function' &&
            window.document &&
            window.document.body
        ) {
            bodyObserver = new window.MutationObserver(scheduledSync);
            bodyObserver.observe(window.document.body, {
                childList: true,
                subtree: true,
                attributes: true,
                attributeFilter: [
                    'class',
                    'style',
                    'hidden',
                    'aria-hidden',
                    'disabled',
                    'aria-disabled',
                    'aria-busy',
                ],
            });
        }

        if (window.document && typeof window.document.addEventListener === 'function') {
            window.document.addEventListener('visibilitychange', scheduledSync);
        }

        if (typeof window.addEventListener === 'function') {
            window.addEventListener('resize', scheduledSync);
        }

        return function () {
            scheduledSync.cancel();

            if (rootObserver) {
                rootObserver.disconnect();
            }

            if (bodyObserver) {
                bodyObserver.disconnect();
            }

            removeDocumentListener();
            removeWindowListener();
            namespace.updatePlaceOrderButtonState(null, null);
        };
    }

    function getKreplingObserverPaymentDetails(observerData) {
        var candidates = [
            observerData,
            observerData && observerData.paymentResult,
            observerData && observerData.processingResponse,
            observerData && observerData.checkoutResponse,
            observerData && observerData.response,
        ];
        var detailKeys = ['paymentDetails', 'payment_details'];
        var candidateIndex;
        var keyIndex;
        var candidate;
        var details;

        for (candidateIndex = 0; candidateIndex < candidates.length; candidateIndex++) {
            candidate = candidates[candidateIndex];

            if (!candidate || typeof candidate !== 'object') {
                continue;
            }

            if (typeof candidate.krepling_action === 'string') {
                return candidate;
            }

            for (keyIndex = 0; keyIndex < detailKeys.length; keyIndex++) {
                details = candidate[detailKeys[keyIndex]];

                if (details && typeof details === 'object') {
                    return details;
                }
            }
        }

        return null;
    }

    function setKreplingBlockObserverState(outcome, paymentDetails) {
        var details =
            paymentDetails && typeof paymentDetails === 'object'
                ? paymentDetails
                : {};

        namespace.state.observerResult = {
            outcome: outcome || '',
            resultType:
                typeof details.result_type === 'string'
                    ? details.result_type
                    : '',
            retryable: !!details.retryable,
            errorCode:
                typeof details.error_code === 'string'
                    ? details.error_code
                    : '',
            paymentStatus:
                typeof details.payment_status === 'string'
                    ? details.payment_status
                    : '',
            providerResponseCode:
                typeof details.provider_response_code === 'string'
                    ? details.provider_response_code
                    : '',
        };

        if (typeof namespace.updateLegacyMirrors === 'function') {
            namespace.updateLegacyMirrors();
        }
    }

    namespace.runtime.setObserverState = setKreplingBlockObserverState;

    function createCheckoutContentNode(contentRef, html) {
        if (typeof RawHTML === 'function') {
            return createElement(
                'div',
                {
                    className: 'krepling-block-checkout-content',
                    ref: contentRef,
                },
                createElement(RawHTML, null, html)
            );
        }

        return createElement('div', {
            className: 'krepling-block-checkout-content',
            ref: contentRef,
            dangerouslySetInnerHTML: {
                __html: html,
            },
        });
    }

    function KreplingContent(props) {
        var eventRegistration =
            props && props.eventRegistration ? props.eventRegistration : {};
        var onCheckoutValidation =
            eventRegistration &&
            typeof eventRegistration.onCheckoutValidation === 'function'
                ? eventRegistration.onCheckoutValidation
                : null;
        var onPaymentSetup =
            eventRegistration &&
            typeof eventRegistration.onPaymentSetup === 'function'
                ? eventRegistration.onPaymentSetup
                : (
                    eventRegistration &&
                    typeof eventRegistration.onPaymentProcessing === 'function'
                        ? eventRegistration.onPaymentProcessing
                        : null
                );
        var onCheckoutSuccess =
            eventRegistration &&
            typeof eventRegistration.onCheckoutSuccess === 'function'
                ? eventRegistration.onCheckoutSuccess
                : (
                    eventRegistration &&
                    typeof eventRegistration.onCheckoutAfterProcessingWithSuccess === 'function'
                        ? eventRegistration.onCheckoutAfterProcessingWithSuccess
                        : null
                );
        var onCheckoutFail =
            eventRegistration &&
            typeof eventRegistration.onCheckoutFail === 'function'
                ? eventRegistration.onCheckoutFail
                : (
                    eventRegistration &&
                    typeof eventRegistration.onCheckoutAfterProcessingWithError === 'function'
                        ? eventRegistration.onCheckoutAfterProcessingWithError
                        : null
                );
        var emitResponse =
            props && props.emitResponse ? props.emitResponse : {};
        var responseTypes =
            emitResponse && emitResponse.responseTypes
                ? emitResponse.responseTypes
                : {
                    SUCCESS: 'success',
                    FAIL: 'failure',
                    ERROR: 'error',
                };
        var noticeContexts =
            emitResponse && emitResponse.noticeContexts
                ? emitResponse.noticeContexts
                : {};
        var isActivePaymentMethod =
            !props || typeof props.activePaymentMethod !== 'string'
                ? true
                : props.activePaymentMethod === 'krepling';
        var checkoutReadinessState = useState({
            isReady: false,
            message: 'Fill in your card details before placing the order.',
        });
        var checkoutReadiness = checkoutReadinessState[0];
        var setCheckoutReadiness = checkoutReadinessState[1];
        var panelExpandedState = useState(!!isActivePaymentMethod);
        var isPanelExpanded = panelExpandedState[0];
        var setIsPanelExpanded = panelExpandedState[1];
        var panelHeightState = useState('0px');
        var panelMaxHeight = panelHeightState[0];
        var setPanelMaxHeight = panelHeightState[1];
        var contentRef = useRef(null);
        var pendingSubmissionRef = useRef(false);
        var billingAddress =
            props &&
            props.billing &&
            props.billing.billingAddress
                ? props.billing.billingAddress
                : {};
        var settings = namespace.settings || {};
        var hostedFields = namespace.hostedFields || {};
        var validation = namespace.validation || {};

        useEffect(function () {
            namespace.syncBlockState(props, isActivePaymentMethod);

            return function () {
                pendingSubmissionRef.current = false;
                namespace.state.blockData.isSelected = false;

                if (typeof namespace.updateLegacyMirrors === 'function') {
                    namespace.updateLegacyMirrors();
                }
            };
        }, []);

        useEffect(
            function () {
                namespace.syncBlockState(
                    {
                        billing: {
                            billingAddress: billingAddress,
                        },
                    },
                    isActivePaymentMethod
                );
            },
            [
                isActivePaymentMethod,
                billingAddress.first_name,
                billingAddress.last_name,
                billingAddress.email,
                billingAddress.country,
                billingAddress.address_1,
                billingAddress.city,
                billingAddress.state,
                billingAddress.postcode,
                billingAddress.phone,
            ]
        );

        useEffect(
            function () {
                if (!onCheckoutValidation) {
                    return;
                }

                return onCheckoutValidation(function () {
                    var validationResult;

                    if (namespace.state.blockData && namespace.state.blockData.isSelected === false) {
                        return true;
                    }

                    validationResult = evaluateKreplingCheckoutReadiness(
                        contentRef.current,
                        {
                            showErrors: true,
                        }
                    );

                    if (!validationResult.isReady) {
                        return {
                            errorMessage: validationResult.message || 'Enter your card details',
                        };
                    }

                    return true;
                });
            },
            [checkoutReadiness.isReady, checkoutReadiness.message, onCheckoutValidation]
        );

        useEffect(
            function () {
                if (!onPaymentSetup) {
                    return;
                }

                return onPaymentSetup(function () {
                    var validationResult;

                    if (!isActivePaymentMethod) {
                        pendingSubmissionRef.current = false;
                        return true;
                    }

                    validationResult = evaluateKreplingCheckoutReadiness(
                        contentRef.current,
                        {
                            showErrors: true,
                        }
                    );

                    if (!validationResult.isReady) {
                        pendingSubmissionRef.current = false;

                        return {
                            type: responseTypes.FAIL,
                            message:
                                validationResult.message || 'Enter your card details',
                            messageContext:
                                noticeContexts.PAYMENTS || 'wc/checkout/payments',
                        };
                    }

                    pendingSubmissionRef.current = true;
                    setKreplingBlockObserverState('processing', {
                        result_type: 'processing',
                    });

                    return prepareBlockPaymentMethodData(
                        contentRef.current,
                        setCheckoutReadiness
                    ).then(function (paymentMethodData) {
                        if (!paymentMethodData) {
                            pendingSubmissionRef.current = false;

                            return {
                                type: responseTypes.FAIL,
                                message: 'Unable to collect Krepling payment details.',
                                messageContext:
                                    noticeContexts.PAYMENTS || 'wc/checkout/payments',
                            };
                        }

                        return {
                            type: responseTypes.SUCCESS,
                            meta: {
                                paymentMethodData: paymentMethodData,
                            },
                        };
                    }).catch(function (error) {
                        pendingSubmissionRef.current = false;
                        hostedFields.clearTokenState(contentRef.current);
                        validation.setValidationMessage(
                            contentRef.current ? contentRef.current.querySelector('#cardDetailsError') : null,
                            hostedFields.mapErrorMessage(error)
                        );
                        validation.addErrorBorder(
                            hostedFields.getFieldErrorTargets(
                                contentRef.current,
                                hostedFields.getState(contentRef.current)
                            )
                        );

                        return {
                            type: responseTypes.FAIL,
                            message: hostedFields.mapErrorMessage(error),
                            messageContext:
                                noticeContexts.PAYMENTS || 'wc/checkout/payments',
                        };
                    });
                });
            },
            [
                checkoutReadiness.isReady,
                checkoutReadiness.message,
                isActivePaymentMethod,
                noticeContexts.PAYMENTS,
                onPaymentSetup,
                responseTypes.FAIL,
                responseTypes.SUCCESS,
            ]
        );

        useEffect(
            function () {
                if (!onCheckoutSuccess) {
                    return;
                }

                return onCheckoutSuccess(function (observerData) {
                    var paymentDetails = getKreplingObserverPaymentDetails(observerData);
                    var isKreplingResult = !!(
                        paymentDetails &&
                        paymentDetails.krepling_action === 'wcBlockPayment'
                    );

                    if (!pendingSubmissionRef.current && !isKreplingResult) {
                        return true;
                    }

                    pendingSubmissionRef.current = false;
                    validation.clearBlockCardValidationErrors(contentRef.current);
                    setKreplingBlockObserverState('success', paymentDetails);
                    syncKreplingCheckoutReadiness(
                        contentRef.current,
                        setCheckoutReadiness
                    );

                    return true;
                });
            },
            [onCheckoutSuccess]
        );

        useEffect(
            function () {
                if (!onCheckoutFail) {
                    return;
                }

                return onCheckoutFail(function (observerData) {
                    var paymentDetails = getKreplingObserverPaymentDetails(observerData);
                    var isKreplingResult = !!(
                        paymentDetails &&
                        paymentDetails.krepling_action === 'wcBlockPayment'
                    );

                    if (
                        !pendingSubmissionRef.current &&
                        !isActivePaymentMethod &&
                        !isKreplingResult
                    ) {
                        return true;
                    }

                    pendingSubmissionRef.current = false;
                    validation.clearBlockCardValidationErrors(contentRef.current);
                    setKreplingBlockObserverState('fail', paymentDetails);
                    syncKreplingCheckoutReadiness(
                        contentRef.current,
                        setCheckoutReadiness
                    );

                    return true;
                });
            },
            [isActivePaymentMethod, onCheckoutFail]
        );

        useEffect(
            function () {
                var resizeObserver;
                var syncPanelHeight = function () {
                    var nextHeight = namespace.getContentHeight(contentRef.current);

                    if (isActivePaymentMethod && nextHeight > 0) {
                        setPanelMaxHeight(nextHeight + 'px');
                    }
                };

                syncPanelHeight();

                if (
                    typeof window.ResizeObserver === 'function' &&
                    contentRef.current
                ) {
                    resizeObserver = new window.ResizeObserver(function () {
                        syncPanelHeight();
                    });

                    resizeObserver.observe(contentRef.current);
                }

                return function () {
                    if (resizeObserver) {
                        resizeObserver.disconnect();
                    }
                };
            },
            [isActivePaymentMethod]
        );

        useEffect(
            function () {
                var frameId;
                var nextHeight = namespace.getContentHeight(contentRef.current);
                var applyExpandedState = function () {
                    var expandedHeight = namespace.getContentHeight(contentRef.current) || nextHeight;

                    setPanelMaxHeight((expandedHeight || 0) + 'px');
                };
                var applyCollapsedState = function () {
                    setIsPanelExpanded(false);
                    setPanelMaxHeight('0px');
                };

                if (isActivePaymentMethod) {
                    setIsPanelExpanded(true);
                    setPanelMaxHeight('0px');

                    if (typeof window.requestAnimationFrame === 'function') {
                        frameId = window.requestAnimationFrame(applyExpandedState);
                    } else {
                        applyExpandedState();
                    }
                } else {
                    setPanelMaxHeight((nextHeight || 0) + 'px');

                    if (typeof window.requestAnimationFrame === 'function') {
                        frameId = window.requestAnimationFrame(applyCollapsedState);
                    } else {
                        applyCollapsedState();
                    }
                }

                return function () {
                    if (
                        frameId &&
                        typeof window.cancelAnimationFrame === 'function'
                    ) {
                        window.cancelAnimationFrame(frameId);
                    }
                };
            },
            [isActivePaymentMethod]
        );

        useEffect(
            function () {
                var root = contentRef.current;

                if (!isActivePaymentMethod || !(hostedFields.isCheckoutRoot && hostedFields.isCheckoutRoot(root))) {
                    return;
                }

                hostedFields.initialize(root, setCheckoutReadiness).catch(function (error) {
                    validation.setValidationMessage(
                        root ? root.querySelector('#cardDetailsError') : null,
                        hostedFields.mapErrorMessage(error)
                    );

                    syncKreplingCheckoutReadiness(root, setCheckoutReadiness);
                });
            },
            [isActivePaymentMethod]
        );

        useEffect(
            function () {
                var root = contentRef.current;
                var selectors = [
                    '#card',
                    '#cardvalidityDateId',
                    '#txtcvvNumberId',
                    '#card_holder_name',
                ];
                var listeners = [];
                var bindNodeEvents = function (node) {
                    var handler;

                    if (!node || typeof node.addEventListener !== 'function') {
                        return;
                    }

                    handler = function () {
                        hostedFields.clearTokenState(contentRef.current);
                        validation.clearBlockCardValidationErrors(contentRef.current);
                        syncKreplingCheckoutReadiness(
                            contentRef.current,
                            setCheckoutReadiness
                        );
                    };

                    node.addEventListener('input', handler);
                    node.addEventListener('change', handler);
                    node.addEventListener('click', handler);
                    listeners.push({
                        node: node,
                        handler: handler,
                    });
                };

                if (!root) {
                    return;
                }

                selectors.forEach(function (selector) {
                    var nodes = root.querySelectorAll(selector);

                    Array.prototype.forEach.call(nodes, bindNodeEvents);
                });

                return function () {
                    listeners.forEach(function (listener) {
                        listener.node.removeEventListener('input', listener.handler);
                        listener.node.removeEventListener('change', listener.handler);
                        listener.node.removeEventListener('click', listener.handler);
                    });
                };
            },
            []
        );

        useEffect(
            function () {
                return observeKreplingCheckoutReadiness(
                    contentRef.current,
                    setCheckoutReadiness
                );
            },
            []
        );

        return createElement(
            'div',
            {
                className:
                    'krepling-block-payment-panel ' +
                    (isPanelExpanded ? 'is-expanded' : 'is-collapsed'),
                style: {
                    maxHeight: panelMaxHeight,
                },
            },
            createCheckoutContentNode(
                contentRef,
                settings.content_html || settings.description || ''
            )
        );
    }

    function KreplingEdit() {
        return createElement(
            'div',
            {
                className: 'krepling-block-checkout-preview',
            },
            (namespace.settings && namespace.settings.description) || namespace.defaultTitle
        );
    }

    function KreplingLabel() {
        return createElement('span', null, namespace.defaultTitle);
    }

    namespace.component = {
        bindSubscriptionChangePaymentValidation: bindSubscriptionChangePaymentValidation,
        bootSubscriptionChangePaymentValidation: bootSubscriptionChangePaymentValidation,
        prepareBlockPaymentMethodData: prepareBlockPaymentMethodData,
        evaluateCheckoutReadiness: evaluateKreplingCheckoutReadiness,
        syncCheckoutReadiness: syncKreplingCheckoutReadiness,
        observeCheckoutReadiness: observeKreplingCheckoutReadiness,
        getObserverPaymentDetails: getKreplingObserverPaymentDetails,
        setObserverState: setKreplingBlockObserverState,
        KreplingContent: KreplingContent,
        KreplingEdit: KreplingEdit,
        KreplingLabel: KreplingLabel,
    };
})(window);
