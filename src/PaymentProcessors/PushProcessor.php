<?php

namespace Buckaroo\Woocommerce\PaymentProcessors;

use Buckaroo\Woocommerce\Constraints\BuckarooTransactionStatus;
use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressUpdateOrderAddresses;
use Buckaroo\Woocommerce\Gateways\Transfer\TransferResponse;
use Buckaroo\Woocommerce\Install\Migration\Versions\MigrateOrderMetaToHpos;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\PaymentProcessors\Actions\RefundAction;
use Buckaroo\Woocommerce\ResponseParser\ResponseParser;
use Buckaroo\Woocommerce\ResponseParser\ResponseRegistry;
use Buckaroo\Woocommerce\Services\BuckarooClient;
use Buckaroo\Woocommerce\Services\Helper;
use Buckaroo\Woocommerce\Services\Logger;
use Buckaroo\Woocommerce\Services\LoggerStorage;
use Buckaroo\Woocommerce\Services\NamedLock;
use BuckarooDeps\Buckaroo\Resources\Constants\ResponseStatus;
use WC_Data_Exception;
use WC_Order;

class PushProcessor
{
    /** Every writer of buckaroo_settlement takes this lock, so they are serialized. */
    public const SETTLEMENT_LOCK_PURPOSE = 'settlement';

    public const SETTLEMENT_LOCK_KEY = 'order';

    public const SETTLEMENT_LOCK_WAIT_SECONDS = 5;

    /** A push never changes the status of these orders. */
    private const LOCKED_STATUSES = ['cancelled', 'refunded'];

    /**
     * @param $order_id
     * @param WC_Order $order
     * @param ResponseParser $responseParser
     * @return array|void
     * @throws WC_Data_Exception
     */
    protected function onSuccess($order_id, $order, ResponseParser $responseParser)
    {
        if (! NamedLock::acquire(self::SETTLEMENT_LOCK_PURPOSE, $order, self::SETTLEMENT_LOCK_KEY, self::SETTLEMENT_LOCK_WAIT_SECONDS)) {
            throw PushNotProcessedException::tryLater(
                esc_html__('Buckaroo push could not be processed because the order is locked.', 'wc-buckaroo-bpe-gateway')
            );
        }

        try {
            $order->read_meta_data(true);

            return $this->processSuccess($order_id, $order, $responseParser);
        } finally {
            NamedLock::release(self::SETTLEMENT_LOCK_PURPOSE, $order, self::SETTLEMENT_LOCK_KEY);
        }
    }

