<?php

namespace Buckaroo\Woocommerce\Hooks;

use Buckaroo\Woocommerce\Services\PaymentFee;
use Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType;
use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Gateways\Afterpay\AfterpayOldGateway;
use Buckaroo\Woocommerce\Gateways\Express\ExpressCheckoutRules;
use Buckaroo\Woocommerce\Gateways\Express\ExpressPlacements;
use Buckaroo\Woocommerce\Gateways\Idin\IdinController;
use Buckaroo\Woocommerce\Gateways\Idin\IdinProcessor;
use Buckaroo\Woocommerce\Gateways\BuckarooBlocks;
use Buckaroo\Woocommerce\Gateways\BuckarooExpressBlocks;
use Buckaroo\Woocommerce\Gateways\Bancontact\BancontactGateway;
use Buckaroo\Woocommerce\Gateways\CreditCard\HostedFieldsController;
use Buckaroo\Woocommerce\Gateways\PaypalExpress\PaypalExpressController;
use Buckaroo\Woocommerce\PaymentProcessors\PushNotProcessedException;
use Buckaroo\Woocommerce\PaymentProcessors\PushProcessor;
use Buckaroo\Woocommerce\Services\CheckoutError;
use Buckaroo\Woocommerce\Services\Helper;
use Buckaroo\Woocommerce\Services\Logger;

class InitGateways
{
    public function __construct()
    {
        add_action('enqueue_block_assets', [$this, 'initGatewaysOnCheckout']);
        add_action('woocommerce_api_wc_push_buckaroo', [$this, 'pushClassInit']);
        add_filter('woocommerce_gateway_icon', [$this, 'prependTestModeBadge'], 10, 2);

        add_action('woocommerce_blocks_payment_method_type_registration', [$this, 'registerBuckarooExpressBlocks']);

        $idinController = new IdinController();

        add_action('woocommerce_before_single_product', [$this, 'idinProduct']);
        add_action('woocommerce_before_cart', [$this, 'idinCart']);
        add_action('woocommerce_review_order_before_payment', [$this, 'idinCheckout']);

        add_action('template_redirect', [$this, 'displayBuckarooErrors']);

        add_action('woocommerce_api_wc_gateway_buckaroo_idin-identify', [$idinController, 'identify']);
        add_action('woocommerce_api_wc_gateway_buckaroo_idin-reset', [$idinController, 'reset']);
        add_action('woocommerce_api_wc_gateway_buckaroo_idin-return', [$idinController, 'returnHandler']);
    }

    /**
     * Marks a Buckaroo method as test mode in the classic checkout.
     *
     * Hooked on the icon rather than the title: the title is reused as the icon's
     * alt text, in order emails and in the admin.
     *
     * @param string $icon
     * @param string $gatewayId
     *
     * @return string
     */
    public function prependTestModeBadge($icon, $gatewayId)
    {
        if (! is_checkout()) {
            return $icon;
        }

        $gateway = WC()->payment_gateways()->payment_gateways()[$gatewayId] ?? null;

        if (! $gateway instanceof AbstractPaymentGateway) {
            return $icon;
        }

        return $gateway->getTestModeBadgeHtml() . $icon;
    }

    public function pushClassInit()
    {
        $this->handlePush(new PushProcessor());
        exit;
    }

    /**
     * Handle a push. A push that is not processed now gets a plain error status, so Buckaroo
     * sends it again later.
     *
     * @return int|null The HTTP status sent for a push that was not processed, otherwise null.
     */
    public function handlePush(PushProcessor $processor): ?int
    {
        try {
            $processor->handle();
        } catch (PushNotProcessedException $exception) {
            Logger::log('Push not processed (HTTP ' . $exception->getHttpStatus() . '): ' . $exception->getMessage());
            status_header($exception->getHttpStatus());
            echo esc_html($exception->getMessage());

            return $exception->getHttpStatus();
        }

        return null;
    }

    public function idinProduct(): void
    {
        global $post;

        if (IdinProcessor::isIdin([$post->ID])) {
            include 'templates/idin/cart.php';
        }
    }

    public function idinCart(): void
    {
        if (IdinProcessor::isIdin(IdinProcessor::getCartProductIds())) {
            include 'templates/idin/cart.php';
        }
    }

    public function idinCheckout(): void
    {
        if (IdinProcessor::isIdin(IdinProcessor::getCartProductIds())) {
            include plugin_dir_path(BK_PLUGIN_FILE) . 'templates/idin/checkout.php';
        }
    }

