<?php

namespace Buckaroo\Woocommerce\Gateways\Afterpay;

use Buckaroo\Woocommerce\Gateways\AbstractPaymentProcessor;
use Buckaroo\Woocommerce\Order\OrderDetails;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\ResponseParser\ResponseParser;
use Buckaroo\Woocommerce\Services\CheckoutError;
use Buckaroo\Woocommerce\Traits\HasDateValidation;
use BuckarooDeps\Buckaroo\Resources\Constants\ResponseStatus;
use BuckarooDeps\Buckaroo\Transaction\Response\TransactionResponse;

class AfterpayOldProcessor extends AbstractPaymentProcessor
{
    use HasDateValidation;

    public function getAction(): string
    {
        if ($this->isAuthorization()) {
            if (OrderMeta::get($this->get_order(), '_wc_order_authorized') == 'yes') {
                return 'capture';
            }

            return 'authorize';
        }

        return parent::getAction();
    }

    private function isAuthorization(): bool
    {
        return $this->gateway->get_option('afterpaypayauthorize', 'pay') === 'authorize';
    }

    protected function getMethodBody(): array
    {
        return array_merge_recursive(
            [
                'customerIPAddress' => $this->getIp(),
            ],
            $this->getBillingData(),
            $this->getShippingData(),
            ['articles' => $this->getArticles()]
        );
    }

    protected function getBillingData(): array
    {
        $streetParts = $this->order_details->get_billing_address_components();
        $country_code = $this->getAddress('billing', 'country');
        $data = [
            'billing' => [
                'recipient' => [
                    'firstName' => $this->getAddress('billing', 'first_name'),
                    'lastName' => $this->getAddress('billing', 'last_name'),
                    'initials' => $this->order_details->get_initials(
                        $this->order_details->get_full_name('billing')
                    ),
                    'culture' => $country_code,
                ],
                'address' => [
                    'street' => $streetParts->get_street(),
                    'houseNumber' => $streetParts->get_house_number(),
                    'houseNumberAdditional' => $streetParts->get_number_additional(),
                    'zipcode' => $this->getAddress('billing', 'postcode'),
                    'city' => $this->getAddress('billing', 'city'),
                    'country' => $country_code,
                ],
                'phone' => [
                    'mobile' => $this->getPhone($this->order_details->get_billing_phone()),
                ],
                'email' => $this->getAddress('billing', 'email'),
            ],
        ];

        return array_merge_recursive(
            $data,
            $this->getBirthDate($country_code)
        );
    }

    private function getPhone(string $phone): string
    {
        $own = $this->request->input('buckaroo-afterpay-phone');

        return is_string($own) && trim($own) !== '' ? trim($own) : $phone;
    }

    protected function getBirthDate(string $country_code, string $type = 'billing'): array
    {
        if (in_array($country_code, ['NL', 'BE'])) {
            return [
                $type => [
                    'recipient' => [
                        'birthDate' => $this->getFormatedDate(),
                    ],
                ],
            ];
        }

        return [];
    }

    /**
     * Birthdate entered in the checkout, read and parsed the same way as in
     * AfterpayOldGateway::getOrderValidationErrors().
     */
    private function getFormatedDate(): ?string
    {
        $date = $this->parseBirthdate($this->request->input('buckaroo-afterpay-birthdate'));

        return $date !== null ? $date->format('d-m-Y') : null;
    }

    protected function getShippingData(): array
    {
        $streetParts = $this->order_details->get_shipping_address_components();
        $country_code = $this->getAddress('shipping', 'country');

        $data = [
            'shipping' => [
                'recipient' => [
                    'firstName' => $this->getAddress('shipping', 'first_name'),
                    'lastName' => $this->getAddress('shipping', 'last_name'),
                    'initials' => $this->order_details->get_initials(
                        $this->order_details->get_full_name('shipping')
                    ),
                ],
                'address' => [
                    'street' => $streetParts->get_street(),
                    'houseNumber' => $streetParts->get_house_number(),
                    'houseNumberAdditional' => $streetParts->get_number_additional(),
                    'zipcode' => $this->getAddress('shipping', 'postcode'),
                    'city' => $this->getAddress('shipping', 'city'),
                    'country' => $country_code,
                ],
            ],
        ];

        return array_merge_recursive(
            $data,
            $this->getBirthDate($country_code, 'shipping')
        );
    }

    protected function getArticles(): array
    {
        return $this->order_articles->get_products_for_payment();
    }

    public function afterProcessPayment(OrderDetails $orderDetails, TransactionResponse $transactionResponse)
    {
        return [
            'on-error-message' => wp_kses_post(
                sprintf(
                    /* translators: %1$s: opening link tag to the Riverty FAQ, %2$s: closing link tag. */
                    __('Unfortunately, paying later with Riverty is not possible at this time. This can have various (temporary) reasons. For questions about the rejection, contact Riverty customer service or see the %1$sRiverty FAQ%2$s. Please choose another payment method to complete your order.', 'wc-buckaroo-bpe-gateway'),
                    '<a href="' . esc_url('https://www.afterpay.nl/nl/consumenten/vraag-en-antwoord') . '" target="_blank" rel="noopener">',
                    '</a>'
                )
            ),
        ];
    }

    public function unsuccessfulReturnHandler(ResponseParser $responseParser, string $redirectUrl)
    {
        if ($responseParser->getStatusCode() == ResponseStatus::BUCKAROO_STATUSCODE_REJECTED) {
            $errorMessage = $responseParser->getSubCodeMessage() ?: $responseParser->getServiceParameter('ErrorResponseMessage', 'afterpay');
            wc_add_notice($errorMessage, 'error');

            return [
                'redirect' => CheckoutError::addToUrl($redirectUrl),
                'result' => 'failure',
            ];
        }
    }
}
