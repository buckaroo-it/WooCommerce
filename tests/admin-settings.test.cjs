// Tests for library/js/admin-settings.js, run with `node --test tests/`.
// The script only needs a few DOM calls, so a small fake DOM is enough.
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const SCRIPT = require.resolve('../library/js/admin-settings.js');
const SOURCE = fs.readFileSync(SCRIPT, 'utf8');

function element(props = {}) {
    const listeners = {};
    const classes = new Set(props.classes || []);
    delete props.classes;
    const node = {
        style: {},
        value: '',
        textContent: '',
        attributes: {},
        classList: {
            add: (...names) => names.forEach(name => classes.add(name)),
            remove: (...names) => names.forEach(name => classes.delete(name)),
            contains: name => classes.has(name),
            toArray: () => [...classes].sort(),
        },
        children: {},
        parent: null,
        addEventListener(type, handler) {
            (listeners[type] = listeners[type] || []).push(handler);
        },
        dispatch(type, event = {}) {
            (listeners[type] || []).forEach(handler => handler(event));
        },
        listenerCount(type) {
            return (listeners[type] || []).length;
        },
        closest(selector) {
            for (let node = this.parent; node; node = node.parent) {
                if (node.matches === selector) {
                    return node;
                }
            }
            return null;
        },
        getAttribute(name) {
            return this.attributes[name];
        },
        setAttribute(name, value) {
            this.attributes[name] = value;
        },
        querySelector(selector) {
            return this.children[selector] || null;
        },
    };

    // Given properties win, so the fake document can bring its own lookups
    return Object.assign(node, props);
}

/**
 * Run the script against a fake page.
 * byId: elements for getElementById, bySelector: elements for document.querySelector
 */
function load({ settings, globals = {}, byId = {}, bySelector = {}, bySelectorAll = {}, fetch, readyState = 'complete', href = 'https://shop.test/wp-admin/admin.php?page=wc-settings' } = {}) {
    const document = element({
        readyState,
        getElementById: id => byId[id] || null,
        querySelector: selector => bySelector[selector] || null,
        querySelectorAll: selector => bySelectorAll[selector] || [],
    });
    const location = {
        href,
        reloads: 0,
        reload() {
            this.reloads++;
        },
    };
    const context = vm.createContext({ document, URL, URLSearchParams, fetch, location });
    context.window = context;
    if (settings !== undefined) {
        context.buckarooAdminSettings = settings;
    }
    Object.assign(context, globals);
    vm.runInContext(SOURCE, context, { filename: SCRIPT });

    return { context, document };
}

const HOSTED = { select: 'method', clientId: 'client-id', clientSecret: 'client-secret' };

function hostedFieldsPage(method) {
    const select = element({ value: method });
    const idRow = element({ matches: 'tr' });
    const secretRow = element({ matches: 'tr' });
    const byId = {
        method: select,
        'client-id': element({ parent: idRow }),
        'client-secret': element({ parent: secretRow }),
    };

    return { select, idRow, secretRow, byId };
}

test('hosted fields rows do nothing without settings or a select', () => {
    assert.doesNotThrow(() => load());
    assert.doesNotThrow(() => load({ settings: {} }));
    assert.doesNotThrow(() => load({ settings: { hostedFields: HOSTED } }));
});

test('hosted fields credentials only show for the hosted fields method', () => {
    const page = hostedFieldsPage('redirect');
    load({ settings: { hostedFields: HOSTED }, byId: page.byId });

    assert.equal(page.idRow.style.display, 'none');
    assert.equal(page.secretRow.style.display, 'none');

    page.select.value = 'encrypt';
    page.select.dispatch('change');
    assert.equal(page.idRow.style.display, '');
    assert.equal(page.secretRow.style.display, '');

    page.select.value = 'redirect';
    page.select.dispatch('change');
    assert.equal(page.idRow.style.display, 'none');
});

test('hosted fields toggle skips fields that are missing or outside a row', () => {
    const select = element({ value: 'encrypt' });
    const loose = element();
    assert.doesNotThrow(() => load({ settings: { hostedFields: HOSTED }, byId: { method: select, 'client-id': loose } }));
    assert.deepEqual(loose.style, {});
});

