<?php

use Automattic\WooCommerce\Caches\OrderCache;
use Automattic\WooCommerce\Caching\WPCacheEngine;
use Automattic\WooCommerce\Enums\OrderStatus;
use Automattic\WooCommerce\Internal\DataStores\Orders\OrdersTableDataStoreMeta;
use Automattic\WooCommerce\Utilities\OrderUtil;

defined('ABSPATH') || exit;

function wc_refunds_get_request_meta(WC_Order $order, ?string $status = 'pending', ?string $request_id = null): ?WC_Meta_Data {
    $latest = null;
    $latest_key = null;

    foreach ($order->get_meta('_wc_refunds_request', false, 'edit') as $meta) {
        $request = $meta->value;

        if (!is_array($request) || !isset($request['id'], $request['created_at'], $request['status'])
            || ($status !== null && $request['status'] !== $status)
            || ($status === null && !in_array($request['status'], ['pending', 'resolved'], true))
            || ($request_id !== null && $request['id'] !== $request_id)) {
            continue;
        }

        // Sync can assign a higher metadata ID to an earlier request.
        $key = [$request['status'] === 'pending', $request['created_at'], $meta->id];

        if ($latest_key === null || $key > $latest_key) {
            $latest = $meta;
            $latest_key = $key;
        }
    }

    return $latest;
}

function wc_refunds_get_pending_request(WC_Order $order): ?array {
    return wc_refunds_get_request_meta($order)?->value;
}

function wc_refunds_get_request_item_name(array $items, int $id): string {
    if (!isset($items[$id])) {
        /* translators: %d: ID of an item removed from the order. */
        return sprintf(__('Order item #%d', 'wc-refunds'), $id);
    }

    $item = $items[$id];
    $meta = wc_display_item_meta($item, ['echo' => false, 'before' => '', 'after' => '', 'separator' => ' · ']);

    return wp_strip_all_tags($item->get_name() . ($meta ? ' (' . $meta . ')' : ''), true);
}

function wc_refunds_get_request_details(WC_Order $order, array $request): string {
    return implode("\n", wc_refunds_get_request_lines($order, $request['items']));
}

function wc_refunds_get_request_lines(WC_Order $order, ?array $quantities): array {
    if (!$quantities) {
        return [__('Full remaining balance, including shipping.', 'wc-refunds')];
    }

    $items = $order->get_items();
    $lines = [];

    foreach ($quantities as $id => $quantity) {
        $lines[] = wc_refunds_get_request_item_name($items, $id) . ' × ' . (int)$quantity;
    }

    return $lines;
}

function wc_refunds_add_request_note(WC_Order $order, array $request): void {
    try {
        $note = $request['status'] === 'pending'
            ? __('The customer requested a refund.', 'wc-refunds') . "\n" . wc_refunds_get_request_details($order, $request)
            : __('Refund request resolved automatically after WooCommerce recorded the refund.', 'wc-refunds');

        // Keep literal angle brackets escaped when turning formatted item metadata into a note.
        $note = strtr(wp_specialchars_decode($note, ENT_QUOTES), ['<' => '&lt;', '>' => '&gt;']);

        if (!$order->add_order_note(wp_slash($note))) {
            wc_get_logger()->error('Unable to add the refund request note.', ['source' => 'wc-refunds', 'order_id' => $order->get_id()]);
        }
    }
    catch (Throwable $exception) {
        wc_refunds_log_request_error($order->get_id(), 'Refund request note failed.', $exception);
    }
}

function wc_refunds_request_is_saved(WC_Order $order, string $request_id, string $status = 'pending'): bool {
    $order->read_meta_data(true);

    return wc_refunds_get_request_meta($order, $status, $request_id) !== null;
}

