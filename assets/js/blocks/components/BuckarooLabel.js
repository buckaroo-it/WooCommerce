import { __, sprintf } from '@wordpress/i18n';

function BuckarooLabel({ imagePath, title, testModeLabel }) {
    return (
        <div className="buckaroo_method_block">
            <span className="buckaroo_method_block_title">{title}</span>
            {testModeLabel && <span className="buckaroo-testmode-badge">{testModeLabel}</span>}
            <img
                className="buckaroo_method_block_img"
                src={imagePath}
                alt={sprintf(
                    /* translators: %s: payment method name */
                    __('Payment method %s', 'wc-buckaroo-bpe-gateway'),
                    title
                )}
            />
        </div>
    );
}

export default BuckarooLabel;
