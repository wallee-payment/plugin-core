<?php

declare(strict_types=1);

namespace MyPlugin\ExampleWebhookImplementation;

require_once __DIR__ . '/../../../../vendor/autoload.php';

// Load Implementation Classes
require_once __DIR__ . '/src/MyExampleSettingsProvider.php';
require_once __DIR__ . '/src/MyExampleLifecycleHandler.php';
require_once __DIR__ . '/src/MyPluginLogger.php';
require_once __DIR__ . '/src/MyExampleStateMapper.php';
require_once __DIR__ . '/src/AcceptAllSignatureGateway.php';
// Transaction
require_once __DIR__ . '/src/Transaction/GenericCommand.php';
require_once __DIR__ . '/src/Transaction/AuthorizedCommand.php';
require_once __DIR__ . '/src/Transaction/FulfillCommand.php';
require_once __DIR__ . '/src/Transaction/TransactionListener.php';
// Refund
require_once __DIR__ . '/src/Refund/SuccessfulCommand.php';
require_once __DIR__ . '/src/Refund/RefundListener.php';
// Invoice
require_once __DIR__ . '/src/Invoice/MarkPaidCommand.php';
require_once __DIR__ . '/src/Invoice/MarkUnpaidCommand.php';
require_once __DIR__ . '/src/Invoice/InvoiceListener.php';
// Payment method
require_once __DIR__ . '/src/PaymentMethod/SynchronizeCommand.php';
require_once __DIR__ . '/src/PaymentMethod/SynchronizeListener.php';

use Wallee\PluginCore\Http\Request;
use Wallee\PluginCore\Webhook\DefaultStateFetcher;
use Wallee\PluginCore\PaymentMethod\State as PaymentMethodState;
use Wallee\PluginCore\Transaction\Invoice\State as InvoiceState;
use Wallee\PluginCore\Webhook\Enum\WebhookListener;
use Wallee\PluginCore\Webhook\InvoiceActionResolver;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerRegistry;
use Wallee\PluginCore\Webhook\StateValidator;
use Wallee\PluginCore\Webhook\WebhookProcessor;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Sdk\SdkProvider;
use MyPlugin\ExampleWebhookImplementation\Transaction\TransactionListener;
use MyPlugin\ExampleWebhookImplementation\Refund\RefundListener;
use MyPlugin\ExampleWebhookImplementation\Invoice\InvoiceListener;
use MyPlugin\ExampleWebhookImplementation\PaymentMethod\SynchronizeListener;

// 📖 Concept documentation: See docs/4-Background-Tasks/Webhook-Processor.md

// --- CLI Argument Parsing ---
$debugMode = in_array('--debug', $argv);
$logLevel = $debugMode ? 'DEBUG' : 'INFO';

echo "========================================\n";
echo "  Webhook Example (Level: $logLevel) \n";
echo "  Usage: php index.php [--debug]\n";
echo "========================================\n\n";


// Initialize core services and providers.
$settingsProvider = new MyExampleSettingsProvider();
$settings = new Settings($settingsProvider);
$sdkProvider = new SdkProvider($settings);
$mapper = new MyExampleStateMapper();
$lifecycleHandler = new MyExampleLifecycleHandler($mapper);
$logger = new MyPluginLogger($logLevel);
// The real fetcher, with signature checks stubbed out so mock payloads pass.
// In a plugin, pass new WebhookSignatureGateway($sdkProvider, $logger) instead.
$stateFetcher = new DefaultStateFetcher($sdkProvider, $settings, new AcceptAllSignatureGateway());
$registry = new WebhookListenerRegistry();
$validator = new StateValidator();

// Register listeners for different webhook event states.
// Transaction Listener (Handles multiple states via internal routing)
$txListener = new TransactionListener($logger);
$txStates = ['CREATE', 'PENDING', 'CONFIRMED', 'PROCESSING', 'AUTHORIZED', 'COMPLETED', 'FULFILL'];
foreach ($txStates as $state) {
    $registry->addListener(WebhookListener::TRANSACTION, $state, $txListener);
}