function wc_refunds_save_request(WC_Order $order, array $request, ?int $meta_id = null): ?WC_Order {
    try {
        if ($meta_id === null) {
            $order->add_meta_data('_wc_refunds_request', $request);
        }
        else {
            $order->update_meta_data('_wc_refunds_request', $request, $meta_id);
        }

        $order->save();
    }
    catch (Throwable $exception) {
        // A hook can throw after the write. Verify the stored request without writing it again.
        $current = wc_refunds_get_fresh_order($order->get_id());

        if (!$current || !wc_refunds_request_is_saved($current, $request['id'], $request['status'])) {
            throw $exception;
        }

        wc_refunds_log_request_error($order->get_id(), 'Refund request confirmed after a save exception.', $exception);

        return $current;
    }

    return wc_refunds_request_is_saved($order, $request['id'], $request['status']) ? $order : null;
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

    $prefix = WC_Cache_Helper::get_cache_prefix('orders');
    wp_cache_delete_multiple([$prefix . 'total_refunded' . $order_id, $prefix . 'refund_ids' . $order_id], 'orders');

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

        $order->read_meta_data(true);

        $options = wc_refunds_get_options();
        $eligible = wc_refunds_check_eligibility($order, $method, $options);

        if (is_wp_error($eligible)) {
            return $eligible;
        }

        $refunds = $order->get_refunds();
        $selection = null;

        if ($items !== null) {
            $selection = wc_refunds_validate_request_items($order, $items, $method === 'my_account' ? $selection_hash : null, $options['partial'], $refunds);

            if (is_wp_error($selection)) {
                return $selection;
            }
        }

        $request = [
            'id' => wp_generate_uuid4(),
            'status' => 'pending',
            'created_at' => time(),
            'method' => $method,
            'order_status' => $order->get_status('edit'),
            'request_status' => $options['request_status'],
            'items' => $selection,
            'prior_refund_ids' => array_map(static fn($refund) => $refund->get_id(), $refunds),
        ];

        // Keep null as the full-balance signal, even if an earlier refund is later deleted.
        if ($selection === null) {
            $request['full_items'] = $items === null
                ? wc_refunds_get_refundable_items($order, $refunds)['remaining']
                : array_map('intval', $items);
        }

        // Status listeners must be able to read the request as soon as the order changes.
        $order = wc_refunds_save_request($order, $request);

        if (!$order) {
            return new WP_Error('wc_refunds_save_failed', __('Unable to save the refund request. Please try again.', 'wc-refunds'));
        }

        wc_refunds_add_request_note($order, $request);

        if ($options['request_status'] !== '') {
            try {
                $current = wc_refunds_get_fresh_order($order_id);
                $order = $current ?? $order;

                if ($current && $current->get_status('edit') === $request['order_status']
                    && wc_refunds_get_request_meta($current, 'pending', $request['id'])) {
                    wc_refunds_update_order_status($current, $options['request_status']);
                }
            }
            catch (Throwable $exception) {
                wc_refunds_log_request_error($order_id, 'Refund request status update failed.', $exception);
            }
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
        do_action('wc_refunds_request_created', $order, $request);
    }
    catch (Throwable $exception) {
        wc_refunds_log_request_error($order_id, 'Refund request callback failed.', $exception);
    }

    return $request;
}

function wc_refunds_get_latest_request(int $order_id): ?array {
    if (OrderUtil::custom_orders_table_datastore_cache_enabled()) {
        if (method_exists(OrdersTableDataStoreMeta::class, 'clear_cached_data')) {
            wc_get_container()->get(OrdersTableDataStoreMeta::class)->clear_cached_data([$order_id]);
        }
        else {
            wc_get_container()->get(WPCacheEngine::class)->delete_cached_object($order_id, 'orders_meta');
        }
    }

    $lookup = new WC_Order();
    $lookup->set_id($order_id);
    $lookup->read_meta_data(true);

    return wc_refunds_get_request_meta($lookup, null)?->value;
}

function wc_refunds_request_is_locked(int $order_id): bool {
    global $wpdb;

    return (bool)$wpdb->get_var($wpdb->prepare(
        "SELECT 1 FROM $wpdb->options WHERE option_name = %s",
        'wc_refunds_request_' . $order_id . '.lock'
    ));
}

function wc_refunds_has_concurrent_request(int $order_id): bool {
    if (wc_refunds_request_is_locked($order_id)) {
        return true;
    }

    if ((wc_refunds_get_latest_request($order_id)['status'] ?? '') !== 'pending') {
        return false;
    }

    if (!OrderUtil::custom_orders_table_usage_is_enabled()) {
        clean_post_cache($order_id);
    }

    return true;
}

add_action('woocommerce_before_order_refund_object_save', 'wc_refunds_track_refund');
add_action('woocommerce_create_refund', 'wc_refunds_track_refund', 10, 2);

function wc_refunds_tracked_refunds(): WeakMap {
    // WooCommerce keeps the refund alive through its final hook, even if the submission failed.
    static $tracked = new WeakMap();

    return $tracked;
}

