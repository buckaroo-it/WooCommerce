<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Gateways\Express\ExpressCheckoutException;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressController;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressException;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressOrder;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressShipping;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressUpdateOrderAddresses;
use Buckaroo\Woocommerce\ResponseParser\JsonParser;
use Buckaroo\Woocommerce\ResponseParser\ResponseParser;

class Test_PaypalExpressCartIntegrity extends WP_UnitTestCase
{
    private const FAILED = 'Something went wrong while processing your payment. Please try again.';

    private const NL_ADDRESS = [
        'country_code' => 'NL',
        'state' => '',
        'postal_code' => '8441ER',
        'city' => 'Heerenveen',
    ];

    private const US_ADDRESS = [
        'country_code' => 'US',
        'state' => 'CA',
        'postal_code' => '94105',
        'city' => 'San Francisco',
    ];

    private const ORDER_ADDRESS = [
        'billing_first_name' => 'Anna',
        'billing_last_name' => 'Visser',
        'billing_address_1' => '350 Fifth Avenue',
        'billing_city' => 'New York',
        'billing_postcode' => '10118',
        'billing_country' => 'US',
        'billing_state' => 'NY',
        'billing_email' => 'anna@example.com',
        'shipping_first_name' => 'Ben',
        'shipping_last_name' => 'Bakker',
        'shipping_address_1' => '233 S Wacker Drive',
        'shipping_city' => 'Chicago',
        'shipping_postcode' => '60606',
        'shipping_country' => 'US',
        'shipping_state' => 'IL',
    ];

    /** @var int[] */
    private $product_ids = [];

    /** @var int[] */
    private $order_ids = [];

    /** @var int[] */
    private $shipping_zone_ids = [];

    /** @var bool|null */
    private $shipping_enabled_before;

    protected function setUp(): void
    {
        parent::setUp();

        if (! WC()->session) {
            WC()->initialize_session();
        }
        if (! WC()->customer) {
            WC()->customer = new WC_Customer(0, true);
        }
        if (! WC()->cart) {
            WC()->initialize_cart();
        }

        WC()->cart->empty_cart(false);
        wc_clear_notices();
        $_POST = [];
        $_REQUEST = [];
        wp_set_current_user(0);
    }

