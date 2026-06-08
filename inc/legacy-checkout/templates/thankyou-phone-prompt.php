<?php
defined('ABSPATH') || exit;
?>
<section
    class="kp-thankyou-phone-prompt"
    data-kp-thankyou-phone-prompt
    data-order-id="<?php echo esc_attr((string) ($context['order_id'] ?? 0)); ?>"
    hidden
>
    <div
        class="kp-thankyou-phone-prompt__dialog"
        role="dialog"
        aria-modal="false"
        aria-labelledby="kp-thankyou-phone-prompt-title"
    >
        <div class="kp-thankyou-phone-prompt__step" data-kp-thankyou-step="prompt">
            <p class="kp-thankyou-phone-prompt__eyebrow"><?php esc_html_e('Faster Sign-In Next Time', 'krepling-pay-for-woocommerce'); ?></p>
            <h3 id="kp-thankyou-phone-prompt-title" class="kp-thankyou-phone-prompt__title"><?php esc_html_e('Add your phone number for faster sign-in next time?', 'krepling-pay-for-woocommerce'); ?></h3>
            <p class="kp-thankyou-phone-prompt__copy">
                <?php esc_html_e('Use SMS as a recovery and sign-in option on your next checkout. Your order confirmation stays available while you do this.', 'krepling-pay-for-woocommerce'); ?>
            </p>
            <div class="kp-thankyou-phone-prompt__actions">
                <button type="button" class="kp-thankyou-phone-prompt__button kp-thankyou-phone-prompt__button--primary" data-kp-thankyou-start>
                    <?php esc_html_e('Add phone', 'krepling-pay-for-woocommerce'); ?>
                </button>
                <button type="button" class="kp-thankyou-phone-prompt__button kp-thankyou-phone-prompt__button--ghost" data-kp-thankyou-dismiss>
                    <?php esc_html_e('Not now', 'krepling-pay-for-woocommerce'); ?>
                </button>
            </div>
        </div>

        <div class="kp-thankyou-phone-prompt__step" data-kp-thankyou-step="entry" hidden>
            <p class="kp-thankyou-phone-prompt__eyebrow"><?php esc_html_e('Add Phone', 'krepling-pay-for-woocommerce'); ?></p>
            <h3 class="kp-thankyou-phone-prompt__title"><?php esc_html_e('Verify a phone number for SMS sign-in', 'krepling-pay-for-woocommerce'); ?></h3>
            <label class="kp-thankyou-phone-prompt__field">
                <span class="kp-thankyou-phone-prompt__label"><?php esc_html_e('Phone number', 'krepling-pay-for-woocommerce'); ?></span>
                <div class="kp-thankyou-phone-prompt__smart-group" data-kp-thankyou-phone-group>
                    <input
                        type="text"
                        class="kp-thankyou-phone-prompt__input"
                        data-kp-thankyou-phone-input
                        inputmode="tel"
                        autocomplete="tel-national"
                        value="<?php echo esc_attr((string) ($context['phone_number'] ?? '')); ?>"
                    />
                    <button
                        type="button"
                        class="kp-thankyou-phone-prompt__smart-clear"
                        data-kp-thankyou-phone-clear
                        aria-label="<?php esc_attr_e('Clear phone number', 'krepling-pay-for-woocommerce'); ?>"
                        hidden
                    >
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
            </label>
            <p class="kp-thankyou-phone-prompt__status" data-kp-thankyou-entry-status hidden></p>
            <p class="kp-thankyou-phone-prompt__error" data-kp-thankyou-entry-error hidden></p>
            <div class="kp-thankyou-phone-prompt__actions">
                <button type="button" class="kp-thankyou-phone-prompt__button kp-thankyou-phone-prompt__button--primary" data-kp-thankyou-submit>
                    <?php esc_html_e('Continue', 'krepling-pay-for-woocommerce'); ?>
                </button>
                <button type="button" class="kp-thankyou-phone-prompt__button kp-thankyou-phone-prompt__button--ghost" data-kp-thankyou-back>
                    <?php esc_html_e('Back', 'krepling-pay-for-woocommerce'); ?>
                </button>
            </div>
        </div>

        <div class="kp-thankyou-phone-prompt__step" data-kp-thankyou-step="otp" hidden>
            <p class="kp-thankyou-phone-prompt__eyebrow"><?php esc_html_e('Verify Phone', 'krepling-pay-for-woocommerce'); ?></p>
            <h3 class="kp-thankyou-phone-prompt__title"><?php esc_html_e('Enter the code we sent', 'krepling-pay-for-woocommerce'); ?></h3>
            <p class="kp-thankyou-phone-prompt__copy">
                <?php esc_html_e('We sent a 6-digit code to', 'krepling-pay-for-woocommerce'); ?>
                <strong data-kp-thankyou-otp-target><?php echo esc_html((string) ($context['phone_display'] ?? '')); ?></strong>.
            </p>
            <div class="kp-thankyou-phone-prompt__otp-stage" data-kp-thankyou-otp-stage>
                <label class="kp-thankyou-phone-prompt__field">
                    <span class="kp-thankyou-phone-prompt__label"><?php esc_html_e('Verification code', 'krepling-pay-for-woocommerce'); ?></span>
                    <div class="kp-thankyou-phone-prompt__otp-shell" data-kp-thankyou-otp-shell>
                        <input
                            type="text"
                            class="kp-thankyou-phone-prompt__otp-input"
                            data-kp-thankyou-otp
                            inputmode="numeric"
                            autocomplete="one-time-code"
                            maxlength="6"
                            aria-label="<?php esc_attr_e('6-digit verification code', 'krepling-pay-for-woocommerce'); ?>"
                        />
                        <div class="kp-thankyou-phone-prompt__otp-boxes" aria-hidden="true">
                            <span class="kp-thankyou-phone-prompt__otp-box" data-kp-thankyou-otp-box="0"></span>
                            <span class="kp-thankyou-phone-prompt__otp-box" data-kp-thankyou-otp-box="1"></span>
                            <span class="kp-thankyou-phone-prompt__otp-box" data-kp-thankyou-otp-box="2"></span>
                            <span class="kp-thankyou-phone-prompt__otp-box" data-kp-thankyou-otp-box="3"></span>
                            <span class="kp-thankyou-phone-prompt__otp-box" data-kp-thankyou-otp-box="4"></span>
                            <span class="kp-thankyou-phone-prompt__otp-box" data-kp-thankyou-otp-box="5"></span>
                        </div>
                    </div>
                </label>
                <p class="kp-thankyou-phone-prompt__status" data-kp-thankyou-otp-status hidden></p>
                <p class="kp-thankyou-phone-prompt__error" data-kp-thankyou-otp-error hidden></p>
                <div class="kp-thankyou-phone-prompt__actions">
                    <button type="button" class="kp-thankyou-phone-prompt__button kp-thankyou-phone-prompt__button--primary" data-kp-thankyou-verify>
                        <?php esc_html_e('Verify phone', 'krepling-pay-for-woocommerce'); ?>
                    </button>
                    <button type="button" class="kp-thankyou-phone-prompt__button kp-thankyou-phone-prompt__button--secondary" data-kp-thankyou-resend>
                        <?php esc_html_e('Send code again', 'krepling-pay-for-woocommerce'); ?>
                    </button>
                </div>
            </div>
            <div class="kp-thankyou-phone-prompt__otp-success" data-kp-thankyou-otp-success hidden>
                <div class="kp-thankyou-phone-prompt__otp-success-icon" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" focusable="false">
                        <path d="M7 12.5L10 15.5L17 8.5" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </div>
                <strong class="kp-thankyou-phone-prompt__otp-success-title"><?php esc_html_e('Phone verified successfully.', 'krepling-pay-for-woocommerce'); ?></strong>
                <p class="kp-thankyou-phone-prompt__otp-success-copy"><?php esc_html_e('Your phone number has been verified and saved to your Krepling account.', 'krepling-pay-for-woocommerce'); ?></p>
                <div class="kp-thankyou-phone-prompt__actions kp-thankyou-phone-prompt__actions--success">
                    <button type="button" class="kp-thankyou-phone-prompt__button kp-thankyou-phone-prompt__button--primary" data-kp-thankyou-success-close>
                        <?php esc_html_e('Close', 'krepling-pay-for-woocommerce'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
</section>
