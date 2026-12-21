<?php

namespace Buckaroo\Woocommerce\Gateways\Klarna;

use Buckaroo\Woocommerce\Order\CaptureAllocation;
use Buckaroo\Woocommerce\Order\CaptureRecorder;
use Buckaroo\Woocommerce\Order\OrderDetails;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\PaymentProcessors\Actions\CaptureResult;
use Buckaroo\Woocommerce\ResponseParser\ResponseParser;
use Buckaroo\Woocommerce\Services\Helper;
use Buckaroo\Woocommerce\Services\NamedLock;
use RuntimeException;
use WC_Order;

class KlarnaPushProcessor
{
    private const PAY_TRANSACTION_TYPE = 'C339';

    private const SETTLEMENT_LOCK_WAIT_SECONDS = 5;

    /** Written only by the reservation push; the browser return never sets it. */
    public const RESERVATION_PUSH_META_KEY = '_buckaroo_klarna_reservation_push';

    public static function handle($handled, WC_Order $order, ResponseParser $responseParser): bool
    {
        if ($handled) {
            return true;
        }

        if (self::reconcileCapture($order, $responseParser)) {
            return true;
        }

        if (
            $order->get_payment_method() !== 'buckaroo_klarnapay' ||
            strcasecmp((string) $responseParser->getActionCode(), 'CancelReservation') !== 0
        ) {
            return false;
        }

        if ($responseParser->isSuccess()) {
            // The reservation is closed: cancelling the order must not release it again.
            $order->delete_meta_data('buckaroo_is_reserved');
            $order->save_meta_data();
            $order->add_order_note(
                __('Klarna reservation cancellation confirmed (push received).', 'wc-buckaroo-bpe-gateway')
            );
        } else {
            $order->add_order_note(
                sprintf(
                    /* translators: %s: Status message from Buckaroo. */
                    __('Klarna reservation cancellation push reported a failure: %s', 'wc-buckaroo-bpe-gateway'),
                    $responseParser->getSubCodeMessage() ?: ''
                )
            );
        }
        OrderMeta::add($order, '_pushallowed', 'ok', true);

        return true;
    }

    /**
     * A reservation completes the order only when it covers the order total. A reservation
     * push without an amount (or a zero amount) covers the order total.
     */
    private static function coversOrderTotal(WC_Order $order, ResponseParser $responseParser): bool
    {
        $amount = $responseParser->getAmount();
        if ($amount === null || $amount <= 0) {
            return true;
        }

        return Helper::roundAmount($amount) >= Helper::roundAmount($order->get_total('edit'));
    }

    /**
     * Leave the order unpaid when the reservation is lower than the order total.
     *
     * @return array
     */
    private static function partialReservation(WC_Order $order, ResponseParser $responseParser): array
    {
        $order->add_order_note(
            sprintf(
                /* translators: 1: Reserved amount, 2: Order total. */
                __('Klarna reserved %1$s, which is lower than the order total of %2$s. The order status was not changed.', 'wc-buckaroo-bpe-gateway'),
                wc_price((float) $responseParser->getAmount()),
                wc_price((float) $order->get_total('edit'))
            )
        );

        return [
            'transaction' => $responseParser->getDataRequest(),
            'completed_order' => false,
        ];
    }