    /**
     * @param $order_id
     * @param WC_Order $order
     * @param ResponseParser $responseParser
     * @return array|void
     * @throws WC_Data_Exception
     */
    protected function processSuccess($order_id, $order, ResponseParser $responseParser)
    {
        global $woocommerce, $wpdb;

        if (! session_id()) {
            @session_start();
        }

        // Logger
        if (in_array($order->get_status(), ['completed', 'processing'])) {
            Logger::log(
                'Push message. Order already in final state or have the same status as response. Order status: ' . $order->get_status()
            );

            switch ($responseParser->get('coreStatus')) {
                case 'completed':
                    return [
                        'result' => 'success',
                        'redirect' => $order->get_checkout_order_received_url(),
                    ];
                default:
                    return;
            }
        } else {
            switch ($responseParser->get('coreStatus')) {
                case 'completed':
                    $orderAmount = Helper::roundAmount($order->get_total());
                    $paidAmount = Helper::roundAmount($responseParser->getAmount());
                    $settlementState = $this->calculateSettlementState($order, $responseParser, $paidAmount);
                    $totalPaid = $settlementState['totalPaid'];

                    if (! $settlementState['isNewPayment']) {
                        Logger::log(
                            'Push message. Payment ' . $this->getTransactionKey($responseParser) . ' was already recorded. Order status not changed: ' . $order->get_status()
                        );

                        return;
                    }

                    if (in_array($order->get_status(), self::LOCKED_STATUSES, true)) {
                        Logger::log('Push message. Payment received for order in status ' . $order->get_status() . '. Order status not changed.');

                        $this->updateSettlementMeta($order, $responseParser, $paidAmount);
                        if ($paidAmount > 0) {
                            $order->add_order_note(
                                sprintf(
                                    /* translators: 1: Paid amount, 2: Order status. */
                                    __('Received a Buckaroo payment push of %1$s for an order with status %2$s. The order status was not changed.', 'wc-buckaroo-bpe-gateway'),
                                    wc_price($paidAmount),
                                    wc_get_order_status_name($order->get_status())
                                )
                            );
                        }

                        return;
                    }

                    $completedOrder = true;
                    $transaction = $this->getTransactionKey($responseParser);
                    $payment_methodname = $responseParser->getPaymentMethod();

                    $reservationContext = apply_filters(
                        'buckaroo_push_reservation',
                        null,
                        $order,
                        $responseParser
                    );
                    if (is_array($reservationContext)) {
                        $transaction = $reservationContext['transaction'];
                        $completedOrder = $reservationContext['completed_order'];
                    }

                    if ($responseParser->getRelatedTransactionPartialPayment() !== null) {
                        $payment_methodname = 'grouptransaction';
                    }

                    if ((int) $order_id > 0) {
                        $row = $wpdb->get_row(
                            "SELECT wc_orderid FROM {$wpdb->prefix}woocommerce_buckaroo_transactions WHERE wc_orderid = " . intval($order_id)
                        );
                        if (empty($row->wc_orderid)) {
                            $wpdb->query(
                                $wpdb->prepare(
                                    "INSERT INTO {$wpdb->prefix}woocommerce_buckaroo_transactions VALUES (%d, %s)",
                                    intval($order_id),
                                    $transaction
                                )
                            );
                        }
                    }

                    // Order is completely paid
                    if ($totalPaid >= $orderAmount && $completedOrder) {
                        $order->payment_complete($transaction);
                    }

                    $message = sprintf(
                        /* translators: 1: Paid amount, 2: Total amount paid, 3: Order total, 4: Open amount. Keep the <br> line breaks. */
                        __('Received a Buckaroo payment push.<br>Paid amount: %1$s<br>Total amount paid (incl. previous payments): %2$s<br>Order total: %3$s<br>Open amount: %4$s', 'wc-buckaroo-bpe-gateway'),
                        wc_price($paidAmount),
                        wc_price($totalPaid),
                        wc_price($orderAmount),
                        wc_price($orderAmount - $totalPaid)
                    );

                    if ($paidAmount > 0) {
                        $order->add_order_note($message);
                    }

                    OrderMeta::add($order, '_payment_method_transaction', $payment_methodname, true);
                    $this->updateSettlementMeta($order, $responseParser, $paidAmount);
                    OrderMeta::add($order, '_pushallowed', 'ok', true);

                    break;
                default:
                    if (in_array($order->get_status(), self::LOCKED_STATUSES, true)) {
                        Logger::log('Push message. Pending push for order in status ' . $order->get_status() . '. Order status not changed.');

                        return;
                    }

                    if (self::isStaleReply($order, $responseParser)) {
                        Logger::log('Push message. Pending push for transaction ' . $responseParser->getTransactionKey() . ' is not the order\'s current transaction. Order status not changed.');

                        return;
                    }

                    Logger::log('Update status 1. Order status: on-hold');
                    $order->set_transaction_id($responseParser->getTransactionKey());
                    $order->update_status('on-hold', $responseParser->getSubCodeMessage());
                    // Reduce stock levels
                    break;
            }

            // Remove cart
            $woocommerce->cart->empty_cart();

            if ($val = $responseParser->get('ConsumerMessage.HtmlText')) {
                $_SESSION['buckaroo_response'] = $val;
            }

            // Return thank you page redirect
            return [
                'result' => 'success',
                'redirect' => $order->get_checkout_order_received_url(),
            ];
        }
    }

