<?php

namespace Buckaroo\Woocommerce\Gateways;

use WC_Payment_Gateway;

abstract class AbstractProcessor extends WC_Payment_Gateway
{
    public AbstractPaymentGateway $gateway;

    abstract public function getAction(): string;

    /**
     * IP address of the shopper.
     *
     * REMOTE_ADDR is used, unless it belongs to a trusted proxy: then the
     * nearest address in X-Forwarded-For that is not a trusted proxy is used.
     * Only the proxies configured with the `buckaroo_trusted_proxies` filter
     * are trusted.
     */
    protected function getIp(): string
    {
        $client = $this->getServerIp('REMOTE_ADDR');
        $proxies = $this->getTrustedProxies();

        if ($client === '' || ! $this->isTrustedProxy($client, $proxies)) {
            return $client;
        }

        $forwarded = isset($_SERVER['HTTP_X_FORWARDED_FOR']) && is_string($_SERVER['HTTP_X_FORWARDED_FOR'])
            ? sanitize_text_field(wp_unslash($_SERVER['HTTP_X_FORWARDED_FOR']))
            : '';

        foreach (array_reverse(explode(',', $forwarded)) as $hop) {
            $hop = $this->normalizeIp(trim($hop));

            if ($hop === '') {
                break;
            }

            $client = $hop;

            if (! $this->isTrustedProxy($hop, $proxies)) {
                break;
            }
        }

        return $client;
    }

    /**
     * IP address of the shopper in the format of the SDK. The SDK reads the
     * `address` key; without it, it determines an address itself. A request
     * without a shopper address (e.g. from cron) sends the local address.
     *
     * @return array{address: string}
     */
    protected function getRequestClientIp(): array
    {
        $address = $this->getIp();

        return ['address' => $address !== '' ? $address : '127.0.0.1'];
    }

    private function getServerIp(string $key): string
    {
        if (! isset($_SERVER[$key]) || ! is_string($_SERVER[$key])) {
            return '';
        }

        return $this->normalizeIp(trim(sanitize_text_field(wp_unslash($_SERVER[$key]))));
    }

    /**
     * A valid IP address, with an IPv4-mapped IPv6 address (::ffff:a.b.c.d)
     * written as IPv4; '' when it is not an IP address.
     */
    private function normalizeIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return '';
        }

        if (stripos($ip, '::ffff:') === 0 && filter_var(substr($ip, 7), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return substr($ip, 7);
        }

        return $ip;
    }

    /**
     * @param  string[]  $proxies  Packed addresses from getTrustedProxies().
     */
    private function isTrustedProxy(string $ip, array $proxies): bool
    {
        return in_array(inet_pton($ip), $proxies, true);
    }

    /**
     * Proxies from the `buckaroo_trusted_proxies` filter, as packed addresses.
     *
     * @return string[]
     */
    private function getTrustedProxies(): array
    {
        /**
         * IP addresses of reverse proxies or load balancers in front of the
         * shop whose X-Forwarded-For header may be used for the shopper's IP.
         *
         * @param  string[]  $proxies
         */
        $proxies = apply_filters('buckaroo_trusted_proxies', []);

        if (! is_array($proxies)) {
            return [];
        }

        $trusted = [];

        foreach ($proxies as $proxy) {
            $proxy = is_string($proxy) ? $this->normalizeIp(trim($proxy)) : '';

            if ($proxy !== '') {
                $trusted[] = inet_pton($proxy);
            }
        }

        return $trusted;
    }

    /**
     * Determine the culture for the transaction based on the browser language.
     *
     * @return string The culture code to be used for the transaction.
     */
    public function determineCulture(): string
    {
        $config = get_option('woocommerce_buckaroo_mastersettings_settings', []);

        // Without a stored culture, use the setting's default (BTI-1880).
        $culture = is_array($config) && is_string($config['culture'] ?? null) && $config['culture'] !== ''
            ? $config['culture']
            : 'dynamic';

        // Check if the dynamic language option is selected.
        if ($culture === 'dynamic') {
            $locale = function_exists('determine_locale') ? determine_locale() : get_locale();
            $language = substr((string) $locale, 0, 2);

            $supportedLanguages = [
                'nl' => 'nl-NL',
                'en' => 'en-US',
                'de' => 'de-DE',
                'fr' => 'fr-FR',
            ];

            return $supportedLanguages[$language] ?? 'en-US';
        }

        return $culture;
    }
}
