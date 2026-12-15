<?php

use Automattic\WooCommerce\Utilities\OrderUtil;

defined('ABSPATH') || exit;

add_action('add_meta_boxes', static function($screen, $object): void {
    if (!function_exists('wc_get_page_screen_id') || $screen !== wc_get_page_screen_id('shop-order')) {
        return;
    }

    $order = OrderUtil::init_theorder_object($object);

    if (!$order instanceof WC_Order) {
        return;
    }

    if (
        !current_user_can('edit_shop_order', $order->get_id()) &&
        (!OrderUtil::custom_orders_table_usage_is_enabled() || !current_user_can('manage_woocommerce'))
    ) {
        return;
    }

    $current = wc_refunds_get_request_meta($order, null);

    if (!$current) {
        return;
    }

    $request = $current->value;
    $progress = wc_refunds_get_request_progress($order, $request);

    if ($request['status'] === 'pending' && $progress['complete']) {
        wc_refunds_queue_resolution($order, $request['id']);
    }

    add_meta_box('wc-refunds-request', __('Refund request', 'wc-refunds'), static function() use ($order, $current, $progress): void {
        wc_refunds_render_request($order, $current->value, $progress);

        $history = [];

        foreach ($order->get_meta('_wc_refunds_request', false, 'edit') as $meta) {
            $request = $meta->value;

            if ($meta->id === $current->id || !is_array($request) || !isset($request['created_at'])
                || !in_array($request['status'] ?? '', ['pending', 'resolved'], true)) {
                continue;
            }

            $request['meta_id'] = $meta->id;
            $history[] = $request;
        }

        if ($history) {
            wc_refunds_render_request_history($order, wp_list_sort($history, ['created_at' => 'DESC', 'meta_id' => 'DESC']));
        }
    }, $screen, 'normal', 'high');
}, 40, 2);

function wc_refunds_request_date(int $timestamp): string {
    return sprintf(
        /* translators: 1: Request date, 2: Request time. */
        __('%1$s at %2$s', 'wc-refunds'),
        wp_date(wc_date_format(), $timestamp),
        wp_date(wc_time_format(), $timestamp)
    );
}

function wc_refunds_render_request(WC_Order $order, array $request, array $progress): void {
    $resolved = $request['status'] === 'resolved' && !$progress['complete'];
    [$class, $label] = match (true) {
        $progress['complete'] => ['status-completed', __('Refunded', 'wc-refunds')],
        $resolved => ['status-refunded', __('Resolved', 'wc-refunds')],
        $progress['started'] => ['status-on-hold', __('Partially refunded', 'wc-refunds')],
        default => ['status-pending', __('Pending', 'wc-refunds')],
    };

    ?>

    <p>
        <mark class="order-status <?php echo esc_attr($class); ?>"><span><?php echo esc_html($label); ?></span></mark>
        &nbsp;
        <time datetime="<?php echo esc_attr(gmdate('c', $request['created_at'])); ?>">
            <?php echo esc_html(wc_refunds_request_date($request['created_at'])); ?>
        </time>
    </p>

    <?php

    if ($resolved) {
        echo '<p>' . esc_html__('The current refunds no longer cover this request.', 'wc-refunds') . '</p>';

        $details = wc_refunds_get_request_details($order, $request);

        if (!empty($request['full_items'])) {
            $details .= "\n" . implode("\n", wc_refunds_get_request_lines($order, $request['full_items']));
        }

        echo nl2br(esc_html($details));

        return;
    }

    if ($request['items'] === null) {
        echo '<p>' . esc_html(wc_refunds_get_request_details($order, $request)) . '</p>';
    }

    if ($progress['items']) {
        $items = $order->get_items();

        ?>

        <table class="widefat fixed striped">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Requested items', 'wc-refunds'); ?></th>
                    <th scope="col"><?php esc_html_e('Refund status', 'wc-refunds'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php

                foreach ($progress['items'] as $id => $item) {
                    ?>

                    <tr>
                        <th scope="row"><?php echo esc_html(wc_refunds_get_request_item_name($items, $id)); ?> &times;&nbsp;<?php echo esc_html($item['requested']); ?></th>
                        <td><?php wc_refunds_render_item_status($item); ?></td>
                    </tr>

                    <?php
                }

                ?>
            </tbody>
        </table>

        <?php
    }
}

function wc_refunds_render_item_status(array $item): void {
    if ($item['refunded'] >= $item['requested']) {
        echo '<mark class="order-status status-completed"><span>' . esc_html__('Refunded', 'wc-refunds') . '</span></mark>';
    }
    elseif ($item['refunded'] > 0) {
        /* translators: 1: Refunded quantity, 2: Requested quantity. */
        echo esc_html(sprintf(__('%1$s of %2$d refunded', 'wc-refunds'), wc_format_localized_decimal($item['refunded']), $item['requested']));
    }
    else {
        echo $item['credited'] ? esc_html__('Partially refunded', 'wc-refunds') : esc_html__('Pending', 'wc-refunds');
    }
}

function wc_refunds_render_request_history(WC_Order $order, array $requests): void {
    ?>

    <details>
        <summary><strong><?php esc_html_e('Previous requests', 'wc-refunds'); ?></strong></summary>
        <table class="widefat striped">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Requested items', 'wc-refunds'); ?></th>
                    <th scope="col"><?php esc_html_e('Requested', 'wc-refunds'); ?></th>
                    <th scope="col"><?php esc_html_e('Resolved', 'wc-refunds'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php

                foreach ($requests as $request) {
                    $requested = wc_refunds_request_date($request['created_at']);
                    $resolved = isset($request['closed_at']) ? wc_refunds_request_date($request['closed_at']) : '';
                    $lines = wc_refunds_get_request_lines($order, $request['items'] ?? $request['full_items'] ?? null);

                    if ($request['items'] === null && !empty($request['full_items'])) {
                        $lines[0] = wc_refunds_get_request_details($order, $request) . "\n" . $lines[0];
                    }

                    foreach ($lines as $line) {
                        ?>

                        <tr>
                            <th scope="row"><?php echo nl2br(esc_html($line)); ?></th>
                            <td><?php echo esc_html($requested); ?></td>
                            <td><?php echo esc_html($resolved); ?></td>
                        </tr>

                        <?php
                    }
                }

                ?>
            </tbody>
        </table>
    </details>

    <?php
}
