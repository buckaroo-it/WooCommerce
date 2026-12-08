<?php

namespace Buckaroo\Woocommerce\Gateways\Klarna;

use Buckaroo\Woocommerce\Gateways\AbstractProcessor;
use Buckaroo\Woocommerce\Order\CaptureAllocation;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\PaymentProcessors\Actions\CaptureResult;
use Buckaroo\Woocommerce\Services\BuckarooClient;
use Buckaroo\Woocommerce\Services\Helper;
use BuckarooDeps\Buckaroo\Transaction\Response\TransactionResponse;
use WC_Order;

class KlarnaPayGateway extends KlarnaGateway
{
    /**
     * Klarna as Merchant of Record settles in the local currency of the
     * shopper's market, so it is not limited to the EUR default that
     * KlarnaGateway inherits from AbstractPaymentGateway. Klarna Pay later
     * (KlarnaKpGateway) is EUR only and keeps the inherited default, which is
     * why these live here and not on the shared KlarnaGateway base.
     */
    protected array $supportedCurrencies = ['EUR', 'CHF', 'DKK', 'GBP', 'NOK', 'PLN', 'SEK'];

    /** As the base list, plus PL so Polish shoppers can pay in PLN. */
    protected array $supportedCountries = ['DE', 'AT', 'SE', 'NO', 'FI', 'DK', 'NL', 'CH', 'GB', 'BE', 'PL'];

    public bool $capturable = true;

    public function __construct()
    {
        $this->id = 'buckaroo_klarnapay';
        $this->title = 'Klarna';
        $this->method_description = __('Klarna pay-later and installment options, with Klarna acting as Merchant of Record.', 'wc-buckaroo-bpe-gateway');
        $this->method_title = 'Klarna (MoR)';

        parent::__construct();
    }

    public function getServiceCode(?AbstractProcessor $processor = null)
    {
        return 'klarna';
    }

    public function init_form_fields()
    {
        parent::init_form_fields();

        $this->form_fields['automatic_capture'] = [
            'title' => __('Automatic capture', 'wc-buckaroo-bpe-gateway'),
            'label' => __('Automatic capture when order is completed', 'wc-buckaroo-bpe-gateway'),
            'type' => 'checkbox',
            'description' => __('Captures the remaining reserved amount at Klarna when the order status changes to Completed. The result is confirmed by the Buckaroo push. A failed capture adds an order note and an admin notice and can be retried from the order actions.', 'wc-buckaroo-bpe-gateway'),
            'default' => 'yes',
        ];
    }

    public function init_settings()
    {
        parent::init_settings();

        if (! isset($this->settings['automatic_capture'])) {
            $this->settings['automatic_capture'] = self::isAutomaticCaptureEnabled() ? 'yes' : 'no';
        }
    }

    /**
     * Automatic capture is on by default for new installs only: shops that saved
     * Klarna (MoR) settings before the option existed keep the previous default (off).
     */
    public static function isAutomaticCaptureEnabled(): bool
    {
        $settings = get_option('woocommerce_buckaroo_klarnapay_settings', null);

        if (! is_array($settings)) {
            return true;
        }

        return ($settings['automatic_capture'] ?? 'no') === 'yes';
    }

    /**
     * Payment form on checkout page
     *
     * @return void
     */
    public function payment_fields()
    {
        $this->renderTemplate();
    }

    public function handleHooks()
    {
        new KlarnaFulfillmentActions();
    }

    public function canShowCaptureForm($order): bool
    {
        $order = Helper::resolveOrder($order);

        if (! $order instanceof WC_Order) {
            return false;
        }

        return $order->get_meta('buckaroo_is_reserved') === 'yes';
    }

    /**
     * Process payment
     *
     * @param  int  $order_id
     * @return array|void
     */
    public function process_payment($order_id)
    {
        $processedPayment = parent::process_payment($order_id);

        if (isset($processedPayment['result']) && $processedPayment['result'] === 'success') {
            OrderMeta::update($order_id, '_wc_order_authorized', 'yes');
            // Must match the registry key ('klarnapay') so the capture AJAX
            // handler can resolve the gateway via PaymentGatewayRegistry::newGatewayInstance().
            $this->set_order_capture($order_id, 'KlarnaPay', $this->type);
        }

        return $processedPayment;
    }

