<?php

declare(strict_types=1);

namespace MyPlugin\ExampleWebhookImplementation\Refund;

use Wallee\PluginCore\Webhook\Command\WebhookCommand;

// 📖 Concept documentation: See docs/4-Background-Tasks/Webhook-Processor.md

class SuccessfulCommand extends WebhookCommand
{
    public function execute(): mixed
    {
        $this->logger->debug("Refund/SuccessfulCommand: Loading Refund entity from SDK...");
        
        // [DEBUG] Detailed calculation info (Too noisy for production)
        $this->logger->debug("Refund/SuccessfulCommand: Calculating line item reductions for refund...");
        $this->logger->debug("Refund/SuccessfulCommand: Checking stock levels for return...");

        // [INFO] The result
        $this->logger->info("Refund/SuccessfulCommand: Creating Credit Memo in shop system.");

        // The order's new status depends on whether anything is left to refund:
        // $refund = $refundService->findById($this->context->spaceId, $this->context->entityId);
        // $order->setStatus($refund->isFullyRefunded() ? 'refunded' : 'partially_refunded');
        
        // Return data to allow LifecycleHandler to clean up the job
        return ['refund_id' => $this->context->entityId]; 
    }
}