test('hosted fields credentials toggle per gateway when several are configured', () => {
    const card = hostedFieldsPage('encrypt');
    const bancontact = element({ value: 'redirect' });
    const bcIdRow = element({ matches: 'tr' });
    const bcSecretRow = element({ matches: 'tr' });
    const byId = {
        ...card.byId,
        'bc-method': bancontact,
        'bc-client-id': element({ parent: bcIdRow }),
        'bc-client-secret': element({ parent: bcSecretRow }),
    };
    const BANCONTACT = { select: 'bc-method', clientId: 'bc-client-id', clientSecret: 'bc-client-secret' };

    load({ settings: { hostedFields: [HOSTED, BANCONTACT] }, byId });

    assert.equal(card.idRow.style.display, '');
    assert.equal(bcIdRow.style.display, 'none');
    assert.equal(bcSecretRow.style.display, 'none');

    bancontact.value = 'encrypt';
    bancontact.dispatch('change');
    assert.equal(bcIdRow.style.display, '');
    assert.equal(bcSecretRow.style.display, '');
    assert.equal(card.idRow.style.display, '');
});

test('hosted fields settings skip a gateway whose select is not on the page', () => {
    const page = hostedFieldsPage('redirect');
    const missing = { select: 'missing', clientId: 'x', clientSecret: 'y' };

    assert.doesNotThrow(() => load({ settings: { hostedFields: [missing, HOSTED] }, byId: page.byId }));
    assert.equal(page.idRow.style.display, 'none');
});

function sectionMenu({ scrollWidth, clientWidth }) {
    const menu = element({ matches: 'ul.subsubsub', scrollWidth, clientWidth, offsetLeft: 10, scrollLeft: 0 });
    const item = element({ parent: menu, offsetLeft: 400, offsetWidth: 120 });
    const current = element({ parent: item });
    current.parentElement = item;

    return { menu, current };
}

const CURRENT_SECTION = 'ul.subsubsub a.current[href*="tab=buckaroo_settings"]';

test('section menu is left alone when there is no current section', () => {
    assert.doesNotThrow(() => load({ bySelector: {} }));
});

test('section menu is left alone when it fits', () => {
    const { menu, current } = sectionMenu({ scrollWidth: 300, clientWidth: 300 });
    load({ bySelector: { [CURRENT_SECTION]: current } });
    assert.equal(menu.scrollLeft, 0);
});

test('section menu scrolls the current section to the middle when it overflows', () => {
    const { menu, current } = sectionMenu({ scrollWidth: 700, clientWidth: 300 });
    load({ bySelector: { [CURRENT_SECTION]: current } });
    // item.offsetLeft - menu.offsetLeft - (menu.clientWidth - item.offsetWidth) / 2
    assert.equal(menu.scrollLeft, 400 - 10 - (300 - 120) / 2);
});

function logToolbar(value = '') {
    const input = element({ value });
    const button = element();
    const toolbar = element({
        attributes: { 'data-bk-logs-search': 'https://shop.test/wp-admin/admin.php?page=wc-settings&log_date=02-11-2026&s=old&errors=1' },
        children: { 'input[type="search"]': input, '.bk-logs-search .button': button },
    });
    const page = load({ bySelector: { '[data-bk-logs-search]': toolbar } });

    return { input, button, location: page.context.location };
}

function query(href) {
    return Object.fromEntries(new URL(href).searchParams);
}

test('log search does nothing without the toolbar', () => {
    const { context } = load({ bySelector: {} });
    assert.equal(context.location.href, 'https://shop.test/wp-admin/admin.php?page=wc-settings');
});

test('log search button opens the filtered day with the trimmed query', () => {
    const { input, button, location } = logToolbar('  order 123 ');
    button.dispatch('click');
    assert.deepEqual(query(location.href), { page: 'wc-settings', log_date: '02-11-2026', s: 'order 123', errors: '1' });
});

