<?php

namespace MyPlugin\ExampleSkipUnchangedUpdate;

/**
 * Skip Unchanged Updates Example
 *
 * This script gives SdkProvider a cache and upserts one checkout several times. Every
 * update the API receives raises the transaction's version, so the printed versions show
 * which updates were sent:
 * 1. the checkout is created;
 * 2. the same data again: skipped;
 * 3. a changed quantity: sent;
 * 4. the same data again, as the placed order: always sent.
 *
 * USAGE:
 * php skip_unchanged_update.php
 */

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Examples\Common\SimpleCache;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionPersistenceInterface;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/2-Checkout-Flows/StandardCheckout/Checkout.md#skipping-unchanged-updates

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../../Common/bootstrap.php';
require_once __DIR__ . '/../../Common/SimpleCache.php';

$settings = $common['settings'];
$logger = $common['logger'];

// A shop passes the cache it already has.
$sdkProvider = new SdkProvider($settings, cache: new SimpleCache(__DIR__ . '/.cache'));

$service = new TransactionService(
    new TransactionGateway($sdkProvider, $logger, $settings),
    new LineItemConsistencyService($settings, $logger),
    $settings,
    $logger,
);

// Keeps the transaction ID in memory; a shop stores it in the customer's session.
$persistence = new class () implements TransactionPersistenceInterface {
    public ?int $transactionId = null;

    public function persist(int $transactionId): void
    {
        $this->transactionId = $transactionId;
    }
};

/**
 * Builds the checkout's context, as a shop does on every page view.
 */
function checkout(int $spaceId, int $quantity, ?int $transactionId): TransactionContext
{
    $product = new LineItem();
    $product->uniqueId = 'TSHIRT-RED';
    $product->sku = 'TSHIRT-RED';
    $product->name = 'T-shirt, red';
    $product->quantity = $quantity;
    $product->amountIncludingTax = 30.00 * $quantity;
    $product->type = LineItem::TYPE_PRODUCT;

    $context = new TransactionContext();
    $context->spaceId = $spaceId;
    $context->transactionId = $transactionId;
    $context->merchantReference = 'DEMO-UNCHANGED';
    $context->currencyCode = new CurrencyCode('CHF');
    $context->language = 'en-US';
    $context->billingAddress = new Address();
    $context->billingAddress->country = 'CH';
    $context->lineItems = new LineItemCollection($product);
    $context->expectedGrandTotal = 30.00 * $quantity;

    return $context;
}

$spaceId = (int)$common['spaceId'];

try {
    $transaction = $service->upsert(checkout($spaceId, 1, null), $persistence);
    echo "\nCreated transaction {$transaction->id}: version {$transaction->version}\n";

    $transaction = $service->upsert(checkout($spaceId, 1, $persistence->transactionId), $persistence);
    echo "Same data (skipped): version {$transaction->version}\n";

    $transaction = $service->upsert(checkout($spaceId, 2, $persistence->transactionId), $persistence);
    echo "Changed quantity (sent): version {$transaction->version}\n";

    $context = checkout($spaceId, 2, $persistence->transactionId);
    $context->orderPlaced = true;
    $transaction = $service->upsert($context, $persistence);
    echo "Order placed (always sent): version {$transaction->version}\n";
} catch (\Exception $e) {
    echo "\n[ERROR] " . $e->getMessage() . "\n";
    exit(1);
}
