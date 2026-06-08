<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to this include file.

$viewModel = is_array($viewModel ?? null) ? $viewModel : [];
$auth = isset($viewModel['auth']) && is_array($viewModel['auth']) ? $viewModel['auth'] : [];
$branding = isset($viewModel['branding']) && is_array($viewModel['branding']) ? $viewModel['branding'] : [];
$orderSummary = isset($viewModel['order_summary']) && is_array($viewModel['order_summary']) ? $viewModel['order_summary'] : [];
$checkout = isset($viewModel['checkout']) && is_array($viewModel['checkout']) ? $viewModel['checkout'] : [];
$theme = isset($viewModel['theme']) && is_array($viewModel['theme']) ? $viewModel['theme'] : [];
$flags = isset($viewModel['flags']) && is_array($viewModel['flags']) ? $viewModel['flags'] : [];
$savedPaymentMethods = isset($viewModel['saved_payment_methods']) && is_array($viewModel['saved_payment_methods'])
    ? $viewModel['saved_payment_methods']
    : [];
$savedAddresses = isset($viewModel['saved_addresses']) && is_array($viewModel['saved_addresses'])
    ? $viewModel['saved_addresses']
    : [];
$account = isset($viewModel['account']) && is_array($viewModel['account'])
    ? $viewModel['account']
    : [];
$wallet = isset($viewModel['wallet']) && is_array($viewModel['wallet'])
    ? $viewModel['wallet']
    : [];
$contact = isset($viewModel['contact']) && is_array($viewModel['contact'])
    ? $viewModel['contact']
    : [];
$manualAddress = isset($viewModel['manual_address']) && is_array($viewModel['manual_address'])
    ? $viewModel['manual_address']
    : [];
$countryOptions = isset($viewModel['country_options']) && is_array($viewModel['country_options'])
    ? $viewModel['country_options']
    : [];
$hasSavedPaymentMethods = !empty($savedPaymentMethods);
$hasSavedAddresses = !empty($savedAddresses);
$canUseHostedFields = !empty($flags['hosted_fields_enabled']);
$defaultAddressId = isset($checkout['default_address_id']) ? absint($checkout['default_address_id']) : 0;
$manualShipping = isset($manualAddress['shipping']) && is_array($manualAddress['shipping'])
    ? $manualAddress['shipping']
    : [];
$manualBilling = isset($manualAddress['billing']) && is_array($manualAddress['billing'])
    ? $manualAddress['billing']
    : [];
$sameBillingShipping = !array_key_exists('same_billing_shipping', $manualAddress) || !empty($manualAddress['same_billing_shipping']);
$currencyOptions = isset($orderSummary['currency_options']) && is_array($orderSummary['currency_options'])
    ? $orderSummary['currency_options']
    : [];
$summaryDiscount = isset($orderSummary['discount']) ? (float) $orderSummary['discount'] : 0.0;
$summaryShipping = isset($orderSummary['shipping']) ? (float) $orderSummary['shipping'] : 0.0;
$summaryTax = isset($orderSummary['tax']) ? (float) $orderSummary['tax'] : 0.0;
$canChangeCurrency = !empty($orderSummary['can_change_currency']);
$showAddressSection = !isset($checkout['show_address_section']) || !empty($checkout['show_address_section']);
$usesStandardCheckout = !empty($checkout['uses_standard_checkout']);
$rememberedAuthEmail = isset($auth['remembered_email'])
    ? sanitize_email((string) $auth['remembered_email'])
    : '';
$isAuthenticated = !empty($auth['is_authenticated']);
$hasAuthenticatedHeader = !empty($auth['is_authenticated']) && !empty($auth['login_email']);
$hasSettingsSurface = $isAuthenticated && !empty($wallet);
$guestFullName = trim(implode(' ', array_filter([
    (string) ($contact['first_name'] ?? ''),
    (string) ($contact['last_name'] ?? ''),
])));
$guestCompany = isset($contact['company']) ? trim((string) $contact['company']) : '';
$guestSavePaymentEnabled = $rememberedAuthEmail !== '';
$renderCurrencyDropdown = static function ($instanceKey) use ($canChangeCurrency, $currencyOptions, $orderSummary) {
    if (!$canChangeCurrency || empty($currencyOptions)) {
        return;
    }

    $instanceKey = sanitize_key((string) $instanceKey);
    $selectId = 'kp-summary-currency-' . $instanceKey;
    $menuId = 'kp-summary-currency-menu-' . $instanceKey;
    $selectedDisplayLabel = (string) ($orderSummary['currency_display_label'] ?? $orderSummary['currency_label'] ?? '');
    $selectedCurrency = strtoupper((string) ($orderSummary['currency'] ?? ''));
    $selectedSymbol = (string) ($orderSummary['currency_symbol'] ?? '');
    $optionCount = count($currencyOptions);
    ?>
    <div class="kp-legacy-checkout__currency-control" data-kp-summary-currency-control>
        <button
            type="button"
            class="kp-legacy-checkout__currency-toggle"
            data-kp-summary-currency-toggle
            aria-haspopup="listbox"
            aria-expanded="false"
            aria-controls="<?php echo esc_attr($menuId); ?>"
        >
            <span
                class="kp-legacy-checkout__currency-display"
                data-kp-summary-currency-display
            >
                <?php echo esc_html($selectedDisplayLabel); ?>
            </span>
            <span class="kp-legacy-checkout__currency-arrow" aria-hidden="true"></span>
        </button>
        <div
            id="<?php echo esc_attr($menuId); ?>"
            class="kp-legacy-checkout__currency-menu"
            data-kp-summary-currency-menu
            hidden
        >
            <input
                type="text"
                class="kp-legacy-checkout__currency-search"
                data-kp-summary-currency-search
                placeholder="<?php esc_attr_e('Search...', 'krepling-pay-for-woocommerce'); ?>"
                autocomplete="off"
            >
            <div class="kp-legacy-checkout__currency-star" aria-hidden="true">
                <span class="kp-legacy-checkout__currency-star-icon">★</span>
            </div>
            <ul class="kp-legacy-checkout__currency-list" role="listbox" aria-label="<?php esc_attr_e('Currency options', 'krepling-pay-for-woocommerce'); ?>">
                <?php foreach ($currencyOptions as $index => $currencyOption) : ?>
                    <?php
                    $optionName = strtoupper((string) ($currencyOption['currency_name'] ?? ''));
                    $optionSymbol = (string) ($currencyOption['symbol'] ?? '');
                    $optionLabel = (string) ($currencyOption['label'] ?? '');
                    $optionDisplayLabel = (string) ($currencyOption['display_label'] ?? $optionLabel);
                    $isSelectedCurrency = $selectedCurrency === $optionName && $selectedSymbol === $optionSymbol;
                    ?>
                    <li class="kp-legacy-checkout__currency-item">
                        <button
                            type="button"
                            class="kp-legacy-checkout__currency-option<?php echo $isSelectedCurrency ? ' is-active' : ''; ?>"
                            data-kp-summary-currency-option
                            data-kp-currency-value="<?php echo esc_attr($optionName); ?>"
                            data-kp-currency-symbol="<?php echo esc_attr($optionSymbol); ?>"
                            data-kp-currency-display="<?php echo esc_attr($optionDisplayLabel); ?>"
                            aria-selected="<?php echo $isSelectedCurrency ? 'true' : 'false'; ?>"
                        >
                            <?php echo esc_html($optionLabel); ?>
                        </button>
                    </li>
                    <?php if ($index === 0 && $optionCount > 1) : ?>
                        <li class="kp-legacy-checkout__currency-divider" data-kp-summary-currency-divider><?php esc_html_e('A-Z', 'krepling-pay-for-woocommerce'); ?></li>
                    <?php endif; ?>
                <?php endforeach; ?>
            </ul>
        </div>
        <select
            id="<?php echo esc_attr($selectId); ?>"
            class="kp-legacy-checkout__currency-select"
            data-kp-summary-currency
            tabindex="-1"
            aria-hidden="true"
        >
            <?php foreach ($currencyOptions as $currencyOption) : ?>
                <?php
                $optionName = strtoupper((string) ($currencyOption['currency_name'] ?? ''));
                $optionSymbol = (string) ($currencyOption['symbol'] ?? '');
                $optionLabel = (string) ($currencyOption['label'] ?? '');
                $optionDisplayLabel = (string) ($currencyOption['display_label'] ?? $optionLabel);
                $isSelectedCurrency = $selectedCurrency === $optionName && $selectedSymbol === $optionSymbol;
                ?>
                <option
                    value="<?php echo esc_attr($optionName); ?>"
                    data-kp-currency-symbol="<?php echo esc_attr($optionSymbol); ?>"
                    data-kp-currency-display="<?php echo esc_attr($optionDisplayLabel); ?>"
                    <?php selected($isSelectedCurrency, true); ?>
                >
                    <?php echo esc_html($optionLabel); ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <?php
};
?>
<div
    class="kp-legacy-checkout<?php echo $isAuthenticated ? '' : ' kp-legacy-checkout--guest'; ?>"
    data-kp-active-view="checkout"
    data-kp-settings-page="home"
    style="
        --kp-button-color: <?php echo esc_attr($theme['button_color'] ?? '#9117f2'); ?>;
        --kp-surface-color: <?php echo esc_attr($theme['background_color'] ?? '#ffffff'); ?>;
        --kp-text-color: <?php echo esc_attr($theme['text_color'] ?? '#161616'); ?>;
        --kp-input-color: <?php echo esc_attr($theme['input_color'] ?? '#f5f5f5'); ?>;
    "
