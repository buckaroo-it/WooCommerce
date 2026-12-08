<?php

/*
Plugin Name: Buckaroo Payments for WooCommerce
Plugin URI: https://www.buckaroo.nl
Author: Buckaroo
Author URI: https://www.buckaroo.nl
Description: WooCommerce payment gateway for iDEAL, Bancontact, Klarna, PayPal, credit cards and more, powered by Buckaroo.
Version: 4.11.0
WC requires at least: 5.0
WC tested up to: 11.3.1
Text Domain: wc-buckaroo-bpe-gateway
Domain Path: /languages
License: GPLv2 or later
License URI: http://www.gnu.org/licenses/gpl-2.0.html
*/

defined('ABSPATH') || exit;

if (! defined('BK_PLUGIN_FILE')) {
    define('BK_PLUGIN_FILE', __FILE__);
}

add_action(
    'plugins_loaded',
    function () {
        require_once __DIR__ . '/vendor/autoload.php';

        (new Buckaroo\Woocommerce\Core\Plugin())->init();
    },
    -1
);

/*
 * Registered here, while the plugin file is loaded on the activation request:
 * hooks added from plugins_loaded are too late for it. Without WooCommerce the
 * install runs on a later request instead (Install::installUntrackedInstalation()).
 */
register_activation_hook(
    __FILE__,
    function () {
        if (! class_exists('WooCommerce')) {
            return;
        }

        require_once __DIR__ . '/vendor/autoload.php';

        Buckaroo\Woocommerce\Install\Install::install();
    }
);

/*
 * Declare compatibility with the WooCommerce Cart & Checkout Blocks feature.
 *
 * Without this declaration WooCommerce lists the plugin under the "incompatible"
 * extensions for the `cart_checkout_blocks` feature (see the WooCommerce Checkout
 * block "incompatibleExtensions" data), which is what triggers the Site Editor
 * notice suggesting merchants switch back to the Classic Checkout. The Buckaroo
 * gateways fully support the block checkout, so this declaration is correct.
 *
 * Order meta goes through Buckaroo\Woocommerce\Order\OrderMeta and older data is
 * copied across by MigrateOrderMetaToHpos, so `custom_order_tables` is declared too.
 */
add_action(
    'before_woocommerce_init',
    function () {
        if (class_exists(\Automattic\WooCommerce\Utilities\FeaturesUtil::class)) {
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'cart_checkout_blocks',
                BK_PLUGIN_FILE,
                true
            );
            \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
                'custom_order_tables',
                BK_PLUGIN_FILE,
                true
            );
        }
    }
);