// Refund Listener
$rfListener = new RefundListener($logger);
$registry->addListener(WebhookListener::REFUND, 'SUCCESSFUL', $rfListener);

// Invoice Listener: registered for every state, the resolver decides which ones matter.
$invoiceListener = new InvoiceListener($logger, new InvoiceActionResolver());
foreach (InvoiceState::cases() as $state) {
    $registry->addListener(WebhookListener::TRANSACTION_INVOICE, $state->value, $invoiceListener);
}

// Payment Method Listener: also runs when a payment method is edited but stays active.
$synchronizeListener = new SynchronizeListener($logger);
foreach (PaymentMethodState::cases() as $state) {
    $registry->addListener(WebhookListener::PAYMENT_METHOD_CONFIGURATION, $state->value, $synchronizeListener);
}
$registry->setNotifyEveryChange(WebhookListener::PAYMENT_METHOD_CONFIGURATION, true);

// Instantiate the main webhook processor.
$processor = new WebhookProcessor($registry, $validator, $lifecycleHandler, $stateFetcher, $logger);

// --- Scenario 1: Transaction Happy Path ---
echo "SCENARIO 1: Transaction Lifecycle\n";
echo "---------------------------------\n";
// Simulate receiving these webhooks in sequence
$entityId = 456;
$sequence = ['CREATE', 'PENDING', 'AUTHORIZED', 'FULFILL']; // Skipping some to show catch-up

foreach ($sequence as $state) {
    processWebhook($processor, 'Transaction', $state, $entityId);
    sleep(2);
}

echo "\n";

// --- Scenario 2: Refund ---
echo "SCENARIO 2: Refund Successful\n";
echo "-----------------------------\n";
$refundId = 999;
processWebhook($processor, 'Refund', 'SUCCESSFUL', $refundId);

echo "\n";

// --- Scenario 3: Invoices ---
echo "SCENARIO 3: One Invoice Paid, One Given Up\n";
echo "------------------------------------------\n";
processWebhook($processor, 'TransactionInvoice', 'PAID', 1001);
processWebhook($processor, 'TransactionInvoice', 'DERECOGNIZED', 1002);

echo "\n";

// --- Scenario 4: Payment Method ---
echo "SCENARIO 4: Payment Method Activated, Then Renamed\n";
echo "--------------------------------------------------\n";
processWebhook($processor, 'PaymentMethodConfiguration', 'ACTIVE', 2001);
// Renaming doesn't change the state, so the second webhook says ACTIVE again.
processWebhook($processor, 'PaymentMethodConfiguration', 'ACTIVE', 2001);

echo "\n";

// --- Scenario 5: Another Space ---
echo "SCENARIO 5: Webhook From Another Space, Ignored\n";
echo "-----------------------------------------------\n";
// Correctly signed, but not from the space in MyExampleSettingsProvider.
processWebhook($processor, 'Transaction', 'FULFILL', 457, spaceId: 99999);


// --- Helper Functions ---

function processWebhook(WebhookProcessor $processor, string $technicalName, string $state, int $entityId, int $spaceId = 12345): void
{
    // Simulate HTTP Request
    $request = create_mock_request($technicalName, $state, $entityId, $spaceId);

    echo "-> Incoming Webhook: {$technicalName} / {$state}\n";
    try {
        $processor->process($request);
    } catch (\Exception $e) {
        echo "   [ERROR] " . $e->getMessage() . "\n";
    }
    echo "\n";
}

function create_mock_request(string $technicalName, string $state, int $entityId, int $spaceId): Request
{
    $mockBody = [
        'listenerEntityTechnicalName' => $technicalName,
        'state' => $state,
        'entityId' => $entityId,
        'spaceId' => $spaceId,
    ];
    // Any x-signature value makes DefaultStateFetcher read the state from the payload
    // (AcceptAllSignatureGateway accepts it); without it, the state is read from the API.
    // Use the public factory instead of reflection to build a Request from raw data.
    return Request::create(['x-signature' => 'example-signature'], $mockBody, json_encode($mockBody));
}
