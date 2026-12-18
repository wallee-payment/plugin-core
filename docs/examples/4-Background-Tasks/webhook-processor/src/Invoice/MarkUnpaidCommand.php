<?php

declare(strict_types=1);

namespace MyPlugin\ExampleWebhookImplementation\Invoice;

use Wallee\PluginCore\Webhook\Command\WebhookCommand;

// 📖 Concept documentation: See docs/4-Background-Tasks/Webhook-Processor.md

class MarkUnpaidCommand extends WebhookCommand
{
    public function execute(): mixed
    {
        $this->logger->info("Invoice/MarkUnpaidCommand: Invoice will not be paid. Marking the order as unpaid for the merchant to review.");

        return true;
    }
}