    /**
     * Mark the order failed for a failed or cancelled payment push. Runs under
     * the settlement lock, so it cannot overwrite a success push processed at
     * the same time, and ignores a reply for another transaction than the
     * order's current one. A failed order can still be retried by the customer.
     */
    protected function onFailure(WC_Order $order, ResponseParser $responseParser): void
    {
        if (! NamedLock::acquire(self::SETTLEMENT_LOCK_PURPOSE, $order, self::SETTLEMENT_LOCK_KEY, self::SETTLEMENT_LOCK_WAIT_SECONDS)) {
            throw PushNotProcessedException::tryLater(
                esc_html__('Buckaroo push could not be processed because the order is locked.', 'wc-buckaroo-bpe-gateway')
            );
        }

        try {
            $current = wc_get_order($order->get_id());
            if (! $current instanceof WC_Order) {
                return;
            }

            if (in_array($current->get_status(), ['completed', 'processing', 'cancelled', 'refunded', 'failed'], true) || $this->isOrderFullyPaid($current)) {
                Logger::log(
                    $this->isOrderFullyPaid($current)
                        ? 'Push message. Order was previously fully paid - status cannot be changed to failed.'
                        : 'Push message. Order status cannot be changed.'
                );

                return;
            }

            if (self::isStaleReply($current, $responseParser)) {
                Logger::log('Push message. Failure push for transaction ' . $responseParser->getTransactionKey() . ' is not the order\'s current transaction. Order status not changed.');

                return;
            }

            Logger::log('Update status 2. Order status: failed');
            $current->update_status('failed', $responseParser->getSubCodeMessage());
        } finally {
            NamedLock::release(self::SETTLEMENT_LOCK_PURPOSE, $order, self::SETTLEMENT_LOCK_KEY);
        }
    }

    /**
     * Whether Buckaroo reports a paid reply the same way, as a PushStatusConfirmation result.
     */
    protected function confirmationByBuckaroo(BuckarooClient $buckarooClient, ResponseParser $responseParser): string
    {
        return PushStatusConfirmation::check($buckarooClient, $responseParser);
    }

    /**
     * Why a validly signed reply must not be applied to this order, or null.
     * A reply in another currency than the order is never applied, a paid
     * reply must name its currency, and a
     * test-mode reply is applied only to an order placed in test mode or
     * paid through a gateway in test mode: test and live share one secret.
     */
    public static function replyMismatch(WC_Order $order, ResponseParser $responseParser): ?string
    {
        $currency = strtoupper(trim((string) $responseParser->getCurrency()));
        if ($currency === '' && $responseParser->isSuccess() && (float) $responseParser->getAmount() > 0) {
            return 'currency';
        }

        if ($currency !== '' && $currency !== strtoupper((string) $order->get_currency())) {
            return 'currency';
        }

        if ($responseParser->isTest() && ! self::orderAcceptsTestReplies($order)) {
            return 'mode';
        }

        return null;
    }

    private static function orderAcceptsTestReplies(WC_Order $order): bool
    {
        if ((string) OrderMeta::get($order, '_buckaroo_order_in_test_mode') === '1') {
            return true;
        }

        $gateways = WC()->payment_gateways() ? WC()->payment_gateways()->payment_gateways() : [];
        $gateway = $gateways[$order->get_payment_method()] ?? null;

        return $gateway instanceof AbstractPaymentGateway && strtolower((string) $gateway->getMode()) === 'test';
    }

    /**
     * A reply for another transaction than the one the order last started,
     * e.g. a replayed reply of an earlier attempt. It must not move the order
     * to on-hold or failed. Pay-per-email orders are paid with a transaction
     * other than the invitation, so they are not compared.
     */
    public static function isStaleReply(WC_Order $order, ResponseParser $responseParser): bool
    {
        $current = (string) $order->get_transaction_id('edit');
        $replyKey = (string) $responseParser->getTransactionKey();

        return $current !== '' &&
            $replyKey !== '' &&
            $current !== $replyKey &&
            strtolower($order->get_payment_method()) !== 'buckaroo_payperemail';
    }

    protected function getTransactionKey(ResponseParser $responseParser)
    {
        return $responseParser->getRelatedTransactionPartialPayment() !== null ?
            $responseParser->getRelatedTransactionPartialPayment() :
            $responseParser->getTransactionKey();
    }

    protected function parsePPENewTransactionId($transactions)
    {
        return ! empty($transactions) ? explode(',', $transactions) : '';
    }

