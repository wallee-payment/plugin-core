<?php

namespace MyPlugin\ExampleCheckoutImplementation;

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../Common/bootstrap.php';

use Wallee\PluginCore\Examples\Common\FilePersistence;
use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/2-Checkout-Flows/StandardCheckout/Checkout.md

// Force Payment Page Mode
putenv('PLUGINCORE_DEMO_INTEGRATION_MODE=payment_page');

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
    $transactionId = TransactionIdLoader::load($argv);
} catch (\RuntimeException $e) {
    exit($e->getMessage() . "\n");
}

echo "Confirming Checkout for Transaction ID: $transactionId (Mode: Payment Page)\n";

// Generate URL
try {
    // The customer placed the order: confirm the transaction, so the payment can be processed.
    // A shop does this once its own order exists.
    $service->confirmTransaction((int)$spaceId, $transactionId);

    $paymentUrl = $service->getPaymentUrl((int)$spaceId, $transactionId)->value;

    echo "\n---------------------------------------------------\n";
    echo "CHECKOUT READY\n";
    echo "---------------------------------------------------\n";
    echo "Please open this URL in your browser to pay:\n\n";
    echo $paymentUrl . "\n\n";
    echo "---------------------------------------------------\n";
} catch (\Exception $e) {
    echo "\n[ERROR] Could not generate payment URL.\n";
    echo "Reason: " . $e->getMessage() . "\n";
    exit(1);
}
