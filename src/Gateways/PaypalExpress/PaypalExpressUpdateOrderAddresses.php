<?php

namespace Buckaroo\Woocommerce\Gateways\PaypalExpress;

use Buckaroo\Woocommerce\ResponseParser\ResponseParser;
use WC_Order;

/**
 * PayPal express update billing and shipping address from push data
 * php version 7.4
 *
 * @category  Payment_Gateways
 *
 * @author    Buckaroo <support@buckaroo.nl>
 * @copyright 2021 Copyright (c) Buckaroo B.V.
 * @license   MIT https://tldrlegal.com/license/mit-license
 *
 * @version   GIT: 3.0.0
 *
 * @link      https://www.buckaroo.eu/
 */
class PaypalExpressUpdateOrderAddresses
{
    /**
     * Order name fields and the push parameters that carry the PayPal payer's name.
     */
    private const NAME_FIELDS = [
        'first_name' => 'payerFirstname',
        'last_name' => 'payerLastname',
    ];

    /**
     * Order address fields and the push parameters that carry the PayPal ship-to address.
     */
    private const ADDRESS_FIELDS = [
        'address_1' => 'address_line_1',
        'city' => 'admin_area_2',
        'postcode' => 'postal_code',
        'state' => 'admin_area_1',
    ];

    private WC_Order $order;

    private ResponseParser $response;

    public function __construct(WC_Order $order, ResponseParser $response)
    {
        $this->order = $order;
        $this->response = $response;
    }

    public function update()
    {
        if ($this->response->getAdditionalInformation('is_paypal_express')) {
            $this->update_billing_address();
            $this->update_shipping_address();
            $this->order->save();
        }
    }

    private function update_billing_address()
    {
        // PayPal shares only the ship-to address, so the billing address is that address in the ship-to country, as at order creation.
        // payerCountry, the PayPal account's country, is used only for an order without a shipping country.
        if ($this->get('address_line_1') !== '') {
            $country = $this->order->get_shipping_country('edit') ?: $this->get('payerCountry');
            if ($country !== '' && $country !== $this->order->get_billing_country('edit')) {
                // The order's state belongs to its old country, so the state follows the push, also when it has none.
                $this->order->set_billing_country($country);
                $this->order->set_billing_state($this->get('admin_area_1'));
            }
        }
        $this->set_address('billing', self::NAME_FIELDS + self::ADDRESS_FIELDS);
        $email = $this->get('payerEmail');
        if (is_email($email)) {
            $this->order->set_billing_email($email);
        }
    }

    private function update_shipping_address()
    {
        // payerCountry is the PayPal account's country; the shipping country stays the PayPal ship-to country set on the order.
        $this->set_address('shipping', self::ADDRESS_FIELDS);

        // The shipping name is the recipient chosen in PayPal, set when the order was created; the payer's name only fills a missing one.
        foreach (self::NAME_FIELDS as $field => $parameter) {
            $value = $this->get($parameter);
            if ($value !== '' && $this->order->{"get_shipping_{$field}"}('edit') === '') {
                $this->order->set_props(["shipping_{$field}" => $value]);
            }
        }
    }

    /**
     * Write only the fields the push carries. The order already holds the address approved in PayPal,
     * so a push without a field keeps the order's value.
     */
    private function set_address(string $type, array $fields): void
    {
        foreach ($fields as $field => $parameter) {
            $value = $this->get($parameter);
            if ($value !== '') {
                $this->order->set_props(["{$type}_{$field}" => $value]);
            }
        }
    }

    private function get(string $key): string
    {
        return $this->response->getServiceParameter($key) ?? '';
    }
}