    protected function calculateSettlementState($order, ResponseParser $responseParser, $paidAmount)
    {
        $currentKey = $this->getTransactionKey($responseParser);
        $settlements = OrderMeta::get($order, 'buckaroo_settlement');
        if (!is_array($settlements)) {
            $settlements = [];
        }

        $alreadyPaidSettlements = (float) array_sum($settlements);
        $isNewPayment = !isset($settlements[$currentKey]);

        return [
            'totalPaid' => $alreadyPaidSettlements + ($isNewPayment ? (float) $paidAmount : 0.0),
            'isNewPayment' => $isNewPayment,
        ];
    }

    protected function updateSettlementMeta($order, ResponseParser $responseParser, $paidAmount)
    {
        $currentKey = $this->getTransactionKey($responseParser);
        $settlements = OrderMeta::get($order, 'buckaroo_settlement');
        if (!is_array($settlements)) {
            $settlements = [];
        }

        $settlements[$currentKey] = (float) $paidAmount;

        OrderMeta::update($order, 'buckaroo_settlement', $settlements);
    }

    protected function isOrderFullyPaid($order)
    {
        return !empty($order->get_date_paid());
    }

    protected function metaUpdate($order_id, $order, ResponseParser $responseParser)
    {
        if (strtolower($order->get_payment_method()) === 'buckaroo_payperemail') {
            $transactionsArray = $this->parsePPENewTransactionId($responseParser->getTransactionKey());
            if (! empty($transactionsArray) && $responseParser->getStatusCode() == ResponseStatus::BUCKAROO_STATUSCODE_SUCCESS) {
                $creditcardProvider = Helper::checkCreditCardProvider($responseParser->getPaymentMethod());
                $order->update_meta_data('_transaction_id', $transactionsArray[count($transactionsArray) - 1]);

                if ($creditcardProvider) {
                    $order->set_payment_method('buckaroo_creditcard');
                    $order->set_payment_method_title(__('Credit and debit card', 'wc-buckaroo-bpe-gateway'));
                    $order->update_meta_data('_payment_method_transaction', $responseParser->getPaymentMethod());
                    $order->update_meta_data('_wc_order_payment_issuer', $responseParser->getPaymentMethod());
                } else {
                    $order->set_payment_method('buckaroo_' . strtolower($responseParser->getPaymentMethod()));
                    $order->set_payment_method_title(
                        'PayPerEmail' . ($responseParser->getPaymentMethod() !== 'payperemail' ? ' + ' . $responseParser->getPaymentMethod() : '')
                    );
                    $order->update_meta_data('_payment_method_transaction', $responseParser->getPaymentMethod());
                }

                $order->save();
            }
        } elseif (strtolower($order->get_payment_method()) === 'buckaroo_sepadirectdebit' && $responseParser->getPaymentMethod() === 'payperemail') {
            return false;
        }

        return true;
    }

