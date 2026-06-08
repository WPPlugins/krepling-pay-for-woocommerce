<?php
defined('ABSPATH') || exit;

if (!function_exists('krepling_get_new_legacy_payment_markup')) {
    function krepling_get_new_legacy_payment_markup()
    {
        $viewModel = krepling_new_legacy_checkout_view_model();

        ob_start();
        include __DIR__ . '/../templates/payment-shell.php';
        return (string) ob_get_clean();
    }
}
