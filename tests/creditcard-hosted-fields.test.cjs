// Tests for assets/js/checkout/creditcard-hosted-fields.js, run with `node --test tests/`.
// The script's imports are stubbed and jQuery, fetch and the Hosted Fields SDK are faked.
const { test } = require("node:test");
const assert = require("node:assert/strict");
const { registerHooks } = require("node:module");
const { pathToFileURL } = require("node:url");

const SCRIPT = pathToFileURL(
  require.resolve("../assets/js/checkout/creditcard-hosted-fields.js"),
).href;
const STUBS = {
  "@wordpress/i18n": "export const __ = text => text;",
  "../shared/hosted-field-styling":
    "export const hostedFieldStyling = () => ({ baseStyling: {}, cardLogoStyling: {} });" +
    "export const syncHostedFieldErrors = () => {};",
};

registerHooks({
  resolve(specifier, context, nextResolve) {
    if (specifier in STUBS) {
      return {
        url: "data:text/javascript," + encodeURIComponent(STUBS[specifier]),
        shortCircuit: true,
      };
    }
    return nextResolve(specifier, context);
  },
  load(url, context, nextLoad) {
    return nextLoad(
      url,
      url === SCRIPT ? { ...context, format: "module" } : context,
    );
  },
});

const CARD = "buckaroo_creditcard";
const BANCONTACT = "buckaroo_bancontactmrcash";

const flush = () => new Promise((resolve) => setImmediate(resolve));

function response(body, status = 200) {
  return { ok: status < 400, status, json: async () => body };
}

const tokenResponse = (expiresIn = 900) =>
  response({ access_token: "token", expires_in: expiresIn });

// A fake checkout page: the selected method, the card form wrappers and the WooCommerce submit
function setup() {
  const env = {
    checked: CARD,
    frames: {},
    fetchCalls: [],
    nextFetch: null,
    submitSessions: 0,
    blockSubmit: false,
    submitResults: [],
    bodyHandlers: {},
    formHandlers: {},
  };

  const form = {
    find: () => ({ val() {}, text() {}, offset: () => ({ top: 0 }) }),
    off(event) {
      delete env.formHandlers[event];
      return form;
    },
    on(event, handler) {
      env.formHandlers[event] = handler;
      return form;
    },
    // Like WooCommerce: a generic checkout_place_order handler can stop the submit first
    trigger(event) {
      if (event !== "submit" || env.blockSubmit) return;
      const handler = env.formHandlers[`checkout_place_order_${env.checked}`];
      env.submitResults.push(
        handler ? handler({ preventDefault() {} }) : undefined,
      );
    },
  };

  globalThis.jQuery = (selector) => {
    if (selector === "form[name=checkout]") return form;
    if (selector === "body")
      return { on: (event, handler) => (env.bodyHandlers[event] = handler) };
    if (selector === '[name="payment_method"]:checked')
      return { val: () => env.checked };
    return {
      animate() {},
      trigger() {},
      find: () => ({
        length: env.frames[selector] || 0,
        remove: () => delete env.frames[selector],
      }),
    };
  };
  globalThis.document = {
    body: {},
    getElementById: (id) => (id === `${BANCONTACT}-number-wrapper` ? {} : null),
  };
  globalThis.buckaroo_global = {
    locale: "en",
    creditCardIssuers: [{ servicename: "visa" }],
    hostedFieldsTokenUrl: "card-token",
    bancontactHostedFieldsTokenUrl: "bancontact-token",
  };
  globalThis.fetch = (url) =>
    new Promise((resolve, reject) => {
      env.fetchCalls.push({ url, resolve, reject });
      if (env.nextFetch) resolve(env.nextFetch());
    });

  const mount = (selector) => {
    env.frames[selector] = 1;
    return Promise.resolve();
  };
  globalThis.BuckarooHostedFieldsSdk = {
    HFClient: class {
      constructor() {
        this.mountCardHolderName = mount;
        this.mountCardNumber = mount;
        this.mountExpiryDate = mount;
        this.mountCvc = mount;
      }
      setLanguage() {}
      setSupportedServices() {}
      async startSession() {}
      getService() {
        return "Visa";
      }
      async submitSession() {
        env.submitSessions++;
        return `session-${env.submitSessions}`;
      }
    },
  };

  env.updatedCheckout = () => env.bodyHandlers.updated_checkout();
  env.placeOrder = () =>
    env.formHandlers[`checkout_place_order_${env.checked}`]({
      preventDefault() {},
    });
  env.hasFrames = (method) =>
    (env.frames[`#${method}-number-wrapper`] || 0) > 0;

  return env;
}

