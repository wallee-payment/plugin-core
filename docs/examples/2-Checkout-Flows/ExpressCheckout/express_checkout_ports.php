<?php

require_once __DIR__ . '/../../../../vendor/autoload.php';
require_once __DIR__ . '/ExampleSessionPersistenceAdapter.php';
require_once __DIR__ . '/ExampleShippingOptionsProvider.php';
require_once __DIR__ . '/ExamplePlatformOrderProvisioner.php';

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Examples\ExpressCheckout\ExamplePlatformOrderProvisioner;
use Wallee\PluginCore\Examples\ExpressCheckout\ExampleSessionPersistenceAdapter;
use Wallee\PluginCore\Examples\ExpressCheckout\ExampleShippingOptionsProvider;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionCollection;
use Wallee\PluginCore\Shipping\ShippingOptionsRequest;
use Wallee\PluginCore\ExpressCheckout\State;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * Walks the three Express Checkout ports a shop plugin implements without touching the API.
 *
 * No credentials are needed: the Portal's half of the conversation is stood in for, so the
 * script shows what YOUR code is asked for and what it must answer. Run it, then read the
 * three adapter classes it uses.
 *
 *     php express_checkout_ports.php
 */

$storageFile = sys_get_temp_dir() . '/express-checkout-ports-demo.json';
@unlink($storageFile);

$persistence = new ExampleSessionPersistenceAdapter($storageFile);
$shipping = new ExampleShippingOptionsProvider();
$provisioner = new ExamplePlatformOrderProvisioner();

echo "\n=== Stage 1, initiation: a session is created ===\n";

// PluginCore mints this. A shop plugin never does — see SessionUuid.
$sessionUuid = SessionUuid::generate();
$sessionId = 42;

$persistence->persist($sessionUuid, $sessionId);

echo "\n=== Stage 2, shipping callback: the customer edits their address in the wallet ===\n";

// Each edit arrives as a fresh callback. The UUID is resolved BEFORE any shipping logic runs.
foreach (['DE', 'AU'] as $country) {
    $resolved = $persistence->findSessionId($sessionUuid);

    if ($resolved === null) {
        // The shop plugin's controller maps this to a 4xx. Never a 5xx: this route is public, and
        // unrecognised traffic is mostly bots.
        throw new SessionNotFoundException($sessionUuid);
    }

    $address = new Address();
    $address->country = $country;
    $address->postcode = $country === 'DE' ? '10115' : '2000';

    $result = $shipping->provide(new ShippingOptionsRequest($sessionUuid->value, new CurrencyCode('EUR'), 'en', $address));

    // Both outcomes are emitted with HTTP 200. A decline is an answer, not a failure.
    echo "  → HTTP 200 " . json_encode($result) . "\n";
}

echo "\n=== Stage 2, shipping callback: an unknown UUID is rejected before any rate is calculated ===\n";

$strangerUuid = SessionUuid::generate();

if ($persistence->findSessionId($strangerUuid) === null) {
    echo "  → HTTP 404, shipping engine never called\n";
}

echo "\n=== Stage 3, approval: the shop provisions its order ===\n";

// Stands in for reading the approved session back from the Portal. Note what the wallet
// contributed: the delivery address, and a shipping option flagged as selected.
$walletAddress = new Address();
$walletAddress->country = 'DE';
$walletAddress->postcode = '10115';

$approvedSession = new ExpressCheckoutSession(
    sessionId: $sessionId,
    spaceId: 12345,
    state: State::APPROVED,
    currencyCode: new CurrencyCode('EUR'),
    // The cart (20.00) plus the express line the Portal added for the option chosen.
    authorizationAmount: 32.50,
    shippingOptions: new ShippingOptionCollection(
        new ShippingOption('standard', 'Standard', 4.99, new CurrencyCode('EUR')),
        new ShippingOption('express', 'Express', 12.50, new CurrencyCode('EUR'), selected: true),
    ),
    shippingAddress: $walletAddress,
);

echo "  Wallet selected: " . $approvedSession->getSelectedShippingOptionId() . "\n";

$provisioned = $provisioner->provision($approvedSession);

echo "  Merchant reference: {$provisioned->merchantReference}\n";
echo "  Expected total: " . number_format($provisioned->expectedContext->expectedGrandTotal, 2) . "\n";
echo "  Shipping line present: "
    . ($provisioned->expectedContext->findShippingLine() !== null ? 'yes' : 'NO — reconciliation would abort')
    . "\n";

echo "\n=== Stage 3, approval: what the trap looks like ===\n";

// The cart alone, without the line the wallet added. This is what a naive rebuild produces.
$cartOnly = 20.00;
$sessionTotal = $provisioned->expectedContext->expectedGrandTotal;

echo "  Session says:  " . number_format($sessionTotal, 2) . "\n";
echo "  Cart alone:    " . number_format($cartOnly, 2) . "\n";
echo "  Difference:    " . number_format($sessionTotal - $cartOnly, 2) . " — exactly the shipping cost\n";
echo "  Reconciliation would reject EVERY successful checkout built that way.\n";

echo "\n=== Stage 3, approval, last step: the transaction is linked ===\n";

$persistence->linkTransaction($sessionId, 987654);

@unlink($storageFile);

echo "\nDone. Ports exercised: persistence, shipping options, order provisioning.\n";