    public function handle()
    {
        global $wp;

        if (! session_id()) {
            @session_start();
        }
        $_SESSION['buckaroo_response'] = '';
        Logger::log('Return start / fn_buckaroo_process_response_push');

        $original_precision = ini_get('serialize_precision');

        // The SDK re-encodes the push data; floats must keep their exact value.
        if ($original_precision != -1) {
            ini_set('serialize_precision', -1); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- no WordPress API for this setting
        }

        $responseParser = ResponseRegistry::getResponseFromRequest();

        Logger::log(__METHOD__, LoggerStorage::request_context());
        Logger::log(__METHOD__, $responseParser);

        $order_id = $responseParser->getRealOrderId() ?: $responseParser->getOrderNumber() ?: $responseParser->getInvoice();

        Logger::log(__METHOD__ . '|5|', $order_id);

        if ((int) $order_id > 0) {
            $order = new WC_Order($order_id);
        } else {
            $order = new WC_Order($order_id);
        }

        // Get headers in a cross-server compatible way
        $headers = $this->getAllHeaders();

        // Support both original and normalized (lowercase) header keys for Authorization
        $authorizationHeader = $headers['Authorization'] ?? ($headers['authorization'] ?? '');

        $buckarooClient = new BuckarooClient($responseParser->isTest() ? 'test' : 'live');
        if (
            $buckarooClient->isReplyHandlerValid(
                $responseParser->get(null, null, false),
                $authorizationHeader,
                add_query_arg($wp->query_vars, home_url($wp->request ?: '/'))
            )
        ) {
            if ($original_precision != -1) {
                ini_set('serialize_precision', $original_precision); // phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- restores the setting changed above
            }

            if (! $responseParser->hasValidTransactionKeys()) {
                Logger::log('Push message. Reply ignored: a transaction key has an invalid format.');

                return;
            }

            // Check if redirect required
            $checkIfRedirectRequired = Helper::processCheckRedirectRequired($responseParser);
            if ($checkIfRedirectRequired) {
                return $checkIfRedirectRequired;
            }

            // Locks below are read from order meta; copy first so a replay is seen.
            MigrateOrderMetaToHpos::ensureOrderMigrated($order);
            $order->read_meta_data(true);

            $mismatch = self::replyMismatch($order, $responseParser);
            if ($mismatch !== null) {
                Logger::log('Push message. Reply ' . $responseParser->getTransactionKey() . ' ignored: ' . $mismatch . ' does not match the order.');
                $order->add_order_note(
                    $mismatch === 'currency'
                        ? sprintf(
                            /* translators: 1: Buckaroo transaction ID, 2: Currency of the push, 3: Currency of the order. */
                            __('Ignored a Buckaroo push for transaction %1$s in %2$s, because the order is in %3$s.', 'wc-buckaroo-bpe-gateway'),
                            esc_html((string) $responseParser->getTransactionKey()),
                            esc_html((string) $responseParser->getCurrency()),
                            esc_html($order->get_currency())
                        )
                        : sprintf(
                            /* translators: %s: Buckaroo transaction ID. */
                            __('Ignored a Buckaroo test-mode push for transaction %s, because the order was placed in live mode.', 'wc-buckaroo-bpe-gateway'),
                            esc_html((string) $responseParser->getTransactionKey())
                        )
                );

                return;
            }

            $confirmation = $this->confirmationByBuckaroo($buckarooClient, $responseParser);
            if ($confirmation !== PushStatusConfirmation::CONFIRMED) {
                Logger::log('Push message. Reply ' . $responseParser->getTransactionKey() . ' was not confirmed by Buckaroo: ' . $confirmation . '.');
                if ($confirmation === PushStatusConfirmation::LOOKUP_FAILED) {
                    throw PushNotProcessedException::tryLater(esc_html__('Buckaroo push could not be confirmed.', 'wc-buckaroo-bpe-gateway'));
                }

                throw PushNotProcessedException::notConfirmed(esc_html__('Buckaroo push could not be confirmed.', 'wc-buckaroo-bpe-gateway'));
            }

            if ($responseParser->getPaymentMethod() == 'paypal') {
                (new PaypalExpressUpdateOrderAddresses($order, $responseParser))->update();
            }

            (new TransferResponse($responseParser))->storeBankDetails($order);

            $giftCardPartialPayment = ($responseParser->isAwaitingConsumer() && $responseParser->getTransactionType() == 'I150');

            if ($responseParser->getRelatedTransactionPartialPayment() !== null || $giftCardPartialPayment) {
                Logger::log('PUSH', 'Partial payment PUSH received ' . $responseParser->getStatusCode());
                exit();
            }

            if ($responseParser->getRefundParentKey() !== null) {
                RefundAction::initiateExternalServiceRefund($order_id, $responseParser);
            }

            if (apply_filters('buckaroo_push_handled', false, $order, $responseParser)) {
                return;
            }

            Logger::log('Order status: ' . $order->get_status());

            if ($responseParser->isOnHold() && ($order->get_payment_method() == 'buckaroo_paypal')) {
                $responseParser->set('coreStatus', BuckarooTransactionStatus::STATUS_CANCELLED);
            }

            Logger::log('Response order status: ' . $responseParser->get('coreStatus'));
            Logger::log('Status message: ' . $responseParser->getSubCodeMessage());

            if (! $this->metaUpdate($order_id, $order, $responseParser)) {
                return;
            }

            if ($responseParser->isSuccess()) {
                $this->onSuccess($order_id, $order, $responseParser);
            } else {
                if ($responseParser->get('coreStatus') == BuckarooTransactionStatus::STATUS_ON_HOLD && in_array($order->get_payment_method(), ['buckaroo_in3', 'buckaroo_zakelijkoprekening'], true)) {
                    return;
                }

                if (in_array($order->get_payment_method(), ['buckaroo_payperemail', 'buckaroo_transfer'])) {
                    Logger::log('Payperemail status check: ' . $responseParser->getStatusCode());
                    if (Helper::handleUnsuccessfulPayment($responseParser->getStatusCode())) {
                        return;
                    }
                }

                Logger::log('Payment request failed/canceled. Order status: ' . $order->get_status());

                $this->onFailure($order, $responseParser);

                if ($responseParser->get('coreStatus') == BuckarooTransactionStatus::STATUS_CANCELLED) {
                    Logger::log('Payment cancelled by customer - keeping status as failed to allow retry');
                    wc_add_notice(__('Payment canceled by customer.', 'wc-buckaroo-bpe-gateway'), 'error');
                } elseif ($responseParser->getPaymentMethod() == 'afterpaydigiaccept' && $responseParser->getStatusCode() == ResponseStatus::BUCKAROO_STATUSCODE_REJECTED) {
                    wc_add_notice($this->rivertyRejectedNotice(), 'error');
                } else {
                    wc_add_notice(
                        __(
                            'Payment unsuccessful. Please try again or choose another payment method.',
                            'wc-buckaroo-bpe-gateway'
                        ),
                        'error'
                    );
                }

                return;
            }
        } else {
            Logger::log('Response not valid!');
            Logger::log('Parse response:\n', $responseParser);

            if ($responseParser->getPaymentMethod() == 'afterpaydigiaccept' && $responseParser->getStatusCode() == ResponseStatus::BUCKAROO_STATUSCODE_REJECTED) {
                wc_add_notice($this->rivertyRejectedNotice(), 'error');
            } else {
                wc_add_notice(
                    __(
                        'Payment unsuccessful. Please try again or choose another payment method.',
                        'wc-buckaroo-bpe-gateway'
                    ),
                    'error'
                );
            }

            return;
        }
    }