    public function displayBuckarooErrors(): void
    {
        $message = CheckoutError::messageFromRequest();
        if ($message === '') {
            return;
        }

        if (!is_checkout() && !is_wc_endpoint_url() && !is_page('checkout')) {
            return;
        }

        if ($this->isBlocksCheckout()) {
            return;
        }

        if (! wc_has_notice($message, 'error')) {
            wc_add_notice(esc_html($message), 'error');
        }
    }

    private function isBlocksCheckout(): bool
    {
        return function_exists('has_block') && has_block('woocommerce/checkout');
    }

    public function initGatewaysOnCheckout()
    {
        if (! class_exists('WC_Payment_Gateways')) {
            return [];
        }

        $gateways = WC()->payment_gateways()->payment_gateways();
        $payment_methods = [];
        // Express payments refuse a shopper who must log in first (BTI-1874).
        $expressAllowed = ! ExpressCheckoutRules::loginRequired();

        foreach ($gateways as $gateway_id => $gateway) {
            // The checkout data covers every enabled Buckaroo gateway; block
            // compatibility is declared per gateway in registerBuckarooExpressBlocks().
            // Runtime availability (e.g. store currency vs the gateway's supported
            // currencies) is carried by the "available" flag and enforced
            // client-side via canMakePayment in blocks.js, so currency-restricted
            // methods (Swish/Twint/Blik) are never offered at an incompatible
            // checkout.
            if ($this->isBuckarooPayment($gateway_id) && $gateway->enabled === 'yes') {
                $payment_method = [
                    'paymentMethodId' => $gateway_id,
                    'title' => $gateway->get_title(),
                    'description' => $gateway->shouldShowPaymentDescription() ? wp_kses_post($gateway->description) : '',
                    // Translated here, so the Blocks bundle needs no JS catalogue for it.
                    'redirectNotice' => $gateway->getRedirectNoticeHtml(),
                    'image_path' => $gateway->getIcon(),
                    'buckarooImagesUrl' => plugin_dir_url(BK_PLUGIN_FILE) . 'library/buckaroo_images/',
                    'genders' => Helper::getAllGendersForPaymentMethods(),
                    'hasFee' => $this->gatewayHasFee($gateway),
                    'available' => $gateway->isVisibleInCheckout(),
                    'testModeLabel' => $gateway->getTestModeLabel(),
                ];

                if ($gateway_id === 'buckaroo_afterpaynew') {
                    $payment_method['customer_type'] = $gateway->customer_type;
                }
                if ($gateway_id === 'buckaroo_afterpay') {
                    $payment_method['b2b'] = $gateway->b2b;
                    $payment_method['type'] = (new AfterpayOldGateway())->type;
                }
                if (strpos($gateway_id, 'buckaroo_creditcard') === 0) {
                    $payment_method['creditCardIssuers'] = $gateway->getCheckoutCardsList();
                    $payment_method['creditCardMethod'] = $gateway->get_option('creditcardmethod');
                    $payment_method['creditCardIsSecure'] = $this->getCredtCardIsSecure();
                    $payment_method['hostedFieldsTokenUrl'] = HostedFieldsController::tokenUrl();
                }
                if ($gateway_id === BancontactGateway::GATEWAY_ID) {
                    $payment_method['usesHostedFields'] = $gateway->usesHostedFields();
                    $payment_method['hostedFieldsTokenUrl'] = $gateway->usesHostedFields() ? HostedFieldsController::tokenUrl($gateway_id) : '';
                }

                if ($gateway_id === 'buckaroo_applepay') {
                    $payment_method = array_merge(
                        $payment_method,
                        [
                            'showInCheckout' => $expressAllowed
                                && ExpressPlacements::enabledFor($gateway_id, 'checkout')
                                && $gateway::hasRequiredCredentials($gateway->settings),
                            'merchantIdentifier' => $gateway->get_option('merchant_guid'),
                            'buttonStyle' => $gateway->get_option('button_style', 'black'),
                            // Whether Apple Pay is also listed as a standard,
                            // selectable checkout payment method (Part 2).
                            'showAsPaymentMethod' => method_exists($gateway, 'isCheckoutMethodEnabled')
                                && $gateway->isCheckoutMethodEnabled(),
                        ]
                    );
                }

                if ($gateway_id === 'buckaroo_googlepay') {
                    $payment_method = array_merge(
                        $payment_method,
                        [
                            'showInCheckout' => $expressAllowed
                                && ExpressPlacements::enabledFor($gateway_id, 'checkout')
                                && $gateway::hasRequiredCredentials($gateway->settings),
                            'merchantIdentifier' => $gateway->get_option('merchant_guid'),
                            'buttonStyle' => $gateway->get_option('button_style', 'black'),
                            // Whether Google Pay is also listed as a standard,
                            // selectable checkout payment method.
                            'showAsPaymentMethod' => method_exists($gateway, 'isCheckoutMethodEnabled')
                                && $gateway->isCheckoutMethodEnabled(),
                        ]
                    );
                }

                if ($gateway_id === 'buckaroo_paypal') {
                    $expressPages = $gateway->get_option('express', []);
                    $payment_method = array_merge(
                        $payment_method,
                        [
                            'showInCheckout' => $expressAllowed
                                && is_array($expressPages) && in_array(PaypalExpressController::LOCATION_CHECKOUT, $expressPages)
                                && $gateway::hasExpressCredentials($gateway->settings),
                        ]
                    );
                }
                $payment_methods[] = $payment_method;
            }
        }
        wp_localize_script('buckaroo-blocks', 'buckarooGateways', $payment_methods);
        wp_localize_script('buckaroo-blocks', 'buckarooCheckoutError', ['message' => CheckoutError::messageFromRequest()]);

        return $payment_methods;
    }

