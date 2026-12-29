import { test } from 'node:test';
import assert from 'node:assert/strict';
import { getCheckoutFailResponse } from '../assets/js/blocks/utils/utils.js';

const emitResponse = {
    responseTypes: { SUCCESS: 'success', FAIL: 'failure', ERROR: 'error' },
    noticeContexts: { PAYMENTS: 'wc/payment', CHECKOUT: 'wc/checkout' },
};
const fallback = 'Er is een fout opgetreden. Probeer het opnieuw.';

test('shows the error message from the payment details', () => {
    const response = getCheckoutFailResponse(
        {
            message: '',
            paymentStatus: 'failure',
            paymentDetails: { errorMessage: 'The card was declined.' },
        },
        emitResponse,
        fallback
    );

    assert.deepEqual(response, {
        type: 'failure',
        message: 'The card was declined.',
        messageContext: 'wc/payment',
    });
});

test('leaves an error message from the checkout response to WooCommerce, so it is shown once', () => {
    const response = getCheckoutFailResponse(
        {
            message: 'Please enter a valid IBAN.',
            paymentStatus: 'not set',
            paymentDetails: {},
        },
        emitResponse,
        fallback
    );

    assert.equal(response, true);
});

test('shows the fallback message when the response has no error message', () => {
    const expected = {
        type: 'failure',
        message: fallback,
        messageContext: 'wc/payment',
    };

    assert.deepEqual(
        getCheckoutFailResponse(
            {
                message: '',
                paymentStatus: 'failure',
                paymentDetails: { result: 'failure' },
            },
            emitResponse,
            fallback
        ),
        expected
    );
    assert.deepEqual(getCheckoutFailResponse(undefined, emitResponse, fallback), expected);
});
