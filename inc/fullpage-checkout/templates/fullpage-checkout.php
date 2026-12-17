<?php
/**
 * Standalone full-page checkout template (display mode: full_page).
 *
 * A de-chromed two-column page: a minimal topbar, then the order summary on the
 * LEFT and the Krepling checkout form on the RIGHT. The form is the EXACT same
 * `krepling_get_payment_markup()` the drawer renders, wrapped in a
 * `.kp-drawer .kp-fullpage` container so all drawer component styling + behaviour
 * is reused. The summary is prepared during that same render.
 *
 * Calls wp_head()/wp_footer() so WordPress + WooCommerce + the legacy-checkout
 * assets (already enqueued on is_checkout()) print normally, but renders no theme
 * header/footer — a focused checkout, like the custom order-received page.
 */

defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to this include file.

$kp_fp_merchant = function_exists('krepling_get_apple_pay_display_name')
    ? krepling_get_apple_pay_display_name()
    : get_bloginfo('name');
// Merchant logo from Checkout Builder (or the plugin settings upload); same source as the
// legacy checkout's branding. Empty → the topbar shows the store name only.
$kp_fp_logo = (string) get_option('woocommerce_krepling_logo', '');

// Flag the render so payment-shell.php emits the drawer-only Apple Pay express
// block (the classic checkout's own express surfaces are not rendered here, since
// this template replaces them) and any other drawer-render-gated markup.
// Subscription carts render the WooCommerce checkout form itself (standard variant,
// KRPL-454); everything else renders the self-contained Krepling form.
$kp_fp_standard = function_exists('krepling_fullpage_checkout_is_standard_variant')
    && krepling_fullpage_checkout_is_standard_variant();
$kp_fp_markup = '';
// Attributes of the screen wrapper; Checkout Studio adds its `.kp-studio` classes and theme custom properties.
$kp_fp_screen = $kp_fp_standard ? ['class' => 'kp-fullpage-screen']
    : (array) apply_filters('krepling_fullpage_checkout_screen_attributes', ['class' => 'kp-fullpage-screen']);
if (!$kp_fp_standard) {
    $kp_fp_summary                     = array();
    $kp_collect                        = static function ( Closure $render ) use ( &$kp_fp_summary ): void {
        $kp_fp_summary[] = $render;
    };
    $GLOBALS['krepling_drawer_render'] = true;
    try {
        $kp_fp_markup = function_exists( 'krepling_get_payment_markup' ) ? krepling_get_payment_markup( $kp_collect ) : '';
    } finally {
        unset( $GLOBALS['krepling_drawer_render'] );
    }
}

?><!DOCTYPE html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo('charset'); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <?php wp_head(); ?>
</head>
<body <?php body_class($kp_fp_standard ? 'kp-fullpage-body kp-fullpage-standard' : 'kp-fullpage-body'); ?>>
<?php wp_body_open(); ?>

