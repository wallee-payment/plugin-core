# Installation

PluginCore is a Composer library. It carries no framework dependency and no storage layer of its own, so it drops into a shop plugin without dictating how that plugin is built.

## Requirements

| Requirement | Version |
|---|---|
| PHP | 8.2 or newer |
| Composer | 2.x |

The Wallee SDK is pulled in automatically as a dependency — you do not need to require it yourself.

## Install

```bash
composer require wallee/plugin-core
```

Then make sure Composer's autoloader is loaded, which most frameworks do for you:

```php
require_once __DIR__ . '/vendor/autoload.php';
```

## Configure Credentials

Every API call is authenticated with a Wallee Portal **User ID** and **API Secret**, and most are scoped to a **Space ID**. PluginCore reads these through a `SettingsProvider` you implement, so the credentials can come from wherever your platform already keeps configuration — a settings table, environment variables, or a config file.

```php
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Settings\Settings;

$settings = new Settings($mySettingsProvider);
$sdkProvider = new SdkProvider($settings);
```

`SdkProvider` is the single entry point the rest of the library is built on: every gateway takes one, and it owns the configured API client.

Extend `DefaultSettingsProvider` and implement `getSpaceId()`, `getUserId()` and `getApiKey()`. Its other methods return defaults you can override:

| Method | Default | What it sets |
|---|---|---|
| `getBaseUrl()` | `null` (production) | The API address. |
| `getIntegrationMode()` | `IntegrationMode::PAYMENT_PAGE` | How the payment form is shown. |
| `getLineItemConsistencyEnabled()` | `null` (on) | Whether a small gap between the line items and the total is balanced with an adjustment line. |
| `getLineItemConsistencyMaxMinorUnits()` | `null` (10) | The largest gap that adjustment may balance, in minor units of the currency. See [Line Items Must Match the Total](../2-Checkout-Flow/Checkout.md#line-items-must-match-the-total). |
| `getLineItemRoundingStrategy()` | `null` (per line item) | Whether line amounts are rounded one by one or only as a sum. |
| `getLogLevel()` | `null` (`'INFO'`) | The log level PluginCore logs at. |

> [!TIP]
> Pass a `ClientMetadataProviderInterface` as the second argument to identify your shop system and plugin version on every call. It is optional, but it is what makes a support case traceable back to a concrete installation — see [Plugin Identification](PluginIdentification.md).

## Provide a Logger

Every service and gateway takes a logger implementing `Wallee\PluginCore\Log\LoggerInterface`. It has exactly the PSR-3 methods (`emergency()` to `debug()`, and `log()`), and `psr/log` is optional; if it is installed, it must be version 2.x or 3.x:

- With `psr/log` installed, the interface extends `Psr\Log\LoggerInterface`, so your platform's PSR-3 logger only needs a class that declares PluginCore's interface:

  ```php
  use Wallee\PluginCore\Log\LoggerInterface;

  final class PluginLogger extends \Monolog\Logger implements LoggerInterface
  {
  }
  ```

  If you can't extend your platform's logger, a small class that implements the interface and forwards each call works too.
- Without `psr/log`, implement the same methods on a class of your own — see [`SimpleLogger.php`](../examples/Common/SimpleLogger.php) for a minimal one. The same class keeps working if `psr/log` is installed later.

## Verify the Install

The quickest check that credentials work is a global-data lookup, because it needs no Space ID and touches no merchant data:

```php
$currencies = $globalDataService->getCurrencies();
```

If that returns a populated collection, the client is configured correctly. See [Global Data](GlobalData.md) for the full set of lookups.

## Running the Examples

The runnable scripts under [`docs/examples/`](../examples/) are the fastest way to see a feature end to end. They are driven by environment variables rather than a settings implementation — see the [documentation index](../README.md#examples) for the variables to set.

## Next Steps

- [Error Handling](ErrorHandling.md) — how PluginCore reports failures, and which ones are worth retrying.
- [Checkout](../2-Checkout-Flow/Checkout.md) — create your first transaction.
