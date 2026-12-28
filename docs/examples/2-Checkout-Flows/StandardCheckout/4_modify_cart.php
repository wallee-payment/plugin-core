<?php

namespace MyPlugin\ExampleCheckoutImplementation;

error_reporting(E_ALL & ~E_DEPRECATED);
require_once __DIR__ . '/../../Common/bootstrap.php';

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Customer\CompanyDetails;
use Wallee\PluginCore\Customer\PersonalDetails;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\PaymentMethod\PaymentMethodSorting as PaymentMethodSortingEnum;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Examples\Common\FilePersistence;
use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Tax\Tax;
use Wallee\PluginCore\Transaction\TransactionContext;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/2-Checkout-Flows/StandardCheckout/Checkout.md

// Initialize Services via Bootstrap
$common = require __DIR__ . '/../../Common/bootstrap.php';

$spaceId = $common['spaceId'];
$userId = $common['userId'];
$apiSecret = $common['apiSecret'];
$logger = $common['logger'];
$settings = $common['settings'];
$sdkProvider = $common['sdkProvider'];

// Services
// FilePersistence is now in Common, but we might want to use a local session file
$persistence = new FilePersistence(__DIR__ . '/session.json');

$gateway = new TransactionGateway($sdkProvider, $logger, $settings);

$consistency = new LineItemConsistencyService($settings, $logger);

$service = new TransactionService($gateway, $consistency, $settings, $logger);

// Load Session
try {
    $originalTransactionId = TransactionIdLoader::load($argv);
} catch (\RuntimeException $e) {
    exit($e->getMessage() . "\n");
}

echo "Resuming Checkout for Transaction ID: $originalTransactionId\n";

// Helper to create base context
function create_base_context($spaceId, $txId, $ref): TransactionContext
{
    $context = new TransactionContext();
    $context->spaceId = (int)$spaceId;
    $context->merchantReference = $ref;
    $context->currencyCode = new CurrencyCode('CHF');
    $context->language = 'en-US';
    $context->transactionId = $txId;

    // A guest checkout: customerId stays null. Set it only for a customer with an account.

    // Add Success/Fail URLs
    $context->successUrl = new Url('https://example.com/success');
    $context->failedUrl = new Url('https://example.com/fail');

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
    $context->billingCompanyDetails = new CompanyDetails(organizationName: 'Doe Watches AG');

    return $context;
}

// Helper to print a contact as a postal block: name, company (only when set), address
function print_contact(string $label, ?PersonalDetails $person, ?CompanyDetails $company, ?Address $address): void
{
    $lines = [
        trim(($person?->givenName ?? '') . ' ' . ($person?->familyName ?? '')),
        $company?->organizationName ?? '',
        $address?->street ?? '',
        trim(($address?->postcode ?? '') . ' ' . ($address?->city ?? '')),
        $address?->country ?? '',
    ];
    $lines = array_values(array_filter($lines, fn (string $line) => $line !== ''));

    echo "   [$label]\n";
    foreach ($lines as $line) {
        echo "     $line\n";
    }
}

// Helper to fetch and print payment methods
function fetch_and_print_methods(TransactionService $service, int $spaceId, int $txId)
{
    echo " > Fetching available payment methods (Sorted by Name)...\n";
    try {
        $methods = $service->getAvailablePaymentMethods($spaceId, $txId, PaymentMethodSortingEnum::NAME);
        echo "   [Available Payment Methods]:\n";
        foreach ($methods as $method) {
            // Resolve localized title string using the LocalizedString object API
            $title = $method->title->localize('en-US') ?? $method->title->getDefault();
            echo "   - ID: {$method->id} | {$title}\n";
        }
    } catch (\Exception $e) {
        echo "   [!] Failed to fetch methods: " . $e->getMessage() . "\n";
    }
}

// ==================================================================================
// UPDATE 1: INCREASE QUANTITY
// ==================================================================================
echo "\n--- [Update 1] Increasing Watch Quantity to 2 ---\n";

$context = create_base_context($spaceId, $originalTransactionId, 'DEMO-UPD-' . rand(1, 20));

$item1 = new LineItem();
$item1->uniqueId = 'sku-123';
$item1->sku = 'sku-123'; // FIX: Add SKU
$item1->name = 'Swiss Watch';
$item1->quantity = 2; // Changed from 1 to 2
$item1->amountIncludingTax = 300.00; // 150 * 2
$item1->type = LineItem::TYPE_PRODUCT;
$item1->addTax(new Tax('VAT', 7.7));

$context->lineItems = new LineItemCollection($item1);
$context->expectedGrandTotal = 300.00;

try {
    $tx = $service->upsert($context, $persistence);
    echo " > Success. Total: 300.00 CHF. Tx ID: {$tx->id}\n";
    fetch_and_print_methods($service, (int)$spaceId, $tx->id);
} catch (\Exception $e) {
    exit(" > Error: " . $e->getMessage() . "\n");
}

echo " > Sometime later...\n";
sleep(5);

