<?php

defined('ABSPATH') || exit;

class WC_Refunds_Settings extends WC_Settings_Page {

    public function __construct() {
        $this->id = 'wc_refunds';
        $this->label = __('Refunds', 'wc-refunds');
        parent::__construct();

        add_action('woocommerce_admin_field_wc_refunds_order_statuses', [$this, 'output_order_statuses']);
        add_filter('woocommerce_admin_settings_sanitize_option_wc_refunds_window_days', [$this, 'sanitize_window_days']);
        add_filter('woocommerce_admin_settings_sanitize_option_wc_refunds_order_statuses', [$this, 'sanitize_order_statuses'], 10, 2);
    }

    protected function get_settings_for_default_section(): array {
        $defaults = wc_refunds_get_option_defaults();
        wp_prime_option_caches(array_keys($defaults));

        $statuses = [];

        foreach ($defaults['wc_refunds_order_statuses'] as $status) {
            $statuses[$status] = wc_get_order_status_name($status);
        }

        return [
            [
                'title' => __('Refund requests', 'wc-refunds'),
                'type' => 'title',
            ],
            [
                'title' => __('Request methods', 'wc-refunds'),
                'desc' => __('Allow requests from My Account', 'wc-refunds'),
                'id' => 'wc_refunds_my_account',
                'type' => 'checkbox',
                'checkboxgroup' => 'start',
                'default' => $defaults['wc_refunds_my_account'],
                'autoload' => false,
            ],
            [
                'desc' => __('Allow requests through the guest form', 'wc-refunds'),
                'id' => 'wc_refunds_guest_form',
                'type' => 'checkbox',
                'checkboxgroup' => 'end',
                'default' => $defaults['wc_refunds_guest_form'],
                'autoload' => false,
            ],
            [
                'title' => __('Request window (days)', 'wc-refunds'),
                'desc' => __('The request window starts on the payment date.', 'wc-refunds'),
                'id' => 'wc_refunds_window_days',
                'type' => 'number',
                'default' => $defaults['wc_refunds_window_days'],
                'custom_attributes' => [
                    'min' => 1,
                    'max' => WC_REFUNDS_MAX_WINDOW_DAYS,
                    'step' => 1,
                    'required' => 'required'
                ],
                'autoload' => false,
            ],
            [
                'title' => __('Eligible order statuses', 'wc-refunds'),
                'desc' => __('Select at least one paid order status.', 'wc-refunds'),
                'id' => 'wc_refunds_order_statuses',
                'type' => 'wc_refunds_order_statuses',
                'is_option' => !empty($statuses),
                'options' => $statuses,
                'default' => $defaults['wc_refunds_order_statuses'],
                'autoload' => false,
            ],
            [
                'title' => __('Partial refunds', 'wc-refunds'),
                'desc' => __('Allow requests for individual items', 'wc-refunds'),
                'id' => 'wc_refunds_partial',
                'type' => 'checkbox',
                'default' => $defaults['wc_refunds_partial'],
                'autoload' => false,
            ],
            [
                'title' => __('Order status after request', 'wc-refunds'),
                'desc' => __('A custom status can help a returns service find orders. Changing it may affect downloads and other automations.', 'wc-refunds'),
                'id' => 'wc_refunds_request_status',
                'type' => 'select',
                'options' => ['' => __('Keep current status', 'wc-refunds')] + wc_refunds_get_request_statuses(),
                'default' => $defaults['wc_refunds_request_status'],
                'autoload' => false,
            ],
            ['type' => 'sectionend'],
        ];
    }

    public function sanitize_window_days($value): ?int {
        $days = wc_refunds_parse_window_days($value);

        if ($days === null) {
            WC_Admin_Settings::add_error(sprintf(
                /* translators: %d: Maximum number of days allowed for refund requests. */
                __('Enter a whole number of days between 1 and %d.', 'wc-refunds'),
                WC_REFUNDS_MAX_WINDOW_DAYS
            ));
        }

        return $days;
    }

    public function output_order_statuses(array $field): void {
        $checkboxes = [];
        $options = $field['options'];

        foreach ($options as $status => $label) {
            $checkboxes[] = [
                'title' => $status === array_key_first($options) ? $field['title'] : '',
                'desc' => $label,
                'desc_tip' => $status === array_key_last($options) ? $field['desc'] : false,
                'id' => $field['id'] . '_' . $status,
                'field_name' => $field['id'] . '[' . $status . ']',
                'type' => 'checkbox',
                'value' => wc_bool_to_string(in_array($status, (array)$field['value'], true)),
                'checkboxgroup' => match (true) {
                    count($options) === 1 => null,
                    $status === array_key_first($options) => 'start',
                    $status === array_key_last($options) => 'end',
                    default => '',
                },
            ];
        }

        WC_Admin_Settings::output_fields($checkboxes);
    }

    public function sanitize_order_statuses($value, array $option): ?array {
        $value = (array)$value;
        $statuses = array_intersect(array_keys($option['options']), array_keys($value, '1', true));

        if (!$statuses || count($statuses) !== count($value)) {
            WC_Admin_Settings::add_error(__('Select one or more eligible paid order statuses.', 'wc-refunds'));

            return null;
        }

        return array_values($statuses);
    }
}