    protected function tearDown(): void
    {
        global $wpdb;

        WC()->cart->empty_cart(false);
        wc_clear_notices();
        $_POST = [];
        $_REQUEST = [];
        wp_set_current_user(0);

        if ($this->shipping_enabled_before !== null) {
            WC()->shipping()->enabled = $this->shipping_enabled_before;
            foreach ((new WC_Shipping_Zone(0))->get_shipping_methods() as $instance_id => $method) {
                (new WC_Shipping_Zone(0))->delete_shipping_method($instance_id);
            }
            foreach ($this->shipping_zone_ids as $zone_id) {
                (new WC_Shipping_Zone($zone_id))->delete(true);
            }
            delete_transient('wc_shipping_method_count');
        }

        foreach ($this->product_ids as $product_id) {
            wp_delete_post($product_id, true);
        }
        foreach ($this->order_ids as $order_id) {
            $order = wc_get_order($order_id);
            if ($order) {
                $order->delete(true);
            }
        }
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like('_transient_buckaroo_paypal_express_quote_').'%'
            )
        );
        $wpdb->query(
            $wpdb->prepare(
                "DELETE FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like('_transient_timeout_buckaroo_paypal_express_quote_').'%'
            )
        );

        parent::tearDown();
    }

    public function test_incomplete_paypal_product_probe_fails_without_changing_the_live_cart(): void
    {
        [$product_id, $variation_id] = $this->createWildcardVariationProduct();
        $cart_item_key = WC()->cart->add_to_cart(
            $product_id,
            1,
            $variation_id,
            [
                'attribute_style' => 'Classic',
                'attribute_shoe-size' => '41',
            ],
            ['third_party_data' => ['source' => 'live cart']]
        );
        $this->assertIsString($cart_item_key);
        wc_add_notice('Keep this notice', 'notice');
        $state_before = $this->captureLiveState();

        $this->setPaypalRequest(
            [
                'attribute_style' => 'Classic',
                'attribute_shoe-size' => '',
                'quantity' => '1',
                'add-to-cart' => (string) $product_id,
                'product_id' => (string) $product_id,
                'variation_id' => '0',
            ],
            'express-cart-totals',
            'cart_total_nonce'
        );

        $response = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);

        $this->assertTrue($response['error']);
        $this->assertSame(self::FAILED, $response['message']);
        $this->assertSame($state_before, $this->captureLiveState());
    }

    public function test_failed_paypal_shipping_quote_sends_the_generic_message(): void
    {
        $this->setPaypalRequest(
            ['product_id' => '999999', 'add-to-cart' => '999999', 'quantity' => '1'],
            'express-set-shipping',
            'set_shipping_nonce'
        );
        $_POST['shipping_data'] = ['shipping_address' => ['country_code' => 'NL', 'state' => '', 'postal_code' => '8441ER', 'city' => 'Heerenveen']];
        $_REQUEST = $_POST;

        $response = $this->captureJsonResponse([$this->controller(), 'add_shipping']);

        $this->assertTrue($response['error']);
        $this->assertSame(self::FAILED, $response['message']);
    }

    public function test_valid_paypal_wildcard_probe_returns_total_without_changing_the_live_cart(): void
    {
        $live_product_id = $this->createSimpleProduct('Keep in cart', '15.00');
        $live_cart_key = WC()->cart->add_to_cart(
            $live_product_id,
            1,
            0,
            [],
            ['third_party_data' => ['source' => 'live cart']]
        );
        $this->assertIsString($live_cart_key);
        wc_add_notice('Keep this notice', 'notice');
        $state_before = $this->captureLiveState();

        [$product_id, $variation_id] = $this->createWildcardVariationProduct();
        $this->setPaypalRequest(
            [
                'attribute_style' => 'Classic',
                'attribute_shoe-size' => '42',
                'quantity' => '1',
                'add-to-cart' => (string) $product_id,
                'product_id' => (string) $product_id,
                'variation_id' => (string) $variation_id,
            ],
            'express-cart-totals',
            'cart_total_nonce'
        );

        $response = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);

        $this->assertFalse($response['error']);
        $this->assertSame('25.00', $response['data']['total']);
        $this->assertSame($state_before, $this->captureLiveState());
    }

    public function test_paypal_quote_formats_totals_over_one_thousand_for_the_api(): void
    {
        $product_id = $this->createSimpleProduct('Expensive cart product', '1234.00');
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $this->setPaypalRequest([], 'express-cart-totals', 'cart_total_nonce', 'cart');

        $response = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);

        $this->assertFalse($response['error']);
        $this->assertSame('1234.00', $response['data']['total']);
        $this->assertNotEmpty($response['data']['quote_token']);
    }

    public function test_paypal_shipping_probe_uses_wildcard_attributes_without_changing_live_state(): void
    {
        $live_product_id = $this->createSimpleProduct('Keep in cart', '15.00');
        $live_cart_key = WC()->cart->add_to_cart(
            $live_product_id,
            1,
            0,
            [],
            ['third_party_data' => ['source' => 'live cart']]
        );
        $this->assertIsString($live_cart_key);
        WC()->customer->set_shipping_location('BE', '', '1000', 'Brussels');
        WC()->session->set('chosen_payment_method', 'cod');
        wc_add_notice('Keep this notice', 'notice');
        $state_before = $this->captureLiveState();

        [$product_id, $variation_id] = $this->createWildcardVariationProduct();
        $this->setPaypalRequest(
            [
                'attribute_style' => 'Classic',
                'attribute_shoe-size' => '42',
                'quantity' => '1',
                'add-to-cart' => (string) $product_id,
                'product_id' => (string) $product_id,
                'variation_id' => (string) $variation_id,
            ],
            'express-set-shipping',
            'set_shipping_nonce'
        );
        $_POST['shipping_data'] = [
            'shipping_address' => [
                'country_code' => 'NL',
                'state' => '',
                'postal_code' => '8441ER',
                'city' => 'Heerenveen',
            ],
        ];
        $_REQUEST = $_POST;

        $response = $this->captureJsonResponse([$this->controller(), 'add_shipping']);

        $this->assertFalse($response['error']);
        $this->assertSame('25.00', $response['data']['value']['value']);
        $this->assertSame($state_before, $this->captureLiveState());
    }

    public function test_approved_paypal_product_creation_uses_selected_wildcard_attributes(): void
    {
        $live_product_id = $this->createSimpleProduct('Replace after approval', '15.00');
        $this->assertIsString(WC()->cart->add_to_cart($live_product_id, 1));
        WC()->cart->add_fee('Old cart fee', 5);
        [$product_id, $variation_id] = $this->createWildcardVariationProduct();

        $this->setPaypalRequest(
            [
                'attribute_style' => 'Classic',
                'attribute_shoe-size' => '42',
                'quantity' => '1',
                'add-to-cart' => (string) $product_id,
                'product_id' => (string) $product_id,
                'variation_id' => (string) $variation_id,
            ],
            'express-send_order',
            'send_order_nonce'
        );
        $state_before = $this->captureLiveState();

        $order_cart = (new PaypalExpressShipping())->with_cart_for_order(
            true,
            static function ($cart): array {
                $order_cart = [
                    'contents' => array_values($cart->get_cart_contents()),
                    'total' => $cart->get_total(false),
                    'fees' => $cart->get_fees(),
                ];
                $cart->empty_cart(false);

                return $order_cart;
            }
        );

        $this->assertCount(1, $order_cart['contents']);
        $this->assertSame($product_id, $order_cart['contents'][0]['product_id']);
        $this->assertSame($variation_id, $order_cart['contents'][0]['variation_id']);
        $this->assertSame(
            [
                'attribute_style' => 'Classic',
                'attribute_shoe-size' => '42',
            ],
            $order_cart['contents'][0]['variation']
        );
        $this->assertSame('25.00', $order_cart['total']);
        $this->assertArrayNotHasKey('old-cart-fee', $order_cart['fees']);
        $this->assertSame($state_before, $this->captureLiveState());
    }

    public function test_failed_paypal_order_restores_original_cart_customer_session_and_notices(): void
    {
        update_option('woocommerce_buckaroo_paypal_settings', ['extrachargeamount' => '0.25 + 10%']);
        $product_id = $this->createSimpleProduct('Keep after failure', '15.00');
        $this->assertIsString(
            WC()->cart->add_to_cart(
                $product_id,
                1,
                0,
                [],
                ['third_party_data' => ['source' => 'live cart']]
            )
        );
        WC()->customer->set_shipping_location('BE', '', '1000', 'Brussels');
        WC()->session->set('chosen_payment_method', 'cod');
        wc_add_notice('Keep this notice', 'notice');
        $state_before = $this->captureLiveState();
        [$order_product_id, $variation_id] = $this->createWildcardVariationProduct();
        $this->setPaypalRequest(
            [
                'attribute_style' => 'Classic',
                'attribute_shoe-size' => '42',
                'quantity' => '1',
                'add-to-cart' => (string) $order_product_id,
                'product_id' => (string) $order_product_id,
                'variation_id' => (string) $variation_id,
            ],
            'express-set-shipping',
            'set_shipping_nonce'
        );
        $_POST['shipping_data'] = [
            'shipping_address' => [
                'country_code' => 'NL',
                'state' => '',
                'postal_code' => '8441ER',
                'city' => 'Heerenveen',
            ],
        ];
        $_REQUEST = $_POST;
        $quote_response = $this->captureJsonResponse([$this->controller(), 'add_shipping']);
        $this->assertFalse($quote_response['error']);
        $_POST['orderId'] = 'PAYPAL-ORDER';
        $_POST['quote_token'] = $quote_response['data']['quote_token'];
        $_POST['send_order_nonce'] = wp_create_nonce('express-send_order');
        $_REQUEST = $_POST;
        $order = new class {
            public function create_and_send($order_id): array
            {
                throw new RuntimeException('Gateway failed');
            }
        };
        $controller = new PaypalExpressController(new PaypalExpressShipping(), $order);

        $response = $this->captureJsonResponse([$controller, 'send_order']);

        $this->assertTrue($response['error']);
        $this->assertSame(self::FAILED, $response['message']);
        $this->assertSame($state_before, $this->captureLiveState());
    }

    public function test_paypal_rejects_product_state_changed_after_the_quote(): void
    {
        $live_product_id = $this->createSimpleProduct('Keep after stale quote', '15.00');
        $this->assertIsString(WC()->cart->add_to_cart($live_product_id, 1));
        $state_before = $this->captureLiveState();
        [$product_id, $variation_id] = $this->createWildcardVariationProduct();
        $fields = [
            'attribute_style' => 'Classic',
            'attribute_shoe-size' => '42',
            'quantity' => '1',
            'add-to-cart' => (string) $product_id,
            'product_id' => (string) $product_id,
            'variation_id' => (string) $variation_id,
        ];
        $this->setPaypalRequest($fields, 'express-cart-totals', 'cart_total_nonce');
        $quote_response = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);
        $this->assertFalse($quote_response['error']);

        $fields['attribute_shoe-size'] = '41';
        $this->setPaypalRequest($fields, 'express-send_order', 'send_order_nonce');
        $_POST['orderId'] = 'PAYPAL-ORDER';
        $_POST['quote_token'] = $quote_response['data']['quote_token'];
        $_REQUEST = $_POST;
        $calls = 0;
        $order = new class($calls) {
            private $calls;

            public function __construct(int &$calls)
            {
                $this->calls = &$calls;
            }

            public function create_and_send($order_id): array
            {
                $this->calls++;

                return ['redirect' => '/order-received'];
            }
        };
        $controller = new PaypalExpressController(new PaypalExpressShipping(), $order);

        $response = $this->captureJsonResponse([$controller, 'send_order']);

        $this->assertTrue($response['error']);
        $this->assertSame(0, $calls);
        $this->assertSame($state_before, $this->captureLiveState());
    }

    public function test_identical_paypal_quotes_are_unique_and_each_can_only_be_used_once(): void
    {
        $product_id = $this->createSimpleProduct('Single use quote product', '15.00');
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $this->setPaypalRequest([], 'express-cart-totals', 'cart_total_nonce', 'cart');
        $quote_response = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);
        $second_quote_response = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);
        $this->assertFalse($quote_response['error']);
        $this->assertFalse($second_quote_response['error']);
        $this->assertNotSame(
            $quote_response['data']['quote_token'],
            $second_quote_response['data']['quote_token']
        );

        $_POST = [
            'page' => 'cart',
            'orderId' => 'PAYPAL-ORDER',
            'quote_token' => $quote_response['data']['quote_token'],
            'send_order_nonce' => wp_create_nonce('express-send_order'),
        ];
        $_REQUEST = $_POST;
        $calls = 0;
        $order = new class($calls) {
            private $calls;

            public function __construct(int &$calls)
            {
                $this->calls = &$calls;
            }

            public function create_and_send($order_id): array
            {
                $this->calls++;

                return ['redirect' => '/order-received'];
            }
        };
        $controller = new PaypalExpressController(new PaypalExpressShipping(), $order);

        $first = $this->captureJsonResponse([$controller, 'send_order']);
        $_POST['quote_token'] = $second_quote_response['data']['quote_token'];
        $_REQUEST = $_POST;
        $second = $this->captureJsonResponse([$controller, 'send_order']);
        $_POST['quote_token'] = $quote_response['data']['quote_token'];
        $_REQUEST = $_POST;
        $replay = $this->captureJsonResponse([$controller, 'send_order']);

        $this->assertFalse($first['error']);
        $this->assertFalse($second['error']);
        $this->assertTrue($replay['error']);
        $this->assertSame(2, $calls);
    }

    public function test_successful_cart_payment_propagates_cart_emptying_to_the_live_cart(): void
    {
        $product_id = $this->createSimpleProduct('Paid cart product', '15.00');
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));

        (new PaypalExpressShipping())->with_cart_for_order(
            false,
            static function ($cart): array {
                $cart->empty_cart(false);

                return ['redirect' => '/order-received'];
            }
        );

        $this->assertTrue(WC()->cart->is_empty());
    }

    /** @dataProvider paymentFees */
    public function test_approved_paypal_cart_order_uses_the_quoted_address_total_and_fee_once(
        string $rawFee, string $expectedTotal, int $feeCount, bool $productPage = false, bool $discounted = false, bool $taxed = false, bool $inclusive = false
    ): void
    {
        update_option('woocommerce_prices_include_tax', $inclusive ? 'yes' : 'no');
        $rateId = null;
        $productRateId = null;
        if ($inclusive) {
            update_option('woocommerce_default_country', 'NL');
            WC_Tax::create_tax_class('Fee tax', 'fee-tax');
            $productRateId = WC_Tax::_insert_tax_rate([
                'tax_rate_country' => 'NL', 'tax_rate' => '21.0000',
                'tax_rate_name' => 'Product VAT', 'tax_rate_priority' => 1,
                'tax_rate_compound' => 0, 'tax_rate_shipping' => 0, 'tax_rate_class' => '',
            ]);
        }
        if ($taxed) {
            update_option('woocommerce_calc_taxes', 'yes');
            $rateId = WC_Tax::_insert_tax_rate([
                'tax_rate_country' => 'NL', 'tax_rate' => '21.0000',
                'tax_rate_name' => 'Fee VAT', 'tax_rate_priority' => 1,
                'tax_rate_compound' => 0, 'tax_rate_shipping' => 0, 'tax_rate_class' => 'fee-tax',
            ]);
        }
        $product_id = $this->createSimpleProduct('Cart order product', '15.00');
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        WC()->customer->set_billing_location('BE', '', '1000', 'Brussels');
        WC()->customer->set_shipping_location('BE', '', '1000', 'Brussels');
        WC()->session->set('chosen_payment_method', 'cod');
        $coupon = null;
        if ($discounted) {
            $coupon = new WC_Coupon();
            $coupon->set_code('paypal-fee-discount');
            $coupon->set_discount_type('fixed_cart');
            $coupon->set_amount(5);
            $coupon->save();
            WC()->cart->apply_coupon($coupon->get_code());
        }
        $state_before = $this->captureLiveState();

        $gateway = new class extends WC_Payment_Gateway {
            public $processed_order_id;

            public function __construct()
            {
                $this->id = 'buckaroo_paypal';
                $this->enabled = 'yes';
                $this->title = 'PayPal';
            }

            public function set_express_order_id($order_id): void
            {
            }

            public function process_payment($order_id): array
            {
                $this->processed_order_id = $order_id;

                return [
                    'result' => 'success',
                    'redirect' => '/order-received/'.$order_id,
                ];
            }
        };
        $gateways_before = WC()->payment_gateways->payment_gateways;
        WC()->payment_gateways->payment_gateways[] = $gateway;
        $settings_before = get_option('woocommerce_buckaroo_paypal_settings', null);
        update_option(
            'woocommerce_buckaroo_paypal_settings',
            [
                'enabled' => 'yes',
                'express' => ['cart'],
                'extrachargeamount' => $rawFee,
                'feetax' => $taxed ? 'fee-tax' : '',
            ]
        );
        $address_fee = static function ($cart): void {
            if (WC()->customer->get_shipping_country() === 'NL') {
                $cart->add_fee('NL delivery', 7);
            }
        };
        add_action('woocommerce_cart_calculate_fees', $address_fee, 20);

        $this->setPaypalRequest(
            $productPage ? ['product_id' => (string) $product_id, 'add-to-cart' => (string) $product_id, 'quantity' => '1'] : [],
            'express-set-shipping', 'set_shipping_nonce', $productPage ? 'product' : 'cart'
        );
        $_POST['shipping_data'] = [
            'shipping_address' => [
                'country_code' => 'NL',
                'state' => '',
                'postal_code' => '8441ER',
                'city' => 'Heerenveen',
            ],
        ];
        $_REQUEST = $_POST;

        try {
            $quote_response = $this->captureJsonResponse([$this->controller(), 'add_shipping']);
            $this->assertFalse($quote_response['error']);
            $this->assertSame($expectedTotal, $quote_response['data']['value']['value']);
            $repeat_quote = $this->captureJsonResponse([$this->controller(), 'add_shipping']);
            $this->assertSame($expectedTotal, $repeat_quote['data']['value']['value']);
            $_POST['orderId'] = 'PAYPAL-ORDER';
            $_POST['quote_token'] = $quote_response['data']['quote_token'];
            $_POST['send_order_nonce'] = wp_create_nonce('express-send_order');
            $_REQUEST = $_POST;
            $response = $this->captureJsonResponse([$this->controller(), 'send_order']);
        } finally {
            remove_action('woocommerce_cart_calculate_fees', $address_fee, 20);
            if ($rateId !== null) { WC_Tax::_delete_tax_rate($rateId); }
            if ($productRateId !== null) { WC_Tax::_delete_tax_rate($productRateId); }
            WC()->payment_gateways->payment_gateways = $gateways_before;
            if ($settings_before === null) {
                delete_option('woocommerce_buckaroo_paypal_settings');
            } else {
                update_option('woocommerce_buckaroo_paypal_settings', $settings_before);
            }
        }

        $this->assertFalse($response['error']);
        $this->assertSame('success', $response['data']['result']);
        $this->assertIsInt($gateway->processed_order_id);
        $this->order_ids[] = $gateway->processed_order_id;
        $order = wc_get_order($gateway->processed_order_id);
        $this->assertInstanceOf(WC_Order::class, $order);
        $this->assertSame('BE', $order->get_billing_country());
        $this->assertSame('NL', $order->get_shipping_country());
$this->assertSame($expectedTotal, $order->get_total());
        $fees = $order->get_items('fee');
        $this->assertCount(1 + $feeCount, $fees);
        $this->assertCount(
            $feeCount,
            array_filter(
                $fees,
                static function ($fee): bool {
                    return $fee->get_name() === 'Payment fee';
                }
            )
        );
        $this->assertSame($state_before, $this->captureLiveState());
        if ($coupon) { $coupon->delete(true); }
    }

    public function paymentFees(): array
    {
        return [
            'fixed' => ['2.50', '24.50', 1],
            'percentage' => ['10%', '23.50', 1],
            'combined cart' => ['0.25 + 10%', '23.78', 1],
            'combined fee tax' => ['0.25 + 10%', '27.30', 1, false, false, true],
            'inclusive cart' => ['50% + 1', '30.50', 1, false, false, true, true],
            'inclusive product' => ['1 + 50%', '31.00', 1, true, false, true, true],
            'inclusive discounted' => ['50% + 1', '23.00', 1, false, true, true, true],
            'combined product' => ['0.25 + 10%', '23.78', 1, true],
            'discounted' => ['0.25 + 10%', '18.28', 1, false, true],
            'zero fixed' => ['0 + 10%', '23.50', 1],
            'zero percentage' => ['0.25 + 0%', '22.25', 1],
            'disabled' => ['0', '22.00', 0],
            'invalid' => ['invalid', '22.00', 0],
        ];
    }

    public function test_paypal_processing_exception_marks_the_created_order_failed(): void
    {
        $product_id = $this->createSimpleProduct('Failed order product', '15.00');
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $state_before = $this->captureLiveState();
        $gateway = new class extends WC_Payment_Gateway {
            public $processed_order_id;

            public function __construct()
            {
                $this->id = 'buckaroo_paypal';
                $this->enabled = 'yes';
                $this->title = 'PayPal';
            }

            public function process_payment($order_id): array
            {
                $this->processed_order_id = $order_id;

                throw new RuntimeException('Gateway processing failed');
            }
        };
        $gateways_before = WC()->payment_gateways->payment_gateways;
        WC()->payment_gateways->payment_gateways[] = $gateway;
        $exception = null;

        try {
            (new PaypalExpressShipping())->with_cart_for_order(
                false,
                static function (): array {
                    return (new PaypalExpressOrder())->create_and_send('PAYPAL-ORDER');
                }
            );
        } catch (RuntimeException $th) {
            $exception = $th;
        } finally {
            WC()->payment_gateways->payment_gateways = $gateways_before;
        }

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertIsInt($gateway->processed_order_id);
        $this->order_ids[] = $gateway->processed_order_id;
        $order = wc_get_order($gateway->processed_order_id);
        $this->assertInstanceOf(WC_Order::class, $order);
        $this->assertTrue($order->has_status('failed'));
        $this->assertSame($state_before, $this->captureLiveState());
    }

    public function test_repeated_paypal_cart_probes_preserve_live_and_persistent_state(): void
    {
        $user_id = self::factory()->user->create();
        wp_set_current_user($user_id);
        [$product_id, $variation_id] = $this->createWildcardVariationProduct();
        $cart_item_key = WC()->cart->add_to_cart(
            $product_id,
            1,
            $variation_id,
            [
                'attribute_style' => 'Classic',
                'attribute_shoe-size' => '41',
            ],
            ['third_party_data' => ['source' => 'live cart']]
        );
        $this->assertIsString($cart_item_key);
        WC()->customer->set_shipping_location('BE', '', '1000', 'Brussels');
        WC()->session->set('chosen_payment_method', 'cod');
        wc_add_notice('Keep this notice', 'notice');
        $persistent_key = '_woocommerce_persistent_cart_'.get_current_blog_id();
        $persistent_before = [
            'sentinel' => 'keep me',
            'cart' => ['original' => ['third_party_data' => ['nested' => true]]],
        ];
        update_user_meta($user_id, $persistent_key, $persistent_before);
        $state_before = $this->captureLiveState();

        $this->setPaypalRequest([], 'express-cart-totals', 'cart_total_nonce', 'cart');
        $first_total = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);
        $this->setPaypalRequest([], 'express-cart-totals', 'cart_total_nonce', 'cart');
        $second_total = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);

        $this->setPaypalRequest([], 'express-set-shipping', 'set_shipping_nonce', 'cart');
        $_POST['shipping_data'] = [
            'shipping_address' => [
                'country_code' => 'NL',
                'state' => '',
                'postal_code' => '8441ER',
                'city' => 'Heerenveen',
            ],
        ];
        $_REQUEST = $_POST;
        $shipping = $this->captureJsonResponse([$this->controller(), 'add_shipping']);

        $this->assertFalse($first_total['error']);
        $this->assertFalse($second_total['error']);
        $this->assertSame($first_total['data']['total'], $second_total['data']['total']);
        $this->assertNotSame(
            $first_total['data']['quote_token'],
            $second_total['data']['quote_token']
        );
        $this->assertSame('25.00', $shipping['data']['value']['value']);
        $this->assertSame($state_before, $this->captureLiveState());
        $this->assertSame($persistent_before, get_user_meta($user_id, $persistent_key, true));
    }

    public function test_paypal_product_data_that_is_not_a_list_is_rejected(): void
    {
        $_POST['order_data'] = 'add-to-cart=1&quantity=1';

        $this->expectException(PaypalExpressException::class);
        (new PaypalExpressShipping())->get_product_request();
    }

    public function test_paypal_shipping_address_that_is_not_a_list_is_rejected(): void
    {
        $_POST['shipping_data'] = ['shipping_address' => 'Heerenveen'];

        $this->expectException(PaypalExpressException::class);
        (new PaypalExpressShipping())->get_customer_location();
    }

    public function test_paypal_shipping_address_is_read_without_request_slashes(): void
    {
        $_POST['shipping_data'] = wp_slash(['shipping_address' => array_merge(self::NL_ADDRESS, ['city' => "'s-Hertogenbosch"])]);

        $this->assertSame("'s-Hertogenbosch", (new PaypalExpressShipping())->get_customer_location()['city']);
    }

    public function test_paypal_product_attributes_are_passed_on_as_sent(): void
    {
        $this->setPaypalRequest(
            [
                'attribute_style' => 'Size\\Large',
                'attribute_fit' => "Men's",
                'quantity' => '1',
                'add-to-cart' => '1',
            ],
            'express-cart-totals',
            'cart_total_nonce'
        );
        $_POST = wp_slash($_POST);

        $this->assertSame(
            ['attribute_fit' => wp_slash("Men's"), 'attribute_style' => wp_slash('Size\\Large')],
            (new PaypalExpressShipping())->get_product_request()['attributes']
        );
    }

    public function test_paypal_order_without_an_order_id_is_not_sent(): void
    {
        $order = $this->createMock(PaypalExpressOrder::class);
        $order->expects($this->never())->method('create_and_send');
        $controller = new PaypalExpressController(new PaypalExpressShipping(), $order);
        $_POST = ['orderId' => ['not-a-string']];
        $_REQUEST = $_POST;
        $_REQUEST['send_order_nonce'] = wp_create_nonce('express-send_order');

        $response = $this->captureJsonResponse([$controller, 'send_order']);

        $this->assertTrue($response['error']);
    }

    public function test_physical_paypal_order_without_a_shipping_address_is_rejected(): void
    {
        $this->addFlatRate();
        $product_id = $this->createSimpleProduct('Physical without address', '15.00');
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));

        [$response, $calls] = $this->sendPaypalCartOrder(null);

        $this->assertTrue($response['error']);
        $this->assertSame(0, $calls);
    }

    /** @dataProvider paypalPages */
    public function test_paypal_address_in_a_country_the_shop_does_not_ship_to_is_not_quoted(string $page): void
    {
        $this->addFlatRate();
        update_option('woocommerce_ship_to_countries', 'specific');
        update_option('woocommerce_specific_ship_to_countries', ['BE']);
        $product_id = $this->createSimpleProduct('Physical abroad', '15.00');

        $response = $this->quotePaypalAddress($page, $product_id, self::NL_ADDRESS);

        $this->assertTrue($response['error']);
        $this->assertArrayNotHasKey('data', $response);
    }

    /** @dataProvider paypalPages */
    public function test_paypal_address_without_shipping_rates_is_not_quoted(string $page): void
    {
        $this->addFlatRate($this->createShippingZone('Netherlands only', 'NL'));
        $product_id = $this->createSimpleProduct('Physical without rates', '15.00');

        $response = $this->quotePaypalAddress($page, $product_id, self::US_ADDRESS);

        $this->assertTrue($response['error']);
        $this->assertArrayNotHasKey('data', $response);
    }

    /** @dataProvider paypalPages */
    public function test_paypal_address_in_a_state_outside_the_shipping_zone_is_not_quoted(string $page): void
    {
        $zone = new WC_Shipping_Zone();
        $zone->set_zone_name('US West');
        $zone->add_location('US:WA', 'state');
        $zone->save();
        $this->shipping_zone_ids[] = $zone->get_id();
        $this->addFlatRate($zone);
        $product_id = $this->createSimpleProduct('Physical out of zone', '15.00');

        $response = $this->quotePaypalAddress($page, $product_id, self::US_ADDRESS);

        $this->assertTrue($response['error']);
        $this->assertArrayNotHasKey('data', $response);
    }

    /** @dataProvider paypalPages */
    public function test_paypal_us_order_charges_the_approved_shipping_rate(string $page): void
    {
        $this->addFlatRate($this->createShippingZone('United States', 'US'));
        $product_id = $this->createSimpleProduct('Physical to the US', '15.00');

        [$response, $order] = $this->placePaypalOrder($page, $product_id, self::US_ADDRESS);

        $this->assertFalse($response['error']);
        $this->assertInstanceOf(WC_Order::class, $order);
        $shipping_lines = array_values($order->get_items('shipping'));
        $this->assertCount(1, $shipping_lines);
        $this->assertSame('flat_rate', $shipping_lines[0]->get_method_id());
        $this->assertSame('5.00', number_format((float) $order->get_shipping_total(), 2, '.', ''));
        $this->assertSame('20.00', number_format((float) $order->get_total(), 2, '.', ''));
        $this->assertSame('US', $order->get_shipping_country());
        $this->assertSame('CA', $order->get_shipping_state());
    }

    /** @dataProvider paypalPages */
    public function test_paypal_nl_order_charges_the_approved_shipping_rate(string $page): void
    {
        $this->addFlatRate($this->createShippingZone('Netherlands', 'NL'));
        $product_id = $this->createSimpleProduct('Physical to NL', '15.00');

        [$response, $order] = $this->placePaypalOrder($page, $product_id, self::NL_ADDRESS);

        $this->assertFalse($response['error']);
        $this->assertInstanceOf(WC_Order::class, $order);
        $this->assertCount(1, $order->get_items('shipping'));
        $this->assertSame('20.00', number_format((float) $order->get_total(), 2, '.', ''));
        $this->assertSame('NL', $order->get_shipping_country());
    }

    /** @dataProvider paypalPages */
    public function test_paypal_order_is_created_with_the_customer_details_approved_in_paypal(string $page): void
    {
        $this->addFlatRate($this->createShippingZone('Netherlands', 'NL'));
        $product_id = $this->createSimpleProduct('Physical with PayPal contact', '15.00');

        [$response, $order] = $this->placePaypalOrder(
            $page,
            $product_id,
            self::NL_ADDRESS,
            $this->paypalContact(['postal_code' => '8441 er'])
        );

        $this->assertFalse($response['error']);
        $this->assertInstanceOf(WC_Order::class, $order);
        $this->assertSame('20.00', number_format((float) $order->get_total(), 2, '.', ''));
        $this->assertSame('Jan', $order->get_billing_first_name());
        $this->assertSame('Jansen', $order->get_billing_last_name());
        $this->assertSame('jan@example.com', $order->get_billing_email());
        $this->assertSame('0612345678', $order->get_billing_phone());
        $this->assertSame('Kerkstraat 1', $order->get_billing_address_1());
        $this->assertSame('Heerenveen', $order->get_billing_city());
        $this->assertSame('8441ER', $order->get_billing_postcode());
        $this->assertSame('NL', $order->get_billing_country());
        $this->assertSame('Piet', $order->get_shipping_first_name());
        $this->assertSame('de Vries', $order->get_shipping_last_name());
        $this->assertSame('Kerkstraat 1', $order->get_shipping_address_1());
        $this->assertSame('Bus 2', $order->get_shipping_address_2());
        $this->assertSame('Heerenveen', $order->get_shipping_city());
        $this->assertSame('8441ER', $order->get_shipping_postcode());
        $this->assertSame('NL', $order->get_shipping_country());
    }

    public function test_paypal_street_outside_the_quoted_location_is_not_used(): void
    {
        $this->addFlatRate($this->createShippingZone('Netherlands', 'NL'));
        $product_id = $this->createSimpleProduct('Physical with other PayPal address', '15.00');

        [$response, $order] = $this->placePaypalOrder(
            'cart',
            $product_id,
            self::NL_ADDRESS,
            $this->paypalContact(['city' => 'Amsterdam', 'postal_code' => '1011AB'])
        );

        $this->assertFalse($response['error']);
        $this->assertInstanceOf(WC_Order::class, $order);
        $this->assertSame('Jan', $order->get_billing_first_name());
        $this->assertSame('Piet', $order->get_shipping_first_name());
        $this->assertSame('', $order->get_billing_address_1());
        $this->assertSame('', $order->get_shipping_address_1());
        $this->assertSame('Heerenveen', $order->get_shipping_city());
        $this->assertSame('8441ER', $order->get_shipping_postcode());
    }

    public function test_paypal_order_without_approved_customer_details_keeps_the_quoted_address(): void
    {
        $this->addFlatRate($this->createShippingZone('Netherlands', 'NL'));
        $product_id = $this->createSimpleProduct('Physical without PayPal contact', '15.00');

        [$response, $order] = $this->placePaypalOrder('cart', $product_id, self::NL_ADDRESS, ['email' => 'not-an-email']);

        $this->assertFalse($response['error'], (string) ($response['message'] ?? ''));
        $this->assertInstanceOf(WC_Order::class, $order);
        $this->assertSame('', $order->get_billing_first_name());
        $this->assertSame('', $order->get_billing_email());
        $this->assertSame('', $order->get_shipping_address_1());
        $this->assertSame('Heerenveen', $order->get_shipping_city());
        $this->assertSame('NL', $order->get_shipping_country());
    }

    /** @dataProvider paypalPages */
    public function test_virtual_paypal_order_to_a_us_address_has_no_shipping_line(string $page): void
    {
        $product_id = $this->createSimpleProduct('Virtual to the US', '15.00', true);

        [$response, $order] = $this->placePaypalOrder($page, $product_id, self::US_ADDRESS);

        $this->assertFalse($response['error']);
        $this->assertInstanceOf(WC_Order::class, $order);
        $this->assertCount(0, $order->get_items('shipping'));
        $this->assertSame('15.00', number_format((float) $order->get_total(), 2, '.', ''));
    }

    public function test_paypal_order_with_a_total_different_from_the_approved_total_is_not_sent(): void
    {
        $product_id = $this->createSimpleProduct('Changed total product', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $gateway = $this->fakePaypalGateway();
        $gateways_before = WC()->payment_gateways->payment_gateways;
        WC()->payment_gateways->payment_gateways[] = $gateway;
        $orders_before = wc_get_orders(['limit' => -1, 'return' => 'ids']);
        $exception = null;

        try {
            (new PaypalExpressShipping())->with_cart_for_order(
                false,
                static function (): array {
                    return (new PaypalExpressOrder())->create_and_send('PAYPAL-ORDER', null, '10.00');
                }
            );
        } catch (PaypalExpressException $th) {
            $exception = $th;
        } finally {
            WC()->payment_gateways->payment_gateways = $gateways_before;
        }

        $this->assertInstanceOf(PaypalExpressException::class, $exception);
        $this->assertNull($gateway->processed_order_id);
        $new_orders = array_values(array_diff(wc_get_orders(['limit' => -1, 'return' => 'ids']), $orders_before));
        $this->assertCount(1, $new_orders);
        $this->order_ids[] = $new_orders[0];
        $order = wc_get_order($new_orders[0]);
        $this->assertTrue($order->has_status('failed'));
        $message = $exception->getMessage();
        $matching_notes = array_filter(
            wc_get_order_notes(['order_id' => $order->get_id()]),
            static function ($note) use ($message): bool {
                return strpos($note->content, $message) === 0;
            }
        );
        $this->assertCount(1, $matching_notes);
    }

    public function test_paypal_express_push_keeps_the_ship_to_country_and_sets_the_state(): void
    {
        $order = wc_create_order();
        $order->set_shipping_country('US');
        $order->set_shipping_state('');
        $order->save();
        $this->order_ids[] = $order->get_id();

        (new PaypalExpressUpdateOrderAddresses($order, $this->paypalPush([
            'brq_SERVICE_paypal_payerCountry' => 'NL',
            'brq_SERVICE_paypal_address_line_1' => '1 Market St',
            'brq_SERVICE_paypal_admin_area_1' => 'CA',
            'brq_SERVICE_paypal_admin_area_2' => 'San Francisco',
            'brq_SERVICE_paypal_postal_code' => '94105',
        ])))->update();

        $order = wc_get_order($order->get_id());
        $this->assertSame('US', $order->get_shipping_country());
        $this->assertSame('CA', $order->get_shipping_state());
        $this->assertSame('94105', $order->get_shipping_postcode());
        $this->assertSame('San Francisco', $order->get_shipping_city());
        $this->assertSame('CA', $order->get_billing_state());
    }

    public function test_paypal_express_push_without_a_state_keeps_the_order_state(): void
    {
        $order = wc_create_order();
        $order->set_shipping_country('NL');
        $order->set_shipping_state('FR');
        $order->save();
        $this->order_ids[] = $order->get_id();

        (new PaypalExpressUpdateOrderAddresses($order, $this->paypalPush([
            'brq_SERVICE_paypal_payerCountry' => 'NL',
            'brq_SERVICE_paypal_address_line_1' => 'Kerkstraat 42',
            'brq_SERVICE_paypal_admin_area_2' => 'Heerenveen',
            'brq_SERVICE_paypal_postal_code' => '8441ER',
        ])))->update();

        $order = wc_get_order($order->get_id());
        $this->assertSame('NL', $order->get_shipping_country());
        $this->assertSame('FR', $order->get_shipping_state());
        $this->assertSame('8441ER', $order->get_shipping_postcode());
    }

    public function test_paypal_express_json_push_without_an_address_keeps_the_order_address(): void
    {
        $order = $this->createOrderWithAddress();
        $push = ResponseParser::make([
            'Transaction' => [
                'Key' => 'A1B2C3D4E5F60718293A4B5C6D7E8F90',
                'ServiceCode' => 'paypal',
                'Status' => ['Code' => ['Code' => 190, 'Description' => 'Success']],
                'Services' => [
                    ['Name' => 'paypal', 'Action' => 'Pay', 'Parameters' => []],
                ],
                'AdditionalParameters' => [
                    'List' => [
                        ['Name' => 'is_paypal_express', 'Value' => 'true'],
                        ['Name' => 'real_order_id', 'Value' => (string) $order->get_id()],
                    ],
                ],
            ],
        ]);
        $this->assertInstanceOf(JsonParser::class, $push);

        (new PaypalExpressUpdateOrderAddresses($order, $push))->update();

        $this->assertSame(self::ORDER_ADDRESS, $this->savedAddress($order->get_id()));
    }

    public function test_paypal_express_json_push_fills_the_order_address_from_the_paypal_parameters(): void
    {
        $order = $this->createOrderWithAddress();
        // Order creation sets the shipping location quoted for the PayPal ship-to address.
        $order->set_props(['shipping_country' => 'NL', 'shipping_state' => '']);
        $order->save();
        $push = ResponseParser::make(json_decode(
            file_get_contents(__DIR__ . '/fixtures/paypal-express-json-push.json'),
            true
        ));
        $this->assertInstanceOf(JsonParser::class, $push);

        (new PaypalExpressUpdateOrderAddresses($order, $push))->update();

        $this->assertSame([
            'billing_first_name' => 'Jan',
            'billing_last_name' => 'Jansen',
            'billing_address_1' => 'Teststraat 1',
            'billing_city' => 'Amsterdam',
            'billing_postcode' => '1234 AB',
            'billing_country' => 'NL',
            'billing_state' => '',
            'billing_email' => 'jan.jansen@example.com',
            'shipping_first_name' => 'Ben',
            'shipping_last_name' => 'Bakker',
            'shipping_address_1' => 'Teststraat 1',
            'shipping_city' => 'Amsterdam',
            'shipping_postcode' => '1234 AB',
            'shipping_country' => 'NL',
            'shipping_state' => '',
        ], $this->savedAddress($order->get_id()));
    }

    public function test_paypal_express_form_push_without_an_address_keeps_the_order_address(): void
    {
        $order = $this->createOrderWithAddress();

        (new PaypalExpressUpdateOrderAddresses($order, ResponseParser::make([
            'brq_payment_method' => 'paypal',
            'brq_statuscode' => '190',
            'ADD_is_paypal_express' => '1',
        ])))->update();

        $this->assertSame(self::ORDER_ADDRESS, $this->savedAddress($order->get_id()));
    }

    public function test_paypal_express_form_push_with_an_address_fills_the_order_address(): void
    {
        $order = $this->createOrderWithAddress();

        (new PaypalExpressUpdateOrderAddresses($order, $this->paypalPush([
            'brq_SERVICE_paypal_payerCountry' => 'NL',
            'brq_SERVICE_paypal_address_line_1' => '1 Market St',
            'brq_SERVICE_paypal_admin_area_1' => 'CA',
            'brq_SERVICE_paypal_admin_area_2' => 'San Francisco',
            'brq_SERVICE_paypal_postal_code' => '94105',
        ])))->update();

        $this->assertSame([
            'billing_first_name' => 'Jane',
            'billing_last_name' => 'Doe',
            'billing_address_1' => '1 Market St',
            'billing_city' => 'San Francisco',
            'billing_postcode' => '94105',
            'billing_country' => 'US',
            'billing_state' => 'CA',
            'billing_email' => 'jane@example.com',
            'shipping_first_name' => 'Ben',
            'shipping_last_name' => 'Bakker',
            'shipping_address_1' => '1 Market St',
            'shipping_city' => 'San Francisco',
            'shipping_postcode' => '94105',
            'shipping_country' => 'US',
            'shipping_state' => 'CA',
        ], $this->savedAddress($order->get_id()));
    }

    public function test_paypal_express_push_fills_a_missing_shipping_name_with_the_payer_name(): void
    {
        $order = $this->createOrderWithAddress();
        $order->set_props(['shipping_first_name' => '', 'shipping_last_name' => '']);
        $order->save();

        (new PaypalExpressUpdateOrderAddresses($order, $this->paypalPush([])))->update();

        $order = wc_get_order($order->get_id());
        $this->assertSame('Jane', $order->get_shipping_first_name());
        $this->assertSame('Doe', $order->get_shipping_last_name());
    }

    public function test_paypal_express_push_in_the_same_country_without_a_state_keeps_the_billing_state(): void
    {
        $order = $this->createOrderWithAddress();

        (new PaypalExpressUpdateOrderAddresses($order, $this->paypalPush([
            'brq_SERVICE_paypal_payerCountry' => 'US',
            'brq_SERVICE_paypal_address_line_1' => '20 W 34th St',
        ])))->update();

        $order = wc_get_order($order->get_id());
        $this->assertSame('US', $order->get_billing_country());
        $this->assertSame('NY', $order->get_billing_state());
        $this->assertSame('20 W 34th St', $order->get_billing_address_1());
    }

    public function test_paypal_express_push_sets_the_billing_address_in_the_ship_to_country(): void
    {
        $order = $this->createOrderWithAddress();
        // A Dutch customer ships to the US: the order has a Dutch billing address and the US ship-to location.
        $order->set_props([
            'billing_country' => 'NL',
            'billing_state' => '',
            'shipping_country' => 'US',
            'shipping_state' => '',
        ]);
        $order->save();

        (new PaypalExpressUpdateOrderAddresses($order, $this->paypalPush([
            'brq_SERVICE_paypal_payerCountry' => 'NL',
            'brq_SERVICE_paypal_address_line_1' => '1 Market St',
            'brq_SERVICE_paypal_admin_area_1' => 'CA',
            'brq_SERVICE_paypal_admin_area_2' => 'San Francisco',
            'brq_SERVICE_paypal_postal_code' => '94105',
        ])))->update();

        $order = wc_get_order($order->get_id());
        $this->assertSame('US', $order->get_billing_country());
        $this->assertSame('CA', $order->get_billing_state());
        $this->assertSame('1 Market St', $order->get_billing_address_1());
        $this->assertSame('San Francisco', $order->get_billing_city());
    }

    public function test_paypal_express_push_without_a_shipping_country_uses_the_payer_country(): void
    {
        $order = $this->createOrderWithAddress();
        $order->set_props(['shipping_country' => '', 'shipping_state' => '']);
        $order->save();

        (new PaypalExpressUpdateOrderAddresses($order, $this->paypalPush([
            'brq_SERVICE_paypal_payerCountry' => 'NL',
            'brq_SERVICE_paypal_address_line_1' => 'Kerkstraat 42',
            'brq_SERVICE_paypal_admin_area_2' => 'Heerenveen',
            'brq_SERVICE_paypal_postal_code' => '8441ER',
        ])))->update();

        $order = wc_get_order($order->get_id());
        $this->assertSame('NL', $order->get_billing_country());
        $this->assertSame('', $order->get_billing_state());
        $this->assertSame('Kerkstraat 42', $order->get_billing_address_1());
    }

    public function test_paypal_express_push_with_an_invalid_email_keeps_the_order_email(): void
    {
        $order = $this->createOrderWithAddress();

        (new PaypalExpressUpdateOrderAddresses($order, $this->paypalPush([
            'brq_SERVICE_paypal_payerEmail' => 'not-an-email',
        ])))->update();

        $this->assertSame('anna@example.com', wc_get_order($order->get_id())->get_billing_email());
    }

    public function paypalPages(): array
    {
        return [
            'product page' => ['product'],
            'cart' => ['cart'],
            'checkout' => ['checkout'],
        ];
    }

    public function test_physical_paypal_order_with_a_shipping_rate_is_created_with_shipping(): void
    {
        $this->addFlatRate();
        $product_id = $this->createSimpleProduct('Physical with rate', '15.00');
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));

        [$response, $calls, $shipping_total] = $this->sendPaypalCartOrder('NL');

        $this->assertFalse($response['error']);
        $this->assertSame(1, $calls);
        $this->assertSame(5.0, $shipping_total);
    }

    public function test_virtual_paypal_order_needs_no_shipping_address(): void
    {
        $this->addFlatRate();
        $product_id = $this->createSimpleProduct('Virtual product', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));

        [$response, $calls] = $this->sendPaypalCartOrder(null);

        $this->assertFalse($response['error']);
        $this->assertSame(1, $calls);
    }

    public function test_paypal_guest_cannot_reuse_a_one_per_email_coupon(): void
    {
        $product_id = $this->createSimpleProduct('Coupon product', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $coupon = $this->createCoupon('paypal-once-per-email', ['usage_limit_per_user' => 1]);
        // An earlier order paid with the same PayPal e-mail.
        $coupon->increase_usage_count('payer@example.com');
        $this->assertTrue(WC()->cart->apply_coupon($coupon->get_code()));

        [$response, $calls] = $this->sendPaypalCartOrder(null, null, ['email' => 'payer@example.com']);

        $this->assertTrue($response['error']);
        $this->assertStringContainsStringIgnoringCase('usage limit', $response['message']);
        $this->assertSame(0, $calls);
        $this->assertSame([$coupon->get_code()], WC()->cart->get_applied_coupons());
    }

    public function test_paypal_guest_is_rejected_when_the_shop_requires_an_account(): void
    {
        update_option('woocommerce_enable_guest_checkout', 'no');
        $product_id = $this->createSimpleProduct('Account product', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));

        [$response, $calls] = $this->sendPaypalCartOrder(null);

        $this->assertTrue($response['error']);
        $this->assertSame('You must be logged in to check out.', $response['message']);
        $this->assertSame(0, $calls);
    }

    public function test_paypal_order_with_an_error_from_a_third_party_cart_check_is_not_sent(): void
    {
        $product_id = $this->createSimpleProduct('Minimum quantity', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $check = static function (): void {
            wc_add_notice('Order at least two items.', 'error');
        };

        try {
            [$response, $calls] = $this->sendPaypalCartOrder(null, null, [], $check);
        } finally {
            remove_action('woocommerce_check_cart_items', $check);
        }

        $this->assertTrue($response['error']);
        $this->assertSame('Order at least two items.', $response['message']);
        $this->assertSame(0, $calls);
    }

    public function test_paypal_order_with_an_error_from_a_checkout_validator_is_not_sent(): void
    {
        $product_id = $this->createSimpleProduct('Validated product', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $validate = static function (array $data, WP_Error $errors): void {
            $errors->add('payer', 'No orders from ' . $data['billing_email'] . '.');
        };
        add_action('woocommerce_after_checkout_validation', $validate, 10, 2);

        try {
            [$response, $calls] = $this->sendPaypalCartOrder(null, null, ['email' => 'payer@example.com']);
        } finally {
            remove_action('woocommerce_after_checkout_validation', $validate, 10);
        }

        $this->assertTrue($response['error']);
        $this->assertSame('No orders from payer@example.com.', $response['message']);
        $this->assertSame(0, $calls);
    }

    public function test_paypal_order_with_an_error_from_a_checkout_process_validator_is_not_sent(): void
    {
        $product_id = $this->createSimpleProduct('Validated product', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $validate = static function (): void {
            // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Test validator.
            if (($_POST['billing_email'] ?? '') === 'payer@example.com') {
                wc_add_notice('Please confirm you are over 18.', 'error');
            }
        };
        add_action('woocommerce_checkout_process', $validate);

        try {
            [$response, $calls] = $this->sendPaypalCartOrder(null, null, ['email' => 'payer@example.com']);
        } finally {
            remove_action('woocommerce_checkout_process', $validate);
        }

        $this->assertTrue($response['error']);
        $this->assertSame('Please confirm you are over 18.', $response['message']);
        $this->assertSame(0, $calls);
    }

    public function test_paypal_product_order_applies_the_add_to_cart_validation_but_its_quote_does_not(): void
    {
        $product_id = $this->createSimpleProduct('Booking', '15.00', true);
        $refuse = static function (): bool {
            wc_add_notice('This product needs a booking date.', 'error');

            return false;
        };
        add_filter('woocommerce_add_to_cart_validation', $refuse);

        try {
            $this->setPaypalRequest(
                ['product_id' => (string) $product_id, 'add-to-cart' => (string) $product_id, 'quantity' => '1'],
                'express-cart-totals',
                'cart_total_nonce'
            );
            $quote = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);
            $this->assertFalse($quote['error']);

            try {
                (new PaypalExpressShipping())->with_cart_for_order(true, static function (): array {
                    return [];
                });
                $this->fail('The order must apply the add-to-cart validation.');
            } catch (ExpressCheckoutException $e) {
                $this->assertSame('This product needs a booking date.', $e->getMessage());
            }
        } finally {
            remove_filter('woocommerce_add_to_cart_validation', $refuse);
        }
    }

    public function test_paypal_order_holds_the_applied_coupons(): void
    {
        $product_id = $this->createSimpleProduct('Coupon product', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
        $coupon = $this->createCoupon('paypal-single-use', ['usage_limit' => 1]);
        $this->assertTrue(WC()->cart->apply_coupon($coupon->get_code()));
        $gateways_before = WC()->payment_gateways->payment_gateways;
        WC()->payment_gateways->payment_gateways[] = $this->fakePaypalGateway();

        try {
            $first = (new PaypalExpressOrder())->create_and_send(
                'PAYPAL-FIRST',
                null,
                null,
                ['billing' => ['email' => 'first@example.com']]
            );
            $this->assertSame('success', $first['result']);

            try {
                (new PaypalExpressOrder())->create_and_send(
                    'PAYPAL-SECOND',
                    null,
                    null,
                    ['billing' => ['email' => 'second@example.com']]
                );
                $this->fail('The coupon is held by the first, unpaid order.');
            } catch (PaypalExpressException $e) {
                $this->assertStringContainsString('paypal-single-use', $e->getMessage());
            }
        } finally {
            WC()->payment_gateways->payment_gateways = $gateways_before;
        }
    }

    public function test_paypal_error_notices_are_sent_as_plain_text(): void
    {
        $product_id = $this->createSimpleProduct('Notice product', '15.00', true);
        $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));

        [$response] = $this->sendPaypalCartOrder(null, static function (): void {
            wc_add_notice('Coupon <strong>&quot;A&amp;B&quot;</strong> was removed.', 'error');
            wc_add_notice('<a href="https://example.org">Try again</a>.', 'error');
        });

        $this->assertTrue($response['error']);
        $this->assertSame('Coupon "A&B" was removed. Try again.', $response['message']);
    }

    /**
     * Request a PayPal quote for one product with a PayPal shipping address,
     * from the product page or with the product in the live cart.
     */
    private function quotePaypalAddress(string $page, int $product_id, array $address): array
    {
        if ($page === 'product') {
            $this->setPaypalRequest(
                ['product_id' => (string) $product_id, 'add-to-cart' => (string) $product_id, 'quantity' => '1'],
                'express-set-shipping',
                'set_shipping_nonce',
                $page
            );
        } else {
            $this->assertIsString(WC()->cart->add_to_cart($product_id, 1));
            $this->setPaypalRequest([], 'express-set-shipping', 'set_shipping_nonce', $page);
        }
        $_POST['shipping_data'] = ['shipping_address' => $address];
        $_REQUEST = $_POST;

        return $this->captureJsonResponse([$this->controller(), 'add_shipping']);
    }

    /**
     * Quote and send a PayPal order through the real order handling, with a
     * PayPal gateway that records the order instead of calling Buckaroo.
     * Returns the send response and the order that reached the gateway.
     */
    private function placePaypalOrder(string $page, int $product_id, array $address, ?array $contact = null): array
    {
        $quote_response = $this->quotePaypalAddress($page, $product_id, $address);
        $this->assertFalse($quote_response['error'], (string) ($quote_response['message'] ?? ''));

        if ($contact !== null) {
            $_POST['paypal_contact'] = $contact;
        }
        $_POST['orderId'] = 'PAYPAL-ORDER';
        $_POST['quote_token'] = $quote_response['data']['quote_token'];
        $_POST['send_order_nonce'] = wp_create_nonce('express-send_order');
        $_REQUEST = $_POST;

        $gateway = $this->fakePaypalGateway();
        $gateways_before = WC()->payment_gateways->payment_gateways;
        WC()->payment_gateways->payment_gateways[] = $gateway;
        try {
            $response = $this->captureJsonResponse([$this->controller(), 'send_order']);
        } finally {
            WC()->payment_gateways->payment_gateways = $gateways_before;
        }

        $order = null;
        if ($gateway->processed_order_id !== null) {
            $this->order_ids[] = $gateway->processed_order_id;
            $order = wc_get_order($gateway->processed_order_id);
            $this->assertSame(
                $quote_response['data']['value']['value'],
                number_format((float) $order->get_total(), 2, '.', '')
            );
        }

        return [$response, $order];
    }

    /**
     * Customer details as the express button reads them from the approved PayPal order.
     */
    private function paypalContact(array $overrides = []): array
    {
        return array_merge(
            [
                'first_name' => 'Jan',
                'last_name' => 'Jansen',
                'shipping_first_name' => 'Piet',
                'shipping_last_name' => 'de Vries',
                'email' => 'jan@example.com',
                'phone' => '0612345678',
                'address_line_1' => 'Kerkstraat 1',
                'address_line_2' => 'Bus 2',
                'city' => 'Heerenveen',
                'state' => '',
                'postal_code' => '8441ER',
                'country_code' => 'NL',
            ],
            $overrides
        );
    }

    private function fakePaypalGateway(): WC_Payment_Gateway
    {
        return new class extends WC_Payment_Gateway {
            public $processed_order_id;

            public function __construct()
            {
                $this->id = 'buckaroo_paypal';
                $this->enabled = 'yes';
                $this->title = 'PayPal';
            }

            public function process_payment($order_id): array
            {
                $this->processed_order_id = $order_id;

                return [
                    'result' => 'success',
                    'redirect' => '/order-received/'.$order_id,
                ];
            }
        };
    }

    private function createShippingZone(string $name, string $country): WC_Shipping_Zone
    {
        $zone = new WC_Shipping_Zone();
        $zone->set_zone_name($name);
        $zone->add_location($country, 'country');
        $zone->save();
        $this->shipping_zone_ids[] = $zone->get_id();

        return $zone;
    }

    private function createOrderWithAddress(): WC_Order
    {
        $order = wc_create_order();
        $order->set_props(self::ORDER_ADDRESS);
        $order->save();
        $this->order_ids[] = $order->get_id();

        return $order;
    }

    private function savedAddress(int $order_id): array
    {
        $order = wc_get_order($order_id);
        $address = [];
        foreach (array_keys(self::ORDER_ADDRESS) as $prop) {
            $address[$prop] = $order->{"get_$prop"}();
        }

        return $address;
    }

    private function paypalPush(array $service_fields): ResponseParser
    {
        return ResponseParser::make(
            array_merge(
                [
                    'brq_payment_method' => 'paypal',
                    'ADD_is_paypal_express' => '1',
                    'brq_SERVICE_paypal_payerFirstname' => 'Jane',
                    'brq_SERVICE_paypal_payerLastname' => 'Doe',
                    'brq_SERVICE_paypal_payerEmail' => 'jane@example.com',
                ],
                $service_fields
            )
        );
    }

    /**
     * Quote the live cart (with a PayPal address when a country is given) and
     * send the approved order. Returns the response, how often an order was
     * created and the shipping total of the cart it was created from.
     *
     * @param  callable|null  $whileCreating  Runs where the order would be created.
     * @param  array<string, string>  $contact  Payer details approved in PayPal.
     * @param  callable|null  $cartCheck  Added to the cart item checks after the quote.
     */
    private function sendPaypalCartOrder(
        ?string $country,
        ?callable $whileCreating = null,
        array $contact = [],
        ?callable $cartCheck = null
    ): array {
        $shipping_data = [
            'shipping_address' => [
                'country_code' => $country,
                'state' => '',
                'postal_code' => '8441ER',
                'city' => 'Heerenveen',
            ],
        ];

        if ($country === null) {
            $this->setPaypalRequest([], 'express-cart-totals', 'cart_total_nonce', 'cart');
            $quote_response = $this->captureJsonResponse([$this->controller(), 'get_cart_total']);
        } else {
            $this->setPaypalRequest([], 'express-set-shipping', 'set_shipping_nonce', 'cart');
            $_POST['shipping_data'] = $shipping_data;
            $_REQUEST = $_POST;
            $quote_response = $this->captureJsonResponse([$this->controller(), 'add_shipping']);
        }
        $this->assertFalse($quote_response['error']);

        $_POST = [
            'page' => 'cart',
            'orderId' => 'PAYPAL-ORDER',
            'quote_token' => $quote_response['data']['quote_token'],
            'send_order_nonce' => wp_create_nonce('express-send_order'),
        ];
        if ($country !== null) {
            $_POST['shipping_data'] = $shipping_data;
        }
        if ($contact !== []) {
            $_POST['paypal_contact'] = $contact;
        }
        $_REQUEST = $_POST;
        if ($cartCheck) {
            add_action('woocommerce_check_cart_items', $cartCheck);
        }

        $calls = 0;
        $shipping_total = null;
        $order = new class($calls, $shipping_total, $whileCreating) {
            private $calls;

            private $shipping_total;

            private $whileCreating;

            public function __construct(int &$calls, &$shipping_total, ?callable $whileCreating)
            {
                $this->calls = &$calls;
                $this->shipping_total = &$shipping_total;
                $this->whileCreating = $whileCreating;
            }

            public function create_and_send($order_id): array
            {
                $this->calls++;
                $this->shipping_total = (float) WC()->cart->get_shipping_total();
                if ($this->whileCreating) {
                    call_user_func($this->whileCreating);
                }

                return ['redirect' => '/order-received'];
            }
        };
        $controller = new PaypalExpressController(new PaypalExpressShipping(), $order);

        $response = $this->captureJsonResponse([$controller, 'send_order']);

        return [$response, $calls, $shipping_total];
    }

    /**
     * Add a flat rate of 5 to a zone, by default the "locations not covered" zone.
     */
    private function addFlatRate(?WC_Shipping_Zone $zone = null): void
    {
        if ($this->shipping_enabled_before === null) {
            $this->shipping_enabled_before = WC()->shipping()->enabled;
        }
        WC()->shipping()->enabled = true;
        update_option('woocommerce_ship_to_countries', 'all');

        $zone = $zone ?? new WC_Shipping_Zone(0);
        $instance_id = $zone->add_shipping_method('flat_rate');
        update_option(
            "woocommerce_flat_rate_{$instance_id}_settings",
            ['enabled' => 'yes', 'title' => 'Flat rate', 'tax_status' => 'none', 'cost' => '5']
        );
        delete_transient('wc_shipping_method_count');
    }

    private function controller(): PaypalExpressController
    {
        return new PaypalExpressController(
            new PaypalExpressShipping(),
            new PaypalExpressOrder()
        );
    }

    private function createWildcardVariationProduct(): array
    {
        $style = new WC_Product_Attribute();
        $style->set_name('Style');
        $style->set_options(['Classic']);
        $style->set_visible(true);
        $style->set_variation(true);

        $size = new WC_Product_Attribute();
        $size->set_name('Shoe size');
        $size->set_options(['41', '42']);
        $size->set_visible(true);
        $size->set_variation(true);

        $product = new WC_Product_Variable();
        $product->set_name('PayPal wildcard shoes');
        $product->set_status('publish');
        $product->set_attributes([$style, $size]);
        $product_id = $product->save();

        $variation = new WC_Product_Variation();
        $variation->set_parent_id($product_id);
        $variation->set_status('publish');
        $variation->set_regular_price('25.00');
        $variation->set_price('25.00');
        $variation->set_attributes(['style' => 'Classic', 'shoe-size' => '']);
        $variation_id = $variation->save();

        $this->product_ids[] = $variation_id;
        $this->product_ids[] = $product_id;

        return [$product_id, $variation_id];
    }

    /**
     * A 1.00 fixed cart coupon with the given limits.
     *
     * @param  array<string, mixed>  $props
     */
    private function createCoupon(string $code, array $props): WC_Coupon
    {
        $coupon = new WC_Coupon();
        $coupon->set_code($code);
        $coupon->set_discount_type('fixed_cart');
        $coupon->set_amount(1);
        $coupon->set_props($props);
        $coupon->save();

        return $coupon;
    }

    private function createSimpleProduct(string $name, string $price, bool $virtual = false): int
    {
        $product = new WC_Product_Simple();
        $product->set_name($name);
        $product->set_status('publish');
        $product->set_regular_price($price);
        $product->set_price($price);
        $product->set_virtual($virtual);
        $product_id = $product->save();
        $this->product_ids[] = $product_id;

        return $product_id;
    }

    private function setPaypalRequest(
        array $fields,
        string $nonce_action,
        string $nonce_key,
        string $page = 'product'
    ): void
    {
        $_POST = [
            'page' => $page,
            'order_data' => array_map(
                static function ($name, $value): array {
                    return ['name' => $name, 'value' => $value];
                },
                array_keys($fields),
                array_values($fields)
            ),
            $nonce_key => wp_create_nonce($nonce_action),
        ];
        $_REQUEST = $_POST;
    }

    private function captureJsonResponse(callable $endpoint): array
    {
        $die_handler = static function () {};
        $handler_filter = static function () use ($die_handler) {
            return $die_handler;
        };

        add_filter('wp_doing_ajax', '__return_true');
        add_filter('wp_die_ajax_handler', $handler_filter);
        ob_start();

        try {
            call_user_func($endpoint);
        } finally {
            remove_filter('wp_die_ajax_handler', $handler_filter);
            remove_filter('wp_doing_ajax', '__return_true');
        }

        $response = json_decode((string) ob_get_clean(), true);
        $this->assertIsArray($response);

        return $response;
    }

    private function captureLiveState(): array
    {
        $session_data = new ReflectionProperty(WC_Session::class, '_data');
        if (PHP_VERSION_ID < 80100) {
            $session_data->setAccessible(true);
        }

        return [
            'cart_object' => WC()->cart,
            'cart_contents' => serialize(WC()->cart->get_cart_contents()),
            'removed_cart_contents' => serialize(WC()->cart->get_removed_cart_contents()),
            'coupons' => WC()->cart->get_applied_coupons(),
            'fees' => serialize(WC()->cart->get_fees()),
            'totals' => WC()->cart->get_totals(),
            'notices' => wc_get_notices(),
            'customer_object' => WC()->customer,
            'customer' => WC()->customer->get_data(),
            'session_object' => WC()->session,
            'session_data' => $session_data->getValue(WC()->session),
            'shipping_packages' => WC()->shipping()->packages,
            'persistent_cart' => get_current_user_id()
                ? get_user_meta(
                    get_current_user_id(),
                    '_woocommerce_persistent_cart_'.get_current_blog_id(),
                    true
                )
                : null,
        ];
    }
}
