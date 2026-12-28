<?php

error_reporting(E_ALL & ~E_DEPRECATED);

$common = require __DIR__ . '/../../Common/bootstrap.php';
require_once __DIR__ . '/ExampleSessionPersistenceAdapter.php';
require_once __DIR__ . '/ExamplePlatformOrderProvisioner.php';

use Wallee\PluginCore\Examples\ExpressCheckout\ExamplePlatformOrderProvisioner;
use Wallee\PluginCore\Examples\ExpressCheckout\ExampleSessionPersistenceAdapter;
use Wallee\PluginCore\ExpressCheckout\AuthorizationEnvironment;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\ReconciliationFailedException;
use Wallee\PluginCore\ExpressCheckout\ExpectedContext;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutService;
use Wallee\PluginCore\ExpressCheckout\ReconciliationService;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\ExpressCheckoutGateway;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Tax\Tax;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * Creates real Express Checkout sessions and reads them straight back: does the session charge
 * what the cart adds up to?
 *
 *     php live_session_round_trip.php
 *
 * From this repository, where the SDK is installed under its upstream namespace, prepend the
 * alias bootstrap:
 *
 *     php -d auto_prepend_file=dev-scripts/example_bootstrap.php \
 *         docs/examples/2-Checkout-Flows/ExpressCheckout/live_session_round_trip.php
 *
 * Needs the credentials every live example reads (see docs/examples/Common/README.md). The
 * sessions are created in the TEST authorization environment and never processed, so nothing can
 * be charged. A session expires 30 minutes after creation and then shows as Failed ("timed out
 * before the payment could be processed") under Transactions → Express Checkout in the
 * Wallee Portal, where its line items can also be checked.
 *
 * Why this matters: reconciliation compares the approved session's authorization amount with the
 * total of the cart the shop rebuilds. The session read carries no line items — the
 * Wallee Portal does not return them — so the amount is the session's only account
 * of the cart. Two sessions are created, one of them with a discount that has no SKU, and each
 * is read back and reconciled against the cart that was sent.
 */

$logger = $common['logger'];
$sdkProvider = $common['sdkProvider'];

$gateway = new ExpressCheckoutGateway($sdkProvider, $logger);
$service = new ExpressCheckoutService(
    $gateway,
    new ReconciliationService($logger),
    new ExampleSessionPersistenceAdapter(sys_get_temp_dir() . '/express-checkout-live-round-trip.json'),
    // Never reached: these sessions are created and read, not approved.
    new ExamplePlatformOrderProvisioner(),
    $logger,
);
$reconciliation = new ReconciliationService($logger);

$cases = [
    'every line has a SKU' => [
        liveLineItem('ec-live-1', 'ec-live-shirt', 'Shirt', 2.0, 59.80, LineItem::TYPE_PRODUCT),
        liveLineItem('ec-live-2', 'ec-live-mug', 'Mug', 1.0, 12.50, LineItem::TYPE_PRODUCT),
        liveLineItem('ec-live-3', 'ec-live-coupon', 'Coupon', 1.0, -5.00, LineItem::TYPE_DISCOUNT),
    ],
    'a discount without a SKU' => [
        liveLineItem('ec-live-4', 'ec-live-shirt', 'Shirt', 1.0, 29.90, LineItem::TYPE_PRODUCT),
        liveLineItem('ec-live-5', '', 'Coupon', 1.0, -5.00, LineItem::TYPE_DISCOUNT),
    ],
];

foreach ($cases as $label => $lines) {
    echo "\n=== Session: {$label} ===\n";

    $context = new ExpressCheckoutContext();
    $context->spaceId = $common['spaceId'];
    $context->currencyCode = new CurrencyCode('EUR');
    $context->authorizationEnvironment = AuthorizationEnvironment::TEST;
    $context->merchantRedirectBaseUrl = new Url('https://shop.example.com/express-checkout/return');
    $context->shippingCallbackBaseUrl = new Url('https://shop.example.com/express-checkout/shipping');
    $context->lineItems = new LineItemCollection(...$lines);

    try {
        $creation = $service->createSession($context);
    } catch (ExpressCheckoutException $e) {
        echo sprintf("  create failed: %s\n", $e->getMessage());
        continue;
    }

    echo sprintf("  created session %d\n", $creation->sessionId);

    echo "  sent:\n";
    foreach ($lines as $line) {
        printLine($line->type, $line->uniqueId, $line->sku, $line->quantity, $line->amountIncludingTax);
    }

    echo "  read by PluginCore:\n";
    try {
        $session = $gateway->readSession($creation->sessionId);
    } catch (ExpressCheckoutException $e) {
        $previous = $e->getPrevious();
        echo sprintf(
            "    read failed: %s%s\n",
            $e->getMessage(),
            $previous === null ? '' : ' (' . $previous->getMessage() . ')',
        );
        continue;
    }

    $cartTotal = array_sum(array_map(static fn (LineItem $line): float => $line->amountIncludingTax, $lines));

    echo sprintf(
        "    state %s, currency %s, authorization amount %s (cart total %s)\n",
        $session->state->name,
        $session->currencyCode->value,
        number_format($session->authorizationAmount, 2, '.', ''),
        number_format($cartTotal, 2, '.', ''),
    );

    // The rebuilt cart a shop would produce at approval: the very lines it sent.
    $expected = new ExpectedContext(new CurrencyCode('EUR'), new LineItemCollection(...$lines), $cartTotal);

    try {
        $reconciliation->reconcile($session, $expected);
        echo "  reconciliation against the sent cart: PASSED\n";
    } catch (ReconciliationFailedException $e) {
        echo sprintf(
            "  reconciliation against the sent cart: FAILED on %s (expected %s, got %s)\n",
            $e->check,
            $e->expected,
            $e->actual,
        );
    }
}

@unlink(sys_get_temp_dir() . '/express-checkout-live-round-trip.json');
echo "\n";

function liveLineItem(string $uniqueId, string $sku, string $name, float $quantity, float $amount, string $type): LineItem
{
    $lineItem = new LineItem();
    $lineItem->uniqueId = $uniqueId;
    $lineItem->sku = $sku;
    $lineItem->name = $name;
    $lineItem->quantity = $quantity;
    $lineItem->amountIncludingTax = $amount;
    $lineItem->unitPriceIncludingTax = round($amount / $quantity, 2);
    $lineItem->type = $type;
    // No delivery in this run: nothing here needs the shipping callback.
    $lineItem->shippingRequired = false;
    $lineItem->addTax(new Tax('VAT', 19.0));

    return $lineItem;
}

function printLine(string $type, string $uniqueId, string $sku, ?float $quantity, ?float $amount): void
{
    echo sprintf(
        "    %-8s uniqueId %-12s sku %-16s qty %-5s amount %s\n",
        $type,
        $uniqueId,
        $sku === '' ? "''" : $sku,
        $quantity === null ? 'null' : rtrim(rtrim(number_format($quantity, 4, '.', ''), '0'), '.'),
        $amount === null ? 'null' : number_format($amount, 2, '.', ''),
    );
}
