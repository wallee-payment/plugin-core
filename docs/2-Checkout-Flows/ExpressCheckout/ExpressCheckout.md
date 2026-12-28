# Express Checkout

Express Checkout lets a customer pay from the cart or product page with a wallet — Apple Pay, Google Pay — without ever filling in a checkout form. The wallet supplies the delivery address, the shop quotes shipping for it, and a transaction is created only once the customer has approved payment.

This page documents the **domain vocabulary**: the DTOs, value objects and enums every other part of the integration is expressed in, and the two services a shop calls — one to create the session, one to put the widget on the page. The ports a shop plugin implements are documented alongside their reference implementations.

For the reasoning behind the design — why the session phase is separate, why reconciliation is mandatory, why the callback must be side-effect free — read the [Express Checkout Architecture](ARCHITECTURE.md).

## Before you start

Express Checkout must be enabled in your Wallee space. To test it with the Bogus Pay test wallet, Bogus Pay must be enabled in the space as well. Neither can be switched on by you: contact your merchant account representative to enable them.

## The two phases

The single most important thing to understand is where a transaction begins.

```
   ┌─────────────── SESSION PHASE ───────────────┐  ┌──── TRANSACTION PHASE ────┐
   create ──► widget ──► [shipping callback] ──► approve ──► process ──► redirect ──► webhook
   session     render                            in wallet    │
                                                              ▼
                                                   ★ Transaction is born here ★
```

Before processing, only an Express Checkout **session** exists. There is no transaction, no webhook and nothing charged. Everything on this page belongs to that phase. Once processing succeeds, a perfectly ordinary transaction exists and the existing machinery — the transaction state machine, webhooks, invoices, refunds — takes over unchanged.

## Two identifiers, two audiences

Express Checkout carries two identifiers that are easy to confuse and must never be swapped. Each has its own type so that they cannot be.

| | `SessionUuid` | `SessionToken` |
|---|---|---|
| Minted by | PluginCore, from a CSPRNG | The Portal, at session creation |
| Identifies | The session on **the shop's own** callback and redirect routes | The session to **the wallet widget** |
| Belongs in | Server-side storage and URLs | The browser — it bootstraps the widget |
| Never | Rendered into the page | Used to resolve a shop-side route |

`SessionUuid` cannot be constructed directly. `SessionUuid::generate()` mints one from `random_bytes()`; `SessionUuid::fromString()` parses an inbound one and rejects anything that is not a canonical version 4 UUID.

```php
use Wallee\PluginCore\ExpressCheckout\SessionUuid;

$uuid = SessionUuid::generate();                                  // 3f2504e0-4f89-41d3-9a0c-0305e82c3301
$parsed = SessionUuid::fromString($request->get('sessionUuid'));  // throws on anything malformed
```

Shop plugins never generate this value. The shipping callback is unauthenticated — no signature, no HMAC — so an unguessable UUID is the only thing standing between the shop's shipping engine and the open internet. A shop plugin that supplied its own would eventually supply an order ID, and order IDs are sequential.

## What you implement

PluginCore owns the flow; your plugin owns three things it cannot know — where sessions are stored, what shipping costs, and how an order is created.

| Port | You provide | Called |
|---|---|---|
| `SessionPersistenceInterface` | Storage for the `sessionUuid → sessionId` correlation, and lookup by UUID | Once at creation, then on every inbound request |
| `ShippingOptionsProviderInterface` | Delivery options for a partial address | On every address change in the wallet |
| `OrderProvisioningProviderInterface` | The local order, plus what it should cost | Once, after approval, before anything is charged |

A fourth port, `ExpressCheckoutGatewayInterface`, is the Portal itself. It is implemented inside PluginCore, not by your plugin, and it is the only place API types exist.

One setting, too: `SettingsProviderInterface::isExpressCheckoutEnabled()`. Return the merchant's toggle from your configuration, or null for the default, which is **off**. Express Checkout is opt-in: a shop that has not switched it on renders no widget and creates no session, and `DefaultSettingsProvider` already answers null for you.

