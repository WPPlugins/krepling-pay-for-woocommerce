(function (window) {
    var namespace = window.KreplingBlockCheckout = window.KreplingBlockCheckout || {};
    var wc = window.wc || {};
    var blocksRegistry = wc.wcBlocksRegistry;
    var wp = window.wp || {};
    var element = wp.element || {};
    var createElement = element.createElement;
    var settings = namespace.settings || {};
    var component = namespace.component || {};
    var applePay = namespace.applePay || {};
    var defaultTitle = namespace.defaultTitle || settings.title || 'Krepling Pay';

    if (
        !blocksRegistry ||
        typeof blocksRegistry.registerPaymentMethod !== 'function' ||
        typeof createElement !== 'function' ||
        typeof component.KreplingContent !== 'function' ||
        typeof component.KreplingEdit !== 'function' ||
        typeof component.KreplingLabel !== 'function'
    ) {
        return;
    }

    namespace.runtime = namespace.runtime || {};

    if (namespace.runtime.blocksRegistered === true) {
        return;
    }

    blocksRegistry.registerPaymentMethod({
        name: 'krepling',
        label: createElement(component.KreplingLabel, null),
        content: createElement(component.KreplingContent, null),
        savedTokenComponent: createElement('div', {
            className: 'krepling-block-saved-token-content',
        }),
        edit: createElement(component.KreplingEdit, null),
        canMakePayment: function () {
            return !!settings.is_available;
        },
        ariaLabel: defaultTitle,
        gatewayId: 'krepling',
        paymentMethodId: 'krepling',
        supports: {
            showSavedCards: true,
            showSaveOption: false,
            features: settings.supports || ['products'],
        },
    });

    if (
        typeof blocksRegistry.registerExpressPaymentMethod === 'function' &&
        typeof applePay.KreplingExpressContent === 'function'
    ) {
        blocksRegistry.registerExpressPaymentMethod({
            name: 'krepling_apple_pay',
            title: 'Apple Pay',
            description: 'Pay securely with Apple Pay.',
            gatewayId: 'krepling',
            paymentMethodId: 'krepling_apple_pay',
            content: createElement(applePay.KreplingExpressContent, null),
            edit: createElement(applePay.KreplingExpressContent, null),
            canMakePayment: function () {
                var helper = applePay.getHelper ? applePay.getHelper() : null;
                var applePayAvailable =
                    typeof settings.apple_pay_available === 'undefined'
                        ? settings.express_checkout_enabled
                        : settings.apple_pay_available;

                return !!(
                    applePayAvailable &&
                    helper &&
                    typeof helper.canMakePayment === 'function' &&
                    helper.canMakePayment()
                );
            },
            supports: {
                features: settings.express_supports || settings.supports || ['products'],
                style: ['height', 'borderRadius'],
            },
        });
    }

    namespace.runtime.blocksRegistered = true;
})(window);
