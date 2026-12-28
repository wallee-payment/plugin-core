<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout\Contract;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\OrderProvisioningProviderInterface;
use Wallee\PluginCore\ExpressCheckout\ProvisioningResult;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionCollection;
use Wallee\PluginCore\ExpressCheckout\State;

/**
 * The behaviour every {@see OrderProvisioningProviderInterface} implementation must exhibit.
 *
 * PluginCore calls this port after the customer has approved payment and after the approved
 * session has been re-read, but before anything is charged — so every rule below is about getting
 * the order and the expectation right while failing is still free.
 *
 * The rule that earns this suite its keep is the shipping line. Choosing a delivery option in the
 * wallet makes the Portal add a line the original cart never had; an expectation rebuilt without a
 * matching one is short by exactly the shipping cost, and reconciliation then rejects **every**
 * successful checkout. It is the single most common way to break an otherwise correct integration,
 * it cannot be caught by a signature, and it is invisible until real payments start failing.
 *
 * A shop plugin runs this suite against its own provisioner by extending the class and naming one
 * shipping option its rate engine knows and one it does not.
 */
abstract class OrderProvisioningProviderContractTestCase extends TestCase
{
    use SilencesAdapterOutput;

    /**
     * Returns the provisioner under test.
     */
    abstract protected function createProvisioner(): OrderProvisioningProviderInterface;

    /**
     * The identifier of a shipping option this shop can re-derive a cost for.
     */
    abstract protected function knownShippingOptionId(): string;

    /**
     * The identifier of a shipping option this shop knows nothing about — a method retired between
     * the quote and the approval, say.
     */
    abstract protected function unknownShippingOptionId(): string;

    /**
     * Whether the shop can provision an order for a session with no delivery option selected, as a
     * digital-goods cart has. Shops that only ever ship physical goods override this with false,
     * which skips the two tests that build such a session.
     */
    protected function supportsSessionsWithoutAShippingSelection(): bool
    {
        return true;
    }

    /**
     * The webhook arrives carrying this reference and the shop looks the order up by it directly.
     * A reference minted fresh per call — a random string, a sequential counter — means a
     * refreshed return page provisions a second order, and the webhook then resolves neither.
     */
    public function testTheMerchantReferenceIsDeterministicForTheSameSession(): void
    {
        $session = $this->approvedSession($this->knownShippingOptionId());

        $first = $this->provision($session);
        $second = $this->provision($session);

        $this->assertNotSame('', trim($first->merchantReference));
        $this->assertSame($first->merchantReference, $second->merchantReference);
    }

    /**
     * ⚠️ The shipping-line trap. The wallet's delivery choice put a shipping line on the session,
     * so the shop's expectation has to carry one too — and it has to name the option it was built
     * for, or reconciliation cannot tell a forgotten line apart from a genuine amount difference.
     */
    public function testTheExpectationCarriesAShippingLineForTheWalletsChoice(): void
    {
        $selectedOptionId = $this->knownShippingOptionId();

        $expected = $this->provision($this->approvedSession($selectedOptionId))->expectedContext;

        $this->assertSame($selectedOptionId, $expected->selectedShippingOptionId);
        $shippingLine = $expected->findShippingLine();
        $this->assertNotNull($shippingLine, 'The rebuilt expectation must include the shipping line the wallet added.');
        $this->assertGreaterThan(0.0, $shippingLine->amountIncludingTax);
    }

    /**
     * The grand total is what gets compared against the session, and the line items are what
     * explain a mismatch. An expectation whose own halves disagree reports a failure the shop
     * cannot act on.
     */
    public function testTheExpectedGrandTotalMatchesTheRebuiltLines(): void
    {
        $expected = $this->provision($this->approvedSession($this->knownShippingOptionId()))->expectedContext;

        $sum = 0.0;

        foreach ($expected->lineItems as $lineItem) {
            $sum += $lineItem->amountIncludingTax;
        }

        $this->assertEqualsWithDelta($sum, $expected->expectedGrandTotal, 0.001);
    }

    /**
     * The whole failure mode stated as arithmetic: the delivery choice must cost the expectation
     * exactly the shipping line and nothing else. A provisioner that adds the line but forgets it
     * in the total, or that double-counts it, fails here rather than in production.
     */
    public function testTheWalletsChoiceRaisesTheExpectedTotalByExactlyTheShippingLine(): void
    {
        if (!$this->supportsSessionsWithoutAShippingSelection()) {
            $this->markTestSkipped('This shop cannot provision a session without a delivery option.');
        }

        $withShipping = $this->provision($this->approvedSession($this->knownShippingOptionId()))->expectedContext;
        $withoutShipping = $this->provision($this->approvedSession(null))->expectedContext;

        $shippingLine = $withShipping->findShippingLine();
        $this->assertNotNull($shippingLine);

        $this->assertEqualsWithDelta(
            $shippingLine->amountIncludingTax,
            $withShipping->expectedGrandTotal - $withoutShipping->expectedGrandTotal,
            0.001,
        );
    }

