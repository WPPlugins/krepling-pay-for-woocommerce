(function (window) {
    var namespace = window.KreplingBlockCheckout = window.KreplingBlockCheckout || {};

    function setValidationMessage(node, message) {
        if (!node) {
            return;
        }

        node.textContent = message || '';
        node.classList.remove('hideclass');
        node.classList.add('card_details_error');
    }

    function clearValidationMessage(node) {
        if (!node) {
            return;
        }

        node.textContent = '';
        node.classList.remove('card_details_error');
        node.classList.add('hideclass');
    }

    function addErrorBorder(targets) {
        var list = Array.isArray(targets) ? targets : [targets];

        list.forEach(function (target) {
            if (target && target.classList) {
                target.classList.add('addErrorBorder');
            }
        });
    }

    function clearErrorBorder(targets) {
        var list = Array.isArray(targets) ? targets : [targets];

        list.forEach(function (target) {
            if (target && target.classList) {
                target.classList.remove('addErrorBorder');
            }
        });
    }

    function clearBlockCardValidationErrors(root) {
        if (!root) {
            return;
        }

        clearErrorBorder([
            root.querySelector('#card_holder_name'),
            root.querySelector('#krepling-card-number'),
            root.querySelector('#krepling-expiry'),
            root.querySelector('#krepling-cvv'),
        ]);

        clearValidationMessage(root.querySelector('#cardDetailsError'));
        clearValidationMessage(root.querySelector('#cardHolderNameError'));
    }

    function isValidCardholderName(value) {
        return /^[a-zA-Z]+ [a-zA-Z]+$/.test(String(value || '').trim());
    }

    function validateHostedGuestCardFields(root, options) {
        var config = options || {};
        var showErrors = !!config.showErrors;
        var holderField = root ? root.querySelector('#card_holder_name') : null;
        var cardholderName = namespace.getTrimmedValue(root, '#card_holder_name');
        var cardDetailsError = root ? root.querySelector('#cardDetailsError') : null;
        var cardHolderNameError = root ? root.querySelector('#cardHolderNameError') : null;
        var hostedFields = namespace.hostedFields || {};
        var state = hostedFields.getState ? hostedFields.getState(root) : null;
        var fieldTargets = hostedFields.getFieldTargets ? hostedFields.getFieldTargets(root) : {};
        var fieldErrors;
        var incompleteTargets;
        var knownFieldState = false;
        var hasCompleteState = true;

        if (showErrors) {
            clearBlockCardValidationErrors(root);
        }

        if (!state) {
            return {
                isReady: false,
                message: 'Secure card fields are unavailable.',
            };
        }

        if (state.initError) {
            if (showErrors) {
                addErrorBorder([
                    fieldTargets.cardNumber,
                    fieldTargets.expiry,
                    fieldTargets.cvv,
                ]);
                setValidationMessage(cardDetailsError, state.initError);
            }

            return {
                isReady: false,
                message: state.initError,
            };
        }

        if (
            !state.instance ||
            state.isInitializing ||
            !(hostedFields.allReady && hostedFields.allReady(state))
        ) {
            if (showErrors) {
                addErrorBorder([
                    fieldTargets.cardNumber,
                    fieldTargets.expiry,
                    fieldTargets.cvv,
                ]);
                setValidationMessage(cardDetailsError, 'Secure card fields are still loading.');
            }

            return {
                isReady: false,
                message: 'Secure card fields are still loading.',
            };
        }

        ['cardNumber', 'expiry', 'cvv'].forEach(function (fieldName) {
            var fieldState = state.fieldStates[fieldName];

            if (!fieldState || typeof fieldState !== 'object') {
                hasCompleteState = false;
                return;
            }

            if (
                Object.prototype.hasOwnProperty.call(fieldState, 'complete') ||
                Object.prototype.hasOwnProperty.call(fieldState, 'empty') ||
                Object.prototype.hasOwnProperty.call(fieldState, 'valid')
            ) {
                knownFieldState = true;
            }

            if (fieldState.complete !== true) {
                hasCompleteState = false;
            }
        });

        if (cardholderName === '') {
            if (showErrors) {
                addErrorBorder(holderField);
                setValidationMessage(cardHolderNameError, 'Enter a valid cardholder name');
            }

            return {
                isReady: false,
                message: 'Enter a valid cardholder name',
            };
        }

        if (!isValidCardholderName(cardholderName)) {
            if (showErrors) {
                addErrorBorder(holderField);
                setValidationMessage(cardHolderNameError, "Enter your name exactly as it's written on your card");
            }

            return {
                isReady: false,
                message: "Enter your name exactly as it's written on your card",
            };
        }

        fieldErrors = state.fieldStates.error || {};
        if (fieldErrors && typeof fieldErrors.message === 'string' && fieldErrors.message.trim() !== '') {
            if (showErrors) {
                addErrorBorder(
                    hostedFields.getFieldErrorTargets
                        ? hostedFields.getFieldErrorTargets(root, state)
                        : [fieldTargets.cardNumber, fieldTargets.expiry, fieldTargets.cvv]
                );
                setValidationMessage(cardDetailsError, fieldErrors.message.trim());
            }

            return {
                isReady: false,
                message: fieldErrors.message.trim(),
            };
        }

        if (knownFieldState && !hasCompleteState) {
            incompleteTargets = hostedFields.getFieldErrorTargets
                ? hostedFields.getFieldErrorTargets(root, state)
                : [fieldTargets.cardNumber, fieldTargets.expiry, fieldTargets.cvv];

            if (showErrors) {
                addErrorBorder(incompleteTargets);
                setValidationMessage(cardDetailsError, 'Enter your card details');
            }

            return {
                isReady: false,
                message: 'Enter your card details',
            };
        }

        return {
            isReady: true,
            message: '',
        };
    }

    function validateGuestCardFields(root, options) {
        var hostedFields = namespace.hostedFields || {};
        var config = options || {};
        var message;

        if (hostedFields.isCheckoutRoot && hostedFields.isCheckoutRoot(root)) {
            return validateHostedGuestCardFields(root, config);
        }

        // Card entry exists only as the hosted fields (KRPL-564). Without them (not configured,
        // or the SDK was blocked) the card can't be taken, so the checkout is not ready.
        message = window.KreplingHostedFieldsProtocol.UNAVAILABLE_MESSAGE;

        if (config.showErrors) {
            setValidationMessage(root ? root.querySelector('#cardDetailsError') : null, message);
        }

        return {
            isReady: false,
            message: message,
        };
    }

    function focusFirstSubscriptionChangePaymentError(root) {
        var selectors = [
            '.addErrorBorder input',
            'input.addErrorBorder',
            '.addErrorBorder textarea',
            'textarea.addErrorBorder',
            '.addErrorBorder select',
            'select.addErrorBorder',
            '.addErrorBorder',
        ];
        var index;
        var target;

        if (!root || !root.querySelector) {
            return;
        }

        for (index = 0; index < selectors.length; index++) {
            target = root.querySelector(selectors[index]);

            if (target && typeof target.focus === 'function') {
                target.focus();
                return;
            }
        }
    }

    namespace.validation = {
        setValidationMessage: setValidationMessage,
        clearValidationMessage: clearValidationMessage,
        addErrorBorder: addErrorBorder,
        clearErrorBorder: clearErrorBorder,
        clearBlockCardValidationErrors: clearBlockCardValidationErrors,
        isValidCardholderName: isValidCardholderName,
        validateHostedGuestCardFields: validateHostedGuestCardFields,
        validateGuestCardFields: validateGuestCardFields,
        focusFirstSubscriptionChangePaymentError: focusFirstSubscriptionChangePaymentError,
    };

    window.kreplingClearBlockCardValidationErrors = clearBlockCardValidationErrors;
    window.kreplingValidateBlockGuestCardFields = function (root, options) {
        return validateGuestCardFields(root, options || {});
    };
})(window);
