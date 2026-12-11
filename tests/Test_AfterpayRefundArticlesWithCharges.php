<?php

declare(strict_types=1);

use Buckaroo\Woocommerce\Gateways\Afterpay\AfterpayNewGateway;
use Buckaroo\Woocommerce\Gateways\Afterpay\AfterpayOldGateway;

/**
 * Riverty refunds by quantity must include refunded fee and shipping as articles.
 */
class Test_AfterpayRefundArticlesWithCharges extends WP_UnitTestCase
{
    private ?int $rateId = null;

    private WC_Order $order;

    private WC_Order_Item_Product $product;

    private WC_Order_Item_Fee $fee;

    private WC_Order_Item_Shipping $shipping;

    public function setUp(): void
    {
        parent::setUp();

        update_option('woocommerce_calc_taxes', 'yes');
        $this->rateId = WC_Tax::_insert_tax_rate([
            'tax_rate_country' => 'NL',
            'tax_rate' => '21.0000',
            'tax_rate_name' => 'VAT',
            'tax_rate_priority' => 1,
            'tax_rate_compound' => 0,
            'tax_rate_shipping' => 1,
            'tax_rate_class' => '',
        ]);

        $order = wc_create_order();
        $order->set_billing_country('NL');
        $order->set_shipping_country('NL');

        $product = new WC_Order_Item_Product();
        $product->set_name('Widget');
        $product->set_quantity(2);
        $product->set_subtotal(100);
        $product->set_total(100);
        $order->add_item($product);

        $shipping = new WC_Order_Item_Shipping();
        $shipping->set_method_id('flat_rate');
        $shipping->set_method_title('Flat rate');
        $shipping->set_total(5);
        $order->add_item($shipping);

        $fee = new WC_Order_Item_Fee();
        $fee->set_name('Payment fee');
        $fee->set_tax_status('taxable');
        $fee->set_tax_class('');
        $fee->set_total(0.99);
        $order->add_item($fee);

        $order->calculate_totals(true);
        $order->save();

        $this->order = $order;
        $this->product = $product;
        $this->fee = $fee;
        $this->shipping = $shipping;
    }

    public function tearDown(): void
    {
        if ($this->rateId !== null) {
            WC_Tax::_delete_tax_rate($this->rateId);
        }
        update_option('woocommerce_calc_taxes', 'no');

        parent::tearDown();
    }

    public function gateways(): array
    {
        return [
            'Riverty' => [AfterpayNewGateway::class],
            'Riverty (Legacy Gateway)' => [AfterpayOldGateway::class],
        ];
    }

    /** @dataProvider gateways */
    public function test_refund_by_quantity_with_fee_and_shipping_sends_them_as_articles(string $gatewayClass): void
    {
        // 2 x 60.50 + fee 1.20 (0.99 + 21%) + shipping 6.05 (5.00 + 21%)
        $refund = $this->createRefund([
            $this->product->get_id() => $this->lineRefund($this->product, 2),
            $this->fee->get_id() => $this->lineRefund($this->fee),
            $this->shipping->get_id() => $this->lineRefund($this->shipping),
        ]);
        $this->assertEquals(128.25, (float) $refund->get_amount());

        $articles = $this->refundArticles($gatewayClass, $refund);

        $this->assertSame(12825, $this->sumCents($articles));
        $this->assertCount(3, $articles);

        $byIdentifier = array_column($articles, null, 'identifier');
        $this->assertSame(1.20, $byIdentifier['BuckarooFee']['price']);
        $this->assertSame(1, $byIdentifier['BuckarooFee']['quantity']);
        $this->assertSame('Return', $byIdentifier['BuckarooFee']['refundType']);
        $this->assertSame(6.05, $byIdentifier['flat_rate']['price']);
        $this->assertSame(1, $byIdentifier['flat_rate']['quantity']);
        $this->assertSame('Return', $byIdentifier['flat_rate']['refundType']);
    }

    /** @dataProvider gateways */
    public function test_refund_of_one_item_and_the_fee_sends_only_those_articles(string $gatewayClass): void
    {
        $refund = $this->createRefund([
            $this->product->get_id() => $this->lineRefund($this->product, 1),
            $this->fee->get_id() => $this->lineRefund($this->fee),
        ]);
        $this->assertEquals(61.70, (float) $refund->get_amount());

        $articles = $this->refundArticles($gatewayClass, $refund);

        $this->assertSame(6170, $this->sumCents($articles));
        $this->assertCount(2, $articles);
        $this->assertContains('BuckarooFee', array_column($articles, 'identifier'));
    }

    /** @dataProvider gateways */
    public function test_refund_of_only_the_shipping_sends_a_shipping_article(string $gatewayClass): void
    {
        $refund = $this->createRefund([
            $this->shipping->get_id() => $this->lineRefund($this->shipping),
        ]);

        $articles = $this->refundArticles($gatewayClass, $refund);

        $this->assertCount(1, $articles);
        $this->assertSame('flat_rate', $articles[0]['identifier']);
        $this->assertSame(605, $this->sumCents($articles));
    }

