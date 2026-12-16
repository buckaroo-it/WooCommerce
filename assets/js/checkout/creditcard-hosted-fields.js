import { __ } from '@wordpress/i18n';
import { hostedFieldStyling, syncHostedFieldErrors } from '../shared/hosted-field-styling';

const BANCONTACT_ID = 'buckaroo_bancontactmrcash';

// Card form with Hosted Fields for the card gateways and Bancontact.
// Bancontact cards have no CVC, so that form has no CVC field.
class BuckarooCreditCardsHostedFields {
    constructor() {
        this.form = jQuery('form[name=checkout]');
        this.sdkClient = null;
        this.tokenExpiresAt = null;
        this.paymentMethodId = 'buckaroo_creditcard';
        this.isSubmitting = false;
        this.fieldSelectors = [];
        this.refreshTimeout = null;
        this.generation = 0;
        this.mountedMethodId = null;
        this.sessionSubmitted = false;
    }

    async initialize() {
        // A newer run makes this one stop, so overlapping checkout updates mount the form once
        const generation = ++this.generation;
        const stale = () => generation !== this.generation;
        this.mountedMethodId = null;

        try {
            const token = await this.fetchToken();

            // Only the current run may touch the shared state
            if (stale() || !token) return false;

            this.tokenExpiresAt = Date.now() + token.expiresIn * 1000;
            this.scheduleTokenRefresh(token.expiresIn);

            await this.setupSDK(token.accessToken);
            if (stale()) return false;

            await this.mountHostedFields();
            if (stale()) return false;

            this.mountedMethodId = this.paymentMethodId;
            return true;
        } catch (error) {
            if (stale()) return false;
            console.error('Hosted fields initialization failed:', error);
            this.showError(
                __(
                    'The card form could not be loaded. Please try again or choose another payment method.',
                    'wc-buckaroo-bpe-gateway'
                )
            );
            return false;
        }
    }

    isBancontact() {
        return this.paymentMethodId === BANCONTACT_ID;
    }

    fieldNames() {
        return this.isBancontact() ? ['name', 'number', 'expiry'] : ['name', 'number', 'expiry', 'cvc'];
    }

    // Returns null when the gateway is set to redirect
    async fetchToken() {
        const tokenUrl = this.isBancontact()
            ? buckaroo_global.bancontactHostedFieldsTokenUrl
            : buckaroo_global.hostedFieldsTokenUrl;
        const tokenResponse = await fetch(tokenUrl, { credentials: 'same-origin' });

        const tokenData = await tokenResponse.json();

        if (tokenData?.error === 'uses_redirect') {
            return null;
        }

        if (!tokenResponse.ok || !tokenData?.access_token || !Number.isFinite(tokenData?.expires_in)) {
            throw new Error('Invalid token response');
        }
        return { accessToken: tokenData.access_token, expiresIn: tokenData.expires_in };
    }

    async setupSDK(token) {
        this.sdkClient = new BuckarooHostedFieldsSdk.HFClient(token);
        this.sdkClient.setLanguage(buckaroo_global.locale);
        this.sdkClient.setSupportedServices(this.getSupportedServices());
        const errorIds = this.fieldNames().map(field => `${this.paymentMethodId}-${field}-error`);
        await this.sdkClient.startSession(event => {
            this.sdkClient.handleValidation(event, ...errorIds);
            syncHostedFieldErrors(errorIds);
        });
    }

    getSupportedServices() {
        if (this.isBancontact()) {
            return ['BancontactMrCash'];
        }

        const mapIssuer = issuer => {
            const mapping = {
                amex: 'Amex',
                maestro: 'Maestro',
                mastercard: 'MasterCard',
                visa: 'Visa',
            };
            return mapping[issuer.servicename] || issuer.servicename;
        };

        const services =
            this.paymentMethodId === 'buckaroo_creditcard'
                ? buckaroo_global.creditCardIssuers
                : [
                      {
                          servicename: this.paymentMethodId.replace('buckaroo_creditcard_', ''),
                      },
                  ];

        return services.map(mapIssuer);
    }

    async mountHostedFields() {
        const selector = field => `#${this.paymentMethodId}-${field}-wrapper`;

        const allFields = [
            {
                name: 'name',
                selector: selector('name'),
                mount: this.sdkClient.mountCardHolderName,
                config: {
                    id: 'ccname',
                    /* translators: Example cardholder name, shown as placeholder in the card form. */
                    placeHolder: __('John Doe', 'wc-buckaroo-bpe-gateway'),
                    labelSelector: `#${this.paymentMethodId}-name-label`,
                },
            },
            {
                name: 'number',
                selector: selector('number'),
                mount: this.sdkClient.mountCardNumber,
                config: {
                    id: 'ccnumber',
                    placeHolder: this.isBancontact() ? '6703 xxxx xxxx xxxx x' : '4111 1111 1111 1111',
                    labelSelector: `#${this.paymentMethodId}-number-label`,
                },
            },
            {
                name: 'expiry',
                selector: selector('expiry'),
                mount: this.sdkClient.mountExpiryDate,
                config: {
                    id: 'ccexpiry',
                    /* translators: Placeholder for the card expiration date: MM is the month, YY the year. */
                    placeHolder: __('MM / YY', 'wc-buckaroo-bpe-gateway'),
                    labelSelector: `#${this.paymentMethodId}-expiry-label`,
                },
            },
            {
                name: 'cvc',
                selector: selector('cvc'),
                mount: this.sdkClient.mountCvc,
                config: {
                    id: 'cccvc',
                    placeHolder: '123',
                    labelSelector: `#${this.paymentMethodId}-cvc-label`,
                },
            },
        ];

        const fields = allFields.filter(field => this.fieldNames().includes(field.name));
        this.fieldSelectors = fields.map(field => field.selector);
        // Drops frames an earlier run mounted into the same form
        this.fieldSelectors.forEach(selector => jQuery(selector).find('iframe').remove());

        await Promise.all(
            fields.map(field => {
                const { baseStyling, cardLogoStyling } = hostedFieldStyling(field.selector);
                const config = { ...field.config, baseStyling };
                if (field.mount === this.sdkClient.mountCardNumber) {
                    config.cardLogoStyling = cardLogoStyling;
                }
                return field.mount(field.selector, config);
            })
        );
    }

