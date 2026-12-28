<?php

namespace MyPlugin\ExampleRefundImplementation;

/**
 * Line Item Refund Example (Returned Units)
 *
 * This script returns units of a line item, as a credit note in your shop does:
 * - It lists what is left to refund, line by line.
 * - It shows the amount before refunding, as on a confirmation screen.
 * - First refund: one unit at the price paid. When the order has a discount line,
 *   the unit's share of it is taken off automatically.
 * - Second refund: one more unit, for less than its price, such as after a
 *   restocking fee.
 * - Third refund: a different product, after that fee. It shows why to send the
 *   credit note's amount: the fee changes the discount share of later refunds.
 *
 * NOTE: To give money back without returning items, see refund_lifecycle_and_amount.php.
 *
 * USAGE:
 * php refund_quantity_and_stock.php [transaction_id]
 *
 * For a target item with quantity > 1 to exist, run these first:
 *   php ../2-Checkout-Flows/StandardCheckout/3_start_checkout.php
 *   php ../2-Checkout-Flows/StandardCheckout/4_modify_cart.php   (bumps the Swiss Watch to qty 2)
 *   php ../2-Checkout-Flows/StandardCheckout/5_confirm_manual.php
 *   php capture.php
 */

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../Common/bootstrap.php';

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

echo "Returning units on Transaction ID: $transactionId\n";

// Setup required services — identical DI pattern to refund_lifecycle_and_amount.php.
$transactionGateway = new TransactionGateway($sdkProvider, $logger, $settings);
$refundGateway = new RefundGateway($sdkProvider, $logger);
$consistency = new LineItemConsistencyService($settings, $logger);
$transactionService = new TransactionService($transactionGateway, $consistency, $settings, $logger);
$invoiceService = new InvoiceService(new InvoiceGateway($sdkProvider, $logger), $logger);
$refundService = new RefundService($refundGateway, $transactionService, $invoiceService, $logger);

// Your ID for each refund. In a shop, use the ID of the credit note and save it with the refund:
// a retry has to send the same one. Here, every run of the script makes new refunds.
$creditNoteId = 'credit-note-' . time();

function printRefund(Refund $refund): void
{
    echo "SUCCESS: Refund created. ID: {$refund->id}, State: {$refund->state->value}\n";
    echo " > Amount refunded: {$refund->amount} {$refund->currency}\n";
    foreach ($refund->lineItems ?? [] as $item) {
        $label = $item->type === LineItem::TYPE_DISCOUNT ? ' [discount]' : '';
        echo " > {$item->name}{$label}: {$item->amountIncludingTax}\n";
    }
}

// ==================================================================================
// What is left to refund.
// ==================================================================================
// Use these line items, not those of the transaction: it may have been captured only
// in part, or refunded already.
echo "\n--- Refundable Line Items ---\n";

try {
    $refundable = $refundService->getRefundableLineItems($spaceId, $transactionId);
} catch (\Exception $e) {
    exit("Failed to fetch refundable line items: " . $e->getMessage() . "\n");
}

if ($refundable->isEmpty()) {
    exit("Nothing to refund: the transaction is not captured.\n");
}

$targetItem = null;
$otherItem = null;
foreach ($refundable as $item) {
    $label = $item->type === LineItem::TYPE_DISCOUNT ? ' [discount]' : '';
    echo " > {$item->name}{$label}: {$item->quantity} for {$item->amountIncludingTax}\n";
    if ($targetItem === null && $item->type === LineItem::TYPE_PRODUCT && $item->quantity >= 2) {
        $targetItem = $item;
    } elseif ($otherItem === null && $item->type === LineItem::TYPE_PRODUCT && $item->amountIncludingTax > 0.0) {
        $otherItem = $item;
    }
}

if ($targetItem === null) {
    exit(
        "SKIPPED: No refundable product with 2 units or more was found.\n" .
        "Run 4_modify_cart.php (which sets the Swiss Watch to qty 2) before capturing, then try again.\n"
    );
}

// What the customer paid for the other product, after discounts. Your shop knows this from
// the order; the script reads it before any refund changes what is left.
$otherLineItems = null;
$otherPaid = 0.0;
if ($otherItem !== null) {
    $otherLineItems = new RefundLineItemCollection(
        new RefundLineItem(uniqueId: $otherItem->uniqueId, returnedQuantity: $otherItem->quantity),
    );
    try {
        $otherPaid = $refundService->calculateRefundAmount($spaceId, $transactionId, $otherLineItems);
    } catch (\Exception $e) {
        exit("FAILED: " . $e->getMessage() . "\n");
    }
}

