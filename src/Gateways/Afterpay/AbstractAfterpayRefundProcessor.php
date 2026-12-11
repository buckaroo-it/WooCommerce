<?php

namespace Buckaroo\Woocommerce\Gateways\Afterpay;

use Buckaroo\Woocommerce\Gateways\AbstractRefundProcessor;
use Buckaroo\Woocommerce\Order\OrderArticles;
use Buckaroo\Woocommerce\Order\OrderDetails;
use Buckaroo\Woocommerce\Order\OrderItem;
use WC_Order_Refund;

class AbstractAfterpayRefundProcessor extends AbstractRefundProcessor
{
    protected function getMethodBody(): array
    {
        return [
            'articles' => $this->getRefundArticles()
        ];
    }

    protected function getRefundArticles(): array
    {
        $refunded_line_items = $this->getRefundedLineItems();

        if (!empty($refunded_line_items)) {
            $articles = $this->matchArticlesToRefundAmount(
                $this->getPartialRefundArticles($refunded_line_items)
            );

            if ($articles !== null) {
                return $articles;
            }
        }

        return $this->buildPartialAmountArticles() ?? $this->getAllArticlesWithRefundType();
    }

    /**
     * Riverty requires the articles to add up to the refund amount.
     * Unit price rounding (max. 1 cent per unit) is absorbed; a larger
     * difference returns null so the amount-based articles are used.
     */
    protected function matchArticlesToRefundAmount(array $articles): ?array
    {
        $sum_cents = 0;
        $units = 0;
        foreach ($articles as $article) {
            $sum_cents += (int) round((float) $article['price'] * (int) $article['quantity'] * 100);
            $units += (int) $article['quantity'];
        }

        $difference_cents = (int) round($this->getAmount() * 100) - $sum_cents;

        if ($units === 0 || abs($difference_cents) > $units) {
            return null;
        }

        if ($difference_cents === 0) {
            return $articles;
        }

        return $this->absorbDifferenceIntoArticle($articles, $difference_cents / 100);
    }

    /**
     * Add the difference to an article with quantity 1, or to one unit split off another.
     */
    protected function absorbDifferenceIntoArticle(array $articles, float $difference): ?array
    {
        $single_index = null;
        $multiple_index = null;
        foreach (array_reverse($articles, true) as $index => $article) {
            if (round((float) $article['price'] + $difference, 2) <= 0) {
                continue;
            }

            if ((int) $article['quantity'] === 1) {
                $single_index = $single_index ?? $index;
            } else {
                $multiple_index = $multiple_index ?? $index;
            }
        }

        if ($single_index !== null) {
            $articles[$single_index]['price'] = round((float) $articles[$single_index]['price'] + $difference, 2);

            return $articles;
        }

        if ($multiple_index === null) {
            return null;
        }

        $unit_article = $articles[$multiple_index];
        $unit_article['quantity'] = 1;
        $unit_article['price'] = round((float) $unit_article['price'] + $difference, 2);
        $articles[$multiple_index]['quantity']--;
        $articles[] = $unit_article;

        return $articles;
    }

    protected function buildPartialAmountArticles(): ?array
    {
        $refund_amount = $this->resolvePartialRefundAmount();
        if ($refund_amount === null) {
            return null;
        }

        $first_product = $this->resolveFallbackProduct();
        if ($first_product === null) {
            return null;
        }

        $article = $this->buildAfterpayArticle($first_product, 1);
        $article['price'] = $refund_amount;

        return [$article];
    }

    protected function resolvePartialRefundAmount(): ?float
    {
        $order = $this->getOrder();
        $refunds = $order->get_refunds();
        if (empty($refunds)) {
            return null;
        }

        $latest = reset($refunds);
        if (!$latest instanceof WC_Order_Refund) {
            return null;
        }

        $refund_amount = round(abs((float) $latest->get_amount()), 2);
        $order_total = round((float) $order->get_total(), 2);

        if (abs($order_total - $refund_amount) < 0.01) {
            return null;
        }

        return $refund_amount;
    }

    protected function resolveFallbackProduct()
    {
        $products = (new OrderDetails($this->getOrder()))->get_products();

        return empty($products) ? null : reset($products);
    }

    protected function getAllArticlesWithRefundType(): array
    {
        $order = $this->getOrder();
        $order_details = new OrderDetails($order);
        $order_articles = new OrderArticles($order_details, $this->gateway);
        $articles = $order_articles->get_products_for_payment();

        return array_map(fn($article) => $article + ['refundType' => 'Return'], $articles);
    }

    protected function getPartialRefundArticles(array $refunded_line_items): array
    {
        $order = $this->getOrder();
        $order_details = new OrderDetails($order);
        $refund_articles = [];

        $refunded_items = [];
        $refunded_charges = [];
        foreach ($refunded_line_items as $line_item) {
            if (($line_item['type'] ?? 'line_item') === 'line_item') {
                $refunded_items[$line_item['item_id']] = (int) $line_item['qty'];
                continue;
            }

            $refunded_charges[$line_item['item_id']] = round(
                (float) ($line_item['total'] ?? 0) + (float) ($line_item['total_tax'] ?? 0),
                2
            );
        }

        foreach ($order_details->get_products() as $order_item) {
            $line_item_id = $order_item->get_line_item_id();

            if (isset($refunded_items[$line_item_id]) && $refunded_items[$line_item_id] > 0) {
                $refund_articles[] = $this->buildAfterpayArticle(
                    $order_item,
                    $refunded_items[$line_item_id]
                );
            }
        }

        if (!empty($refunded_charges)) {
            $order_articles = new OrderArticles($order_details, $this->gateway);
            $charges = array_merge($order_details->get_shipping_items(), $order_details->get_fees());

            foreach ($charges as $order_item) {
                $amount = $refunded_charges[$order_item->get_line_item_id()] ?? 0.0;

                if ($amount > 0) {
                    $refund_articles[] = $this->buildChargeArticle($order_articles, $order_item, $amount);
                }
            }
        }

        return $refund_articles;
    }

    /**
     * Refund article for a fee or shipping line.
     * Same identifier and VAT as in the payment; price is the refunded amount incl. tax.
     */
    protected function buildChargeArticle(OrderArticles $order_articles, OrderItem $order_item, float $amount): array
    {
        $article = $order_articles->get_product_data($order_item);
        $article['price'] = $amount;
        $article['quantity'] = 1;
        $article['refundType'] = 'Return';

        return $article;
    }

    protected function buildAfterpayArticle($order_item, int $quantity): array
    {
        $article = [
            'identifier' => $order_item->get_id(),
            'description' => $order_item->get_title(),
            'price' => round($order_item->get_unit_price(), 2),
            'quantity' => $quantity,
            'refundType' => 'Return',
        ];

        return array_merge($article, $this->getVatData($order_item->get_vat()));
    }

    protected function getVatData(float $vatPercentage): array
    {
        return [];
    }
}