    /**
     * Whether the gateway has a non-zero, valid payment fee configured.
     *
     * Used by the Blocks checkout to avoid firing the (full WordPress
     * bootstrap) fee-recalculation AJAX request when switching to a method
     * that carries no fee, which is the common case and keeps switching fast.
     */
    private function gatewayHasFee($gateway): bool
    {
        $fee = PaymentFee::parse($gateway->get_option('extrachargeamount', 0));

        return $fee !== null && $fee->hasFee();
    }

    /**
     * Check if payment gateway is ours
     */
    private function isBuckarooPayment(string $name): bool
    {
        return strncmp($name, 'buckaroo', strlen('buckaroo')) === 0;
    }

    private function getCredtCardIsSecure()
    {
        return (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ! empty($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443;
    }

    /**
     * Register Buckaroo blocks support with WooCommerce Blocks.
     *
     * Two things are registered here:
     *
     *  1. One integration per Buckaroo gateway, whose get_name() matches the
     *     gateway id. WooCommerce matches these names against its gateways to
     *     decide block compatibility, so this is what removes the "Incompatible
     *     with block-based checkout" warning in the Site Editor and the "Limited
     *     compatibility" badge on the Payments settings page. Disabled gateways
     *     are registered too: the Payments page reads the registered list once
     *     when it loads, and a method enabled there without a reload must not
     *     show the badge. BuckarooBlocks::is_active() keeps disabled gateways
     *     inactive, so the checkout only loads the enabled ones.
     *
     *  2. The umbrella BuckarooExpressBlocks integration, which continues to
     *     expose the aggregated gateway list consumed by the shared frontend
     *     script for both regular and express payment method registration.
     *
     * @param object $payment_method_registry Payment method registry from WooCommerce Blocks
     */
    public function registerBuckarooExpressBlocks($payment_method_registry)
    {
        if (! class_exists(AbstractPaymentMethodType::class)) {
            return;
        }

        $paymentMethods = $this->initGatewaysOnCheckout();

        // Declare per-gateway block compatibility for every Buckaroo gateway.
        foreach ($this->getBuckarooGatewayIds() as $gatewayId) {
            if ($payment_method_registry->is_registered($gatewayId)) {
                continue;
            }

            $payment_method_registry->register(
                new BuckarooBlocks($gatewayId)
            );
        }

        // Register universal blocks support for all Buckaroo express payment methods.
        if (! $payment_method_registry->is_registered('buckaroo_express_blocks')) {
            $payment_method_registry->register(new BuckarooExpressBlocks($paymentMethods));
        }
    }

    /**
     * Return the ids of every Buckaroo payment gateway, enabled or not.
     *
     * @return string[]
     */
    private function getBuckarooGatewayIds(): array
    {
        if (! class_exists('WC_Payment_Gateways')) {
            return [];
        }

        return array_values(array_filter(
            array_keys(WC()->payment_gateways()->payment_gateways()),
            fn ($gatewayId) => $this->isBuckarooPayment($gatewayId)
        ));
    }
}
