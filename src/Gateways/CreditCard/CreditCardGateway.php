<?php

namespace Buckaroo\Woocommerce\Gateways\CreditCard;

use Buckaroo\Woocommerce\Core\Plugin;
use Buckaroo\Woocommerce\Gateways\AbstractPaymentGateway;
use Buckaroo\Woocommerce\Order\OrderMeta;
use Buckaroo\Woocommerce\Services\Helper;
use WC_Order;

class CreditCardGateway extends AbstractPaymentGateway
{
    public const GATEWAY_ID = 'buckaroo_creditcard';

    public const PAYMENT_CLASS = CreditCardProcessor::class;

    public const REFUND_CLASS = CreditCardRefundProcessor::class;

    public const SHOW_IN_CHECKOUT_FIELD = 'show_in_checkout';

    public $creditCardProvider = [];

    protected $creditcardmethod;

    protected $creditcardpayauthorize;

    public bool $capturable = true;

    protected array $supportedCurrencies = [
        'ARS',
        'AUD',
        'BRL',
        'CAD',
        'CHF',
        'CNY',
        'CZK',
        'DKK',
        'EUR',
        'GBP',
        'HRK',
        'ISK',
        'JPY',
        'LTL',
        'LVL',
        'MXN',
        'NOK',
        'NZD',
        'PLN',
        'RUB',
        'SEK',
        'TRY',
        'USD',
        'ZAR',
    ];

    public static array $cards = [
        'amex_creditcard' => ['gateway_class' => Cards\AmexGateway::class],
        'cartebancaire_creditcard' => ['gateway_class' => Cards\CarteBancaireGateway::class],
        'cartebleuevisa_creditcard' => ['gateway_class' => Cards\CarteBleueVisaGateway::class],
        'dankort_creditcard' => ['gateway_class' => Cards\DankortGateway::class],
        'maestro_creditcard' => ['gateway_class' => Cards\MaestroGateway::class],
        'mastercard_creditcard' => ['gateway_class' => Cards\MastercardGateway::class],
        'nexi_creditcard' => ['gateway_class' => Cards\NexiGateway::class],
        'postepay_creditcard' => ['gateway_class' => Cards\PostePayGateway::class],
        'visa_creditcard' => ['gateway_class' => Cards\VisaGateway::class],
        'visaelectron_creditcard' => ['gateway_class' => Cards\VisaElectronGateway::class],
        'vpay_creditcard' => ['gateway_class' => Cards\VpayGateway::class],
    ];

    public function __construct()
    {
        $this->setParameters();
        $this->setCreditcardIcon();
        $this->has_fields = true;

        parent::__construct();

        $this->addRefundSupport();
        add_action('wp_enqueue_scripts', [$this, 'enqueue_scripts']);

        if (version_compare(WOOCOMMERCE_VERSION, '2.0.0', '>=')) {
            $this->registerControllers();
        }
    }

    private function registerControllers()
    {
        $namespace = 'woocommerce_api_wc_gateway_buckaroo_creditcard';

        add_action("{$namespace}-hosted-fields-token", [HostedFieldsController::class, 'getToken']);
    }


    /**
     * Validate fields
     *
     * @return void;
     */
    public function validate_fields()
    {
        parent::validate_fields();

        $issuer = $this->request->input($this->id . '-creditcard-issuer');

        if (! is_string($issuer) || trim($issuer) === '') {
            wc_add_notice(__('Select a credit or debit card.', 'wc-buckaroo-bpe-gateway'), 'error');
        } elseif ($this->getSubmittedCardIssuer() === null) {
            wc_add_notice(__('Select a valid credit or debit card.', 'wc-buckaroo-bpe-gateway'), 'error');
        }

        if ($this->usesHostedFields()) {
            if ($this->getSubmittedSessionId() === null) {
                wc_add_notice(__('Please complete the card form before proceeding.', 'wc-buckaroo-bpe-gateway'), 'error');
            } else {
                HostedFieldsController::forgetToken();
            }
        }
    }

    /**
     * Card brands that can be paid with through this gateway, as Buckaroo
     * service names: the providers enabled in the gateway settings.
     *
     * @return string[]
     */
    public function getAllowedCardIssuers(): array
    {
        return array_column($this->getCardsList(), 'servicename');
    }