    /**
     * A currency that differs from the session's is a mismatch in itself, so the expectation is
     * built in the session's currency rather than in whatever the shop's default happens to be.
     */
    public function testTheExpectationInheritsTheSessionsCurrency(): void
    {
        $session = $this->approvedSession($this->knownShippingOptionId(), currencyCode: 'CHF');

        $this->assertSame('CHF', $this->provision($session)->expectedContext->currencyCode->value);
    }

    /**
     * A session with no delivery choice is a digital-goods cart, not an incomplete one. The
     * expectation must not invent a selection the customer never made: reconciliation would then
     * look for an option the session does not report.
     */
    public function testASessionWithoutADeliveryChoiceIsNotGivenAnInventedSelection(): void
    {
        if (!$this->supportsSessionsWithoutAShippingSelection()) {
            $this->markTestSkipped('This shop cannot provision a session without a delivery option.');
        }

        $expected = $this->provision($this->approvedSession(null))->expectedContext;

        $this->assertNull($expected->selectedShippingOptionId);
    }

    /**
     * Nothing has been charged yet, so refusing costs a sale and nothing else. Guessing at the
     * cost of an option the shop no longer knows would instead produce an expectation that is
     * wrong by an unknown amount, which reconciliation cannot distinguish from tampering.
     */
    public function testAnUnknownDeliveryChoiceAbortsRatherThanGuessingItsCost(): void
    {
        $this->expectException(ExpressCheckoutException::class);

        $this->provision($this->approvedSession($this->unknownShippingOptionId()));
    }

    /**
     * The wallet owns the delivery address, and the order is built from the session's copy of it —
     * never from the shop's stored one. A provisioner reading its own state instead would happily
     * provision an order here, for an address the customer did not approve.
     */
    public function testASessionWithoutAUsableDeliveryAddressAbortsBeforeAnythingIsCharged(): void
    {
        $this->expectException(ExpressCheckoutException::class);

        $this->provision($this->approvedSession($this->knownShippingOptionId(), address: new Address()));
    }

    /**
     * @return ProvisioningResult What the provisioner reports back for the session.
     */
    protected function provision(ExpressCheckoutSession $session): ProvisioningResult
    {
        $provisioner = $this->createProvisioner();

        return $this->withoutOutput(static fn () => $provisioner->provision($session));
    }

    /**
     * Builds an approved session the way the Portal reports one: the wallet's address, the quoted
     * options with the customer's choice flagged, and the amount the session will charge — which a
     * provisioner must ignore in favour of rebuilding from current cart state.
     *
     * @param string|null $selectedOptionId The option the customer chose in the wallet, or null for
     *        a cart that needs no delivery.
     */
    protected function approvedSession(
        ?string $selectedOptionId,
        ?Address $address = null,
        string $currencyCode = 'EUR',
    ): ExpressCheckoutSession {
        $options = [];

        if ($selectedOptionId !== null) {
            $options[] = new ShippingOption(
                id: $selectedOptionId,
                label: 'Chosen in the wallet',
                amountIncludingTax: 4.99,
                currencyCode: new CurrencyCode($currencyCode),
                selected: true,
            );
        }

        return new ExpressCheckoutSession(
            sessionId: 4711,
            spaceId: 12345,
            state: State::APPROVED,
            currencyCode: new CurrencyCode($currencyCode),
            authorizationAmount: $this->sessionAuthorizationAmount($selectedOptionId),
            shippingOptions: new ShippingOptionCollection(...$options),
            shippingAddress: $address ?? $this->walletAddress(),
            billingAddress: $address ?? $this->walletAddress(),
        );
    }

    /**
     * The address a wallet supplies on an approved session: complete, unlike the partial one the
     * shipping callback sees.
     */
    protected function walletAddress(): Address
    {
        $address = new Address();
        $address->country = 'DE';
        $address->postcode = '10115';
        $address->city = 'Berlin';
        $address->street = 'Chausseestrasse 1';

        return $address;
    }

    /**
     * What the Portal reports the session will charge. A provisioner must not read it back as its
     * expectation: the expectation is rebuilt from the shop's own cart, so that reconciliation
     * compares two independently derived totals.
     */
    private function sessionAuthorizationAmount(?string $selectedOptionId): float
    {
        return $selectedOptionId === null ? 20.0 : 24.99;
    }
}