function wc_refunds_is_tracked_refund(int $refund_id): bool {
    foreach (wc_refunds_tracked_refunds() as $refund => $marked) {
        if ($marked && $refund->get_id() === $refund_id) {
            return true;
        }
    }

    return false;
}

function wc_refunds_track_refund(WC_Order_Refund $refund, ?array $args = null): void {
    $tracked = wc_refunds_tracked_refunds();

    if ($args !== null) {
        // Only the second hook knows the payment method. A retry can reuse a previous refund ID.
        $retry = !empty($args['refund_id']);

        if (empty($tracked[$refund]) && (!$retry || !$refund->meta_exists('_wc_refunds_in_progress'))) {
            return;
        }

        $tracked[$refund] = true;
        $manual = empty($args['refund_payment']);

        if ($manual || $retry) {
            $refund->update_meta_data('_wc_refunds_in_progress', [
                'started_at' => time(),
                'manual_amount' => $manual ? (float)$refund->get_amount('edit') : null,
            ]);
        }

        return;
    }

    $order_id = $refund->get_parent_id('edit');

    if (!$order_id || ($refund->get_id() && ($tracked[$refund] ?? null) !== false)) {
        return;
    }

    try {
        if ($refund->get_id()) {
            unset($tracked[$refund]);

            if (!wc_refunds_has_concurrent_request($order_id)) {
                return;
            }
        }
        else {
            if ((float)$refund->get_total('edit') < 0) {
                return;
            }

            $order = wc_get_order($order_id);

            if (!$order instanceof WC_Order) {
                return;
            }

            // WooCommerce saves a zero total first. Recheck once before it writes the credit.
            $status = $order->get_status('edit') === 'refund-requested' ? null : 'pending';

            if (!wc_refunds_get_request_meta($order, $status)) {
                $tracked[$refund] = false;
                return;
            }
        }

        $refund->add_meta_data('_wc_refunds_in_progress', ['started_at' => time()]);

        // On an existing HPOS refund the next save writes the total before its metadata.
        if ($refund->get_id() && OrderUtil::custom_orders_table_usage_is_enabled()) {
            $refund->save_meta_data();
        }

        $tracked[$refund] = true;
    }
    catch (Throwable $exception) {
        wc_refunds_log_request_error($order_id, 'Unable to track the pending refund.', $exception);
    }
}

function wc_refunds_confirm_refund(int $order_id, int $refund_id): void {
    try {
        $refund = wc_get_order($refund_id);

        if ($refund instanceof WC_Order_Refund && $refund->get_parent_id('edit') === $order_id && $refund->meta_exists('_wc_refunds_in_progress')) {
            $refund->delete_meta_data('_wc_refunds_in_progress');

            // A manual credit below the currency precision looks like the preliminary tax save.
            if (!OrderUtil::custom_orders_table_usage_is_enabled() && (float)$refund->get_total('edit') === 0.0
                && (float)$refund->get_amount('edit') > 0 && !$refund->get_refunded_payment('edit')) {
                $refund->update_meta_data('_wc_refunds_confirmed_amount', $refund->get_amount('edit'));
            }

            $refund->save();
        }
    }
    catch (Throwable $exception) {
        wc_refunds_log_request_error($order_id, 'Refund confirmation failed.', $exception);
    }
}

