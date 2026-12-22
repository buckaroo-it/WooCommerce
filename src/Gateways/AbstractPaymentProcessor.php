<?php

namespace Buckaroo\Woocommerce\Gateways;

use Buckaroo\Woocommerce\Services\PaymentFee;
use Buckaroo\Woocommerce\Order\OrderArticles;
use Buckaroo\Woocommerce\Order\OrderDetails;
use Buckaroo\Woocommerce\Services\Logger;
use Buckaroo\Woocommerce\Services\Request;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Tax;

class AbstractPaymentProcessor extends AbstractProcessor
{
    /** Order fee item meta holding the id of the gateway the Payment fee was calculated for. */
    public const FEE_GATEWAY_META = '_buckaroo_fee_gateway';

    /** Other names of the Payment fee item on older orders. */
    private const LEGACY_FEE_NAMES = ['Payment fee', 'Betaaltoeslag', 'Betalingstoeslag'];

    protected OrderDetails $order_details;

    protected OrderArticles $order_articles;

    protected Request $request;

    /**
     * Whether an order fee item is the Buckaroo Payment fee, also for orders placed in another locale.
     */
    public static function isPaymentFeeItem(WC_Order_Item_Fee $item): bool
    {
        if ($item->meta_exists(self::FEE_GATEWAY_META)) {
            return true;
        }

        $names = array_merge([__('Payment fee', 'wc-buckaroo-bpe-gateway')], self::LEGACY_FEE_NAMES);

        return in_array(trim($item->get_name()), $names, true);
    }

    public function __construct(
        AbstractPaymentGateway $gateway,
        OrderDetails $order_details,
        OrderArticles $order_articles
    ) {
        $this->request = new Request();
        $this->gateway = $gateway;
        $this->order_details = $order_details;
        $this->order_articles = $order_articles;
    }

    public function getAction(): string
    {
        return 'pay';
    }

    public function getBody(): array
    {
        $order = $this->get_order();

        $this->ensureBuckarooFeeItem($order);

        $this->refreshOrderTotal($order);

        $body = array_merge(
            [
                'order' => (string) $order->get_id(),
                'invoice' => $this->get_invoice_number(),
                'amountDebit' => number_format((float) $order->get_total('edit'), 2, '.', ''),
                // The amount above comes from the order, so the currency has to
                // as well. get_woocommerce_currency() is the store's active
                // currency, which on a multi-currency store can differ from the
                // one the order was placed in.
                'currency' => $order->get_currency(),
                'returnURL' => $this->get_return_url(),
                'cancelURL' => $this->get_return_url(),
                'pushURL' => $this->get_push_url(),
                'pushURLFailure' => $this->get_push_url(),
                'additionalParameters' => [
                    'real_order_id' => $order->get_id(),
                ],

                'description' => $this->get_description(),
                'clientIP' => $this->getRequestClientIp(),
                'culture' => $this->determineCulture(),
            ],
            $this->getMethodBody(),
        );

        // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Logs field names only; runs after the checkout request was verified.
        Logger::log(__METHOD__ . '|1|', ['request_fields' => array_keys($_POST), 'body' => $body]);

        return $body;
    }

    /**
     * Recompute and persist the order total from its existing line items
     * (products, shipping, fees and their taxes).
     *
     * `update_taxes()` rebuilds the order tax lines (and `cart_tax` /
     * `shipping_tax`) by summing the taxes ALREADY stored on each line item
     * and fee. It does not re-apply tax rates, so it never double-taxes
     * existing items, but it does roll in the tax of a Payment fee that was
     * added after the order's taxes were last calculated. This is required
     * because `calculate_totals(false)` derives the grand total from the
     * persisted `cart_tax`, which would otherwise omit that fee tax and make
     * amountDebit lower than the total the customer agreed to in checkout
     * (e.g. a Blocks Store API order created before the payment method, and
     * therefore the fee, was known).
     */
    protected function refreshOrderTotal(WC_Order $order): void
    {
        $previousTotal = (float) $order->get_total('edit');
        $order->update_taxes();
        $order->calculate_totals(false);
        if (abs((float) $order->get_total('edit') - $previousTotal) >= 0.01) {
            $order->save();
        }
    }

