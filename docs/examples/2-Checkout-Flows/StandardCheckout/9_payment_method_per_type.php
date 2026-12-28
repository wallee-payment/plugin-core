<?php

namespace MyPlugin\ExamplePaymentMethodImplementation;

/**
 * One Payment Method per Payment Method Type Example
 *
 * For plugins that offer one payment method per payment method type (one "Credit
 * Card", one "Invoice", ...) rather than one per configuration. At checkout, the
 * plugin finds the ACTIVE configurations of the type the customer chose and allows
 * exactly those on the transaction.
 *
 * USAGE:
 * php 9_payment_method_per_type.php                      (lists the payment methods in use)
 * php 9_payment_method_per_type.php [payment_method_id]  (prepares a checkout for one of them)
 */

error_reporting(E_ALL & ~E_DEPRECATED);

$components = require_once __DIR__ . '/../../Common/bootstrap.php';

use Wallee\PluginCore\PaymentMethod\PaymentMethod;
use Wallee\PluginCore\PaymentMethod\PaymentMethodRepositoryInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethodService;
use Wallee\PluginCore\PaymentMethod\State;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\PaymentMethodGateway;
use Wallee\PluginCore\Transaction\TransactionContext;

// 📖 Concept documentation: See docs/2-Checkout-Flows/StandardCheckout/PaymentMethod.md

// Not used here: getPaymentMethods() never touches the repository.
class NoOpRepository implements PaymentMethodRepositoryInterface
{
    public function getExistingExternalIds(int $spaceId): array
    {
        return [];
    }

    public function create(PaymentMethod $method, int $spaceId): void
    {
    }

    public function update(PaymentMethod $method, int $spaceId): void
    {
    }

    public function deactivateByExternalId(int $externalId, int $spaceId): void
    {
    }
}

$spaceId = (int) $components['spaceId'];
$logger = $components['logger'];

$service = new PaymentMethodService(
    new PaymentMethodGateway($components['sdkProvider'], $logger),
    new NoOpRepository(),
    $logger,
);

$chosenPaymentMethodId = isset($argv[1]) ? (int) $argv[1] : null;

try {
    if ($chosenPaymentMethodId === null) {
        // Admin side: the payment methods the plugin registers, one per type, each
        // with the active configurations behind it.
        $configurationsByType = [];
        foreach ($service->getPaymentMethods($spaceId, State::ACTIVE->value) as $configuration) {
            $configurationsByType[$configuration->paymentMethodId][] = $configuration;
        }

        echo "Payment methods in use in space $spaceId:\n";
        foreach ($configurationsByType as $paymentMethodId => $configurations) {
            echo "- Payment method $paymentMethodId:\n";
            foreach ($configurations as $configuration) {
                echo "    configuration {$configuration->id}: {$configuration->title->getDefault()}\n";
            }
        }
        echo "\nRun again with one of these payment method IDs to prepare a checkout for it.\n";
        exit(0);
    }

    // Checkout side: the customer chose this payment method. Only its ACTIVE
    // configurations may be offered on the transaction.
    $configurations = $service->getPaymentMethods($spaceId, State::ACTIVE->value, [], $chosenPaymentMethodId);

    if ($configurations->isEmpty()) {
        // Nothing to allow: do not create the transaction without the restriction,
        // or every payment method of the space would be offered.
        exit("Payment method $chosenPaymentMethodId has no active configuration in space $spaceId.\n");
    }

    $context = new TransactionContext();
    $context->allowedPaymentMethodConfigurations = array_map(
        static fn (PaymentMethod $configuration): int => $configuration->id,
        $configurations->all(),
    );

    echo "Allowed payment method configurations: " . implode(', ', $context->allowedPaymentMethodConfigurations) . "\n";
    echo "Fill in the rest of the context and create the transaction as in 3_start_checkout.php.\n";
} catch (\Exception $e) {
    exit("FAILED: " . $e->getMessage() . "\n");
}
