<?php

namespace MyPlugin\ExampleChangeLineItemsImplementation;

/**
 * Change Line Items Example
 *
 * A customer ordered several items, the payment is authorized, and one item turns out to
 * be out of stock. This script removes that item from the transaction. A capture afterwards
 * takes the new total.
 *
 * USAGE:
 * php change_line_items.php <transaction_id> [line_item_unique_id]
 * (Without a unique ID, the last product is removed. Run 3_start_checkout.php,
 * 4_modify_cart.php and a 5_confirm_*.php script to authorize a transaction with several
 * items, and capture.php afterwards to capture the new total.)
 */

use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\TransactionGateway;
use Wallee\PluginCore\Transaction\Exception\TransactionException;
use Wallee\PluginCore\Transaction\LineItemVersion\State as LineItemVersionState;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/3-Post-Payment/Completion.md

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = (int)$common['spaceId'];
$settings = $common['settings'];
$logger = $common['logger'];

$transactionId = (int)($argv[1] ?? 0);
if ($transactionId <= 0) {
    exit("USAGE: php change_line_items.php <transaction_id> [line_item_unique_id]\n");
}

$transactionService = new TransactionService(
    new TransactionGateway($common['sdkProvider'], $logger, $settings),
    new LineItemConsistencyService($settings, $logger),
    $settings,
    $logger,
);

try {
    $transaction = $transactionService->getTransaction($spaceId, $transactionId);

    $products = array_filter($transaction->lineItems, static fn (LineItem $item): bool => $item->type === LineItem::TYPE_PRODUCT);
    if (count($products) < 2) {
        exit("This example needs a transaction with at least two products.\n");
    }
    $removedId = $argv[2] ?? end($products)->uniqueId;

    // Your shop builds the complete new list from its changed order, as it does at checkout.
    // This script has no order, so it takes the transaction's items without the removed one.
    $lineItems = array_filter($transaction->lineItems, static fn (LineItem $item): bool => $item->uniqueId !== $removedId);

    // Your shop passes its order's new total.
    $newTotal = round(array_sum(array_column($lineItems, 'amountIncludingTax')), 2);

    echo "Authorized: {$transaction->authorizedAmount} {$transaction->currency}\n";
    echo "Removing $removedId; new total: $newTotal {$transaction->currency}\n";

    $version = $transactionService->updateLineItems(
        $spaceId,
        $transactionId,
        new LineItemCollection(...$lineItems),
        $newTotal,
    );
} catch (TransactionException $e) {
    // For example: the transaction is already captured, or the new total is too high.
    echo "[FAILED] " . $e->getMessage() . "\n";
    exit(1);
}

echo "Change: {$version->state->value}\n";

if ($version->state !== LineItemVersionState::SUCCESSFUL) {
    echo "The new line items do not apply. " . $version->failureReason?->localize('en-US') . "\n";
    exit(1);
}

$transaction = $transactionService->getTransaction($spaceId, $transactionId);
echo "Authorized now: {$transaction->authorizedAmount} {$transaction->currency}\n";
foreach ($transaction->lineItems as $item) {
    echo " > {$item->name} x{$item->quantity} = {$item->amountIncludingTax}\n";
}
echo "Run capture.php $transactionId to capture the new total.\n";
