<?php
/**
 * Plugin Name: Refunds for WooCommerce
 * Description: Let customers request refunds from their WooCommerce account or through a guest form.
 * Version: 1.0.0
 * Author: Mikel
 * Author URI: https://basterrika.com
 * Update URI: https://github.com/basterrika/wc-refunds
 * Text Domain: wc-refunds
 * Requires PHP: 8.4
 * Requires at least: 7.2
 * Domain Path: /translations
 * Requires Plugins: woocommerce
 * WC requires at least: 11.0.2
 * WC tested up to: 11.3
 */

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined('ABSPATH') || exit;

require_once __DIR__ . '/core/options.php';
require_once __DIR__ . '/core/eligibility.php';
require_once __DIR__ . '/core/order-statuses.php';
require_once __DIR__ . '/core/requests.php';

if (is_admin()) {
    require_once __DIR__ . '/admin/order.php';
}

add_action('before_woocommerce_init', static function(): void {
    FeaturesUtil::declare_compatibility('custom_order_tables', __FILE__);
});

add_action('parse_request', static function(WP $wp): void {
    $value = $wp->query_vars['view-order'] ?? null;

    if (is_string($value) && preg_match('~^([1-9][0-9]*)/request-refund/?$~D', $value, $matches)) {
        $wp->query_vars['view-order'] = $matches[1];
        $wp->query_vars['wc_refunds_select'] = true;
    }
});

add_action('template_redirect', static function(): void {
    if (!get_query_var('view-order') || !is_user_logged_in() || !function_exists('WC')) {
        return;
    }

    if (WC()->query->get_current_endpoint() !== 'view-order' || !is_account_page()) {
        return;
    }

    require_once __DIR__ . '/frontend/my-account.php';

    wc_refunds_setup_account_order();
});

add_filter('woocommerce_get_settings_pages', static function(array $pages): array {
    if (is_wc_admin_settings_page()) {
        require_once __DIR__ . '/admin/class-settings.php';
        $pages[] = new WC_Refunds_Settings();
    }

    return $pages;
});
