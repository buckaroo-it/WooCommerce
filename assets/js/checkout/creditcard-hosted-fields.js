import { __ } from '@wordpress/i18n';
import { hostedFieldStyling, syncHostedFieldErrors } from '../shared/hosted-field-styling';

class BuckarooCreditCardsHostedFields {
    constructor() {
        this.form = jQuery('form[name=checkout]');
        this.sdkClient = null;
        this.tokenExpiresAt = null;
        this.paymentMethodId = 'buckaroo_creditcard';
        this.isSubmitting = false;
        this.fieldSelectors = [];
        this.refreshTimeout = null;
        this.skipHostedFields = false;
    }

    async initialize() {
        try {
            const token = await this.fetchToken();

            if (this.skipHostedFields) return false;

            await this.setupSDK(token);
            await this.mountHostedFields();

            return true;
        } catch (error) {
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

    async fetchToken() {
        const tokenResponse = await fetch(buckaroo_global.hostedFieldsTokenUrl, { credentials: 'same-origin' });

        const tokenData = await tokenResponse.json();

        if (tokenData?.error === 'uses_redirect') {
            this.skipHostedFields = true;
            return null;
        }

        if (!tokenResponse.ok || !tokenData?.access_token || !Number.isFinite(tokenData?.expires_in)) {
            throw new Error('Invalid token response');
        }
        this.tokenExpiresAt = Date.now() + tokenData.expires_in * 1000;
        this.scheduleTokenRefresh(tokenData.expires_in);
        return tokenData.access_token;
    }

    async setupSDK(token) {
        this.sdkClient = new BuckarooHostedFieldsSdk.HFClient(token);
        this.sdkClient.setLanguage(buckaroo_global.locale);
        this.sdkClient.setSupportedServices(this.getSupportedServices());
        const errorIds = ['name', 'number', 'expiry', 'cvc'].map(field => `${this.paymentMethodId}-${field}-error`);
        await this.sdkClient.startSession(event => {
            this.sdkClient.handleValidation(event, ...errorIds);
            syncHostedFieldErrors(errorIds);
        });
    }

    getSupportedServices() {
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
        this.fieldSelectors = [
            `#${this.paymentMethodId}-name-wrapper`,
            `#${this.paymentMethodId}-number-wrapper`,
            `#${this.paymentMethodId}-expiry-wrapper`,
            `#${this.paymentMethodId}-cvc-wrapper`,
        ];

        const fields = [
            {
                selector: this.fieldSelectors[0],
                mount: this.sdkClient.mountCardHolderName,
                config: {
                    id: 'ccname',
                    /* translators: Example cardholder name, shown as placeholder in the card form. */
                    placeHolder: __('John Doe', 'wc-buckaroo-bpe-gateway'),
                    labelSelector: `#${this.paymentMethodId}-name-label`,
                },
            },
            {
                selector: this.fieldSelectors[1],
                mount: this.sdkClient.mountCardNumber,
                config: {
                    id: 'ccnumber',
                    placeHolder: '4111 1111 1111 1111',
                    labelSelector: `#${this.paymentMethodId}-number-label`,
                },
            },
            {
                selector: this.fieldSelectors[2],
                mount: this.sdkClient.mountExpiryDate,
                config: {
                    id: 'ccexpiry',
                    /* translators: Placeholder for the card expiration date: MM is the month, YY the year. */
                    placeHolder: __('MM / YY', 'wc-buckaroo-bpe-gateway'),
                    labelSelector: `#${this.paymentMethodId}-expiry-label`,
                },
            },
            {
                selector: this.fieldSelectors[3],
                mount: this.sdkClient.mountCvc,
                config: {
                    id: 'cccvc',
                    placeHolder: '123',
                    labelSelector: `#${this.paymentMethodId}-cvc-label`,
                },
            },
        ];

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
            const issuer = this.sdkClient.getService();
            this.setFormIssuer(issuer);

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

    selectedPaymentMethod() {
        return jQuery('[name="payment_method"]:checked').val() || '';
    }

    listen() {
        jQuery('body').on('updated_checkout', async () => {
            const paymentMethod = this.selectedPaymentMethod();
            if (paymentMethod.includes('buckaroo_creditcard')) {
                this.paymentMethodId = paymentMethod;
                const result = await this.initialize();

                if (!result) return;

                const formHandlerEvent = `checkout_place_order_${this.paymentMethodId}`;
                this.form.off(formHandlerEvent).on(formHandlerEvent, e => {
                    e.preventDefault();

                    if (this.isSubmitting) return false;

                    this.isSubmitting = true;

                    this.handleFormSubmit()
                        .then(() => {
                            this.form.trigger('submit');
                        })
                        .catch(error => {
                            this.showError(error.message);
                        })
                        .finally(() => {
                            this.isSubmitting = false;
                        });

                    return false;
                });
            }
        });
    }
}

export default BuckarooCreditCardsHostedFields;
