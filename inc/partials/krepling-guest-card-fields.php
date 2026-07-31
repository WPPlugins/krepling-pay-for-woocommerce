<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to this include file.

$krepling_card_context = isset($args['context']) ? sanitize_key((string) $args['context']) : 'legacy';
$krepling_card_title = isset($args['title']) ? trim((string) $args['title']) : '';
$krepling_use_hosted_fields = !empty($args['hosted_fields']);
$krepling_card_classes = 'krepling-guest-card-fields';
$krepling_card_classes .= 'blocks' === $krepling_card_context
    ? ' krepling-guest-card-fields--blocks'
    : ' krepling-guest-card-fields--legacy';
if ($krepling_use_hosted_fields) {
    $krepling_card_classes .= ' krepling-guest-card-fields--hosted';
}
?>
<div
    id="card_holder_group"
    class="<?php echo esc_attr($krepling_card_classes); ?>"
    <?php if ($krepling_use_hosted_fields) : ?>
        data-krepling-hosted-fields="1"
    <?php endif; ?>
>
    <?php if ('' !== $krepling_card_title) : ?>
        <h3 class="krepling-login-form__title krepling-guest-card-fields__title"><?php echo  esc_html($krepling_card_title); ?></h3>
    <?php endif; ?>
    <div class="card-information">
        <div class="card-info-1">
            <div class="kp-cardfield-mount">
            <?php if ($krepling_use_hosted_fields) : ?>
                <div class="card_label-1">
                    <span class="card_number krepling-hosted-field__label"><?php esc_html_e('Card Number', 'krepling-pay-for-woocommerce'); ?></span>
                </div>
                <div
                    id="krepling-card-number"
                    class="krepling-hosted-field__mount krepling-hosted-field__mount--card-number"
                    data-krepling-hosted-field="cardNumber"
                ></div>
            <?php else : ?>
                <div class="card_label-1">
                    <label for="card" class="card_number">Card Number</label>
                </div>
                <input type="tel" class="form-control card-input" id="card" name="krepling_customer_card_num" maxlength="19" placeholder="1234 1234 1234 1234" autocomplete="off">
            <?php endif; ?>
            <div id="cardlogo" class="unkown">
                <svg width="32" height="21" viewBox="0 0 32 21" fill="none" xmlns="http://www.w3.org/2000/svg">
                    <path d="M0 7H31.56V18.51C31.56 19.8852 30.4452 21 29.07 21H2.49C1.11481 21 0 19.8852 0 18.51V7Z" fill="#BBBBBB"/>
                    <path d="M0 2.49C0 1.11481 1.11481 0 2.49 0H29.07C30.4452 0 31.56 1.11481 31.56 2.49V4H0V2.49Z" fill="#BBBBBB"/>
                    <line x1="3" y1="17" x2="11.1562" y2="17" stroke="#EFEFEF" stroke-width="2"/>
                    <rect x="24" y="14" width="4.53125" height="4.53125" rx="1.5" fill="#EFEFEF"/>
                </svg>
            </div>
            </div>
            <span class="kp-legacy-checkout__error kp-legacy-checkout__field-error" data-kp-field-error="cardNumber" hidden></span>
        </div>
        <div class="card-info-2">
            <?php if ($krepling_use_hosted_fields) : ?>
                <span class="card_number krepling-hosted-field__label"><?php esc_html_e('Expiration Date', 'krepling-pay-for-woocommerce'); ?></span>
                <div
                    id="krepling-expiry"
                    class="krepling-hosted-field__mount krepling-hosted-field__mount--expiry"
                    data-krepling-hosted-field="expiry"
                ></div>
                <span class="kp-legacy-checkout__error kp-legacy-checkout__field-error" data-kp-field-error="expiry" hidden></span>
            <?php else : ?>
                <label for="cardvalidityDateId" class="card_number">Expiration Date</label>
                <input type="tel" maxlength="5" class="form-control numbersOnly" id="cardvalidityDateId" name="krepling_customer_card_expiry" placeholder="MM / YY" autocomplete="off">
            <?php endif; ?>
        </div>
        <div class="card-info-3">
            <div class="kp-cardfield-mount">
            <?php if ($krepling_use_hosted_fields) : ?>
                <span class="card_number krepling-hosted-field__label"><?php esc_html_e('Security Code', 'krepling-pay-for-woocommerce'); ?></span>
                <div
                    id="krepling-cvv"
                    class="krepling-hosted-field__mount krepling-hosted-field__mount--cvv"
                    data-krepling-hosted-field="cvv"
                ></div>
            <?php else : ?>
                <label for="txtcvvNumberId" class="card_number"> Security Code</label>
                <input type="tel" class="form-control numbersOnly" id="txtcvvNumberId" name="krepling_customer_card_cvv" maxlength="3" placeholder="000" autocomplete="off">
            <?php endif; ?>
            <div id="securitylogo" class="unkown">
                <svg xmlns="http://www.w3.org/2000/svg" width="32" height="31" viewBox="0 0 32 31" fill="none">
                    <path d="M29.0417 0H2.125C0.95625 0 0 0.958064 0 2.12903V19.1613C0 20.3323 0.95625 21.2903 2.125 21.2903H13.8904C14.9246 24.2426 17.7296 26.2581 20.8958 26.2581C22.3763 26.2581 23.7788 25.8323 24.99 25.0232L29.9413 30.289C30.0829 30.4381 30.2671 30.509 30.4583 30.509C30.6354 30.509 30.8054 30.4452 30.9471 30.3174C31.2304 30.0477 31.2446 29.6006 30.9754 29.3168L26.095 24.1219C26.9096 23.3271 27.5329 22.3477 27.9083 21.2832H29.0417C30.2104 21.2832 31.1667 20.3252 31.1667 19.1542V2.12903C31.1667 0.958064 30.2104 0 29.0417 0ZM2.125 1.41935H29.0417C29.4313 1.41935 29.75 1.73871 29.75 2.12903V4.25806H1.41667V2.12903C1.41667 1.73871 1.73542 1.41935 2.125 1.41935ZM29.75 8.51613H1.41667V5.67742H29.75V8.51613ZM15.0875 20.389C14.9458 19.8781 14.875 19.3458 14.875 18.8065C14.875 15.4781 17.5738 12.7742 20.8958 12.7742C24.2179 12.7742 26.9167 15.4781 26.9167 18.8065C26.9167 19.3458 26.8458 19.8781 26.6971 20.3961C26.3713 21.6239 25.6417 22.731 24.6288 23.5329C23.5592 24.3916 22.2629 24.8387 20.8888 24.8387C18.1758 24.8387 15.7888 23.0148 15.0804 20.389H15.0875ZM29.75 19.1613C29.75 19.5516 29.4313 19.871 29.0417 19.871H28.2554C28.2554 19.871 28.2554 19.8497 28.2554 19.8355C28.305 19.4948 28.3333 19.1542 28.3333 18.8065C28.3333 14.6974 24.9971 11.3548 20.8958 11.3548C16.7946 11.3548 13.4583 14.6974 13.4583 18.8065C13.4583 19.1542 13.4867 19.4948 13.5363 19.8355V19.871H2.125C1.73542 19.871 1.41667 19.5516 1.41667 19.1613V9.93548H29.75V19.1613Z" fill="black" fill-opacity="0.55"/>
                    <path d="M3.54183 15.613H6.37516C6.76475 15.613 7.0835 15.2937 7.0835 14.9033C7.0835 14.513 6.76475 14.1937 6.37516 14.1937H3.54183C3.15225 14.1937 2.8335 14.513 2.8335 14.9033C2.8335 15.2937 3.15225 15.613 3.54183 15.613Z" fill="black" fill-opacity="0.55"/>
                    <path d="M3.54183 18.4516H9.2085C9.59808 18.4516 9.91683 18.1322 9.91683 17.7419C9.91683 17.3516 9.59808 17.0322 9.2085 17.0322H3.54183C3.15225 17.0322 2.8335 17.3516 2.8335 17.7419C2.8335 18.1322 3.15225 18.4516 3.54183 18.4516Z" fill="black" fill-opacity="0.55"/>
                    <path d="M17.354 19.871C17.9408 19.871 18.4165 19.3944 18.4165 18.8065C18.4165 18.2186 17.9408 17.742 17.354 17.742C16.7672 17.742 16.2915 18.2186 16.2915 18.8065C16.2915 19.3944 16.7672 19.871 17.354 19.871Z" fill="black" fill-opacity="0.55"/>
                    <path d="M20.896 19.871C21.4828 19.871 21.9585 19.3944 21.9585 18.8065C21.9585 18.2186 21.4828 17.742 20.896 17.742C20.3092 17.742 19.8335 18.2186 19.8335 18.8065C19.8335 19.3944 20.3092 19.871 20.896 19.871Z" fill="black" fill-opacity="0.55"/>
                    <path d="M24.4375 19.871C25.0243 19.871 25.5 19.3944 25.5 18.8065C25.5 18.2186 25.0243 17.742 24.4375 17.742C23.8507 17.742 23.375 18.2186 23.375 18.8065C23.375 19.3944 23.8507 19.871 24.4375 19.871Z" fill="black" fill-opacity="0.55"/>
                </svg>
            </div>
            </div>
            <span class="kp-legacy-checkout__error kp-legacy-checkout__field-error" data-kp-field-error="cvv" hidden></span>
        </div>
    </div>
    <span id="credit-card-type-text" class="help-inline"></span>
    <span class="hideclass" id="cardDetailsError"></span>
    <div class="card-holder">
        <label for="card_holder_name" class="card_details_heading">Cardholder Name</label>
        <input type="text" class="form-control filladdress-input" id="card_holder_name" name="krepling_customer_card_name" placeholder="Full name on card" autocomplete="off" required>
        <span class="kp-legacy-checkout__error kp-legacy-checkout__field-error" data-kp-field-error="cardholder" hidden></span>
    </div>
    <span class="hideclass" id="cardHolderNameError"></span>
</div>
