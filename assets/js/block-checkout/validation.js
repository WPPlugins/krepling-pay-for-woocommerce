(function (window) {
    var namespace = window.KreplingBlockCheckout = window.KreplingBlockCheckout || {};

    function detectCompleteCardType(cardNumber) {
        var normalized = namespace.getDigitsOnly(cardNumber);
        var patterns = {
            visa: /^4\d{12}(\d{3})?(\d{3})?$/,
            mastercard: /^(5[1-5]\d{14}|2(2[2-9]\d{12}|[3-6]\d{13}|7([01]\d{12}|20\d{12})))$/,
            discover: /^6(?:011|5\d{2})\d{12}$/,
            amex: /^3[47]\d{13}$/,
            diners: /^3(?:0[0-5]|[68]\d)\d{11}$/,
            jcb: /^(?:2131|1800|35\d{3})\d{11}$/,
        };
        var type;

        for (type in patterns) {
            if (Object.prototype.hasOwnProperty.call(patterns, type) && patterns[type].test(normalized)) {
                return type;
            }
        }

        return '';
    }

    function passesLuhn(cardNumber) {
        var normalized = namespace.getDigitsOnly(cardNumber);
        var sum = 0;
        var shouldDouble = false;
        var index;
        var digit;

        if (!normalized) {
            return false;
        }

        for (index = normalized.length - 1; index >= 0; index--) {
            digit = parseInt(normalized.charAt(index), 10);

            if (shouldDouble) {
                digit *= 2;

                if (digit > 9) {
                    digit -= 9;
                }
            }

            sum += digit;
            shouldDouble = !shouldDouble;
        }

        return sum % 10 === 0;
    }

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
            root.querySelector('#card'),
            root.querySelector('#cardvalidityDateId'),
            root.querySelector('#txtcvvNumberId'),
            root.querySelector('#card_holder_name'),
            root.querySelector('#krepling-card-number'),
            root.querySelector('#krepling-expiry'),
            root.querySelector('#krepling-cvv'),
        ]);

        clearValidationMessage(root.querySelector('#cardDetailsError'));
        clearValidationMessage(root.querySelector('#cardHolderNameError'));
    }

    function getLegacyExpiryValidation(value) {
        var normalized = String(value || '').trim();
        var parts = normalized.replace(/\s+/g, '').split('/');
        var month = parseInt(parts[0], 10);
        var year = parseInt(parts[1], 10);
        var currentMonth = new Date().getMonth() + 1;
        var currentYear = parseInt(new Date().getFullYear().toString().slice(-2), 10);
        var maxYear = currentYear + 25;

        if (normalized === '' || normalized.length < 5) {
            return {
                valid: false,
                message: 'Enter a valid expiration date',
            };
        }

        if (
            parts.length !== 2 ||
            !/^\d+$/.test(parts[0]) ||
            !/^\d+$/.test(parts[1])
        ) {
            return {
                valid: false,
                message: 'Enter a valid expiration date',
            };
        }

        if (year < currentYear) {
            return {
                valid: false,
                message: 'Enter a valid expiration year',
            };
        }

        if ((year > currentYear) && (month > 12 || month < 1)) {
            return {
                valid: false,
                message: 'Enter a valid expiration date',
            };
        }

        if ((year === currentYear && currentMonth > month) || (month > 12 || month < 1)) {
            return {
                valid: false,
                message: 'Enter a valid expiration date',
            };
        }

        if (year > maxYear) {
            return {
                valid: false,
                message: 'Enter a valid expiration year',
            };
        }

        return {
            valid: true,
            message: '',
        };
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

        if (hostedFields.isCheckoutRoot && hostedFields.isCheckoutRoot(root)) {
            return validateHostedGuestCardFields(root, options);
        }

        var config = options || {};
        var showErrors = !!config.showErrors;
        var cardField = root ? root.querySelector('#card') : null;
        var expiryField = root ? root.querySelector('#cardvalidityDateId') : null;
        var cvvField = root ? root.querySelector('#txtcvvNumberId') : null;
        var holderField = root ? root.querySelector('#card_holder_name') : null;
        var cardDetailsError = root ? root.querySelector('#cardDetailsError') : null;
        var cardHolderNameError = root ? root.querySelector('#cardHolderNameError') : null;
        var cardInformationInputs = root ? root.querySelectorAll('.card-information input') : [];
        var cardNumber = namespace.getDigitsOnly(cardField && cardField.value ? cardField.value : '');
        var expiryValue = namespace.getTrimmedValue(root, '#cardvalidityDateId');
        var cvvValue = namespace.getDigitsOnly(cvvField && cvvField.value ? cvvField.value : '');
        var cardholderName = namespace.getTrimmedValue(root, '#card_holder_name');
        var expiryValidation = getLegacyExpiryValidation(expiryValue);
        var paymentCardType;

        if (showErrors) {
            clearBlockCardValidationErrors(root);
        }

        if (cardNumber === '' && expiryValue === '' && cvvValue === '') {
            if (showErrors) {
                addErrorBorder(Array.prototype.slice.call(cardInformationInputs));
                setValidationMessage(cardDetailsError, 'Enter your card details');
            }

            return {
                isReady: false,
                message: 'Enter your card details',
            };
        }

        if (expiryValue === '' && cvvValue === '') {
            if (showErrors) {
                addErrorBorder([expiryField, cvvField]);
                setValidationMessage(
                    cardDetailsError,
                    'Enter a valid expiration date and the CVV or security code on the back of your card'
                );
            }

            return {
                isReady: false,
                message: 'Enter a valid expiration date and the CVV or security code on the back of your card',
            };
        }

        if (cardNumber === '' || cardNumber.length < 13) {
            if (showErrors) {
                addErrorBorder(cardField);
                setValidationMessage(cardDetailsError, 'Enter a valid card number');
            }

            return {
                isReady: false,
                message: 'Enter a valid card number',
            };
        }

        if (!expiryValidation.valid) {
            if (showErrors) {
                addErrorBorder(expiryField);
                setValidationMessage(cardDetailsError, expiryValidation.message);
            }

            return {
                isReady: false,
                message: expiryValidation.message,
            };
        }

        if (cvvValue === '') {
            if (showErrors) {
                addErrorBorder(cvvField);
                setValidationMessage(cardDetailsError, 'Enter the CVV or security code on the back of your card');
            }

            return {
                isReady: false,
                message: 'Enter the CVV or security code on the back of your card',
            };
        }

        if (!/^\d{3,4}$/.test(cvvValue)) {
            if (showErrors) {
                addErrorBorder(cvvField);
                setValidationMessage(cardDetailsError, 'Enter a valid CVV or security code');
            }

            return {
                isReady: false,
                message: 'Enter a valid CVV or security code',
            };
        }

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

        paymentCardType = detectCompleteCardType(cardNumber);
        if (!paymentCardType || !passesLuhn(cardNumber)) {
            if (showErrors) {
                addErrorBorder(cardField);
                setValidationMessage(cardDetailsError, 'Enter a valid card number');
            }

            return {
                isReady: false,
                message: 'Enter a valid card number',
            };
        }

        return {
            isReady: true,
            message: '',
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
        detectCompleteCardType: detectCompleteCardType,
        passesLuhn: passesLuhn,
        setValidationMessage: setValidationMessage,
        clearValidationMessage: clearValidationMessage,
        addErrorBorder: addErrorBorder,
        clearErrorBorder: clearErrorBorder,
        clearBlockCardValidationErrors: clearBlockCardValidationErrors,
        getLegacyExpiryValidation: getLegacyExpiryValidation,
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
