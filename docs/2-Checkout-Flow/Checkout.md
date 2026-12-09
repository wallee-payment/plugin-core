# Checkout Engine

The **Checkout Engine** handles the creation and management of transactions within the Wallee ecosystem. It is designed to be **stateless** and **resilient**, allowing users to navigate back and forth in their checkout process without creating duplicate transactions or inconsistent states.

## Core Concepts

**1. Transaction Context (`TransactionContext`)**
This is a **Data Transfer Object (DTO)** that represents the state of the customer's cart. It is universal and immutable. You must map your shop's internal order/quote object into this context before interacting with the library.

It contains:

* **Merchant Reference:** Your internal Order ID or Quote ID.
* **Line Items:** Products, fees, shipping costs, and discounts.
* **Billing/Shipping Address:** Geographic data (street, city, country, ...).
* **Customer Identity:** `PersonalDetails` (name, email, date of birth, ...) and `CompanyDetails` (organization, tax numbers) — kept separate from the addresses, once per address:
  * `billingPersonalDetails` / `billingCompanyDetails` — the billing contact. Its email address is also the transaction's customer email address.
  * `shippingPersonalDetails` / `shippingCompanyDetails` — the shipping recipient. Setting either one is enough for the shipping address to use the shipping recipient only (for example a name with no company). When both are left empty, the shipping address carries the billing contact's details.
* **Customer ID (optional):** `customerId` — your shop's own ID for a customer with an account. Saved payment methods are linked to this customer (see [Token](Token.md)), so set it only for customers with an account and leave it `null` for guests. Never use a shared placeholder such as `"guest"` or `"0"`: every guest would become the same customer and could be offered another guest's saved payment method. An empty or blank value is treated like `null`. Leaving it empty when updating a transaction does not remove a customer ID that the transaction already has.
* **Settings:** Currency, Language, Success/Fail URLs (as `Url` value objects).

**2. The "Upsert" Strategy**
One of the hardest problems in payment integration is handling browser navigation.