    /**
     * Materialize the gateway's configured Payment fee
     * (`extrachargeamount`) on the order when the cart -> order fee
     * transfer was skipped (e.g. Blocks Store API persisted the order
     * before `chosen_payment_method` was set). Mirrors the cart-side
     * logic in OrderActions::add_fee_to_cart so both paths produce the
     * same fee name, amount and tax handling.
     *
     * A Payment fee line calculated for another payment method (e.g. the
     * method last stored in the session on block checkout, or the original
     * method on order-pay) is replaced, so the order always carries the fee
     * of the gateway that is paying.
     *
     * @return bool True when the order's fee items were changed.
     */
    protected function ensureBuckarooFeeItem(WC_Order $order): bool
    {
        $configuredFee = PaymentFee::parse($this->gateway->get_option('extrachargeamount', 0));
        $hasFee = $configuredFee !== null && $configuredFee->hasFee();

        $feeName = __('Payment fee', 'wc-buckaroo-bpe-gateway');

        $existingFees = [];
        foreach ($order->get_items('fee') as $existingFee) {
            if ($existingFee instanceof WC_Order_Item_Fee && self::isPaymentFeeItem($existingFee)) {
                $existingFees[] = $existingFee;
            }
        }

        if (
            $hasFee &&
            count($existingFees) === 1 &&
            $existingFees[0]->get_meta(self::FEE_GATEWAY_META) === $this->gateway->id
        ) {
            return false;
        }

        if (! $hasFee && $existingFees === []) {
            return false;
        }

        foreach ($existingFees as $existingFee) {
            $order->remove_item($existingFee->get_id());
        }

        if (! $hasFee) {
            $order->save();

            return true;
        }

        // Use discounted product totals for combined and tax-inclusive fees.
        if ($configuredFee->combined || wc_prices_include_tax()) {
            $subtotal = 0.0;
            foreach ($order->get_items('line_item') as $lineItem) {
                $subtotal += (float) $lineItem->get_total();
                if (wc_prices_include_tax()) {
                    $subtotal += (float) $lineItem->get_total_tax();
                }
            }
        } else {
            $subtotal = (float) $order->get_subtotal();
        }
        $feeTaxClass = $this->gateway->get_option('feetax', '');
        $feeTaxClass = is_scalar($feeTaxClass) ? (string) $feeTaxClass : '';
        $taxLocation = $this->resolveTaxLocation($order);
        $vatExempt = apply_filters('woocommerce_order_is_vat_exempt', 'yes' === $order->get_meta('is_vat_exempt'), $order);
        $feeAmount = $configuredFee->calculateExcludingTax(
            $subtotal,
            $vatExempt ? [] : WC_Tax::find_rates(array_merge($taxLocation, ['tax_class' => $feeTaxClass]))
        );

        $item = new WC_Order_Item_Fee();
        $item->set_name($feeName);
        $item->set_amount((string) $feeAmount);
        $item->set_tax_class($feeTaxClass);
        $item->set_tax_status('taxable');
        $item->set_total((string) $feeAmount);
        $item->add_meta_data(self::FEE_GATEWAY_META, $this->gateway->id, true);
        if (! $vatExempt) {
            $item->calculate_taxes($taxLocation);
        }

        $order->add_item($item);
        $order->save();

        return true;
    }

    /**
     * Tax location used to compute the Payment fee tax. Falls back to the
     * billing address when the order has no shipping country, so the fee tax
     * is correctly stored (and later summed by update_taxes()) for orders
     * without a separate shipping address (e.g. virtual products).
     */
    private function resolveTaxLocation(WC_Order $order): array
    {
        $location = $order->get_address('shipping');

        if (empty($location['country'])) {
            $location = $order->get_address('billing');
        }

        return is_array($location) ? $location : [];
    }

    protected function getMethodBody(): array
    {
        return [];
    }

    /**
     * Get order
     */
    protected function get_order(): WC_Order
    {
        return $this->order_details->get_order();
    }

    protected function get_invoice_number(): string
    {
        return $this->get_order()->get_order_number();
    }

    public function get_return_url($order = null): string
    {
        return add_query_arg('wc-api', 'WC_Gateway_' . ucfirst($this->gateway->id), home_url('/'));
    }

    /**
     * Get push url
     */
    private function get_push_url(): string
    {
        return add_query_arg('wc-api', 'wc_push_buckaroo', home_url('/'));
    }

    /**
     * Get the parsed label, we replace the template variables with the values
     */
    public function get_description(): string
    {
        $order = $this->get_order();
        $order_number = $order->get_order_number();
        /* translators: %s: Order number. */
        $default = sprintf(__('Order #%s', 'wc-buckaroo-bpe-gateway'), $order_number);
        $label = $this->gateway->get_option('transactiondescription', $default);

        $label = str_replace('{order_number}', $order_number, $label);
        $label = str_replace('{shop_name}', get_bloginfo('name'), $label);

        $products = $order->get_items('line_item');
        if (count($products)) {
            $label = str_replace('{product_name}', reset($products)->get_name(), $label);
        }

        $label = preg_replace("/\r?\n|\r/", '', $label);

        $label = html_entity_decode($label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        return mb_substr($label, 0, 244);
    }

    /**
     * Get address component
     *
     * @param  string  $default
     * @return mixed
     */
    protected function getAddress(string $type, string $key, $default = '')
    {
        $value = $this->order_details->get($type . '_' . $key, $default);

        if (! $value && $type == 'shipping') {
            $value = $this->order_details->get('billing_' . $key, $default);
        }

        return $value;
    }

    /**
     * Get order articles
     */
    protected function getArticles(): array
    {
        return $this->order_articles->get_products_for_payment();
    }
}