    scheduleTokenRefresh(expiresIn) {
        if (!Number.isFinite(expiresIn) || expiresIn <= 1) return;
        clearTimeout(this.refreshTimeout);
        const refreshTime = expiresIn * 1000 - 1000;
        this.refreshTimeout = setTimeout(() => this.refreshToken(), refreshTime);
    }

    async refreshToken() {
        try {
            this.fieldSelectors.forEach(selector => jQuery(selector).find('iframe').remove());
            await this.initialize();
        } catch (error) {
            console.error('Token refresh failed:', error);
            this.showError(
                __(
                    'The card form could not be loaded. Please try again or choose another payment method.',
                    'wc-buckaroo-bpe-gateway'
                )
            );
        }
    }

    async handleFormSubmit() {
        if (!this.sdkClient) {
            throw new Error(
                __(
                    'The card form could not be loaded. Please try again or choose another payment method.',
                    'wc-buckaroo-bpe-gateway'
                )
            );
        }

        if (Date.now() > this.tokenExpiresAt) {
            try {
                await this.refreshToken();
            } catch (error) {
                throw new Error(
                    __('Your session has expired. Please reload the page and try again.', 'wc-buckaroo-bpe-gateway')
                );
            }
        }

        try {
            if (!this.isBancontact()) {
                this.setFormIssuer(this.sdkClient.getService());
            }

            const paymentToken = await this.sdkClient.submitSession();
            this.setFormEncryptedData(paymentToken);

            return true;
        } catch (error) {
            throw new Error(
                error.message ||
                    __('Your card details could not be processed. Please try again.', 'wc-buckaroo-bpe-gateway')
            );
        }
    }

    setFormEncryptedData(token) {
        this.form.find(`[name="${this.paymentMethodId}-encrypted-data"]`).val(token);
    }

    setFormIssuer(issuer) {
        this.form.find(`[name="${this.paymentMethodId}-creditcard-issuer"]`).val(issuer);
    }

    showError(message) {
        const $error = this.form.find(`.${this.paymentMethodId}-hf-error`);
        $error.text(message);
        jQuery('html, body').animate({ scrollTop: $error.offset().top - 100 }, 500);
        jQuery(document.body).trigger('checkout_error');
    }

    // WooCommerce keeps the payment box when an update leaves it unchanged, frames included
    isMounted(paymentMethod) {
        return (
            paymentMethod === this.mountedMethodId &&
            this.fieldSelectors.length > 0 &&
            this.fieldSelectors.every(selector => jQuery(selector).find('iframe').length > 0)
        );
    }

    selectedPaymentMethod() {
        return jQuery('[name="payment_method"]:checked').val() || '';
    }

    listen() {
        jQuery('body').on('updated_checkout', async () => {
            const paymentMethod = this.selectedPaymentMethod();
            // Bancontact only renders the card form in Hosted Fields mode
            const bancontactForm = document.getElementById(`${BANCONTACT_ID}-number-wrapper`);
            if (paymentMethod.includes('buckaroo_creditcard') || (paymentMethod === BANCONTACT_ID && bancontactForm)) {
                if (this.isMounted(paymentMethod)) return;

                this.paymentMethodId = paymentMethod;
                const result = await this.initialize();

                if (!result) return;

                const formHandlerEvent = `checkout_place_order_${this.paymentMethodId}`;
                this.form.off(formHandlerEvent).on(formHandlerEvent, e => {
                    // The card session is ready: let WooCommerce place the order
                    if (this.sessionSubmitted) return true;

                    e.preventDefault();

                    if (this.isSubmitting) return false;

                    this.isSubmitting = true;

                    this.handleFormSubmit()
                        .then(() => {
                            this.isSubmitting = false;
                            // WooCommerce runs this handler synchronously, so the flag only covers this submit
                            this.sessionSubmitted = true;
                            try {
                                this.form.trigger('submit');
                            } finally {
                                this.sessionSubmitted = false;
                            }
                        })
                        .catch(error => {
                            this.isSubmitting = false;
                            this.showError(error.message);
                        });

                    return false;
                });
            }
        });
    }
}

export default BuckarooCreditCardsHostedFields;