function wc_refunds_get_request_progress(WC_Order $order, array $request): array {
    $requested = $request['items'] ?? $request['full_items'] ?? null;
    $previous = [];
    $refunded = [];
    $credits = [];
    $latest_refund_id = 0;
    $interrupted = null;
    $total = 0;
    $hpos = OrderUtil::custom_orders_table_usage_is_enabled();
    $decimals = wc_get_price_decimals();
    $prior_ids = isset($request['prior_refund_ids']) ? array_flip($request['prior_refund_ids']) : null;

    foreach ($order->get_refunds() as $refund) {
        $refund_total = (float)$refund->get_total('edit');
        $credit = (float)$refund->get_amount('edit');

        if ($refund_total > 0 || ($hpos && $refund_total === 0.0)) {
            continue;
        }

        $marker = $refund->get_meta('_wc_refunds_in_progress', true, 'edit');

        if ($marker !== '') {
            $marked_at = $marker['started_at'] ?? null;

            if (!is_int($marked_at) || $marked_at <= 0 || $marked_at > time() - 15 * MINUTE_IN_SECONDS
                || (($marker['manual_amount'] ?? null) !== $credit && !$refund->get_refunded_payment('edit'))) {
                continue;
            }
        }

        // Requests created before we recorded refund IDs only have a submission time.
        $prior = $prior_ids === null
            ? $refund->get_date_created()?->getTimestamp() < $request['created_at']
            : isset($prior_ids[$refund->get_id()]);

        // Legacy storage exposes the amount before the first save writes the payment marker.
        if ($refund_total === 0.0 && !$prior && $marker === '' && !$refund->get_refunded_payment('edit')
            && (float)$refund->get_meta('_wc_refunds_confirmed_amount', true, 'edit') !== $credit) {
            continue;
        }

        if ($prior && $requested === null) {
            $previous[] = $refund;
        }

        if ($credit <= 0) {
            continue;
        }

        // HPOS sums rounded order totals. Legacy storage sums the original refund amounts.
        $total += $hpos ? -$refund_total : $credit;

        if (!$prior && $refund->get_id() > $latest_refund_id) {
            $latest_refund_id = $refund->get_id();
            $interrupted = $marker !== '' ? $refund : null;
        }

        foreach ($refund->get_items() as $item) {
            $id = absint($item->get_meta('_refunded_item_id'));
            $amount = (float)$item->get_total() + (float)$item->get_total_tax();

            if ($amount >= 0) {
                continue;
            }

            $credits[$id] = ($credits[$id] ?? 0) + $amount;

            if (!$prior) {
                $refunded[$id] = ($refunded[$id] ?? 0) + max(0, -$item->get_quantity());
            }
        }
    }

    // The order balance can include a different worker's unconfirmed refund.
    $full = $latest_refund_id && (float)wc_format_decimal((float)$order->get_total() - $total, $decimals) <= 0;
    $requested ??= wc_refunds_get_refundable_items($order, $previous)['remaining'];
    $items = [];

    // A full request includes shipping, even after every product has been refunded.
    $started = $full || ($request['items'] === null && $latest_refund_id);
    $complete = !empty($request['items']);

    foreach ($requested as $id => $quantity) {
        $credited = isset($refunded[$id]);
        $count = $full ? $quantity : min($quantity, $refunded[$id] ?? 0);

        // Only check the amount when a credit might cover more than its recorded quantity.
        if ($credited && $count < $quantity) {
            $lines ??= $order->get_items();

            if (isset($lines[$id]) && wc_refunds_line_balance($lines[$id], $credits[$id], $decimals) <= 0) {
                $count = $quantity;
            }
        }

        $items[$id] = ['requested' => $quantity, 'refunded' => $count, 'credited' => $credited];
        $started = $started || $credited;
        $complete = $complete && $count >= $quantity;
    }

    return ['items' => $items, 'started' => $started, 'complete' => $full || $complete, 'full' => $full, 'interrupted' => $full ? $interrupted : null];
}

function wc_refunds_queue_resolution(WC_Order $order, string $request_id): void {
    $hook = 'wc_refunds_retry_resolution';
    $args = [$order->get_id(), $request_id];

    // A concurrent save can overwrite the status WooCommerce just set.
    if ($order->get_status('edit') === OrderStatus::REFUNDED) {
        $args[] = true;
    }

    // Let an in-flight payment finish or roll back before checking the saved refund.
    if (!as_schedule_single_action(time() + MINUTE_IN_SECONDS + 1, $hook, $args, 'wc-refunds', true)
        && !as_has_scheduled_action($hook, $args, 'wc-refunds')) {
        wc_get_logger()->error('Unable to queue the refund request check.', ['source' => 'wc-refunds', 'order_id' => $order->get_id()]);
    }
}

function wc_refunds_has_refunded_status_check(int $order_id, string $request_id): bool {
    return as_has_scheduled_action('wc_refunds_retry_resolution', [$order_id, $request_id, true], 'wc-refunds');
}

// The final refund hook can run after a concurrent status restoration has already finished.
add_action('woocommerce_order_status_refund-requested_to_refunded', 'wc_refunds_queue_refunded_status_check', 10, 2);

function wc_refunds_queue_refunded_status_check(int $order_id, WC_Order $order): void {
    try {
        $request = wc_refunds_get_request_meta($order, null)?->value;

        // A nested refund can see the resolved request before the original status save finishes.
        if ($request && ($request['status'] === 'resolved' || wc_refunds_request_is_locked($order_id)
            || wc_refunds_get_fresh_order($order_id)?->get_status('edit') !== OrderStatus::REFUNDED)) {
            wc_refunds_queue_resolution($order, $request['id']);
        }
    }
    catch (Throwable $exception) {
        wc_refunds_log_request_error($order_id, 'Unable to queue the refunded status check.', $exception);
    }
}

