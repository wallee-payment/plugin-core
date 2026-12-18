<?php

declare(strict_types=1);

namespace MyPlugin\ExampleWebhookImplementation\PaymentMethod;

use Wallee\PluginCore\Webhook\Command\WebhookCommand;

// 📖 Concept documentation: See docs/4-Background-Tasks/Webhook-Processor.md

class SynchronizeCommand extends WebhookCommand
{
    public function execute(): mixed
    {
        // In a plugin: $this->paymentMethodService->synchronize($this->context->spaceId, $locales);
        // It is safe to repeat, so it doesn't matter if the same change is delivered twice.
        $this->logger->info("PaymentMethod/SynchronizeCommand: Synchronizing the payment methods.");

        return true;
    }
}