// ==================================================================================
// Return one unit at the price paid.
// ==================================================================================
// Without an amount on the line, the unit is refunded at its price, less its share of
// the order's discounts.
echo "\n--- Returning 1 Unit of {$targetItem->name} ---\n";

$lineItems = new RefundLineItemCollection(
    new RefundLineItem(uniqueId: $targetItem->uniqueId, returnedQuantity: 1),
);

try {
    // The amount to show the merchant before they confirm. Nothing is refunded yet.
    $amount = $refundService->calculateRefundAmount($spaceId, $transactionId, $lineItems);
    echo "The customer gets back: $amount\n";

    printRefund($refundService->createRefund($spaceId, new RefundContext(
        transactionId: $transactionId,
        amount: null, // Computed from the line items; the refund reports it.
        merchantReference: 'returned-unit',
        type: TypeEnum::MERCHANT_INITIATED_ONLINE,
        externalId: "$creditNoteId-1",
        lineItems: $lineItems,
    )));
} catch (InvalidRefundException $e) {
    exit("FAILED (validation): " . $e->getMessage() . "\n");
} catch (\Exception $e) {
    exit("FAILED: " . $e->getMessage() . "\n");
}

// ==================================================================================
// Return another unit for less than its price.
// ==================================================================================
// With an amount on the line, the customer gets exactly that amount. Below the price paid,
// the Portal shows it as a price reduction without the returned unit, so keep track of
// returned stock in your shop.
$currencyCode = $transactionService->getTransaction($spaceId, $transactionId)->requireCurrency();
$afterFee = $currencyCode->round($amount * 0.9);
echo "\n--- Returning 1 More Unit for $afterFee, After a 10% Restocking Fee ---\n";

try {
    printRefund($refundService->createRefund($spaceId, new RefundContext(
        transactionId: $transactionId,
        amount: null,
        merchantReference: 'returned-unit-with-fee',
        type: TypeEnum::MERCHANT_INITIATED_ONLINE,
        externalId: "$creditNoteId-2",
        lineItems: new RefundLineItemCollection(
            new RefundLineItem(uniqueId: $targetItem->uniqueId, returnedQuantity: 1, amount: $afterFee),
        ),
    )));
    echo "Left to refund: " . $refundService->getRefundableAmount($spaceId, $transactionId) . " $currencyCode\n";
} catch (InvalidRefundException $e) {
    exit("FAILED (validation): " . $e->getMessage() . "\n");
} catch (\Exception $e) {
    exit("FAILED: " . $e->getMessage() . "\n");
}

// ==================================================================================
// Return a different product after the fee.
// ==================================================================================
// The fee kept back stays on the first product's line, so that line still counts when the
// discount is shared. Without an amount, the other product now gives back less than was
// paid for it. Send the amount of your credit note, and the customer gets exactly that.
if ($otherItem === null || $otherLineItems === null) {
    exit("\nSKIPPED: The order has no other product to return after the fee.\n");
}

echo "\n--- Returning {$otherItem->name}, After the Fee ---\n";

try {
    $withoutAmount = $refundService->calculateRefundAmount($spaceId, $transactionId, $otherLineItems);
    echo "Paid for it, after discounts: $otherPaid\n";
    echo "Calculated without an amount: $withoutAmount\n";

    printRefund($refundService->createRefund($spaceId, new RefundContext(
        transactionId: $transactionId,
        amount: null,
        merchantReference: 'returned-product-after-fee',
        type: TypeEnum::MERCHANT_INITIATED_ONLINE,
        externalId: "$creditNoteId-3",
        lineItems: new RefundLineItemCollection(
            new RefundLineItem(
                uniqueId: $otherItem->uniqueId,
                returnedQuantity: $otherItem->quantity,
                amount: $otherPaid,
            ),
        ),
    )));
    echo "Left to refund: " . $refundService->getRefundableAmount($spaceId, $transactionId) . " $currencyCode\n";
} catch (InvalidRefundException $e) {
    exit("FAILED (validation): " . $e->getMessage() . "\n");
} catch (\Exception $e) {
    exit("FAILED: " . $e->getMessage() . "\n");
}
