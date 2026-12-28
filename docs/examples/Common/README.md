# Common Example Helpers

This directory contains shared helper classes and a bootstrap script used by every runnable example under `docs/examples/`.

## Purpose

These files centralize common setup logic, such as:

- Autoloading dependencies.
- Reading configuration from environment variables.
- Providing a simple logger implementation.
- Providing a simple, file-based cache implementation.
- Handling session file persistence for transaction IDs.
- Initializing the SDK client.

## Files

- **bootstrap.php**: The main entry point for examples. It loads dependencies, validates credentials, and returns initialized services.
- **SimpleLogger.php**: A basic PSR-3 compatible logger that outputs to stdout. Debug messages are hidden; create it with `new SimpleLogger(debug: true)` to show them.
- **SimpleCache.php**: A basic file-based cache (implements `Wallee\PluginCore\SharedKernel\CacheInterface`), used by [fetch_global_data.php](../1-Getting-Started/fetch_global_data.php) to demonstrate caching label descriptors and by [skip_unchanged_update.php](../2-Checkout-Flows/StandardCheckout/skip_unchanged_update.php) to skip unchanged updates. For demonstration only — a real plugin points this at whatever cache the shop already has.
- **EnvSettingsProvider.php**: Reads settings (Space ID, User ID, API Secret) from environment variables.
- **FilePersistence.php**: Manages storing and retrieving transaction IDs in a local `session.json` file.
- **TransactionIdLoader.php**: Helper to load transaction IDs from CLI arguments or the session file.

## Usage in Examples

Example scripts should include `bootstrap.php` to get started quickly:

```php
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = $common['spaceId'];
$client = $common['sdkProvider'];
```

## Requirements

The following environment variables must be set:

- `PLUGINCORE_DEMO_SPACE_ID`
- `PLUGINCORE_DEMO_USER_ID`
- `PLUGINCORE_DEMO_API_SECRET`

Optional:

- `PLUGINCORE_DEMO_EXPRESS_CHECKOUT=1` switches Express Checkout on for the examples that render the wallet widget. It is off by default, exactly as it is for a shop that has not configured it.
