<?php

declare(strict_types=1);

namespace MyPlugin\ExampleWebhookImplementation\Invoice;

use MyPlugin\ExampleWebhookImplementation\Transaction\GenericCommand;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Transaction\Invoice\State;
use Wallee\PluginCore\Webhook\Command\WebhookCommandInterface;
use Wallee\PluginCore\Webhook\Enum\InvoiceAction;
use Wallee\PluginCore\Webhook\InvoiceActionResolver;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerInterface;
use Wallee\PluginCore\Webhook\WebhookContext;

// 📖 Concept documentation: See docs/4-Background-Tasks/Webhook-Processor.md

class InvoiceListener implements WebhookListenerInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly InvoiceActionResolver $resolver,
    ) {
    }

    public function getCommand(WebhookContext $context): WebhookCommandInterface
    {
        // The resolver decides what the state means; the listener only picks the command.
        return match ($this->resolver->resolve(State::from($context->remoteState))) {
            InvoiceAction::MARK_PAID => new MarkPaidCommand($context, $this->logger),
            InvoiceAction::MARK_UNPAID => new MarkUnpaidCommand($context, $this->logger),
            InvoiceAction::IGNORE => new GenericCommand($context, $this->logger),
        };
    }
}
