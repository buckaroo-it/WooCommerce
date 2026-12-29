<?php

/**
 * Bancontact card form, shown when the card details are entered in the
 * checkout with Hosted Fields. Bancontact cards have no CVC.
 *
 * @author    Buckaroo <support@buckaroo.nl>
 * @license   MIT https://tldrlegal.com/license/mit-license
 *
 * @link      https://www.buckaroo.eu/
 */

defined('ABSPATH') || exit;

if (! $this->usesHostedFields()) {
    return;
}

$hostedFields = [
    'name' => [__('Cardholder name:', 'wc-buckaroo-bpe-gateway'), 'form-row-wide'],
    'number' => [__('Card number:', 'wc-buckaroo-bpe-gateway'), 'form-row-wide'],
    'expiry' => [__('Expiration date:', 'wc-buckaroo-bpe-gateway'), 'form-row-wide'],
];
?>

<fieldset class="buckaroo-creditcard-fieldset">
    <div class="<?php echo esc_attr($this->id); ?>-hf-error woocommerce-error"></div>

    <?php
    // Same markup as the card form: the iframe is mounted over the inert input.
    foreach ($hostedFields as $field => [$label, $rowClass]) {
        $fieldId = $this->id . '-' . $field;
        ?>
        <p class="form-row <?php echo esc_attr($rowClass); ?> validate-required buckaroo-hosted-field-row">
            <label id="<?php echo esc_attr($fieldId); ?>-label">
                <?php echo esc_html($label); ?>&nbsp;<span class="required" aria-hidden="true">*</span>
            </label>
            <span class="woocommerce-input-wrapper buckaroo-hosted-field">
                <input type="text" class="input-text buckaroo-hosted-field__input" tabindex="-1" aria-hidden="true" readonly>
                <span id="<?php echo esc_attr($fieldId); ?>-wrapper" class="buckaroo-hosted-field__frame"></span>
            </span>
            <span id="<?php echo esc_attr($fieldId); ?>-error" class="buckaroo-hosted-field__error" role="alert"></span>
        </p>
        <?php
    }
    ?>
    <div class="clear"></div>

    <input
        type="hidden"
        id="<?php echo esc_attr($this->id); ?>-encrypted-data"
        name="<?php echo esc_attr($this->id); ?>-encrypted-data"
        class="encryptedCardData input-text">
</fieldset>
