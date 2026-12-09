<?php

namespace MyPlugin\ExampleRefundImplementation;

/**
 * Quantity-Based Partial Refund Example (Stock Return)
 *
 * This script demonstrates a partial refund for a line item when returning
 * physical units of stock (quantity > 0).
 *
 * The short version:
 * - Source line items from the refundable state, not the original Transaction cart.
 * - Leave the amount out: it is computed from the line items, and the refund
 *   reports the amount refunded (first refund below).
 * - Or pass the amount: it must then match RefundCalculator's result to the cent
 *   (second refund below, which returns one more unit).
 * - To show the amount beforehand, use RefundCalculator::calculateReduction() with
 *   the transaction's currency: a returned unit is worth its share of the line's
 *   current total (2 of 3 units of a 10.00 line are worth 6.67).
 *
 * NOTE: For flat price-reduction adjustments (money-only refunds without returning items to stock),
 * see refund_lifecycle_and_amount.php.
 *
 * USAGE:
 * php refund_quantity_and_stock.php [transaction_id]
 *
 * For a target item with quantity > 1 to exist, run these first:
 *   php ../../Checkout/example/3_start_checkout.php
 *   php ../../Checkout/example/4_modify_cart.php   (bumps the Swiss Watch to qty 2)
 *   php ../../Checkout/example/5_confirm_manual.php
 *   php ../../Completion/example/capture.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../Common/bootstrap.php';

use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\GlobalData\Currency\CurrencyRoundingService;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Refund\Exception\InvalidRefundException;
use Wallee\PluginCore\Refund\LineItem\RefundLineItem;
use Wallee\PluginCore\Refund\LineItem\RefundLineItemCollection;
use Wallee\PluginCore\Refund\RefundCalculator;
use Wallee\PluginCore\Refund\RefundContext;
use Wallee\PluginCore\Refund\RefundService;
use Wallee\PluginCore\Refund\Type as TypeEnum;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\InvoiceGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RefundGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/3-Post-Payment/Refund.md

// Initialize Services via Bootstrap
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = (int)$common['spaceId'];
$sdkProvider = $common['sdkProvider'];
$logger = $common['logger'];
$settings = $common['settings'];

// Load Transaction ID
try {
    $transactionId = TransactionIdLoader::load($argv);
} catch (\Exception $e) {
    exit($e->getMessage());
}

echo "Calculating a safe partial refund for Transaction ID: $transactionId\n";

// Setup required services — identical DI pattern to refund_lifecycle_and_amount.php.
$transactionGateway = new TransactionGateway($sdkProvider, $logger, $settings);
$refundGateway = new RefundGateway($sdkProvider, $logger);
$consistency = new LineItemConsistencyService($settings, $logger);
$transactionService = new TransactionService($transactionGateway, $consistency, $logger);
$invoiceService = new InvoiceService(new InvoiceGateway($sdkProvider, $logger), $logger);
$refundService = new RefundService($refundGateway, $transactionService, $invoiceService, $logger);

// ==================================================================================
// Get the TRUE, captured line items — not the original Transaction cart.
// ==================================================================================
//
// A Transaction only describes the checkout *promise*. If the order was
// partially captured, the original cart no longer reflects what can actually
// be refunded. RefundService::getRefundableLineItems() resolves what is left
// for you: the line items after the latest refund that has not failed
// (pending ones included), otherwise those of the Invoice, otherwise the
// original cart. createRefund() checks the refund against the same line items.
//
// If you need more than the refundable line items (e.g. the invoice's state
// or paidOn date), fetch the Invoice directly:
//
//   use Wallee\PluginCore\Transaction\Invoice\InvoiceSearchCriteria;
//
//   $criteria = new InvoiceSearchCriteria(
//       limit: 1,
//       filters: ['completion.lineItemVersion.transaction.id' => $transactionId],
//   );
//   $invoice = $invoiceService->search($spaceId, $criteria)->first();
//   $capturedLineItems = $invoice?->lineItems;
//
// See docs/3-Post-Payment/Invoice.md for the full Invoice documentation.
echo "\n--- Fetching refundable line items ---\n";

try {
    $refundable = $refundService->getRefundableLineItems($spaceId, $transactionId);
} catch (\Exception $e) {
    exit("Failed to fetch refundable line items: " . $e->getMessage() . "\n");
}

if ($refundable->isEmpty()) {
    // An empty list is only expected once the whole amount has been refunded.
    $current = $transactionService->getTransaction($spaceId, $transactionId);
    $remaining = $current->authorizedAmount - $current->refundedAmount;
    if ($remaining > 0.001) {
        exit("Inconsistent state: no refundable line items are reported, but $remaining is still refundable.\n");
    }
    exit("Nothing left to refund on this transaction.\n");
}

// Discount lines are returned too: a refund of every product must include them,
// or it would leave the discount behind as a negative total and be rejected.
foreach ($refundable as $item) {
    $label = $item->type === LineItem::TYPE_DISCOUNT ? ' [discount]' : '';
    echo " > {$item->name}{$label} (sku: {$item->sku}, qty: {$item->quantity}, unit price: {$item->unitPriceIncludingTax})\n";
}

// A full line-item refund returns every line left, discount lines included.
// It is only shown here; this script goes on with a partial return.
$currencyCode = $transactionService->getTransaction($spaceId, $transactionId)->currency ?? 'EUR';
$fullRefundLines = [];
$fullRefundAmount = 0.0;
foreach ($refundable as $item) {
    $line = new RefundLineItem(uniqueId: $item->uniqueId, returnedQuantity: $item->quantity, unitPriceReduction: 0.0);
    $fullRefundLines[] = $line;
    $fullRefundAmount += RefundCalculator::calculateReduction($item, $line, $currencyCode);
}
echo "A full refund would return " . count($fullRefundLines) . " line(s) for "
    . CurrencyRoundingService::format($fullRefundAmount, $currencyCode) . ", discounts included.\n";

// ==================================================================================
// Select a line item with quantity > 1.
// ==================================================================================
// A partial *unit* return (as opposed to a price adjustment) only makes sense
// when more than one unit was purchased.
echo "\n--- Selecting a target line item (quantity > 1) ---\n";

$targetItem = null;
foreach ($refundable as $item) {
    if ($item->type !== LineItem::TYPE_DISCOUNT && $item->quantity > 1) {
        $targetItem = $item;
        break;
    }
}

if ($targetItem === null) {
    exit(
        "SKIPPED: No refundable line item with quantity > 1 was found.\n" .
        "Run 4_modify_cart.php (which sets the Swiss Watch to qty 2) before capturing, then try again.\n"
    );
}

echo "Target: {$targetItem->name} — quantity {$targetItem->quantity}, unit price {$targetItem->unitPriceIncludingTax}\n";

// ==================================================================================
// Define the partial return — return 1 unit, keep the rest.
// ==================================================================================
$returnedQuantity = 1.0;
$remainingQuantity = $targetItem->quantity - $returnedQuantity;

echo "Returning {$returnedQuantity} unit(s), keeping {$remainingQuantity} unit(s) at full price.\n";

// ==================================================================================
// Define the reduction for the remaining units.
// ==================================================================================
// We are not reducing the price of the remaining units, so the unit price
// reduction on the "remaining quantity" side of the formula is 0:
$unitPriceReduction = 0.0;

// ==================================================================================
// Calculate the total refund amount with RefundCalculator.
// ==================================================================================
// A returned unit is worth its share of the line's current total, rounded to the
// currency, and the unit price reduction applies to each unit kept. The refund
// below leaves the amount out, so it is computed from the line item; this is
// only to show the customer the amount before refunding, e.g. on a confirmation
// screen. Let RefundCalculator do the math, with the transaction's currency.
$refundLineItem = new RefundLineItem(
    uniqueId: $targetItem->uniqueId,
    returnedQuantity: $returnedQuantity,
    unitPriceReduction: $unitPriceReduction,
);
$totalRefundAmount = RefundCalculator::calculateReduction($targetItem, $refundLineItem, $currencyCode);

echo "\n--- Amount to Be Refunded ---\n";
echo "{$returnedQuantity} of {$targetItem->quantity} units of a {$targetItem->amountIncludingTax} line = {$totalRefundAmount} {$currencyCode}\n";

// ==================================================================================
// Build the RefundContext and execute it via RefundService::createRefund().
// ==================================================================================
// Note: PluginCore never exposes the SDK's internal "RefundCreate" model to
// shop plugins — RefundContext is the public building block; the gateway
// maps it to the SDK object internally, keeping the SDK dependency contained.
//
// We call RefundService::createRefund() here — NOT RefundGateway::refund()
// directly — because the Service layer runs business-rule validation before
// the request ever reaches the API: it checks the line item reductions, and
// their sum, against what is left on the transaction.
// Calling the gateway directly would skip these checks and let an
// inconsistent request reach the API unvalidated.
echo "\n--- Executing the Refund ---\n";

$context = new RefundContext(
    transactionId: $transactionId,
    amount: null, // Computed from the line items; the refund reports it.
    merchantReference: 'gold-standard-partial-refund',
    type: TypeEnum::MERCHANT_INITIATED_ONLINE,
    lineItems: new RefundLineItemCollection($refundLineItem),
);

try {
    $refund = $refundService->createRefund($spaceId, $context);
    echo "SUCCESS: Partial refund created. ID: {$refund->id}, State: {$refund->state->value}\n";
    echo "Amount refunded: {$refund->amount} {$refund->currency} (shown beforehand: {$totalRefundAmount})\n";
} catch (InvalidRefundException $e) {
    exit("FAILED (validation): " . $e->getMessage() . "\n");
} catch (\Exception $e) {
    exit("FAILED: " . $e->getMessage() . "\n");
}

// ==================================================================================
// The other option: pass the amount yourself.
// ==================================================================================
// Return one more unit of the same line, this time with the amount given. It must
// match the sum of the line item reductions to the cent, so compute it with
// RefundCalculator from the line as it is NOW: after the first refund the line is
// re-priced, and the next unit is valued against what is left.
echo "\n--- Executing a Second Refund, With the Amount Given ---\n";

$lineLeft = null;
foreach ($refundService->getRefundableLineItems($spaceId, $transactionId) as $item) {
    if ($item->uniqueId === $targetItem->uniqueId) {
        $lineLeft = $item;
        break;
    }
}

if ($lineLeft === null || $lineLeft->quantity < 1) {
    exit("SKIPPED: No unit of {$targetItem->name} is left to return.\n");
}

$secondLineItem = new RefundLineItem(
    uniqueId: $lineLeft->uniqueId,
    returnedQuantity: 1.0,
    unitPriceReduction: 0.0,
);
$secondAmount = RefundCalculator::calculateReduction($lineLeft, $secondLineItem, $currencyCode);
echo "1 of {$lineLeft->quantity} units of a {$lineLeft->amountIncludingTax} line = {$secondAmount} {$currencyCode}\n";

$secondContext = new RefundContext(
    transactionId: $transactionId,
    amount: $secondAmount, // Must match the line item reductions to the cent.
    merchantReference: 'gold-standard-partial-refund-2',
    type: TypeEnum::MERCHANT_INITIATED_ONLINE,
    lineItems: new RefundLineItemCollection($secondLineItem),
);

try {
    $secondRefund = $refundService->createRefund($spaceId, $secondContext);
    echo "SUCCESS: Partial refund created. ID: {$secondRefund->id}, State: {$secondRefund->state->value}\n";
    echo "Amount refunded: {$secondRefund->amount} {$secondRefund->currency}\n";
} catch (InvalidRefundException $e) {
    echo "FAILED (validation): " . $e->getMessage() . "\n";
} catch (\Exception $e) {
    echo "FAILED: " . $e->getMessage() . "\n";
}
