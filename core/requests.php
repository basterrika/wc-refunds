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

function wc_refunds_request_is_saved(WC_Order $order, string $request_id): bool {
    $order->read_meta_data(true);

    return (wc_refunds_get_pending_request($order)['id'] ?? null) === $request_id;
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
 * @param int|null $customer_id When supplied, recheck ownership after acquiring the lock.
 * @param string|null $selection_hash The refundable quantities and balance shown to the customer.
 */
function wc_refunds_create_request(int $order_id, string $method, ?array $items = null, ?int $customer_id = null, ?string $selection_hash = null): array|WP_Error {
    require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

    $lock = 'wc_refunds_request_' . $order_id;

    if (!WP_Upgrader::create_lock($lock, MINUTE_IN_SECONDS)) {
        return new WP_Error('wc_refunds_request_busy', __('A request is being submitted. Please try again shortly.', 'wc-refunds'));
    }

    try {
        $order = wc_refunds_get_fresh_order($order_id);

        if (!$order || ($customer_id !== null && $order->get_customer_id('edit') !== $customer_id)) {
            return new WP_Error('wc_refunds_invalid_order', __('Invalid order.', 'wc-refunds'));
        }

        $prefix = WC_Cache_Helper::get_cache_prefix('orders');
        wp_cache_delete_multiple([$prefix . 'total_refunded' . $order_id, $prefix . 'refund_ids' . $order_id], 'orders');
        $order->read_meta_data(true);

        $options = wc_refunds_get_options();
        $eligible = wc_refunds_check_eligibility($order, $method, $options);

        if (is_wp_error($eligible)) {
            return $eligible;
        }

        if ($items !== null) {
            $items = wc_refunds_validate_request_items($order, $items, $method === 'my_account' ? $selection_hash : null, $options['partial']);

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

        try {
            $order->save_meta_data();

            if (!wc_refunds_request_is_saved($order, $request['id'])) {
                return new WP_Error('wc_refunds_save_failed', __('Unable to save the refund request. Please try again.', 'wc-refunds'));
            }
        }
        catch (Throwable $exception) {
            // A hook can throw after the write. Verify the stored request without writing it again.
            $order = wc_refunds_get_fresh_order($order_id);

            if (!$order || !wc_refunds_request_is_saved($order, $request['id'])) {
                throw $exception;
            }

            wc_refunds_log_request_error($order_id, 'Refund request confirmed after a save exception.', $exception);
        }
    }
    catch (Throwable $exception) {
        wc_refunds_log_request_error($order_id, 'Refund request failed.', $exception);

        return new WP_Error('wc_refunds_save_failed', __('Unable to confirm your refund request. Check your order before trying again.', 'wc-refunds'));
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

function wc_refunds_get_refundable_items(WC_Order $order, array $refunds): array {
    // Calling get_qty_refunded_for_item() for each line can reload the same refunds on HPOS.
    $refunded = [];
    $credits = [];

    foreach ($refunds as $refund) {
        foreach ($refund->get_items() as $item) {
            $id = absint($item->get_meta('_refunded_item_id'));
            $refunded[$id] = ($refunded[$id] ?? 0) + $item->get_quantity();
            $credits[$id] = ($credits[$id] ?? 0) + (float)$item->get_total() + (float)$item->get_total_tax();
        }
    }

    $lines = $order->get_items();
    $remaining = [];
    $can_request_full = true;
    $decimals = wc_get_price_decimals();

    foreach ($lines as $id => $item) {
        $balance = (float)$item->get_total() + (float)$item->get_total_tax() + ($credits[$id] ?? 0);
        $quantity = $item->get_quantity() - abs($refunded[$id] ?? 0);

        if ((float)wc_format_decimal($balance, $decimals) <= 0) {
            continue;
        }

        if ($quantity < 1 || !apply_filters('woocommerce_order_item_visible', true, $item)) {
            $can_request_full = false;
            continue;
        }

        $remaining[$id] = (int)$quantity;

        if ($remaining[$id] < $quantity) {
            $can_request_full = false;
        }
    }

    return [
        'lines' => $lines,
        'remaining' => $remaining,
        'can_request_full' => $can_request_full
    ];
}

function wc_refunds_get_selection_hash(WC_Order $order, array $available): string {
    $items = [];
    $store = WC_Data_Store::load('order-item');

    foreach ($available['remaining'] as $id => $quantity) {
        $item = $available['lines'][$id];

        // The item object can retain old customizations after we refresh the metadata cache.
        $meta = $store->get_metadata($id, '', false);
        $items[$id] = [
            $quantity,
            $item->get_product_id('edit'),
            $item->get_variation_id('edit'),
            $item->get_name('edit'),
            array_filter($meta, static fn($key) => !str_starts_with($key, '_'), ARRAY_FILTER_USE_KEY)
        ];
    }

    ksort($items);

    return wp_hash(wp_json_encode([
        $order->get_id(),
        $order->get_currency(),
        $order->get_remaining_refund_amount(),
        $items,
        $available['can_request_full']
    ]));
}

function wc_refunds_validate_request_items(WC_Order $order, array $items, ?string $selection_hash = null, ?bool $partial = null): array|WP_Error|null {
    if (!$items) {
        return new WP_Error('wc_refunds_no_items', __('Select at least one item.', 'wc-refunds'));
    }

    // Line quantities can be cached independently of the order and its refunds.
    $ids = [];
    $refunds = $order->get_refunds();

    foreach ([$order, ...$refunds] as $source) {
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

    $available = wc_refunds_get_refundable_items($order, $refunds);

    return wc_refunds_validate_selection($order, $items, $available, $selection_hash, $partial ?? wc_refunds_get_options()['partial']);
}

function wc_refunds_validate_selection(WC_Order $order, array $items, array $available, ?string $selection_hash, bool $partial): array|WP_Error|null {
    // A refund made during review could otherwise turn a partial selection into a full request.
    if ($selection_hash !== null && !hash_equals(wc_refunds_get_selection_hash($order, $available), $selection_hash)) {
        return new WP_Error('wc_refunds_order_changed', __('This order has changed. Please review the items and quantities again.', 'wc-refunds'));
    }

    if (!$items) {
        return new WP_Error('wc_refunds_no_items', __('Select at least one item.', 'wc-refunds'));
    }

    foreach ($items as $id => $quantity) {
        if (!isset($available['lines'][$id]) || (!is_int($quantity) && !is_string($quantity))) {
            return new WP_Error('wc_refunds_invalid_item', __('Invalid order item or quantity.', 'wc-refunds'));
        }

        $quantity = filter_var($quantity, FILTER_VALIDATE_INT, [
            'options' => [
                'min_range' => 1,
                'max_range' => $available['remaining'][$id] ?? 0
            ],
        ]);

        if ($quantity === false) {
            return new WP_Error('wc_refunds_invalid_quantity', __('Select a valid quantity for each item.', 'wc-refunds'));
        }

        $items[$id] = $quantity;
    }

    // Only the account review explicitly offers the full balance, including shipping.
    if ($selection_hash !== null && $available['can_request_full'] && $items == $available['remaining']) {
        return null;
    }

    if (!$partial) {
        return new WP_Error('wc_refunds_partial_disabled', __('Select all items and quantities to request a refund for this order.', 'wc-refunds'));
    }

    return $items;
}