    public static function handleReservation($context, WC_Order $order, ResponseParser $responseParser)
    {
        if ($context !== null || in_array($order->get_status(), ['cancelled', 'refunded'], true)) {
            return $context;
        }

        if ($responseParser->getServiceParameter('reservationNumber') !== null) {
            if (! self::coversOrderTotal($order, $responseParser)) {
                return self::partialReservation($order, $responseParser);
            }

            $order->payment_complete($responseParser->getTransactionKey());
            $order->add_order_note(__('Payment successfully reserved.', 'wc-buckaroo-bpe-gateway'));
            $order->add_meta_data('buckaroo_is_reserved', 'yes', true);
            $order->save_meta_data();

            return [
                'transaction' => $responseParser->getDataRequest(),
                'completed_order' => false,
            ];
        }

        // Any other push (e.g. a capture) settles the order through the generic push path.
        if ($order->get_payment_method() !== 'buckaroo_klarnapay' || ! self::isReservationPush($responseParser)) {
            return null;
        }

        // The generic push path never completes a reservation; this handler does it once.
        $context = [
            'transaction' => $responseParser->getDataRequest(),
            'completed_order' => false,
        ];

        if (self::isReservationPushHandled($order)) {
            return $context;
        }

        if (! self::coversOrderTotal($order, $responseParser)) {
            return self::partialReservation($order, $responseParser);
        }

        $order->set_transaction_id($responseParser->getTransactionKey());
        $order->add_meta_data('buckaroo_is_reserved', 'yes', true);
        $order->update_meta_data(self::RESERVATION_PUSH_META_KEY, 'yes');
        $order->update_meta_data('_wc_order_authorized', 'yes');
        // A reservation push can carry a zero amount; the reservation covers the order total then.
        $reservedAmount = $responseParser->getAmount();
        if ($reservedAmount === null || $reservedAmount <= 0) {
            $reservedAmount = (float) $order->get_total('edit');
        }
        $order->update_meta_data(
            KlarnaProcessor::RESERVED_AMOUNT_META_KEY,
            number_format($reservedAmount, 2, '.', '')
        );

        $dataRequestKey = $responseParser->getDataRequest();
        if (is_string($dataRequestKey) && strlen($dataRequestKey) > 0) {
            $order->update_meta_data(KlarnaProcessor::DATA_REQUEST_META_KEY, $dataRequestKey);
        }

        // An order that needs no processing (digital only) is completed by payment_complete()
        // and is captured right away, also when automatic capture is off.
        $captureOnPayment = ! $order->needs_processing();
        if ($captureOnPayment) {
            $order->update_meta_data(KlarnaFulfillmentActions::CAPTURE_ON_PAYMENT_META_KEY, 'yes');
        }

        // Persist the reservation before the status change, so status hooks (e.g. capture
        // on completed) already see the order as reserved.
        $order->save();
        $order->payment_complete($responseParser->getTransactionKey());

        if ($captureOnPayment && $order->get_status() !== 'completed') {
            $captureOnPayment = false;
            $order->delete_meta_data(KlarnaFulfillmentActions::CAPTURE_ON_PAYMENT_META_KEY);
            $order->save();
        }

        $order->add_order_note(self::authorizedNote($captureOnPayment, $order));

        return $context;
    }

    private static function authorizedNote(bool $captureOnPayment, WC_Order $order): string
    {
        if ($captureOnPayment && KlarnaCaptureAttempt::all($order) !== []) {
            return __('Klarna payment authorized. The order contains only digital products, so it was completed and the payment is being captured now.', 'wc-buckaroo-bpe-gateway');
        }

        if ($captureOnPayment) {
            return __('Klarna payment authorized. The order contains only digital products and was completed, but the payment could not be captured automatically. Check the order notes and capture it from this order.', 'wc-buckaroo-bpe-gateway');
        }

        if (KlarnaPayGateway::isAutomaticCaptureEnabled()) {
            return __('Klarna payment authorized but not captured yet. Set the order to Completed after shipping to capture the payment.', 'wc-buckaroo-bpe-gateway');
        }

        return __('Klarna payment authorized but not captured yet. Automatic capture is off: capture the payment from this order after shipping.', 'wc-buckaroo-bpe-gateway');
    }

    /**
     * A Klarna reservation is a data request; a capture (Pay/Capture) is not a reservation.
     */
    private static function isReservationPush(ResponseParser $responseParser): bool
    {
        if (self::isPay($responseParser) || strcasecmp((string) $responseParser->getActionCode(), 'Capture') === 0) {
            return false;
        }

        $dataRequestKey = $responseParser->getDataRequest();

        return is_string($dataRequestKey) && strlen($dataRequestKey) > 0;
    }