Heavily commented reference implementations live in [`examples/2-Checkout-Flows/ExpressCheckout/`](../../examples/2-Checkout-Flows/ExpressCheckout/): [`ExampleSessionPersistenceAdapter`](../../examples/2-Checkout-Flows/ExpressCheckout/ExampleSessionPersistenceAdapter.php), [`ExampleShippingOptionsProvider`](../../examples/2-Checkout-Flows/ExpressCheckout/ExampleShippingOptionsProvider.php) and [`ExamplePlatformOrderProvisioner`](../../examples/2-Checkout-Flows/ExpressCheckout/ExamplePlatformOrderProvisioner.php). Read them before writing your own — each one is built around the mistake that port invites.

Once those are in place, [`express_checkout_controller.php`](../../examples/2-Checkout-Flows/ExpressCheckout/express_checkout_controller.php) shows the three controller actions that use them — one renders the widget, one creates the session once the widget is visible, one receives the customer back — and how `ExpressCheckoutService` is wired into them. Run it: it walks a full approval without credentials, standing in for the Portal's half. The third route, the one the Portal calls while the customer edits their address, is [`shipping_callback_controller.php`](../../examples/2-Checkout-Flows/ExpressCheckout/shipping_callback_controller.php): it shows the throttle in front of `ShippingCallbackHandler` and the status line for each of the five outcomes.

