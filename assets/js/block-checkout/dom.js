(function (window) {
    var namespace = window.KreplingBlockCheckout = window.KreplingBlockCheckout || {};
    var wc = window.wc || {};
    var settingsApi = wc.wcSettings;
    var settings = settingsApi && typeof settingsApi.getSetting === 'function'
        ? settingsApi.getSetting('krepling_data', {})
        : (namespace.settings || {});

    namespace.settings = settings;
    namespace.defaultTitle = settings.title || namespace.defaultTitle || 'Krepling Pay';
    namespace.state = namespace.state || {
        config: settings.config || {},
        blockData: {
            isSelected: false,
            billingAddress: {},
        },
        observerResult: {},
    };
    namespace.runtime = namespace.runtime || {};

    if (typeof namespace.runtime.syncCheckoutReadiness !== 'function') {
        namespace.runtime.syncCheckoutReadiness = function () {
            return {
                isReady: true,
                message: '',
            };
        };
    }

    if (typeof namespace.runtime.setObserverState !== 'function') {
        namespace.runtime.setObserverState = function () {};
    }

    function updateLegacyMirrors() {
        window.kreplingParseData = namespace.state.config || {};
        window.kreplingBlockCheckoutData = namespace.state.blockData || {};
        window.kreplingBlockCheckoutResult = namespace.state.observerResult || {};
    }

    function dispatchConfigReady() {
        if (
            typeof window.dispatchEvent !== 'function' ||
            typeof window.CustomEvent !== 'function'
        ) {
            return;
        }

        window.dispatchEvent(
            new window.CustomEvent('krepling:config-ready', {
                detail: namespace.state.config || {},
            })
        );
    }

    function syncBlockState(props, isSelected) {
        var billingAddress =
            props &&
            props.billing &&
            props.billing.billingAddress
                ? props.billing.billingAddress
                : {};

        namespace.state.config =
            namespace.settings &&
            namespace.settings.config &&
            typeof namespace.settings.config === 'object'
                ? namespace.settings.config
                : {};
        namespace.state.blockData = {
            isSelected: !!isSelected,
            billingAddress: billingAddress,
        };

        updateLegacyMirrors();
        dispatchConfigReady();
    }

    function getDefaultCardLogoMarkup() {
        return '<svg width="32" height="21" viewBox="0 0 32 21" fill="none" xmlns="http://www.w3.org/2000/svg">' +
            '<path d="M0 7H31.56V18.51C31.56 19.8852 30.4452 21 29.07 21H2.49C1.11481 21 0 19.8852 0 18.51V7Z" fill="#BBBBBB"/>' +
            '<path d="M0 2.49C0 1.11481 1.11481 0 2.49 0H29.07C30.4452 0 31.56 1.11481 31.56 2.49V4H0V2.49Z" fill="#BBBBBB"/>' +
            '<line x1="3" y1="17" x2="11.1562" y2="17" stroke="#EFEFEF" stroke-width="2"/>' +
            '<rect x="24" y="14" width="4.53125" height="4.53125" rx="1.5" fill="#EFEFEF"/>' +
            '</svg>';
    }

    function getContentHeight(node) {
        if (!node) {
            return 0;
        }

        return Math.ceil(node.scrollHeight || node.offsetHeight || 0);
    }

    function isElementVisible(node) {
        var style;

        if (!node || !window.getComputedStyle) {
            return false;
        }

        style = window.getComputedStyle(node);

        return style.display !== 'none' && style.visibility !== 'hidden';
    }

    function getDigitsOnly(value) {
        return String(value || '').replace(/\D/g, '');
    }

    function getTrimmedValue(root, selector) {
        var field = root ? root.querySelector(selector) : null;

        return field ? String(field.value || '').trim() : '';
    }

    function getKreplingPlaceOrderButton() {
        var selectors = [
            'button.wc-block-components-checkout-place-order-button',
            '.wc-block-components-checkout-place-order-button',
            '.wc-block-checkout__actions_row button[type="submit"]',
        ];
        var button = null;
        var index;

        if (!window.document || typeof window.document.querySelector !== 'function') {
            return null;
        }

        for (index = 0; index < selectors.length; index++) {
            button = window.document.querySelector(selectors[index]);

            if (button) {
                return button;
            }
        }

        return null;
    }

    function updatePlaceOrderButtonState(root, readiness) {
        var button = getKreplingPlaceOrderButton();
        var shouldManage =
            !!button &&
            !!root &&
            isElementVisible(root) &&
            !!readiness;

        if (!button) {
            return;
        }

        if (!shouldManage) {
            if (button.dataset && button.dataset.kreplingDisabled === 'true') {
                delete button.dataset.kreplingDisabled;
                button.removeAttribute('aria-disabled');

                if (
                    !button.hasAttribute('aria-busy') &&
                    !button.classList.contains('is-busy')
                ) {
                    button.disabled = false;
                }
            }

            return;
        }

        if (readiness.isReady) {
            if (button.dataset && button.dataset.kreplingDisabled === 'true') {
                delete button.dataset.kreplingDisabled;
                button.removeAttribute('aria-disabled');

                if (
                    !button.hasAttribute('aria-busy') &&
                    !button.classList.contains('is-busy')
                ) {
                    button.disabled = false;
                }
            }

            return;
        }

        button.disabled = true;
        button.setAttribute('aria-disabled', 'true');

        if (button.dataset) {
            button.dataset.kreplingDisabled = 'true';
        }
    }

    function createRafScheduler(callback) {
        var frameId = null;
        var timeoutId = null;
        var schedule = function () {
            if (frameId !== null || timeoutId !== null) {
                return;
            }

            if (typeof window.requestAnimationFrame === 'function') {
                frameId = window.requestAnimationFrame(function () {
                    frameId = null;
                    callback();
                });
                return;
            }

            timeoutId = window.setTimeout(function () {
                timeoutId = null;
                callback();
            }, 16);
        };

        schedule.cancel = function () {
            if (frameId !== null && typeof window.cancelAnimationFrame === 'function') {
                window.cancelAnimationFrame(frameId);
                frameId = null;
            }

            if (timeoutId !== null) {
                window.clearTimeout(timeoutId);
                timeoutId = null;
            }
        };

        return schedule;
    }

    namespace.updateLegacyMirrors = updateLegacyMirrors;
    namespace.dispatchConfigReady = dispatchConfigReady;
    namespace.syncBlockState = syncBlockState;
    namespace.getDefaultCardLogoMarkup = getDefaultCardLogoMarkup;
    namespace.getContentHeight = getContentHeight;
    namespace.isElementVisible = isElementVisible;
    namespace.getDigitsOnly = getDigitsOnly;
    namespace.getTrimmedValue = getTrimmedValue;
    namespace.getKreplingPlaceOrderButton = getKreplingPlaceOrderButton;
    namespace.updatePlaceOrderButtonState = updatePlaceOrderButtonState;
    namespace.createRafScheduler = createRafScheduler;

    updateLegacyMirrors();
})(window);
