/**
 * Behaviour for the Buckaroo admin settings screens.
 *
 * This behaviour is inert when its elements are absent, so this file is safe to
 * enqueue on any admin page. Field ids come from wp_localize_script rather than
 * being echoed into the markup.
 */
(function () {
    'use strict';

    /** Only reveal the hosted-fields credentials when that method is selected, per gateway. */
    function initHostedFieldsRows() {
        var configs = (window.buckarooAdminSettings || {}).hostedFields;
        if (!configs) {
            return;
        }

        [].concat(configs).forEach(initHostedFieldsToggle);
    }

    function initHostedFieldsToggle(fields) {
        var select = fields && document.getElementById(fields.select);
        if (!select) {
            return;
        }

        function toggleRows() {
            var isHostedFields = select.value === 'encrypt';

            [fields.clientId, fields.clientSecret].forEach(function (id) {
                var field = document.getElementById(id);
                var row = field ? field.closest('tr') : null;
                if (row) {
                    row.style.display = isHostedFields ? '' : 'none';
                }
            });
        }

        toggleRows();
        select.addEventListener('change', toggleRows);
    }

    /** On phones the section menu scrolls sideways; keep the current section in view. */
    function scrollCurrentSectionIntoView() {
        var current = document.querySelector('ul.subsubsub a.current[href*="tab=buckaroo_settings"]');
        var menu = current && current.closest('ul.subsubsub');
        if (!menu || menu.scrollWidth <= menu.clientWidth) {
            return;
        }

        var item = current.parentElement;
        menu.scrollLeft = item.offsetLeft - menu.offsetLeft - (menu.clientWidth - item.offsetWidth) / 2;
    }

    /**
     * Log search on the Reports page. WooCommerce wraps the page in its settings
     * form, so the search builds a link instead of submitting a form.
     */
    function initLogSearch() {
        var toolbar = document.querySelector('[data-bk-logs-search]');
        if (!toolbar) {
            return;
        }

        var input = toolbar.querySelector('input[type="search"]');
        var button = toolbar.querySelector('.bk-logs-search .button');

        function search() {
            var url = new URL(toolbar.getAttribute('data-bk-logs-search'), window.location.href);
            var query = input.value.trim();
            if (query) {
                url.searchParams.set('s', query);
            } else {
                url.searchParams.delete('s');
            }
            window.location.href = url.toString();
        }

        button.addEventListener('click', search);
        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter') {
                event.preventDefault();
                search();
            }
        });
        // Clearing with the search field's "x" shows everything again
        input.addEventListener('search', function () {
            if (input.value === '') {
                search();
            }
        });
    }

    /**
     * The "Enabled" toggles on the Payment Methods page. WooCommerce's own handler
     * only works inside its gateway table, so this posts to the same AJAX action
     * with the nonce WooCommerce gives shop managers.
     */
    function initGatewayToggles() {
        var nonce = ((window.woocommerce_admin || {}).nonces || {}).gateway_toggle;
        if (!nonce) {
            return;
        }

        document
            .querySelectorAll('.buckaroo-gateway-list .wc-payment-gateway-method-toggle-enabled')
            .forEach(function (link) {
                link.addEventListener('click', function (event) {
                    event.preventDefault();
                    toggleGateway(link, nonce);
                });
            });
    }

    function toggleGateway(link, nonce) {
        var toggle = link.querySelector('.woocommerce-input-toggle');
        if (toggle.classList.contains('woocommerce-input-toggle--loading')) {
            return;
        }
        toggle.classList.add('woocommerce-input-toggle--loading');

        var card = link.closest('.buckaroo-gateway-list__card');
        var body = new URLSearchParams({
            action: 'woocommerce_toggle_gateway_enabled',
            security: nonce,
            gateway_id: card.getAttribute('data-gateway_id'),
        });

        // Setup needed or a failed request: open the method's settings instead
        function openSettings() {
            window.location.href = link.getAttribute('href');
        }

        fetch(window.ajaxurl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (response) {
                return response.json();
            })
            .then(function (result) {
                if (result.success) {
                    showGatewayState(card, link, toggle, result.data === true);
                } else if (result.data === 'needs_setup') {
                    openSettings();
                } else {
                    window.location.reload();
                }
            })
            .catch(openSettings);
    }

    function showGatewayState(card, link, toggle, enabled) {
        var label = link.getAttribute(enabled ? 'data-enabled-label' : 'data-disabled-label');
        link.setAttribute('title', label);
        link.setAttribute('aria-label', label);
        toggle.textContent = toggle.getAttribute(enabled ? 'data-enabled-text' : 'data-disabled-text');
        toggle.classList.remove(
            'woocommerce-input-toggle--loading',
            'woocommerce-input-toggle--enabled',
            'woocommerce-input-toggle--disabled'
        );
        toggle.classList.add(enabled ? 'woocommerce-input-toggle--enabled' : 'woocommerce-input-toggle--disabled');

        var pill = card.querySelector('.bk-status-pill');
        var enabledClass = pill.getAttribute('data-enabled-class');
        pill.classList.remove(enabledClass, 'bk-status--disabled');
        pill.classList.add(enabled ? enabledClass : 'bk-status--disabled');
        pill.querySelector('.bk-status-pill-label').textContent = pill.getAttribute(
            enabled ? 'data-enabled-label' : 'data-disabled-label'
        );
    }

    function init() {
        initHostedFieldsRows();
        scrollCurrentSectionIntoView();
        initLogSearch();
        initGatewayToggles();
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
