<?php

namespace Buckaroo\Woocommerce\Hooks;

use Buckaroo\Woocommerce\Services\PaymentFee;
use Buckaroo\Woocommerce\Core\PaymentGatewayRegistry;
use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Gateways\AbstractPaymentProcessor;
use Buckaroo\Woocommerce\Order\OrderCaptureRefund;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\PaymentProcessors\Actions\RefundAction;
use Buckaroo\Woocommerce\Services\Helper;
use WC_Cart;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Tax;

class OrderActions
{
    public function __construct()
    {
        add_action('order_edit_form_top', [$this, 'handleOrderInTestMode']);
        add_action('edit_form_top', [$this, 'handleOrderInTestMode']);
        add_action('wp_ajax_woocommerce_cart_calculate_fees', [$this, 'calculate_order_fees']);
        add_action('wp_ajax_nopriv_woocommerce_cart_calculate_fees', [$this, 'calculate_order_fees']);
        add_action('woocommerce_cart_calculate_fees', [$this, 'calculate_order_fees']);
        add_action('buckaroo_cart_calculate_fees', [$this, 'add_fee_to_cart'], 10, 3);
        add_action('woocommerce_checkout_create_order_fee_item', [$this, 'tag_payment_fee_item'], 10, 3);

        add_action('wp_ajax_order_capture', [$this, 'handleOrderCapture']);
        add_action('woocommerce_create_refund', [RefundAction::class, 'rememberCreatedRefund']);
        new OrderCaptureRefund();
    }

    public function handleOrderInTestMode($post): void
    {
        $isOrderInstance = Helper::isOrderInstance($post);

        if (! $isOrderInstance && ($post->post_type ?? '') !== 'shop_order') {
            return;
        }

        // Under HPOS the admin passes the order itself, not a post.
        $order = $isOrderInstance ? $post : $post->ID;

        if (OrderMeta::get($order, '_buckaroo_order_in_test_mode') !== '1') {
            return;
        }

        printf(
            '<div class="notice notice-error"><p>%s</p></div>',
            esc_html__('The payment for this order was made in test mode', 'wc-buckaroo-bpe-gateway')
        );
    }

    public function handleOrderCapture(): void
    {
        if (! check_ajax_referer('order-item', 'security', false)) {
            wp_send_json(
                [
                    'errors' => [
                        'error_capture' => [
                            [__('Invalid security token. Please reload the page and try again.', 'wc-buckaroo-bpe-gateway')],
                        ],
                    ],
                ]
            );
        }

        if (! current_user_can('edit_shop_orders')) {
            wp_send_json(
                [
                    'errors' => [
                        'error_capture' => [
                            [__('You are not allowed to capture this order.', 'wc-buckaroo-bpe-gateway')],
                        ],
                    ],
                ]
            );
        }

        if (! isset($_POST['order_id'])) {
            wp_send_json(
                [
                    'errors' => [
                        'error_capture' => [
                            [__('A valid order number is required', 'wc-buckaroo-bpe-gateway')],
                        ],
                    ],
                ]
            );
        }

        $orderId = is_scalar($_POST['order_id']) ? (int) $_POST['order_id'] : 0;
        $order = $orderId > 0 ? wc_get_order($orderId) : false;
        if (! $order instanceof WC_Order) {
            wp_send_json(
                [
                    'errors' => [
                        'error_capture' => [
                            [__('A valid order number is required', 'wc-buckaroo-bpe-gateway')],
                        ],
                    ],
                ]
            );
        }

        if (! Helper::currentUserCanEditOrder($order)) {
            wp_send_json(
                [
                    'errors' => [
                        'error_capture' => [
                            [__('You are not allowed to capture this order.', 'wc-buckaroo-bpe-gateway')],
                        ],
                    ],
                ]
            );
        }

        $gateway = $this->resolveCapturableGateway($orderId);

        if ($gateway === null) {
            wp_send_json(
                [
                    'errors' => [
                        'error_capture' => [
                            [__('Could not resolve a Buckaroo gateway for this order. The order may have been created with an older version of the plugin.', 'wc-buckaroo-bpe-gateway')],
                        ],
                    ],
                ]
            );
        }

        if ($gateway->capturable && $gateway->canShowCaptureForm($orderId)) {
            wp_send_json(
                $gateway->process_capture($orderId)
            );
        }

        wp_send_json(
            [
                'errors' => [
                    'error_capture' => [
                        [__('This order is not in a capturable state.', 'wc-buckaroo-bpe-gateway')],
                    ],
                ],
            ]
        );
    }

