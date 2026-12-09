<?php

namespace MyPlugin\ExampleRefundImplementation;

/**
 * Refund Lifecycle and Amount-Based Example
 *
 * This script demonstrates general transaction-level and amount-based refund operations:
 * - Validates refund limits (attempts an excessive refund to trigger a validation error).
 * - Creates a partial refund as a price reduction adjustment (refunding money without returning stock, quantity = 0).
 * - Creates a full refund of the remaining transaction balance.
 * - Fetches a single refund by ID (simulating a webhook processor lookup).
 * - Lists existing refunds and remaining refundable line items.
 * - Checks that the remaining refundable line items are still reported after a partial refund,
 *   and ends with a verdict (non-zero exit code if any check failed).
 *
 * NOTE: For quantity-based partial refunds where physical units of stock are being returned,
 * see refund_quantity_and_stock.php.
 *
 * USAGE:
 * php refund_lifecycle_and_amount.php [transaction_id]
 */

use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\RefundCalculator;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\RefundService;
use Wallee\PluginCore\Refund\Type;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\InvoiceGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\RefundGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\TransactionGateway;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\TransactionService;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;

// 📖 Concept documentation: See docs/3-Post-Payment/Refund.md

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = $common['spaceId'];
$sdkProvider = $common['sdkProvider'];
$logger = $common['logger'];
$settings = $common['settings'];
// Load Transaction ID from command line arguments or environment.
try {
    $transactionId = TransactionIdLoader::load($argv);
} catch (\Exception $e) {
    exit($e->getMessage());
}

echo "Operating on Transaction ID: $transactionId\n";

// Setup required services.
$transactionGateway = new TransactionGateway($sdkProvider, $logger, $settings);
$refundGateway = new RefundGateway($sdkProvider, $logger);
$consistency = new LineItemConsistencyService($settings, $logger);

$transactionService = new TransactionService(
    $transactionGateway,
    $consistency,
    $logger
);

// Refunds are checked against what is left on the transaction, which the invoice describes.
$invoiceService = new InvoiceService(new InvoiceGateway($sdkProvider, $logger), $logger);

$refundService = new RefundService(
    $refundGateway,
    $transactionService,
    $invoiceService,
    $logger
);

// Problems found by the checks below; the script reports them at the end.
$problems = [];

// Records a check, so a missing piece of data fails loudly instead of printing an empty result.
function expect(array &$problems, bool $condition, string $passMessage, string $failMessage): void
{
    if ($condition) {
        echo " > CHECK OK: $passMessage\n";
        return;
    }
    echo " > CHECK FAILED: $failMessage\n";
    $problems[] = $failMessage;
}

// Helper to list refunds
function list_refunds(RefundService $service, int $spaceId, int $transactionId)
{
    echo "\nFetching Refunds for Transaction $transactionId...\n";
    try {
        $refunds = $service->getRefunds($spaceId, $transactionId);
        if ($refunds->isEmpty()) {
            echo " > No refunds found.\n";
            return;
        }
        foreach ($refunds as $refund) {
            echo " > Refund ID: {$refund->id}, Amount: {$refund->amount} {$refund->currency}, State: {$refund->state->value}\n";
            // Failed refunds carry the localized failure reason reported by the Wallee Portal.
            if ($refund->failureReason !== null) {
                echo "   Failure Reason: " . $refund->failureReason->localize('en-US') . "\n";
            }
        }
    } catch (\Exception $e) {
        echo " > Failed to list refunds: " . $e->getMessage() . "\n";
    }
}

// Load the current transaction to check its authorized and refunded amounts.
try {
    $transaction = $transactionService->getTransaction((int)$spaceId, $transactionId);
    echo "Current Authorized Amount: " . $transaction->authorizedAmount . "\n";
    echo "Already Refunded Amount:   " . $transaction->refundedAmount . "\n";

    list_refunds($refundService, (int)$spaceId, $transactionId);

    $remaining = $transaction->authorizedAmount - $transaction->refundedAmount;
    if ($remaining < 0.001) {
        echo "\n⚠️  WARNING: Transaction is already fully refunded.\n";
        echo "    Tests expecting to create new refunds will likely fail.\n";
    }
} catch (\Exception $e) {
    exit("Failed to load transaction: " . $e->getMessage() . "\n");
}