    /**
     * Orders reserved before the push marker existed are recognised by the reserved
     * flag on an order that has left the unpaid statuses, which only the reservation
     * push moves it out of.
     */
    private static function isReservationPushHandled(WC_Order $order): bool
    {
        if ($order->get_meta(self::RESERVATION_PUSH_META_KEY) === 'yes') {
            return true;
        }

        return $order->get_meta('buckaroo_is_reserved') === 'yes' &&
            ! in_array($order->get_status(), ['pending', 'failed'], true);
    }

    public static function reconcileCapture(WC_Order $order, ResponseParser $responseParser): bool
    {
        if (
            $order->get_payment_method() !== 'buckaroo_klarnapay' ||
            ! self::isPay($responseParser) ||
            strcasecmp((string) $responseParser->getPaymentMethod(), 'klarna') !== 0 ||
            strcasecmp((string) $responseParser->getCurrency(), $order->get_currency()) !== 0
        ) {
            return false;
        }

        $transactionKey = (string) $responseParser->getTransactionKey();
        $attempt = self::findCaptureAttempt($order, $responseParser, $transactionKey);
        if ($attempt === null) {
            return self::recordExternalCapture($order, $responseParser, $transactionKey);
        }

        $attemptNumber = (int) $attempt['attempt_number'];
        if (
            $attempt['state'] === CaptureResult::SUCCEEDED &&
            ! CaptureResult::isSuccessStatusCode($responseParser->getStatusCode())
        ) {
            return true;
        }

        if (
            $responseParser->isPendingProcessing() ||
            CaptureResult::isPendingStatusCode($responseParser->getStatusCode())
        ) {
            KlarnaCaptureAttempt::updateUnlessSucceeded(
                $order,
                $attemptNumber,
                [
                    'state' => CaptureResult::PENDING,
                    'transaction_key' => $transactionKey ?: null,
                ]
            );

            return true;
        }

        if (CaptureResult::isSuccessStatusCode($responseParser->getStatusCode())) {
            return self::reconcileSuccessfulCapture($order, $responseParser, $attempt, $transactionKey);
        }

        $failedAttempt = KlarnaCaptureAttempt::updateUnlessSucceeded(
            $order,
            $attemptNumber,
            [
                'state' => CaptureResult::FAILED,
                'transaction_key' => $transactionKey ?: null,
                'last_error' => sanitize_text_field(
                    $responseParser->getSubCodeMessage() ?: __('Capture failed', 'wc-buckaroo-bpe-gateway')
                ),
            ]
        );
        if ($failedAttempt !== null) {
            KlarnaCaptureAttempt::recordAttention($order, $failedAttempt);
        }

        return true;
    }

    private static function isPay(ResponseParser $responseParser): bool
    {
        $action = $responseParser->getActionCode();
        if (is_string($action) && trim($action) !== '') {
            return strcasecmp($action, 'Pay') === 0;
        }

        return strcasecmp(
            (string) $responseParser->getTransactionType(),
            self::PAY_TRANSACTION_TYPE
        ) === 0;
    }

