<?php

namespace MyPlugin\ExampleCheckoutImplementation;

use Wallee\PluginCore\Examples\Common\FilePersistence;
use Wallee\PluginCore\Examples\Common\TransactionIdLoader;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Render\IntegratedPaymentRenderService;
use Wallee\PluginCore\Render\RenderOptions;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\TransactionGateway;
use Wallee\PluginCore\Transaction\TransactionService;

// 📖 Concept documentation: See docs/2-Checkout-Flow/Checkout.md

error_reporting(E_ALL & ~E_DEPRECATED);

// Force Lightbox Mode
putenv('PLUGINCORE_DEMO_INTEGRATION_MODE=lightbox');

/** @var array $common */
$common = require __DIR__ . '/../Common/bootstrap.php';

$spaceId = $common['spaceId'];
$sdkProvider = $common['sdkProvider'];
$logger = $common['logger'];
$settings = $common['settings'];
/** @var FilePersistence $persistence */
$persistence = $common['persistence'];

// Initialize required services.
$gateway = new TransactionGateway($sdkProvider, $logger, $settings);
$consistency = new LineItemConsistencyService($settings, $logger);
$service = new TransactionService($gateway, $consistency, $settings, $logger);
$renderService = new IntegratedPaymentRenderService();

// Retrieve the transaction ID from the persistence storage to resume the session.
// We use the TransactionIdLoader to retrieve the ID from CLI arguments or the session.json file.
try {
    $transactionId = TransactionIdLoader::load($argv);
} catch (\Exception $e) {
    exit("ERROR: No active session. Run '3_start_checkout.php' first.\n");
}

echo "Confirming Checkout for Transaction ID: $transactionId (Mode: Lightbox)\n";

// Generate the checkout simulation.
try {
    $mode = 'lightbox';

    // Fetch Available Methods
    $paymentMethods = $service->getAvailablePaymentMethods((int)$spaceId, $transactionId,);
    if ($paymentMethods->isEmpty()) {
        exit("\n[ERROR] No payment methods available for this transaction.\n");
    }

    $method = $paymentMethods->first();
    echo "Selected Payment Method: " . $method->title->getDefault() . " (ID: " . $method->id . ")\n";

    // The rendered button starts the payment right away, so the transaction is confirmed before
    // it is shown. A shop does this once its own order exists.
    $service->confirmTransaction((int)$spaceId, $transactionId);

    // Get JS URL
    $javascriptUrl = $service->getPaymentUrl((int)$spaceId, $transactionId)->value;

    // Render HTML Block
    // The rendered block registers the handler in window.__walleeHandlers[configId],
    // so frontend frameworks (e.g. Alpine.js) can access handler.startPayment()
    // from outside the inline script.
    $data = $renderService->getMetadata($javascriptUrl, $method->id, $mode);
    $blockHtml = $renderService->renderHtml($data, new RenderOptions(containerId: 'payment-form'));

    // Load Host Template & Inject
    $templatePath = __DIR__ . '/resources/integrated_checkout_host.html';
    if (!file_exists($templatePath)) {
        exit("\n[ERROR] Host template not found at: $templatePath\n");
    }
    $templateHtml = file_get_contents($templatePath);
    $finalHtml = str_replace('{{content}}', $blockHtml, $templateHtml);

    // Save Simulation File
    $outputFile = __DIR__ . "/checkout_simulation_lightbox_{$transactionId}.html";
    file_put_contents($outputFile, $finalHtml);

    echo "\n---------------------------------------------------\n";
    echo "CHECKOUT SIMULATION READY (Lightbox)\n";
    echo "---------------------------------------------------\n";
    echo "HTML file generated at: $outputFile\n";
    echo "Open this file in your browser to test the Lightbox integration.\n";
    echo "---------------------------------------------------\n";
} catch (\Exception $e) {
    echo "\n[ERROR] Could not generate checkout simulation.\n";
    echo "Reason: " . $e->getMessage() . "\n";
    exit(1);
}