    /**
     * The card brand from the checkout, when it is one of the brands allowed
     * for this gateway.
     */
    public function getSubmittedCardIssuer(): ?string
    {
        $issuer = $this->request->input($this->id . '-creditcard-issuer');

        if (! is_string($issuer)) {
            return null;
        }

        $issuer = strtolower(trim($issuer));

        return in_array($issuer, $this->getAllowedCardIssuers(), true) ? $issuer : null;
    }

    /**
     * The hosted fields session from the checkout, if any.
     */
    public function getSubmittedSessionId(): ?string
    {
        $sessionId = $this->request->input($this->id . '-encrypted-data');

        return is_string($sessionId) && trim($sessionId) !== '' ? $sessionId : null;
    }

    /**
     * Whether card details are entered inline (hosted fields) for this gateway,
     * following the configured card method.
     */
    public function usesHostedFields(): bool
    {
        return ! $this->redirectsToPaymentPage();
    }

    /**
     * Set gateway parameters
     *
     * @return void
     */
    public function setParameters()
    {
        $this->id = self::GATEWAY_ID;
        $this->title = __('Credit and debit card', 'wc-buckaroo-bpe-gateway');
        $this->method_title = 'Buckaroo ' . __('Credit and debit card', 'wc-buckaroo-bpe-gateway');
    }

    /**
     * Set credicard icon
     *
     * @return void
     */
    public function setCreditcardIcon()
    {
        $this->setIcon('svg/creditcards.svg');
    }

