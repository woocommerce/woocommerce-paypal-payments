# SDK loading

A page loads the core bundle, fetches a client token, and calls `createInstance()`. Everything else in the module depends on the instance that produces.

## The handshake

The script load and the token request are independent, so [`sdkLoader.js`](https://github.com/woocommerce/woocommerce-paypal-payments/blob/dev/develop/modules/ppcp-sdk-v6/resources/js/sdkLoader.js) issues both at once and builds the instance when they land.

```mermaid
sequenceDiagram
    participant P as Page
    participant W as WordPress
    participant A as PayPal API
    participant C as PayPal CDN

    par
        P ->> C: GET /web-sdk/v6/core
        C -->> P: window.paypal.createInstance
    and
        P ->> W: POST ppc-sdk-v6-client-token
        W ->> A: POST /v1/oauth2/token (intent=sdk_init)
        A -->> W: access_token
        W -->> P: { client_token }
    end

    P ->> P: createInstance({ clientToken, components, pageType })
    P ->> A: findEligibleMethods()
    A -->> P: eligible methods
```

Every renderer awaits the same instance promise, so a failure at either step removes all v6 buttons on the page at once rather than one of them.

The core URL is `https://www.sandbox.paypal.com/web-sdk/v6/core` or `https://www.paypal.com/web-sdk/v6/core`, chosen by the environment in `SdkV6Manager::script_data()`.

## The client token

[`SdkClientToken`](https://github.com/woocommerce/woocommerce-paypal-payments/blob/dev/develop/modules/ppcp-api-client/src/Authentication/SdkClientToken.php) mints it server-side, so the merchant secret stays out of the browser:

```
POST /v1/oauth2/token
  ?grant_type=client_credentials
  &response_type=client_token
  &intent=sdk_init
  &domains[]=<home_url() host, www. stripped>
```

The token arrives in the response's `access_token` field, which does not change name when `response_type=client_token` is requested.

Four behaviours of that class:

- The cache key includes the domain, because a token is only valid for the domains it was minted for.
- A connection error is retried once before the cool-down arms, so a single network blip does not lock out token requests.
- A failure arms a cool-down keyed on `sdk-client-token`; requests during it throw instead of reaching PayPal.
- The domain comes from `home_url()`, not the request host, so a site whose `home_url()` disagrees with the host the buyer is on fails domain validation.

[`ClientTokenEndpoint`](https://github.com/woocommerce/woocommerce-paypal-payments/blob/dev/develop/modules/ppcp-sdk-v6/src/Endpoint/ClientTokenEndpoint.php) exposes it to POST requests without a nonce. The token is browser-safe, bound to the domain and the same for every visitor, so a caller gets nothing a visitor's browser does not; at most it triggers the once-per-60-seconds rotation above. A nonce printed into a full-page cached page would expire while the cached copy is still served. While the plugin is not connected or token requests are paused, the endpoint answers 503 with `retry_in`, the seconds to wait, and logs at debug level only. PayPal errors are logged with detail and answered with a generic message.

### One token for every component

PayPal requires the client token only for Fastlane and vaulting; the other components could authenticate with the client ID. All components use the client token on purpose. Fastlane and vaulting are hard to test and usually tested last, so a second auth path would let token bugs (such as expiry handling) ship unnoticed and hit only those buyers. With one path, any working component proves that the token works for Fastlane and vaulting too.

### Token scope

`intent=sdk_init` is a request, not a guarantee. On some merchant account and authentication combinations it is ignored and the response is a vault-scoped token whose only scope is `https://uri.paypal.com/services/vault/payment-tokens/read Braintree:Vault`. `createInstance()` accepts such a token; `findEligibleMethods()` then fails with `403 NOT_AUTHORIZED` and every button disappears.

Onboarding the merchant through OAuth rather than manually entered API keys produces a usable token, as does a different sandbox merchant. Read the token's `scope` before investigating the eligibility call; the [test page](payment-test.html) prints it.

### The saved PayPal payment method

The saved PayPal payment method is the one exception to "one token for every component". The `paypal-saved-payment-methods` component needs a token scoped to the buyer's vault id (`claims[]=vault_id:<id>`). The shared instance must never receive that token, because its scope breaks `findEligibleMethods()` as described above.

[`vaultInstance.js`](../resources/js/savedPaymentMethods/vaultInstance.js) therefore creates a second instance with only that component. It reuses the already loaded SDK script and runs its own `TokenRefreshHandler`. The token comes from `wc-ajax=ppc-vault-client-token` ([`VaultClientTokenEndpoint`](../../ppcp-vault-component/src/Endpoint/VaultClientTokenEndpoint.php)). That endpoint serves logged-in buyers only, verifies a nonce, sends no-cache headers, and resolves the vault id on the server.

Two instances on one page work in sandbox, on both the classic and the block checkout: the express buttons keep rendering next to the saved method. The vault-scoped token needs only the `vault_id` claim, not `intent=sdk_init` or `domains[]`.

## The component list

No payment code loads by default. `createInstance()` assembles `components` from what the page needs:

| Component               | Requested when                                  |
|-------------------------|-------------------------------------------------|
| `paypal-payments`       | Always                                          |
| `venmo-payments`        | `config.venmo_button` is true for any context   |
| `card-fields`           | `config.card_fields.enabled`                    |
| `paypal-guest-payments` | `config.card_button.enabled`                    |
| `fastlane`              | `config.fastlane.enabled`                       |
| `paypal-messages`       | `config.messages.enabled`                       |
| `googlepay-payments`    | Google Pay enabled, via `methodSdkComponents()` |
| `applepay-payments`     | Apple Pay enabled, via `methodSdkComponents()`  |

The wallet entries come from [`methodRegistry`](https://github.com/woocommerce/woocommerce-paypal-payments/blob/dev/develop/modules/ppcp-sdk-v6/resources/js/methods/methodRegistry.js), so adding a wallet does not mean editing the loader.

An `isEligible()` call for a component that was not requested throws rather than returning false, which is why [`eligibility.js`](https://github.com/woocommerce/woocommerce-paypal-payments/blob/dev/develop/modules/ppcp-sdk-v6/resources/js/eligibility.js) wraps the optional methods in `isEligibleSafely()`.

Component names in PayPal's published documentation do not always match the shipped bundle, and an unregistered custom element renders 0x0 with no console error. The bundles are readable JavaScript, and each declares its real name as `componentName`:

```
curl -s https://www.sandbox.paypal.com/web-sdk/v6/core
curl -s https://www.sandbox.paypal.com/web-sdk/v6/fastlane
```

The core bundle carries only `createInstance()` and `findEligibleMethods()`. Session factories and session methods live in their component's own bundle, so grepping core for `createGooglePayOneTimePaymentSession` finds nothing.

## The remaining instance arguments

- `pageType` is PayPal's vocabulary: `product` maps to `product-details`, `pay-now` and `checkout-block` to `checkout`, and anything unrecognised falls back to `checkout`.
- `locale` is the WordPress locale with the underscore replaced, so `de_DE` becomes `de-DE`.
- `clientMetadataId` is a per-page UUID PayPal correlates with the order for fraud checks. `createInstance()` rejects when the `fastlane` component is requested without one.

## One instance per page

`loadSdkV6()` memoizes the instance promise on `window.__ppcpV6InstancePromise`, and [`loadScript()`](https://github.com/woocommerce/woocommerce-paypal-payments/blob/dev/develop/modules/ppcp-sdk-v6/resources/js/utils/scriptLoaders.js) memoizes per-URL promises on `window.__ppcpV6ScriptPromises`. Module scope would not do: each webpack bundle gets its own copy of the module, and the `ppcp-axo` bundle asking for Fastlane has to reuse the instance this module's bootstrap created, or the SDK script loads twice and its custom elements fail to register.

Both caches clear their entry on failure so a retry can insert a fresh tag. A second caller of a failed load therefore sees the original error rather than a new attempt.

A failed load is not retried at once. Many callers ask for the instance on DOM and cart events (the Pay Later messages `MutationObserver`, WooCommerce fragment and checkout updates, block cart changes), so `loadSdkV6()` keeps the failure on `window.__ppcpV6LoadFailure` and answers them with its error until a wait has passed: 5 seconds after the first failure, doubled per failure up to 60 seconds, and at least the `retry_in` the server sent. There is no attempt limit, so a page recovers from an outage of any length at no more than one request a minute, and only when a caller asks. Two 4xx answers in a row other than 408 and 429 stop the loads until the page is reloaded. An `online` event, or a `pageshow` that restores the page from the back/forward cache, ends a wait early.

Once the instance exists, `ppcp-sdk-v6-ready` fires once on `document` with the instance in `detail.sdkInstance`.

## Reading the config

`window.wc_ppcp_sdk_v6` holds the config on classic pages. `SdkV6Manager::enqueue()` skips block pages, which receive the same payload through `V6PaymentMethod::get_payment_method_data()` under `wcSettings`. Read it through [`sdkV6Config()`](https://github.com/woocommerce/woocommerce-paypal-payments/blob/dev/develop/modules/ppcp-sdk-v6/resources/js/utils/config.js) rather than the global, or the code sees no v6 on half the surfaces.

## Page ownership

Only one SDK generation may run on a page, because both claim `window.paypal`. `SdkV6Manager::should_load_on_current_page()` decides, and where it returns true [`extensions.php`](https://github.com/woocommerce/woocommerce-paypal-payments/blob/dev/develop/modules/ppcp-sdk-v6/extensions.php) swaps `button.smart-button` for `DisabledSmartButton`, which empties the legacy config and silences the legacy surfaces on that page. The handoff is migration scaffolding; the end state is one flag selecting the stack for the whole flow.

---

Related: [3D Secure](three-d-secure.md), [Fastlane](fastlane.md), [Wallets](wallets.md)
