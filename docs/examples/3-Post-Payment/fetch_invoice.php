<?php

namespace MyPlugin\ExampleInvoiceImplementation;

/**
 * Transaction Invoice Example
 *
 * This script demonstrates the read-only Invoice gateway:
 * - Searching for the invoice belonging to a transaction.
 * - Reading a specific invoice via get() / find().
 * - Iterating the invoiced line items (the "captured reality").
 *
 * USAGE:
 * php fetch_invoice.php [transaction_id]
 */

use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\InvoiceGateway;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Transaction\Invoice\InvoiceSearchCriteria;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;

// 📖 Concept documentation: See docs/3-Post-Payment/Invoice.md

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = (int)$common['spaceId'];
$sdkProvider = $common['sdkProvider'];
$logger = $common['logger'];

// Load Transaction ID from command line arguments or the session file.
try {
    $transactionId = TransactionIdLoader::load($argv);
} catch (\Exception $e) {
    exit($e->getMessage());
}

echo "Fetching invoice for Transaction ID: $transactionId\n";

// Consumers talk to the domain service, never to the gateway directly.
$invoiceService = new InvoiceService(new InvoiceGateway($sdkProvider, $logger), $logger);

// SEARCH: the invoice is linked to its transaction through the completion.
// A 'field' => value entry means equality; a SearchFilter uses its own operator.
// Here a canceled invoice is left out.
$criteria = new InvoiceSearchCriteria(
    limit: 1,
    filters: [
        'completion.lineItemVersion.transaction.id' => $transactionId,
        new SearchFilter('state', SearchOperator::NOT_EQUALS, 'CANCELED'),
    ],
);

try {
    $invoice = $invoiceService->search($spaceId, $criteria)->first();
} catch (\Exception $e) {
    exit("Search failed: " . $e->getMessage() . "\n");
}

if ($invoice === null) {
    exit("No invoice found for transaction $transactionId (was it completed/captured?).\n");
}

echo "\n[Invoice]\n";
echo " > ID: {$invoice->id}\n";
echo " > Transaction: " . ($invoice->linkedTransactionId ?? 'n/a') . "\n";
echo " > State: {$invoice->state->value}\n";
echo " > Amount: {$invoice->amount} (tax: {$invoice->taxAmount})\n";
echo " > Outstanding: " . ($invoice->outstandingAmount ?? 'n/a') . "\n";
echo " > Paid on: " . ($invoice->paidOn?->format(\DATE_ATOM) ?? 'not paid yet') . "\n";

// The invoiced line items are the captured reality — the correct basis for
// calculating refundable line items.
echo "\n[Invoiced Line Items]\n";
foreach ($invoice->lineItems as $item) {
    echo " > {$item->name} x{$item->quantity} = {$item->amountIncludingTax}\n";
}
if ($invoice->lineItems->isEmpty()) {
    echo " > WARNING: the invoice reports no line items, which is unexpected for a captured transaction.\n";
}

// GET: returns the invoice or throws an InvoiceException.
$reloaded = $invoiceService->get($spaceId, $invoice->id);
echo "\nRe-fetched invoice {$reloaded->id} via get() with {$reloaded->lineItems->count()} line item(s).\n";
if ($reloaded->lineItems->count() !== $invoice->lineItems->count()) {
    echo " > WARNING: get() and search() report a different number of line items.\n";
}

// FIND: returns null instead of throwing when the invoice does not exist.
$missing = $invoiceService->find($spaceId, 999999999);
echo "find() for an unknown ID returned: " . ($missing === null ? 'null' : 'an invoice') . "\n";
