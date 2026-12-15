<?php

defined('ABSPATH') || exit;

const WC_REFUNDS_MAX_WINDOW_DAYS = 3650;

function wc_refunds_get_option_defaults(): array {
    return [
        'wc_refunds_my_account' => 'no',
        'wc_refunds_guest_form' => 'no',
        'wc_refunds_window_days' => '30',
        'wc_refunds_order_statuses' => array_values(array_diff(wc_get_is_paid_statuses(), ['refund-requested'])),
        'wc_refunds_partial' => 'no',
        'wc_refunds_request_status' => '',
    ];
}

function wc_refunds_get_options(): array {
    $defaults = wc_refunds_get_option_defaults();
    wp_prime_option_caches(array_keys($defaults));

    $values = [];

    foreach ($defaults as $key => $default) {
        $values[$key] = get_option($key, $default);
    }

    $statuses = $values['wc_refunds_order_statuses'];
    $eligible = [];

    foreach ($defaults['wc_refunds_order_statuses'] as $status) {
        if (is_array($statuses) && in_array($status, $statuses, true)) {
            $eligible[] = $status;
        }
    }

    return [
        'methods' => [
            'my_account' => $values['wc_refunds_my_account'] === 'yes',
            'guest_form' => $values['wc_refunds_guest_form'] === 'yes',
        ],
        'window_days' => wc_refunds_parse_window_days($values['wc_refunds_window_days']) ?? 0,
        'order_statuses' => $eligible,
        'partial' => $values['wc_refunds_partial'] === 'yes',
        'request_status' => is_string($values['wc_refunds_request_status']) ? $values['wc_refunds_request_status'] : '',
    ];
}

function wc_refunds_parse_window_days(mixed $value): ?int {
    if (!is_string($value) && !is_int($value)) {
        return null;
    }

    if (is_string($value) && ctype_digit($value)) {
        $value = ltrim($value, '0');
    }

    $days = filter_var($value, FILTER_VALIDATE_INT, [
        'options' => [
            'min_range' => 1,
            'max_range' => WC_REFUNDS_MAX_WINDOW_DAYS,
        ],
    ]);

    return $days === false ? null : $days;
}
