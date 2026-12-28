<?php

namespace MyPlugin\ExampleRefundImplementation;

/**
 * Amount-Only Fallback Example (Credit Note With Shipping)
 *
 * A credit note returns 1 unit of a line and also gives back 2.00 of shipping,
 * which is not a line item. The credit note's total is what the customer must get,
 * so it does not match the line items.
 *
 * Who should allow the amount-only fallback: plugins whose credit note amount is the
 * truth (it includes shipping, fees or goodwill that are not line items). Who should
 * not: plugins whose line items are the truth; they should leave the amount out, so
 * it is computed from the line items and always matches.
 *
 * The script runs three steps on the same transaction, each returning 1 unit of the
 * same line:
 * 1. 1 unit plus the shipping, fallback off: rejected. Nothing is refunded.
 * 2. 1 unit without an amount: refunded with its line item (the recommended way).
 * 3. The other unit plus the shipping, fallback on: refunded as amount-only.
 *
 * USAGE:
 * php refund_amount_only_fallback.php <transaction_id>
 * php refund_amount_only_fallback.php <session_file> <transaction_id>
 *
 * The transaction needs a captured line with quantity 2 or more. Run these first:
 *   php ../2-Checkout-Flows/StandardCheckout/3_start_checkout.php
 *   php ../2-Checkout-Flows/StandardCheckout/4_modify_cart.php   (sets the Swiss Watch to qty 2)
 *   php ../2-Checkout-Flows/StandardCheckout/5_confirm_manual.php
 *   php capture.php
 */

use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\Refund;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\RefundService;
use Wallee\PluginCore\Refund\Type as TypeEnum;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\InvoiceGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RefundGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/3-Post-Payment/Refund.md ("When Line Items Don't Add Up to the Amount")

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = (int)$common['spaceId'];
$sdkProvider = $common['sdkProvider'];
$logger = $common['logger'];
$settings = $common['settings'];

try {
    $transactionId = TransactionIdLoader::load($argv);
} catch (\Exception $e) {
    exit($e->getMessage());
}

$transactionGateway = new TransactionGateway($sdkProvider, $logger, $settings);
$consistency = new LineItemConsistencyService($settings, $logger);
$transactionService = new TransactionService($transactionGateway, $consistency, $settings, $logger);
$invoiceService = new InvoiceService(new InvoiceGateway($sdkProvider, $logger), $logger);
$refundService = new RefundService(new RefundGateway($sdkProvider, $logger), $transactionService, $invoiceService, $logger);

$shipping = 2.00; // Refunded on the credit note, but not a line item.
$returnedQuantity = 1.0; // Per step: the line needs 2 units, one for step 2 and one for step 3.

/**
 * Finds a line left on the transaction: the given one, or else the first product
 * line with at least 2 units.
 */
function findLineToReturn(RefundService $refundService, int $spaceId, int $transactionId, ?string $uniqueId = null): ?LineItem
{
    foreach ($refundService->getRefundableLineItems($spaceId, $transactionId) as $item) {
        if ($uniqueId !== null ? $item->uniqueId === $uniqueId : ($item->type !== LineItem::TYPE_DISCOUNT && $item->quantity >= 2)) {
            return $item;
        }
    }

    return null;
}

function printRefund(Refund $refund): void
{
    echo " > Refund ID: {$refund->id}, State: {$refund->state->value}\n";
    echo " > Amount refunded: {$refund->amount} {$refund->currency}\n";
    // null means the API did not report it; an empty list means it reported none.
    echo " > Line items on the refund: " . ($refund->lineItems === null ? 'not reported' : count($refund->lineItems)) . "\n";
}

// Your ID for each refund. In a shop, use the ID of the credit note and save it with the refund:
// a retry has to send the same one. Here, every run of the script makes new refunds.
$creditNoteId = 'credit-note-' . time();

echo "Credit notes on transaction $transactionId\n";

$line = findLineToReturn($refundService, $spaceId, $transactionId);
if ($line === null) {
    exit("SKIPPED: No product line with 2 units or more is left on transaction $transactionId.\n");
}

$currencyCode = $transactionService->getTransaction($spaceId, $transactionId)->requireCurrency();
$returnedLine = new RefundLineItem(uniqueId: $line->uniqueId, returnedQuantity: $returnedQuantity);
$lineValue = $refundService->calculateRefundAmount($spaceId, $transactionId, new RefundLineItemCollection($returnedLine));
$creditNoteTotal = $currencyCode->round($lineValue + $shipping);

