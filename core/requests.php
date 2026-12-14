<?php

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined('ABSPATH') || exit;

function wc_refunds_get_pending_request(WC_Order $order): ?array {
    foreach ($order->get_meta('_wc_refunds_request', false, 'edit') as $meta) {
        if (is_array($meta->value) && ($meta->value['status'] ?? '') === 'pending') {
            return $meta->value;
        }
    }

    return null;
}

function wc_refunds_get_fresh_order(int $order_id): ?WC_Order {
    if ($order_id <= 0) {
        return null;
    }

    if (OrderUtil::custom_orders_table_usage_is_enabled()) {
        wc_get_container()->get(OrderCache::class)->remove($order_id);

        $store = WC_Data_Store::load('order');

        if ($store->has_callable('clear_cached_data')) {
            $store->clear_cached_data([$order_id]);
        }
    }
    else {
        // Legacy refunds are also cached as a WordPress post query.
        clean_post_cache($order_id);
    }

    $order = wc_get_order($order_id);

    if (!$order instanceof WC_Order) {
        return null;
    }

    return $order;
}

/**
 * The caller must verify order access and protect the submission against CSRF.
 *
 * @param 'my_account'|'guest_form' $method The verified request method.
 * @param array<int, int|string>|null $items Quantities by order item ID, or null for the full remaining order.
 */
function wc_refunds_create_request(int $order_id, string $method, ?array $items = null): array|WP_Error {
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

    $lock = 'wc_refunds_request_' . $order_id;

    if (!WP_Upgrader::create_lock($lock, MINUTE_IN_SECONDS)) {
        return new WP_Error('wc_refunds_request_busy', __('A request is being submitted. Please try again shortly.', 'wc-refunds'));
    }

    try {
        $order = wc_refunds_get_fresh_order($order_id);

        if (!$order) {
            return new WP_Error('wc_refunds_invalid_order', __('Invalid order.', 'wc-refunds'));
        }

        $prefix = WC_Cache_Helper::get_cache_prefix('orders');
        wp_cache_delete_multiple([$prefix . 'total_refunded' . $order_id, $prefix . 'refund_ids' . $order_id], 'orders');
        $order->read_meta_data(true);

        $eligible = wc_refunds_check_eligibility($order, $method);
        if (is_wp_error($eligible)) {
            return $eligible;
        }

        $options = wc_refunds_get_options();
        if ($items !== null) {
            if (!$options['partial']) {
                return new WP_Error('wc_refunds_partial_disabled', __('Partial refund requests are unavailable.', 'wc-refunds'));
            }

            $items = wc_refunds_validate_request_items($order, $items);
            if (is_wp_error($items)) {
                return $items;
            }
        }

        $request = [
            'id' => wp_generate_uuid4(),
            'status' => 'pending',
            'created_at' => time(),
            'method' => $method,
            'order_status' => $order->get_status('edit'),
            'items' => $items,
        ];

        // Status listeners must be able to read the request as soon as the order changes.
        $order->add_meta_data('_wc_refunds_request', $request);
        $order->save_meta_data();
        $order->read_meta_data(true);
        $pending = wc_refunds_get_pending_request($order);

        if (($pending['id'] ?? null) !== $request['id']) {
            return new WP_Error('wc_refunds_save_failed', __('Unable to save the refund request. Please try again.', 'wc-refunds'));
        }
    }
    finally {
        WP_Upgrader::release_lock($lock);
    }

    try {
        if (!$order->add_order_note(__('The customer requested a refund.', 'wc-refunds'))) {
            wc_get_logger()->error('Unable to add the refund request note.', ['source' => 'wc-refunds', 'order_id' => $order_id]);
        }
    }
    catch (Throwable $exception) {
        wc_refunds_log_request_error($order_id, 'Refund request note failed.', $exception);
    }

    if ($options['request_status'] !== '') {
        try {
            $current = wc_refunds_get_fresh_order($order_id);
            $order = $current ?? $order;

            if ($current && $current->get_status('edit') === $request['order_status']) {
                wc_refunds_update_order_status($current, $options['request_status']);
            }
        }
        catch (Throwable $exception) {
            wc_refunds_log_request_error($order_id, 'Refund request status update failed.', $exception);
        }
    }

    try {
        do_action('wc_refunds_request_created', $order, $request);
    }
    catch (Throwable $exception) {
        wc_refunds_log_request_error($order_id, 'Refund request callback failed.', $exception);
    }

    return $request;
}

function wc_refunds_log_request_error(int $order_id, string $message, Throwable $exception): void {
    $detail = sanitize_text_field($exception->getMessage());
    // Providers sometimes include credentials, URLs or customer emails in their errors.
    if (preg_match('/@|:\/\/|authorization|bearer|password|secret|token|api[ _-]?key/i', $detail)) {
        $detail = '[redacted]';
    }

    wc_get_logger()->error($message, [
        'source' => 'wc-refunds',
        'order_id' => $order_id,
        'exception' => $exception::class,
        'message' => wc_trim_string($detail),
    ]);
}

function wc_refunds_validate_request_items(WC_Order $order, array $items): array|WP_Error {
    if (!$items) {
        return new WP_Error('wc_refunds_no_items', __('Select at least one item.', 'wc-refunds'));
    }

    // Line quantities can be cached independently of the order and its refunds.
    $ids = [];
    foreach ([$order, ...$order->get_refunds()] as $source) {
        wp_cache_delete('order-items-' . $source->get_id(), 'orders');
        $store = $source->get_data_store();
        $line_ids = $store->has_callable('get_item_ids')
            ? $store->get_item_ids($source, 'line_item')
            : array_keys($store->read_items($source, 'line_item'));
        array_push($ids, ...$line_ids);
    }

    if ($ids) {
        wp_cache_delete_multiple($ids, 'order_item_meta');
        update_meta_cache('order_item', $ids);
    }

    $lines = $order->get_items();
    foreach ($items as $id => $quantity) {
        if (!isset($lines[$id]) || (!is_int($quantity) && !is_string($quantity))) {
            return new WP_Error('wc_refunds_invalid_item', __('Invalid order item or quantity.', 'wc-refunds'));
        }

        $remaining = $lines[$id]->get_quantity() - abs($order->get_qty_refunded_for_item($id));
        $quantity = filter_var($quantity, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => $remaining],
        ]);

        if ($quantity === false) {
            return new WP_Error('wc_refunds_invalid_quantity', __('Select a valid quantity for each item.', 'wc-refunds'));
        }

        $items[$id] = $quantity;
    }

    return $items;
}
