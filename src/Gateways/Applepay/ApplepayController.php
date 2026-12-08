<?php

namespace Buckaroo\Woocommerce\Gateways\Applepay;

use Buckaroo\Woocommerce\Gateways\ExpressProductCart;
use Throwable;
use WC_Coupon;

class ApplepayController
{
    public static function getShopInformation()
    {
        $country_code = preg_replace('/\:\*/', '', get_option('woocommerce_default_country'));
        $settings = get_option('woocommerce_buckaroo_applepay_settings', []);
        $settings = is_array($settings) ? $settings : [];

        // Carries a nonce for the current visitor, so it must never be served from a cache.
        nocache_headers();

        wp_send_json(
            [
                'create_transaction_nonce' => wp_create_nonce(ApplepayGateway::CREATE_TRANSACTION_NONCE),
                'store_name' => get_option('blogname'),
                'country_code' => $country_code,
                'currency_code' => get_option('woocommerce_currency'),
                'culture_code' => $country_code,
                'merchant_id' => $settings['merchant_guid'] ?? '',
                'button_style' => $settings['button_style'] ?? 'black',
                'button_type' => $settings['button_type'] ?? 'plain',
            ]
        );
    }

    public static function getItemsFromDetailPage()
    {
        try {
            $items = ExpressProductCart::calculate(
                // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only price quote; ExpressProductCart validates each field.
                $_GET,
                'buckaroo_applepay',
                function ($cart) {
                    return self::getCartItemsForApplePay($cart);
                }
            );
        } catch (Throwable $exception) {
            self::sendCalculationFailure();
        }

        wp_send_json(array_values($items));
    }

    public static function getItemsFromCart()
    {
        try {
            $items = ExpressProductCart::calculateCurrent(
                'buckaroo_applepay',
                static function ($cart) {
                    return self::getCartItemsForApplePay($cart);
                }
            );
        } catch (Throwable $exception) {
            self::sendCalculationFailure();
        }

        wp_send_json(array_values($items));
    }

    private static function getCartItemsForApplePay($cart)
    {
        $items = [];

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            $product = $cart_item['data'];
            $quantity = $cart_item['quantity'];

            // Coupons are separate negative lines in the wallet breakdown.
            $line_total = $cart_item['line_subtotal'] + $cart_item['line_subtotal_tax'];

            $items[] = [
                'type' => 'product',
                'id' => $product->get_id(),
                'name' => $product->get_name(),
                'price' => $line_total,
                'quantity' => $quantity,
                'attributes' => $cart_item['variation'] ?? [],
            ];
        }

        foreach ($cart->get_applied_coupons() as $coupon_code) {
            $coupon = new WC_Coupon($coupon_code);

            $discount_amount = $cart->get_coupon_discount_amount($coupon_code, false);

            if ($discount_amount > 0) {
                $items[] = [
                    'type' => 'coupon',
                    'id' => $coupon->get_id(),
                    'name' => sprintf(
                        /* translators: %s: Coupon code. */
                        __('Coupon: %s', 'wc-buckaroo-bpe-gateway'),
                        $coupon_code
                    ),
                    'price' => "-{$discount_amount}",
                    'quantity' => 1,
                    'attributes' => [],
                ];
            }
        }

        foreach ($cart->get_fees() as $fee) {
            $fee_total = $fee->amount;
            if ($fee->taxable && isset($fee->tax)) {
                $fee_total += $fee->tax;
            }

            $items[] = [
                'type' => 'fee',
                'id' => $fee->id,
                'name' => $fee->name,
                'price' => $fee_total,
                'quantity' => 1,
                'attributes' => [
                    'taxable' => $fee->taxable,
                ],
            ];
        }

        return $items;
    }

    /**
     * Grand total of the CURRENT session cart, for the standard checkout
     * method (authorise-only Apple Pay).
     *
     * The Apple Pay token is authorised for the amount shown in the sheet and
     * Buckaroo validates that amount against the transaction's amountDebit
     * (the WooCommerce order total). The sheet total must therefore be the
     * real grand total — including the chosen shipping method, payment fee,
     * coupons and taxes — not a sum of cart line items.
     */
    public static function getCartTotal()
    {
        try {
            $totals = ExpressProductCart::calculateCurrent(
                'buckaroo_applepay',
                static function ($cart) {
                    return self::getCartTotals($cart);
                }
            );
        } catch (Throwable $exception) {
            self::sendCalculationFailure();
        }

        wp_send_json($totals);
    }

    public static function getShippingMethods()
    {
        $wc_methods_callback = [ExpressProductCart::class, 'walletShippingRates'];

        try {
            // phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only shipping quote; ExpressProductCart validates each field.
            if (isset($_GET['product_id']) && is_numeric($_GET['product_id'])) {
                $wc_methods = ExpressProductCart::calculate(
                    $_GET,
                    'buckaroo_applepay',
                    $wc_methods_callback
                );
            } else {
                $country = isset($_GET['country_code']) && is_string($_GET['country_code'])
                    ? sanitize_text_field(wp_unslash($_GET['country_code']))
                    : '';
                $wc_methods = ExpressProductCart::calculateCurrent(
                    'buckaroo_applepay',
                    $wc_methods_callback,
                    ['country' => $country]
                );
            }
            // phpcs:enable WordPress.Security.NonceVerification.Recommended
        } catch (Throwable $exception) {
            self::sendCalculationFailure();
        }

        $shipping_methods = array_map(
            function ($wc_method) {
                return [
                    'identifier' => $wc_method->get_id(),
                    'detail' => '',
                    'label' => $wc_method->get_label(),
                    'amount' => (float) number_format($wc_method->get_cost() + $wc_method->get_shipping_tax(), 2),
                ];
            },
            $wc_methods
        );

        wp_send_json(array_values($shipping_methods));
    }

    private static function getCartTotals($cart): array
    {
        $shipping_total = (float) $cart->get_shipping_total() + (float) $cart->get_shipping_tax();
        $shipping_label = __('Shipping', 'wc-buckaroo-bpe-gateway');
        $packages = WC()->shipping() ? WC()->shipping()->get_packages() : [];
        $chosen_methods = WC()->session ? (array) WC()->session->get('chosen_shipping_methods') : [];
        foreach ($packages as $index => $package) {
            $rate_id = $chosen_methods[$index] ?? '';
            if ($rate_id && isset($package['rates'][$rate_id])) {
                $shipping_label = $package['rates'][$rate_id]->get_label();
                break;
            }
        }

        return [
            'total' => round((float) $cart->get_total('edit'), 2),
            'shipping' => round($shipping_total, 2),
            'shipping_label' => $shipping_label,
        ];
    }

    private static function sendCalculationFailure()
    {
        wp_send_json(
            [
                'status' => 'fail',
                'message' => __('Unable to calculate Apple Pay cart.', 'wc-buckaroo-bpe-gateway'),
            ],
            400
        );
    }
}
