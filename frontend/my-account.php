<?php

defined('ABSPATH') || exit;

function wc_refunds_setup_account_order(): void {
    $step = wc_get_post_data_by_key('wc_refunds_request');
    $items = [];
    $hash = null;

    if (in_array($step, ['review', 'submit'], true)) {
        $order_id = filter_var(get_query_var('view-order'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $nonce = wc_get_post_data_by_key('wc_refunds_nonce');
        $hash = wc_get_post_data_by_key('wc_refunds_selection');
        $input = wc_get_post_data_by_key('wc_refunds_items', []);

        if (is_array($input)) {
            foreach ($input as $id => $quantity) {
                if (is_string($quantity) && ctype_digit($quantity)) {
                    $quantity = ltrim($quantity, '0') ?: '0';
                }

                if ($quantity !== '0') {
                    $items[$id] = $quantity;
                }
            }
        }

        $can_view_order = $order_id && current_user_can('view_order', $order_id);

        if (
            !$can_view_order ||
            !is_string($nonce) ||
            !is_string($hash) ||
            $hash === '' ||
            !wp_verify_nonce($nonce, wc_refunds_form_action($order_id, $hash, $step === 'review' ? null : $items))
        ) {
            wc_add_notice(__('Unable to verify your refund request. Please try again.', 'wc-refunds'), 'error');
            $redirect = $can_view_order
                ? wc_get_endpoint_url('view-order', $order_id, wc_get_page_permalink('myaccount'))
                : wc_get_account_endpoint_url('orders');

            wp_safe_redirect($redirect, 303);
            exit;
        }

        if ($step === 'submit') {
            $result = wc_refunds_create_request($order_id, 'my_account', $items, get_current_user_id(), $hash);

            if (is_wp_error($result)) {
                wc_add_notice($result->get_error_message(), 'error');
            }
            else {
                wc_add_notice(__('Your refund request was submitted.', 'wc-refunds'));
            }

            wp_safe_redirect(wc_get_endpoint_url('view-order', $order_id, wc_get_page_permalink('myaccount')), 303);
            exit;
        }
    }
    else {
        $select = get_query_var('wc_refunds_select') || filter_input(INPUT_GET, 'request-refund') === '';
        $step = $select ? 'select' : 'view';

        if ($step === 'select') {
            $items = filter_input(INPUT_GET, 'wc_refunds_items', FILTER_VALIDATE_INT, FILTER_REQUIRE_ARRAY) ?: [];

            if ($items) {
                $hash = (string)filter_input(INPUT_GET, 'wc_refunds_selection', FILTER_SANITIZE_FULL_SPECIAL_CHARS);
            }
        }
    }

    if ($step === 'view') {
        add_action('woocommerce_after_order_details', 'wc_refunds_show_account_form', 20);

        return;
    }

    // WooCommerce verifies order access before firing this hook.
    add_action('woocommerce_view_order', static function(int $id) use ($step, $items, $hash): void {
        $order = wc_get_order($id);

        if ($order instanceof WC_Order) {
            wc_refunds_show_account_form($order, $step, $items, $hash);
        }
    }, 9);
}

// Bind the final submission to the exact quantities the customer reviewed.
function wc_refunds_form_action(int $order_id, string $hash, ?array $items): string {
    return 'wc_refunds_' . $order_id . '_' . $hash . '_' . wp_json_encode($items);
}

function wc_refunds_show_account_form(WC_Order $order, string $step = 'view', array $items = [], ?string $hash = null): void {
    if ($order->get_id() !== (int)get_query_var('view-order') || $order->get_customer_id('edit') !== get_current_user_id()) {
        return;
    }

    $options = wc_refunds_get_options();
    $eligible = wc_refunds_check_eligibility($order, 'my_account', $options);

    if (is_wp_error($eligible)) {
        if ($eligible->get_error_code() === 'wc_refunds_request_pending') {
            wc_print_notice(esc_html__('Your refund request is pending review.', 'wc-refunds'), 'notice');
        }
        elseif ($step !== 'view') {
            wc_print_notice($eligible->get_error_message(), 'notice');
        }

        return;
    }

    $available = wc_refunds_get_refundable_items($order, $order->get_refunds());

    if (!$available['remaining'] || (!$options['partial'] && !$available['can_request_full'])) {
        if ($step !== 'view') {
            wc_print_notice(esc_html__('There are no items available for a refund request.', 'wc-refunds'), 'notice');
        }

        return;
    }

    $url = wc_get_endpoint_url('request-refund', '', $order->get_view_order_url());

    if ($step === 'view') {
        echo '<p><a href="' . esc_url($url) . '">' . esc_html__('Request a refund', 'wc-refunds') . '</a></p>';

        return;
    }

    // The order total and billing details don't belong in a refund request.
    remove_action('woocommerce_view_order', 'woocommerce_order_details_table');

    $review = $step === 'review';
    $full = false;

    if ($hash !== null) {
        $selection = wc_refunds_validate_selection($order, $items, $available, $hash, $options['partial']);

        if (is_wp_error($selection)) {
            wc_print_notice($selection->get_error_message(), 'error');

            $items = [];
            $review = false;
            $hash = null;
        }
        else {
            $full = $selection === null;
        }
    }

    wc_get_template('myaccount/form-refund-request.php', [
        'order' => $order,
        'url' => $url,
        'lines' => array_intersect_key($available['lines'], $review ? $items : $available['remaining']),
        'remaining' => $available['remaining'],
        'items' => $items,
        'partial' => $options['partial'],
        'review' => $review,
        'full' => $full,
        'hash' => $hash ?? wc_refunds_get_selection_hash($order, $available),
    ], 'wc-refunds/', dirname(__DIR__) . '/templates/');
}