    /**
     * Returns true if secure (https), false if not (http)
     */
    public function isSecure()
    {
        return (! empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || ! empty($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443;
    }

    /**
     * Inline card entry needs the encrypt method over https, as in
     * validate_fields(). Anything else goes to Buckaroo.
     *
     * @return bool
     */
    public function redirectsToPaymentPage()
    {
        return $this->get_option('creditcardmethod', 'redirect') !== 'encrypt' || ! $this->isSecure();
    }

    /**
     * Process payment
     *
     * @param  int  $order_id
     * @return callable fn_buckaroo_process_response()
     */
    public function process_payment($order_id)
    {
        $processedPayment = parent::process_payment($order_id);

        if (isset($processedPayment['result']) && $processedPayment['result'] == 'success' && $this->creditcardpayauthorize == 'authorize') {
            OrderMeta::update($order_id, '_wc_order_authorized', 'yes');
            $this->set_order_capture($order_id, 'Creditcard', $this->getSubmittedCardIssuer());
        }

        return $processedPayment;
    }

    public function getAllCards()
    {
        return [
            'amex' => 'American Express',
            'cartebancaire' => 'Carte Bancaire',
            'cartebleuevisa' => 'Carte Bleue',
            'dankort' => 'Dankort',
            'maestro' => 'Maestro',
            'mastercard' => 'Mastercard',
            'nexi' => 'Nexi',
            'postepay' => 'Postepay',
            'visa' => 'Visa',
            'visaelectron' => 'Visa Electron',
            'vpay' => 'Vpay',
        ];
    }

    public function getCardsList()
    {
        $cards = [];
        $cardsDesc = $this->getAllCards();

        if (is_array($this->creditCardProvider)) {
            foreach ($this->creditCardProvider as $value) {
                if (isset($cardsDesc[$value])) {
                    $cards[] = [
                        'servicename' => $value,
                        'displayname' => $cardsDesc[$value],
                    ];
                }
            }
        }

        return $cards;
    }

    /**
     * Separate credit cards are only available in Redirect mode.
     */
    public static function separateCardsAllowed(): bool
    {
        $settings = get_option('woocommerce_buckaroo_creditcard_settings', []);

        return (is_array($settings) ? ($settings['creditcardmethod'] ?? 'redirect') : 'redirect') === 'redirect';
    }

    /**
     * Credit cards shown as separate payment methods in the checkout.
     */
    public function getSeparateCards(): array
    {
        return array_values(array_filter(
            $this->getPickedSeparateCards(),
            fn ($card) => (self::getCardSettings($card)['enabled'] ?? 'no') === 'yes'
        ));
    }

    /**
     * Cards picked under "Show separately in checkout", enabled or not yet: a
     * card picked in a save is only enabled on the next request.
     */
    private function getPickedSeparateCards(): array
    {
        if ($this->id !== self::GATEWAY_ID || ! self::separateCardsAllowed()) {
            return [];
        }

        $picked = $this->get_option(self::SHOW_IN_CHECKOUT_FIELD, []);

        return is_array($picked) ? $picked : [];
    }

    /**
     * Saved settings of a card shown separately, empty when it has none.
     */
    private static function getCardSettings(string $card): array
    {
        $settings = get_option('woocommerce_' . self::GATEWAY_ID . '_' . $card . '_settings', []);

        return is_array($settings) ? $settings : [];
    }

    /**
     * Credit cards for the checkout dropdown, without the separate ones.
     */
    public function getCheckoutCardsList(): array
    {
        $separate = $this->getSeparateCards();

        return array_values(array_filter(
            $this->getCardsList(),
            fn ($card) => ! in_array($card['servicename'], $separate, true)
        ));
    }

    /**
     * Each card shown separately keeps its own transaction mode, so it can
     * stay in Test after this method is set to Live (BTI-2232). Picked cards
     * are checked, not only enabled ones, because WooCommerce shows this
     * page in the same request as the save that picks a card.
     */
    protected function getSettingsWarning(): string
    {
        $links = [];

        foreach ($this->getPickedSeparateCards() as $card) {
            $cardMode = self::getCardSettings($card)['mode'] ?? $this->getMode();
            if (($cardMode === 'test') === $this->isInTestMode()) {
                continue;
            }

            $links[] = sprintf(
                '<a href="%s">%s</a>',
                esc_url(admin_url('admin.php?page=wc-settings&tab=checkout&section=' . self::GATEWAY_ID . '_' . $card)),
                esc_html($this->getAllCards()[$card] ?? $card)
            );
        }

        if ($links === []) {
            return '';
        }

        return sprintf(
            /* translators: %s: List of links to the settings of each card. */
            esc_html__('Cards shown separately in the checkout use their own transaction mode, not the one on this page. These cards use a different transaction mode: %s. Open a card to change it.', 'wc-buckaroo-bpe-gateway'),
            wp_sprintf_l('%l', $links)
        );
    }

    private function allCardsShownSeparately(): bool
    {
        return $this->getSeparateCards() !== [] && $this->getCheckoutCardsList() === [];
    }

    public function is_available()
    {
        return parent::is_available() && ! $this->allCardsShownSeparately();
    }

    public function isVisibleInCheckout(): bool
    {
        return parent::isVisibleInCheckout() && ! $this->allCardsShownSeparately();
    }

    /**
     * Add fields to the form_fields() array, specific to this page.
     */
    public function init_form_fields()
    {
        parent::init_form_fields();

        $this->form_fields['creditcardmethod'] = [
            'title' => __('Credit and debit card method', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Redirect customers to Buckaroo, or let them enter their card details directly in the checkout. Entering card details in the checkout requires SSL.', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                /* translators: Card method option: customers are redirected to Buckaroo to enter their card details. */
                'redirect' => __('Redirect', 'wc-buckaroo-bpe-gateway'),
                /* translators: Card method option: customers enter their card details in the checkout. Hosted Fields is a Buckaroo product name. */
                'encrypt' => __('Inline (Hosted Fields)', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => 'redirect',
            'desc_tip' => __('Check with Buckaroo whether Hosted Fields is enabled for your account, otherwise transactions will fail. If in doubt, contact Buckaroo support.', 'wc-buckaroo-bpe-gateway'),

        ];
        $this->form_fields['creditcardpayauthorize'] = [
            'title' => __('Credit and debit card flow', 'wc-buckaroo-bpe-gateway'),
            'type' => 'select',
            'description' => __('Choose whether payments are captured immediately (Pay) or authorized first and captured later (Authorize).', 'wc-buckaroo-bpe-gateway'),
            'options' => [
                'pay' => _x('Pay', 'payment flow option', 'wc-buckaroo-bpe-gateway'),
                'authorize' => _x('Authorize', 'payment flow option', 'wc-buckaroo-bpe-gateway'),
            ],
            'default' => 'pay',
        ];
        $this->form_fields['hosted_fields_client_id'] = [
            'title' => __('Buckaroo Hosted Fields Client ID', 'wc-buckaroo-bpe-gateway'),
            'type' => 'password',
            'description' => wp_kses(
                sprintf(
                    /* translators: 1: opening link to Token registration, 2: closing link. */
                    __('Enter your Hosted Fields Client ID. Create or look up your credentials in Buckaroo Plaza under Configuration → %1$sToken registration%2$s.', 'wc-buckaroo-bpe-gateway'),
                    sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">', esc_url('https://plaza.buckaroo.nl/Configuration/TokenApi/Applications')),
                    '</a>'
                ),
                ['a' => ['href' => [], 'target' => [], 'rel' => []]]
            ),
        ];
        $this->form_fields['hosted_fields_client_secret'] = [
            'title' => __('Buckaroo Hosted Fields Client Secret', 'wc-buckaroo-bpe-gateway'),
            'type' => 'password',
            'description' => wp_kses(
                sprintf(
                    /* translators: 1: opening link to Token registration, 2: closing link. */
                    __('Enter your Hosted Fields Client Secret. Create or look up your credentials in Buckaroo Plaza under Configuration → %1$sToken registration%2$s.', 'wc-buckaroo-bpe-gateway'),
                    sprintf('<a href="%s" target="_blank" rel="noopener noreferrer">', esc_url('https://plaza.buckaroo.nl/Configuration/TokenApi/Applications')),
                    '</a>'
                ),
                ['a' => ['href' => [], 'target' => [], 'rel' => []]]
            ),
        ];
        $this->form_fields['AllowedProvider'] = [
            'title' => __('Allowed card providers', 'wc-buckaroo-bpe-gateway'),
            'type' => 'multiselect',
            'options' => $this->getAllCards(),
            'description' => __('Select which credit or debit card providers are shown to customers.', 'wc-buckaroo-bpe-gateway'),
            'default' => array_keys($this->getCardsList()),
        ];
        $this->form_fields[self::SHOW_IN_CHECKOUT_FIELD] = [
            'title' => __('Show separately in checkout', 'wc-buckaroo-bpe-gateway'),
            'type' => 'multiselect',
            /* translators: Option: no card is shown separately in the checkout. */
            'options' => array_merge(['' => __('None', 'wc-buckaroo-bpe-gateway')], $this->getAllCards()),
            'description' => __('Select which credit or debit card providers will be shown separately in the checkout.', 'wc-buckaroo-bpe-gateway'),
            'default' => [],
        ];
    }

    public function enqueue_scripts()
    {
        if (class_exists('WC_Order') && is_checkout()) {
            wp_enqueue_script(
                'buckaroo_hosted_fields',
                'https://hostedfields-externalapi.prod-pci.buckaroo.io/v1/sdk',
                [],
                Plugin::VERSION,
                true
            );
        }
    }

    /** {@inheritDoc} */
    public function process_admin_options()
    {
        parent::process_admin_options();
        $this->after_admin_options_update();
    }

    /**
     * Do code after admin options update
     *
     * @return void
     */
    public function after_admin_options_update()
    {
        set_transient('buckaroo_creditcard_updated', true);
    }

    /**
     * Save only creditcards that are allowed
     *
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    public function validate_show_in_checkout_field($key, $value)
    {
        $allowed = $this->settings['AllowedProvider'];
        if (is_array($value)) {
            return array_filter(
                $value,
                function ($provider) use ($allowed) {
                    return in_array($provider, $allowed);
                }
            );
        }

        return $value;
    }

    /**  {@inheritDoc} */
    protected function setProperties()
    {
        parent::setProperties();
        $this->creditCardProvider = $this->get_option('AllowedProvider', []);
        $this->creditcardmethod = $this->get_option('creditcardmethod', 'redirect');
        $this->creditcardpayauthorize = $this->get_option('creditcardpayauthorize', 'Pay');
    }

    public function canShowCaptureForm($order): bool
    {
        $order = Helper::resolveOrder($order);

        if (! $order instanceof WC_Order) {
            return false;
        }

        return $this->creditcardpayauthorize == 'authorize' && OrderMeta::get($order, '_wc_order_authorized') == 'yes';
    }
}