// Test validation error by attempting to refund more than the authorized amount.
echo "\n--- TEST 1: Validation Error (Refund Amount > Authorized) ---\n";
$excessiveAmount = $transaction->authorizedAmount + 10.0;
$context = new RefundContext(
    transactionId: $transactionId,
    amount: $excessiveAmount,
    merchantReference: 'incorrect-amount-test',
    type: Type::MERCHANT_INITIATED_ONLINE
);

try {
    $refundService->createRefund((int)$spaceId, $context);
    echo "FAILED: Expected InvalidRefundException was NOT thrown.\n";
    $problems[] = 'The over-refund was not rejected.';
} catch (InvalidRefundException $e) {
    echo "SUCCESS: Caught expected validation error: " . $e->getMessage() . "\n";
} catch (\Exception $e) {
    echo "FAILED: Caught unexpected exception: " . $e->getMessage() . "\n";
    $problems[] = $e->getMessage();
}

// Test a partial refund as a price-reduction adjustment (no stock returned).
echo "\n--- TEST 2: Partial Refund (Price Reduction on Swiss Watch) ---\n";

// Find 'sku-123' among what is left to refund, not in the original cart:
// after a partial capture or an earlier refund, the original line no longer applies.
$targetSku = 'sku-123';
$targetItem = null;
foreach ($refundService->getRefundableLineItems((int)$spaceId, $transactionId) as $item) {
    if ($item->sku === $targetSku) {
        $targetItem = $item;
        break;
    }
}

if ($targetItem) {
    echo "Found target item (sku-123) with Quantity: {$targetItem->quantity}\n";

    // Reduce the price of every unit by 10.00, without returning stock.
    $unitReduction = 10.00;
    $refundLineItem = new RefundLineItem(
        uniqueId: $targetItem->uniqueId,
        returnedQuantity: 0, // Not returning stock, just reducing price.
        unitPriceReduction: $unitReduction, // 10.00 * 2 items = 20.00 total.
    );
    $totalRefundAmount = RefundCalculator::calculateReduction($targetItem, $refundLineItem, $transaction->currency ?? 'EUR');

    echo "Calculated Refund: $unitReduction per unit * {$targetItem->quantity} units = $totalRefundAmount\n";

    $context = new RefundContext(
        transactionId: $transactionId,
        amount: $totalRefundAmount,
        merchantReference: 'partial-refund-test',
        type: Type::MERCHANT_INITIATED_ONLINE,
        lineItems: new RefundLineItemCollection($refundLineItem),
    );

    try {
        $refund = $refundService->createRefund((int)$spaceId, $context);
        echo "SUCCESS: Partial Refund Created. ID: " . $refund->id . ", State: " . $refund->state->value . "\n";
        $lastRefundId = $refund->id;
        list_refunds($refundService, (int)$spaceId, $transactionId);

        // A second partial refund starts from this state, so it must be reported
        // for as long as part of the balance is still refundable.
        $afterFirst = $transactionService->getTransaction((int)$spaceId, $transactionId);
        $stillOpen = $afterFirst->authorizedAmount - $afterFirst->refundedAmount > 0.001;
        $refundableAfter = $refundService->getRefundableLineItems((int)$spaceId, $transactionId);
        expect(
            $problems,
            !$stillOpen || !$refundableAfter->isEmpty(),
            "Refundable line items are still reported after the first partial refund ({$refundableAfter->count()}).",
            "Part of the balance is still open, but no refundable line items are reported.",
        );
    } catch (\Exception $e) {
        echo "FAILED: " . $e->getMessage() . "\n";
        $problems[] = $e->getMessage();
    }
} else {
    echo "SKIPPED: Target item 'sku-123' is not left to refund on the transaction.\n";
}

