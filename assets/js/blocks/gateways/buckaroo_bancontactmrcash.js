import React, { useEffect, useRef } from 'react';
import { __ } from '@wordpress/i18n';
import { HostedField } from './buckaroo_creditcard';
import { hostedFieldStyling, syncHostedFieldErrors } from '../../shared/hosted-field-styling';

// Bancontact cards have no CVC, so the form has no CVC field.
const FIELDS = ['name', 'number', 'expiry'];
const HOSTED_FIELD_ERROR_IDS = FIELDS.map(field => `bc-${field}-error`);

const loadError = () =>
    __(
        'The card form could not be loaded. Please try again or choose another payment method.',
        'wc-buckaroo-bpe-gateway'
    );

function Bancontact({
    eventRegistration,
    emitResponse,
    locale,
    setErrorMessage,
    gateway: { paymentMethodId, usesHostedFields, hostedFieldsTokenUrl },
}) {
    const { onPaymentSetup } = eventRegistration;
    const sdkClientRef = useRef(null);
    const tokenExpiresAtRef = useRef(null);
    const refreshTimeoutRef = useRef(null);
    const unmountedRef = useRef(false);
    const generationRef = useRef(0);

    async function initializeHostedFields() {
        // A newer run (refresh) or leaving Bancontact makes this run stop at its next step
        const generation = ++generationRef.current;
        const stale = () => unmountedRef.current || generation !== generationRef.current;

        try {
            const now = Date.now();
            const response = await fetch(hostedFieldsTokenUrl, { credentials: 'same-origin' });
            const data = await response.json();

            if (stale()) {
                return;
            }

            if (!response.ok || !data?.access_token || !Number.isFinite(data?.expires_in)) {
                throw new Error('Invalid token response');
            }

            tokenExpiresAtRef.current = now + data.expires_in * 1000;
            clearTimeout(refreshTimeoutRef.current);
            refreshTimeoutRef.current = setTimeout(refreshHostedFields, Math.max(data.expires_in * 1000 - 1000, 0));

            const sdkClient = new BuckarooHostedFieldsSdk.HFClient(data.access_token);
            sdkClient.setLanguage(locale);
            sdkClient.setSupportedServices(['BancontactMrCash']);
            sdkClientRef.current = sdkClient;

            await sdkClient.startSession(event => {
                sdkClient.handleValidation(event, ...HOSTED_FIELD_ERROR_IDS);
                syncHostedFieldErrors(HOSTED_FIELD_ERROR_IDS);
            });

            if (stale()) {
                return;
            }

            const mountingOperations = [
                {
                    mount: sdkClient.mountCardHolderName,
                    wrapper: '#bc-name-wrapper',
                    config: {
                        id: 'bcname',
                        /* translators: Example cardholder name, shown as placeholder in the card form. */
                        placeHolder: __('John Doe', 'wc-buckaroo-bpe-gateway'),
                        labelSelector: '#bc-name-label',
                    },
                },
                {
                    mount: sdkClient.mountCardNumber,
                    wrapper: '#bc-number-wrapper',
                    config: {
                        id: 'bc',
                        placeHolder: '6703 xxxx xxxx xxxx x',
                        labelSelector: '#bc-number-label',
                    },
                },
                {
                    mount: sdkClient.mountExpiryDate,
                    wrapper: '#bc-expiry-wrapper',
                    config: {
                        id: 'bcexpiry',
                        /* translators: Placeholder for the card expiration date: MM is the month, YY the year. */
                        placeHolder: __('MM / YY', 'wc-buckaroo-bpe-gateway'),
                        labelSelector: '#bc-expiry-label',
                    },
                },
            ];

            for (const op of mountingOperations) {
                if (stale()) {
                    return;
                }

                // Drops a frame an older run may still have mounted here
                document.querySelectorAll(`${op.wrapper} iframe`).forEach(el => el.remove());

                const { baseStyling, cardLogoStyling } = hostedFieldStyling(op.wrapper);
                const config = { ...op.config, baseStyling };
                if (op.mount === sdkClient.mountCardNumber) {
                    config.cardLogoStyling = cardLogoStyling;
                }
                await op.mount(op.wrapper, config);
            }

            if (!stale()) {
                setErrorMessage('');
            }
        } catch (error) {
            if (stale()) {
                return;
            }
            console.error(error);
            setErrorMessage(loadError());
        }
    }

    async function refreshHostedFields() {
        if (unmountedRef.current) {
            return;
        }

        document
            .querySelectorAll(FIELDS.map(field => `#bc-${field}-wrapper iframe`).join(', '))
            .forEach(el => el.remove());

        setErrorMessage(
            __('We are refreshing the payment form, because the session has expired.', 'wc-buckaroo-bpe-gateway')
        );

        await initializeHostedFields();
    }

    useEffect(() => {
        unmountedRef.current = false;
        if (usesHostedFields) {
            initializeHostedFields();
        }

        return () => {
            unmountedRef.current = true;
            clearTimeout(refreshTimeoutRef.current);
        };
    }, []);

    useEffect(() => {
        if (!usesHostedFields) {
            return undefined;
        }

        const unsubscribe = onPaymentSetup(async () => {
            if (!sdkClientRef.current) {
                return { type: emitResponse.responseTypes.FAIL, errorMessage: loadError() };
            }

            if (Date.now() > tokenExpiresAtRef.current) {
                await refreshHostedFields();
                return {
                    type: emitResponse.responseTypes.FAIL,
                    errorMessage: __(
                        'Your session has expired. Please reload the page and try again.',
                        'wc-buckaroo-bpe-gateway'
                    ),
                };
            }

            try {
                const paymentToken = await sdkClientRef.current.submitSession();
                if (!paymentToken) {
                    throw new Error(
                        __('Your card details could not be processed. Please try again.', 'wc-buckaroo-bpe-gateway')
                    );
                }

                return {
                    type: emitResponse.responseTypes.SUCCESS,
                    meta: {
                        paymentMethodData: {
                            [`${paymentMethodId}-encrypted-data`]: paymentToken,
                        },
                    },
                };
            } catch (error) {
                console.error(error);
                return {
                    type: emitResponse.responseTypes.FAIL,
                    errorMessage:
                        error?.message ||
                        __('Your card details could not be processed. Please try again.', 'wc-buckaroo-bpe-gateway'),
                };
            }
        });

        return () => unsubscribe();
    }, [onPaymentSetup, paymentMethodId]);

    if (!usesHostedFields) {
        return null;
    }

    return (
        <div className="buckaroo-hosted-fields">
            <HostedField prefix="bc" name="name" label={__('Cardholder name:', 'wc-buckaroo-bpe-gateway')} />
            <HostedField prefix="bc" name="number" label={__('Card number:', 'wc-buckaroo-bpe-gateway')} />
            <HostedField prefix="bc" name="expiry" label={__('Expiration date:', 'wc-buckaroo-bpe-gateway')} />
        </div>
    );
}

export default Bancontact;