    /**
     * Resolve the Buckaroo gateway for an order, falling back to the WooCommerce
     * payment method id (e.g. `buckaroo_klarnapay`) when the legacy
     * `_wc_order_selected_payment_method` meta value cannot be matched against
     * the gateway registry. This keeps capture working for orders created with
     * earlier plugin versions that wrote display titles into that meta.
     */
    private function resolveCapturableGateway(int $orderId): ?AbstractPaymentGateway
    {
        $registry = new PaymentGatewayRegistry();

        $primary = OrderMeta::get($orderId, '_wc_order_selected_payment_method');
        if (is_string($primary) && $primary !== '') {
            $gateway = $registry->newGatewayInstance($primary);
            if ($gateway instanceof AbstractPaymentGateway) {
                return $gateway;
            }
        }

        $order = Helper::findOrder($orderId);
        if ($order) {
            $methodId = (string) $order->get_payment_method();
            if (strpos($methodId, 'buckaroo_') === 0) {
                $fallbackKey = substr($methodId, strlen('buckaroo_'));
                $gateway = $registry->newGatewayInstance($fallbackKey);
                if ($gateway instanceof AbstractPaymentGateway) {
                    return $gateway;
                }
            }
        }

        return null;
    }

    /**
     * Calculates fees on items in shopping cart. (e.g. Taxes)
     *
     * @return void
     */
    public function calculate_order_fees()
    {
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- Only selects a registered payment method for the shopper's own session.
        if (isset($_POST['method']) && is_string($_POST['method'])) {
            $method = sanitize_text_field(wp_unslash($_POST['method']));
            if (array_key_exists($method, WC()->payment_gateways()->payment_gateways())) {
                WC()->session->set('chosen_payment_method', $method);
            }
        }
        // phpcs:enable WordPress.Security.NonceVerification.Missing

        $cart = WC()->cart;
        $chosen_payment_method = WC()->session->chosen_payment_method;

        // Only our gateways add a Buckaroo fee. Bail before the (relatively
        // expensive) gateway resolution when another method is selected, so
        // switching between non-Buckaroo methods stays fast.
        if (strpos((string) $chosen_payment_method, 'buckaroo_') !== 0) {
            return;
        }

        $available_gateways = WC()->payment_gateways->get_available_payment_gateways();

        // no payments available
        if (empty($available_gateways)) {
            return;
        }

        // no gateway found or not ours
        if (
            ! isset($available_gateways[$chosen_payment_method]) ||
            ! $available_gateways[$chosen_payment_method] instanceof AbstractPaymentGateway
        ) {
            return;
        }

        $gateway = $available_gateways[$chosen_payment_method];

        $this->add_fee_to_cart(
            $cart,
            $gateway->get_option('extrachargeamount', 0),
            $gateway->get_option('feetax', '')
        );
    }

    /**
     * Add fee to cart
     *
     * @param  WC_Cart  $cart
     * @param  string  $gateway_extrachargeamount
     * @param  string  $gateway_feetax
     * @return void
     */
    public function add_fee_to_cart($cart, $gateway_extrachargeamount, $gateway_feetax)
    {
        $configuredFee = PaymentFee::parse($gateway_extrachargeamount);
        if ($configuredFee === null || ! $configuredFee->hasFee()) {
            return;
        }

        $base = (float) $cart->get_cart_contents_total();
        if (wc_prices_include_tax()) {
            $base += (float) $cart->get_cart_contents_tax();
        }
        $extra_charge_amount = $configuredFee->calculateExcludingTax(
            $base,
            $cart->get_customer() && $cart->get_customer()->get_is_vat_exempt()
                ? [] : WC_Tax::get_rates($gateway_feetax, $cart->get_customer())
        );

        /* translators: Name of the fee line, stored in orders. Do not change an existing translation, or fees on earlier orders are no longer recognised. */
        $feedName = __('Payment fee', 'wc-buckaroo-bpe-gateway');
        $feedId = sanitize_title($feedName);

        $fee = $this->get_fee($cart, $feedId);

        if ($fee === null) {
            $cart->add_fee(
                $feedName,
                $extra_charge_amount,
                true,
                $gateway_feetax
            );
        } else {
            $fee->amount = $extra_charge_amount;
        }
    }

    /**
     * Record on the order fee item which payment method the cart's Payment fee
     * was calculated for. Cart fees are calculated for the session's chosen
     * payment method, which on block checkout can differ from the method that
     * pays; the payment processor compares this to replace a mismatched fee.
     *
     * @param  WC_Order_Item_Fee  $item
     * @param  string  $fee_key
     * @param  object  $fee
     * @return void
     */
    public function tag_payment_fee_item($item, $fee_key, $fee)
    {
        if (
            ! $item instanceof WC_Order_Item_Fee ||
            ! isset($fee->id) ||
            $fee->id !== sanitize_title(__('Payment fee', 'wc-buckaroo-bpe-gateway')) ||
            ! WC()->session
        ) {
            return;
        }

        $method = WC()->session->get('chosen_payment_method');
        if (is_string($method) && $method !== '') {
            $item->add_meta_data(AbstractPaymentProcessor::FEE_GATEWAY_META, $method, true);
        }
    }

    /**
     * Check if extrachangeamount is valid
     *
     * @param  string  $value
     * @return bool
     */
    public function is_extrachargeamount_valid($value)
    {
        return PaymentFee::parse($value) !== null;
    }

    /**
     * Get fee from cart by id
     *
     * @param  WC_Cart  $cart
     * @param  string  $id
     * @return array|null
     */
    protected function get_fee($cart, $id)
    {
        foreach ($cart->get_fees() as $fee) {
            if ($fee->id === $id) {
                return $fee;
            }
        }

        return null;
    }
}
