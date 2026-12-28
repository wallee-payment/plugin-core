<?php

namespace MyPlugin\ExampleCartDiscount;

/**
 * Cart Discount Example
 *
 * This script creates a transaction for a cart with products at two VAT rates and a
 * 10.00 CHF coupon on the whole cart. spreadDiscount() splits the coupon into one
 * discount line per VAT rate, so the transaction's tax stays correct.
 *
 * USAGE:
 * php cart_discount.php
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
 * Builds a product line taxed at the given VAT rate.
 */
function product(string $sku, string $name, float $amount, float $vatRate): LineItem
{
    $item = new LineItem();
    $item->uniqueId = $sku;
    $item->sku = $sku;
    $item->name = $name;
    $item->quantity = 1;
    $item->amountIncludingTax = $amount;
    $item->type = LineItem::TYPE_PRODUCT;
    $item->addTax(new Tax('VAT', $vatRate));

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

$products = new LineItemCollection(
    product('BOOK-1', 'Book', 40.00, 2.6),
    product('TSHIRT-RED', 'T-shirt, red', 60.00, 8.1),
);

// The coupon applies to the products: one discount line per VAT rate, -4.00 and -6.00.
$coupon = $products->spreadDiscount('coupon-SUMMER', 'Coupon SUMMER', 10.00, new CurrencyCode('CHF'));

$context->lineItems = new LineItemCollection(...$products->all(), ...$coupon->all());
$context->expectedGrandTotal = 90.00;

echo "Discount lines:\n";
foreach ($coupon as $line) {
    $rates = array_map(static fn (Tax $tax): string => $tax->title . ' ' . $tax->rate . '%', $line->getTaxes());
    echo " - " . $line->name . ": " . $line->amountIncludingTax . " (" . implode(', ', $rates) . ")\n";
}

echo "\nSending to Wallee...\n";

try {
    $transaction = $service->createTransaction($context);

    echo "\n[SUCCESS] Transaction Created: " . $transaction->id . "\n";
    foreach ($transaction->lineItems as $item) {
        echo " - " . $item->uniqueId . ": " . $item->amountIncludingTax . "\n";
    }
} catch (\Exception $e) {
    echo "\n[ERROR] " . $e->getMessage() . "\n";
    exit(1);
}
