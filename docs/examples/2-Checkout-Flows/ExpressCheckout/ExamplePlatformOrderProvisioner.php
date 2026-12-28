<?php

namespace Wallee\PluginCore\Examples\ExpressCheckout;

require_once __DIR__ . '/ExampleShippingOptionsProvider.php';

use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\ExpectedContext;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\OrderProvisioningProviderInterface;
use Wallee\PluginCore\ExpressCheckout\ProvisioningResult;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Localization\LocalizedString;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * An OrderProvisioningProviderInterface adapter showing the two things that are easy to get wrong.
 *
 * PluginCore calls this after the customer has approved payment and after the approved session
 * has been re-read — but before anything is charged. Two rules decide whether the checkout works:
 *
 *   - Build the order from the address in the SESSION, not from the shop's stored address.
 *   - Put a shipping line for the selected option into the expected context.
 *
 * The second one is the trap. Skip it and reconciliation rejects every successful checkout.
 */
class ExamplePlatformOrderProvisioner implements OrderProvisioningProviderInterface
{
    private readonly ExampleShippingOptionsProvider $rates;

    /**
     * @param ExampleShippingOptionsProvider|null $rates The rate engine the shipping callback quoted
     *        from; the chosen option is priced again with it.
     * @param list<LineItem>|null $currentCart The shop's cart as it is now; an example product when null.
     * @param string $shopBaseUrl Where the order's result pages live.
     */
    public function __construct(
        ?ExampleShippingOptionsProvider $rates = null,
        private readonly ?array $currentCart = null,
        private readonly string $shopBaseUrl = 'https://shop.example.com',
    ) {
        $this->rates = $rates ?? new ExampleShippingOptionsProvider();
    }

    public function provision(ExpressCheckoutSession $session): ProvisioningResult
    {
        // The wallet owns the delivery address. Whatever the shop had on file — a saved account
        // address, an address typed earlier — is not what the customer just approved.
        $address = $session->shippingAddress;

        if ($address === null || $address->country === null) {
            // Failing here is safe: nothing has been charged, so the cost is a lost sale.
            throw new ExpressCheckoutException(
                'Approved session ' . $session->sessionId . ' carries no usable delivery address.',
                new LocalizedString('We could not read the delivery address from your wallet.'),
            );
        }

        $selectedOptionId = $session->getSelectedShippingOptionId();

        // --- Create the local order -------------------------------------------------------
        // A real implementation calls the platform here: create the order, reserve stock, and
        // leave it pending until the webhook decides. This example just derives a reference.
        $merchantReference = $this->createOrder($session);

        // --- Rebuild what the shop expects it to cost -------------------------------------
        // Rounded to the currency, exactly as createSession() sent them: the session charges the
        // sum of the rounded lines, which can differ from the unrounded sum by a few minor units.
        $cartLines = (new LineItemCollection(...$this->currentCartLines()))
            ->roundedTo($session->currencyCode)
            ->all();
        $cartTotal = 0.0;

        foreach ($cartLines as $line) {
            $cartTotal += $line->amountIncludingTax;
        }

        $lineItems = $cartLines;
        $shippingCost = 0.0;

        if ($selectedOptionId !== null) {
            // ⚠️ THE SHIPPING-LINE TRAP ⚠️
            //
            // Choosing a delivery option in the wallet made the Portal add a shipping line to
            // the session that this cart never had. Rebuild it here, or the expectation is
            // short by exactly the shipping cost and reconciliation aborts a checkout that was
            // perfectly fine.
            //
            // Re-derive the price from the option ID, for the address the wallet finally supplied,
            // with the same rate engine the callback quoted from. Do NOT read back a quote saved
            // during the shipping callback — that callback must never write anything.
            $shippingCost = $this->rates->priceFor($selectedOptionId, $address->country, $session->currencyCode)
                ?? throw new ExpressCheckoutException(
                    'Session ' . $session->sessionId . ' selected unknown shipping option ' . $selectedOptionId . '.',
                    new LocalizedString('The selected delivery method is no longer available.'),
                );

            $shippingLine = new LineItem();
            $shippingLine->uniqueId = 'shipping-' . $selectedOptionId;
            $shippingLine->sku = $selectedOptionId;
            $shippingLine->name = 'Shipping';
            $shippingLine->quantity = 1.0;
            $shippingLine->amountIncludingTax = $shippingCost;
            $shippingLine->unitPriceIncludingTax = $shippingCost;
            $shippingLine->type = LineItem::TYPE_SHIPPING;

            $lineItems[] = $shippingLine;
        }

        $expected = new ExpectedContext(
            currencyCode: $session->currencyCode,
            lineItems: new LineItemCollection(...$lineItems),
            expectedGrandTotal: $cartTotal + $shippingCost,
            selectedShippingOptionId: $selectedOptionId,
        );

        echo "[PROVISIONING] Order {$merchantReference} expects " . number_format($expected->expectedGrandTotal, 2) . " {$session->currencyCode->value}.\n";

        // The result pages are stated here because this is the moment the order exists: both can
        // point at it.
        return new ProvisioningResult(
            $merchantReference,
            $expected,
            new Url("{$this->shopBaseUrl}/checkout/order/{$merchantReference}/success"),
            new Url("{$this->shopBaseUrl}/checkout/order/{$merchantReference}/failure"),
        );
    }

    /**
     * Stands in for the platform's order creation.
     *
     * The reference it returns must be DETERMINISTIC — the shop's own order ID, not a random
     * string minted here. The webhook arrives carrying it, and the shop looks the order up by it
     * directly. A random reference would need a second mapping table, and a refreshed browser
     * would produce a second order.
     */
    private function createOrder(ExpressCheckoutSession $session): string
    {
        return 'EC-' . $session->sessionId;
    }

    /**
     * Stands in for reading the customer's current cart.
     *
     * Note "current": this is rebuilt now, not replayed from the context used to create the
     * session. Stock and prices can have moved since then, and catching that is the point.
     *
     * @return list<LineItem>
     */
    private function currentCartLines(): array
    {
        if ($this->currentCart !== null) {
            return $this->currentCart;
        }

        $item = new LineItem();
        $item->uniqueId = 'sku-1';
        $item->sku = 'sku-1';
        $item->name = 'Example product';
        $item->quantity = 1.0;
        $item->amountIncludingTax = 20.0;
        $item->unitPriceIncludingTax = 20.0;

        return [$item];
    }
}