test('an empty log search removes the query', () => {
    const { button, location } = logToolbar('   ');
    button.dispatch('click');
    assert.deepEqual(query(location.href), { page: 'wc-settings', log_date: '02-11-2026', errors: '1' });
});

test('enter in the log search field searches instead of saving the settings form', () => {
    const { input, location } = logToolbar('refund');
    const start = location.href;

    let prevented = false;
    input.dispatch('keydown', { key: 'a', preventDefault: () => (prevented = true) });
    assert.equal(prevented, false);
    assert.equal(location.href, start);

    input.dispatch('keydown', { key: 'Enter', preventDefault: () => (prevented = true) });
    assert.equal(prevented, true);
    assert.equal(query(location.href).s, 'refund');
});

test('clearing the log search field with its x shows all entries again', () => {
    const { input, location } = logToolbar('refund');
    const start = location.href;

    input.dispatch('search');
    assert.equal(location.href, start);

    input.value = '';
    input.dispatch('search');
    assert.equal(query(location.href).s, undefined);
});

test('setup waits for the page when the script loads early', () => {
    const page = hostedFieldsPage('redirect');
    const { document } = load({ settings: { hostedFields: HOSTED }, byId: page.byId, readyState: 'loading' });

    assert.equal(page.idRow.style.display, undefined);
    assert.equal(document.listenerCount('DOMContentLoaded'), 1);

    document.dispatch('DOMContentLoaded');
    assert.equal(page.idRow.style.display, 'none');
});

const TOGGLES = '.buckaroo-gateway-list .wc-payment-gateway-method-toggle-enabled';
const AJAX_URL = 'https://shop.test/wp-admin/admin-ajax.php';
// What WordPress and WooCommerce print on their admin screens for a shop manager
const WC_GLOBALS = { ajaxurl: AJAX_URL, woocommerce_admin: { nonces: { gateway_toggle: 'abc123' } } };

/** A Payment Methods card for a method enabled in test mode, or disabled. */
function gatewayCard(enabled) {
    const label = element({ textContent: enabled ? 'Test' : 'Inactive' });
    const pill = element({
        classes: ['bk-status-pill', enabled ? 'bk-status--test' : 'bk-status--disabled'],
        attributes: { 'data-enabled-class': 'bk-status--test', 'data-enabled-label': 'Test', 'data-disabled-label': 'Inactive' },
        children: { '.bk-status-pill-label': label },
    });
    const card = element({
        matches: '.buckaroo-gateway-list__card',
        attributes: { 'data-gateway_id': 'buckaroo_alipay' },
        children: { '.bk-status-pill': pill },
    });
    const toggle = element({
        classes: ['woocommerce-input-toggle', enabled ? 'woocommerce-input-toggle--enabled' : 'woocommerce-input-toggle--disabled'],
        attributes: { 'data-enabled-text': 'Yes', 'data-disabled-text': 'No' },
        textContent: enabled ? 'Yes' : 'No',
    });
    const link = element({
        parent: card,
        attributes: {
            href: 'https://shop.test/wp-admin/admin.php?page=wc-settings&tab=checkout&section=buckaroo_alipay',
            'data-enabled-label': 'Alipay is enabled',
            'data-disabled-label': 'Alipay is disabled',
        },
        children: { '.woocommerce-input-toggle': toggle },
    });

    return { card, pill, label, toggle, link };
}

/** Load the page with one card; reply is what admin-ajax.php answers, or an Error to fail the request. */
function togglePage(enabled, reply, globals = WC_GLOBALS) {
    const card = gatewayCard(enabled);
    const requests = [];
    const fetch = (url, options) => {
        requests.push({ url, options });
        return reply instanceof Error
            ? Promise.reject(reply)
            : Promise.resolve({ json: () => Promise.resolve(reply) });
    };
    const page = load({ globals, fetch, bySelectorAll: { [TOGGLES]: [card.link] } });

    return { ...card, requests, location: page.context.location };
}

function click(link) {
    let prevented = false;
    link.dispatch('click', { preventDefault: () => (prevented = true) });

    return prevented;
}

