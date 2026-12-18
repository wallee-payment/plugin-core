<?php

namespace MyPlugin\ExampleCompletionListImplementation;

/**
 * Completion and Void List Example
 *
 * Shows every capture and void of a transaction, as an order's admin page would.
 * Failed and pending attempts are listed too, so the state is shown with each entry.
 *
 * USAGE:
 * php list_completions_and_voids.php [transaction_id]
 */

use Wallee\PluginCore\Charge\Attempt\Label;
use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionCompletionGateway;
use Wallee\PluginCore\Transaction\Completion\Exception\CompletionException;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletionService;

// 📖 Concept documentation: See docs/3-Post-Payment/Completion.md

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = (int)$common['spaceId'];
$sdkProvider = $common['sdkProvider'];
$logger = $common['logger'];

try {
    $transactionId = TransactionIdLoader::load($argv);
} catch (\Exception $e) {
    exit($e->getMessage());
}

$completionService = new TransactionCompletionService(
    new TransactionCompletionGateway($sdkProvider, $logger),
    $logger,
);

/**
 * Prints one completion or void with its failure reason and labels.
 *
 * @param list<Label> $labels
 */
function printEntry(string $title, string $state, ?LocalizedString $failureReason, array $labels): void
{
    echo " > $title: $state\n";
    if ($failureReason !== null) {
        echo "   Failure Reason: " . $failureReason->localize('en-US') . "\n";
    }
    foreach ($labels as $label) {
        echo "   Label {$label->descriptorId}: {$label->content}\n";
    }
}

try {
    $completions = $completionService->getCompletions($spaceId, $transactionId);
    $voids = $completionService->getVoids($spaceId, $transactionId);
} catch (CompletionException $e) {
    echo "[FAILED] " . $e->getMessage() . "\n";
    exit(1);
}

echo "Completions of transaction $transactionId: " . count($completions) . "\n";
foreach ($completions as $completion) {
    printEntry("Completion #{$completion->id}", $completion->state->value, $completion->failureReason, $completion->labels);
}

echo "Voids of transaction $transactionId: " . count($voids) . "\n";
foreach ($voids as $void) {
    printEntry("Void #{$void->id}", $void->state->value, $void->failureReason, $void->labels);
}