<div<?php foreach ($kp_fp_screen as $kp_fp_attr => $kp_fp_value) { echo ' ' . esc_attr(sanitize_key($kp_fp_attr)) . '="' . esc_attr((string) $kp_fp_value) . '"'; } ?>>
    <header class="kp-fullpage-topbar">
        <div class="kp-fullpage-topbar-inner">
            <span class="kp-fullpage-brand" style="display:inline-flex;align-items:center;gap:10px">
                <?php if ($kp_fp_logo !== '') : ?>
                    <img class="kp-fullpage-brand-logo" src="<?php echo esc_url($kp_fp_logo); ?>" alt="" aria-hidden="true" height="32" style="height:32px;width:auto;max-width:140px;object-fit:contain;border-radius:6px;flex:none">
                <?php endif; ?>
                <span class="kp-fullpage-brand-name"><?php echo esc_html($kp_fp_merchant); ?></span>
            </span>
            <span class="kp-fullpage-secured">
                <span class="kp-fullpage-secured-lock" aria-hidden="true">&#128274;</span>
                <?php
                printf(
                    /* translators: %s: Krepling Pay (brand). */
                    esc_html__('Secured by %s', 'krepling-pay-for-woocommerce'),
                    '<b>' . esc_html__('Krepling Pay', 'krepling-pay-for-woocommerce') . '</b>'
                );
                ?>
            </span>
        </div>
    </header>

    <?php if ($kp_fp_standard) : ?>
    <main class="kp-fullpage-shell kp-fullpage-std">
        <?php
        // The real WooCommerce checkout (notices, coupon, form). fullpage-standard.css
        // lays the form out in two columns; the Krepling panel inside it syncs the
        // contact and address into the hidden customer fields and hands the card to
        // WooCommerce's Place order, so Subscriptions processes the order as usual.
        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- WooCommerce shortcode output.
        echo do_shortcode('[woocommerce_checkout]');
        ?>
    </main>
    <?php else : ?>
    <main class="kp-fullpage-shell">
        <div class="kp-fullpage-grid">
            <aside class="kp-fullpage-summary-col kp-drawer kp-fullpage" data-kp-fullpage-summary aria-label="<?php esc_attr_e('Order summary', 'krepling-pay-for-woocommerce'); ?>">
                <div class="kp-fullpage-summary-head"><?php echo esc_html((string) apply_filters('krepling_fullpage_checkout_summary_heading', __('Order summary', 'krepling-pay-for-woocommerce'))); ?></div>
                <div data-kp-fullpage-summary-slot>
                    <?php
                    foreach ( $kp_fp_summary as $kp_render ) {
                        $kp_render();
                    }
                    ?>
                </div>
                <?php do_action('krepling_fullpage_checkout_summary_after'); ?>
                <div class="kp-fullpage-trust">
                    <span class="kp-fullpage-trust-lock" aria-hidden="true">&#128274;</span>
                    <?php
                    printf(
                        /* translators: %s: Krepling Pay (brand). */
                        esc_html__('Encrypted &amp; processed by %s', 'krepling-pay-for-woocommerce'),
                        esc_html__('Krepling Pay', 'krepling-pay-for-woocommerce')
                    );
                    ?>
                </div>
            </aside>

            <div class="kp-drawer kp-fullpage" data-kp-fullpage>
                <div class="kp-drawer__body">
                    <div class="kp-drawer__mount" data-kp-drawer-mount data-kp-fullpage-mount>
                        <?php
                        // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Safe HTML from internal template helper.
                        echo $kp_fp_markup;
                        ?>
                    </div>
                </div>
                <?php /* fullpage.js moves the pay button (+ secured caption) here so it pins to the bottom of the tall card. */ ?>
                <div class="kp-fullpage-foot" data-kp-fullpage-foot></div>
                <?php do_action('krepling_fullpage_checkout_after_actions'); ?>

                <?php
                /* Country-code picker popup for the phone identifier. The drawer
                 * renders this in its shell and drawer.js drives it; the full page
                 * doesn't load drawer.js, so it renders its own copy here and
                 * fullpage.js drives it (same markup, classes + behaviour). */
                ?>
                <div class="kp-drawer__picker" data-kp-country-picker aria-hidden="true">
                    <div class="kp-drawer__picker-top">
                        <button
                            type="button"
                            class="kp-drawer__picker-back"
                            data-kp-country-picker-close
                            aria-label="<?php esc_attr_e('Back', 'krepling-pay-for-woocommerce'); ?>"
                        >&#8592;</button>
                        <span class="kp-drawer__picker-title"><?php esc_html_e('Select country', 'krepling-pay-for-woocommerce'); ?></span>
                    </div>
                    <div class="kp-drawer__picker-search">
                        <input
                            type="text"
                            class="kp-drawer__picker-search-input"
                            data-kp-country-picker-search
                            autocomplete="off"
                            placeholder="<?php esc_attr_e('Search country or code', 'krepling-pay-for-woocommerce'); ?>"
                        >
                    </div>
                    <div class="kp-drawer__picker-list" data-kp-country-picker-list></div>
                </div>
            </div>
        </div>
    </main>
    <?php endif; ?>
</div>

<?php wp_footer(); ?>
</body>
</html>
<?php
exit;
