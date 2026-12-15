<?php

defined('ABSPATH') || exit;

/**
 * Verify access to the order before showing the customer any eligibility errors.
 *
 * @param 'my_account'|'guest_form' $method The request method used by the caller.
 */
function wc_refunds_check_eligibility(WC_Order $order, string $method, ?array $options = null): true|WP_Error {
    $options ??= wc_refunds_get_options();

    if (empty($options['methods'][$method])) {
        return new WP_Error('wc_refunds_method_disabled', __('This refund request method is unavailable.', 'wc-refunds'));
    }

    $pending = wc_refunds_get_pending_request($order);

    if ($pending) {
        // A refund recorded while the plugin was inactive missed the WooCommerce hook.
        if ((float)$order->get_total_refunded() > 0 && wc_refunds_get_request_progress($order, $pending)['complete']) {
            wc_refunds_queue_resolution($order, $pending['id']);
        }

        return new WP_Error('wc_refunds_request_pending', __('A refund request is already pending for this order.', 'wc-refunds'));
    }

    if (!$order->get_id() || !$order->is_paid() || !$order->has_status($options['order_statuses'])) {
        return new WP_Error('wc_refunds_ineligible_order', __('This order is not eligible for a refund request.', 'wc-refunds'));
    }

    $paid_at = $order->get_date_paid('edit')?->getTimestamp();
    $now = time();

    if (!$paid_at || $paid_at > $now) {
        return new WP_Error('wc_refunds_invalid_payment_date', __('The payment date could not be verified.', 'wc-refunds'));
    }

    if ($now - $paid_at >= $options['window_days'] * DAY_IN_SECONDS) {
        return new WP_Error('wc_refunds_window_closed', __('The refund request window has closed.', 'wc-refunds'));
    }

    if ((float)$order->get_remaining_refund_amount() <= 0) {
        return new WP_Error('wc_refunds_no_balance', __('There is no amount left to refund on this order.', 'wc-refunds'));
    }

    return true;
}
