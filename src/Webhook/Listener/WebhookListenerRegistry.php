<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Webhook\Listener;

use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;

/**
 * A registry that holds and finds webhook listeners.
 *
 * This version uses a map for direct, high-performance lookups.
 * It is designed to be easily configured by client plugins.
 */
class WebhookListenerRegistry
{
    /**
     * @var array<string, array<string, WebhookListenerInterface>>
     */
    private array $listeners = [];

    /**
     * @var array<int, bool>
     */
    private array $notifyEveryChange = [];

    /**
     * Registers a listener for a specific webhook name and state.
     *
     * @param WebhookListenerEnum $name The name of the webhook (e.g., WebhookName::Transaction).
     * @param string $state The state of the webhook (e.g., 'COMPLETED').
     * @param WebhookListenerInterface $listener The listener instance to handle this event.
     */
    public function addListener(WebhookListenerEnum $name, string $state, WebhookListenerInterface $listener): void
    {
        $this->listeners[$name->value][$state] = $listener;
    }

    /**
     * Finds the specific listener that supports the given webhook criteria.
     *
     * @param WebhookListenerEnum $name The name of the webhook.
     * @param string $state The state of the webhook.
     * @return WebhookListenerInterface|null The matching listener, or null if none is found.
     */
    public function findListener(WebhookListenerEnum $name, string $state): ?WebhookListenerInterface
    {
        return $this->listeners[$name->value][$state] ?? null;
    }

    /**
     * Retrieves all registered listeners.
     *
     * @return array<string, array<string, WebhookListenerInterface>> An associative array of all listeners.
     */
    public function getAllListeners(): array
    {
        return $this->listeners;
    }

    /**
     * Returns whether a webhook entity is configured to notify on every change.
     *
     * @param WebhookListenerEnum $name The webhook entity.
     * @return bool Returns false by default if no value was explicitly set.
     */
    public function getNotifyEveryChange(WebhookListenerEnum $name): bool
    {
        return $this->notifyEveryChange[$name->value] ?? false;
    }

    /**
     * Checks if a webhook listener with the given name and state exists in the registry.
     *
     * @param WebhookListenerEnum $name The webhook listener instance to check for.
     * @param string $state The state associated with the listener.
     * @return bool Returns true if the listener with the specified state exists, false otherwise.
     */
    public function hasListener(WebhookListenerEnum $name, string $state): bool
    {
        return isset($this->listeners[$name->value][$state]);
    }

    /**
     * Marks a webhook entity to notify on every change instead of only on state transitions.
     *
     * The listener registered for the entity's current state then also runs when the state
     * stayed the same, and may run more than once for the same change. Use it for commands
     * that can safely be repeated, such as synchronizing payment methods.
     *
     * @param WebhookListenerEnum $name The webhook entity to configure.
     * @param bool $notifyEveryChange Whether the entity should notify on every change.
     */
    public function setNotifyEveryChange(WebhookListenerEnum $name, bool $notifyEveryChange): void
    {
        $this->notifyEveryChange[$name->value] = $notifyEveryChange;
    }
}