    /**
     * Process capture (Pay action for fulfillment)
     *
     * @param  int  $order_id
     * @return array|false
     */
    public function process_capture($order_id)
    {
        $dataRequestKey = OrderMeta::get($order_id, KlarnaProcessor::DATA_REQUEST_META_KEY);

        if (! is_string($dataRequestKey) || strlen($dataRequestKey) === 0) {
            return $this->create_capture_error(__('Cannot capture: Klarna Data Request key not found.', 'wc-buckaroo-bpe-gateway'));
        }

        return parent::process_capture($order_id);
    }

    public function capture(
        WC_Order $order,
        $amount,
        CaptureAllocation $allocation,
        ?BuckarooClient $buckarooClient = null,
        ?int $attemptNumber = null
    ): CaptureResult {
        return $this->executeCapture($order, $amount, $allocation, $buckarooClient, $attemptNumber);
    }

    protected function executeCapture(
        WC_Order $order,
        $amount,
        CaptureAllocation $allocation,
        ?BuckarooClient $buckarooClient = null,
        ?int $attemptNumber = null
    ): CaptureResult {
        $result = (new KlarnaCaptureAction(
            $this->newPaymentProcessorInstance($order),
            $order,
            $amount,
            $allocation,
            $buckarooClient,
            $attemptNumber
        ))->process();

        if ($result->getStatus() === CaptureResult::UNKNOWN) {
            KlarnaFulfillmentActions::scheduleStatusCheck($order);
        }

        return $result;
    }

    /**
     * Cancel the Klarna reservation for an order
     *
     * @param  WC_Order  $order
     * @return void
     */
    public function cancel_reservation(WC_Order $order)
    {
        $response = $this->sendCancelReservation($order);

        if ($response === null) {
            return $this->create_capture_error(__('Cannot cancel the reservation: Klarna Data Request key not found.', 'wc-buckaroo-bpe-gateway'));
        }

        (new CancelReservationAction())->handle($response, $order);
    }

    /**
     * Release the Klarna reservation without changing the order status.
     *
     * @return bool Whether Buckaroo confirmed the release.
     */
    public function release_reservation(WC_Order $order, ?BuckarooClient $buckarooClient = null): bool
    {
        $response = $this->sendCancelReservation($order, $buckarooClient);

        return $response !== null && $response->isSuccess();
    }

    /**
     * @return TransactionResponse|null Null when the order has no Data Request key.
     */
    private function sendCancelReservation(WC_Order $order, ?BuckarooClient $buckarooClient = null): ?TransactionResponse
    {
        $dataRequestKey = OrderMeta::get($order, KlarnaProcessor::DATA_REQUEST_META_KEY);

        if (! is_string($dataRequestKey) || strlen($dataRequestKey) === 0) {
            return null;
        }

        $processor = $this->newPaymentProcessorInstance($order);
        $payment = $buckarooClient ?? new BuckarooClient($this->getMode());

        $response = $payment->method($this->getServiceCode($processor))->cancelReserve(
            array_merge(
                $processor->getBody(),
                // Klarna's `klarna` service references the original reserve via
                // a service-level `DataRequestKey` parameter (the SDK's `Pay`
                // model exposes it as `dataRequestKey`).
                ['dataRequestKey' => $dataRequestKey]
            )
        );

        // The reservation is no longer open: stop capture, release and the order actions
        // from acting on it again (cancelling the order would otherwise release it twice).
        if ($response->isSuccess()) {
            $order->delete_meta_data('buckaroo_is_reserved');
            $order->save_meta_data();
        }

        return $response;
    }

    /**
     * Extend the Klarna reservation for an order
     *
     * @param  WC_Order  $order
     * @return void
     */
    public function extend_reservation(WC_Order $order)
    {
        $processor = $this->newPaymentProcessorInstance($order);
        $payment = new BuckarooClient($this->getMode());

        $dataRequestKey = OrderMeta::get($order, KlarnaProcessor::DATA_REQUEST_META_KEY);

        if (! is_string($dataRequestKey) || strlen($dataRequestKey) === 0) {
            return $this->create_capture_error(__('Cannot extend the reservation: Klarna Data Request key not found.', 'wc-buckaroo-bpe-gateway'));
        }

        (new ExtendReservationAction())->handle(
            $payment->method($this->getServiceCode($processor))->extendReservation(
                array_merge(
                    $processor->getBody(),
                    // Klarna's `klarna` service references the original reserve via
                    // a service-level `DataRequestKey` parameter (the SDK's `Pay`
                    // model exposes it as `dataRequestKey`).
                    ['dataRequestKey' => $dataRequestKey]
                )
            ),
            $order
        );
    }
}
