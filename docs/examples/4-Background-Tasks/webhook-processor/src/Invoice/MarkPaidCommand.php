<?php

declare(strict_types=1);

namespace MyPlugin\ExampleWebhookImplementation\Invoice;

use Wallee\PluginCore\Webhook\Command\WebhookCommand;

// 📖 Concept documentation: See docs/4-Background-Tasks/Webhook-Processor.md

class MarkPaidCommand extends WebhookCommand
{
    public function execute(): mixed
    {
        $this->logger->info("Invoice/MarkPaidCommand: Invoice settled. Marking the order as paid.");

        return true;
    }
}
