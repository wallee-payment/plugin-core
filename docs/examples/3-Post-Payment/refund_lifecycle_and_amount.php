<?php

namespace MyPlugin\ExampleRefundImplementation;

/**
 * Refund Lifecycle and Amount-Based Example
 *
 * This script demonstrates general transaction-level and amount-based refund operations:
 * - Validates refund limits (attempts an excessive refund to trigger a validation error).
 * - Creates a partial refund that gives money back for one item, without returning stock.
 * - Creates a full refund of the remaining transaction balance.
 * - Retries the last refund with the same external ID, as after a timeout: nothing is refunded twice.
 * - Fetches a single refund by ID (simulating a webhook processor lookup).
 * - Lists existing refunds and remaining refundable line items.
 * - Checks the amount left after each refund, and ends with a verdict
 *   (non-zero exit code if any check failed).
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
    $settings,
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

// Your ID for each refund. In a shop, use the ID of the credit note and save it with the refund:
// a retry has to send the same one. Here, every run of the script makes new refunds.
$creditNoteId = 'credit-note-' . time();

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

// Ask what is left to refund: what was captured, less the refunds made so far.
try {
    $currencyCode = $transactionService->getTransaction((int)$spaceId, $transactionId)->requireCurrency();
    $amountLeft = $refundService->getRefundableAmount((int)$spaceId, $transactionId);
    echo "Left to Refund: $amountLeft $currencyCode\n";

    list_refunds($refundService, (int)$spaceId, $transactionId);

    if ($amountLeft <= 0.0) {
        echo "\n⚠️  WARNING: Nothing is left to refund on the transaction.\n";
        echo "    Tests expecting to create new refunds will likely fail.\n";
    }
} catch (\Exception $e) {
    exit("Failed to load the refundable amount: " . $e->getMessage() . "\n");
}

// Test validation error by attempting to refund more than what is left.
echo "\n--- TEST 1: Validation Error (Refund Amount > Amount Left) ---\n";
$excessiveAmount = $amountLeft + 10.0;
$context = new RefundContext(
    transactionId: $transactionId,
    amount: $excessiveAmount,
    merchantReference: 'incorrect-amount-test',
    type: Type::MERCHANT_INITIATED_ONLINE,
    externalId: "$creditNoteId-too-high",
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

// Test a partial refund that only gives money back: the customer keeps the items.
echo "\n--- TEST 2: Partial Refund (Money Back on Swiss Watch) ---\n";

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

    $refundLineItem = new RefundLineItem(
        uniqueId: $targetItem->uniqueId,
        amount: 20.00, // What the customer gets back for the line.
    );

    $context = new RefundContext(
        transactionId: $transactionId,
        amount: null, // Computed from the line items; the refund reports it.
        merchantReference: 'partial-refund-test',
        type: Type::MERCHANT_INITIATED_ONLINE,
        externalId: "$creditNoteId-1",
        lineItems: new RefundLineItemCollection($refundLineItem),
    );

    try {
        $refund = $refundService->createRefund((int)$spaceId, $context);
        echo "SUCCESS: Partial Refund Created. ID: " . $refund->id . ", Amount: " . $refund->amount . ", State: " . $refund->state->value . "\n";
        $lastRefundId = $refund->id;
        $lastContext = $context;
        list_refunds($refundService, (int)$spaceId, $transactionId);

        // The next refund starts from what this one left.
        $expectedLeft = $currencyCode->round($amountLeft - $refund->amount);
        $amountLeft = $refundService->getRefundableAmount((int)$spaceId, $transactionId);
        expect(
            $problems,
            $amountLeft === $expectedLeft,
            "After the partial refund, $amountLeft is left to refund.",
            "After the partial refund, $expectedLeft should be left to refund, but $amountLeft is reported.",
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
if ($amountLeft > 0.0) {
    echo "Refunding remaining: $amountLeft\n";
    $context = new RefundContext(
        transactionId: $transactionId,
        amount: $amountLeft,
        merchantReference: 'final-refund-test',
        type: Type::MERCHANT_INITIATED_ONLINE,
        externalId: "$creditNoteId-2",
    );

    try {
        $refund = $refundService->createRefund((int)$spaceId, $context);
        echo "SUCCESS: Final Refund Created. ID: " . $refund->id . ", State: " . $refund->state->value . "\n";
        $lastRefundId = $refund->id;
        $lastContext = $context;
        $amountLeft = $currencyCode->round($amountLeft - $refund->amount);
    } catch (\Exception $e) {
        echo "FAILED: " . $e->getMessage() . "\n";
        $problems[] = $e->getMessage();
    }
} else {
    echo "No remaining amount to refund.\n";
}

// Test retrying a refund, as a shop does when the connection broke before the answer arrived.
// The same context, with the same external ID, returns the refund that was already made.
echo "\n--- TEST 4: Retry a Refund After a Timeout ---\n";
if (isset($lastContext)) {
    try {
        echo "Sending refund '{$lastContext->externalId}' again...\n";
        $retried = $refundService->createRefund((int)$spaceId, $lastContext);
        expect(
            $problems,
            $retried->id === $lastRefundId,
            "The same refund came back ({$retried->id}): the customer is not refunded twice.",
            "A second refund was created ({$retried->id}).",
        );
    } catch (\Exception $e) {
        echo "FAILED: " . $e->getMessage() . "\n";
        $problems[] = $e->getMessage();
    }
} else {
    echo "SKIPPED: No refund was created in the previous steps.\n";
}

// Test fetching a single refund by its ID, as a webhook processor would:
// webhook payloads carry a refund ID but no transaction ID.
echo "\n--- TEST 5: Fetch Refund by ID (Webhook Scenario) ---\n";
if (isset($lastRefundId)) {
    try {
        $refund = $refundService->findById((int)$spaceId, $lastRefundId);
        echo "SUCCESS: Fetched Refund $lastRefundId directly.\n";
        echo " > Transaction ID: {$refund->transactionId} (resolved from the API payload)\n";
        echo " > Amount: {$refund->amount} {$refund->currency}, State: {$refund->state->value}\n";
        echo " > Anything left to refund: " . ($refund->isFullyRefunded() ? 'no, fully refunded' : 'yes, or not known yet') . "\n";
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

// Show what is still refundable, line by line.
echo "\n--- TEST 6: Remaining Refundable Line Items ---\n";
try {
    $refundable = $refundService->getRefundableLineItems((int)$spaceId, $transactionId);
    $reportedLeft = $refundService->getRefundableAmount((int)$spaceId, $transactionId);
    if ($refundable->isEmpty()) {
        echo " > Nothing left to refund.\n";
    }
    foreach ($refundable as $item) {
        // Discount lines are listed too: a returned product takes its share with it.
        $label = $item->type === LineItem::TYPE_DISCOUNT ? ' [discount]' : '';
        echo " > Refundable: {$item->name}{$label} ({$item->amountIncludingTax}, qty {$item->quantity})\n";
    }
    expect(
        $problems,
        $reportedLeft === $amountLeft,
        "What is reported as refundable is what the refunds left ($reportedLeft).",
        "$reportedLeft is reported as refundable, but the refunds left $amountLeft.",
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
