<?php

namespace Buckaroo\Woocommerce\Gateways\CreditCard;

use Buckaroo\Woocommerce\Core\Plugin;

/**
 * Settings and checkout input shared by the gateways that offer Hosted Fields.
 */
trait HostedFieldsSettings
{
    /**
     * Returns true if secure (https), false if not (http)
     */
    public function isSecure()
    {
        return (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ! empty($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443;
    }

    /**
     * The hosted fields session from the checkout, if any.
     */
    public function getSubmittedSessionId(): ?string
    {
        $sessionId = $this->request->input($this->id . '-encrypted-data');

        return is_string($sessionId) && trim($sessionId) !== '' ? $sessionId : null;
    }

    /** Method select: redirect to Buckaroo, or Hosted Fields in the checkout. */
    protected function hostedFieldsMethodField(string $title, string $description): array
    {
        return [
            'title' => $title,
            'type' => 'select',
            'description' => $description,
            'options' => [
                /* translators: Card method option: customers are redirected to Buckaroo to enter their card details. */
                'redirect' => __('Redirect', 'wc-buckaroo-bpe-gateway'),
                /* translators: Card method option: customers enter their card details in the checkout. Hosted Fields is a Buckaroo product name. */
                'encrypt' => __('Inline (Hosted Fields)', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => 'redirect',
            'desc_tip' => __('Check with Buckaroo whether Hosted Fields is enabled for your account, otherwise transactions will fail. If in doubt, contact Buckaroo support.', 'wc-buckaroo-bpe-gateway'),
        ];
    }

    /** The Client ID and Secret the Hosted Fields token is requested with. */
    protected function hostedFieldsCredentialFields(): array
    {
        $link = sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">', esc_url('https://plaza.buckaroo.nl/Configuration/TokenApi/Applications'));
        $allowed = ['a' => ['href' => [], 'target' => [], 'rel' => []]];

        return [
            'hosted_fields_client_id' => [
                'title' => __('Buckaroo Hosted Fields Client ID', 'wc-buckaroo-bpe-gateway'),
                'type' => 'password',
                'description' => wp_kses(
                    sprintf(
                        /* translators: 1: opening link to Token registration, 2: closing link. */
                        __('Enter your Hosted Fields Client ID. Create or look up your credentials in Buckaroo Plaza under Configuration → %1$sToken registration%2$s.', 'wc-buckaroo-bpe-gateway'),
                        $link,
                        '</a>'
                    ),
                    $allowed
                ),
            ],
            'hosted_fields_client_secret' => [
                'title' => __('Buckaroo Hosted Fields Client Secret', 'wc-buckaroo-bpe-gateway'),
                'type' => 'password',
                'description' => wp_kses(
                    sprintf(
                        /* translators: 1: opening link to Token registration, 2: closing link. */
                        __('Enter your Hosted Fields Client Secret. Create or look up your credentials in Buckaroo Plaza under Configuration → %1$sToken registration%2$s.', 'wc-buckaroo-bpe-gateway'),
                        $link,
                        '</a>'
                    ),
                    $allowed
                ),
            ],
        ];
    }

    /** Loads the Buckaroo Hosted Fields SDK on the checkout. */
    protected function enqueueHostedFieldsSdk(): void
    {
        wp_enqueue_script(
            'buckaroo_hosted_fields',
            'https://hostedfields-externalapi.prod-pci.buckaroo.io/v1/sdk',
            [],
            Plugin::VERSION,
            true
        );
    }
}