    private static function reconcileSuccessfulCapture(
        WC_Order $order,
        ResponseParser $responseParser,
        array $attempt,
        string $transactionKey
    ): bool {
        $attemptNumber = (int) $attempt['attempt_number'];
        $preparedAttempt = KlarnaCaptureAttempt::updateUnlessSucceeded(
            $order,
            $attemptNumber,
            [
                'state' => KlarnaCaptureAttempt::IN_PROGRESS,
                'transaction_key' => $transactionKey,
            ]
        );
        if ($preparedAttempt === null) {
            throw new RuntimeException(
                esc_html__('The successful Klarna capture could not be saved to the order. Check the capture in Buckaroo Plaza.', 'wc-buckaroo-bpe-gateway')
            );
        }
        $attempt = $preparedAttempt;
        $storedAllocation = $attempt['allocation'];
        $allocation = CaptureAllocation::fromArrays(
            $storedAllocation['line_item_qtys'],
            $storedAllocation['line_item_totals'],
            $storedAllocation['line_item_tax_totals']
        );
        $amount = (float) $attempt['amount'];
        $gateway = new KlarnaPayGateway();
        $products = (new KlarnaOrderArticles(new OrderDetails($order), $gateway))
            ->get_products_for_capture($allocation, $amount);

        $captureResult = CaptureRecorder::record(
            $order,
            $amount,
            $attempt['currency'],
            $allocation,
            $transactionKey,
            $responseParser->get(),
            $products
        );
        if (! $captureResult->isSuccess()) {
            $recordingAttempt = KlarnaCaptureAttempt::updateUnlessSucceeded(
                $order,
                (int) $attempt['attempt_number'],
                [
                    'state' => $captureResult->getStatus(),
                    'transaction_key' => $transactionKey,
                    'last_error' => sanitize_text_field($captureResult->getMessage()),
                ]
            );
            if ($recordingAttempt === null) {
                throw new RuntimeException(
                    esc_html__('The Klarna capture could not be recorded and could not be saved for a later retry.', 'wc-buckaroo-bpe-gateway')
                );
            }
            KlarnaCaptureAttempt::recordAttention($order, $recordingAttempt);
            KlarnaFulfillmentActions::scheduleStatusCheck($order, $recordingAttempt);

            return true;
        }

        // The capture response may have recorded this key first; the order was updated then (BTI-2133).
        if (! $captureResult->wasAlreadyRecorded()) {
            KlarnaFulfillmentActions::updateOrderAfterCapture($order, $transactionKey);
        }

        $updatedAttempt = KlarnaCaptureAttempt::updateUnlessSucceeded(
            $order,
            $attemptNumber,
            [
                'state' => CaptureResult::SUCCEEDED,
                'transaction_key' => $transactionKey,
                'last_error' => '',
            ]
        );
        if ($updatedAttempt === null) {
            throw new RuntimeException(
                esc_html__('The successful Klarna capture could not be saved to the capture history.', 'wc-buckaroo-bpe-gateway')
            );
        }
        $order->save();
        self::updateSettlementMeta($order, $responseParser, $amount);
        OrderMeta::add($order, '_payment_method_transaction', 'klarna', true);
        OrderMeta::add($order, '_pushallowed', 'ok', true);
        KlarnaCaptureAttempt::clearAttention($order);

        return true;
    }

    /**
     * A capture made outside the plugin (e.g. in Buckaroo Plaza) has no attempt in the
     * ledger. Record it against the remaining order items, so the captured amount and
     * the order status follow, instead of leaving it to the generic push handling.
     * While a plugin capture is still unresolved, or when the amount exceeds what is
     * left to capture, the push may belong to that capture, so it is not recorded.
     */
    private static function recordExternalCapture(
        WC_Order $order,
        ResponseParser $responseParser,
        string $transactionKey
    ): bool {
        $amount = $responseParser->getAmount();
        if (
            $transactionKey === '' ||
            $amount === null ||
            $amount <= 0 ||
            ! CaptureResult::isSuccessStatusCode($responseParser->getStatusCode()) ||
            $order->get_meta('buckaroo_is_reserved') !== 'yes'
        ) {
            return false;
        }

        if (OrderMeta::get($order, '_capturebuckaroo' . $transactionKey)) {
            return true;
        }

        $unresolvedStates = [KlarnaCaptureAttempt::IN_PROGRESS, CaptureResult::PENDING, CaptureResult::UNKNOWN];
        foreach (KlarnaCaptureAttempt::all($order) as $attempt) {
            if (in_array($attempt['state'] ?? '', $unresolvedStates, true)) {
                return false;
            }
        }

        $capturedAmount = (float) OrderMeta::get($order, '_wc_order_amount_captured');
        $reservedAmount = KlarnaProcessor::getReservedAmount($order) ?? (float) $order->get_total('edit');
        $allocation = CaptureAllocation::remainingForOrder(
            $order,
            min($reservedAmount, $capturedAmount + $amount)
        );
        if ($allocation->getAmount() - $amount <= -0.01) {
            return false;
        }
        $products = (new KlarnaOrderArticles(new OrderDetails($order), new KlarnaPayGateway()))
            ->get_products_for_capture($allocation, $amount);

        $captureResult = CaptureRecorder::record(
            $order,
            $amount,
            $order->get_currency(),
            $allocation,
            $transactionKey,
            $responseParser->get(),
            $products
        );
        if (! $captureResult->isSuccess()) {
            throw new RuntimeException(
                esc_html__('Klarna capture made in Buckaroo Plaza could not be recorded locally.', 'wc-buckaroo-bpe-gateway')
            );
        }

        if (! $captureResult->wasAlreadyRecorded()) {
            KlarnaFulfillmentActions::updateOrderAfterCapture($order, $transactionKey);
        }
        $order->save();
        self::updateSettlementMeta($order, $responseParser, $amount);
        OrderMeta::add($order, '_payment_method_transaction', 'klarna', true);
        OrderMeta::add($order, '_pushallowed', 'ok', true);

        return true;
    }

