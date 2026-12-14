<?php

use Automattic\WooCommerce\Enums\OrderStatus;

defined('ABSPATH') || exit;

add_filter('woocommerce_register_shop_order_post_statuses', static function(array $statuses): array {
    $statuses['wc-refund-requested'] ??= [
        'label' => _x('Refund requested', 'Order status', 'wc-refunds'),
        'public' => false,
        'exclude_from_search' => false,
        'show_in_admin_all_list' => true,
        'show_in_admin_status_list' => true,
        /* translators: %s: Number of orders awaiting a refund decision. */
        'label_count' => _n_noop('Refund requested <span class="count">(%s)</span>', 'Refund requested <span class="count">(%s)</span>', 'wc-refunds'),
    ];

    return $statuses;
});

add_filter('wc_order_statuses', static function(array $statuses): array {
    $statuses['wc-refund-requested'] ??= _x('Refund requested', 'Order status', 'wc-refunds');

    return $statuses;
});

add_filter('woocommerce_order_is_paid_statuses', static function(array $statuses): array {
    $statuses[] = 'refund-requested';

    return $statuses;
});

function wc_refunds_get_request_statuses(): array {
    /**
     * Filters the custom statuses available after a refund request.
     *
     * @param string[] $statuses Registered WooCommerce status slugs without the "wc-" prefix.
     */
    $allowed = apply_filters('wc_refunds_request_statuses', ['refund-requested']);
    if (!is_array($allowed)) {
        return [];
    }

    $registered = wc_get_order_statuses();
    $core = OrderStatus::get_all();
    $statuses = [];

    foreach ($allowed as $status) {
        // WooCommerce strips the prefix on save, so "wc-refunded" would trigger a refund.
        if (!is_string($status) || $status === '' || str_starts_with($status, 'wc-') || in_array($status, $core, true)) {
            continue;
        }

        $key = 'wc-' . $status;
        if (isset($registered[$key]) && strlen($key) <= 20 && sanitize_key($key) === $key) {
            $statuses[$status] = $registered[$key];
        }
    }

    return $statuses;
}

function wc_refunds_update_order_status(WC_Order $order, string $status): void {
    if ($status === '' || $status === $order->get_status('edit')) {
        return;
    }

    if (!isset(wc_refunds_get_request_statuses()[$status])) {
        $order->add_order_note(__('The selected refund request status is unavailable. The order status was left unchanged.', 'wc-refunds'));

        return;
    }

    if (!$order->update_status($status, false) || isset($order->get_changes()['status'])) {
        $order->add_order_note(__('The refund request was saved, but the order status could not be updated.', 'wc-refunds'));
    }
}