echo "Each credit note returns $returnedQuantity of the {$line->quantity} × {$line->name} (worth $lineValue).\n";
echo "With $shipping of shipping, a credit note's total is $creditNoteTotal $currencyCode.\n";

// ==================================================================================
// STEP 1 — 1 unit plus the shipping, fallback off.
// ==================================================================================
// Sent: amount = the credit note's total, line items = the 1 unit returned.
// What happens: rejected with InvalidRefundException, before any API call.
// Nothing is refunded.
// Why: the line items add up to less than the amount (the shipping is missing).
// By default PluginCore never guesses which of the two is right, whatever the gap.
echo "\n--- STEP 1: Amount and line items disagree, fallback off ---\n";

try {
    $refundService->createRefund($spaceId, new RefundContext(
        transactionId: $transactionId,
        amount: $creditNoteTotal,
        merchantReference: 'credit-note-step-1',
        type: TypeEnum::MERCHANT_INITIATED_ONLINE,
        externalId: "$creditNoteId-1",
        lineItems: new RefundLineItemCollection($returnedLine),
    ));
    exit("UNEXPECTED: The refund was not rejected.\n");
} catch (InvalidRefundException $e) {
    echo "Rejected, as expected:\n " . $e->getMessage() . "\n";
} catch (\Exception $e) {
    exit("FAILED: " . $e->getMessage() . "\n");
}

// ==================================================================================
// STEP 2 — 1 unit without an amount (the recommended way).
// ==================================================================================
// Sent: no amount, line items = the 1 unit returned.
// What happens: the amount is computed from the line items and the refund keeps
// them: the API records which item came back. The shipping is not refunded.
// Why: this is the right call when the line items are the truth.
echo "\n--- STEP 2: 1 unit without an amount ---\n";

try {
    $refund = $refundService->createRefund($spaceId, new RefundContext(
        transactionId: $transactionId,
        amount: null, // Computed from the line items.
        merchantReference: 'credit-note-step-2',
        type: TypeEnum::MERCHANT_INITIATED_ONLINE,
        externalId: "$creditNoteId-2",
        lineItems: new RefundLineItemCollection($returnedLine),
    ));
    echo "Refunded with line items:\n";
    printRefund($refund);
} catch (\Exception $e) {
    exit("FAILED: " . $e->getMessage() . "\n");
}

// ==================================================================================
// STEP 3 — The other unit plus the shipping, fallback on.
// ==================================================================================
// Sent: amount = the credit note's total, line items = the other unit returned,
// with allowAmountOnlyFallback: true. The line is fetched again first, because
// step 2 changed what is left on it.
// What happens: every other check still runs (lines, quantities, what is left);
// then, since the amount does not match the line items, the refund is sent
// WITHOUT line items, for exactly the credit note's total. A warning is logged.
// Why: the caller said the amount is the truth. The API records only the amount,
// not which items came back, and reduces what is left proportionally.
echo "\n--- STEP 3: The other unit plus the shipping, fallback on ---\n";

$line = findLineToReturn($refundService, $spaceId, $transactionId, $line->uniqueId);
if ($line === null || $line->quantity < $returnedQuantity) {
    exit("SKIPPED: No unit is left on the line after step 2.\n");
}
$returnedLine = new RefundLineItem(uniqueId: $line->uniqueId, returnedQuantity: $returnedQuantity);
$creditNoteTotal = $currencyCode->round(
    $refundService->calculateRefundAmount($spaceId, $transactionId, new RefundLineItemCollection($returnedLine)) + $shipping,
);

try {
    $refund = $refundService->createRefund($spaceId, new RefundContext(
        transactionId: $transactionId,
        amount: $creditNoteTotal,
        merchantReference: 'credit-note-step-3',
        type: TypeEnum::MERCHANT_INITIATED_ONLINE,
        externalId: "$creditNoteId-3",
        lineItems: new RefundLineItemCollection($returnedLine),
        allowAmountOnlyFallback: true,
    ));
    echo "Refunded as amount-only ($creditNoteTotal $currencyCode, no line items):\n";
    printRefund($refund);
} catch (\Exception $e) {
    exit("FAILED: " . $e->getMessage() . "\n");
}
