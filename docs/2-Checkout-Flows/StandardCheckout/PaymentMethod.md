# Payment Method Retrieval

This page covers retrieving the payment methods a merchant has configured in the Wallee Portal, and synchronizing them into your own storage.

## Overview

The `PaymentMethod` domain provides a consolidated entity for both retrieving the payment method **configurations** set up in a space (for admin/settings screens) and synchronizing those configurations into your own database.

> [!IMPORTANT]
> This is **not** what you use to decide which payment methods to offer a customer at checkout. `PaymentMethodService` returns every method configured in the space, regardless of whether a given transaction is actually eligible for it (currency, amount, customer country, and integration mode all affect eligibility). For checkout, use `TransactionService::getAvailablePaymentMethods()` instead — see [Checkout & Transaction Flow](Checkout.md#available-payment-methods).

Each `PaymentMethod` is one payment method **configuration**. Besides `id` (the configuration ID), `spaceId`, `state`, `title`, `description`, `sortOrder` and `imageUrl`, it carries `paymentMethodId`: the ID of the payment method it configures (credit card, invoice, ...). Several configurations can configure the same payment method.

The `$method->state` property is a strongly typed `Wallee\PluginCore\PaymentMethod\State` enum. Use `$method->state->value` when you need the string representation (e.g., for display or database storage). The valid states are: `ACTIVE`, `CREATE`, `DELETED`, `DELETING`, and `INACTIVE`. A payment method in a state this library does not know yet is reported as `INACTIVE`, so it is not offered, and a warning with the reported state is logged; the other payment methods are returned as usual.

## Usage

To retrieve payment methods, use the `PaymentMethodService`.

```php
$paymentMethodService = new PaymentMethodService($gateway, $repository, $logger);

foreach ($paymentMethodService->getPaymentMethods($spaceId) as $method) {
    echo $method->title->getDefault() . " (ID: {$method->id})\n";
}
```

## Titles and Descriptions in Your Shop's Languages

Each request returns titles and descriptions in one language only. Pass every locale your shop displays, and the result carries all of them in `$method->title` and `$method->description`:

```php
$methods = $paymentMethodService->getPaymentMethods($spaceId, null, ['de_DE', 'fr_FR', 'en_US']);

foreach ($methods as $method) {
    echo $method->title->localize('de_DE'); // "Kredit-/Debitkarte"
}
```

Locales are accepted as `de_DE` or `de-DE`. `getPaymentMethod()` and `synchronize()` take the same list as their last argument. Each locale costs one extra request (one extra paged search for a list), so pass only the locales you actually display.

If you pass no locales, only the API's default language (en-US) comes back, and `localize()` returns the English text for every locale. When the API has no translation for a locale you asked for, `localize()` falls back to the text it has, and a `DEBUG` entry lists the locale and the affected payment method IDs.

## One Payment Method per Payment Method Type

Most plugins show each configuration as its own payment method. If your plugin instead offers one payment method per payment method type (one "Credit Card", one "Invoice", ...), restrict the transaction to the configurations of the type the customer chose. Pass its `paymentMethodId` as the last argument of `getPaymentMethods()`, ask for the `ACTIVE` configurations only, and use their IDs as the transaction's allowed payment method configurations:

```php
$configurations = $paymentMethodService->getPaymentMethods($spaceId, State::ACTIVE->value, [], $paymentMethodId);

$context->allowedPaymentMethodConfigurations = array_map(
    static fn (PaymentMethod $configuration): int => $configuration->id,
    $configurations->all(),
);
```

When the collection is empty, that payment method has no active configuration: don't offer it. Creating the transaction with an empty list would not restrict it at all.

See [9_payment_method_per_type.php](../../examples/2-Checkout-Flows/StandardCheckout/9_payment_method_per_type.php) for a runnable script.

## Synchronizing Payment Methods

Use `getPaymentMethods()` when you need the space's configured methods on demand (e.g. an admin settings screen). Use `synchronize(int $spaceId, array $locales = []): void` instead when you want to keep a local mirror of them — for example, in a cron job, an admin-triggered sync or [whenever a payment method changes](../../4-Background-Tasks/Webhook-Processor.md#changes-without-a-new-state-setnotifyeverychange) — so the rest of your plugin can query its own database instead of calling the API on every request.

Neither method is eligibility-aware; for what to actually offer a customer during checkout, see [`TransactionService::getAvailablePaymentMethods()`](Checkout.md#available-payment-methods).

`synchronize()` fetches the current methods from the Wallee Portal, diffs them against what your plugin already has stored, and calls the matching operation on your repository — you never write the diffing logic yourself. To use it, implement `PaymentMethodRepositoryInterface`:

- **`getExistingExternalIds(int $spaceId): array`** — return the external IDs your plugin already has stored for this space. You can return either a plain list of IDs (`[100, 200]`), or, for smarter sync that skips methods that haven't actually changed, an `[externalId => signature]` map using `PaymentMethod::getSignature()`.
- **`create(PaymentMethod $method, int $spaceId): void`** — called for a method the API returned that you don't have yet.
- **`update(PaymentMethod $method, int $spaceId): void`** — called for a method you already have, when its signature changed (or when you're not using signatures).
- **`deactivateByExternalId(int $externalId, int $spaceId): void`** — called for a method you have stored that the API no longer returns.

```php
$paymentMethodService = new PaymentMethodService($gateway, $repository, $logger);
$paymentMethodService->synchronize($spaceId, ['de_DE', 'fr_FR', 'en_US']);
```

When it finishes, it logs a summary at `INFO` level — `created`, `updated`, `skipped`, and `deactivated` counts — so you can confirm a sync run without stepping through your repository's persistence code.

See [2_synchronize_payment_methods.php](../../examples/2-Checkout-Flows/StandardCheckout/2_synchronize_payment_methods.php) for a full runnable script, including a sample repository implementation.

> [!TIP]
> The IDs you store here are **configuration** IDs. When you later resolve a customer's saved credentials back to one of these records, match `PaymentMethod::$id` against `TokenVersion::$paymentMethodConfigurationId` — never against `paymentMethodId`. See [Token](Token.md).

## Utility Methods

The `PaymentMethod` entity includes convenience methods to reduce string-manipulation boilerplate in client plugins.

### `getRelativeImagePath(): string`

The API returns absolute image URLs containing a `/resource/` path segment and query parameters for cache busting (e.g., `https://app-wallee.com/s/123/resource/payment/method/twint.svg?strategy=snapshot`). Use this method to extract just the clean relative file path (`payment/method/twint.svg`) for proxying, downloading, or mapping images natively.

```php
foreach ($paymentMethods as $method) {
    // Returns 'payment/method/twint.svg' — no manual string-stripping needed.
    $relativePath = $method->getRelativeImagePath();
}
```

Returns an empty string if `imageUrl` is `null`, and falls back to the full URL (minus query parameters) if no `resource/` segment is found.

## Examples

- [1_list_payment_methods.php](../../examples/2-Checkout-Flows/StandardCheckout/1_list_payment_methods.php): Fetches the available payment methods for a list of shop locales and prints each title and description per locale (see [Titles and Descriptions in Your Shop's Languages](#titles-and-descriptions-in-your-shops-languages)).
- [2_synchronize_payment_methods.php](../../examples/2-Checkout-Flows/StandardCheckout/2_synchronize_payment_methods.php): Retrieves methods and synchronizes them, with the shop's locales, into a sample repository (see [Synchronizing Payment Methods](#synchronizing-payment-methods) above).
- [9_payment_method_per_type.php](../../examples/2-Checkout-Flows/StandardCheckout/9_payment_method_per_type.php): Lists the payment methods in use with their active configurations, then restricts a transaction to the configurations of the chosen one (see [One Payment Method per Payment Method Type](#one-payment-method-per-payment-method-type)).
