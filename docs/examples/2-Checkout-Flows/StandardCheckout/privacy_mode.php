<?php

namespace MyPlugin\ExamplePrivacyMode;

/**
 * Privacy Mode Example
 *
 * This script turns privacy mode on and fills the checkout with the customer's full
 * data, then:
 * 1. upserts the checkout: the transaction is created with each address's country only;
 * 2. upserts it again with orderPlaced = true, as right before confirming: now the full
 *    data is sent.
 * After each step it reads the transaction back and prints what it holds.
 *
 * USAGE:
 * php privacy_mode.php
 */

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\Examples\Common\EnvSettingsProvider;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionPersistenceInterface;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/2-Checkout-Flows/StandardCheckout/Checkout.md#privacy-mode

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../../Common/bootstrap.php';

// Your settings provider returns the merchant's privacy mode setting.
$settings = new Settings(new class () extends EnvSettingsProvider {
    public function getPrivacyModeEnabled(): ?bool
    {
        return true;
    }
});

$service = new TransactionService(
    new TransactionGateway($common['sdkProvider'], $common['logger'], $settings),
    new LineItemConsistencyService($settings, $common['logger']),
    $settings,
    $common['logger'],
);

// Keeps the transaction ID in memory; a shop stores it in the customer's session.
$persistence = new class () implements TransactionPersistenceInterface {
    public ?int $transactionId = null;

    public function persist(int $transactionId): void
    {
        $this->transactionId = $transactionId;
    }
};

$product = new LineItem();
$product->uniqueId = 'TSHIRT-RED';
$product->sku = 'TSHIRT-RED';
$product->name = 'T-shirt, red';
$product->quantity = 1;
$product->amountIncludingTax = 30.00;
$product->type = LineItem::TYPE_PRODUCT;

$billing = new Address();
$billing->street = 'Bahnhofstrasse 1';
$billing->city = 'Zurich';
$billing->postcode = '8000';
$billing->country = 'CH';

/**
 * Builds the checkout's context with the customer's full data, as a shop always does.
 */
function checkout(array $common, LineItem $product, Address $billing, ?int $transactionId): TransactionContext
{
    $context = new TransactionContext();
    $context->spaceId = (int)$common['spaceId'];
    $context->transactionId = $transactionId;
    $context->merchantReference = 'DEMO-PRIVACY';
    $context->currencyCode = new CurrencyCode('CHF');
    $context->language = 'en-US';
    $context->successUrl = new Url('https://example.com/success');
    $context->failedUrl = new Url('https://example.com/fail');
    $context->billingAddress = $billing;
    $context->billingPersonalDetails = new PersonalDetails(
        emailAddress: 'test@example.com',
        familyName: 'Doe',
        givenName: 'John',
    );
    $context->customerId = 'customer-42';
    $context->lineItems = new LineItemCollection($product);
    $context->expectedGrandTotal = 30.00;

    return $context;
}

function show(string $step, Transaction $transaction): void
{
    echo "\n{$step}: transaction {$transaction->id}\n";
    echo " - country:     " . ($transaction->billingAddress?->country ?? '-') . "\n";
    echo " - street:      " . ($transaction->billingAddress?->street ?? '-') . "\n";
    echo " - email:       " . ($transaction->billingPersonalDetails?->emailAddress ?? '-') . "\n";
    echo " - customer ID: " . ($transaction->customerId ?? '-') . "\n";
}

try {
    // 1. During checkout: privacy mode sends the country only.
    $transaction = $service->upsert(checkout($common, $product, $billing, null), $persistence);
    show('During checkout', $service->getTransaction($transaction->spaceId, $transaction->id));

    // 2. The customer places the order: the update right before confirming sends everything.
    $context = checkout($common, $product, $billing, $persistence->transactionId);
    $context->orderPlaced = true;
    $transaction = $service->upsert($context, $persistence);
    show('Order placed', $service->getTransaction($transaction->spaceId, $transaction->id));
} catch (\Exception $e) {
    echo "\n[ERROR] " . $e->getMessage() . "\n";
    exit(1);
}
