<?php

namespace MyPlugin\ExampleCheckoutImplementation;

error_reporting(E_ALL & ~E_DEPRECATED);


use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Tax\Tax;
use Wallee\PluginCore\Token\TokenizationMode as TokenizationModeEnum;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionService;
use Wallee\PluginCore\Examples\Common\FilePersistence;

// 📖 Concept documentation: See docs/2-Checkout-Flows/StandardCheckout/Checkout.md

// Initialize Services via Bootstrap
$common = require __DIR__ . '/../../Common/bootstrap.php';

$spaceId = $common['spaceId'];
$userId = $common['userId'];
$apiSecret = $common['apiSecret'];
$logger = $common['logger'];
$settings = $common['settings'];
$sdkProvider = $common['sdkProvider'];

// FilePersistence is now in Common, but we might want to use a local session file
// The unified FilePersistence defaults to getcwd() . '/session.json' which should work 
// if run from the example directory.
$persistence = new FilePersistence(__DIR__ . '/session.json');

$gateway = new TransactionGateway($sdkProvider, $logger, $settings);

$consistency = new LineItemConsistencyService($settings, $logger);

$service = new TransactionService($gateway, $consistency, $settings, $logger);

// Initialize Session (Clean Slate)
$sessionFile = __DIR__ . '/session.json';
if (file_exists($sessionFile)) {
    unlink($sessionFile);
    echo "Refreshed Session (Deleted old session.json)\n";
}

// Build Initial Cart
echo "Building Cart (1x Swiss Watch)...\n";

$context = new TransactionContext();
$context->spaceId = (int)$spaceId;
$context->merchantReference = 'DEMO-' . uniqid();
$context->currencyCode = new CurrencyCode('CHF');
$context->language = 'en-US';
// Your shop's ID for a customer with an account: the token created below is
// linked to this customer. Leave customerId null for a guest checkout.
$context->customerId = 'shop-customer-4711';
$context->transactionId = $persistence->getTransactionId();
$context->successUrl = new Url('https://example.com/success');
$context->failedUrl = new Url('https://example.com/fail');

// Enable tokenization so the API creates a token with payment credentials
// when the transaction completes. This is required for recurring payments (MIT).
// Silent token creation is disabled by default for legal/consent reasons and must be explicitly commanded.
$context->tokenizationMode = TokenizationModeEnum::FORCE_CREATION;

$billing = new Address();
$billing->street = 'Bahnhofstrasse 1';
$billing->city = 'Zurich';
$billing->postcode = '8000';
$billing->country = 'CH';
$context->billingAddress = $billing;

// Identity data lives on the Customer domain objects, not the Address.
$context->billingPersonalDetails = new PersonalDetails(
    emailAddress: 'test@example.com',
    familyName: 'Doe',
    givenName: 'John',
);

// Optional: a shipping address with its own recipient. Setting either
// shippingPersonalDetails or shippingCompanyDetails makes the shipping address
// use only the recipient's details (here: a name, no company). With neither
// set, it carries the billing contact's name and company.
$shipping = new Address();
$shipping->street = 'Seestrasse 5';
$shipping->city = 'Lucerne';
$shipping->postcode = '6000';
$shipping->country = 'CH';
$context->shippingAddress = $shipping;
$context->shippingPersonalDetails = new PersonalDetails(
    familyName: 'Keller',
    givenName: 'Peter',
);

$item = new LineItem();
$item->uniqueId = 'sku-123';
$item->sku = 'sku-123';
$item->name = 'Swiss Watch';
$item->quantity = 1;
$item->amountIncludingTax = 150.00;
$item->type = LineItem::TYPE_PRODUCT;
$item->addTax(new Tax('VAT', 7.7));
$context->lineItems = new LineItemCollection($item);
$context->expectedGrandTotal = 150.00;

// Your own key/value data, stored on the transaction and returned with it — e.g. the
// shop's payment method ID, needed later to book the payment against the order.
$context->metaData = ['shopPaymentMethodId' => '6001'];

// Execute Upsert
echo "Sending to Wallee...\n";

try {
    // withHeader() returns a copy of the service whose API calls carry the header.
    // $service itself sends no extra header.
    $transaction = $service
        ->withHeader('x-example-header', 'example-value')
        ->upsert($context, $persistence);

    echo "\n[SUCCESS] Transaction Created: " . $transaction->id . "\n";
    echo "State: " . $transaction->state->value . "\n";
    // The transaction read back carries the meta data, with every value as a string.
    echo "Shop payment method ID: " . ($transaction->metaData['shopPaymentMethodId'] ?? '(none)') . "\n";
    echo "NEXT: Run '4_modify_cart.php'\n";
} catch (\Exception $e) {
    echo "\n[ERROR] Transaction Creation Failed.\n";
    echo "Reason: " . $e->getMessage() . "\n";
    exit(1);
}