// Test refunding the entire remaining balance of the transaction.
echo "\n--- TEST 3: Refund Remaining Balance ---\n";
// Reload transaction
$transaction = $transactionService->getTransaction((int)$spaceId, $transactionId);
$remaining = $transaction->authorizedAmount - $transaction->refundedAmount;

if ($remaining > 0.001) {
    echo "Refunding remaining: $remaining\n";
    $context = new RefundContext(
        transactionId: $transactionId,
        amount: $remaining,
        merchantReference: 'final-refund-test',
        type: Type::MERCHANT_INITIATED_ONLINE
    );

    try {
        $refund = $refundService->createRefund((int)$spaceId, $context);
        echo "SUCCESS: Final Refund Created. ID: " . $refund->id . ", State: " . $refund->state->value . "\n";
        $lastRefundId = $refund->id;
    } catch (\Exception $e) {
        echo "FAILED: " . $e->getMessage() . "\n";
        $problems[] = $e->getMessage();
    }
} else {
    echo "No remaining amount to refund.\n";
}

// Test fetching a single refund by its ID, as a webhook processor would:
// webhook payloads carry a refund ID but no transaction ID.
echo "\n--- TEST 4: Fetch Refund by ID (Webhook Scenario) ---\n";
if (isset($lastRefundId)) {
    try {
        $refund = $refundService->findById((int)$spaceId, $lastRefundId);
        echo "SUCCESS: Fetched Refund $lastRefundId directly.\n";
        echo " > Transaction ID: {$refund->transactionId} (resolved from the API payload)\n";
        echo " > Amount: {$refund->amount} {$refund->currency}, State: {$refund->state->value}\n";
        // null means the API did not report it; an empty list means it reported none.
        echo " > Line items:         " . ($refund->lineItems === null ? 'not reported' : count($refund->lineItems)) . "\n";
        echo " > Reduced line items: " . ($refund->reducedLineItems === null ? 'not reported' : count($refund->reducedLineItems)) . "\n";
        foreach ($refund->lineItems ?? [] as $item) {
            echo " > Refunded item: {$item->name} ({$item->amountIncludingTax})\n";
        }
    } catch (\Exception $e) {
        echo "FAILED: " . $e->getMessage() . "\n";
        $problems[] = $e->getMessage();
    }
} else {
    echo "SKIPPED: No refund was created in the previous steps.\n";
}

// Show what is still refundable: what is left after the latest refund that has
// not failed, otherwise the invoice, otherwise the original cart.
echo "\n--- TEST 5: Remaining Refundable Line Items ---\n";
try {
    $refundable = $refundService->getRefundableLineItems((int)$spaceId, $transactionId);
    $finalState = $transactionService->getTransaction((int)$spaceId, $transactionId);
    $remainingAmount = $finalState->authorizedAmount - $finalState->refundedAmount;
    if ($refundable->isEmpty()) {
        echo " > Nothing left to refund.\n";
    }
    foreach ($refundable as $item) {
        // Discount lines are listed too: refund them together with the products.
        $label = $item->type === LineItem::TYPE_DISCOUNT ? ' [discount]' : '';
        echo " > Refundable: {$item->name}{$label} ({$item->amountIncludingTax}, qty {$item->quantity})\n";
    }
    expect(
        $problems,
        !$refundable->isEmpty() || $remainingAmount <= 0.001,
        "The refundable line items agree with the remaining amount ($remainingAmount).",
        "No refundable line items are reported, but $remainingAmount is still refundable.",
    );
} catch (\Exception $e) {
    echo "FAILED: " . $e->getMessage() . "\n";
    $problems[] = $e->getMessage();
}

echo "\n--- RESULT ---\n";
if ($problems === []) {
    echo "All checks passed.\n";
    exit(0);
}
echo count($problems) . " problem(s) found:\n";
foreach ($problems as $problem) {
    echo " - $problem\n";
}
exit(1);
