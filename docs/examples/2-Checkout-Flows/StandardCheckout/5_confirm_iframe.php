<?php

namespace MyPlugin\ExampleCheckoutImplementation;

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../Common/bootstrap.php';

use Wallee\PluginCore\Examples\Common\FilePersistence;
use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Render\IntegratedPaymentRenderService;
use Wallee\PluginCore\Render\RenderOptions;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/2-Checkout-Flows/StandardCheckout/Checkout.md

// Force IFrame Mode
putenv('PLUGINCORE_DEMO_INTEGRATION_MODE=iframe');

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
$renderService = new IntegratedPaymentRenderService();

// Load Session
try {
    $transactionId = TransactionIdLoader::load($argv);
} catch (\RuntimeException $e) {
    exit($e->getMessage() . "\n");
}

echo "Confirming Checkout for Transaction ID: $transactionId (Mode: IFrame)\n";

// Generate Simulation
try {
    $mode = 'iframe';

    // Fetch Available Methods
    $paymentMethods = $service->getAvailablePaymentMethods((int)$spaceId, $transactionId);
    if ($paymentMethods->isEmpty()) {
        exit("\n[ERROR] No payment methods available for this transaction.\n");
    }

    // Pick the first one
    $method = $paymentMethods->first();
    echo "Selected Payment Method: " . $method->title->getDefault() . " (ID: " . $method->id . ")\n";

    // The rendered button starts the payment right away, so the transaction is confirmed before
    // it is shown. A shop does this once its own order exists.
    $service->confirmTransaction((int)$spaceId, $transactionId);

    // Get JS URL
    $javascriptUrl = $service->getPaymentUrl((int)$spaceId, $transactionId)->value;

    // Render HTML Block using custom options.
    // The rendered script automatically registers the handler in a global registry:
    //   window.__walleeHandlers[configId]
    // This allows frontend frameworks (e.g., Alpine.js in Hyvä Checkout) to access
    // the handler for calling validate(), submit(), or setValidationCallback().
    $options = new RenderOptions(containerId: 'payment-form');
    $data = $renderService->getMetadata($javascriptUrl, $method->id, $mode);
    $blockHtml = $renderService->renderHtml($data, $options);

    // Load Host Template & Inject
    $templatePath = __DIR__ . '/resources/integrated_checkout_host.html';
    if (!file_exists($templatePath)) {
        exit("\n[ERROR] Host template not found at: $templatePath\n");
    }
    $templateHtml = file_get_contents($templatePath);
    $finalHtml = str_replace('{{content}}', $blockHtml, $templateHtml);

    // Save Simulation File
    $outputFile = __DIR__ . "/checkout_simulation_iframe_{$transactionId}.html";
    file_put_contents($outputFile, $finalHtml);

    echo "\n---------------------------------------------------\n";
    echo "CHECKOUT SIMULATION READY (IFrame)\n";
    echo "---------------------------------------------------\n";
    echo "HTML file generated at: $outputFile\n";
    echo "\nIMPORTANT: Due to browser security restrictions (CORS), checking out via 'file://' protocol\n";
    echo "will likely fail with 'postMessage' errors.\n";
    echo "\nPlease run the following command from the PROJECT ROOT:\n";
    echo "    php -S localhost:8000\n";
    echo "\nThen open:\n";
    echo "    http://localhost:8000/checkout_simulation_iframe_{$transactionId}.html\n";
    echo "---------------------------------------------------\n";
} catch (\Exception $e) {
    echo "\n[ERROR] Could not generate checkout simulation.\n";
    echo "Reason: " . $e->getMessage() . "\n";
    exit(1);
}
