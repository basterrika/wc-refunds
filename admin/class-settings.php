<?php

defined('ABSPATH') || exit;

class WC_Refunds_Settings extends WC_Settings_Page {

    private const int MAX_WINDOW_DAYS = 3650;

    public function __construct() {
        $this->id = 'wc_refunds';
        $this->label = __('Refunds', 'wc-refunds');
        parent::__construct();

        add_action('woocommerce_admin_field_wc_refunds_order_statuses', [$this, 'output_order_statuses']);
        add_filter('woocommerce_admin_settings_sanitize_option_wc_refunds_window_days', [$this, 'sanitize_window_days']);
        add_filter('woocommerce_admin_settings_sanitize_option_wc_refunds_order_statuses', [$this, 'sanitize_order_statuses'], 10, 2);
    }

    protected function get_settings_for_default_section(): array {
        $statuses = [];
        foreach (wc_get_is_paid_statuses() as $status) {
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
                'default' => 'no',
                'autoload' => false,
            ],
            [
                'desc' => __('Allow requests through the guest form', 'wc-refunds'),
                'id' => 'wc_refunds_guest_form',
                'type' => 'checkbox',
                'checkboxgroup' => 'end',
                'default' => 'no',
                'autoload' => false,
            ],
            [
                'title' => __('Request window (days)', 'wc-refunds'),
                'desc' => __('The request window starts on the payment date.', 'wc-refunds'),
                'id' => 'wc_refunds_window_days',
                'type' => 'number',
                'default' => '30',
                'custom_attributes' => ['min' => 1, 'max' => self::MAX_WINDOW_DAYS, 'step' => 1, 'required' => 'required'],
                'autoload' => false,
            ],
            [
                'title' => __('Eligible order statuses', 'wc-refunds'),
                'desc' => __('Select at least one paid order status.', 'wc-refunds'),
                'id' => 'wc_refunds_order_statuses',
                'type' => 'wc_refunds_order_statuses',
                'is_option' => !empty($statuses),
                'options' => $statuses,
                'default' => array_keys($statuses),
                'autoload' => false,
            ],
            [
                'title' => __('Partial refunds', 'wc-refunds'),
                'desc' => __('Allow requests for individual items', 'wc-refunds'),
                'id' => 'wc_refunds_partial',
                'type' => 'checkbox',
                'default' => 'no',
                'autoload' => false,
            ],
            ['type' => 'sectionend'],
        ];
    }

    public function sanitize_window_days($value): ?int {
        if (is_string($value) && ctype_digit($value)) {
            $value = ltrim($value, '0');
        }

        $days = filter_var($value, FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => self::MAX_WINDOW_DAYS],
        ]);

        if ($days === false) {
            WC_Admin_Settings::add_error(sprintf(
                __('Enter a whole number of days between 1 and %d.', 'wc-refunds'),
                self::MAX_WINDOW_DAYS
            ));

            return null;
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