>
    <div class="kp-legacy-checkout__shell">
        <div class="kp-legacy-checkout__view kp-legacy-checkout__view--checkout<?php echo $isAuthenticated ? '' : ' kp-legacy-checkout__view--guest'; ?>" data-kp-checkout-view>
        <header class="kp-legacy-checkout__header<?php echo $hasAuthenticatedHeader ? ' kp-legacy-checkout__header--authenticated' : ''; ?>">
            <?php if ($hasAuthenticatedHeader) : ?>
                <div class="kp-legacy-checkout__logo-row">
                    <?php if (!empty($branding['logo_url'])) : ?>
                        <img
                            class="kp-legacy-checkout__brand-mark"
                            src="<?php echo esc_url($branding['logo_url']); ?>"
                            alt="<?php echo esc_attr($branding['title'] ?? __('Krepling Pay', 'krepling-pay-for-woocommerce')); ?>"
                        >
                    <?php endif; ?>
                </div>

                <div class="kp-legacy-checkout__header-main">
                    <div class="kp-legacy-checkout__header-copy">
                        <h2 class="kp-legacy-checkout__title"><?php esc_html_e('Checkout', 'krepling-pay-for-woocommerce'); ?></h2>
                        <div class="kp-legacy-checkout__signed-in-group">
                            <p class="kp-legacy-checkout__signed-in">
                                <?php echo esc_html($auth['login_email']); ?>
                            </p>
                            <?php if ($hasSettingsSurface) : ?>
                                <span class="kp-legacy-checkout__signed-in-separator" aria-hidden="true">|</span>
                                <button type="button" class="kp-legacy-checkout__header-link" data-kp-open-settings>
                                    <?php esc_html_e('Settings', 'krepling-pay-for-woocommerce'); ?>
                                </button>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="kp-legacy-checkout__header-side">
                        <?php if ($canChangeCurrency && !empty($currencyOptions)) : ?>
                            <?php $renderCurrencyDropdown('auth'); ?>
                        <?php endif; ?>
                    </div>
                </div>
            <?php else : ?>
                <div class="kp-legacy-checkout__brand">
                    <?php if (!empty($branding['logo_url'])) : ?>
                        <img
                            class="kp-legacy-checkout__brand-mark"
                            src="<?php echo esc_url($branding['logo_url']); ?>"
                            alt="<?php echo esc_attr($branding['title'] ?? __('Krepling Pay', 'krepling-pay-for-woocommerce')); ?>"
                        >
                    <?php endif; ?>
                    <div>
                        <p class="kp-legacy-checkout__eyebrow"><?php esc_html_e('Krepling Pay', 'krepling-pay-for-woocommerce'); ?></p>
                        <h2 class="kp-legacy-checkout__title"><?php esc_html_e('Checkout', 'krepling-pay-for-woocommerce'); ?></h2>
                    </div>
                </div>

                <div class="kp-legacy-checkout__header-side">
                    <?php if ($canChangeCurrency && !empty($currencyOptions)) : ?>
                        <?php $renderCurrencyDropdown('guest'); ?>
                    <?php endif; ?>
                </div>
            <?php endif; ?>
        </header>

        <?php if (!empty($checkout['is_pay_page'])) : ?>
            <div class="kp-legacy-checkout__notice">
                <strong>
                    <?php
                    echo !empty($checkout['is_subscription_change_payment'])
                        ? esc_html__('Subscription payment update', 'krepling-pay-for-woocommerce')
                        : esc_html__('Order payment page', 'krepling-pay-for-woocommerce');
                    ?>
                </strong>
                <p>
                    <?php
                    echo !empty($checkout['is_subscription_change_payment'])
                        ? esc_html__('Secure payment details are being prepared here before WooCommerce completes the subscription payment-method update.', 'krepling-pay-for-woocommerce')
                        : esc_html__('Secure payment details are being prepared here before WooCommerce completes payment for this existing order.', 'krepling-pay-for-woocommerce');
                    ?>
                </p>
            </div>
        <?php endif; ?>

        <div class="kp-legacy-checkout__grid">
            <section class="kp-legacy-checkout__section kp-legacy-checkout__section--summary" aria-label="<?php esc_attr_e('Order summary', 'krepling-pay-for-woocommerce'); ?>" data-kp-summary-expanded="false">
                <div
                    class="kp-legacy-checkout__section-head"
                    data-kp-summary-toggle
                    role="button"
                    tabindex="0"
                    aria-controls="kp-order-summary-panel"
                    aria-expanded="false"
                >
                    <div class="kp-legacy-checkout__summary-head-main">
                        <span class="kp-legacy-checkout__summary-bag" aria-hidden="true">
                            <svg width="21" height="24" viewBox="0 0 21 24" fill="none" xmlns="http://www.w3.org/2000/svg">
                                <path d="M20.3632 22.546L19.6333 0.660004C19.6276 0.482966 19.5532 0.315105 19.4259 0.191925C19.2986 0.0687454 19.1284 -9.20898e-05 18.9513 9.24636e-08H1.4133C1.23617 -9.20898e-05 1.06585 0.0687454 0.938565 0.191925C0.81128 0.315105 0.737004 0.482966 0.73129 0.660004L0.000210958 22.582C-0.00205554 22.673 0.013963 22.7636 0.047208 22.8484C0.0804531 22.9331 0.130271 23.0104 0.193814 23.0756C0.257358 23.1408 0.333326 23.1927 0.417203 23.2281C0.50108 23.2636 0.591161 23.2819 0.682218 23.282H19.6822C19.8631 23.282 20.0366 23.2101 20.1645 23.0822C20.2924 22.9543 20.3642 22.7809 20.3642 22.6C20.3652 22.585 20.3642 22.566 20.3632 22.546ZM1.3873 21.923L2.07321 1.36401H18.2933L18.9782 21.923H1.3873Z" fill="currentColor"/>
                                <path d="M14.5671 4.38478C14.4775 4.38465 14.3888 4.40217 14.3059 4.43638C14.223 4.4706 14.1477 4.52084 14.0842 4.58418C14.0208 4.64752 13.9705 4.72274 13.9362 4.80555C13.9018 4.88836 13.8842 4.97711 13.8842 5.06675C13.8842 6.04805 13.4943 6.98917 12.8004 7.68306C12.1065 8.37694 11.1655 8.76677 10.1842 8.76677C9.2029 8.76677 8.26176 8.37694 7.56787 7.68306C6.87399 6.98917 6.48413 6.04805 6.48413 5.06675C6.47737 4.89026 6.40252 4.72326 6.27527 4.60078C6.14801 4.4783 5.97825 4.40989 5.80164 4.40989C5.62502 4.40989 5.45526 4.4783 5.328 4.60078C5.20075 4.72326 5.1259 4.89026 5.11914 5.06675C5.11914 6.41061 5.65302 7.69942 6.60327 8.64967C7.55352 9.59992 8.84231 10.1338 10.1862 10.1338C11.53 10.1338 12.8188 9.59992 13.769 8.64967C14.7193 7.69942 15.2532 6.41061 15.2532 5.06675C15.2532 4.97685 15.2355 4.88786 15.2009 4.80485C15.1664 4.72185 15.1158 4.64649 15.052 4.58311C14.9882 4.51973 14.9126 4.46957 14.8293 4.43553C14.7461 4.40149 14.657 4.38425 14.5671 4.38478Z" fill="currentColor"/>
                            </svg>
                        </span>
                        <p class="kp-legacy-checkout__total">
                            <span><?php esc_html_e('Total:', 'krepling-pay-for-woocommerce'); ?></span>
                            <strong>
                                <span data-kp-summary-total-currency><?php echo esc_html((string) ($orderSummary['currency_symbol'] ?? '$')); ?></span>
                                <span data-kp-summary-total-value><?php echo esc_html((string) ($orderSummary['total'] ?? '0.00')); ?></span>
                            </strong>
                        </p>
                    </div>
                    <div class="kp-legacy-checkout__summary-meta">
                        <p class="kp-legacy-checkout__total">
                            <span class="screen-reader-text"><?php esc_html_e('Toggle order summary', 'krepling-pay-for-woocommerce'); ?></span>
                        </p>
                    </div>
                </div>

                <p class="kp-legacy-checkout__status" data-kp-summary-status hidden></p>
                <p class="kp-legacy-checkout__error" data-kp-summary-error hidden></p>

                <div id="kp-order-summary-panel" class="kp-legacy-checkout__summary-panel" data-kp-summary-panel>
                    <h3 id="kp-order-summary-title" class="kp-legacy-checkout__summary-panel-title"><?php esc_html_e('Order Summary', 'krepling-pay-for-woocommerce'); ?></h3>
                    <?php if (!empty($orderSummary['items']) && is_array($orderSummary['items'])) : ?>
                        <ul class="kp-legacy-checkout__summary-list">
                            <?php foreach ($orderSummary['items'] as $index => $item) : ?>
                                <li class="kp-legacy-checkout__summary-item">
                                    <div class="kp-legacy-checkout__summary-thumb">
                                        <?php echo wp_kses_post((string) ($item['image_html'] ?? '')); ?>
                                    </div>
                                    <div class="kp-legacy-checkout__summary-copy">
                                        <span class="kp-legacy-checkout__summary-name"><?php echo esc_html($item['name'] ?? ''); ?></span>
                                        <span class="kp-legacy-checkout__summary-unit-price">
                                            <?php esc_html_e('Price:', 'krepling-pay-for-woocommerce'); ?>
                                            <strong>
                                                <span data-kp-summary-item-currency="<?php echo esc_attr((string) $index); ?>"><?php echo esc_html((string) ($orderSummary['currency_symbol'] ?? '$')); ?></span>
                                                <span data-kp-summary-item-unit="<?php echo esc_attr((string) $index); ?>"><?php echo esc_html((string) ($item['unit_price'] ?? '0.00')); ?></span>
                                            </strong>
                                        </span>
                                    </div>
                                    <div class="kp-legacy-checkout__summary-qty-wrap">
                                        <span class="kp-legacy-checkout__summary-qty-pill"><?php echo esc_html((string) ($item['quantity'] ?? 0)); ?></span>
                                    </div>
                                    <strong class="kp-legacy-checkout__summary-line-total">
                                        <span data-kp-summary-item-currency="<?php echo esc_attr((string) $index); ?>"><?php echo esc_html((string) ($orderSummary['currency_symbol'] ?? '$')); ?></span>
                                        <span data-kp-summary-item-total="<?php echo esc_attr((string) $index); ?>"><?php echo esc_html((string) ($item['line_total'] ?? '0.00')); ?></span>
                                    </strong>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php else : ?>
                        <p class="kp-legacy-checkout__muted"><?php esc_html_e('Your cart summary will appear here.', 'krepling-pay-for-woocommerce'); ?></p>
                    <?php endif; ?>

                    <dl class="kp-legacy-checkout__summary-totals" data-kp-summary-totals>
                        <div class="kp-legacy-checkout__summary-total-row">
                            <dt><?php esc_html_e('Subtotal', 'krepling-pay-for-woocommerce'); ?></dt>
                            <dd>
                                <span data-kp-summary-row-currency="subtotal"><?php echo esc_html((string) ($orderSummary['currency_symbol'] ?? '$')); ?></span>
                                <span data-kp-summary-row-value="subtotal"><?php echo esc_html((string) ($orderSummary['subtotal'] ?? '0.00')); ?></span>
                            </dd>
                        </div>
                        <?php if ($summaryDiscount > 0) : ?>
                            <div class="kp-legacy-checkout__summary-total-row">
                                <dt><?php esc_html_e('Discount', 'krepling-pay-for-woocommerce'); ?></dt>
                                <dd>
                                    <span data-kp-summary-row-currency="discount"><?php echo esc_html((string) ($orderSummary['currency_symbol'] ?? '$')); ?></span>
                                    <span data-kp-summary-row-value="discount"><?php echo esc_html((string) ($orderSummary['discount'] ?? '0.00')); ?></span>
                                </dd>
                            </div>
                        <?php endif; ?>
                        <?php if ($summaryShipping > 0) : ?>
                            <div class="kp-legacy-checkout__summary-total-row">
                                <dt><?php esc_html_e('Shipping', 'krepling-pay-for-woocommerce'); ?></dt>
                                <dd>
                                    <span data-kp-summary-row-currency="shipping"><?php echo esc_html((string) ($orderSummary['currency_symbol'] ?? '$')); ?></span>
                                    <span data-kp-summary-row-value="shipping"><?php echo esc_html((string) ($orderSummary['shipping'] ?? '0.00')); ?></span>
                                </dd>
                            </div>
                        <?php endif; ?>
                        <?php if ($summaryTax > 0) : ?>
                            <div class="kp-legacy-checkout__summary-total-row">
                                <dt><?php esc_html_e('Tax', 'krepling-pay-for-woocommerce'); ?></dt>
                                <dd>
                                    <span data-kp-summary-row-currency="tax"><?php echo esc_html((string) ($orderSummary['currency_symbol'] ?? '$')); ?></span>
                                    <span data-kp-summary-row-value="tax"><?php echo esc_html((string) ($orderSummary['tax'] ?? '0.00')); ?></span>
                                </dd>
                            </div>
                        <?php endif; ?>
                        <div class="kp-legacy-checkout__summary-total-row kp-legacy-checkout__summary-total-row--grand">
                            <dt><?php esc_html_e('Total', 'krepling-pay-for-woocommerce'); ?></dt>
                            <dd>
                                <span data-kp-summary-row-currency="total"><?php echo esc_html((string) ($orderSummary['currency_symbol'] ?? '$')); ?></span>
                                <span data-kp-summary-row-value="total"><?php echo esc_html((string) ($orderSummary['total'] ?? '0.00')); ?></span>
                            </dd>
                        </div>
                    </dl>
                </div>
            </section>

            <div class="kp-legacy-checkout__main">
                <section class="kp-legacy-checkout__section kp-legacy-checkout__section--auth" data-kp-auth-root<?php echo $isAuthenticated ? ' hidden' : ''; ?>>
                    <div class="kp-legacy-checkout__section-head">
                        <div>
                            <h3><?php esc_html_e('Email or phone verification', 'krepling-pay-for-woocommerce'); ?></h3>
                            <p class="kp-legacy-checkout__muted">
                                <?php esc_html_e('Verify your email address or phone number before continuing to contact details, address, and payment.', 'krepling-pay-for-woocommerce'); ?>
                            </p>
                        </div>
                        <span class="kp-legacy-checkout__badge"><?php esc_html_e('Verify', 'krepling-pay-for-woocommerce'); ?></span>
                    </div>

                    <?php if (!empty($auth['is_authenticated'])) : ?>
                        <div class="kp-legacy-checkout__notice">
                            <strong><?php esc_html_e('Authenticated session detected.', 'krepling-pay-for-woocommerce'); ?></strong>
                            <p>
                                <?php
                                echo $hasSavedPaymentMethods
                                    ? esc_html__('Saved payment methods, address-book controls, and account settings are available below.', 'krepling-pay-for-woocommerce')
                                    : esc_html__('No saved cards were found for this session yet. You can continue with a new card and still manage addresses and account settings below.', 'krepling-pay-for-woocommerce');
                                ?>
                            </p>
                        </div>
                    <?php else : ?>
                        <div class="kp-legacy-checkout__auth-panel krepling-smart-verification-flow" id="smartIdentifierFlow" data-kp-auth-verify-panel>
                            <div class="kp-legacy-checkout__field">
                                <label for="smartIdentifierInput"><?php esc_html_e('Email or Phone Number', 'krepling-pay-for-woocommerce'); ?></label>
                                <div class="kp-legacy-checkout__smart-group krepling-smart-identifier-group" id="smartIdentifierGroup">
                                    <input
                                        id="smartIdentifierInput"
                                        type="text"
                                        class="kp-legacy-checkout__input"
                                        autocomplete="off"
                                        inputmode="text"
                                        placeholder="<?php esc_attr_e('e.g. john.doe@example.com', 'krepling-pay-for-woocommerce'); ?>"
                                        aria-describedby="smartIdentifierStatus smartIdentifierError"
                                        data-kp-identifier-input
                                    >
                                    <button type="button" class="kp-legacy-checkout__smart-clear" id="smartIdentifierClear" aria-label="<?php esc_attr_e('Clear email or phone number', 'krepling-pay-for-woocommerce'); ?>">
                                        <span aria-hidden="true">&times;</span>
                                    </button>
                                    <img
                                        src="<?php echo esc_url(KREPLING_PLUGIN_URL . 'assets/images/emailotploader.gif'); ?>"
                                        class="kp-legacy-checkout__smart-loader smart_identifier_loader"
                                        id="smartIdentifierLoader"
                                        alt=""
                                        hidden
                                    >
                                </div>
                                <span class="kp-legacy-checkout__smart-status" id="smartIdentifierStatus" data-kp-identifier-status hidden></span>
                            </div>

                            <p class="kp-legacy-checkout__muted" data-kp-identifier-hint>
                                <?php esc_html_e('For phone verification, use the full number with country code. Returning shoppers can switch to a password sign-in below.', 'krepling-pay-for-woocommerce'); ?>
                            </p>
                            <p class="kp-legacy-checkout__error" id="smartIdentifierError" data-kp-identifier-error hidden></p>
                            <input type="hidden" id="smartIdentifierType" value="">
                            <input type="hidden" id="smartIdentifierNormalized" value="">
                            <input type="hidden" id="smartIdentifierCountry" value="">
                            <input type="hidden" id="smartIdentifierDialCode" value="">

                            <div class="kp-legacy-checkout__actions">
                                <button type="button" class="kp-legacy-checkout__button" id="smartIdentifierRequestOtpButton" data-kp-identifier-submit>
                                    <?php esc_html_e('Continue', 'krepling-pay-for-woocommerce'); ?>
                                </button>
                                <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-auth-show-login>
                                    <?php esc_html_e('Sign in with password', 'krepling-pay-for-woocommerce'); ?>
                                </button>
                            </div>

                            <div class="kp-legacy-checkout__otp" id="stepThirdId" data-kp-otp-panel hidden>
                                <div class="kp-legacy-checkout__otp-panels" id="smartOtpPanels">
                                    <div class="kp-legacy-checkout__otp-entry-panel" id="smartOtpEntryPanel">
                                        <div class="kp-legacy-checkout__otp-copy-block" id="SMSArea">
                                            <h4 class="kp-legacy-checkout__otp-heading" id="smartOtpHeading"><?php esc_html_e('Use your saved information.', 'krepling-pay-for-woocommerce'); ?></h4>
                                            <p class="kp-legacy-checkout__otp-copy" id="smartOtpCopy"><?php esc_html_e('We sent a 6-digit code to verify this checkout.', 'krepling-pay-for-woocommerce'); ?></p>
                                            <p class="kp-legacy-checkout__otp-note" id="smartOtpChannelNote" hidden></p>
                                        </div>

                                        <div class="kp-legacy-checkout__otp-shell" id="smartOtpShell">
                                            <input
                                                id="smartIdentifierOtpInput"
                                                type="text"
                                                class="kp-legacy-checkout__otp-input"
                                                inputmode="numeric"
                                                pattern="[0-9]*"
                                                maxlength="6"
                                                autocomplete="one-time-code"
                                                aria-label="<?php esc_attr_e('6-digit verification code', 'krepling-pay-for-woocommerce'); ?>"
                                                data-kp-otp-input
                                            >
                                            <div class="kp-legacy-checkout__otp-boxes" aria-hidden="true">
                                                <span class="kp-legacy-checkout__otp-box" data-otp-index="0"></span>
                                                <span class="kp-legacy-checkout__otp-box" data-otp-index="1"></span>
                                                <span class="kp-legacy-checkout__otp-box" data-otp-index="2"></span>
                                                <span class="kp-legacy-checkout__otp-box" data-otp-index="3"></span>
                                                <span class="kp-legacy-checkout__otp-box" data-otp-index="4"></span>
                                                <span class="kp-legacy-checkout__otp-box" data-otp-index="5"></span>
                                            </div>
                                        </div>

                                        <p class="kp-legacy-checkout__error" id="verifySignupOtpError" data-kp-otp-error hidden></p>

                                        <div class="kp-legacy-checkout__otp-support" id="sendEmailForVerificationId">
                                            <span class="kp-legacy-checkout__otp-resend sms_content">
                                                <span><?php esc_html_e("Didn't receive the code?", 'krepling-pay-for-woocommerce'); ?></span>
                                                <a href="#" class="kp-legacy-checkout__otp-link" id="sendSmsOtpAgain" data-kp-otp-resend><?php esc_html_e('Send again', 'krepling-pay-for-woocommerce'); ?></a>
                                            </span>
                                            <span class="kp-legacy-checkout__otp-countdown countdown"></span>
                                            <div class="kp-legacy-checkout__otp-switch" id="smartOtpSwitchChannelCta" hidden>
                                                <a href="#" class="kp-legacy-checkout__otp-link" id="smartOtpSwitchChannelLink" data-requested-channel=""><?php esc_html_e('Send code via SMS instead', 'krepling-pay-for-woocommerce'); ?></a>
                                            </div>
                                            <div class="kp-legacy-checkout__otp-recovery" id="smartOtpRecoveryCta" hidden>
                                                <a href="#" class="kp-legacy-checkout__otp-link" id="smartOtpRecoveryLink"><?php esc_html_e("Can't access this code?", 'krepling-pay-for-woocommerce'); ?></a>
                                            </div>
                                            <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__recovery-continue kp-legacy-checkout__otp-guest-continue" id="smartOtpContinueGuest"><?php esc_html_e('Continue without Sign in', 'krepling-pay-for-woocommerce'); ?></button>
                                        </div>
                                    </div>

                                    <div class="kp-legacy-checkout__recovery-panel" id="smartRecoveryPanel" hidden>
                                        <h4><?php esc_html_e('Account recovery', 'krepling-pay-for-woocommerce'); ?></h4>
                                        <p class="kp-legacy-checkout__recovery-copy" id="smartRecoveryPanelCopy"><?php esc_html_e("Need help verifying your identity? Contact support to continue with your checkout.", 'krepling-pay-for-woocommerce'); ?></p>

                                        <div class="kp-legacy-checkout__recovery-options">
                                            <button type="button" class="kp-legacy-checkout__recovery-option" id="smartRecoveryOptionAlternate" data-recovery-option="alternate_channel" hidden>
                                                <span class="kp-legacy-checkout__recovery-option-icon kp-legacy-checkout__recovery-option-icon--alternate" id="smartRecoveryAlternateIcon" aria-hidden="true">
                                                    <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false">
                                                        <path d="M3 6.75C3 5.7835 3.7835 5 4.75 5H19.25C20.2165 5 21 5.7835 21 6.75V17.25C21 18.2165 20.2165 19 19.25 19H4.75C3.7835 19 3 18.2165 3 17.25V6.75Z" stroke="currentColor" stroke-width="1.75" stroke-linejoin="round"/>
                                                        <path d="M4.5 7L12 13L19.5 7" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                                                    </svg>
                                                </span>
                                                <span class="kp-legacy-checkout__recovery-option-copy">
                                                    <span class="kp-legacy-checkout__recovery-option-title" id="smartRecoveryAlternateTitle"><?php esc_html_e('Send code to email', 'krepling-pay-for-woocommerce'); ?></span>
                                                    <span class="kp-legacy-checkout__recovery-option-subtitle" id="smartRecoveryAlternateCopy"><?php esc_html_e('Use your other verified channel', 'krepling-pay-for-woocommerce'); ?></span>
                                                </span>
                                                <span class="kp-legacy-checkout__recovery-option-radio" aria-hidden="true"></span>
                                            </button>
                                            <button type="button" class="kp-legacy-checkout__recovery-option is-selected" id="smartRecoveryOptionSupport" data-recovery-option="contact_support">
                                                <span class="kp-legacy-checkout__recovery-option-icon kp-legacy-checkout__recovery-option-icon--support" aria-hidden="true">
                                                    <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false">
                                                        <path d="M5 12C5 8.13401 8.13401 5 12 5C15.866 5 19 8.13401 19 12V16.25C19 17.2165 18.2165 18 17.25 18H16V13.75C16 12.7835 16.7835 12 17.75 12H19" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                                                        <path d="M5 12V16.25C5 17.2165 5.7835 18 6.75 18H8V13.75C8 12.7835 7.2165 12 6.25 12H5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round"/>
                                                        <path d="M15.5 18V18.5C15.5 19.8807 14.3807 21 13 21H11.5" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>
                                                        <path d="M10.5 20.75H13" stroke="currentColor" stroke-width="1.75" stroke-linecap="round"/>
                                                    </svg>
                                                </span>
                                                <span class="kp-legacy-checkout__recovery-option-copy">
                                                    <span class="kp-legacy-checkout__recovery-option-title" id="smartRecoveryPrimaryTitle"><?php esc_html_e('Contact support', 'krepling-pay-for-woocommerce'); ?></span>
                                                    <span class="kp-legacy-checkout__recovery-option-subtitle" id="smartRecoveryPrimaryCopy"><?php esc_html_e('Connect with our security experts', 'krepling-pay-for-woocommerce'); ?></span>
                                                </span>
                                                <span class="kp-legacy-checkout__recovery-option-radio" aria-hidden="true"></span>
                                            </button>
                                        </div>

                                        <div class="kp-legacy-checkout__recovery-actions">
                                            <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__recovery-continue" id="smartRecoveryContinue"><?php esc_html_e('Open support', 'krepling-pay-for-woocommerce'); ?></button>
                                            <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary kp-legacy-checkout__recovery-back" id="smartRecoveryBack"><?php esc_html_e('Back', 'krepling-pay-for-woocommerce'); ?></button>
                                        </div>
                                    </div>
                                </div>
                            </div>

                            <div class="kp-legacy-checkout__verified" id="otpVerifiedPanel" data-kp-verified-panel hidden>
                                <strong class="kp-legacy-checkout__verified-title"><?php esc_html_e('Verification complete.', 'krepling-pay-for-woocommerce'); ?></strong>
                                <p class="kp-legacy-checkout__verified-copy"><?php esc_html_e('Continue below to confirm contact details, delivery address, and payment.', 'krepling-pay-for-woocommerce'); ?></p>
                            </div>
                        </div>

                        <div class="kp-legacy-checkout__auth-panel" data-kp-login-root hidden>
                            <p class="kp-legacy-checkout__error" data-kp-login-error hidden></p>
                            <p class="kp-legacy-checkout__status" data-kp-login-status hidden></p>

                            <div class="kp-legacy-checkout__login-panel" data-kp-login-panel="login">
                                <div class="kp-legacy-checkout__field">
                                    <label for="kp-login-email"><?php esc_html_e('Krepling account email', 'krepling-pay-for-woocommerce'); ?></label>
                                    <input
                                        id="kp-login-email"
                                        type="email"
                                        class="kp-legacy-checkout__input"
                                        autocomplete="username"
                                        placeholder="<?php esc_attr_e('john.doe@example.com', 'krepling-pay-for-woocommerce'); ?>"
                                        value="<?php echo esc_attr($rememberedAuthEmail); ?>"
                                        data-kp-login-email
                                    >
                                </div>

                                <div class="kp-legacy-checkout__field">
                                    <label for="kp-login-password"><?php esc_html_e('Password', 'krepling-pay-for-woocommerce'); ?></label>
                                    <input
                                        id="kp-login-password"
                                        type="password"
                                        class="kp-legacy-checkout__input"
                                        autocomplete="current-password"
                                        data-kp-login-password
                                    >
                                </div>

                                <div class="kp-legacy-checkout__actions">
                                    <button type="button" class="kp-legacy-checkout__button" data-kp-login-submit>
                                        <?php esc_html_e('Sign in', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                    <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-login-show-panel="forgot">
                                        <?php esc_html_e('Forgot password', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                    <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-auth-show-verify>
                                        <?php esc_html_e('Back to verification', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                </div>
                            </div>

                            <div class="kp-legacy-checkout__login-panel" data-kp-login-panel="forgot" hidden>
                                <p class="kp-legacy-checkout__muted">
                                    <?php esc_html_e('Enter the email linked to your Krepling account and we will send you a password reset link.', 'krepling-pay-for-woocommerce'); ?>
                                </p>

                                <div class="kp-legacy-checkout__field">
                                    <label for="kp-forgot-email"><?php esc_html_e('Email address', 'krepling-pay-for-woocommerce'); ?></label>
                                    <input
                                        id="kp-forgot-email"
                                        type="email"
                                        class="kp-legacy-checkout__input"
                                        autocomplete="email"
                                        placeholder="<?php esc_attr_e('john.doe@example.com', 'krepling-pay-for-woocommerce'); ?>"
                                        value="<?php echo esc_attr($rememberedAuthEmail); ?>"
                                        data-kp-forgot-email
                                    >
                                </div>

                                <div class="kp-legacy-checkout__actions">
                                    <button type="button" class="kp-legacy-checkout__button" data-kp-forgot-submit>
                                        <?php esc_html_e('Send reset link', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                    <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-login-show-panel="login">
                                        <?php esc_html_e('Back to sign in', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>

                <section class="kp-legacy-checkout__section kp-legacy-checkout__section--contact" data-kp-contact-root<?php echo $isAuthenticated ? ' hidden' : ''; ?>>
                    <div class="kp-legacy-checkout__section-head">
                        <div>
                            <h3><?php esc_html_e('Billing contact', 'krepling-pay-for-woocommerce'); ?></h3>
                            <p class="kp-legacy-checkout__muted">
                                <?php
                                echo !empty($auth['is_authenticated'])
                                    ? esc_html__('These defaults come from the authenticated session and can be adjusted for this order.', 'krepling-pay-for-woocommerce')
                                    : esc_html__('These details are submitted here and synced to WooCommerce checkout fields as needed.', 'krepling-pay-for-woocommerce');
                                ?>
                            </p>
                        </div>
                        <span class="kp-legacy-checkout__badge"><?php esc_html_e('Contact', 'krepling-pay-for-woocommerce'); ?></span>
                    </div>

                    <p class="kp-legacy-checkout__error" data-kp-contact-error hidden></p>

                    <div class="kp-legacy-checkout__contact-grid kp-legacy-checkout__contact-grid--legacy-guest">
                        <div id="full_name_feild" class="kp-legacy-checkout__field kp-legacy-checkout__field--wide kp-legacy-checkout__guest-full-name-field">
                            <label for="first_last"><?php esc_html_e('Full Name', 'krepling-pay-for-woocommerce'); ?></label>
                            <input
                                id="first_last"
                                type="text"
                                class="kp-legacy-checkout__input filladdress-input"
                                autocomplete="name"
                                placeholder="<?php esc_attr_e('First and Last Name', 'krepling-pay-for-woocommerce'); ?>"
                                value="<?php echo esc_attr($guestFullName); ?>"
                                data-kp-contact-full-name
                            >
                        </div>

                        <div class="checkout-company_name kp-legacy-checkout__field kp-legacy-checkout__field--wide kp-legacy-checkout__guest-action-row" data-kp-contact-company-toggle-row<?php echo $guestCompany === '' ? '' : ' hidden'; ?>>
                            <button type="button" class="common_btn kp-legacy-checkout__guest-action" id="addcompany_button" data-kp-contact-company-toggle>
                                <?php esc_html_e('+ Add a company name', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                        </div>

                        <div id="addcompany" class="kp-legacy-checkout__field kp-legacy-checkout__field--wide" data-kp-contact-company-field<?php echo $guestCompany === '' ? ' hidden' : ''; ?>>
                            <label for="companyName"><?php esc_html_e('Company', 'krepling-pay-for-woocommerce'); ?></label>
                            <input
                                id="companyName"
                                type="text"
                                class="kp-legacy-checkout__input filladdress-input"
                                autocomplete="organization"
                                placeholder="<?php esc_attr_e('Company Name (Optional)', 'krepling-pay-for-woocommerce'); ?>"
                                value="<?php echo esc_attr($guestCompany); ?>"
                                data-kp-contact-company
                            >
                        </div>

                        <input
                            id="kp-contact-first-name"
                            type="hidden"
                            value="<?php echo esc_attr((string) ($contact['first_name'] ?? '')); ?>"
                            data-kp-contact-first-name
                        >
                        <input
                            id="kp-contact-last-name"
                            type="hidden"
                            value="<?php echo esc_attr((string) ($contact['last_name'] ?? '')); ?>"
                            data-kp-contact-last-name
                        >
                        <input
                            id="kp-contact-email"
                            type="hidden"
                            value="<?php echo esc_attr((string) ($contact['email'] ?? '')); ?>"
                            data-kp-contact-email
                        >
                        <input
                            id="kp-contact-phone"
                            type="hidden"
                            value="<?php echo esc_attr((string) ($contact['phone'] ?? '')); ?>"
                            data-kp-contact-phone
                        >
                    </div>

                    <?php if (empty($auth['is_authenticated'])) : ?>
                        <div class="kp-legacy-checkout__signup-verification" data-kp-signup-root hidden>
                            <div class="kp-legacy-checkout__signup-head">
                                <div>
                                    <h4><?php esc_html_e('Create your Krepling account', 'krepling-pay-for-woocommerce'); ?></h4>
                                    <p class="kp-legacy-checkout__muted" data-kp-signup-note>
                                        <?php esc_html_e('Verify your email address before finishing checkout.', 'krepling-pay-for-woocommerce'); ?>
                                    </p>
                                </div>
                                <span class="kp-legacy-checkout__badge"><?php esc_html_e('Signup', 'krepling-pay-for-woocommerce'); ?></span>
                            </div>

                            <p class="kp-legacy-checkout__status" data-kp-signup-status hidden></p>
                            <p class="kp-legacy-checkout__error" data-kp-signup-error hidden></p>

                            <div class="kp-legacy-checkout__signup-actions">
                                <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-signup-send>
                                    <?php esc_html_e('Send verification code', 'krepling-pay-for-woocommerce'); ?>
                                </button>
                            </div>

                            <div class="kp-legacy-checkout__signup-otp" data-kp-signup-otp-panel hidden>
                                <div class="kp-legacy-checkout__field">
                                    <label for="kp-signup-email-otp"><?php esc_html_e('Email verification code', 'krepling-pay-for-woocommerce'); ?></label>
                                    <input
                                        id="kp-signup-email-otp"
                                        type="text"
                                        class="kp-legacy-checkout__input"
                                        inputmode="numeric"
                                        maxlength="6"
                                        autocomplete="one-time-code"
                                        placeholder="<?php esc_attr_e('123456', 'krepling-pay-for-woocommerce'); ?>"
                                        data-kp-signup-otp
                                    >
                                </div>

                                <div class="kp-legacy-checkout__signup-actions">
                                    <button type="button" class="kp-legacy-checkout__button" data-kp-signup-verify>
                                        <?php esc_html_e('Verify email', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                    <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-signup-resend>
                                        <?php esc_html_e('Send code again', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>

                <?php if ($showAddressSection) : ?>
                <section
                    class="kp-legacy-checkout__section kp-legacy-checkout__section--address<?php echo (!empty($auth['is_authenticated']) && $hasSavedAddresses) ? ' kp-legacy-checkout__section--address-accordion' : ''; ?>"
                    data-kp-address-root
                    <?php echo (!empty($auth['is_authenticated']) && $hasSavedAddresses) ? ' data-kp-address-expanded="false"' : ''; ?>
                >
                    <div
                        class="kp-legacy-checkout__section-head"
                        <?php echo (!empty($auth['is_authenticated']) && $hasSavedAddresses) ? 'data-kp-address-toggle role="button" tabindex="0" aria-controls="kp-delivery-address-panel" aria-expanded="false"' : ''; ?>
                    >
                        <h3><?php echo (!empty($auth['is_authenticated']) && $hasSavedAddresses) ? esc_html__('Delivery Address', 'krepling-pay-for-woocommerce') : esc_html__('Address', 'krepling-pay-for-woocommerce'); ?></h3>
                        <span class="kp-legacy-checkout__badge"><?php esc_html_e('Address', 'krepling-pay-for-woocommerce'); ?></span>
                    </div>
                    <?php if (!empty($auth['is_authenticated']) && $hasSavedAddresses) : ?>
                        <div id="kp-delivery-address-panel" class="kp-legacy-checkout__address-panel" data-kp-address-panel>
                        <p class="kp-legacy-checkout__muted"><?php esc_html_e('Choose a saved delivery address or manage the addresses available on this account.', 'krepling-pay-for-woocommerce'); ?></p>
                        <p class="kp-legacy-checkout__error" data-kp-address-error hidden></p>
                        <p class="kp-legacy-checkout__status" data-kp-address-status hidden></p>

                        <div class="kp-legacy-checkout__address-list" data-kp-address-list>
                            <?php foreach ($savedAddresses as $address) : ?>
                                <?php $isSelected = absint($address['id'] ?? 0) === $defaultAddressId; ?>
                                <button
                                    type="button"
                                    class="kp-legacy-checkout__address-card<?php echo $isSelected ? ' is-active' : ''; ?>"
                                    data-kp-address-card
                                    data-kp-address-id="<?php echo esc_attr((string) ($address['id'] ?? 0)); ?>"
                                    data-kp-address-label="<?php echo esc_attr((string) ($address['label'] ?? '')); ?>"
                                    data-kp-address-shipping="<?php echo esc_attr(wp_json_encode($address['shipping'] ?? [])); ?>"
                                    data-kp-address-billing="<?php echo esc_attr(wp_json_encode($address['billing'] ?? [])); ?>"
                                    aria-pressed="<?php echo $isSelected ? 'true' : 'false'; ?>"
                                >
                                    <span class="kp-legacy-checkout__address-radio" aria-hidden="true"></span>
                                    <span class="kp-legacy-checkout__address-copy">
                                        <strong><?php echo esc_html((string) ($address['label'] ?? '')); ?></strong>
                                        <span class="kp-legacy-checkout__address-meta">
                                            <?php echo esc_html(trim(implode(', ', array_filter([
                                                (string) ($address['shipping']['city'] ?? ''),
                                                (string) ($address['shipping']['state'] ?? ''),
                                                (string) ($address['shipping']['country'] ?? ''),
                                                (string) ($address['shipping']['zip'] ?? ''),
                                            ])))); ?>
                                        </span>
                                    </span>
                                    <?php if (!empty($address['is_new'])) : ?>
                                        <span class="kp-legacy-checkout__address-badge"><?php esc_html_e('New', 'krepling-pay-for-woocommerce'); ?></span>
                                    <?php endif; ?>
                                    <span class="kp-legacy-checkout__address-star<?php echo !empty($address['is_default']) ? ' is-default' : ''; ?>" aria-hidden="true">★</span>
                                </button>
                            <?php endforeach; ?>
                        </div>

                        <div class="kp-legacy-checkout__address-summary" data-kp-address-summary>
                            <div class="kp-legacy-checkout__address-summary-block">
                                <h4><?php esc_html_e('Shipping', 'krepling-pay-for-woocommerce'); ?></h4>
                                <p data-kp-address-shipping-summary></p>
                            </div>
                            <div class="kp-legacy-checkout__address-summary-block">
                                <h4><?php esc_html_e('Billing', 'krepling-pay-for-woocommerce'); ?></h4>
                                <p data-kp-address-billing-summary></p>
                            </div>
                        </div>

                        <div class="kp-legacy-checkout__address-toolbar">
                            <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-address-set-default>
                                <?php esc_html_e('Set selected as default', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                            <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-address-edit>
                                <?php esc_html_e('Edit selected', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                            <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-address-add>
                                <?php esc_html_e('Add new address', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                            <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-address-remove>
                                <?php esc_html_e('Remove selected', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                        </div>

                        <div class="kp-legacy-checkout__address-manage" data-kp-address-manage-form hidden>
                            <div class="kp-legacy-checkout__section-head kp-legacy-checkout__section-head--compact">
                                <div>
                                    <h4 data-kp-address-manage-title><?php esc_html_e('Add a new address', 'krepling-pay-for-woocommerce'); ?></h4>
                            <p class="kp-legacy-checkout__muted" data-kp-address-manage-copy><?php esc_html_e('Save a new address to this account.', 'krepling-pay-for-woocommerce'); ?></p>
                                </div>
                            </div>

                            <div class="kp-legacy-checkout__address-form" data-kp-manual-address-form>
                                <div class="kp-legacy-checkout__address-form-grid">
                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                                        <label for="kp-shipping-address-1"><?php echo $isAuthenticated ? esc_html__('Shipping address', 'krepling-pay-for-woocommerce') : esc_html__('Delivery Address', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-address-1"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="address-line1"
                                            value="<?php echo esc_attr((string) ($manualShipping['line1'] ?? '')); ?>"
                                            data-kp-shipping-line1
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide kp-legacy-checkout__guest-action-row" data-kp-shipping-line2-toggle-row<?php echo empty($manualShipping['line2']) ? '' : ' hidden'; ?>>
                                        <button type="button" class="kp-legacy-checkout__guest-action" data-kp-shipping-line2-toggle>
                                            <?php esc_html_e('+ Add additional information (Apt, Unit, Suite)', 'krepling-pay-for-woocommerce'); ?>
                                        </button>
                                    </div>

                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide" data-kp-shipping-line2-field<?php echo empty($manualShipping['line2']) ? ' hidden' : ''; ?>>
                                        <label for="kp-shipping-address-2"><?php esc_html_e('Apartment, suite, unit, etc. (optional)', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-address-2"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="address-line2"
                                            value="<?php echo esc_attr((string) ($manualShipping['line2'] ?? '')); ?>"
                                            data-kp-shipping-line2
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-shipping-city"><?php esc_html_e('City', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-city"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="address-level2"
                                            value="<?php echo esc_attr((string) ($manualShipping['city'] ?? '')); ?>"
                                            data-kp-shipping-city
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-shipping-state"><?php esc_html_e('State / Province', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-state"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="address-level1"
                                            value="<?php echo esc_attr((string) ($manualShipping['state'] ?? '')); ?>"
                                            data-kp-shipping-state
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-shipping-zip"><?php esc_html_e('ZIP / Postal code', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-zip"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="postal-code"
                                            value="<?php echo esc_attr((string) ($manualShipping['zip'] ?? '')); ?>"
                                            data-kp-shipping-zip
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-shipping-country"><?php esc_html_e('Country', 'krepling-pay-for-woocommerce'); ?></label>
                                        <select
                                            id="kp-shipping-country"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="country"
                                            data-kp-shipping-country
                                        >
                                            <option value=""><?php esc_html_e('Select a country', 'krepling-pay-for-woocommerce'); ?></option>
                                            <?php foreach ($countryOptions as $countryOption) : ?>
                                                <?php
                                                $countryCode = strtoupper((string) ($countryOption['code'] ?? ''));
                                                $countryLabel = (string) ($countryOption['label'] ?? '');
                                                ?>
                                                <option value="<?php echo esc_attr($countryCode); ?>"<?php selected(strtoupper((string) ($manualShipping['country'] ?? '')), $countryCode); ?>>
                                                    <?php echo esc_html($countryLabel); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <label class="kp-legacy-checkout__checkbox">
                                    <input
                                        type="checkbox"
                                        value="1"
                                        <?php checked($sameBillingShipping); ?>
                                        data-kp-same-billing
                                    >
                                    <span><?php esc_html_e('Billing address same as shipping', 'krepling-pay-for-woocommerce'); ?></span>
                                </label>

                                <div class="kp-legacy-checkout__address-form-grid" data-kp-manual-billing-panel<?php echo $sameBillingShipping ? ' hidden' : ''; ?>>
                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                                        <label for="kp-billing-address-1"><?php esc_html_e('Billing address', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-address-1"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing address-line1"
                                            value="<?php echo esc_attr((string) ($manualBilling['line1'] ?? '')); ?>"
                                            data-kp-billing-line1
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide kp-legacy-checkout__guest-action-row" data-kp-billing-line2-toggle-row<?php echo empty($manualBilling['line2']) ? '' : ' hidden'; ?>>
                                        <button type="button" class="kp-legacy-checkout__guest-action" data-kp-billing-line2-toggle>
                                            <?php esc_html_e('+ Add an additional billing address', 'krepling-pay-for-woocommerce'); ?>
                                        </button>
                                    </div>

                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide" data-kp-billing-line2-field<?php echo empty($manualBilling['line2']) ? ' hidden' : ''; ?>>
                                        <label for="kp-billing-address-2"><?php esc_html_e('Apartment, suite, unit, etc. (optional)', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-address-2"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing address-line2"
                                            value="<?php echo esc_attr((string) ($manualBilling['line2'] ?? '')); ?>"
                                            data-kp-billing-line2
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-billing-city"><?php esc_html_e('City', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-city"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing address-level2"
                                            value="<?php echo esc_attr((string) ($manualBilling['city'] ?? '')); ?>"
                                            data-kp-billing-city
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-billing-state"><?php esc_html_e('State / Province', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-state"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing address-level1"
                                            value="<?php echo esc_attr((string) ($manualBilling['state'] ?? '')); ?>"
                                            data-kp-billing-state
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-billing-zip"><?php esc_html_e('ZIP / Postal code', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-zip"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing postal-code"
                                            value="<?php echo esc_attr((string) ($manualBilling['zip'] ?? '')); ?>"
                                            data-kp-billing-zip
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-billing-country"><?php esc_html_e('Country', 'krepling-pay-for-woocommerce'); ?></label>
                                        <select
                                            id="kp-billing-country"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing country"
                                            data-kp-billing-country
                                        >
                                            <option value=""><?php esc_html_e('Select a country', 'krepling-pay-for-woocommerce'); ?></option>
                                            <?php foreach ($countryOptions as $countryOption) : ?>
                                                <?php
                                                $countryCode = strtoupper((string) ($countryOption['code'] ?? ''));
                                                $countryLabel = (string) ($countryOption['label'] ?? '');
                                                ?>
                                                <option value="<?php echo esc_attr($countryCode); ?>"<?php selected(strtoupper((string) ($manualBilling['country'] ?? '')), $countryCode); ?>>
                                                    <?php echo esc_html($countryLabel); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="kp-legacy-checkout__address-toolbar">
                                    <button type="button" class="kp-legacy-checkout__button" data-kp-address-save>
                                        <span data-kp-address-save-label><?php esc_html_e('Save address', 'krepling-pay-for-woocommerce'); ?></span>
                                    </button>
                                    <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-address-cancel>
                                        <?php esc_html_e('Cancel', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                </div>
                            </div>
                        </div>
                        </div>
                    <?php else : ?>
                        <?php if (!empty($auth['is_authenticated'])) : ?>
                            <p class="kp-legacy-checkout__muted">
                                <?php esc_html_e('No saved addresses were found for this account, so enter the shipping and billing details manually.', 'krepling-pay-for-woocommerce'); ?>
                            </p>
                            <p class="kp-legacy-checkout__error" data-kp-address-error hidden></p>
                            <p class="kp-legacy-checkout__status" data-kp-address-status hidden></p>

                            <div class="kp-legacy-checkout__address-form" data-kp-manual-address-form>
                                <div class="kp-legacy-checkout__address-form-grid">
                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                                        <label for="kp-shipping-address-1"><?php esc_html_e('Shipping address', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-address-1"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="address-line1"
                                            value="<?php echo esc_attr((string) ($manualShipping['line1'] ?? '')); ?>"
                                            data-kp-shipping-line1
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                                        <label for="kp-shipping-address-2"><?php esc_html_e('Apartment, suite, unit, etc. (optional)', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-address-2"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="address-line2"
                                            value="<?php echo esc_attr((string) ($manualShipping['line2'] ?? '')); ?>"
                                            data-kp-shipping-line2
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-shipping-city"><?php esc_html_e('City', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-city"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="address-level2"
                                            value="<?php echo esc_attr((string) ($manualShipping['city'] ?? '')); ?>"
                                            data-kp-shipping-city
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-shipping-state"><?php esc_html_e('State / Province', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-state"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="address-level1"
                                            value="<?php echo esc_attr((string) ($manualShipping['state'] ?? '')); ?>"
                                            data-kp-shipping-state
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-shipping-zip"><?php esc_html_e('ZIP / Postal code', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-shipping-zip"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="postal-code"
                                            value="<?php echo esc_attr((string) ($manualShipping['zip'] ?? '')); ?>"
                                            data-kp-shipping-zip
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-shipping-country"><?php esc_html_e('Country', 'krepling-pay-for-woocommerce'); ?></label>
                                        <select
                                            id="kp-shipping-country"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="country"
                                            data-kp-shipping-country
                                        >
                                            <option value=""><?php esc_html_e('Select a country', 'krepling-pay-for-woocommerce'); ?></option>
                                            <?php foreach ($countryOptions as $countryOption) : ?>
                                                <?php
                                                $countryCode = strtoupper((string) ($countryOption['code'] ?? ''));
                                                $countryLabel = (string) ($countryOption['label'] ?? '');
                                                ?>
                                                <option value="<?php echo esc_attr($countryCode); ?>"<?php selected(strtoupper((string) ($manualShipping['country'] ?? '')), $countryCode); ?>>
                                                    <?php echo esc_html($countryLabel); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <label class="kp-legacy-checkout__checkbox">
                                    <input
                                        type="checkbox"
                                        value="1"
                                        <?php checked($sameBillingShipping); ?>
                                        data-kp-same-billing
                                    >
                                    <span><?php esc_html_e('Billing address is the same as shipping', 'krepling-pay-for-woocommerce'); ?></span>
                                </label>

                                <div class="kp-legacy-checkout__address-form-grid" data-kp-manual-billing-panel<?php echo $sameBillingShipping ? ' hidden' : ''; ?>>
                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                                        <label for="kp-billing-address-1"><?php esc_html_e('Billing address', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-address-1"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing address-line1"
                                            value="<?php echo esc_attr((string) ($manualBilling['line1'] ?? '')); ?>"
                                            data-kp-billing-line1
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                                        <label for="kp-billing-address-2"><?php esc_html_e('Apartment, suite, unit, etc. (optional)', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-address-2"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing address-line2"
                                            value="<?php echo esc_attr((string) ($manualBilling['line2'] ?? '')); ?>"
                                            data-kp-billing-line2
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-billing-city"><?php esc_html_e('City', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-city"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing address-level2"
                                            value="<?php echo esc_attr((string) ($manualBilling['city'] ?? '')); ?>"
                                            data-kp-billing-city
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-billing-state"><?php esc_html_e('State / Province', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-state"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing address-level1"
                                            value="<?php echo esc_attr((string) ($manualBilling['state'] ?? '')); ?>"
                                            data-kp-billing-state
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-billing-zip"><?php esc_html_e('ZIP / Postal code', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="kp-billing-zip"
                                            type="text"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing postal-code"
                                            value="<?php echo esc_attr((string) ($manualBilling['zip'] ?? '')); ?>"
                                            data-kp-billing-zip
                                        >
                                    </div>

                                    <div class="kp-legacy-checkout__field">
                                        <label for="kp-billing-country"><?php esc_html_e('Country', 'krepling-pay-for-woocommerce'); ?></label>
                                        <select
                                            id="kp-billing-country"
                                            class="kp-legacy-checkout__input"
                                            autocomplete="billing country"
                                            data-kp-billing-country
                                        >
                                            <option value=""><?php esc_html_e('Select a country', 'krepling-pay-for-woocommerce'); ?></option>
                                            <?php foreach ($countryOptions as $countryOption) : ?>
                                                <?php
                                                $countryCode = strtoupper((string) ($countryOption['code'] ?? ''));
                                                $countryLabel = (string) ($countryOption['label'] ?? '');
                                                ?>
                                                <option value="<?php echo esc_attr($countryCode); ?>"<?php selected(strtoupper((string) ($manualBilling['country'] ?? '')), $countryCode); ?>>
                                                    <?php echo esc_html($countryLabel); ?>
                                                </option>
                                            <?php endforeach; ?>
                                        </select>
                                    </div>
                                </div>

                                <div class="kp-legacy-checkout__address-toolbar">
                                    <button type="button" class="kp-legacy-checkout__button" data-kp-address-save>
                                        <?php esc_html_e('Save address to account', 'krepling-pay-for-woocommerce'); ?>
                                    </button>
                                </div>
                            </div>
                        <?php else : ?>
                            <p class="kp-legacy-checkout__error" data-kp-address-error hidden></p>
                            <p class="kp-legacy-checkout__status" data-kp-address-status hidden></p>

                            <div class="kp-legacy-checkout__address-form kp-legacy-checkout__address-form--legacy-guest" data-kp-manual-address-form>
                                <div class="checkout-delivery kp-legacy-checkout__guest-delivery">
                                    <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                                        <form id="address-form" class="kp-legacy-checkout__guest-address-search-form">
                                            <label for="registerSearchAddress"><?php esc_html_e('Delivery Address', 'krepling-pay-for-woocommerce'); ?></label>
                                            <input
                                                id="registerSearchAddress"
                                                type="text"
                                                class="kp-legacy-checkout__input filladdress-input mb-0"
                                                autocomplete="off"
                                                maxlength="120"
                                                placeholder="<?php esc_attr_e('Start typing your shipping address', 'krepling-pay-for-woocommerce'); ?>"
                                                value="<?php echo esc_attr((string) ($manualShipping['line1'] ?? '')); ?>"
                                            >
                                            <span id="searchAddressError" class="kp-legacy-checkout__error kp-legacy-checkout__error--inline"></span>

                                            <div class="add_additional_unitAddress kp-legacy-checkout__guest-action-row">
                                                <button type="button" class="common_btn kp-legacy-checkout__guest-action" id="addinformation_button">
                                                    <?php esc_html_e('+ Add additional information (Apt, Unit, Suite)', 'krepling-pay-for-woocommerce'); ?>
                                                </button>
                                            </div>

                                            <div id="additional_information" class="kp-legacy-checkout__field kp-legacy-checkout__field--wide" style="display:none;">
                                                <input
                                                    id="registerUnitAddress"
                                                    type="text"
                                                    class="kp-legacy-checkout__input filladdress-input optadd"
                                                    autocomplete="address-line2"
                                                    maxlength="20"
                                                    placeholder="<?php esc_attr_e('# Apt, Unit, Suite (Optional)', 'krepling-pay-for-woocommerce'); ?>"
                                                    value="<?php echo esc_attr((string) ($manualShipping['line2'] ?? '')); ?>"
                                                >
                                            </div>
                                        </form>

                                        <form id="address-form2" class="address-form2 kp-legacy-checkout__guest-manual-form" style="display:none;">
                                            <label for="address1"><?php esc_html_e('Address Line 1', 'krepling-pay-for-woocommerce'); ?></label>
                                            <input
                                                id="address1"
                                                type="text"
                                                class="kp-legacy-checkout__input filladdress-input"
                                                autocomplete="address-line1"
                                                maxlength="120"
                                                placeholder="<?php esc_attr_e('Street Address', 'krepling-pay-for-woocommerce'); ?>"
                                                value="<?php echo esc_attr((string) ($manualShipping['line1'] ?? '')); ?>"
                                                data-kp-shipping-line1
                                            >

                                            <div class="add_additional_shippingAddress kp-legacy-checkout__guest-action-row" data-kp-shipping-line2-toggle-row<?php echo empty($manualShipping['line2']) ? '' : ' hidden'; ?>>
                                                <button type="button" class="common_btn kp-legacy-checkout__guest-action" id="additional_shippingAddress" data-kp-shipping-line2-toggle>
                                                    <?php esc_html_e('+ Add an additional shipping address', 'krepling-pay-for-woocommerce'); ?>
                                                </button>
                                            </div>

                                            <div class="optional_shipping_address kp-legacy-checkout__field kp-legacy-checkout__field--wide" data-kp-shipping-line2-field<?php echo empty($manualShipping['line2']) ? ' hidden' : ''; ?>>
                                                <label for="address2"><?php esc_html_e('Address Line 2 (Optional)', 'krepling-pay-for-woocommerce'); ?></label>
                                                <input
                                                    id="address2"
                                                    type="text"
                                                    class="kp-legacy-checkout__input filladdress-input"
                                                    autocomplete="address-line2"
                                                    maxlength="120"
                                                    placeholder="<?php esc_attr_e('Street Address (Optional)', 'krepling-pay-for-woocommerce'); ?>"
                                                    value="<?php echo esc_attr((string) ($manualShipping['line2'] ?? '')); ?>"
                                                    data-kp-shipping-line2
                                                >
                                            </div>

                                            <div class="kp-legacy-checkout__guest-address-row kp-legacy-checkout__guest-address-row--compact">
                                                <div class="kp-legacy-checkout__field">
                                                    <label for="countryManually"><?php esc_html_e('Country', 'krepling-pay-for-woocommerce'); ?></label>
                                                    <div class="state-select country1" id="registerCountry">
                                                        <select
                                                            id="countryManually"
                                                            class="kp-legacy-checkout__input"
                                                            autocomplete="country"
                                                            data-kp-shipping-country
                                                        >
                                                            <option value=""><?php esc_html_e('Select a country', 'krepling-pay-for-woocommerce'); ?></option>
                                                            <?php foreach ($countryOptions as $countryOption) : ?>
                                                                <?php
                                                                $countryCode = strtoupper((string) ($countryOption['code'] ?? ''));
                                                                $countryLabel = (string) ($countryOption['label'] ?? '');
                                                                ?>
                                                                <option value="<?php echo esc_attr($countryCode); ?>"<?php selected(strtoupper((string) ($manualShipping['country'] ?? '')), $countryCode); ?>>
                                                                    <?php echo esc_html($countryLabel); ?>
                                                                </option>
                                                            <?php endforeach; ?>
                                                        </select>
                                                    </div>
                                                </div>

                                                <div class="kp-legacy-checkout__field">
                                                    <label for="registerZip"><?php esc_html_e('Zip Code', 'krepling-pay-for-woocommerce'); ?></label>
                                                    <input
                                                        id="registerZip"
                                                        type="text"
                                                        class="kp-legacy-checkout__input"
                                                        autocomplete="postal-code"
                                                        maxlength="20"
                                                        placeholder="<?php esc_attr_e('e.g. 12345', 'krepling-pay-for-woocommerce'); ?>"
                                                        value="<?php echo esc_attr((string) ($manualShipping['zip'] ?? '')); ?>"
                                                        data-kp-shipping-zip
                                                    >
                                                </div>
                                            </div>

                                            <div class="kp-legacy-checkout__guest-address-row kp-legacy-checkout__guest-address-row--compact">
                                                <div class="kp-legacy-checkout__field">
                                                    <label for="registerState"><?php esc_html_e('State', 'krepling-pay-for-woocommerce'); ?></label>
                                                    <input
                                                        id="registerState"
                                                        type="text"
                                                        class="kp-legacy-checkout__input"
                                                        autocomplete="address-level1"
                                                        placeholder="<?php esc_attr_e('State', 'krepling-pay-for-woocommerce'); ?>"
                                                        value="<?php echo esc_attr((string) ($manualShipping['state'] ?? '')); ?>"
                                                        data-kp-shipping-state
                                                    >
                                                </div>

                                                <div class="kp-legacy-checkout__field">
                                                    <label for="registerCity"><?php esc_html_e('City', 'krepling-pay-for-woocommerce'); ?></label>
                                                    <input
                                                        id="registerCity"
                                                        type="text"
                                                        class="kp-legacy-checkout__input filladdress-input"
                                                        autocomplete="address-level2"
                                                        maxlength="120"
                                                        placeholder="<?php esc_attr_e('City', 'krepling-pay-for-woocommerce'); ?>"
                                                        value="<?php echo esc_attr((string) ($manualShipping['city'] ?? '')); ?>"
                                                        data-kp-shipping-city
                                                    >
                                                </div>
                                            </div>
                                        </form>

                                        <div class="kp-legacy-checkout__guest-address-toggles">
                                            <button type="button" class="search-dilvery-button kp-legacy-checkout__guest-address-toggle" id="cantFind-button">
                                                <?php esc_html_e('Enter address manually', 'krepling-pay-for-woocommerce'); ?>
                                            </button>
                                            <button type="button" class="search-dilvery-button kp-legacy-checkout__guest-address-toggle" id="searchAddress" style="display:none;">
                                                <?php esc_html_e('Search address', 'krepling-pay-for-woocommerce'); ?>
                                            </button>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endif; ?>
                    <?php endif; ?>
                </section>
                <?php else : ?>
                <section class="kp-legacy-checkout__section kp-legacy-checkout__section--address">
                    <div class="kp-legacy-checkout__section-head">
                        <h3><?php esc_html_e('Address', 'krepling-pay-for-woocommerce'); ?></h3>
                        <span class="kp-legacy-checkout__badge"><?php esc_html_e('WooCommerce', 'krepling-pay-for-woocommerce'); ?></span>
                    </div>
                    <p class="kp-legacy-checkout__muted"><?php esc_html_e('This checkout is using WooCommerce address fields outside the Krepling shell, matching the legacy hide-address mode.', 'krepling-pay-for-woocommerce'); ?></p>
                </section>
                <?php endif; ?>

                <?php
                $showSavedPaymentMethods = $hasSavedPaymentMethods && !$usesStandardCheckout;
                ?>
                <section
                    class="kp-legacy-checkout__section kp-legacy-checkout__section--payment<?php echo $showSavedPaymentMethods ? ' kp-legacy-checkout__section--payment-saved' : ''; ?>"
                    data-kp-payment-root
                    data-kp-payment-mode="<?php echo $showSavedPaymentMethods ? 'saved' : 'new'; ?>"
                >
                    <div class="kp-legacy-checkout__section-head">
                        <h3><?php esc_html_e('Payment', 'krepling-pay-for-woocommerce'); ?></h3>
                        <span class="kp-legacy-checkout__badge"><?php esc_html_e('Payment', 'krepling-pay-for-woocommerce'); ?></span>
                    </div>
                    <?php if ($canUseHostedFields || $showSavedPaymentMethods) : ?>
                        <p class="kp-legacy-checkout__muted">
                            <?php
                            if ($usesStandardCheckout && $hasSavedPaymentMethods) {
                                echo esc_html__('Subscription checkout hands off to WooCommerce\'s Place order flow, so secure new-card entry is used for this step.', 'krepling-pay-for-woocommerce');
                            } else {
                                echo $showSavedPaymentMethods
                                ? esc_html__('Authenticated sessions can use a saved card or switch to a securely tokenized new card.', 'krepling-pay-for-woocommerce')
                                : esc_html__('Use secure hosted card fields to enter a new card for this checkout.', 'krepling-pay-for-woocommerce');
                            }
                            ?>
                        </p>

                        <?php if ($showSavedPaymentMethods) : ?>
                            <div class="kp-legacy-checkout__saved-cards" data-kp-saved-cards-root>
                                <div class="kp-legacy-checkout__saved-cards-head">
                                    <h4 class="kp-legacy-checkout__saved-cards-title"><?php esc_html_e('Saved cards', 'krepling-pay-for-woocommerce'); ?></h4>
                                </div>

                                <div class="kp-legacy-checkout__saved-cards-list" data-kp-saved-cards-list>
                                    <?php foreach ($savedPaymentMethods as $index => $paymentMethod) : ?>
                                        <?php
                                        $cardTypeSlug = sanitize_file_name(strtolower((string) ($paymentMethod['card_type'] ?? '')));
                                        $brandAssetRelative = 'assets/images/' . $cardTypeSlug . '.svg';
                                        $brandAssetPath = KREPLING_PLUGIN_DIR . $brandAssetRelative;
                                        $brandAssetUrl = '';

                                        if ($cardTypeSlug !== '' && file_exists($brandAssetPath)) {
                                            $brandAssetUrl = KREPLING_PLUGIN_URL . $brandAssetRelative;
                                        } elseif ($cardTypeSlug !== '') {
                                            $fallbackBrandRelative = 'assets/images/cardType/' . $cardTypeSlug . '.svg';
                                            $fallbackBrandPath = KREPLING_PLUGIN_DIR . $fallbackBrandRelative;

                                            if (file_exists($fallbackBrandPath)) {
                                                $brandAssetUrl = KREPLING_PLUGIN_URL . $fallbackBrandRelative;
                                            }
                                        }

                                        $savedCardLogoFile = get_option('woocommerce_krepling_logo');
                                        $savedCardLogoUrl = !empty($savedCardLogoFile)
                                            ? esc_url($savedCardLogoFile)
                                            : KREPLING_PLUGIN_URL . 'assets/images/logo.svg';
                                        ?>
                                        <article class="kp-legacy-checkout__saved-card-item">
                                            <button
                                                type="button"
                                                class="kp-legacy-checkout__saved-card filled-card<?php echo !empty($paymentMethod['is_default']) ? ' is-active active_card' : ''; ?>"
                                                data-kp-saved-card
                                                data-kp-card-id="<?php echo esc_attr((string) ($paymentMethod['card_id'] ?? '')); ?>"
                                                data-kp-card-name="<?php echo esc_attr((string) ($paymentMethod['card_holder_name'] ?? '')); ?>"
                                                data-kp-card-type="<?php echo esc_attr((string) ($paymentMethod['card_type'] ?? '')); ?>"
                                                data-kp-card-expiry="<?php echo esc_attr((string) ($paymentMethod['expiry_date'] ?? '')); ?>"
                                                data-kp-supports-saved-method-charge="<?php echo !empty($paymentMethod['supports_saved_method_charge']) ? '1' : '0'; ?>"
                                                aria-pressed="<?php echo !empty($paymentMethod['is_default']) ? 'true' : 'false'; ?>"
                                            >
                                                <span class="DCcard-img img-wrap">
                                                    <span
                                                        class="kp-legacy-checkout__saved-card-visual width-card item chkpayment"
                                                        style="background-color: <?php echo esc_attr($theme['button_color'] ?? '#8d20ff'); ?>;"
                                                    >
                                                        <svg class="card_design" width="116" height="101" viewBox="0 0 116 101" fill="none" xmlns="http://www.w3.org/2000/svg" style="color: <?php echo esc_attr($theme['background_color'] ?? '#ffffff'); ?>;">
                                                            <path d="M0 0.5L115.5 101H7C3.13401 101 0 97.866 0 94V0.5Z" fill="currentColor"></path>
                                                            <path d="M1 94V2.6957L112.827 100H7C3.68629 100 1 97.3137 1 94Z" stroke="transparent" stroke-opacity="0.937255" stroke-width="7" style="stroke: <?php echo esc_attr($theme['input_color'] ?? '#efefef'); ?>; stroke-width: 3px;"></path>
                                                        </svg>
                                                        <svg class="card_design_mobile" width="229" height="68" viewBox="0 0 247 68" fill="none" xmlns="http://www.w3.org/2000/svg" style="color: <?php echo esc_attr($theme['background_color'] ?? '#ffffff'); ?>;">
                                                            <path d="M245.648 1L245.648 60C245.648 63.866 242.514 67 238.648 67L7.64843 67C3.78244 67 0.648435 63.866 0.648435 60L0.648438 0.999989L245.648 1Z" fill="white" stroke-width="7" style="stroke: <?php echo esc_attr($theme['input_color'] ?? '#efefef'); ?>; stroke-width: 3px;"></path>
                                                        </svg>

                                                        <span class="company_logo">
                                                            <strong class="kp-legacy-checkout__saved-card-holder"><?php echo esc_html((string) ($paymentMethod['card_holder_name'] ?? '')); ?></strong>
                                                            <span class="kp-legacy-checkout__saved-card-brand">
                                                                <?php if ($brandAssetUrl !== '') : ?>
                                                                    <img
                                                                        class="img-card2 kp-legacy-checkout__saved-card-brand-image"
                                                                        src="<?php echo esc_url($brandAssetUrl); ?>"
                                                                        alt="<?php echo esc_attr(strtoupper((string) ($paymentMethod['card_type'] ?? 'CARD'))); ?>"
                                                                    >
                                                                <?php else : ?>
                                                                    <?php echo esc_html(strtoupper((string) ($paymentMethod['card_type'] ?? 'CARD'))); ?>
                                                                <?php endif; ?>
                                                            </span>
                                                        </span>

                                                        <span class="slikcard-move">
                                                            <img class="img-card1 kp-legacy-checkout__saved-card-mark-image" src="<?php echo esc_url($savedCardLogoUrl); ?>" alt="">
                                                            <span class="card_exp_group kp-legacy-checkout__saved-card-bottom">
                                                                <span class="card-number-card2 kp-legacy-checkout__saved-card-meta"><?php
                                                                /* translators: %s: last four digits of the saved card number. */
                                                                echo esc_html(sprintf(__('**** **** **** %s', 'krepling-pay-for-woocommerce'), (string) ($paymentMethod['last4'] ?? '')));
                                                                ?></span>
                                                                <span class="card-number-card2 card-margin-details kp-legacy-checkout__saved-card-meta"><?php
                                                                /* translators: %s: card expiry value without separators. */
                                                                echo esc_html(sprintf(__('Exp: %s', 'krepling-pay-for-woocommerce'), str_replace('/', '', (string) ($paymentMethod['expiry_date'] ?? ''))));
                                                                ?></span>
                                                            </span>
                                                        </span>

                                                        <?php if (!empty($paymentMethod['is_new_card'])) : ?>
                                                            <span class="defaul_new_card kp-legacy-checkout__saved-card-pill"><?php esc_html_e('New', 'krepling-pay-for-woocommerce'); ?></span>
                                                        <?php endif; ?>
                                                    </span>
                                                </span>
                                            </button>

                                            <div class="kp-legacy-checkout__saved-card-actions">
                                                <button
                                                    type="button"
                                                    class="kp-legacy-checkout__saved-card-remove"
                                                    data-kp-saved-card-delete
                                                    data-kp-card-id="<?php echo esc_attr((string) ($paymentMethod['card_id'] ?? '')); ?>"
                                                    data-kp-card-label="<?php echo esc_attr((string) ($paymentMethod['masked_card_display'] ?? '')); ?>"
                                                    aria-label="<?php esc_attr_e('Remove saved card', 'krepling-pay-for-woocommerce'); ?>"
                                                >
                                                    <svg class="kp-legacy-checkout__saved-card-remove-icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
                                                        <path d="M8.5 5.5h7m-9 2h11m-8.5 0V17m3-9.5V17m3-9.5V17M9 5.5l.7-1.4A1 1 0 0 1 10.6 3.5h2.8a1 1 0 0 1 .9.6l.7 1.4M8.5 20.5h7a1.5 1.5 0 0 0 1.5-1.5V7.5h-10V19A1.5 1.5 0 0 0 8.5 20.5Z" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
                                                    </svg>
                                                </button>
                                            </div>
                                        </article>
                                    <?php endforeach; ?>
                                    <?php if ($canUseHostedFields) : ?>
                                        <article class="kp-legacy-checkout__saved-card-item kp-legacy-checkout__saved-card-item--add">
                                            <button type="button" class="kp-legacy-checkout__saved-card-add card p-2 cardbg-1 item" data-kp-use-new-card aria-label="<?php esc_attr_e('Use a new card', 'krepling-pay-for-woocommerce'); ?>">
                                                <span class="card-top text-center">
                                                    <span class="kp-legacy-checkout__saved-card-add-icon circle plus" aria-hidden="true">+</span>
                                                </span>
                                            </button>
                                        </article>
                                    <?php endif; ?>
                                </div>

                            </div>
                        <?php endif; ?>

                        <?php if ($canUseHostedFields) : ?>
                            <div class="kp-legacy-checkout__payment-card" data-kp-new-card-panel<?php echo $showSavedPaymentMethods ? ' hidden' : ''; ?>>
                                <?php if ($showSavedPaymentMethods) : ?>
                                    <div class="kp-legacy-checkout__saved-cards-head">
                                        <h4 class="kp-legacy-checkout__saved-cards-title"><?php esc_html_e('Use a new card', 'krepling-pay-for-woocommerce'); ?></h4>
                                        <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-use-saved-card>
                                            <?php esc_html_e('Back to saved cards', 'krepling-pay-for-woocommerce'); ?>
                                        </button>
                                    </div>
                                <?php endif; ?>

                                <?php
                                // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML generated by internal template helper.
                                echo krepling_get_guest_card_fields_markup([
                                    'context' => 'legacy',
                                    'title' => $showSavedPaymentMethods ? '' : __('New card', 'krepling-pay-for-woocommerce'),
                                    'hosted_fields' => true,
                                ]);
                                ?>
                            </div>

                            <?php if (!$isAuthenticated && $showAddressSection) : ?>
                                <div class="kp-legacy-checkout__guest-payment-addresses">
                                    <label class="kp-legacy-checkout__checkbox kp-legacy-checkout__checkbox--legacy">
                                        <input
                                            type="checkbox"
                                            value="1"
                                            <?php checked($sameBillingShipping); ?>
                                            data-kp-same-billing
                                        >
                                        <span><?php esc_html_e('Billing address same as shipping', 'krepling-pay-for-woocommerce'); ?></span>
                                    </label>

                                    <form id="billingAddressForm" class="kp-legacy-checkout__guest-billing-form" data-kp-manual-billing-panel<?php echo $sameBillingShipping ? ' hidden' : ''; ?>>
                                        <label for="billingAddress"><?php esc_html_e('Address Line 1', 'krepling-pay-for-woocommerce'); ?></label>
                                        <input
                                            id="billingAddress"
                                            type="text"
                                            class="kp-legacy-checkout__input filladdress-input"
                                            autocomplete="billing address-line1"
                                            maxlength="120"
                                            placeholder="<?php esc_attr_e('Street Address', 'krepling-pay-for-woocommerce'); ?>"
                                            value="<?php echo esc_attr((string) ($manualBilling['line1'] ?? '')); ?>"
                                            data-kp-billing-line1
                                        >

                                        <div class="add_additional_billingAddress kp-legacy-checkout__guest-action-row" data-kp-billing-line2-toggle-row<?php echo empty($manualBilling['line2']) ? '' : ' hidden'; ?>>
                                            <button type="button" class="common_btn kp-legacy-checkout__guest-action" id="additional_billingAddress" data-kp-billing-line2-toggle>
                                                <?php esc_html_e('+ Add an additional billing address', 'krepling-pay-for-woocommerce'); ?>
                                            </button>
                                        </div>

                                        <div class="optional_billing_address kp-legacy-checkout__field kp-legacy-checkout__field--wide" data-kp-billing-line2-field<?php echo empty($manualBilling['line2']) ? ' hidden' : ''; ?>>
                                            <label for="billingAddress1"><?php esc_html_e('Address Line 2 (Optional)', 'krepling-pay-for-woocommerce'); ?></label>
                                            <input
                                                id="billingAddress1"
                                                type="text"
                                                class="kp-legacy-checkout__input filladdress-input"
                                                autocomplete="billing address-line2"
                                                maxlength="120"
                                                placeholder="<?php esc_attr_e('Street Address (Optional)', 'krepling-pay-for-woocommerce'); ?>"
                                                value="<?php echo esc_attr((string) ($manualBilling['line2'] ?? '')); ?>"
                                                data-kp-billing-line2
                                            >
                                        </div>

                                        <div class="kp-legacy-checkout__guest-address-row kp-legacy-checkout__guest-address-row--compact">
                                            <div class="kp-legacy-checkout__field">
                                                <label for="billing-countryManually"><?php esc_html_e('Country', 'krepling-pay-for-woocommerce'); ?></label>
                                                <div class="state-select country1" id="billingCountry">
                                                    <select
                                                        id="countryManually"
                                                        class="kp-legacy-checkout__input"
                                                        autocomplete="billing country"
                                                        data-kp-billing-country
                                                    >
                                                        <option value=""><?php esc_html_e('Select a country', 'krepling-pay-for-woocommerce'); ?></option>
                                                        <?php foreach ($countryOptions as $countryOption) : ?>
                                                            <?php
                                                            $countryCode = strtoupper((string) ($countryOption['code'] ?? ''));
                                                            $countryLabel = (string) ($countryOption['label'] ?? '');
                                                            ?>
                                                            <option value="<?php echo esc_attr($countryCode); ?>"<?php selected(strtoupper((string) ($manualBilling['country'] ?? '')), $countryCode); ?>>
                                                                <?php echo esc_html($countryLabel); ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </select>
                                                </div>
                                            </div>

                                            <div class="kp-legacy-checkout__field">
                                                <label for="billingZip"><?php esc_html_e('Zip Code', 'krepling-pay-for-woocommerce'); ?></label>
                                                <input
                                                    id="billingZip"
                                                    type="text"
                                                    class="kp-legacy-checkout__input"
                                                    autocomplete="billing postal-code"
                                                    maxlength="20"
                                                    placeholder="<?php esc_attr_e('e.g. 12345', 'krepling-pay-for-woocommerce'); ?>"
                                                    value="<?php echo esc_attr((string) ($manualBilling['zip'] ?? '')); ?>"
                                                    data-kp-billing-zip
                                                >
                                            </div>
                                        </div>

                                        <div class="kp-legacy-checkout__guest-address-row kp-legacy-checkout__guest-address-row--compact">
                                            <div class="kp-legacy-checkout__field">
                                                <label for="billingState"><?php esc_html_e('State', 'krepling-pay-for-woocommerce'); ?></label>
                                                <input
                                                    id="billingState"
                                                    type="text"
                                                    class="kp-legacy-checkout__input"
                                                    autocomplete="billing address-level1"
                                                    placeholder="<?php esc_attr_e('State', 'krepling-pay-for-woocommerce'); ?>"
                                                    value="<?php echo esc_attr((string) ($manualBilling['state'] ?? '')); ?>"
                                                    data-kp-billing-state
                                                >
                                            </div>

                                            <div class="kp-legacy-checkout__field">
                                                <label for="billingCity"><?php esc_html_e('City', 'krepling-pay-for-woocommerce'); ?></label>
                                                <input
                                                    id="billingCity"
                                                    type="text"
                                                    class="kp-legacy-checkout__input filladdress-input"
                                                    autocomplete="billing address-level2"
                                                    maxlength="120"
                                                    placeholder="<?php esc_attr_e('City', 'krepling-pay-for-woocommerce'); ?>"
                                                    value="<?php echo esc_attr((string) ($manualBilling['city'] ?? '')); ?>"
                                                    data-kp-billing-city
                                                >
                                            </div>
                                        </div>
                                    </form>
                                </div>
                            <?php endif; ?>
                        <?php elseif ($showSavedPaymentMethods) : ?>
                            <p class="kp-legacy-checkout__muted"><?php esc_html_e('New-card entry is temporarily unavailable because hosted fields are not configured. Saved-card checkout is still available.', 'krepling-pay-for-woocommerce'); ?></p>
                        <?php endif; ?>

                        <?php if (!$isAuthenticated && $canUseHostedFields) : ?>
                            <div class="kp-legacy-checkout__guest-save-payment">
                                <div class="kp-legacy-checkout__guest-save-payment-copy">
                                    <strong><?php esc_html_e('Save Payment Details', 'krepling-pay-for-woocommerce'); ?></strong>
                                    <span><?php esc_html_e('one-click checkout experience', 'krepling-pay-for-woocommerce'); ?></span>
                                </div>
                                <label class="kp-legacy-checkout__wallet-toggle kp-legacy-checkout__wallet-toggle--guest">
                                    <input
                                        type="checkbox"
                                        value="1"
                                        aria-label="<?php esc_attr_e('Save payment details', 'krepling-pay-for-woocommerce'); ?>"
                                        <?php checked($guestSavePaymentEnabled); ?>
                                        data-kp-save-payment-toggle
                                    >
                                </label>
                            </div>
                        <?php endif; ?>

                        <p class="kp-legacy-checkout__error" data-kp-payment-error hidden></p>
                        <p class="kp-legacy-checkout__status" data-kp-payment-status hidden></p>

                        <div class="kp-legacy-checkout__actions">
                            <?php if ($usesStandardCheckout) : ?>
                                <p class="kp-legacy-checkout__notice kp-legacy-checkout__bridge-note">
                                    <?php esc_html_e('Review the Krepling payment details above, then use WooCommerce\'s Place order button to start or update the subscription.', 'krepling-pay-for-woocommerce'); ?>
                                </p>
                            <?php else : ?>
                                <button
                                    id="btnFirstStep"
                                    type="button"
                                    class="kp-legacy-checkout__button"
                                    data-kp-payment-submit
                                data-kp-payment-order-id="<?php echo esc_attr((string) ($checkout['pay_order_id'] ?? 0)); ?>"
                            >
                                <?php
                                echo !empty($checkout['is_pay_page'])
                                    ? esc_html__('Pay now', 'krepling-pay-for-woocommerce')
                                    : esc_html__('Pay securely', 'krepling-pay-for-woocommerce');
                                ?>
                            </button>
                            <?php endif; ?>
                        </div>

                    <?php else : ?>
                        <p class="kp-legacy-checkout__error">
                            <?php esc_html_e('Hosted card fields are not available because the Krepling hosted-fields configuration is incomplete.', 'krepling-pay-for-woocommerce'); ?>
                        </p>
                    <?php endif; ?>
                </section>
            </div>
        </div>
        <?php echo wp_kses_post(krepling_get_powered_footer_markup(['context' => 'legacy', 'class' => 'kp-legacy-checkout__shell-footer'])); ?>
        </div>
        <?php if ($hasSettingsSurface) : ?>
            <?php
            $initialReviewDevices = isset($wallet['review_devices']) && is_array($wallet['review_devices']) ? $wallet['review_devices'] : [];
            $currentDeviceSummary = trim(implode(' • ', array_filter([
                (string) ($wallet['current_browser_name'] ?? ''),
                (string) ($wallet['current_device_location'] ?? ''),
            ])));
            ?>
            <div class="kp-legacy-checkout__view kp-legacy-checkout__view--settings" data-kp-settings-view hidden>
                <div class="kp-legacy-checkout__settings-brand-row">
                    <?php if (!empty($branding['logo_url'])) : ?>
                        <img
                            class="kp-legacy-checkout__brand-mark"
                            src="<?php echo esc_url($branding['logo_url']); ?>"
                            alt="<?php echo esc_attr($branding['title'] ?? __('Krepling Pay', 'krepling-pay-for-woocommerce')); ?>"
                        >
                    <?php endif; ?>
                </div>

                <div class="kp-legacy-checkout__settings-wallet-root" data-kp-wallet-root>
                    <section class="kp-legacy-checkout__settings-panel kp-legacy-checkout__settings-panel--home" data-kp-settings-page="home">
                        <button type="button" class="kp-legacy-checkout__settings-back-link" data-kp-close-settings>
                            <span aria-hidden="true">‹</span>
                            <span><?php esc_html_e('Account Settings', 'krepling-pay-for-woocommerce'); ?></span>
                        </button>

                        <div class="kp-legacy-checkout__settings-divider" aria-hidden="true"></div>

                        <div class="kp-legacy-checkout__settings-group">
                            <span class="kp-legacy-checkout__settings-group-label"><?php esc_html_e('Password and Security', 'krepling-pay-for-woocommerce'); ?></span>

                            <button type="button" class="kp-legacy-checkout__settings-card-button" data-kp-settings-target="password">
                                <span class="kp-legacy-checkout__settings-card-copy">
                                    <strong><?php esc_html_e('Change Password', 'krepling-pay-for-woocommerce'); ?></strong>
                                    <span><?php esc_html_e('Update your login password.', 'krepling-pay-for-woocommerce'); ?></span>
                                </span>
                                <span class="kp-legacy-checkout__settings-card-arrow" aria-hidden="true">›</span>
                            </button>

                            <button type="button" class="kp-legacy-checkout__settings-card-button" data-kp-settings-target="authentication">
                                <span class="kp-legacy-checkout__settings-card-copy">
                                    <strong><?php esc_html_e('Two-Factor Authentication', 'krepling-pay-for-woocommerce'); ?></strong>
                                    <span><?php esc_html_e('Update your security method.', 'krepling-pay-for-woocommerce'); ?></span>
                                </span>
                                <span class="kp-legacy-checkout__settings-card-arrow" aria-hidden="true">›</span>
                            </button>

                            <button type="button" class="kp-legacy-checkout__settings-card-button" data-kp-settings-target="loggedin">
                                <span class="kp-legacy-checkout__settings-card-copy">
                                    <strong><?php esc_html_e('Where you’re logged in', 'krepling-pay-for-woocommerce'); ?></strong>
                                    <span><?php esc_html_e('Keep your account safe by reviewing your login activity.', 'krepling-pay-for-woocommerce'); ?></span>
                                </span>
                                <span class="kp-legacy-checkout__settings-card-arrow" aria-hidden="true">›</span>
                            </button>
                        </div>

                        <div class="kp-legacy-checkout__settings-group">
                            <span class="kp-legacy-checkout__settings-group-label"><?php esc_html_e('Preferences', 'krepling-pay-for-woocommerce'); ?></span>

                            <div class="kp-legacy-checkout__settings-toggle-card">
                                <div class="kp-legacy-checkout__settings-card-copy">
                                    <strong><?php esc_html_e('Save Payment Details', 'krepling-pay-for-woocommerce'); ?></strong>
                                    <span><?php esc_html_e('Bypass confirming your billing profile and instantly check out.', 'krepling-pay-for-woocommerce'); ?></span>
                                </div>
                                <label class="kp-legacy-checkout__wallet-toggle kp-legacy-checkout__wallet-toggle--compact">
                                    <input
                                        type="checkbox"
                                        value="1"
                                        aria-label="<?php esc_attr_e('Save payment details', 'krepling-pay-for-woocommerce'); ?>"
                                        <?php checked(!empty($wallet['save_payment_details_enabled'])); ?>
                                        data-kp-wallet-save-payment
                                    >
                                </label>
                            </div>

                            <p class="kp-legacy-checkout__status" data-kp-wallet-preferences-status hidden></p>
                            <p class="kp-legacy-checkout__error" data-kp-wallet-preferences-error hidden></p>
                        </div>

                        <div class="kp-legacy-checkout__settings-group">
                            <span class="kp-legacy-checkout__settings-group-label"><?php esc_html_e('Login', 'krepling-pay-for-woocommerce'); ?></span>

                            <button type="button" class="kp-legacy-checkout__settings-card-button" data-kp-settings-target="logout">
                                <span class="kp-legacy-checkout__settings-card-copy">
                                    <strong><?php esc_html_e('Log out', 'krepling-pay-for-woocommerce'); ?></strong>
                                    <span><?php esc_html_e('Unauthorize and sign out of this device.', 'krepling-pay-for-woocommerce'); ?></span>
                                </span>
                                <span class="kp-legacy-checkout__settings-card-arrow" aria-hidden="true">›</span>
                            </button>

                            <button type="button" class="kp-legacy-checkout__settings-card-button" data-kp-settings-target="delete">
                                <span class="kp-legacy-checkout__settings-card-copy">
                                    <strong><?php esc_html_e('Delete Account', 'krepling-pay-for-woocommerce'); ?></strong>
                                    <span><?php esc_html_e('Permanently close your account.', 'krepling-pay-for-woocommerce'); ?></span>
                                </span>
                                <span class="kp-legacy-checkout__settings-card-arrow" aria-hidden="true">›</span>
                            </button>
                        </div>
                    </section>

                    <section class="kp-legacy-checkout__settings-panel kp-legacy-checkout__settings-panel--authentication" data-kp-settings-page="authentication" hidden>
                        <button type="button" class="kp-legacy-checkout__settings-back-link" data-kp-settings-home>
                            <span aria-hidden="true">‹</span>
                            <span><?php esc_html_e('Two-Factor Authentication', 'krepling-pay-for-woocommerce'); ?></span>
                        </button>

                        <div class="kp-legacy-checkout__settings-divider" aria-hidden="true"></div>

                        <div class="kp-legacy-checkout__settings-auth-list">
                            <article class="kp-legacy-checkout__settings-auth-item">
                                <div class="kp-legacy-checkout__settings-auth-head">
                                    <div class="kp-legacy-checkout__settings-auth-copy">
                                        <h4>
                                            <?php esc_html_e('Text message', 'krepling-pay-for-woocommerce'); ?>
                                            <?php if (!empty($wallet['phone_is_default'])) : ?>
                                                <span class="kp-legacy-checkout__settings-inline-state"><?php esc_html_e('(Default)', 'krepling-pay-for-woocommerce'); ?></span>
                                            <?php endif; ?>
                                            <?php if (empty($wallet['phone_is_default'])) : ?>
                                                <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-set-default="phone">
                                                    <?php esc_html_e('Set Default', 'krepling-pay-for-woocommerce'); ?>
                                                </button>
                                            <?php endif; ?>
                                        </h4>
                                        <p>
                                            <?php echo esc_html((string) ($wallet['phone'] ?? '')); ?>
                                            <span class="kp-legacy-checkout__settings-inline-links">
                                                <?php if (!empty($wallet['phone_verified'])) : ?>
                                                    <span class="kp-legacy-checkout__settings-inline-link kp-legacy-checkout__settings-inline-link--verified"><?php esc_html_e('Verified', 'krepling-pay-for-woocommerce'); ?></span>
                                                <?php else : ?>
                                                    <span class="kp-legacy-checkout__settings-inline-link"><?php esc_html_e('Not yet verified', 'krepling-pay-for-woocommerce'); ?></span>
                                                    <span class="kp-legacy-checkout__settings-inline-dot">·</span>
                                                    <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-resend-phone"><?php esc_html_e('Resend SMS', 'krepling-pay-for-woocommerce'); ?></button>
                                                <?php endif; ?>
                                            </span>
                                        </p>
                                        <p class="kp-legacy-checkout__muted"><?php esc_html_e('Verification codes are sent by text message.', 'krepling-pay-for-woocommerce'); ?></p>
                                    </div>

                                    <button type="button" class="kp-legacy-checkout__settings-inline-change" data-kp-wallet-change-phone-toggle><?php esc_html_e('Change', 'krepling-pay-for-woocommerce'); ?></button>
                                </div>

                                <div class="kp-legacy-checkout__wallet-inline-panel" data-kp-wallet-phone-panel hidden>
                                    <p class="kp-legacy-checkout__status" data-kp-wallet-phone-status hidden></p>
                                    <p class="kp-legacy-checkout__error" data-kp-wallet-phone-error hidden></p>

                                    <div class="kp-legacy-checkout__wallet-form kp-legacy-checkout__wallet-form--inline">
                                        <div class="kp-legacy-checkout__field">
                                            <label for="kp-wallet-phone-country-code"><?php esc_html_e('Country code', 'krepling-pay-for-woocommerce'); ?></label>
                                            <input
                                                id="kp-wallet-phone-country-code"
                                                type="text"
                                                class="kp-legacy-checkout__input"
                                                inputmode="tel"
                                                autocomplete="tel-country-code"
                                                value="<?php echo esc_attr((string) ($wallet['phone_country_code'] ?? '')); ?>"
                                                data-kp-wallet-phone-country-code
                                            >
                                        </div>

                                        <div class="kp-legacy-checkout__field">
                                            <label for="kp-wallet-phone-number"><?php esc_html_e('New phone number', 'krepling-pay-for-woocommerce'); ?></label>
                                            <input
                                                id="kp-wallet-phone-number"
                                                type="tel"
                                                class="kp-legacy-checkout__input"
                                                inputmode="tel"
                                                autocomplete="tel-national"
                                                placeholder="<?php esc_attr_e('4165550123', 'krepling-pay-for-woocommerce'); ?>"
                                                data-kp-wallet-phone-number
                                            >
                                        </div>
                                    </div>

                                    <div class="kp-legacy-checkout__wallet-inline-actions">
                                        <button type="button" class="kp-legacy-checkout__button" data-kp-wallet-phone-submit><?php esc_html_e('Continue', 'krepling-pay-for-woocommerce'); ?></button>
                                        <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-phone-cancel><?php esc_html_e('Cancel', 'krepling-pay-for-woocommerce'); ?></button>
                                    </div>

                                    <div class="kp-legacy-checkout__wallet-otp" data-kp-wallet-phone-otp-panel hidden>
                                        <p class="kp-legacy-checkout__muted"><?php esc_html_e('Enter the verification code sent to your phone number.', 'krepling-pay-for-woocommerce'); ?></p>
                                        <p class="kp-legacy-checkout__settings-code-target" data-kp-wallet-phone-target></p>

                                        <div class="kp-legacy-checkout__field">
                                            <label for="kp-wallet-phone-otp"><?php esc_html_e('Verification code', 'krepling-pay-for-woocommerce'); ?></label>
                                            <input
                                                id="kp-wallet-phone-otp"
                                                type="text"
                                                class="kp-legacy-checkout__input"
                                                inputmode="numeric"
                                                maxlength="6"
                                                placeholder="<?php esc_attr_e('123456', 'krepling-pay-for-woocommerce'); ?>"
                                                data-kp-wallet-phone-otp
                                            >
                                        </div>

                                        <div class="kp-legacy-checkout__wallet-inline-actions">
                                            <button type="button" class="kp-legacy-checkout__button" data-kp-wallet-phone-verify><?php esc_html_e('Verify phone', 'krepling-pay-for-woocommerce'); ?></button>
                                            <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-phone-resend><?php esc_html_e('Send again', 'krepling-pay-for-woocommerce'); ?></button>
                                        </div>
                                    </div>
                                </div>
                            </article>

                            <article class="kp-legacy-checkout__settings-auth-item">
                                <div class="kp-legacy-checkout__settings-auth-head">
                                    <div class="kp-legacy-checkout__settings-auth-copy">
                                        <h4>
                                            <?php esc_html_e('Email Verification', 'krepling-pay-for-woocommerce'); ?>
                                            <?php if (!empty($wallet['email_is_default'])) : ?>
                                                <span class="kp-legacy-checkout__settings-inline-state"><?php esc_html_e('(Default)', 'krepling-pay-for-woocommerce'); ?></span>
                                            <?php endif; ?>
                                            <?php if (empty($wallet['email_is_default'])) : ?>
                                                <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-set-default="email">
                                                    <?php esc_html_e('Set Default', 'krepling-pay-for-woocommerce'); ?>
                                                </button>
                                            <?php endif; ?>
                                        </h4>
                                        <p>
                                            <?php echo esc_html((string) ($wallet['email'] ?? '')); ?>
                                            <span class="kp-legacy-checkout__settings-inline-links">
                                                <span class="kp-legacy-checkout__settings-inline-link<?php echo !empty($wallet['email_verified']) ? ' kp-legacy-checkout__settings-inline-link--verified' : ''; ?>">
                                                    <?php echo !empty($wallet['email_verified']) ? esc_html__('Verified', 'krepling-pay-for-woocommerce') : esc_html__('Needs verification', 'krepling-pay-for-woocommerce'); ?>
                                                </span>
                                            </span>
                                        </p>
                                        <p class="kp-legacy-checkout__muted"><?php esc_html_e('Verification codes are sent by email.', 'krepling-pay-for-woocommerce'); ?></p>
                                    </div>

                                    <button type="button" class="kp-legacy-checkout__settings-inline-change" data-kp-wallet-change-email-toggle><?php esc_html_e('Change', 'krepling-pay-for-woocommerce'); ?></button>
                                </div>

                                <div class="kp-legacy-checkout__wallet-inline-panel" data-kp-wallet-email-panel hidden>
                                    <p class="kp-legacy-checkout__status" data-kp-wallet-email-status hidden></p>
                                    <p class="kp-legacy-checkout__error" data-kp-wallet-email-error hidden></p>

                                    <div class="kp-legacy-checkout__wallet-form kp-legacy-checkout__wallet-form--inline">
                                        <div class="kp-legacy-checkout__field kp-legacy-checkout__field--wide">
                                            <label for="kp-wallet-email-address"><?php esc_html_e('New email address', 'krepling-pay-for-woocommerce'); ?></label>
                                            <input
                                                id="kp-wallet-email-address"
                                                type="email"
                                                class="kp-legacy-checkout__input"
                                                autocomplete="email"
                                                placeholder="<?php esc_attr_e('john.doe@example.com', 'krepling-pay-for-woocommerce'); ?>"
                                                data-kp-wallet-email-address
                                            >
                                        </div>
                                    </div>

                                    <div class="kp-legacy-checkout__wallet-inline-actions">
                                        <button type="button" class="kp-legacy-checkout__button" data-kp-wallet-email-submit><?php esc_html_e('Continue', 'krepling-pay-for-woocommerce'); ?></button>
                                        <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-email-cancel><?php esc_html_e('Cancel', 'krepling-pay-for-woocommerce'); ?></button>
                                    </div>

                                    <div class="kp-legacy-checkout__wallet-otp" data-kp-wallet-email-otp-panel hidden>
                                        <p class="kp-legacy-checkout__muted"><?php esc_html_e('Enter the verification code sent to your email address.', 'krepling-pay-for-woocommerce'); ?></p>
                                        <p class="kp-legacy-checkout__settings-code-target" data-kp-wallet-email-target></p>

                                        <div class="kp-legacy-checkout__field">
                                            <label for="kp-wallet-email-otp"><?php esc_html_e('Verification code', 'krepling-pay-for-woocommerce'); ?></label>
                                            <input
                                                id="kp-wallet-email-otp"
                                                type="text"
                                                class="kp-legacy-checkout__input"
                                                inputmode="numeric"
                                                maxlength="6"
                                                placeholder="<?php esc_attr_e('123456', 'krepling-pay-for-woocommerce'); ?>"
                                                data-kp-wallet-email-otp
                                            >
                                        </div>

                                        <div class="kp-legacy-checkout__wallet-inline-actions">
                                            <button type="button" class="kp-legacy-checkout__button" data-kp-wallet-email-verify><?php esc_html_e('Verify email', 'krepling-pay-for-woocommerce'); ?></button>
                                            <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-email-resend><?php esc_html_e('Send again', 'krepling-pay-for-woocommerce'); ?></button>
                                        </div>
                                    </div>
                                </div>
                            </article>
                        </div>

                        <p class="kp-legacy-checkout__status" data-kp-wallet-method-status hidden></p>
                        <p class="kp-legacy-checkout__error" data-kp-wallet-method-error hidden></p>
                    </section>

                    <section class="kp-legacy-checkout__settings-panel kp-legacy-checkout__settings-panel--password" data-kp-settings-page="password" hidden>
                        <button type="button" class="kp-legacy-checkout__settings-back-link" data-kp-settings-home>
                            <span aria-hidden="true">‹</span>
                            <span><?php esc_html_e('Change Password', 'krepling-pay-for-woocommerce'); ?></span>
                        </button>

                        <div class="kp-legacy-checkout__settings-divider" aria-hidden="true"></div>

                        <div class="kp-legacy-checkout__settings-page-copy kp-legacy-checkout__settings-page-copy--narrow">
                            <p><?php esc_html_e('You’ll be logged out of all sessions except this one to protect your account if anyone is trying to gain access.', 'krepling-pay-for-woocommerce'); ?></p>
                            <p><?php esc_html_e('Your password must be at least six characters and should include a combination of numbers, letters and special characters (!$@%).', 'krepling-pay-for-woocommerce'); ?></p>
                        </div>

                        <p class="kp-legacy-checkout__error" data-kp-wallet-password-error hidden></p>
                        <p class="kp-legacy-checkout__status" data-kp-wallet-password-status hidden></p>

                        <div class="kp-legacy-checkout__settings-form-stack">
                            <div class="kp-legacy-checkout__field">
                                <input
                                    id="kp-wallet-old-password"
                                    type="password"
                                    class="kp-legacy-checkout__input"
                                    autocomplete="current-password"
                                    placeholder="<?php esc_attr_e('Current Password', 'krepling-pay-for-woocommerce'); ?>"
                                    data-kp-wallet-old-password
                                >
                            </div>

                            <div class="kp-legacy-checkout__field">
                                <input
                                    id="kp-wallet-new-password"
                                    type="password"
                                    class="kp-legacy-checkout__input"
                                    autocomplete="new-password"
                                    placeholder="<?php esc_attr_e('New Password', 'krepling-pay-for-woocommerce'); ?>"
                                    data-kp-wallet-new-password
                                >
                            </div>

                            <div class="kp-legacy-checkout__field">
                                <input
                                    id="kp-wallet-confirm-password"
                                    type="password"
                                    class="kp-legacy-checkout__input"
                                    autocomplete="new-password"
                                    placeholder="<?php esc_attr_e('Retype Password', 'krepling-pay-for-woocommerce'); ?>"
                                    data-kp-wallet-confirm-password
                                >
                            </div>
                        </div>

                        <button type="button" class="kp-legacy-checkout__settings-link-button" data-kp-wallet-forgot-password>
                            <?php esc_html_e('Forgotten your password?', 'krepling-pay-for-woocommerce'); ?>
                        </button>

                        <div class="kp-legacy-checkout__settings-confirm-actions kp-legacy-checkout__settings-confirm-actions--single">
                            <button type="button" class="kp-legacy-checkout__button" data-kp-wallet-password-submit>
                                <?php esc_html_e('Change Password', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                        </div>
                    </section>

                    <section class="kp-legacy-checkout__settings-panel kp-legacy-checkout__settings-panel--loggedin" data-kp-settings-page="loggedin" hidden>
                        <button type="button" class="kp-legacy-checkout__settings-back-link" data-kp-settings-home>
                            <span aria-hidden="true">‹</span>
                            <span><?php esc_html_e('Where You’re Logged In', 'krepling-pay-for-woocommerce'); ?></span>
                        </button>

                        <div class="kp-legacy-checkout__settings-divider" aria-hidden="true"></div>

                        <div class="kp-legacy-checkout__settings-alert-strip">
                            <span class="kp-legacy-checkout__settings-alert-icon" aria-hidden="true">!</span>
                            <p>
                                <?php esc_html_e('We detect unrecognized logins.', 'krepling-pay-for-woocommerce'); ?>
                                <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-settings-target="reviewdevices"><?php esc_html_e('Review devices', 'krepling-pay-for-woocommerce'); ?></button>
                            </p>
                        </div>

                        <button type="button" class="kp-legacy-checkout__settings-row-button" data-kp-settings-target="loginalerts">
                            <span class="kp-legacy-checkout__settings-row-copy">
                                <strong><?php esc_html_e('Login Alerts', 'krepling-pay-for-woocommerce'); ?></strong>
                                <span><?php esc_html_e('Manage how you’d like to be notified about unrecognized logins to your account.', 'krepling-pay-for-woocommerce'); ?></span>
                            </span>
                            <span class="kp-legacy-checkout__settings-card-arrow" aria-hidden="true">›</span>
                        </button>

                        <div class="kp-legacy-checkout__settings-device-strip">
                            <span class="kp-legacy-checkout__settings-device-icon" aria-hidden="true"></span>
                            <div class="kp-legacy-checkout__settings-device-copy">
                                <strong><?php echo esc_html((string) ($wallet['current_browser_name'] ?: __('Current browser', 'krepling-pay-for-woocommerce'))); ?></strong>
                                <span>
                                    <?php echo esc_html((string) ($wallet['current_device_location'] ?: __('Current location', 'krepling-pay-for-woocommerce'))); ?>
                                    <span class="kp-legacy-checkout__settings-inline-dot">·</span>
                                    <span class="kp-legacy-checkout__settings-inline-link kp-legacy-checkout__settings-inline-link--verified"><?php esc_html_e('This device', 'krepling-pay-for-woocommerce'); ?></span>
                                </span>
                            </div>
                        </div>

                        <p class="kp-legacy-checkout__status" data-kp-wallet-sessions-status hidden></p>
                        <p class="kp-legacy-checkout__error" data-kp-wallet-sessions-error hidden></p>

                        <div class="kp-legacy-checkout__settings-group kp-legacy-checkout__settings-group--sessions">
                            <div class="kp-legacy-checkout__settings-subhead">
                                <strong><?php esc_html_e('Other logins', 'krepling-pay-for-woocommerce'); ?></strong>
                                <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-session-select-all><?php esc_html_e('Select all', 'krepling-pay-for-woocommerce'); ?></button>
                            </div>

                            <div class="kp-legacy-checkout__wallet-session-list" data-kp-wallet-session-list>
                                <?php foreach ($initialReviewDevices as $device) : ?>
                                    <article class="kp-legacy-checkout__wallet-session-item" data-kp-wallet-device-id="<?php echo esc_attr((string) ($device['id'] ?? 0)); ?>">
                                        <div class="kp-legacy-checkout__wallet-review-copy">
                                            <strong><?php echo esc_html((string) ($device['device_name'] ?? __('Unknown device', 'krepling-pay-for-woocommerce'))); ?></strong>
                                            <span><?php echo esc_html(trim(implode(' • ', array_filter([
                                                (string) ($device['location'] ?? ''),
                                                (string) ($device['time'] ?? ''),
                                            ])))); ?></span>
                                        </div>
                                        <label class="kp-legacy-checkout__wallet-session-check">
                                            <input type="checkbox" value="<?php echo esc_attr((string) ($device['id'] ?? 0)); ?>" data-kp-wallet-session-checkbox>
                                            <span><?php esc_html_e('Select', 'krepling-pay-for-woocommerce'); ?></span>
                                        </label>
                                    </article>
                                <?php endforeach; ?>
                            </div>

                            <p class="kp-legacy-checkout__muted"<?php echo !empty($initialReviewDevices) ? ' hidden' : ''; ?> data-kp-wallet-session-empty>
                                <?php esc_html_e('No other active sessions are currently listed.', 'krepling-pay-for-woocommerce'); ?>
                            </p>

                            <div class="kp-legacy-checkout__settings-confirm-actions kp-legacy-checkout__settings-confirm-actions--single">
                                <button type="button" class="kp-legacy-checkout__button" data-kp-wallet-session-logout disabled><?php esc_html_e('Log Out', 'krepling-pay-for-woocommerce'); ?></button>
                            </div>
                        </div>
                    </section>

                    <section class="kp-legacy-checkout__settings-panel kp-legacy-checkout__settings-panel--login-alerts" data-kp-settings-page="loginalerts" hidden>
                        <button type="button" class="kp-legacy-checkout__settings-back-link" data-kp-settings-target="loggedin">
                            <span aria-hidden="true">‹</span>
                            <span><?php esc_html_e('Login Alerts', 'krepling-pay-for-woocommerce'); ?></span>
                        </button>

                        <div class="kp-legacy-checkout__settings-divider" aria-hidden="true"></div>

                        <div class="kp-legacy-checkout__settings-auth-list kp-legacy-checkout__settings-auth-list--alerts">
                            <article class="kp-legacy-checkout__settings-auth-item">
                                <div class="kp-legacy-checkout__settings-auth-head">
                                    <div class="kp-legacy-checkout__settings-auth-copy">
                                        <h4><?php esc_html_e('Email', 'krepling-pay-for-woocommerce'); ?></h4>
                                        <p>
                                            <?php echo esc_html((string) ($wallet['email'] ?? '')); ?>
                                            <span class="kp-legacy-checkout__settings-inline-links">
                                                <span class="kp-legacy-checkout__settings-inline-link kp-legacy-checkout__settings-inline-link--verified"><?php esc_html_e('Always on', 'krepling-pay-for-woocommerce'); ?></span>
                                            </span>
                                        </p>
                                    </div>
                                </div>
                            </article>

                            <article class="kp-legacy-checkout__settings-auth-item">
                                <div class="kp-legacy-checkout__settings-auth-head">
                                    <div class="kp-legacy-checkout__settings-auth-copy">
                                        <h4><?php esc_html_e('SMS', 'krepling-pay-for-woocommerce'); ?></h4>
                                        <p><?php echo esc_html((string) ($wallet['phone'] ?? '')); ?></p>
                                    </div>

                                    <label class="kp-legacy-checkout__wallet-toggle kp-legacy-checkout__wallet-toggle--compact">
                                        <input
                                            type="checkbox"
                                            value="1"
                                            aria-label="<?php esc_attr_e('SMS login alerts', 'krepling-pay-for-woocommerce'); ?>"
                                            <?php checked(!empty($wallet['sms_login_alert_enabled'])); ?>
                                            data-kp-wallet-sms-alerts
                                        >
                                    </label>
                                </div>
                            </article>
                        </div>

                        <p class="kp-legacy-checkout__status" data-kp-wallet-login-alerts-status hidden></p>
                        <p class="kp-legacy-checkout__error" data-kp-wallet-login-alerts-error hidden></p>
                    </section>

                    <section class="kp-legacy-checkout__settings-panel kp-legacy-checkout__settings-panel--reviewdevices" data-kp-settings-page="reviewdevices" hidden>
                        <button type="button" class="kp-legacy-checkout__settings-back-link" data-kp-settings-target="loggedin">
                            <span aria-hidden="true">‹</span>
                            <span><?php esc_html_e('Unrecognized Logins', 'krepling-pay-for-woocommerce'); ?></span>
                        </button>

                        <div class="kp-legacy-checkout__settings-divider" aria-hidden="true"></div>

                        <div class="kp-legacy-checkout__settings-page-copy kp-legacy-checkout__settings-page-copy--narrow">
                            <p><?php esc_html_e('If you don’t recognize a login, we’ll help you log out and secure your account.', 'krepling-pay-for-woocommerce'); ?></p>
                        </div>

                        <strong class="kp-legacy-checkout__settings-section-heading"><?php esc_html_e('Do you recognize these logins?', 'krepling-pay-for-woocommerce'); ?></strong>

                        <div class="kp-legacy-checkout__settings-inline-actions">
                            <button type="button" class="kp-legacy-checkout__settings-inline-action" data-kp-wallet-review-refresh><?php esc_html_e('Refresh devices', 'krepling-pay-for-woocommerce'); ?></button>
                        </div>

                        <p class="kp-legacy-checkout__status" data-kp-wallet-review-status hidden></p>
                        <p class="kp-legacy-checkout__error" data-kp-wallet-review-error hidden></p>

                        <div class="kp-legacy-checkout__wallet-review-list" data-kp-wallet-review-list>
                            <?php foreach ($initialReviewDevices as $device) : ?>
                                <article class="kp-legacy-checkout__wallet-review-item" data-kp-wallet-device-id="<?php echo esc_attr((string) ($device['id'] ?? 0)); ?>">
                                    <div class="kp-legacy-checkout__wallet-review-copy">
                                        <strong><?php echo esc_html((string) ($device['device_name'] ?? __('Unknown device', 'krepling-pay-for-woocommerce'))); ?></strong>
                                        <span><?php echo esc_html(trim(implode(' • ', array_filter([
                                            (string) ($device['location'] ?? ''),
                                            (string) ($device['time'] ?? ''),
                                        ])))); ?></span>
                                    </div>
                                    <div class="kp-legacy-checkout__wallet-inline-actions">
                                        <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-wallet-device-action="logout" data-kp-wallet-device-id="<?php echo esc_attr((string) ($device['id'] ?? 0)); ?>"><?php esc_html_e('This Wasn’t Me', 'krepling-pay-for-woocommerce'); ?></button>
                                        <button type="button" class="kp-legacy-checkout__button kp-legacy-checkout__button--secondary" data-kp-wallet-device-action="trust" data-kp-wallet-device-id="<?php echo esc_attr((string) ($device['id'] ?? 0)); ?>"><?php esc_html_e('This Was Me', 'krepling-pay-for-woocommerce'); ?></button>
                                    </div>
                                </article>
                            <?php endforeach; ?>
                        </div>

                        <p class="kp-legacy-checkout__muted"<?php echo !empty($initialReviewDevices) ? ' hidden' : ''; ?> data-kp-wallet-review-empty>
                            <?php esc_html_e('No unrecognized logins are waiting for review.', 'krepling-pay-for-woocommerce'); ?>
                        </p>
                    </section>

                    <section class="kp-legacy-checkout__settings-panel kp-legacy-checkout__settings-panel--logout" data-kp-settings-page="logout" hidden>
                        <button type="button" class="kp-legacy-checkout__settings-back-link" data-kp-settings-home>
                            <span aria-hidden="true">‹</span>
                            <span><?php esc_html_e('Log Out', 'krepling-pay-for-woocommerce'); ?></span>
                        </button>

                        <div class="kp-legacy-checkout__settings-divider" aria-hidden="true"></div>

                        <div class="kp-legacy-checkout__settings-page-copy kp-legacy-checkout__settings-page-copy--narrow">
                            <p><?php esc_html_e('Logging out will unauthorize this device.', 'krepling-pay-for-woocommerce'); ?></p>
                        </div>

                        <p class="kp-legacy-checkout__status" data-kp-wallet-logout-status hidden></p>
                        <p class="kp-legacy-checkout__error" data-kp-wallet-logout-error hidden></p>

                        <div class="kp-legacy-checkout__settings-confirm-actions">
                            <button type="button" class="kp-legacy-checkout__button" data-kp-wallet-logout>
                                <?php esc_html_e('Confirm', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                            <button type="button" class="kp-legacy-checkout__settings-inline-change" data-kp-settings-home>
                                <?php esc_html_e('Cancel', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                        </div>
                    </section>

                    <section class="kp-legacy-checkout__settings-panel kp-legacy-checkout__settings-panel--delete" data-kp-settings-page="delete" hidden>
                        <button type="button" class="kp-legacy-checkout__settings-back-link" data-kp-settings-home>
                            <span aria-hidden="true">‹</span>
                            <span><?php esc_html_e('Delete Account', 'krepling-pay-for-woocommerce'); ?></span>
                        </button>

                        <div class="kp-legacy-checkout__settings-divider" aria-hidden="true"></div>

                        <div class="kp-legacy-checkout__settings-page-copy kp-legacy-checkout__settings-page-copy--narrow">
                            <p class="kp-legacy-checkout__settings-danger-copy"><?php esc_html_e('Deleting your account will result in permanent closure and the irreversible loss of all your data.', 'krepling-pay-for-woocommerce'); ?></p>
                        </div>

                        <p class="kp-legacy-checkout__status" data-kp-wallet-danger-status hidden></p>
                        <p class="kp-legacy-checkout__error" data-kp-wallet-danger-error hidden></p>

                        <div class="kp-legacy-checkout__settings-confirm-actions">
                            <button type="button" class="kp-legacy-checkout__button" data-kp-wallet-delete-account>
                                <?php esc_html_e('Confirm', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                            <button type="button" class="kp-legacy-checkout__settings-inline-change" data-kp-settings-home>
                                <?php esc_html_e('Cancel', 'krepling-pay-for-woocommerce'); ?>
                            </button>
                        </div>
                    </section>
                </div>

                <?php echo wp_kses_post(krepling_get_powered_footer_markup(['context' => 'legacy', 'class' => 'kp-legacy-checkout__shell-footer'])); ?>
            </div>
        <?php endif; ?>
    </div>

    <script type="application/json" data-kp-view-model>
        <?php echo wp_json_encode($viewModel); ?>
    </script>

<?php // phpcs:enable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound ?>
</div>