* **Scenario:** A user clicks "Pay", goes to the payment page, realizes they forgot a coupon, hits "Back", adds the coupon, and clicks "Pay" again.
* **Problem:** Naive integrations create a second transaction.
* **Solution:** The **upsert** method. It **Updates** the existing transaction associated with the cart, and only **Creates** a new one when that transaction can no longer be updated. See [Modifying the Cart](#modifying-the-cart) for the exact rules.

**3. Persistence Strategy**
The library creates transactions, but it does not know where to store the resulting Wallee Transaction ID (Session? Database? Cache?).

You must implement the `TransactionPersistenceInterface` to bridge this gap. This ensures that subsequent calls reuse the same Wallee Transaction ID.

**4. Integration Modes**
The engine supports multiple ways to present the payment form, controlled via **Settings**:

* **Payment Page:** Redirects the user to a hosted Wallee URL.
* **Iframe:** Renders the form inside your shop via JavaScript.
* **Lightbox:** Renders the form in a modal overlay.

**5. Confirmation: Implicit vs Explicit**

The standard integration modes (**Payment Page**, **Iframe**, **Lightbox**) confirm the transaction **implicitly**: when the customer interacts with the payment widget, the Wallee Portal confirms and processes the transaction on its own — shop code never needs to confirm it.

Explicit confirmation with `TransactionService::confirmTransaction($spaceId, $transactionId)` is for flows where the shop confirms the transaction itself:

* **Manual creation** — MOTO / backend admin orders placed by a merchant on behalf of the customer, where no payment widget is shown.
* **Confirming at order placement** — the shop locks the transaction once its order exists.

The method only confirms; it never changes the transaction's data, and it returns the confirmed transaction, read again after the confirmation. Once a transaction is confirmed its data can no longer be changed, so a shop that has to send its final order data (for example the order number) does it first, with `upsert()` right before confirming:

```php
$transaction = $transactionService->upsert($context, $persistence);

if ($transaction->id !== $transactionId) {
    // The transaction could not be updated and a new one was created. Do not confirm it
    // in place of the one the customer is paying: treat the checkout as failed.
}

$transactionService->confirmTransaction($spaceId, $transaction->id);
```

Compare the returned ID before confirming: `upsert()` creates a new transaction when the existing one is no longer `PENDING`, for example because a double submit already confirmed it.

* **Already `CONFIRMED`:** the transaction is returned unchanged, so repeating the call is safe, also after a confirmation whose response was lost.
* **Neither `PENDING` nor `CONFIRMED`:** a `TransactionNotConfirmableException` is thrown. Its `state` property holds the state the transaction was found in, so the shop can cancel its own order.
* **Conflicts with other requests and temporary connection errors:** the transaction is read again and the confirmation is retried, up to three attempts. If none succeeds, the last failure is thrown as a `TransactionException`.
* **Any other failure:** it is thrown as a `TransactionException` at once, without retrying.

`TransactionNotConfirmableException` extends `TransactionException`.

### Custom UI Rendering

The Iframe and Lightbox modes ship a ready-made script tag via `TransactionService::getPaymentUrl()`. If your frontend needs the raw pieces instead — a reactive framework (Vue, React, Alpine.js) that manages its own markup and state — use `IntegratedPaymentRenderService` directly:

```php
$data = $renderService->getMetadata($javascriptUrl, $method->id, 'iframe');
$jsTags = $renderService->renderJs($data, new RenderOptions(containerId: 'custom-payment-container'));
```

`getMetadata()` returns the `PaymentIntegrationData` DTO your frontend can key its own state off; `renderJs()`/`renderHtml()` turn it into the same script the built-in modes inject, so you own the surrounding HTML while the SDK still owns the payment widget itself. `RenderOptions` also accepts a `$nonce`, for shops running a strict CSP.

## Line Items

Each `LineItem` represents one row of the cart — a product, shipping, a fee, or a discount — distinguished by its `$type`:

- `LineItem::TYPE_PRODUCT` (the default)
- `LineItem::TYPE_SHIPPING`
- `LineItem::TYPE_FEE`
- `LineItem::TYPE_DISCOUNT` — use a **negative** `amountIncludingTax` for discount lines.

```php
$item = new LineItem();
$item->uniqueId = 'sku-123';
$item->amountIncludingTax = 150.00;
$item->type = LineItem::TYPE_PRODUCT; // TYPE_DISCOUNT, with a negative amount, for a discount line
$item->addTax(new Tax('VAT', 7.7));
```

### Per-Item Discounts

A `TYPE_DISCOUNT` line item represents a discount as its own row (e.g. a cart-wide coupon). If instead a single product's price was reduced (e.g. a sale price on that SKU), report the discount on `$item->discountIncludingTax` so the Wallee Portal can display and reconcile it accurately — `$item->amountIncludingTax` should already reflect the discounted (final) price:

```php
$item->amountIncludingTax = 90.00;   // Final price, after the discount
$item->discountIncludingTax = 10.00; // The discount applied (original price was 100.00)
```

Compute this as the item's pre-discount amount minus `$item->amountIncludingTax` (e.g. for a Magento quote item, `rowTotalInclTax - amountIncludingTax`), or the discount amount directly for a shipping line. Leave it `null` (the default) if the item has no per-item discount.

### Custom Attributes

Attach shop-specific details (e.g. "Size: M", "Color: Blue") via `LineItemAttribute`, which the Wallee Portal renders as `label: value` pairs:

```php
$item->attributes = new LineItemAttributeCollection(
    new LineItemAttribute(id: 'size', label: 'Size', value: 'M'),
    new LineItemAttribute(id: 'color', label: 'Color', value: 'Blue'),
);
```

`$id` and `$value` are self-sanitized on construction (`$id` is lowercased to alphanumeric characters and capped at 40 characters; `$value` is capped at 512 characters), so oversized or malformed shop data doesn't need to be validated beforehand.

### Taxes

Add one or more `Tax` entries via `$item->addTax()`:

```php
$item->addTax(new Tax('VAT', 7.7)); // 7.7% VAT
```

`$title` must be at least 2 characters — this is the one case that fails fast rather than silently truncating, since there's no sensible way to auto-correct a too-short title — and is capped at 40 characters if longer.

### Line Items Must Match the Total

Before a transaction is sent, its line items are checked against `TransactionContext::$expectedGrandTotal`, after rounding to the currency's precision:

- **A small difference** is balanced with a `Rounding Adjustment` line item (unique ID `rounding-adjustment`), a fee or a discount depending on the direction. The cart is sent with that extra line. "Small" means up to **10 minor units of the transaction's currency**: 0.10 EUR or CHF, 10 JPY (which has no minor unit), 0.010 BHD or KWD (which have three decimals).
- **A larger difference** throws a `TransactionException` and nothing is sent. So does any difference while line item consistency is turned off in your settings (`getLineItemConsistencyEnabled()` returning `false`).
- **A negative total** (for example gift cards worth more than the cart) is capped at zero: discount lines are reduced so the line items add up to 0.00.

If your shop's carts can legitimately end further off the total, for example because many lines are rounded one by one, raise the limit with `getLineItemConsistencyMaxMinorUnits()` in your settings provider. It returns the number of minor units (`50` allows 0.50 EUR, 50 JPY or 0.050 BHD); `null` keeps the default of 10, and a negative number is rejected with an `\InvalidArgumentException`.

These checks apply to creating and updating the transaction alike, so `upsert()` sends the same cart whether it creates a transaction or updates the existing one. A cart rejected by them is your shop's error to fix: `upsert()` throws instead of creating a new transaction for it, and the transaction in your session is kept.

## Integration Guide

### Step 1: Implement Persistence

Create a class that implements `TransactionPersistenceInterface`. This allows the library to store the Wallee Transaction ID against your cart/session.

```php
// The one method the host application must implement.
public function persist(int $transactionId): void
{
    $_SESSION['wallee_transaction_id'] = $transactionId;
}
```

### Step 2: Configure the Service

Inject the necessary dependencies. In a real application, use your Dependency Injection Container.

```php
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;

$sdkProvider = new SdkProvider(new Settings($settingsProvider));
$gateway = new TransactionGateway($sdkProvider, $logger, $settings);
$transactionService = new TransactionService($gateway, $consistencyService, $logger);
```

### Currency-Aware Rounding

`LineItemConsistencyService` rounds line item amounts to the number of decimal places the transaction's currency actually uses, not always 2. Most currencies use 2 decimals, but some (e.g. `JPY`, `KRW`) have no minor unit at all, and others (e.g. `BHD`, `KWD`) use 3.

If your shop needs to round a monetary amount to the same currency-correct precision elsewhere (e.g. before displaying a price), use `CurrencyRoundingService` directly:

```php
use Wallee\PluginCore\GlobalData\Currency\CurrencyRoundingService;

CurrencyRoundingService::round(1500.756, 'JPY'); // 1501.0   (0 decimals)
CurrencyRoundingService::round(10.1256, 'KWD');  // 10.126   (3 decimals)
CurrencyRoundingService::round(10.126, 'EUR');   // 10.13    (2 decimals, the default)
```

It lives alongside the `Currency` entity under [Global Data](../1-Getting-Started/GlobalData.md#currency-correct-rounding), which also documents `decimalsFor()` and `areAmountsEqual()`.

### Step 3: The Checkout Controller

Inside your "Pay" or "Review" controller action:

```php
$context->lineItems = new LineItemCollection(...$cart->getMappedLineItems());
$transaction = $transactionService->upsert($context, new ShopPersistenceStrategy());

// Integration mode decides what happens next: redirect, or inject into the page.
$paymentUrl = $transactionService->getPaymentUrl($spaceId, $transaction->id)->value;
```

👉 **See this in action:** [3_start_checkout.php](../examples/2-Checkout-Flow/3_start_checkout.php)

## Modifying the Cart

Once a transaction exists, the [Upsert Strategy](#core-concepts) above lets you re-read and update it instead of creating a duplicate — the "added a coupon, hit back" scenario.

👉 **See this in action:** [4_modify_cart.php](../examples/2-Checkout-Flow/4_modify_cart.php), which re-reads a session's transaction, updates its line items, and finally sends the order to a different shipping recipient.

### What `upsert()` does with an existing transaction

A transaction's data can only be changed while it is `PENDING`, before it is confirmed. `upsert()` follows these rules:

* **The transaction is `PENDING`:** it is updated in place and the same transaction is returned.
* **Another request changes the transaction at the same moment:** this happens when several requests of one checkout run in parallel (for example while the customer picks a shipping method). `upsert()` reads the transaction again and retries a few times, and does **not** create a second transaction. If the conflict persists, the existing transaction is returned unchanged, so the changes of that call are not applied. The next call, or the confirmation step, sends the current cart again.
* **The transaction is no longer `PENDING`, cannot be found, or the update is rejected for another reason:** a new transaction is created and its ID is passed to your `TransactionPersistenceInterface`.
* **The line items do not match the total:** see [Line Items Must Match the Total](#line-items-must-match-the-total). A small difference is balanced before the update is sent; a larger one throws, and no new transaction is created.

Compare the returned transaction's ID with the one you had before: when it differs, a new transaction was created. Anything already shown to the customer for the old one, such as an Iframe or Lightbox, must be loaded again with the new transaction.

## Available Payment Methods

To find out which payment methods a customer can actually use for a given transaction, use `TransactionService::getAvailablePaymentMethods()`:

```php
use Wallee\PluginCore\PaymentMethod\PaymentMethodSorting;

$methods = $transactionService->getAvailablePaymentMethods($spaceId, $transaction->id, PaymentMethodSorting::NAME);
```

This is **eligibility-aware**: it only returns methods that can actually be used for *this* transaction — filtered by the transaction's currency, amount, customer, and the space's integration mode. It's the correct method to call when rendering the payment method list at checkout.

> [!IMPORTANT]
> Don't confuse this with `PaymentMethodService::getPaymentMethods()` (see [Payment Method docs](PaymentMethod.md)). That method returns every payment method *configured* in the space, with no regard for whether a specific transaction is eligible for it — it's meant for admin/settings screens and for syncing the Wallee Portal's configuration into your own database, not for deciding what to show a customer at checkout.

`$sortBy` controls ordering:
- **`PaymentMethodSorting::DEFAULT`** — whatever order the API returns.
- **`PaymentMethodSorting::NAME`** — still primarily ordered by the merchant's configured display order (`sortOrder`); alphabetical-by-title is only used to break ties between methods that share the same `sortOrder`. It is not a pure alphabetical sort.

👉 **See this in action:** [4_modify_cart.php](../examples/2-Checkout-Flow/4_modify_cart.php), which re-fetches the available methods after the cart changes — a re-fetch is needed because a cart change can shift eligibility (e.g. a new total crossing a payment method's amount limit).

## Confirming the Transaction

With a transaction created (and optionally modified), and the [available payment methods](#available-payment-methods) known, confirm the transaction in whichever [Integration Mode](#core-concepts) your space uses:

* **Payment Page** — see [5_confirm_payment_page.php](../examples/2-Checkout-Flow/5_confirm_payment_page.php).
* **Iframe** — see [5_confirm_iframe.php](../examples/2-Checkout-Flow/5_confirm_iframe.php).
* **Lightbox** — see [5_confirm_lightbox.php](../examples/2-Checkout-Flow/5_confirm_lightbox.php).
* **Manual / explicit `confirmTransaction()`** (MOTO, backend admin orders) — see [5_confirm_manual.php](../examples/2-Checkout-Flow/5_confirm_manual.php). Confirming alone does not charge the transaction; without a widget to trigger it implicitly, you must also apply its [charge flow](Charge.md#when-you-do-need-applyflow-explicit-flows) explicitly.
* **Custom UI** (a reactive frontend built on [IntegratedPaymentRenderService](#custom-ui-rendering)) — see [5_confirm_custom_ui.php](../examples/2-Checkout-Flow/5_confirm_custom_ui.php).

## Context Used by a Transaction

Once a transaction has been processed, it carries two small read-only value objects describing the context it actually ran in:

- **`TransactionEnvironment`** (`$transaction->environment`): the space view (`spaceViewId`) and language (`language`) the transaction ran under.
- **`TransactionPaymentMethod`** (`$transaction->paymentMethod`): the payment method configuration ID (`paymentMethodId`), connector ID (`connectorId`) and payment method image URL (`resolvedImageUrl`) the transaction was processed with.

```php
$transaction = $transactionService->getTransaction($spaceId, $transactionId);

$language = $transaction->environment?->language;           // e.g. 'de-CH'
$iconUrl  = $transaction->paymentMethod?->resolvedImageUrl; // null until a method is selected
```

See [6_transaction_context.php](../examples/2-Checkout-Flow/6_transaction_context.php) for a runnable script.

`getTransaction()` throws a `TransactionException` when the transaction cannot be read. When the ID comes from somewhere that may be stale — a session, a URL, an old order — use `findTransaction()` instead: it returns `null` when the transaction does not exist and throws only for other failures.

```php
$transaction = $transactionService->findTransaction($spaceId, $transactionId);
if ($transaction === null) {
    // Unknown ID: start a new checkout instead of failing.
}
```

`$environment` is always present on a transaction you read back, though its individual properties are null when the API reported no explicit values. `$paymentMethod` is null while the customer has not yet chosen how to pay.

Both hold the values that were *used* for that one transaction rather than pointing at the merchant's live configuration. A merchant can rename a payment method, re-point it at another connector, replace its icon or disable it; a space view's branding and the shop's default language can change too. Copying the few values that were in effect means re-reading last year's order still describes the checkout the customer actually saw, and costs no extra API call.

When you want *current* values instead — a payment method's present title, description or availability — use `paymentMethodId` to look the live configuration up via the [Payment Method](PaymentMethod.md) feature.

## Searching Transactions

`searchTransactions()` returns the transactions matching a `TransactionSearchCriteria`: a `limit`, a `sortField` and `sortOrder` (`'ASC'` or `'DESC'`, newest `id` first by default), and `filters`.

A plain `'field' => value` entry in `filters` matches transactions whose field equals the value. For any other comparison, add a `SearchFilter` with a field, a `SearchOperator` and a value. Both forms can be mixed in one array, and every filter must match (they are combined with AND). Several `SearchFilter` entries may name the same field, for example both ends of a date range.

Order numbers can be reused, for example after a shop reset. To find the transaction of order `10000123` without matching an old one with the same number, limit the search to the last 3 months:

```php
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Transaction\TransactionSearchCriteria;

$criteria = new TransactionSearchCriteria(
    limit: 1,
    filters: [
        'merchantReference' => '10000123', // equality
        new SearchFilter('createdOn', SearchOperator::GREATER_THAN, new \DateTimeImmutable('-3 months')),
    ],
);
$transaction = $transactionService->searchTransactions($spaceId, $criteria)->first();
```

The operators:

| `SearchOperator` | Matches when the field… | Value |
|---|---|---|
| `EQUALS` / `NOT_EQUALS` | equals / does not equal the value, ignoring upper and lower case | required |
| `EQUALS_IGNORE_CASE` / `NOT_EQUALS_IGNORE_CASE` | the same as `EQUALS` / `NOT_EQUALS` | required |
| `GREATER_THAN` / `GREATER_THAN_OR_EQUAL` | is greater (later) than / greater than or equal to the value | required, not a boolean |
| `LESS_THAN` / `LESS_THAN_OR_EQUAL` | is less (earlier) than / less than or equal to the value | required, not a boolean |
| `CONTAINS` / `NOT_CONTAINS` | contains / does not contain the text, ignoring upper and lower case | required, a string |
| `IS_NULL` / `IS_NOT_NULL` | has no value / has a value | none |

Equality and text comparisons always ignore upper and lower case: `'state' => 'fulfill'` finds `FULFILL` transactions.

A value is a string, number, boolean or `\DateTimeInterface`. A plain `'field' => null` entry matches transactions where the field has no value, like `IS_NULL`. A value can contain spaces, and either single or double quotes but not both: a value with both throws an `\InvalidArgumentException` when you search. Dates are compared including their time zone offset, so `new \DateTimeImmutable('-3 months')` means three months before now in your server's time zone. A `SearchFilter` whose value does not suit its operator throws an `\InvalidArgumentException` when you create it. Invoice searches take the same filters (see [Invoice](../3-Post-Payment/Invoice.md#finding-the-invoice-for-a-transaction)).

## Meta Data

`TransactionContext::$metaData` stores your own key/value data on the transaction when you create or update it — an ID from your shop that you need again later, for example. Every transaction you read back carries it in `$transaction->metaData`, so you don't have to keep a copy of it yourself:

```php
$context->metaData = ['shopPaymentMethodId' => '6001'];
$transaction = $transactionService->upsert($context, $persistence);

$shopPaymentMethodId = $transaction->metaData['shopPaymentMethodId'] ?? null; // '6001'
```

Values come back as strings, whatever type you set, and the array is empty when no meta data was stored. A recurring transaction created with `TransactionContext::fromTransaction()` keeps the original's meta data.

See [3_start_checkout.php](../examples/2-Checkout-Flow/3_start_checkout.php) for a runnable script.

## Showing Why a Payment Failed

When a payment fails, the customer is sent back to your shop's failure URL. `getFailureMessage()` gives you the reason to show them: the message the Wallee Portal provides for the customer, in your shop's language, or your own default when there is none.

```php
$message = $transactionService->getFailureMessage(
    $spaceId,
    $transactionId,
    'de-DE', // the shop's locale; 'de_DE' works too
    'Your payment could not be completed.', // shown when there is no reason to show
);
```

It never throws: when the transaction cannot be read, you get your default back, so a failure page can call it directly.

👉 **See this in action:** [8_show_failure_message.php](../examples/2-Checkout-Flow/8_show_failure_message.php)

## Holding an Order for Review

After a payment is captured, the Wallee Portal may raise a **delivery indication** asking the merchant to confirm the order is safe to ship. See **[DeliveryIndication.md](DeliveryIndication.md)** for reading an indication and recording that decision via `DeliveryIndicationService`.

## Enabling Recurring Payments (Tokenization)

If you intend to charge this customer again later without their presence (subscriptions, unscheduled follow-up charges), set `tokenizationMode` on `TransactionContext` before creating the transaction:

```php
use Wallee\PluginCore\Token\TokenizationMode as TokenizationModeEnum;

$context->tokenizationMode = TokenizationModeEnum::FORCE_CREATION;
```

This tells the API to generate a token from the customer's payment credentials once the transaction completes. It **cannot** be enabled retroactively after the fact — if you skip this at checkout, there is no token to charge later. See [Recurring Payments](../4-Background-Tasks/Recurring.md) for the full flow. The token that results — its versions, and how to resolve one back to a saved-card label — is covered in [Token](Token.md).

## Diagram

```mermaid
sequenceDiagram
    participant User
    participant ShopController
    participant PluginCore
    participant WalleeAPI

    User->>ShopController: Clicks "Go to Payment"
    ShopController->>PluginCore: upsert(Context, Persistence)
    
    alt Existing ID Found in Session
        PluginCore->>WalleeAPI: Update Transaction
    else No ID, or the transaction can no longer be updated
        PluginCore->>WalleeAPI: Create Transaction
        PluginCore->>ShopController: Call Persistence->persist(NewID)
    end
    
    WalleeAPI-->>PluginCore: Transaction Object
    PluginCore-->>ShopController: CreatedTransaction
    
    ShopController->>PluginCore: getPaymentUrl()
    PluginCore-->>ShopController: PaymentUrl VO (Page or JS)
    
    ShopController-->>User: Redirect or Show Iframe
```
