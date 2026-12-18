<?php

namespace MyPlugin\ExampleRecurringImplementation;

/**
 * Recurring Payment Example
 * 
 * This script demonstrates how to trigger a recurring payment (MIT) on an existing transaction.
 * 
 * USAGE:
 * php recurring.php [session_file_or_dir] [transaction_id]
 * 
 * See src/TransactionIdLoader.php for argument handling details.
 */

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../Common/bootstrap.php';

use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionCompletionGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RecurringTransactionGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TokenGateway;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Transaction\RecurringTransactionService;
use Wallee\PluginCore\Transaction\TransactionService;
use Wallee\PluginCore\Token\TokenService;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Examples\Common\TransactionIdLoader;

// 📖 Concept documentation: See docs/4-Background-Tasks/Recurring.md

// Initialize Services via Bootstrap
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = $common['spaceId'];
$userId = $common['userId'];
$apiSecret = $common['apiSecret'];
$logger = $common['logger'];
$settings = $common['settings'];
$sdkProvider = $common['sdkProvider'];

// Load Transaction ID
try {
    $transactionId = TransactionIdLoader::load($argv);
} catch (\Exception $e) {
    exit(1);
}

// Setup Services
$transactionGateway = new TransactionGateway($sdkProvider, $logger, $settings);
$recurringGateway = new RecurringTransactionGateway($sdkProvider, $logger);
$consistencyService = new LineItemConsistencyService($settings, $logger);

$transactionService = new TransactionService($transactionGateway, $consistencyService, $settings, $logger);
$tokenService = new TokenService(new TokenGateway($sdkProvider, $logger), $logger);

$recurringService = new RecurringTransactionService(
    $transactionService,
    $recurringGateway,
    $logger
);

echo "Attempting to Process Recurring Payment for Transaction ID: $transactionId\n";

// Pre-check: Inspect original transaction's token
$originalTx = $transactionService->getTransaction((int)$spaceId, $transactionId);
echo "Original Transaction State: " . $originalTx->state->value . "\n";
if ($originalTx->token) {
    echo "Token Found: ID=" . $originalTx->token->id . " State=" . $originalTx->token->state->value . "\n";
    // Two customer fields, two different jobs: customerId is the shop's own customer
    // reference, round-tripped through the Wallee Portal, and the key to scope a "saved
    // payment methods" list by. customerIdentifier is a display label only (an email
    // address or masked card number), so keying a customer-scoped lookup off it risks
    // showing one customer another's cards.
    echo "  Shop customer ID:   " . ($originalTx->token->customerId ?? '(none)') . "\n";
    echo "  Display identifier: " . ($originalTx->token->customerIdentifier ?? '(none)') . "\n";

    // The active version says which merchant-configured payment method these
    // credentials were created under. The *Configuration IDs are the space-scoped
    // ones — paymentMethodConfigurationId is what matches PaymentMethod::$id, so it
    // is the key to a plugin's locally synced payment-method record. connectorId and
    // paymentMethodId next to them are the global types, and will not join against it.
    $activeVersion = $tokenService->getActiveTokenVersion((int)$spaceId, $originalTx->token->id);
    if ($activeVersion !== null) {
        echo "  Active version " . $activeVersion->id . ":\n";
        echo "    payment method type:          " . ($activeVersion->paymentMethodId ?? '(none)') . "\n";
        echo "    payment method configuration: " . ($activeVersion->paymentMethodConfigurationId ?? '(none)') . "\n";
        echo "    connector type:               " . ($activeVersion->connectorId ?? '(none)') . "\n";
        echo "    connector configuration:      " . ($activeVersion->connectorConfigurationId ?? '(none)') . "\n";
    }
} else {
    echo "Token: None (recurring payment will fail — the original must use a tokenization mode, such as FORCE_CREATION)\n";
}

// Execute Recurring Payment
try {
    $newTransaction = $recurringService->processRecurringPayment((int)$spaceId, $transactionId);

    echo "---------------------------------------------------\n";
    echo "RECURRING PAYMENT PROCESSED\n";
    echo "---------------------------------------------------\n";
    echo "New Transaction ID: " . $newTransaction->id . "\n";
    echo "New State:          " . $newTransaction->state->value . "\n";
    echo "Line items:         " . count($newTransaction->lineItems) . "\n";
    if ($newTransaction->lineItems === []) {
        echo "WARNING: the new transaction reports no line items.\n";
    }
    // The failure reason is now preserved on recurring charges that resolve to FAILED.
    if ($newTransaction->failureReason !== null) {
        echo "Failure Reason:     " . $newTransaction->failureReason->localize('en-US') . "\n";
    }
    echo "---------------------------------------------------\n";
} catch (\Throwable $e) {
    echo "---------------------------------------------------\n";
    echo "RECURRING PAYMENT FAILED\n";
    echo "---------------------------------------------------\n";
    echo "Reason: " . $e->getMessage() . "\n";
    echo "Hint: Ensure the original transaction was successful and has a valid token.\n";
    echo "---------------------------------------------------\n";
    exit(1);
}