    /** @dataProvider gateways */
    public function test_mixed_refund_that_cannot_be_itemized_still_matches_the_refund_amount(string $gatewayClass): void
    {
        // Product refunded by amount only, plus the fee.
        $refund = $this->createRefund([
            $this->product->get_id() => ['qty' => 0, 'refund_total' => 10, 'refund_tax' => [$this->rateId => 2.10]],
            $this->fee->get_id() => $this->lineRefund($this->fee),
        ]);
        $this->assertEquals(13.30, (float) $refund->get_amount());

        $articles = $this->refundArticles($gatewayClass, $refund);

        $this->assertSame(1330, $this->sumCents($articles));
    }

    /** @dataProvider gateways */
    public function test_refund_of_part_of_a_line_absorbs_the_rounding_cent_on_the_same_product(string $gatewayClass): void
    {
        // Unit price 12.10 / 3 rounds to 4.03: articles 8.06, refund 8.07.
        $line = $this->addLine('Returned product', 3, 10);

        $refund = $this->createRefund([
            $line->get_id() => $this->lineRefund($line, 2),
        ]);
        $this->assertEquals(8.07, (float) $refund->get_amount());

        $articles = $this->refundArticles($gatewayClass, $refund);

        $this->assertSame(807, $this->sumCents($articles));
        $this->assertSame([$line->get_product_id()], array_values(array_unique(array_column($articles, 'identifier'))));
        $this->assertSame(2, array_sum(array_column($articles, 'quantity')));
    }

    /** @dataProvider gateways */
    public function test_refund_of_part_of_a_line_with_the_fee_absorbs_the_rounding_cent_on_a_single_article(string $gatewayClass): void
    {
        $line = $this->addLine('Returned product', 3, 10);

        $refund = $this->createRefund([
            $line->get_id() => $this->lineRefund($line, 2),
            $this->fee->get_id() => $this->lineRefund($this->fee),
        ]);
        $this->assertEquals(9.27, (float) $refund->get_amount());

        $articles = $this->refundArticles($gatewayClass, $refund);

        $this->assertSame(927, $this->sumCents($articles));
        $byIdentifier = array_column($articles, null, 'identifier');
        $this->assertCount(2, $articles);
        $this->assertSame(2, $byIdentifier[$line->get_product_id()]['quantity']);
        $this->assertSame(4.03, $byIdentifier[$line->get_product_id()]['price']);
        $this->assertSame(1.21, $byIdentifier['BuckarooFee']['price']);
    }

    private function addLine(string $name, int $qty, float $total): WC_Order_Item_Product
    {
        $product = new WC_Product_Simple();
        $product->set_name($name);
        $product->set_regular_price((string) ($total / $qty));
        $product->save();

        $line = new WC_Order_Item_Product();
        $line->set_product($product);
        $line->set_quantity($qty);
        $line->set_subtotal($total);
        $line->set_total($total);
        $this->order->add_item($line);
        $this->order->calculate_totals(true);
        $this->order->save();

        return $line;
    }

    private function lineRefund(WC_Order_Item $item, int $qty = 0): array
    {
        $ratio = $qty > 0 ? $qty / $item->get_quantity() : 1;
        $taxes = $item->get_taxes()['total'] ?? [];

        return [
            'qty' => $qty,
            'refund_total' => round((float) $item->get_total() * $ratio, 2),
            'refund_tax' => array_map(fn($tax) => round((float) $tax * $ratio, 2), $taxes),
        ];
    }

    private function createRefund(array $lineItems): WC_Order_Refund
    {
        $amount = 0.0;
        foreach ($lineItems as $line) {
            $amount += $line['refund_total'] + array_sum($line['refund_tax']);
        }

        $refund = wc_create_refund([
            'order_id' => $this->order->get_id(),
            'amount' => round($amount, 2),
            'line_items' => $lineItems,
            'refund_payment' => false,
        ]);
        $this->assertInstanceOf(WC_Order_Refund::class, $refund);

        return $refund;
    }

    private function refundArticles(string $gatewayClass, WC_Order_Refund $refund): array
    {
        $gateway = new $gatewayClass();
        $processor = $gateway->newRefundProcessorInstance(wc_get_order($this->order->get_id()), $refund->get_amount(), '');

        $method = new ReflectionMethod($processor, 'getRefundArticles');
        $method->setAccessible(true);

        return $method->invoke($processor);
    }

    private function sumCents(array $articles): int
    {
        return (int) round(array_sum(array_map(
            fn($article) => $article['price'] * $article['quantity'],
            $articles
        )) * 100);
    }
}