    /** Checkout notice for a payment that Riverty rejected. */
    private function rivertyRejectedNotice(): string
    {
        return sprintf(
            /* translators: %1$s: opening link tag to the Riverty FAQ, %2$s: closing link tag. */
            __('Unfortunately, paying later with Riverty is not possible at this time. This can have various (temporary) reasons. For questions about the rejection, contact Riverty customer service or see the %1$sRiverty FAQ%2$s. Please choose another payment method to complete your order.', 'wc-buckaroo-bpe-gateway'),
            '<a href="' . esc_url('https://www.afterpay.nl/nl/consumenten/vraag-en-antwoord') . '" target="_blank" rel="noopener">',
            '</a>'
        );
    }

    /**
     * Get all HTTP headers in a cross-server compatible way.
     * getallheaders() is only available when PHP runs as an Apache module.
     * When PHP runs as CGI/FastCGI (common with nginx), this function may not be available.
     *
     * @return array
     */
    protected function getAllHeaders(): array
    {
        if (function_exists('getallheaders')) {
            return getallheaders();
        }

        // Fallback for PHP that don't support getallheaders() (e.g., CGI/FastCGI)
        $headers = [];
        foreach ($_SERVER as $name => $value) {
            if (substr($name, 0, 5) === 'HTTP_') {
                $headerName = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', substr($name, 5)))));
                // Normalize to lowercase keys to make lookups (e.g. 'authorization') predictable
                $headers[strtolower($headerName)] = $value;
            } elseif (in_array($name, ['CONTENT_TYPE', 'CONTENT_LENGTH', 'CONTENT_MD5'], true)) {
                $headerName = str_replace(' ', '-', ucwords(strtolower(str_replace('_', ' ', $name))));
                // Normalize to lowercase keys to make lookups (e.g. 'content-type') predictable
                $headers[strtolower($headerName)] = $value;
            }
        }

        return $headers;
    }
}
