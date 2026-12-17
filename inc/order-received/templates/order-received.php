<?php
/**
 * Krepling Pay order confirmation page (standalone template).
 *
 * Rendered via template_include only when the takeover gate passes
 * (see inc/order-received/bootstrap.php). Self-contained document — it does not
 * load the theme header/footer — but calls wp_head()/wp_footer() so WordPress,
 * WooCommerce, and analytics integrations still run. All dynamic values are
 * escaped at output.
 */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to this include file.

$kpOrxOrder = function_exists('krepling_order_received_takeover_order')
    ? krepling_order_received_takeover_order()
    : null;

// Defensive: if the gate somehow doesn't resolve an order, do nothing.
if (!($kpOrxOrder instanceof WC_Order)) {
    return;
}

require_once KREPLING_PLUGIN_DIR . 'inc/order-received/view-model.php';
$vm = krepling_order_received_view_model($kpOrxOrder);

// Per-state hero copy + icon. No design handoff existed for the non-success
// states, so these reuse the success page's layout/language with status-
// appropriate wording and iconography.
$kpState = $vm['state'];
$kpStateConfig = [
    'success' => [
        'bar'      => __('Order confirmed', 'krepling-pay-for-woocommerce'),
        'title'    => __('Payment complete', 'krepling-pay-for-woocommerce'),
        'subtitle' => __('Thanks — your order is confirmed.', 'krepling-pay-for-woocommerce'),
        'icon'     => 'check',
    ],
    'pending' => [
        'bar'      => __('Order received', 'krepling-pay-for-woocommerce'),
        'title'    => __('Payment processing', 'krepling-pay-for-woocommerce'),
        'subtitle' => __('We’re confirming your payment — you’ll get an email once it’s complete.', 'krepling-pay-for-woocommerce'),
        'icon'     => 'clock',
    ],
    'failed' => [
        'bar'      => __('Payment unsuccessful', 'krepling-pay-for-woocommerce'),
        'title'    => __('Payment unsuccessful', 'krepling-pay-for-woocommerce'),
        'subtitle' => __('Something went wrong with your payment. You can try again below.', 'krepling-pay-for-woocommerce'),
        'icon'     => 'cross',
    ],
];
$kpCfg = isset($kpStateConfig[$kpState]) ? $kpStateConfig[$kpState] : $kpStateConfig['pending'];
// The main button under the summary (Keep shopping → the shop). Checkout Studio's thank-you copy can replace the
// success title/subtitle and this button's label, or hide it.
$kpCfg += [
    'show_cta'  => true,
    'cta_label' => __('Keep shopping', 'krepling-pay-for-woocommerce'),
    'cta_url'   => $vm['shop_url'],
];
$kpCfg = (array) apply_filters('krepling_order_received_copy', $kpCfg, $kpState, $kpOrxOrder);

?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title><?php echo esc_html($kpCfg['bar']); ?></title>
    <?php wp_head(); ?>