    private static function findCaptureAttempt(
        WC_Order $order,
        ResponseParser $responseParser,
        string $transactionKey
    ): ?array {
        $attempts = array_reverse(KlarnaCaptureAttempt::all($order));
        foreach ($attempts as $attempt) {
            if ($transactionKey !== '' && ($attempt['transaction_key'] ?? null) === $transactionKey) {
                return $attempt;
            }
        }

        if ($transactionKey === '' || $responseParser->getAmount() === null) {
            return null;
        }

        $activeMatches = [];
        $failedMatches = [];
        foreach ($attempts as $attempt) {
            if (
                ! in_array(
                    $attempt['state'],
                    [
                        KlarnaCaptureAttempt::IN_PROGRESS,
                        CaptureResult::PENDING,
                        CaptureResult::UNKNOWN,
                        CaptureResult::FAILED,
                    ],
                    true
                ) ||
                ! empty($attempt['transaction_key']) ||
                strcasecmp((string) ($attempt['currency'] ?? ''), (string) $responseParser->getCurrency()) !== 0
            ) {
                continue;
            }

            if (abs((float) $attempt['amount'] - $responseParser->getAmount()) < 0.01) {
                if ($attempt['state'] === CaptureResult::FAILED) {
                    $failedMatches[] = $attempt;
                } else {
                    $activeMatches[] = $attempt;
                }
            }
        }

        if (count($activeMatches) > 0) {
            return count($activeMatches) === 1 ? $activeMatches[0] : null;
        }

        return count($failedMatches) === 1 ? $failedMatches[0] : null;
    }

    private static function updateSettlementMeta(
        WC_Order $order,
        ResponseParser $responseParser,
        float $paidAmount
    ): void {
        $lockKey = 'order';
        if (! NamedLock::acquire('settlement', $order, $lockKey, self::SETTLEMENT_LOCK_WAIT_SECONDS)) {
            throw new RuntimeException(
                esc_html__('Could not save the Klarna capture to the order.', 'wc-buckaroo-bpe-gateway')
            );
        }

        try {
            $order->read_meta_data(true);
            $transactionKey = $responseParser->getRelatedTransactionPartialPayment()
                ?? $responseParser->getTransactionKey();
            $settlements = OrderMeta::get($order, 'buckaroo_settlement');
            if (! is_array($settlements)) {
                $settlements = [];
            }

            $settlements[$transactionKey] = $paidAmount;
            OrderMeta::update($order, 'buckaroo_settlement', $settlements);
        } finally {
            NamedLock::release('settlement', $order, $lockKey);
        }
    }
}
