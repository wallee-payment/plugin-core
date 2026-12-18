# Webhook Management

The Webhook Management module allows developers to programmatically manage webhook subscriptions in the Wallee Portal and validate incoming payloads.

## Overview

A webhook consists of two parts in the Wallee Portal:

1. **Webhook URL**: The endpoint where the Wallee Portal will send notifications.
2. **Webhook Listener**: The rule that defines which entity and state changes trigger a notification to a specific URL.

The module provides a unified `WebhookService` to handle these entities.

## Key Components

- **WebhookService**: Orchestrates installation (URL + Listener), synchronization against your listener registry, uninstallation, and updates.
- **WebhookConfig**: DTO carrying configuration data (URL, name, entity ID, state ID).
- **WebhookManagementGatewayInterface**: Connects `WebhookService` to the API. Pass it in when you create the service, then use the service for every call.

## Installation Flow

When installing a webhook, the service:

1. Creates the **Webhook URL** definition.
2. Uses the resulting ID to create a **Webhook Listener**.

```php
$config = new WebhookConfig(
    url: 'https://your-shop.com/webhook/callback', name: 'Order Authorization Listener',
    entity: WebhookListener::TRANSACTION, eventStates: [TransactionState::AUTHORIZED->value],
);
$webhookUrl = $webhookService->installWebhook($spaceId, $config); // returns the created WebhookUrl
```

👉 **See this in action:** [manage_webhooks.php](../examples/4-Background-Tasks/manage_webhooks.php)

## Synchronizing Listeners from Your Registry

`synchronizeWebhooks()` subscribes the space to exactly the webhooks your plugin handles. Pass it the `WebhookListenerRegistry` you build for the [Webhook Processor](Webhook-Processor.md): it finds the active webhook URL by its address (see [When the Callback Address Changes](#when-the-callback-address-changes)), or creates it, then makes sure there is one listener per registered entity, listening to the states you registered for that entity. Run it when the plugin is installed or upgraded, or when the merchant saves the configuration.

Listeners can't subscribe to the `CREATE` state, so `synchronizeWebhooks()` leaves it out of the states it subscribes to; an entity registered only for `CREATE` gets no listener. Keeping `CREATE` in your registry is fine, since the webhook processor can still use it.

```php
$webhookService->synchronizeWebhooks(
    $spaceId,
    'https://your-shop.com/webhook/callback',
    'My Plugin', // prefix for the URL name and the listener names
    $registry,
);
```

Listeners that already exist are left alone, so running it again is safe. After registering new states for an entity, or changing its `setNotifyEveryChange()` setting, pass `force: true` to recreate its listener.

### When the Callback Address Changes

The webhook URL is found by its address. If your shop's callback address changes (a domain move, a switch from `http` to `https`, a new route after a plugin update), the next run finds no URL with the new address, so by default it creates a new URL with new listeners. The URL with the old address stays, with its listeners, and keeps being notified at an address that no longer works; delete it yourself with `deleteWebhookUrl()`.

Pass `matchUrlByName: true` to have the URL follow the address instead:

```php
$webhookService->synchronizeWebhooks(
    $spaceId,
    'https://your-shop.com/webhook/callback',
    'My Plugin store-7', // unique to this installation
    $registry,
    matchUrlByName: true,
);
```

- An active URL with the new address is used as is, exactly as without the option.
- Otherwise, if exactly one active URL is named like the name prefix you pass, its address is changed to the new one. It keeps its listeners, and the rest of the run treats them as usual: kept, or recreated with `force: true`. The change is logged at `INFO` level with the old and the new address.
- If several active URLs carry that name, none is changed: a warning is logged and a new URL is created, as without the option.
- If none does, a new URL is created.

Turn it on only when the name prefix is unique to the shop installation, for example by including the store ID. Several installations that sync into one space under the same name (several stores of one shop, all as `My Plugin`) would otherwise move each other's URL to their own address.

👉 **See this in action:** [sync_webhooks.php](../examples/4-Background-Tasks/sync_webhooks.php)

## Signed Payloads

A listener can send **signed payloads** that carry the entity's state. When the signature checks out, the [Webhook Processor](Webhook-Processor.md#the-key-idea-state-driven-not-event-driven) uses the state from the payload without an extra API call. Unsigned payloads work too: their state is read from the API instead.

Whether a listener sends signed payloads is set on the listener in the Wallee Portal. PluginCore does not change it, on new or existing listeners, even when `synchronizeWebhooks()` is given `payloadSignatureEnabled`. `WebhookListener::$payloadSignatureEnabled` tells you how a listener is set:

```php
foreach ($webhookService->getWebhookListeners($spaceId, $webhookUrlId) as $listener) {
    echo $listener->name . ': ' . ($listener->payloadSignatureEnabled ? 'signed' : 'unsigned') . "\n";
}
```

## Reading URLs and Listeners

`getWebhookUrls()`, `getWebhookListeners()` and `listListeners()` return every matching record, however many the space holds: they read the API page by page, 100 records at a time, until the list ends. A space that has gone through many installations can hold thousands of records, so each call can take several requests.

URLs and listeners that are deleted or being deleted can't be used or deleted again, so they are left out:

- `getWebhookUrls($spaceId)` returns the `ACTIVE` URLs; pass another state to read those, for example `'DELETED'`.
- `getWebhookUrls($spaceId, null)` returns the URLs in any state except `DELETING` and `DELETED`.
- `getWebhookListeners()` and `listListeners()` return the listeners in any state except `DELETING` and `DELETED`.

`WebhookUrl::$state` tells you each URL's state, as a `Webhook\State`.

## Management Operations

### Updating the URL

If you need to move your endpoint, you can update the URL definition. The implementation handles the required **Optimistic Locking** (Read-Modify-Write) automatically.

```php
$webhookService->updateWebhookUrl($spaceId, $webhookUrlId, 'https://new-url.com/callback');
```

### Uninstallation

Deletes the listener, then the URL definition. If listener deletion fails, the operation stops there and the URL is left in place, so you can safely retry.

```php
$webhookService->uninstallWebhook($spaceId, $webhookUrlId, $listenerId);
```

## Usage Example

See the [example](../examples/4-Background-Tasks) directory for a fully working CLI script that demonstrates the full lifecycle:

1. Creating a Webhook.
2. Updating its URL.
3. Cleaning up (Uninstallation).

> [!TIP]
> Use the `WebhookConfig` to manage different states (e.g., FAILED, SUCCESSFUL) by creating multiple listeners pointing to the same Webhook URL.
