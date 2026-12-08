<?php

/**
 * The Template for displaying afterpay tos gateway template
 * php version 7.2
 *
 * @category  Payment_Gateways
 *
 * @author    Buckaroo <support@buckaroo.nl>
 * @copyright 2021 Copyright (c) Buckaroo B.V.
 * @license   MIT https://tldrlegal.com/license/mit-license
 *
 * @version   GIT: 2.25.0
 *
 * @link      https://www.buckaroo.eu/
 */

defined('ABSPATH') || exit;

$section_id = str_replace('_', '-', $this->id);

woocommerce_form_field(
    $section_id . '-birthdate',
    [
        'type' => 'text',
        /* translators: DD-MM-YYYY is the date format. Keep the day-month-year order. */
        'label' => __('Date of birth (DD-MM-YYYY):', 'wc-buckaroo-bpe-gateway'),
        /* translators: Placeholder of the date of birth field. Keep the day-month-year order. */
        'placeholder' => __('DD-MM-YYYY', 'wc-buckaroo-bpe-gateway'),
        'required' => true,
        'maxlength' => 250,
        'autocomplete' => 'off',
        'class' => ['form-row-wide'],
    ]
);