const settled = () => new Promise(resolve => setImmediate(resolve));

test('gateway toggles are left alone without the WooCommerce toggle nonce', () => {
    const pages = {
        'no WooCommerce admin script': { ajaxurl: AJAX_URL },
        'no nonces': { ajaxurl: AJAX_URL, woocommerce_admin: {} },
        'no shop manager rights': { ajaxurl: AJAX_URL, woocommerce_admin: { nonces: { gateway_toggle: null } } },
    };
    for (const [name, globals] of Object.entries(pages)) {
        const page = togglePage(true, { success: true, data: false }, globals);
        assert.equal(page.link.listenerCount('click'), 0, name);
    }
});

test('switching an enabled method off posts to the WooCommerce toggle action and shows it inactive', async () => {
    const page = togglePage(true, { success: true, data: false });

    assert.equal(click(page.link), true, 'The settings link is not followed');
    assert.equal(page.toggle.classList.contains('woocommerce-input-toggle--loading'), true);
    assert.equal(page.requests.length, 1);
    assert.equal(page.requests[0].url, AJAX_URL);
    assert.equal(page.requests[0].options.method, 'POST');
    assert.deepEqual(Object.fromEntries(page.requests[0].options.body), {
        action: 'woocommerce_toggle_gateway_enabled',
        security: 'abc123',
        gateway_id: 'buckaroo_alipay',
    });

    await settled();

    assert.deepEqual(page.toggle.classList.toArray(), ['woocommerce-input-toggle', 'woocommerce-input-toggle--disabled']);
    assert.equal(page.link.getAttribute('aria-label'), 'Alipay is disabled');
    assert.equal(page.toggle.textContent, 'No');
    assert.equal(page.link.getAttribute('title'), 'Alipay is disabled');
    assert.deepEqual(page.pill.classList.toArray(), ['bk-status--disabled', 'bk-status-pill']);
    assert.equal(page.label.textContent, 'Inactive');
    assert.equal(page.location.href, 'https://shop.test/wp-admin/admin.php?page=wc-settings', 'The page stays');
});

test('switching a disabled method on shows it in its mode again', async () => {
    const page = togglePage(false, { success: true, data: true });

    click(page.link);
    await settled();

    assert.deepEqual(page.toggle.classList.toArray(), ['woocommerce-input-toggle', 'woocommerce-input-toggle--enabled']);
    assert.equal(page.link.getAttribute('title'), 'Alipay is enabled');
    assert.equal(page.link.getAttribute('aria-label'), 'Alipay is enabled');
    assert.equal(page.toggle.textContent, 'Yes');
    assert.deepEqual(page.pill.classList.toArray(), ['bk-status--test', 'bk-status-pill']);
    assert.equal(page.label.textContent, 'Test');
});

test('a second click while the toggle is saving is ignored', () => {
    const page = togglePage(true, { success: true, data: false });

    click(page.link);
    click(page.link);

    assert.equal(page.requests.length, 1);
});

test('a method that needs setup opens its settings page', async () => {
    const page = togglePage(false, { success: false, data: 'needs_setup' });

    click(page.link);
    await settled();

    assert.equal(page.location.href, page.link.getAttribute('href'));
    assert.equal(page.label.textContent, 'Inactive', 'The state is not changed');
});

test('a method WooCommerce no longer knows reloads the list instead of opening its settings', async () => {
    // A separate card switched off here is no longer registered, or the nonce expired (-1)
    for (const reply of [{ success: false, data: 'invalid_gateway_id' }, -1]) {
        const page = togglePage(false, reply);

        click(page.link);
        await settled();

        assert.equal(page.location.reloads, 1, JSON.stringify(reply));
        assert.equal(page.location.href, 'https://shop.test/wp-admin/admin.php?page=wc-settings', 'The settings page is not opened');
    }
});

test('a failed request opens the settings page instead', async () => {
    const page = togglePage(true, new Error('offline'));

    click(page.link);
    await settled();

    assert.equal(page.location.href, page.link.getAttribute('href'));
    assert.equal(page.label.textContent, 'Test', 'The state is not changed');
});
