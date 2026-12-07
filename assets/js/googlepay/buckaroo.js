import { __ } from '@wordpress/i18n';
import Woocommerce from './woocommerce.js';

export default class Buckaroo {
    constructor() {
        this.woocommerce = new Woocommerce();
    }

    createTransaction(payment_data, total_price, selected_shipping_method, items) {
        // Fetched now rather than printed in the page, so a cached page still gets a valid nonce.
        const storeInformation = this.woocommerce.getStoreInformation();

        jQuery
            .ajax({
                url: '/?wc-api=WC_Gateway_Buckaroo_googlepay-create-transaction',
                method: 'post',
                data: {
                    security: storeInformation.create_transaction_nonce || '',
                    selected_shipping_method,
                    paymentData: payment_data,
                    amount: total_price,
                    items,
                },
                dataType: 'json',
                async: false,
            })
            .done(buckaroo_response => {
                if (buckaroo_response.result == 'success') {
                    window.location.replace(buckaroo_response.redirect);
                } else {
                    let errorMessage = __(
                        'Something went wrong while processing your payment.',
                        'wc-buckaroo-bpe-gateway'
                    );
                    if (buckaroo_response.message) {
                        errorMessage = buckaroo_response.message;
                    }

                    this.woocommerce.displayErrorMessage(errorMessage);
                }
            })
            .fail(() => {
                this.woocommerce.displayErrorMessage(
                    __('Something went wrong while processing your payment.', 'wc-buckaroo-bpe-gateway')
                );
            });
    }
}
