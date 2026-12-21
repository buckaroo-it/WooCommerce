<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Gateways\Ideal\IdealGateway;
use Buckaroo\Woocommerce\Install\Migration\Versions\MigrateOrderMetaToHpos;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\Hooks\InitGateways;
use Buckaroo\Woocommerce\PaymentProcessors\PushNotProcessedException;
use Buckaroo\Woocommerce\PaymentProcessors\PushProcessor;
use Buckaroo\Woocommerce\PaymentProcessors\PushStatusConfirmation;
use Buckaroo\Woocommerce\ResponseParser\ResponseParser;
use Buckaroo\Woocommerce\Services\BuckarooClient;
use PHPUnit\Framework\TestCase;

/**
 * The first push for an order whose Buckaroo meta is still in post meta works with
 * the copied meta.
 */
class Test_PushOnLegacyOrderMeta extends TestCase
{
    use HposStorage;

    private const MASTER_SETTINGS = 'woocommerce_buckaroo_mastersettings_settings';

    private const SECRET_KEY = 'TEST_SECRET_KEY';

    /** @var mixed */
    private $masterSettings;

    /** @var array */
    private $gateways;

    /** @var array */
    private $post;

    /** @var string|null */
    private $requestMethod;

    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists('WC_Order')) {
            $this->markTestSkipped('WooCommerce is not available');
        }

        $this->enableHpos();

        $this->masterSettings = get_option(self::MASTER_SETTINGS);
        $this->gateways = WC()->payment_gateways()->payment_gateways;
        $this->post = $_POST;
        $this->requestMethod = $_SERVER['REQUEST_METHOD'] ?? null;

        update_option(self::MASTER_SETTINGS, [
            'merchantkey' => 'TEST_WEBSITE_KEY',
            'secretkey' => self::SECRET_KEY,
        ]);
        delete_option(MigrateOrderMetaToHpos::COMPLETE_OPTION);

        if (! WC()->session) {
            WC()->initialize_session();
        }
        if (function_exists('wc_load_cart') && WC()->cart === null) {
            wc_load_cart();
        }
    }

    protected function tearDown(): void
    {
        update_option(self::MASTER_SETTINGS, $this->masterSettings);
        WC()->payment_gateways()->payment_gateways = $this->gateways;
        $_POST = $this->post;
        if ($this->requestMethod === null) {
            unset($_SERVER['REQUEST_METHOD']);
        } else {
            $_SERVER['REQUEST_METHOD'] = $this->requestMethod;
        }
        delete_option(MigrateOrderMetaToHpos::COMPLETE_OPTION);

        $this->deleteCreatedOrders();
        $this->disableHpos();
        parent::tearDown();
    }

    public function test_a_test_mode_push_is_accepted_when_the_test_mode_flag_is_only_in_post_meta(): void
    {
        $gateway = new IdealGateway();
        $gateway->settings['mode'] = 'live';
        WC()->payment_gateways()->payment_gateways = ['buckaroo_ideal' => $gateway];

        $order = $this->createOrder();
        $order->set_currency('EUR');
        $order->set_total(50.00);
        $order->set_payment_method('buckaroo_ideal');
        $order->save();
        update_post_meta($order->get_id(), '_buckaroo_order_in_test_mode', '1');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->sign([
            'brq_statuscode' => '190',
            'brq_amount' => '50.00',
            'brq_currency' => 'EUR',
            'brq_test' => 'true',
            'brq_ordernumber' => (string) $order->get_id(),
            'brq_transaction_method' => 'ideal',
            'brq_transactions' => 'PAYMENTKEY1',
        ]);

        $this->processor(PushStatusConfirmation::CONFIRMED)->handle();

        $stored = wc_get_order($order->get_id());
        $this->assertSame('1', (string) OrderMeta::get($stored, '_buckaroo_order_in_test_mode'));
        $this->assertTrue($stored->is_paid(), 'Order should be paid, got status ' . $stored->get_status());
        $this->assertSame(['PAYMENTKEY1' => 50.00], OrderMeta::get($stored, 'buckaroo_settlement'));
    }

    public function test_a_paid_push_buckaroo_does_not_confirm_leaves_the_order_unpaid(): void
    {
        $gateway = new IdealGateway();
        $gateway->settings['mode'] = 'test';
        WC()->payment_gateways()->payment_gateways = ['buckaroo_ideal' => $gateway];

        $order = $this->createOrder();
        $order->set_currency('EUR');
        $order->set_total(50.00);
        $order->set_payment_method('buckaroo_ideal');
        $order->save();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->sign([
            'brq_statuscode' => '190',
            'brq_amount' => '50.00',
            'brq_currency' => 'EUR',
            'brq_test' => 'true',
            'brq_ordernumber' => (string) $order->get_id(),
            'brq_transaction_method' => 'ideal',
            'brq_transactions' => 'PAYMENTKEY1',
        ]);

        try {
            $this->processor(PushStatusConfirmation::NOT_CONFIRMED)->handle();
            $this->fail('The push must be refused');
        } catch (PushNotProcessedException $exception) {
            $this->assertSame('Buckaroo push could not be confirmed.', $exception->getMessage());
            $this->assertSame(400, $exception->getHttpStatus());
        }

        $this->assertFalse(wc_get_order($order->get_id())->is_paid());
    }

    public function test_a_failed_status_lookup_asks_buckaroo_to_try_again_later(): void
    {
        $gateway = new IdealGateway();
        $gateway->settings['mode'] = 'test';
        WC()->payment_gateways()->payment_gateways = ['buckaroo_ideal' => $gateway];

        $order = $this->createOrder();
        $order->set_currency('EUR');
        $order->set_total(50.00);
        $order->set_payment_method('buckaroo_ideal');
        $order->save();

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = $this->sign([
            'brq_statuscode' => '190',
            'brq_amount' => '50.00',
            'brq_currency' => 'EUR',
            'brq_test' => 'true',
            'brq_ordernumber' => (string) $order->get_id(),
            'brq_transaction_method' => 'ideal',
            'brq_transactions' => 'PAYMENTKEY1',
        ]);

        ob_start();
        $status = (new InitGateways())->handlePush($this->processor(PushStatusConfirmation::LOOKUP_FAILED));
        $output = ob_get_clean();

        $this->assertSame(503, $status);
        $this->assertSame('Buckaroo push could not be confirmed.', $output);
        $this->assertFalse(wc_get_order($order->get_id())->is_paid());
    }

    public function test_the_push_endpoint_answers_nothing_extra_for_a_processed_push(): void
    {
        $processor = new class extends PushProcessor {
            public function __construct()
            {
            }

            public function handle()
            {
            }
        };

        ob_start();
        $status = (new InitGateways())->handlePush($processor);
        $output = ob_get_clean();

        $this->assertNull($status);
        $this->assertSame('', $output);
    }

    /** A push processor whose status lookup at Buckaroo returns the given result. */
    private function processor(string $confirmation): PushProcessor
    {
        return new class ($confirmation) extends PushProcessor {
            /** @var string */
            private $confirmation;

            public function __construct(string $confirmation)
            {
                $this->confirmation = $confirmation;
            }

            protected function confirmationByBuckaroo(BuckarooClient $buckarooClient, ResponseParser $responseParser): string
            {
                return $this->confirmation;
            }
        };
    }

    /** Signs a form-post reply the way Buckaroo does. */
    private function sign(array $reply): array
    {
        $signed = array_filter($reply, function ($key) {
            return in_array(strtolower(explode('_', $key)[0]), ['brq', 'add', 'cust'], true);
        }, ARRAY_FILTER_USE_KEY);
        ksort($signed, SORT_FLAG_CASE | SORT_STRING);

        $data = '';
        foreach ($signed as $key => $value) {
            $data .= $key . '=' . html_entity_decode($value);
        }

        $reply['brq_signature'] = sha1($data . self::SECRET_KEY);

        return $reply;
    }
}
