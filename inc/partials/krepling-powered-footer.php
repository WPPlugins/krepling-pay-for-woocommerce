<?php
defined('ABSPATH') || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- Template variables are local to this include file.

$krepling_footer_context = isset($args['context']) ? sanitize_key((string) $args['context']) : 'legacy';
$krepling_footer_include_id = !empty($args['include_id']);
$krepling_footer_classes = [
    'krepling-powered-footer',
    'krepling-powered-footer--' . $krepling_footer_context,
];

if (!empty($args['class']) && is_string($args['class'])) {
    foreach (preg_split('/\s+/', trim($args['class'])) as $footer_class) {
        if ($footer_class === '') {
            continue;
        }

        $krepling_footer_classes[] = sanitize_html_class($footer_class);
    }
}
?>
<footer
    <?php if ($krepling_footer_include_id) : ?>id="copyright_section"<?php endif; ?>
    class="<?php echo esc_attr(implode(' ', array_unique($krepling_footer_classes))); ?>"
>
    <div class="copyright_group">
        <div class="copyright_text">
            <h4><?php echo  esc_html__('Powered by Krepling', 'krepling-pay-for-woocommerce'); ?></h4>
        </div>
        <div class="copyright_email">
            <h4>
                <a href="mailto:support@krepling.com">
                    <i class="fa fa-envelope-o" aria-hidden="true"></i>
                    <?php echo  esc_html__('support@krepling.com', 'krepling-pay-for-woocommerce'); ?>
                </a>
            </h4>
        </div>
    </div>
</footer>
