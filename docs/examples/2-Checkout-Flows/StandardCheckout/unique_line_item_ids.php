<?php

namespace MyPlugin\ExampleUniqueLineItemIds;

/**
 * Unique Line Item IDs Example
 *
 * This script creates a transaction whose cart has the same T-shirt on two lines, both
 * with the shop's ID 'TSHIRT-RED', and prints the IDs the transaction was created with:
 * PluginCore keeps the first and adds '-2' to the second.
 *
 * USAGE:
 * php unique_line_item_ids.php
 */

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Tax\Tax;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/2-Checkout-Flows/StandardCheckout/Checkout.md

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../../Common/bootstrap.php';

$service = new TransactionService(
    new TransactionGateway($common['sdkProvider'], $common['logger'], $common['settings']),
    new LineItemConsistencyService($common['settings'], $common['logger']),
    $common['settings'],
    $common['logger'],
);

/**
 * Builds a T-shirt line with the shop's own ID for the product.
 */
function tshirt(string $name, float $amount): LineItem
{
    $item = new LineItem();
    $item->uniqueId = 'TSHIRT-RED';
    $item->sku = 'TSHIRT-RED';
    $item->name = $name;
    $item->quantity = 1;
    $item->amountIncludingTax = $amount;
    $item->type = LineItem::TYPE_PRODUCT;
    $item->addTax(new Tax('VAT', 8.1));

    return $item;
}

$context = new TransactionContext();
$context->spaceId = (int)$common['spaceId'];
$context->merchantReference = 'DEMO-' . uniqid();
$context->currencyCode = new CurrencyCode('CHF');
$context->language = 'en-US';
$context->successUrl = new Url('https://example.com/success');
$context->failedUrl = new Url('https://example.com/fail');

$billing = new Address();
$billing->street = 'Bahnhofstrasse 1';
$billing->city = 'Zurich';
$billing->postcode = '8000';
$billing->country = 'CH';
$context->billingAddress = $billing;
$context->billingPersonalDetails = new PersonalDetails(
    emailAddress: 'test@example.com',
    familyName: 'Doe',
    givenName: 'John',
);

// The same product on two lines, both with the shop's ID 'TSHIRT-RED'.
$context->lineItems = new LineItemCollection(
    tshirt('T-shirt, red', 20.00),
    tshirt('T-shirt, red (second one at half price)', 10.00),
);
$context->expectedGrandTotal = 30.00;

echo "Sending to Wallee...\n";

try {
    $transaction = $service->createTransaction($context);

    echo "\n[SUCCESS] Transaction Created: " . $transaction->id . "\n";
    // These are the IDs to use when refunding or capturing a line.
    foreach ($transaction->lineItems as $item) {
        echo " - " . $item->uniqueId . ": " . $item->name . "\n";
    }
} catch (\Exception $e) {
    echo "\n[ERROR] " . $e->getMessage() . "\n";
    exit(1);
}
