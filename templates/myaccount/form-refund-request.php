<?php

defined('ABSPATH') || exit;

$button_class = trim('woocommerce-Button button ' . wc_wp_theme_get_element_class_name('button'));

// Let long product codes and personalizations wrap without changing the text.
$wrap = static fn(string $text): string => preg_replace('/([\w-]{10})(?=[\w-])/u', '$1<wbr>', esc_html($text));

?>

<section class="woocommerce-order-details" aria-labelledby="wc-refunds-title">
    <h2 class="h3" id="wc-refunds-title"><?php echo $review ? esc_html__('Review refund request', 'wc-refunds') : esc_html__('Request a refund', 'wc-refunds'); ?></h2>

    <?php

    if (!$review) {
        ?>

        <p>
            <?php

            echo $partial
                ? esc_html__('Choose a quantity for each item you’d like refunded. Leave the rest at 0.', 'wc-refunds')
                : esc_html__('Only full refunds are available. Select each item to continue.', 'wc-refunds');

            ?>
        </p>

        <?php
    }

    ?>

    <form method="post" action="<?php echo esc_url($url); ?>">
        <?php wp_nonce_field(wc_refunds_form_action($order->get_id(), $hash, $review ? $items : null), 'wc_refunds_nonce', false); ?>
        <input type="hidden" name="wc_refunds_selection" value="<?php echo esc_attr($hash); ?>">

        <table class="woocommerce-table shop_table order_details">
            <thead>
                <tr>
                    <th scope="col"><?php esc_html_e('Product', 'wc-refunds'); ?></th>
                    <th scope="col" id="wc-refunds-quantity"><?php echo $review ? esc_html__('Quantity', 'wc-refunds') : esc_html__('Refund quantity', 'wc-refunds'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php

                foreach ($lines as $id => $item) {
                    $max = $remaining[$id];
                    $quantity = (int)($items[$id] ?? 0);
                    $name = 'wc_refunds_items[' . $id . ']';
                    $product_name = $item->get_name();
                    $display_name = apply_filters('woocommerce_order_item_name', $product_name, $item, false);
                    $meta = wc_display_item_meta($item, ['echo' => false, 'before' => '', 'after' => '', 'separator' => ' · ']);

                    ?>

                    <tr>
                        <td class="product-name" id="wc-refunds-item-<?php echo esc_attr($id); ?>">
                            <strong><?php echo wp_kses_post($display_name === $product_name ? $wrap($product_name) : $display_name); ?></strong>

                            <?php

                            if (!$review && $max > 1) {
                                ?>

                                &times;&nbsp;<?php echo esc_html($max); ?>

                                <?php
                            }

                            if ($meta) {
                                ?>

                                <br><small><?php echo wp_kses_post($wrap(wp_strip_all_tags($meta, true))); ?></small>

                                <?php
                            }

                            ?>
                        </td>
                        <td>
                            <?php

                            if ($review) {
                                echo esc_html($quantity);
                            }
                            elseif (!$partial) {
                                ?>

                                <label id="wc-refunds-include-<?php echo esc_attr($id); ?>">
                                    <input type="checkbox" name="<?php echo esc_attr($name); ?>" value="<?php echo esc_attr($max); ?>" aria-labelledby="wc-refunds-include-<?php echo esc_attr($id); ?> wc-refunds-item-<?php echo esc_attr($id); ?>" <?php checked($quantity, $max); ?> required>

                                    <?php

                                    /* translators: %d: All remaining units of this item. */
                                    echo $max === 1 ? esc_html__('Include', 'wc-refunds') : esc_html(sprintf(__('All %d', 'wc-refunds'), $max));

                                    ?>
                                </label>

                                <?php
                            }
                            elseif ($max <= 20) {
                                ?>

                                <select name="<?php echo esc_attr($name); ?>" aria-labelledby="wc-refunds-quantity wc-refunds-item-<?php echo esc_attr($id); ?>">
                                    <?php

                                    for ($i = 0; $i <= $max; $i++) {
                                        ?>

                                        <option value="<?php echo esc_attr($i); ?>" <?php selected($quantity, $i); ?>><?php echo esc_html($i); ?></option>

                                        <?php
                                    }

                                    ?>
                                </select>

                                <?php
                            }
                            else {
                                ?>

                                <input type="number" name="<?php echo esc_attr($name); ?>" inputmode="numeric" min="0" max="<?php echo esc_attr($max); ?>" value="<?php echo esc_attr($quantity); ?>" aria-labelledby="wc-refunds-quantity wc-refunds-item-<?php echo esc_attr($id); ?>" required>

                                <?php
                            }

                            ?>
                        </td>
                    </tr>

                    <?php
                }

                ?>
            </tbody>
        </table>

        <?php

        if ($review) {
            $edit_url = add_query_arg([
                'wc_refunds_items' => $items,
                'wc_refunds_selection' => $hash
            ], $url);

            foreach ($items as $id => $quantity) {
                ?>

                <input type="hidden" name="wc_refunds_items[<?php echo esc_attr($id); ?>]" value="<?php echo esc_attr($quantity); ?>">

                <?php
            }

            ?>

            <p>
                <?php

                if ($full) {
                    echo wp_kses_post(sprintf(
                        /* translators: %s: Remaining balance in the order currency. */
                        __('You’re requesting the full remaining balance of %s.', 'wc-refunds'),
                        wc_price($order->get_remaining_refund_amount(), ['currency' => $order->get_currency()])
                    ));
                }
                else {
                    esc_html_e('We’ll review your request and confirm the refund amount.', 'wc-refunds');
                }

                ?>
            </p>
            <p>
                <button type="submit" class="<?php echo esc_attr($button_class); ?>" name="wc_refunds_request" value="submit" aria-label="<?php esc_attr_e('Send refund request', 'wc-refunds'); ?>"><?php esc_html_e('Send', 'wc-refunds'); ?></button>
                &nbsp;
                <a href="<?php echo esc_url($edit_url); ?>"><?php esc_html_e('Edit items', 'wc-refunds'); ?></a>
            </p>

            <?php
        }
        else {
            ?>

            <p>
                <button type="submit" class="<?php echo esc_attr($button_class); ?>" name="wc_refunds_request" value="review"><?php esc_html_e('Review', 'wc-refunds'); ?></button>
                &nbsp;
                <a href="<?php echo esc_url($order->get_view_order_url()); ?>"><?php esc_html_e('Cancel', 'wc-refunds'); ?></a>
            </p>

            <?php
        }

        ?>
    </form>
</section>