// WooCommerce can still roll back the refund when its earlier notification hooks run.
add_action('woocommerce_order_refunded', static function(int $order_id, int $refund_id = 0): void {
    wc_refunds_resolve_request($order_id, refund_id: $refund_id);
}, PHP_INT_MAX, 2);
add_action('wc_refunds_retry_resolution', 'wc_refunds_resolve_request', 10, 3);

function wc_refunds_resolve_request(int $order_id, ?string $request_id = null, bool $was_refunded = false, int $refund_id = 0): void {
    try {
        // Read the lock first so a submission that just released it is visible in the request lookup.
        $submitting = $request_id === null && wc_refunds_request_is_locked($order_id);
        $request = wc_refunds_get_latest_request($order_id);

        if ($refund_id && ($request || $submitting || wc_refunds_is_tracked_refund($refund_id))) {
            wc_refunds_confirm_refund($order_id, $refund_id);
        }

        if (($request['status'] ?? '') !== 'pending') {
            if ($was_refunded && $request_id) {
                wc_refunds_repair_refunded_status($order_id, $request_id);
            }
            elseif ($request_id === null && $request && wc_refunds_has_refunded_status_check($order_id, $request['id'])) {
                wc_refunds_repair_refunded_status($order_id, $request['id']);
            }
            elseif ($submitting) {
                // A new submission may not have an ID yet, even if an older request is visible.
                wc_refunds_queue_resolution(wc_get_order($order_id), '');
            }

            return;
        }

        require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

        $lock = 'wc_refunds_request_' . $order_id;

        if (!WP_Upgrader::create_lock($lock, MINUTE_IN_SECONDS)) {
            if ($request_id === null) {
                wc_refunds_queue_resolution(wc_get_order($order_id), $request['id']);
            }
            else {
                wc_get_logger()->error('Unable to lock the refund request for resolution.', ['source' => 'wc-refunds', 'order_id' => $order_id]);
            }

            return;
        }

        try {
            $order = wc_refunds_get_fresh_order($order_id);
            $order?->read_meta_data(true);
            $meta = $order ? wc_refunds_get_request_meta($order, 'pending', $request_id ?: $request['id']) : null;

            if (!$meta?->id) {
                return;
            }

            $request = $meta->value;
            $progress = wc_refunds_get_request_progress($order, $request);

            if (!$progress['complete']) {
                return;
            }

            $request['status'] = 'resolved';
            $request['closed_at'] = time();

            $order = wc_refunds_save_request($order, $request, $meta->id);

            if (!$order) {
                wc_get_logger()->error('Unable to save the resolved refund request.', ['source' => 'wc-refunds', 'order_id' => $order_id]);

                return;
            }

            wc_refunds_add_request_note($order, $request);

            if (($request['request_status'] ?? 'refund-requested') === 'refund-requested'
                && $order->get_status('edit') === 'refund-requested') {
                wc_refunds_restore_order_status($order_id, $request['order_status'], $was_refunded && $progress['full'], $progress['interrupted']);

                if (wc_refunds_has_refunded_status_check($order_id, $request['id'])) {
                    wc_refunds_repair_refunded_status($order_id, $request['id']);
                }
            }
        }
        finally {
            WP_Upgrader::release_lock($lock);
        }
    }
    catch (Throwable $exception) {
        // An exception escaping this hook can cause WooCommerce to roll back the refund.
        wc_refunds_log_request_error($order_id, 'Automatic refund request resolution failed.', $exception);
    }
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

function wc_refunds_line_balance(WC_Order_Item $item, float $credits, int $decimals): float {
    return (float)wc_format_decimal((float)$item->get_total() + (float)$item->get_total_tax() + $credits, $decimals);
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
        $quantity = $item->get_quantity() - abs($refunded[$id] ?? 0);

        if (wc_refunds_line_balance($item, $credits[$id] ?? 0, $decimals) <= 0) {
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

function wc_refunds_validate_request_items(WC_Order $order, array $items, ?string $selection_hash = null, ?bool $partial = null, ?array $refunds = null): array|WP_Error|null {
    if (!$items) {
        return new WP_Error('wc_refunds_no_items', __('Select at least one item.', 'wc-refunds'));
    }

    // Line quantities can be cached independently of the order and its refunds.
    $ids = [];
    $refunds ??= $order->get_refunds();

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
