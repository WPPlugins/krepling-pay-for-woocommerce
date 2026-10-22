(function (window) {
    var namespace = window.KreplingBlockCheckout = window.KreplingBlockCheckout || {};
    var wp = window.wp || {};
    var element = wp.element || {};
    var createElement = element.createElement;

    if (typeof createElement !== 'function') {
        namespace.applePay = namespace.applePay || {};
        return;
    }

    function getApplePayHelper() {
        return window.KreplingApplePay || null;
    }

    function getApplePayButtonStyle(buttonAttributes) {
        var height = buttonAttributes && buttonAttributes.height
            ? String(buttonAttributes.height) + 'px'
            : '48px';
        var borderRadius = buttonAttributes && buttonAttributes.borderRadius
            ? String(buttonAttributes.borderRadius) + 'px'
            : '4px';

        return {
            display: 'block',
            '--apple-pay-button-width': '100%',
            '--apple-pay-button-height': height,
            '--apple-pay-button-border-radius': borderRadius,
            '--apple-pay-button-padding': '0px',
            '--apple-pay-button-box-sizing': 'border-box',
        };
    }

    function KreplingExpressContent(props) {
        var helper = getApplePayHelper();
        var buttonAttributes =
            props && props.buttonAttributes ? props.buttonAttributes : {};
        var buttonStyle = getApplePayButtonStyle(buttonAttributes);
        var buttonType =
            helper && helper.getButtonType
                ? helper.getButtonType('checkout-block-express')
                : 'buy';
        var fallbackStyle = {
            display: 'inline-flex',
            minHeight: buttonStyle['--apple-pay-button-height'],
            borderRadius: buttonStyle['--apple-pay-button-border-radius'],
        };
        var dialogClosed = false;

        function closeDialog() {
            if (dialogClosed) {
                return;
            }

            dialogClosed = true;

            if (props && typeof props.onClose === 'function') {
                props.onClose();
            }
        }

        function reportError(message) {
            if (props && typeof props.setExpressPaymentError === 'function') {
                props.setExpressPaymentError(
                    message || 'Apple Pay could not be started. Please try another payment method.'
                );
            }
        }

        function handleClick(event) {
            if (event && typeof event.preventDefault === 'function') {
                event.preventDefault();
            }

            window.kreplingApplePayLastDebug = {
                stage: 'blocks-button-clicked',
                details: {
                    context: 'checkout-block-express',
                },
                timestamp: Date.now(),
            };

            if (window.console && typeof window.console.info === 'function') {
                window.console.info('[Krepling Apple Pay]', 'blocks-button-clicked', {
                    context: 'checkout-block-express',
                });
            }

            dialogClosed = false;

            if (props && typeof props.onClick === 'function') {
                props.onClick();
            }

            if (!helper || typeof helper.startExpressCheckout !== 'function') {
                reportError('Apple Pay could not be started. Please try another payment method.');
                closeDialog();
                return;
            }

            helper.startExpressCheckout(
                {
                    context: 'checkout-block-express',
                    mode: 'cart',
                    display_total:
                        (window.kreplingApplePay && window.kreplingApplePay.cart_total) || '0.00',
                    currency_code:
                        (window.kreplingApplePay && window.kreplingApplePay.currency_code) || 'CAD',
                    cart_summary:
                        (window.kreplingApplePay && window.kreplingApplePay.cart_summary) || null,
                    subscription:
                        (window.kreplingApplePay && window.kreplingApplePay.cart_subscription) || null,
                },
                {
                    onSuccess: function () {
                        closeDialog();
                    },
                    onError: function (message) {
                        reportError(message);
                        closeDialog();
                    },
                    onCancel: function () {
                        closeDialog();
                    },
                }
            ).catch(function (error) {
                if (error && error.kreplingHandled) {
                    return;
                }

                reportError(
                    error && error.message
                        ? error.message
                        : 'Apple Pay could not be started. Please try another payment method.'
                );
                closeDialog();
            });
        }

        return createElement(
            'div',
            {
                className: 'krepling-apple-pay krepling-apple-pay--blocks',
            },
            !helper || helper.shouldUseFallbackButton()
                ? null
                : createElement(
                    'div',
                    {
                        className: 'krepling-apple-pay__native',
                    },
                    createElement('apple-pay-button', {
                        className: 'krepling-apple-pay__element',
                        buttonstyle: 'black',
                        type: buttonType,
                        locale: helper && helper.getButtonLocale
                            ? helper.getButtonLocale()
                            : 'en-US',
                        style: buttonStyle,
                        'aria-hidden': 'true',
                        // Decorative: the transparent trigger button on top is the real control.
                        tabIndex: -1,
                    }),
                    createElement('button', {
                        type: 'button',
                        className: 'krepling-apple-pay__trigger',
                        'aria-label': helper && helper.getButtonLabel
                            ? helper.getButtonLabel()
                            : 'Apple Pay',
                        onClick: handleClick,
                    })
                ),
            !helper || helper.shouldUseFallbackButton()
                ? createElement(
                    'button',
                    {
                        type: 'button',
                        className: 'krepling-apple-pay__fallback',
                        style: fallbackStyle,
                        onClick: handleClick,
                    },
                    helper && helper.getFallbackButtonLabel
                        ? helper.getFallbackButtonLabel()
                        : 'Express Checkout'
                )
                : null
        );
    }

    namespace.applePay = {
        getHelper: getApplePayHelper,
        getButtonStyle: getApplePayButtonStyle,
        KreplingExpressContent: KreplingExpressContent,
    };
})(window);