async function hostedFields(t) {
  // The token refresh timer must not keep the test process alive
  t.mock.timers.enable({ apis: ["setTimeout"] });
  const env = setup();
  const { default: BuckarooCreditCardsHostedFields } = await import(SCRIPT);
  return { env, hf: new BuckarooCreditCardsHostedFields() };
}

test("a superseded redirect reply does not stop the newer form from loading", async (t) => {
  const { env, hf } = await hostedFields(t);

  hf.paymentMethodId = CARD;
  const cardRun = hf.initialize();
  hf.paymentMethodId = BANCONTACT;
  const bancontactRun = hf.initialize();

  env.fetchCalls[0].resolve(response({ error: "uses_redirect" }, 400));
  assert.equal(await cardRun, false);

  env.fetchCalls[1].resolve(tokenResponse());
  assert.equal(await bancontactRun, true);
  assert.equal(env.hasFrames(BANCONTACT), true);
});

test("a superseded token reply does not change the token expiry", async (t) => {
  const { env, hf } = await hostedFields(t);

  hf.paymentMethodId = CARD;
  const cardRun = hf.initialize();
  hf.paymentMethodId = BANCONTACT;
  const bancontactRun = hf.initialize();

  env.fetchCalls[1].resolve(tokenResponse(900));
  assert.equal(await bancontactRun, true);
  const expiresAt = hf.tokenExpiresAt;

  env.fetchCalls[0].resolve(tokenResponse(60));
  assert.equal(await cardRun, false);
  assert.equal(hf.tokenExpiresAt, expiresAt);
});

test("a form that failed to load is loaded again on the next checkout update", async (t) => {
  const { env, hf } = await hostedFields(t);
  hf.listen();

  env.nextFetch = () => tokenResponse();
  await env.updatedCheckout();
  assert.equal(env.hasFrames(CARD), true);

  // The card frames stay in the hidden card box while Bancontact fails to load
  t.mock.method(console, "error", () => {});
  env.checked = BANCONTACT;
  env.nextFetch = () => response({ error: "auth_failed" }, 502);
  await env.updatedCheckout();
  assert.equal(hf.isMounted(BANCONTACT), false);

  env.nextFetch = () => tokenResponse();
  await env.updatedCheckout();
  assert.equal(env.fetchCalls.length, 3);
  assert.equal(env.hasFrames(BANCONTACT), true);
  assert.equal(hf.isMounted(BANCONTACT), true);
});

test("a mounted form is not loaded again on the next checkout update", async (t) => {
  const { env, hf } = await hostedFields(t);
  hf.listen();

  env.nextFetch = () => tokenResponse();
  await env.updatedCheckout();
  await env.updatedCheckout();

  assert.equal(env.fetchCalls.length, 1);
});

test("place order submits the card session, then lets WooCommerce place the order", async (t) => {
  const { env, hf } = await hostedFields(t);
  hf.listen();
  env.nextFetch = () => tokenResponse();
  await env.updatedCheckout();

  assert.equal(env.placeOrder(), false);
  await flush();

  assert.equal(env.submitSessions, 1);
  assert.deepEqual(env.submitResults, [true]);
  assert.equal(hf.sessionSubmitted, false);
});

test("a submit stopped before the gateway handler does not skip the next card session", async (t) => {
  const { env, hf } = await hostedFields(t);
  hf.listen();
  env.nextFetch = () => tokenResponse();
  await env.updatedCheckout();

  env.blockSubmit = true;
  assert.equal(env.placeOrder(), false);
  await flush();
  assert.equal(env.submitSessions, 1);
  assert.deepEqual(env.submitResults, []);

  env.blockSubmit = false;
  assert.equal(env.placeOrder(), false);
  await flush();
  assert.equal(env.submitSessions, 2);
  assert.deepEqual(env.submitResults, [true]);
});