</head>
<body class="kp-orx-body">
<div class="kp-orx">
    <header class="kp-orx__bar">
        <a class="kp-orx__bar-back" href="<?php echo esc_url($vm['shop_url']); ?>" aria-label="<?php esc_attr_e('Back to store', 'krepling-pay-for-woocommerce'); ?>">&#8592;</a>
        <span class="kp-orx__bar-title"><?php echo esc_html($kpCfg['bar']); ?></span>
        <a class="kp-orx__bar-link" href="<?php echo esc_url($vm['shop_url']); ?>"><?php esc_html_e('Keep shopping', 'krepling-pay-for-woocommerce'); ?></a>
    </header>

    <main class="kp-orx__main">
        <div class="kp-orx__hero">
            <span class="kp-orx__check kp-orx__check--<?php echo esc_attr($kpState); ?>" aria-hidden="true">
                <?php if ($kpCfg['icon'] === 'clock') : ?>
                    <svg viewBox="0 0 24 24" width="34" height="34" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <circle cx="12" cy="12" r="8.2" stroke="currentColor" stroke-width="2.2"/>
                        <path d="M12 7.8V12l3 1.8" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                <?php elseif ($kpCfg['icon'] === 'cross') : ?>
                    <svg viewBox="0 0 24 24" width="34" height="34" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M7.5 7.5l9 9m0-9l-9 9" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                <?php else : ?>
                    <svg viewBox="0 0 24 24" width="34" height="34" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M5 12.5l4.2 4.2L19 7" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                <?php endif; ?>
            </span>
            <h1 class="kp-orx__title"><?php echo esc_html((string) $kpCfg['title']); ?></h1>
            <?php if ((string) $kpCfg['subtitle'] !== '') : ?>
                <p class="kp-orx__subtitle"><?php echo esc_html((string) $kpCfg['subtitle']); ?></p>
            <?php endif; ?>
        </div>

        <section class="kp-orx__card" aria-label="<?php esc_attr_e('Order summary', 'krepling-pay-for-woocommerce'); ?>">
            <div class="kp-orx__meta">
                <div class="kp-orx__meta-item">
                    <span class="kp-orx__meta-lab"><?php esc_html_e('Order #', 'krepling-pay-for-woocommerce'); ?></span>
                    <span class="kp-orx__meta-val"><?php echo esc_html($vm['order_number']); ?></span>
                </div>
                <?php if ($vm['date'] !== '') : ?>
                    <div class="kp-orx__meta-item">
                        <span class="kp-orx__meta-lab"><?php esc_html_e('Date', 'krepling-pay-for-woocommerce'); ?></span>
                        <span class="kp-orx__meta-val"><?php echo esc_html($vm['date']); ?></span>
                    </div>
                <?php endif; ?>
                <?php if ($vm['email'] !== '') : ?>
                    <div class="kp-orx__meta-item">
                        <span class="kp-orx__meta-lab"><?php esc_html_e('Email', 'krepling-pay-for-woocommerce'); ?></span>
                        <span class="kp-orx__meta-val"><?php echo esc_html($vm['email']); ?></span>
                    </div>
                <?php endif; ?>
                <div class="kp-orx__meta-item">
                    <span class="kp-orx__meta-lab"><?php esc_html_e('Paid with', 'krepling-pay-for-woocommerce'); ?></span>
                    <span class="kp-orx__meta-val"><?php echo esc_html($vm['paid_with']); ?></span>
                </div>
                <?php if ($vm['deliver_to'] !== '') : ?>
                    <div class="kp-orx__meta-item kp-orx__meta-item--wide">
                        <span class="kp-orx__meta-lab"><?php esc_html_e('Deliver to', 'krepling-pay-for-woocommerce'); ?></span>
                        <span class="kp-orx__meta-val"><?php echo wp_kses_post($vm['deliver_to']); ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <?php if (!empty($vm['items'])) : ?>
                <div class="kp-orx__divider" aria-hidden="true"></div>
                <ul class="kp-orx__items">
                    <?php foreach ($vm['items'] as $item) : ?>
                        <li class="kp-orx__item">
                            <span class="kp-orx__item-name">
                                <?php echo esc_html($item['name']); ?>
                                <span class="kp-orx__item-qty">&times;&nbsp;<?php echo esc_html((string) $item['qty']); ?></span>
                            </span>
                            <span class="kp-orx__item-total"><?php echo esc_html($item['total']); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>

            <?php if (!empty($vm['total_rows'])) : ?>
                <div class="kp-orx__divider" aria-hidden="true"></div>
                <dl class="kp-orx__totals">
                    <?php foreach ($vm['total_rows'] as $row) : ?>
                        <div class="kp-orx__total-row">
                            <dt><?php echo esc_html($row['label']); ?></dt>
                            <dd><?php echo esc_html($row['value']); ?></dd>
                        </div>
                    <?php endforeach; ?>
                </dl>
            <?php endif; ?>

            <div class="kp-orx__divider kp-orx__divider--dotted" aria-hidden="true"></div>
            <div class="kp-orx__grand">
                <span class="kp-orx__grand-lab"><?php esc_html_e('Total', 'krepling-pay-for-woocommerce'); ?></span>
                <span class="kp-orx__grand-val"><?php echo esc_html($vm['order_total']); ?></span>
            </div>
        </section>

        <?php if (!empty($vm['account_created'])) : ?>
            <section class="kp-orx__banner" aria-label="<?php esc_attr_e('Krepling Pay account', 'krepling-pay-for-woocommerce'); ?>">
                <span class="kp-orx__banner-tick" aria-hidden="true">
                    <svg viewBox="0 0 24 24" width="16" height="16" fill="none" xmlns="http://www.w3.org/2000/svg">
                        <path d="M5 12.5l4.2 4.2L19 7" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>
                    </svg>
                </span>
                <div class="kp-orx__banner-body">
                    <strong class="kp-orx__banner-title"><?php esc_html_e('Krepling Pay account created', 'krepling-pay-for-woocommerce'); ?></strong>
                    <p class="kp-orx__banner-text">
                        <?php
                        if ($vm['account_email'] !== '') {
                            echo wp_kses(
                                sprintf(
                                    /* translators: %s: shopper email address. */
                                    __('We set one up for %s — manage this order, track delivery, and check out in one tap next time.', 'krepling-pay-for-woocommerce'),
                                    '<strong>' . esc_html($vm['account_email']) . '</strong>'
                                ),
                                ['strong' => []]
                            );
                        } else {
                            esc_html_e('Manage this order, track delivery, and check out in one tap next time.', 'krepling-pay-for-woocommerce');
                        }
                        ?>
                    </p>
                    <a class="kp-orx__banner-link" href="<?php echo esc_url($vm['track_url']); ?>" target="_blank" rel="noopener noreferrer">
                        <?php esc_html_e('Track your order', 'krepling-pay-for-woocommerce'); ?> &rarr;
                    </a>
                </div>
            </section>
        <?php endif; ?>

        <?php if ($kpState === 'failed' && $vm['retry_url'] !== '') : ?>
            <a class="kp-orx__cta" href="<?php echo esc_url($vm['retry_url']); ?>"><?php esc_html_e('Try payment again', 'krepling-pay-for-woocommerce'); ?></a>
            <a class="kp-orx__cta kp-orx__cta--secondary" href="<?php echo esc_url($vm['shop_url']); ?>"><?php esc_html_e('Keep shopping', 'krepling-pay-for-woocommerce'); ?></a>
        <?php elseif (!empty($kpCfg['show_cta'])) : ?>
            <a class="kp-orx__cta" href="<?php echo esc_url((string) $kpCfg['cta_url']); ?>"><?php echo esc_html((string) $kpCfg['cta_label']); ?></a>
        <?php endif; ?>
    </main>
</div>
<?php
/*
 * Fire WooCommerce's thank-you hook so conversion-tracking / analytics
 * integrations that listen on it still run despite the custom template. Kept in
 * a hidden container so any markup they print doesn't disturb the layout;
 * inline scripts (pixels) still execute.
 */
?>
<div class="kp-orx__wc-hooks" hidden aria-hidden="true">
    <?php // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Deliberately re-firing WooCommerce's own core hook so thankyou-page integrations still run under this custom template. ?>
    <?php do_action('woocommerce_thankyou', $kpOrxOrder->get_id()); ?>
</div>
<?php wp_footer(); ?>
</body>
</html>
<?php
// Standalone page: stop here so WordPress doesn't append anything else.
exit;
