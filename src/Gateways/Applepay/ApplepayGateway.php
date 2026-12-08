<?php

namespace Buckaroo\Woocommerce\Gateways\Applepay;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Gateways\Express\ExpressAvailability;
use Buckaroo\Woocommerce\Gateways\Express\ExpressCheckoutException;
use Buckaroo\Woocommerce\Gateways\Express\ExpressCheckoutRules;
use Buckaroo\Woocommerce\Gateways\Express\ExpressSettings;
use Buckaroo\Woocommerce\Gateways\ExpressProductCart;
use Buckaroo\Woocommerce\Services\Helper;
use Buckaroo\Woocommerce\Services\Logger;
use Throwable;
use WC_Order;
use WC_Order_Item_Coupon;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Shipping_Rate;

class ApplepayGateway extends AbstractPaymentGateway
{
    use ExpressAvailability;
    use ExpressSettings;

    public const CREATE_TRANSACTION_NONCE = 'buckaroo_applepay_create_transaction';

    public const PAYMENT_CLASS = ApplepayProcessor::class;

    protected const REQUIRED_CREDENTIALS = ['merchant_guid' => 'always'];

    protected $paymentData;

    protected $CustomerCardName;

    protected $amount;

    public function __construct()
    {
        $this->id = 'buckaroo_applepay';
        $this->title = 'Apple Pay';
        $this->method_description = __("Apple's mobile wallet for quick, secure payments via Face ID or Touch ID on Apple devices.", 'wc-buckaroo-bpe-gateway');
        $this->has_fields = true;
        $this->method_title = 'Buckaroo Apple Pay';
        $this->CustomerCardName = '';
        $this->setIcon('svg/applepay.svg');

        parent::__construct();
        $this->addRefundSupport();
        if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=')) {
            $this->registerControllers();
        }
    }

    private function registerControllers()
    {
        $namespace = 'woocommerce_api_wc_gateway_buckaroo_applepay';

        add_action("{$namespace}-get-items-from-detail-page", [ApplepayController::class, 'getItemsFromDetailPage']);
        add_action("{$namespace}-get-items-from-cart", [ApplepayController::class, 'getItemsFromCart']);
        add_action("{$namespace}-get-shipping-methods", [ApplepayController::class, 'getShippingMethods']);
        add_action("{$namespace}-get-shop-information", [ApplepayController::class, 'getShopInformation']);
        add_action("{$namespace}-get-cart-total", [ApplepayController::class, 'getCartTotal']);
        add_action("{$namespace}-create-transaction", [$this, 'createTransaction']);
    }

    /**
     * Validate fields
     *
     * @return void;
     */
    public function validate_fields()
    {
        Helper::resetOrder();
    }

    public function createTransaction()
    {
        $requestError = $this->expressRequestError();
        if ($requestError !== null) {
            $this->error_response($requestError);
        }

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- expressRequestError() verified the nonce.
        Logger::log(__METHOD__ . '|1|', ['request_fields' => array_keys($_POST)]);

        $this->paymentData = $this->request->inputArray('paymentData');

        // No order is created for a payload without a wallet token (BTI-1874).
        if (! is_array($this->paymentData) || empty(ApplepayProcessor::walletToken($this->paymentData))) {
            $this->error_response($this->invalidDataMessage());
        }

        if (
            ! isset($this->paymentData['billingContact']) ||
            ! isset($this->paymentData['shippingContact']) ||
            ! is_array($this->paymentData['billingContact']) ||
            ! is_array($this->paymentData['shippingContact'])
        ) {
            $this->error_response($this->invalidDataMessage());
        }

        $items = $this->request->inputArray('items');
        if ($items === null || ! is_array($items)) {
            $this->error_response($this->invalidDataMessage());
        }

        $shipping_method = $this->request->input('selected_shipping_method');
        if ($shipping_method === null || ! is_scalar($shipping_method)) {
            $this->error_response(__('Invalid shipping method.', 'wc-buckaroo-bpe-gateway'));
        }
        $amount = $this->request->input('amount');
        if ($amount === null || ! is_scalar($amount) || (float) $amount <= 0) {
            $this->error_response(__('Invalid amount.', 'wc-buckaroo-bpe-gateway'));
        }
        if (
            count(
                array_diff(
                    ['givenName', 'familyName', 'emailAddress', 'addressLines', 'locality', 'postalCode', 'countryCode'],
                    array_keys($this->paymentData['shippingContact'])
                )
            )
        ) {
            $this->error_response(__('Invalid shipping address format.', 'wc-buckaroo-bpe-gateway'));
        }
        if (
            count(
                array_diff(
                    ['givenName', 'familyName', 'addressLines', 'locality', 'postalCode', 'countryCode'],
                    array_keys($this->paymentData['billingContact'])
                )
            )
        ) {
            $this->error_response(__('Invalid billing address format.', 'wc-buckaroo-bpe-gateway'));
        }

        $walletLocation = self::walletLocation($this->paymentData['billingContact'], $this->paymentData['shippingContact']);
        if (! $this->isExpressCheckoutAllowed($items, $walletLocation)) {
            $this->error_response($this->expressUnavailableMessage());
        }

        $this->CustomerCardName = implode(
            ' ',
            [
                sanitize_text_field($this->paymentData['billingContact']['givenName']),
                sanitize_text_field($this->paymentData['billingContact']['familyName']),
            ]
        );

        $this->amount = $amount;

        $result = null;
        try {
            $orderResult = $this->createOrder(
                $this->paymentData['billingContact'],
                $this->paymentData['shippingContact'],
                $items,
                $shipping_method
            );

            if ($orderResult) {
                $result = $this->process_payment($orderResult['data']['id']);
            }
        } catch (ExpressCheckoutException $th) {
            $this->failExpressOrder($orderResult ?? null, $th->getMessage());
            $this->error_response($th->getMessage());
        } catch (Throwable $th) {
            // The exception text can hold internal details (BTI-1874).
            Logger::log(__METHOD__ . '|fail|', $th->getMessage());
            $this->failExpressOrder(
                $orderResult ?? null,
                __('The express payment could not be started.', 'wc-buckaroo-bpe-gateway')
            );
            $this->error_response($this->expressFailureMessage());
        }

        if ($result === null) {
            $this->error_response($this->expressFailureMessage());
        }

        if (! is_array($result) || ($result['result'] ?? '') !== 'success') {
            // Refused or never started: the order gives its stock and coupons back (BTI-1874).
            $this->failExpressOrder(
                $orderResult,
                __('The express payment could not be started.', 'wc-buckaroo-bpe-gateway')
            );
        }

        Logger::log(__METHOD__ . '|1|', $result);
        $this->success_response($result);
    }

    public function success_response($result)
    {
        wp_send_json($result);
    }

    public function error_response($errorMessage)
    {
        wp_send_json(
            [
                'status' => 'fail',
                'message' => ExpressCheckoutException::plainText((string) $errorMessage),
            ]
        );
    }

    private function invalidDataMessage(): string
    {
        return sprintf(
            /* translators: %s: Wallet name, such as Apple Pay or Google Pay. */
            __('%s data is invalid.', 'wc-buckaroo-bpe-gateway'),
            'Apple Pay'
        );
    }

    public function createOrder($billing_addresses, $shipping_addresses, $items, $selected_method_id)
    {
        Logger::log(__METHOD__ . '|1|');

        $billingEmail = self::walletEmail($billing_addresses, $shipping_addresses);
        $billingPhone = self::walletPhone($billing_addresses, $shipping_addresses);
        $checkoutData = ExpressCheckoutRules::checkoutData(
            array_merge(self::walletAddress($billing_addresses), ['email' => $billingEmail, 'phone' => $billingPhone]),
            self::walletAddress($shipping_addresses),
            $this->id
        );
        $order = null;

        try {
            ExpressProductCart::calculateItems(
                $items,
                'buckaroo_applepay',
                function ($cart) use (&$order, $selected_method_id, $billingEmail, $checkoutData) {
                    ExpressCheckoutRules::check($cart, $checkoutData);
                    $shipping_rate = ExpressProductCart::selectedShippingRate($cart, $selected_method_id);

                    // Created once the rules pass, so a rejected attempt fires no order hooks (BTI-1874).
                    $order = $this->newExpressOrder();
                    self::createOrderFromCart($order, $cart, $shipping_rate);
                    ExpressCheckoutRules::holdCoupons($order, $billingEmail);
                },
                self::walletLocation($billing_addresses, $shipping_addresses),
                true
            );

            $order->set_address(self::walletAddress($billing_addresses), 'billing');
            $order->set_address(self::walletAddress($shipping_addresses), 'shipping');

            if ($billingEmail) {
                $order->set_billing_email($billingEmail);
            }

            if ($billingPhone) {
                $order->set_billing_phone($billingPhone);
            }

            $order->set_payment_method($this->id);
            $order->set_payment_method_title($this->title);
            $this->setOrderContribution($order);

            $order->calculate_totals();

            $authorizedAmount = (float) $this->amount;
            if ($authorizedAmount > 0) {
                $computed = (float) $order->get_total('edit');
                if (abs($computed - $authorizedAmount) > 0.01) {
                    Logger::log(__METHOD__ . '|total drift|', [
                        'computed' => $computed,
                        'authorized' => $authorizedAmount,
                    ]);
                    throw new \UnexpectedValueException('Apple Pay amount does not match the WooCommerce order total.');
                }
            }

            if (! $this->isAllowedForOrder($order)) {
                throw new ExpressCheckoutException(esc_html($this->expressUnavailableMessage()));
            }

            $this->reserveExpressStock($order);

            // The express order is created pending, so the note is added directly (BTI-1880).
            $order->add_order_note(
                sprintf(
                    /* translators: %s: Wallet name, such as Apple Pay or Google Pay. */
                    __('Order created using %s.', 'wc-buckaroo-bpe-gateway'),
                    'Apple Pay'
                )
            );
        } catch (Throwable $e) {
            Logger::log(__METHOD__ . '|fail|', $e->getMessage());
            if ($order instanceof WC_Order) {
                $this->discardExpressOrder($order);
            }

            if ($e instanceof ExpressCheckoutException) {
                throw $e;
            }

            return false;
        }

        return [
            'success' => true,
            'data' => [
                'id' => $order->get_id(),
                'key' => $order->get_order_key(),
                'items' => $items,
            ],
        ];
    }

    private static function createOrderFromCart($order, $cart, ?WC_Shipping_Rate $shipping_rate)
    {
        self::createOrderLineItems($order, $cart);
        self::createOrderFeeLines($order, $cart);
        self::createOrderCouponLines($order, $cart);
        if ($shipping_rate) {
            ExpressProductCart::addShippingLine($order, $shipping_rate);
        }
        self::createOrderTaxLines($order, $cart);
    }

    private static function createOrderLineItems($order, $cart)
    {
        $checkout = WC()->checkout();
        if (is_callable([$checkout, 'create_order_line_items'])) {
            $checkout->create_order_line_items($order, $cart);

            return;
        }

        foreach ($cart->get_cart() as $cart_item_key => $cart_item) {
            $product = $cart_item['data'];

            $orderItem = apply_filters(
                'woocommerce_checkout_create_order_line_item_object',
                new WC_Order_Item_Product(),
                $cart_item_key,
                $cart_item,
                $order
            );
            $orderItem->legacy_values = $cart_item;
            $orderItem->legacy_cart_item_key = $cart_item_key;
            $orderItem->set_props([
                'quantity' => $cart_item['quantity'],
                'variation' => $cart_item['variation'],
                'subtotal' => $cart_item['line_subtotal'],
                'total' => $cart_item['line_total'],
                'subtotal_tax' => $cart_item['line_subtotal_tax'],
                'total_tax' => $cart_item['line_tax'],
                'taxes' => $cart_item['line_tax_data'],
            ]);

            if ($product) {
                $orderItem->set_props([
                    'name' => $product->get_name(),
                    'tax_class' => $product->get_tax_class(),
                    'product_id' => $product->is_type('variation') ? $product->get_parent_id() : $product->get_id(),
                    'variation_id' => $product->is_type('variation') ? $product->get_id() : 0,
                ]);
            }

            $orderItem->set_backorder_meta();
            do_action('woocommerce_checkout_create_order_line_item', $orderItem, $cart_item_key, $cart_item, $order);
            $order->add_item($orderItem);
        }
    }

    private static function createOrderFeeLines($order, $cart)
    {
        $checkout = WC()->checkout();
        if (is_callable([$checkout, 'create_order_fee_lines'])) {
            $checkout->create_order_fee_lines($order, $cart);

            return;
        }

        foreach ($cart->get_fees() as $fee_key => $fee) {
            $feeItem = new WC_Order_Item_Fee();
            $feeItem->legacy_fee = $fee;
            $feeItem->legacy_fee_key = $fee_key;
            $feeItem->set_props([
                'name' => $fee->name,
                'tax_class' => $fee->taxable ? $fee->tax_class : 0,
                'amount' => $fee->amount,
                'total' => $fee->total,
                'total_tax' => $fee->tax,
                'taxes' => [
                    'total' => $fee->tax_data,
                ],
            ]);
            do_action('woocommerce_checkout_create_order_fee_item', $feeItem, $fee_key, $fee, $order);
            $order->add_item($feeItem);
        }
    }

    private static function createOrderCouponLines($order, $cart)
    {
        $checkout = WC()->checkout();
        if (is_callable([$checkout, 'create_order_coupon_lines'])) {
            $checkout->create_order_coupon_lines($order, $cart);

            return;
        }

        foreach ($cart->get_coupons() as $code => $coupon) {
            $couponItem = new WC_Order_Item_Coupon();
            $couponItem->set_props([
                'code' => $code,
                'discount' => $cart->get_coupon_discount_amount($code),
                'discount_tax' => $cart->get_coupon_discount_tax_amount($code),
            ]);
            do_action('woocommerce_checkout_create_order_coupon_item', $couponItem, $code, $coupon, $order);
            $order->add_item($couponItem);
        }
    }

    private static function createOrderTaxLines($order, $cart)
    {
        $checkout = WC()->checkout();
        if (is_callable([$checkout, 'create_order_tax_lines'])) {
            $checkout->create_order_tax_lines($order, $cart);
        }
    }

    private function setOrderContribution(WC_Order $order)
    {
        $prefix = (string) apply_filters(
            'wc_order_attribution_tracking_field_prefix',
            'wc_order_attribution_'
        );

        // Remove leading and trailing underscores.
        $prefix = trim($prefix, '_');

        // Ensure the prefix ends with _, and set the prefix.
        $prefix = "_{$prefix}_";

        $order->add_meta_data($prefix . 'source_type', 'typein');
        $order->add_meta_data($prefix . 'utm_source', '(direct)');
        $order->save();
    }

    /**
     * Add fields to the form_fields() array, specific to this page.
     */
    public function init_form_fields()
    {
        parent::init_form_fields();

        unset($this->form_fields['title']);
        unset($this->form_fields['description']);

        $this->applyExpressSettings();
    }

    protected function expressSettingsSpec(): array
    {
        return [
            'credentials' => [
                'merchant_guid' => [
                    'title' => 'GUID',
                    'type' => 'text',
                    'description' => __('Your Buckaroo GUID, found in Buckaroo Plaza → My Buckaroo → General.', 'wc-buckaroo-bpe-gateway'),
                    'default' => '0',
                ],
            ],
            'placements' => ['product', 'cart', 'checkout'],
            'list_as_payment_method' => true,
            'graphical' => [
                'button_style' => [
                    'title' => __('Button style', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'select',
                    'description' => __('Color of the express button as the customer sees it.', 'wc-buckaroo-bpe-gateway'),
                    'options' => [
                        'black' => __('Black', 'wc-buckaroo-bpe-gateway'),
                        'white' => __('White', 'wc-buckaroo-bpe-gateway'),
                        'white-outline' => __('White outline', 'wc-buckaroo-bpe-gateway'),
                    ],
                    'default' => 'black',
                ],
                'button_type' => [
                    'title' => __('Button type', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'select',
                    'description' => __('Wording Apple shows on the button, next to the Apple Pay mark.', 'wc-buckaroo-bpe-gateway'),
                    'options' => [
                        /* translators: Wallet button type: button shows only the logo, no text. */
                        'plain' => __('Plain', 'wc-buckaroo-bpe-gateway'),
                        /* translators: Apple Pay button type, the verb shown on the button. */
                        'buy' => __('Buy', 'wc-buckaroo-bpe-gateway'),
                        /* translators: Apple Pay button type, the verb shown on the button. */
                        'check-out' => __('Check out', 'wc-buckaroo-bpe-gateway'),
                        /* translators: Apple Pay button type, the verb shown on the button. */
                        'order' => __('Order', 'wc-buckaroo-bpe-gateway'),
                        /* translators: Apple Pay button type, the verb shown on the button (book an appointment/trip). */
                        'book' => __('Book', 'wc-buckaroo-bpe-gateway'),
                        /* translators: Apple Pay button type, the verb shown on the button. */
                        'subscribe' => __('Subscribe', 'wc-buckaroo-bpe-gateway'),
                    ],
                    'default' => 'plain',
                ],
                'button_preview' => [
                    'title' => __('Button preview', 'wc-buckaroo-bpe-gateway'),
                    'type' => 'express_button_preview',
                    'description' => __('Updates as you change the settings above.', 'wc-buckaroo-bpe-gateway'),
                ],
            ],
        ];
    }

    protected function expressPreviewConfig(): array
    {
        return [
            'method' => 'applepay',
            'fields' => ['color' => 'button_style', 'type' => 'button_type'],
            // The standalone button component, which renders in any browser.
            'appleSdk' => 'https://applepay.cdn-apple.com/jsapi/v1.1.0/apple-pay-button.js',
        ];
    }

    /**
     * Placements are stored under express_show_on, with the legacy
     * button_{location} keys kept in sync.
     */
    protected function usesExpressStorageKeys(): bool
    {
        return true;
    }

    /**
     * Whether Apple Pay should be listed as a standard, selectable checkout
     * payment method (in addition to the Express Checkout button).
     */
    public function isCheckoutMethodEnabled(): bool
    {
        return $this->get_option('checkout_method', 'TRUE') === 'TRUE';
    }

    public function handleHooks()
    {
        $afterpayButtons = new ApplepayButtons();
        $afterpayButtons->loadActions();

        $destinationDir = ABSPATH . '.well-known';
        $destinationFile = $destinationDir . '/apple-developer-merchantid-domain-association';
        $sourceFile = plugin_dir_path(BK_PLUGIN_FILE) . 'assets/apple-developer-merchantid-domain-association';

        /**
         * Ensure the Apple Developer Domain Association file exists.
         * Creates the necessary directories and copies the association file if it doesn't exist.
         */
        if (! file_exists($destinationFile)) {
            if (! wp_mkdir_p($destinationDir)) {
                $this->reportDomainFileFailure("Failed to create directory: {$destinationDir}");

                return;
            }

            if (! copy($sourceFile, $destinationFile)) {
                $this->reportDomainFileFailure("Failed to copy {$sourceFile} to {$destinationFile}");
            }
        }
    }

    /**
     * Report that the Apple Pay domain association file could not be set up,
     * in the WooCommerce log as well as the Buckaroo debug log
     */
    private function reportDomainFileFailure(string $message): void
    {
        Logger::log(__METHOD__, $message);

        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error($message, ['source' => 'buckaroo']);
        }
    }
}