// ==================================================================================
// UPDATE 2: ADD ACCESSORY
// ==================================================================================
echo "\n--- [Update 2] Adding Leather Strap ---\n";

// Re-use items from previous step to simulate cart accumulation
$item2 = new LineItem();
$item2->uniqueId = 'sku-999';
$item2->sku = 'sku-999'; // FIX: Add SKU
$item2->name = 'Leather Strap';
$item2->quantity = 1;
$item2->amountIncludingTax = 50.00;
$item2->type = LineItem::TYPE_PRODUCT;
$item2->addTax(new Tax('VAT', 7.7));

$context->lineItems = new LineItemCollection($item1, $item2); // Watch(2) + Strap(1)
$context->expectedGrandTotal = 350.00;

try {
    $tx = $service->upsert($context, $persistence);
    echo " > Success. Total: 350.00 CHF. Tx ID: {$tx->id}\n";
    fetch_and_print_methods($service, (int)$spaceId, $tx->id);
} catch (\Exception $e) {
    exit(" > Error: " . $e->getMessage() . "\n");
}

echo " > Sometime later...\n";
sleep(5);

// ==================================================================================
// UPDATE 3: APPLY DISCOUNT
// ==================================================================================
echo "\n--- [Update 3] Applying 10% Discount ---\n";

$item3 = new LineItem();
$item3->uniqueId = 'discount-summer';
$item3->sku = 'discount-summer'; // FIX: Add SKU
$item3->name = 'Summer Sale -10%';
$item3->quantity = 1;
$item3->amountIncludingTax = -35.00; // 10% of 350
$item3->type = LineItem::TYPE_DISCOUNT;
$item3->addTax(new Tax('VAT', 7.7));

$context->lineItems = new LineItemCollection($item1, $item2, $item3); // Watch(2) + Strap(1) + Discount
$context->expectedGrandTotal = 315.00;

try {
    $tx = $service->upsert($context, $persistence);
    echo " > Success. Total: 315.00 CHF. Tx ID: {$tx->id}\n";
    fetch_and_print_methods($service, (int)$spaceId, $tx->id);
} catch (\Exception $e) {
    exit(" > Error: " . $e->getMessage() . "\n");
}

echo " > Sometime later...\n";
sleep(5);

// ==================================================================================
// UPDATE 4: A LINE AMOUNT WITH MORE DECIMALS THAN THE CURRENCY
// ==================================================================================
echo "\n--- [Update 4] Adding an engraving at 3.335 CHF per letter ---\n";

// The shop computes 3 letters at 3.335 CHF = 10.005 CHF. CHF has 2 decimals and
// the API rejects 10.005, so PluginCore sends the line rounded to 10.01 CHF.
$item4 = new LineItem();
$item4->uniqueId = 'engraving';
$item4->sku = 'engraving';
$item4->name = 'Engraving (3 letters)';
$item4->quantity = 3;
$item4->amountIncludingTax = 10.005; // 3 * 3.335
$item4->type = LineItem::TYPE_PRODUCT;
$item4->addTax(new Tax('VAT', 7.7));

$context->lineItems = new LineItemCollection($item1, $item2, $item3, $item4);
$context->expectedGrandTotal = 325.01;

try {
    $tx = $service->upsert($context, $persistence);
    foreach ($tx->lineItems as $line) {
        if ($line->uniqueId === 'engraving') {
            echo " > Success. Engraving sent as {$line->amountIncludingTax} CHF. Tx ID: {$tx->id}\n";
        }
    }
} catch (\Exception $e) {
    exit(" > Error: " . $e->getMessage() . "\n");
}

echo " > Sometime later...\n";
sleep(5);

// ==================================================================================
// UPDATE 5: SHIP TO A DIFFERENT RECIPIENT
// ==================================================================================
echo "\n--- [Update 5] Shipping the order to a private recipient ---\n";

// The customer keeps the company as billing contact but sends the parcel to
// someone else's home. The shipping recipient gets its own identity: with only
// a name set, the shipping address carries no company (it does not inherit
// "Doe Watches AG" from the billing side).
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

try {
    $tx = $service->upsert($context, $persistence);
    echo " > Success. Tx ID: {$tx->id}\n";
    print_contact('Billing', $tx->billingPersonalDetails, $tx->billingCompanyDetails, $tx->billingAddress);
    print_contact('Shipping', $tx->shippingPersonalDetails, $tx->shippingCompanyDetails, $tx->shippingAddress);
} catch (\Exception $e) {
    exit(" > Error: " . $e->getMessage() . "\n");
}

// Final Verification
echo "\n---------------------------------------------------\n";
if ($tx->id === $originalTransactionId) {
    echo "VERIFICATION PASSED: Transaction ID remained constant ($originalTransactionId).\n";
} else {
    echo "VERIFICATION FAILED: ID changed from $originalTransactionId to {$tx->id}.\n";
}
echo "NEXT: Confirm the payment by running any of the 3 confirming options. THey all start with '5_confirm_*.php'\n";
