<?php

namespace Buckaroo\Woocommerce\Install\Migration\Versions;

use Buckaroo\Woocommerce\Install\Migration\Migration;

/**
 * The Transfer "Send email" setting now defaults to "Yes". Shops that already
 * have Transfer settings but never saved this field keep "No", so their
 * behaviour does not change on update.
 */
class KeepTransferSendMailOff implements Migration
{
    public $version = '4.12.0';

    public function execute()
    {
        $optionKey = 'woocommerce_buckaroo_transfer_settings';
        $settings = get_option($optionKey);

        if (! is_array($settings) || array_key_exists('sendmail', $settings)) {
            return;
        }

        $settings['sendmail'] = 'FALSE';
        update_option($optionKey, $settings, 'no');
    }
}
