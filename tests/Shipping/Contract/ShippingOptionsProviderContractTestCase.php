<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Shipping\Contract;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Tests\ExpressCheckout\Contract\SilencesAdapterOutput;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Shipping\ShippingOptionsProviderInterface;
use Wallee\PluginCore\Shipping\ShippingOptionsRequest;
use Wallee\PluginCore\Shipping\ShippingOptionsResult;

/**
 * The behaviour every {@see ShippingOptionsProviderInterface} implementation must exhibit.
 *
 * This port runs inside a synchronous callback from a wallet sheet the customer is looking at, and
 * it fires again on every address edit and every retry. Its rules all follow from that: quote from
 * a partial address, quote in the requested currency, decline instead of throwing, and leave
 * the shop exactly as it was found.
 *
 * The side-effect rule is the one that cannot be asserted directly — no test can prove an
 * implementation did not write to a cart. What it can prove is the symptom: repeated and
 * interleaved calls must keep answering identically. An implementation that accumulates state
 * between calls fails that, and an implementation that writes usually accumulates.
 *
 * A shop plugin runs this suite against its own provider by extending the class and supplying the
 * provider, the currency it quotes in, and one servable and one unservable address.
 */
abstract class ShippingOptionsProviderContractTestCase extends TestCase
{
    use SilencesAdapterOutput;

    /**
     * Returns the provider under test.
     */
    abstract protected function createProvider(): ShippingOptionsProviderInterface;

    /**
     * An address this shop does deliver to, carrying **only** what a wallet supplies before
     * payment is approved: country, postcode, city. Adding a street or a name here would hide the
     * very mistake {@see testItQuotesFromThePartialAddressAWalletActuallySupplies} exists to catch.
     */
    abstract protected function servedAddress(): Address;

    /**
     * An address this shop cannot deliver to, and therefore declines.
     */
    abstract protected function unservedAddress(): Address;

    /**
     * A currency this shop quotes in, such as EUR. The suite asks for options in it.
     */
    abstract protected function currencyCode(): CurrencyCode;

    /**
     * Wallets withhold street and name until the customer approves payment. A provider that
     * requires either one never quotes at all, and the customer is shown a wallet sheet with no
     * delivery options for an address the shop ships to daily.
     */
    public function testItQuotesFromThePartialAddressAWalletActuallySupplies(): void
    {
        $result = $this->quoteFor($this->servedAddress());

        $this->assertFalse($result->isDeclined(), 'A servable address must be quoted, not declined.');
        $this->assertGreaterThan(0, $result->shippingOptions->count());
    }

    /**
     * The option's identifier is echoed back on the approved session and is all the shop has to
     * re-derive the chosen option's cost from during reconciliation. Blank or duplicated ids make
     * that re-derivation ambiguous at the point where a wrong answer aborts a paid checkout.
     */
    public function testEveryQuotedOptionIsIdentifiableAndDistinct(): void
    {
        $options = $this->quoteFor($this->servedAddress())->shippingOptions->all();

        $ids = [];

        foreach ($options as $option) {
            $this->assertNotSame('', trim($option->id), 'A shipping option must carry an identifier.');
            $this->assertNotSame('', trim($option->label), 'A shipping option must carry a label for the wallet sheet.');
            $ids[] = $option->id;
        }

        $this->assertSame($ids, array_values(array_unique($ids)), 'Shipping option identifiers must be unique within a quote.');
    }

    /**
     * Every option must be in the session's currency, which the request carries. An option in
     * another currency cannot be reconciled against the session — the mismatch would surface after
     * approval, as a rejected checkout.
     */
    public function testEveryQuotedOptionIsInTheRequestedCurrency(): void
    {
        $options = $this->quoteFor($this->servedAddress())->shippingOptions->all();

        foreach ($options as $option) {
            $this->assertSame($this->currencyCode()->value, $option->currencyCode->value);
            $this->assertGreaterThanOrEqual(0.0, $option->amountIncludingTax);
        }
    }

    /**
     * "We do not ship there" is an answer, not a failure: it reaches the wallet inside an HTTP 200
     * and the customer is invited to correct the address. Throwing instead produces a 5xx and a
     * broken wallet sheet for what is an entirely ordinary outcome.
     */
    public function testAnUnservableAddressIsDeclinedRatherThanThrown(): void
    {
        $result = $this->quoteFor($this->unservedAddress());

        $this->assertTrue($result->isDeclined());
        $this->assertCount(0, $result->shippingOptions);
        $this->assertNotNull($result->error);
    }

    /**
     * The decline travels to the Portal and is relayed into a wallet sheet on the customer's
     * device, so its message is effectively public. The checkout reference — for Express Checkout,
     * the session UUID — is the only protection the callback route has; echoing it into a
     * customer-visible string hands it out.
     */
    public function testADeclineDoesNotCarryTheCheckoutReference(): void
    {
        $reference = self::checkoutReference();
        $provider = $this->createProvider();
        $request = new ShippingOptionsRequest($reference, $this->currencyCode(), 'en', $this->unservedAddress());

        $result = $this->withoutOutput(static fn () => $provider->provide($request));

        $this->assertStringNotContainsString($reference, (string) $result->error?->message);
    }

    /**
     * The callback fires many times per checkout — every address edit, every retry, every wallet
     * that re-asks after a network hiccup. Identical questions must keep producing identical
     * answers, which they stop doing once a provider reserves stock, mutates a draft order or
     * caches the quote it gave.
     */
    public function testRepeatedQuotesForTheSameAddressAnswerIdentically(): void
    {
        $address = $this->servedAddress();

        $first = json_encode($this->quoteFor($address));
        $second = json_encode($this->quoteFor($address));
        $third = json_encode($this->quoteFor($address));

        $this->assertSame($first, $second);
        $this->assertSame($second, $third);
    }

    /**
     * Customers edit an address, get declined, and edit it back. A provider that remembers the
     * decline — or that left the cart in the state the declined attempt put it in — answers the
     * repeat differently, and the customer loses options that were there a moment ago.
     */
    public function testADeclinedQuoteLeavesTheNextQuoteUnaffected(): void
    {
        $served = $this->servedAddress();
        $provider = $this->createProvider();

        $before = json_encode($this->quoteFor($served, $provider));
        $this->quoteFor($this->unservedAddress(), $provider);
        $after = json_encode($this->quoteFor($served, $provider));

        $this->assertSame($before, $after);
    }

    /**
     * Asks the provider for options for one address.
     *
     * The request is built the way the callback handler builds it: the UUID has already been
     * resolved to a session, and the country and the currency are present.
     */
    protected function quoteFor(Address $address, ?ShippingOptionsProviderInterface $provider = null): ShippingOptionsResult
    {
        $provider ??= $this->createProvider();
        $request = new ShippingOptionsRequest(self::checkoutReference(), $this->currencyCode(), 'en', $address);

        return $this->withoutOutput(static fn () => $provider->provide($request));
    }

    /**
     * A reference shaped like the session UUID Express Checkout passes, and unguessable like it.
     */
    private static function checkoutReference(): string
    {
        $hex = bin2hex(random_bytes(16));

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20));
    }
}
