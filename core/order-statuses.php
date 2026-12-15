<?php

use Automattic\WooCommerce\Admin\Features\Fulfillments\FulfillmentsSettings;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Utilities\FeaturesUtil;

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

function wc_refunds_restore_order_status(int $order_id, string $previous, bool $was_refunded = false, ?WC_Order_Refund $interrupted = null): void {
    $order = wc_refunds_get_fresh_order($order_id);

    if (
        !$order
        || $order->get_status('edit') !== 'refund-requested'
        || wc_refunds_get_pending_request($order)
    ) {
        return;
    }

    // A confirmed refund can be interrupted before WooCommerce sets the final status.
    if (($was_refunded || $interrupted) && (float)$order->get_remaining_refund_amount() <= 0) {
        $status = OrderStatus::REFUNDED;

        if (!$was_refunded) {
            $partial = $order->has_free_item() && $order->get_remaining_refund_items() > 0 && $interrupted->get_items(['line_item', 'fee', 'shipping']);
            $status = apply_filters('woocommerce_order_is_partially_refunded', $partial, $order_id, $interrupted->get_id()) ? false : apply_filters('woocommerce_order_fully_refunded_status', $status, $order_id, $interrupted->get_id());
        }

        if ($status) {
            wc_refunds_save_restored_order($order, $status);

            return;
        }
    }

    if (
        $previous === OrderStatus::REFUNDED || str_starts_with($previous, 'wc-')
        || !wc_is_order_status('wc-' . $previous) || !in_array($previous, wc_get_is_paid_statuses(), true)
    ) {
        $order->add_order_note(__('The original paid status is unavailable. Please review the order status.', 'wc-refunds'));

        return;
    }

    wc_refunds_save_restored_order($order, $previous);
}

function wc_refunds_repair_refunded_status(int $order_id, string $request_id): void {
    $order = wc_refunds_get_fresh_order($order_id);
    $request = $order ? wc_refunds_get_request_meta($order, null)?->value : null;

    // Only undo our own restoration if WooCommerce marked this order refunded during the save.
    if (
        ($request['id'] ?? '') !== $request_id || $request['status'] !== 'resolved'
        || ($request['request_status'] ?? 'refund-requested') !== 'refund-requested'
        || $order->get_status('edit') !== $request['order_status'] || !wc_refunds_get_request_progress($order, $request)['full']
    ) {
        return;
    }

    wc_refunds_save_restored_order($order, OrderStatus::REFUNDED);
}

function wc_refunds_save_restored_order(WC_Order $order, string $status): void {
    static $restoring = [];

    $completed = $order->get_date_completed('edit');
    $order->set_status($status, false);
    $status = $order->get_status('edit');
    $order_id = $order->get_id();
    $hook = 'woocommerce_order_status_' . $status;
    $callbacks = [];

    if ($status === OrderStatus::COMPLETED) {
        // Keep the original completion date and avoid another shipment email or POS receipt.
        $order->set_date_completed($completed);
        $callbacks[] = [$hook, [WC_Emails::class, 'send_transactional_email'], 10];
        $callbacks[] = [$hook, [WC_Emails::class, 'queue_transactional_email'], 10];
    }
    elseif ($status === OrderStatus::REFUNDED) {
        // Repairing a status must never create a second refund.
        $callbacks[] = [$hook, 'wc_order_fully_refunded', 1];
        $callbacks[] = ['woocommerce_order_status_refund-requested_to_refunded', 'wc_refunds_queue_refunded_status_check', 2];
    }

    if (
        in_array($status, [OrderStatus::PROCESSING, OrderStatus::COMPLETED], true)
        && FeaturesUtil::feature_is_enabled('fulfillments')
        && class_exists(FulfillmentsSettings::class)
    ) {
        $callbacks[] = [$hook, [wc_get_container()->get(FulfillmentsSettings::class), 'auto_fulfill_items_on_' . $status], 2];
    }

    // Restoring a paid status shouldn't send the customer a second review request.
    $skip_review = static fn($enabled, $target) => $target instanceof WC_Order && $target->get_id() === $order_id ? false : $enabled;
    $replaced = [];
    $restoring[$order_id] = true;

    try {
        add_filter('woocommerce_should_send_review_request', $skip_review, 10, 2);

        foreach ($callbacks as [$hook, $callback, $args]) {
            if (!remove_action($hook, $callback)) {
                continue;
            }

            // Another order may change status inside a listener on this save.
            $other_orders = static function($id, ...$params) use (&$restoring, $callback): void {
                if (!isset($restoring[$id])) {
                    $callback($id, ...$params);
                }
            };

            $replaced[] = [$hook, $callback, $other_orders, $args];
            add_action($hook, $other_orders, 10, $args);
        }

        $order->save();
    }
    finally {
        unset($restoring[$order_id]);
        remove_filter('woocommerce_should_send_review_request', $skip_review);

        foreach ($replaced as [$hook, $callback, $other_orders, $args]) {
            remove_action($hook, $other_orders);
            add_action($hook, $callback, 10, $args);
        }
    }

    if (isset($order->get_changes()['status'])) {
        $order->add_order_note(__('The refund request was closed, but the original order status could not be restored.', 'wc-refunds'));
    }
    elseif (wc_refunds_get_fresh_order($order_id)?->get_status('edit') === $status) {
        $note = sprintf(
            /* translators: %s: Restored WooCommerce order status. */
            __('Order status restored to %s.', 'wc-refunds'),
            wc_get_order_status_name($status)
        );
        $order->add_order_note(wp_slash(wp_strip_all_tags($note)));
    }
}