To run the whole flow against the Wallee Portal, start the [live shop](../../examples/2-Checkout-Flows/ExpressCheckout/README.md#express-checkout-live-shop): a one-product shop wired with these three adapters and the real gateway, in the test environment. You approve a purchase with the Bogus Pay test wallet, and a log next to the product shows each step as it happens. It needs a tunnel so the Portal can reach it.

Three rules are worth having in mind before you start, because each is invisible until it costs you:

- **The shipping provider must not write anything.** It runs repeatedly, on a route anyone can reach.
- **The provisioner must add a shipping line** for the option chosen in the wallet, or reconciliation rejects every successful checkout.
- **The merchant reference must be deterministic** — your own order ID — because the webhook resolves the order by it.

### Checking your adapters against the contract

Those rules are not only documented, they are executable. `tests/ExpressCheckout/Contract/` holds one contract suite per port a shop plugin implements — `SessionPersistenceContractTestCase`, `ShippingOptionsProviderContractTestCase` and `OrderProvisioningProviderContractTestCase`. Each encodes what the port's docblock promises: that an unknown UUID resolves to `null` instead of throwing, that a repeated shipping quote answers identically, that the rebuilt expectation carries the wallet's shipping line and accounts for it in the total.

Extend the matching case from your own test suite and hand it your adapter:

```php
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;

class MyShopShippingOptionsProviderTest extends ShippingOptionsProviderContractTestCase
{
    protected function createProvider(): ShippingOptionsProviderInterface
    {
        return new MyShopShippingOptionsProvider(/* ... */);
    }

    protected function servedAddress(): Address { /* country, postcode, city — no street */ }

    protected function unservedAddress(): Address { /* somewhere you do not deliver */ }

    protected function currencyCode(): CurrencyCode { return new CurrencyCode('EUR'); }
}
```

Each suite asserts only what the port's docblock already promises, so passing it means your adapter is safe to hand to PluginCore — no part of the flow below assumes more.

### Errors

`ExpressCheckoutException` is the domain's technical failure. Two subclasses carry more:
`SessionNotFoundException` and `InvalidShippingCallbackException`, which your controller answers
with a **4xx** and never a 5xx, and `ReconciliationFailedException`, which names the check that
failed along with the expected and actual values. A business decline — "we do not ship there" — is not an exception at all; see below.

When processing itself fails with a timeout or a dropped connection, do not roll back the order: the customer may already have been charged. Leave it pending and let the transaction webhook decide. A customer who refreshes the return page after approving must be recognised before you call `processApproval()` again: look up the order you already created for that session UUID and show it.

## Creating a session

Your session endpoint creates the session when the widget comes into view (see [Rendering the widget](#rendering-the-widget)). `ExpressCheckoutContext` is the input: the cart, its currency (as a [`CurrencyCode`](../../1-Getting-Started/GlobalData.md#currency-codes-and-rounding)), and the shop's own routes.

```php
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\SharedKernel\Url;

$context = new ExpressCheckoutContext();
$context->spaceId = 12345;
$context->currencyCode = new CurrencyCode('EUR');
$context->lineItems = new LineItemCollection(...$cartLines);

// Base routes only — no session identifier. PluginCore appends the UUID it generates.
$context->merchantRedirectBaseUrl = new Url('https://shop.example.com/express-checkout/return');
$context->shippingCallbackBaseUrl = new Url('https://shop.example.com/express-checkout/shipping');
```

The URLs are **base** URLs on purpose: the identifier that goes into them does not exist until the session is created, and generating it inside PluginCore is what makes it trustworthy.

Note what the cart does *not* contain: a shipping line. The customer has not chosen an address yet, so there is nothing to quote. As soon as one item requires shipping (`LineItem::$shippingRequired`, true by default), the Portal adds a shipping line of its own for the option chosen in the wallet, and keeps any you sent: the customer would pay for delivery twice. `createSession()` therefore refuses a cart with a `SHIPPING` line and an item that requires shipping, with an `\InvalidArgumentException`. A shop that charges a flat delivery fee as a line of its own marks its items as not requiring shipping; the wallet then asks for no delivery options.

Each line item's amount and discount is sent rounded to the currency's precision, because the API rejects an amount with more decimals than the currency has: CHF 10.005 is sent as 10.01 and JPY 1500.4 as 1500. Your own `LineItem` objects are left as they are. Unlike a transaction, a session gets no `Rounding Adjustment` line: the customer is charged the sum of the rounded line items, which can differ from the sum of your unrounded amounts by a few minor units. Build the expected total at approval from the same rounded amounts; see [The shipping-line trap](#the-shipping-line-trap).

Line items need a `uniqueId`, as for a transaction (see [Unique IDs](../StandardCheckout/Checkout.md#unique-ids)): a repeated ID is sent with a suffix, such as `coupon-2`, and a line without one throws an `ExpressCheckoutException` before the session is created. The transaction that processing creates carries the IDs as they were sent, so refund and capture lines by the transaction's line items, not your own.

To send an extra header with the call, create the session on a copy of the service made by `withHeader()`, as for the other services (see [Headers for Single Calls](../../1-Getting-Started/PluginIdentification.md#headers-for-single-calls)). `processApproval()` works the same way, and sends the header with every API call of the approval.

`authorizationEnvironment` defaults to `AuthorizationEnvironment::PRODUCTION`. Set `AuthorizationEnvironment::TEST` to create the session in the test environment.

The result is a `SessionCreation`:

| Property | Purpose |
|---|---|
| `sessionId` | The Portal's session ID — what the shop stores and later reads by. |
| `sessionUuid` | The correlation UUID embedded in the shop's routes. Server-side only. |
| `sessionToken` | The widget credential. This is the value that reaches the browser. |

## Rendering the widget

The page carries the widget, not a session. `ExpressCheckoutRenderService` renders a container and a script; the script waits until the container comes near the viewport, POSTs to your **session endpoint**, and loads the wallet buttons with the token it gets back. A visitor who never scrolls to the widget creates no session on the Wallee Portal.

```php
use Wallee\PluginCore\Render\ExpressCheckoutRenderOptions;
use Wallee\PluginCore\Render\ExpressCheckoutRenderService;
use Wallee\PluginCore\SharedKernel\Url;

$renderService = new ExpressCheckoutRenderService($settings, $logger);

// On the page: your session endpoint, with whatever your shop uses against cross-site requests.
$endpoint = new Url('https://shop.example.com/express-checkout/session?form_key=' . $formKey);
$options = new ExpressCheckoutRenderOptions(maxColumns: 3, nonce: $cspNonce);
echo $renderService->renderHtml($endpoint, $options);
```

```php
// In the session endpoint (POST): create the session for the current cart, answer with its token.
if (!$renderService->isEnabled()) {
    http_response_code(404);
    return;
}
$creation = $service->createSession($context);              // see "Creating a session"
header('Content-Type: application/json');
echo $renderService->renderSessionResponse($creation->sessionToken);  // {"sessionToken":"…"}
```

👉 **See this in action:** [express_checkout_controller.php](../../examples/2-Checkout-Flows/ExpressCheckout/express_checkout_controller.php) (Actions 1 and 2) and [express_checkout_widget_template.php](../../examples/2-Checkout-Flows/ExpressCheckout/express_checkout_widget_template.php)

The session endpoint is yours, and it is public: anyone can POST to it, and each call creates a session on the Wallee Portal. Put the same protections in front of it as in front of your other POST routes:

- **On the page's own origin.** The script sends the customer's cookies (`credentials: "same-origin"`), which is how the endpoint knows whose cart to use.
- **Protected against cross-site requests**, for example with a form key in the URL.
- **Rate limited per client**, like the shipping callback.

Any answer other than 200 with a `sessionToken` — an error status, an empty body — is a widget failure: the script hides the container and standard checkout stays.

The same three shapes as the integrated payment form are available:

| Method | Returns | For |
|---|---|---|
| `renderHtml()` | The container `<div>` and both `<script>` tags | Server-side rendered pages: one string, one placeholder |
| `renderJs()` | The `<script>` tags only | Shop plugins that place the container themselves |
| `getMetadata()` | An `ExpressCheckoutWidgetData` with the script URL, the session endpoint and the layout | Reactive frontends that boot the handler script on their own: request the session once the container is visible, then call `ExpressCheckoutHandler.load(containerId, sessionToken, layout)` |

What the service decides so that each plugin does not have to:

- **The settings toggle.** When `isExpressCheckoutEnabled()` is off, `renderHtml()` and `renderJs()` return an empty string and `getMetadata()` returns null, and each of those is written to the debug log. Check `isEnabled()` in the session endpoint as well.
- **The script host.** The handler script is loaded from the configured Wallee Portal origin, so a shop pointed at staging loads the staging widget.
- **What happens when the widget fails.** The rendered script hides the container and writes the error to the browser console. No message is shown to the customer: standard checkout stays on the page, and a wallet that is not offered is not an error from their point of view.
- **What happens when the customer cancels in the wallet.** The script writes it to the browser console and leaves the buttons in place, so the customer can try again.

`ExpressCheckoutRenderOptions` carries the presentation choices — `containerId`, `maxColumns` (1–6), `maxRows` (1–10) and the CSP `nonce`, applied to both script tags. The container ID must start with a letter and continue with letters, digits, hyphens and underscores: it is written into an HTML attribute and a JavaScript string alike, and the handler script looks it up as a CSS selector, which fails for an ID starting with a digit. The constructor rejects anything else.

The page carries no session value at all. The token reaches the browser only through `renderSessionResponse()`, which takes a `SessionToken`, not a `SessionCreation`; the session UUID, the Wallee Portal's session ID, the cart and the customer's address have no field to travel in.

A session that is created and then abandoned is never processed and never charged.

### When the cart changes on the page

A session keeps the cart it was created with: the items, quantities and amounts your session endpoint sent. Keeping it in line with the page is your job. When the cart can change while the widget is shown — a quantity selector on a product page, a coupon applied on the cart page — create a new session after the change:

```js
window.ExpressCheckoutWidget.reload('express-checkout-container');   // your containerId
```

The rendered script empties the container, asks your session endpoint for a new session, and loads the buttons with its token. Before the widget has scrolled into view, the call does nothing: no session exists yet, and the first one is created from the cart as it is then. If you boot the widget yourself from `getMetadata()`, request a new session and call `ExpressCheckoutHandler.load()` again.

A stale session is not charged by mistake: at approval you rebuild the expected total from your current cart, and reconciliation refuses a session whose amount differs. But the customer then sees a failed payment instead of the right one, so reload rather than rely on that.

## Reading a session

`processApproval()` reads the session itself and hands it to your `OrderProvisioningProviderInterface::provision()`; there is no other read. `ExpressCheckoutSession` is an immutable snapshot of what the Portal reported **at read time**, never a live handle. Its contents change underneath the shop while the customer edits an address or picks a delivery option in the wallet.

```php
$session->state;                          // State::APPROVED
$session->shippingAddress;                // the address the wallet supplied
$session->shippingPersonalDetails;        // the person on it: name, email address, …
$session->authorizationAmount;            // what processing will charge, delivery included
$session->getSelectedShippingOptionId();  // 'express'
```

Two of its fields are the wallet's own contribution and have no equivalent in the shop's cart:

- **The addresses.** On an approved session, `shippingAddress` is what the local order must be created from — not whatever the shop had on file. Each address comes with the person and the company on it, in `shippingPersonalDetails` and `shippingCompanyDetails` for the delivery address, and `billingPersonalDetails` and `billingCompanyDetails` for the billing address. They are the same [`PersonalDetails`](../StandardCheckout/Checkout.md) and `CompanyDetails` classes a transaction uses. Both are null when the session has no such address. When it has one, a field the wallet did not share is null. A guest order needs an email address, so check `shippingPersonalDetails?->emailAddress` (or the billing one) before you create one, and fall back to your standard checkout when neither is there.
- **The selected shipping option.** Choosing one makes the Portal add a shipping line to the session that the original cart never had. Its unique ID is `shipping-` followed by the option ID, its SKU the option ID, and `authorizationAmount` includes it.

The session's line items are not part of `ExpressCheckoutSession`: the Wallee Portal does not return them when a session is read. Rebuild the order's lines from your own cart.

`State` mirrors the Portal's own states (`PENDING`, `APPROVED`, `PROCESSING`, `AUTHORIZED`, `FAILED`) and carries no transition logic. That is deliberate: no webhook is delivered for a session, so PluginCore never observes a transition and has nothing to validate one against. State machines are reserved for the transaction phase.

## The shipping callback

While the customer edits their address in the wallet, the Portal calls the shop's callback route. The shop plugin answers with a `ShippingOptionsResult`, built through one of two factories — never both.

```php
use Wallee\PluginCore\Shipping\ErrorCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionsResult;
use Wallee\PluginCore\Tax\Tax;

// The shop can ship: offer the options, in the request's currency.
return ShippingOptionsResult::withOptions(
    new ShippingOption('standard', 'Standard', 4.99, $request->currencyCode, 'Two to four working days', [new Tax('VAT', 19.0)]),
);

// The shop cannot ship here: decline with a code and a message for the customer.
return ShippingOptionsResult::declined(ErrorCode::COUNTRY_UNAVAILABLE, 'We do not ship to the selected country.');
```

👉 **See this in action:** [ExampleShippingOptionsProvider.php](../../examples/2-Checkout-Flows/ExpressCheckout/ExampleShippingOptionsProvider.php)

`ShippingOptionsRequest` is what the shop plugin receives. It carries a `checkoutReference` — for Express Checkout, the session UUID's string value — the currency to quote in, the customer's language and the wallet's address, in domain vocabulary, so no shop plugin ever parses a raw callback payload. If your shipping engine cannot answer at all, throw `ShippingException`; the callback then fails with "Delivery options could not be determined." The address always has a country; the rest is **partial**: wallets withhold street and name until payment is approved, so quote from country, postcode and city.

Every option must be in the request's currency. The decline message is shown to the customer in the wallet where the wallet supports it, so write it in the request's language and keep order identifiers and internal rule names out of it.

### Handling the callback

`ShippingCallbackHandler` is what your callback route delegates to. It resolves the UUID through the service **before** any shipping logic runs, checks the session ID in the body against the one the UUID resolved to, requires the country and the currency, translates the body into a `ShippingOptionsRequest`, and asks your provider. The route itself, the throttle on it and the HTTP status stay with you.

```php
$sessionUuid = SessionUuid::fromString($routeParameter);   // throws on anything malformed → 400
$request = Request::fromSymfonyRequest($symfonyRequest);    // or fromMagentoRequest(), fromWordPress()

echo $handler->handle($sessionUuid, $request);              // HTTP 200 — offered options or a decline
```

👉 **See this in action:** [shipping_callback_controller.php](../../examples/2-Checkout-Flows/ExpressCheckout/shipping_callback_controller.php)

The UUID is a parameter rather than something read out of the request: it travels in the callback URL, which your router has already taken apart, and `Request` carries headers and body only. Turning the raw route parameter into a `SessionUuid` is your one job before calling.

PluginCore has no output layer, so the controller owns the status line. There are exactly six outcomes, and the first two are the ones that get answered wrongly:

| Outcome | How it reaches you | Answer with |
|---|---|---|
| Options offered | The returned JSON body | **200**, the body unchanged |
| Business decline | The returned JSON body | **200**, the body unchanged |
| Malformed UUID | `\InvalidArgumentException` from `SessionUuid::fromString()` | 400 |
| UUID this shop never issued | `SessionNotFoundException` | 404, never 500 |
| No country, no valid currency, or the body names another session | `InvalidShippingCallbackException` | 400 |
| The shop could not answer | `ExpressCheckoutException` | 500 |

The route is public and unauthenticated — nothing but the unguessable UUID protects it — so **throttle it before delegating**, keyed on the caller and, where your platform allows, on the payload. The UUID makes the route hard to find; it does nothing to limit how often a found route is called. Unthrottled, the route is a pricing oracle anyone can enumerate addresses against.

The callback fires on every address edit and every retry. The handler reads your persistence adapter and never writes to it, and your provider must do the same, so the same request produces the same answer however often it arrives.

### Declines are answers, not failures

A decline travels back inside an **HTTP 200** response. The Wallee Portal passes it on to the wallet, which declines the address change where it supports that. Only technical failures — a malformed payload, an unknown session, a crashed shipping engine — produce 4xx or 5xx.

`ErrorCode` holds the codes the Express Checkout documentation lists. Choose the most specific one:

| Code | Use when |
|---|---|
| `ADDRESS_UNAVAILABLE` | The address cannot be used, and no more specific code applies. |
| `COUNTRY_UNAVAILABLE` | The shop does not ship to this country. |
| `STATE_UNAVAILABLE` | The state or province is invalid or not served. |
| `POSTCODE_UNAVAILABLE` | The postcode is invalid or not served. |
| `SHIPPING_METHOD_UNAVAILABLE` | No shipping method is available for this address. |
| `STORE_UNAVAILABLE` | Pickup or store fulfilment is not available for this address. |

### The result type is the privacy boundary

`ShippingOptionsResult` has no order fields, no customer fields and no cart fields, and it never gains any. The response is relayed into a wallet sheet on the customer's device, so the endpoint cannot leak what the response type is structurally incapable of carrying.

## Provisioning and reconciliation

After the customer approves payment, the shop creates the local order from the wallet's address and reports back a `ProvisioningResult`:

```php
use Wallee\PluginCore\ExpressCheckout\ExpectedContext;
use Wallee\PluginCore\ExpressCheckout\ProvisioningResult;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\SharedKernel\Url;

return new ProvisioningResult(
    merchantReference: $order->getIncrementId(),   // the shop's own, deterministic order ID
    expectedContext: new ExpectedContext(
        currencyCode: new CurrencyCode('EUR'),
        lineItems: $rebuiltLines,                  // including the shipping line — see below
        expectedGrandTotal: 24.99,
        selectedShippingOptionId: $session->getSelectedShippingOptionId(),
    ),
    successUrl: new Url($orderSuccessUrl),
    failureUrl: new Url($orderFailureUrl),
);
```

👉 **See this in action:** [ExamplePlatformOrderProvisioner.php](../../examples/2-Checkout-Flows/ExpressCheckout/ExamplePlatformOrderProvisioner.php)

`successUrl` and `failureUrl` are where the customer's browser goes after the payment succeeds or fails; processing a session requires both. They come from provisioning because the order exists at that moment, so both can point at it.

`merchantReference` must be the shop's **deterministic** order ID, not a random or sequential value minted for the call. The transaction webhook arrives carrying it, and the shop looks the order up by it directly — no secondary mapping table, and a refreshed browser re-derives the same reference instead of producing a second order.

### The shipping-line trap

> Read this before building an `ExpectedContext`. It is the single most common way to break an otherwise correct integration.

`ExpectedContext` is **not the creation context replayed.** Rebuild it from current cart state, and **include a shipping line for the option the customer selected in the wallet**.

The wallet added that line to the session. An expectation built without one is short by exactly the shipping cost, so reconciliation rejects **every** successful checkout — failing at the precise moment it exists to protect. `ExpectedContext::findShippingLine()` is what lets reconciliation report that omission specifically, instead of an unexplained amount difference.

Build `expectedGrandTotal` from the same amounts the session charges: your cart lines rounded with `LineItemCollection::roundedTo()`, as `createSession()` sent them, plus the shipping line. A total summed from unrounded amounts can be off by a few minor units, and reconciliation then refuses the checkout as `grandTotal`.

```php
$rebuiltLines = $cartLines->roundedTo($session->currencyCode);
```

Re-derive the option's cost from its identifier rather than reading back a quote stored during the callback: storing one would have made the callback stateful, which it must never be. Re-deriving is cheap here — approval has already happened, and there is no wallet timeout left to meet.

### What reconciliation compares

Before anything is charged, the approved session is compared with your `ExpectedContext`, in this order. The first disagreement throws `ReconciliationFailedException` with its `check`:

| `check` | Compares |
|---|---|
| `currency` | The session's currency and yours |
| `shippingLine` | A delivery option chosen in the wallet, and a shipping line in your rebuilt cart |
| `selectedShippingOption` | The option the session reports as chosen, and `selectedShippingOptionId` |
| `grandTotal` | The session's `authorizationAmount` and your `expectedGrandTotal`, at the currency's precision |

The items themselves are not compared: the Wallee Portal does not return a session's line items before it is processed, only the amount. A cart changed between session creation and approval to other items at the same total passes reconciliation; if your shop allows the cart to change in that window, compare it against what you sent at creation yourself.

### What processing returns

`ProcessResult` carries a `redirectUrl` **and nothing else** — in particular, no transaction ID. The Portal's process response has no reliable transaction reference, so a nullable field here would look authoritative and hand back `null` on the exact path a shop needs it. `ExpressCheckoutSession::$transactionId` is the single source.

The redirect is not a success signal either: it may point at a 3D Secure challenge, at the success page, or at the failure page after a declined card. A decline is an ordinary outcome that produces a redirect, not an exception. What actually happened arrives asynchronously through the standard transaction webhooks, which remain authoritative.

---

[← Chapter 2: Checkout Flows](../README.md) · [Documentation index](../../README.md) · [Express Checkout Architecture](ARCHITECTURE.md)
