<?php

namespace Wallee\PluginCore\Examples\ExpressCheckout;

use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ErrorCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionsProviderInterface;
use Wallee\PluginCore\Shipping\ShippingOptionsRequest;
use Wallee\PluginCore\Shipping\ShippingOptionsResult;
use Wallee\PluginCore\Tax\Tax;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * A ShippingOptionsProviderInterface adapter that only ever reads.
 *
 * The whole point of this example is what it refuses to do. This method runs inside a
 * synchronous callback from a wallet sheet, it fires again on every address edit and every
 * retry, and it must leave the shop exactly as it found it.
 *
 * Forbidden here, however convenient:
 *
 *   - reserving stock
 *   - creating or updating a draft order
 *   - writing to the cart or the customer's session
 *   - saving the quote "so reconciliation can read it later"
 *
 * That last one looks harmless and is the one people write. Reconciliation re-derives the
 * cost of the chosen option instead, precisely so this stays read-only. A provider that
 * writes will corrupt the carts of every customer who opens a wallet and walks away.
 */
class ExampleShippingOptionsProvider implements ShippingOptionsProviderInterface
{
    /**
     * Countries this example shop ships to at all.
     *
     * @var list<string>
     */
    private const SERVED_COUNTRIES = ['DE', 'AT', 'CH', 'FR'];

    /**
     * How long the rate lookup may take before the fallback is used, in seconds.
     *
     * The wallet is waiting on this call. A slow answer is worse than a conservative one.
     */
    private const RATE_TIMEOUT_SECONDS = 2;

    public function provide(ShippingOptionsRequest $request): ShippingOptionsResult
    {
        // The handler only calls with a country. The wallet withholds street and name until
        // payment is approved, so quote from what is actually present.
        $country = (string)$request->shippingAddress?->country;

        // The message is shown to the customer in the wallet. A real shop translates it into
        // $request->language.
        if (!in_array($country, self::SERVED_COUNTRIES, true)) {
            // A business decline: the controller emits this with HTTP 200.
            echo "[SHIPPING] {$country} is outside the served countries.\n";

            return ShippingOptionsResult::declined(
                ErrorCode::COUNTRY_UNAVAILABLE,
                'We do not ship to the selected country.',
            );
        }

        $options = $this->quote($country, $request->currencyCode);

        if ($options === []) {
            echo "[SHIPPING] Nothing available for {$country}.\n";

            return ShippingOptionsResult::declined(
                ErrorCode::SHIPPING_METHOD_UNAVAILABLE,
                'No delivery method is available for this address.',
            );
        }

        echo "[SHIPPING] Quoted " . count($options) . " option(s) for {$country}.\n";

        return ShippingOptionsResult::withOptions(...$options);
    }

    /**
     * What one option costs for a destination, or null when it is not offered there.
     *
     * The order provisioner asks this again at approval, for the address the wallet finally
     * supplied, rather than reading back a quote saved during the callback: this provider must
     * stay read-only, and the rate engine is the one source of prices.
     */
    public function priceFor(string $optionId, string $country, CurrencyCode $currencyCode): ?float
    {
        if (!in_array($country, self::SERVED_COUNTRIES, true)) {
            return null;
        }

        foreach ($this->quote($country, $currencyCode) as $option) {
            if ($option->id === $optionId) {
                return $option->amountIncludingTax;
            }
        }

        return null;
    }

    /**
     * A pure calculation standing in for the platform's rate engine.
     *
     * A real implementation calls a carrier API here — bounded by RATE_TIMEOUT_SECONDS, with a
     * flat fallback rate ready. Prefer a slightly wrong price the customer can accept to a
     * timeout they cannot.
     *
     * @param string $country The destination country.
     * @param CurrencyCode $currencyCode The session's currency; every option is quoted in it.
     * @return list<ShippingOption>
     */
    private function quote(string $country, CurrencyCode $currencyCode): array
    {
        $domestic = $country === 'DE';
        $vat = [new Tax('VAT', 19.0)];

        // Note: no option is flagged as selected. The customer has not chosen yet — the wallet
        // marks the choice, and it comes back on the session.
        return [
            new ShippingOption(
                id: 'standard',
                label: 'Standard',
                amountIncludingTax: $domestic ? 4.99 : 9.99,
                currencyCode: $currencyCode,
                description: $domestic ? 'Two to four working days' : 'Four to eight working days',
                taxes: $vat,
            ),
            new ShippingOption(
                id: 'express',
                label: 'Express',
                amountIncludingTax: $domestic ? 12.50 : 24.90,
                currencyCode: $currencyCode,
                description: 'Next working day',
                taxes: $vat,
            ),
        ];
    }
}
