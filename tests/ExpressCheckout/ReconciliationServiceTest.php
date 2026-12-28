<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\Exception\ReconciliationFailedException;
use Wallee\PluginCore\ExpressCheckout\ExpectedContext;
use Wallee\PluginCore\ExpressCheckout\ReconciliationService;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionCollection;
use Wallee\PluginCore\ExpressCheckout\State;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\LoggerInterface;

class ReconciliationServiceTest extends TestCase
{
    private const SESSION_ID = 4242;
    private const SPACE_ID = 99;
    private const SHIPPING_COST = 4.99;

    private MockObject|LoggerInterface $logger;
    private ReconciliationService $service;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->service = new ReconciliationService($this->logger);
    }

    // ---------------------------------------------------------------------
    // Currency
    // ---------------------------------------------------------------------

    public function testItAcceptsASessionDenominatedInTheExpectedCurrency(): void
    {
        // The debug line only happens once every comparison has agreed, so asserting it is how
        // this test proves reconciliation ran to completion rather than merely not throwing.
        $this->logger->expects($this->once())
            ->method('debug')
            ->with(
                $this->stringContains('Express Checkout session reconciled against the shop expectation.'),
                $this->callback(function (array $context): bool {
                    $this->assertSame(self::SESSION_ID, $context['sessionId']);
                    $this->assertSame(self::SPACE_ID, $context['spaceId']);

                    return true;
                }),
            );

        $this->service->reconcile($this->session('EUR'), $this->expected('EUR'));
    }

    public function testItRefusesASessionDenominatedInAnotherCurrency(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile($this->session('CHF'), $this->expected('EUR'));
    }

    /**
     * The structured detail is the point of the throw. A shop that only learns *that*
     * reconciliation failed cannot tell a currency mismatch from a delivery cost that moved, and
     * those need different messages and different fixes.
     */
    public function testTheRefusalNamesTheCurrencyCheckAndBothValues(): void
    {
        try {
            $this->service->reconcile($this->session('CHF'), $this->expected('EUR'));
            $this->fail('Reconciliation accepted a session in the wrong currency.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('currency', $exception->check);
            $this->assertSame('EUR', $exception->expected);
            $this->assertSame('CHF', $exception->actual);
        }
    }

    /**
     * A shop reporting 'eur' means the currency the session calls 'EUR'. Folding case cannot make
     * two genuinely different currencies look equal, so the forgiving comparison costs no safety
     * and spares every shop plugin a false mismatch over a convention it never agreed to.
     */
    public function testTheCurrencyComparisonIgnoresCase(): void
    {
        $this->expectNotToPerformAssertions();

        $this->service->reconcile($this->session('EUR'), $this->expected('eur'));
    }

    public function testTheRefusalIsLoggedWithTheCheckAndBothValues(): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                // The domain-aware logger prefixes the message with its domain.
                $this->stringContains('Express Checkout reconciliation refused an approved session.'),
                $this->callback(function (array $context): bool {
                    $this->assertSame(self::SESSION_ID, $context['sessionId']);
                    $this->assertSame(self::SPACE_ID, $context['spaceId']);
                    $this->assertSame('currency', $context['check']);
                    $this->assertSame('EUR', $context['expected']);
                    $this->assertSame('CHF', $context['actual']);

                    return true;
                }),
            );

        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile($this->session('CHF'), $this->expected('EUR'));
    }

    /**
     * The refusal reaches a shopper, so it must stay in business language — the technical half
     * carries the detail, and only the log and the developer see that.
     */
    public function testTheCustomerFacingMessageNamesNoInternalComponent(): void
    {
        try {
            $this->service->reconcile($this->session('CHF'), $this->expected('EUR'));
            $this->fail('Reconciliation accepted a session in the wrong currency.');
        } catch (ReconciliationFailedException $exception) {
            $localized = $exception->getLocalizedMessage()->getDefault();

            $this->assertStringNotContainsStringIgnoringCase('reconcil', $localized);
            $this->assertStringNotContainsStringIgnoringCase('session', $localized);
            $this->assertStringNotContainsStringIgnoringCase('currency', $localized);
        }
    }

    // ---------------------------------------------------------------------
    // The shipping-line trap
    // ---------------------------------------------------------------------

    /**
     * The trap itself, and the reason this check exists.
     *
     * A shop plugin that replays the original cart as its expectation has no shipping line and no
     * record of the chosen option, because neither existed when that cart was built. The wallet has
     * since added both. If this were allowed through, reconciliation would reject every otherwise
     * successful checkout — failing at the precise moment it exists to protect — so the
     * suite catches the mistake here rather than leaving merchants to discover it in production.
     */
    public function testItRefusesAnExpectationRebuiltFromTheOriginalCartWithoutTheWalletsShippingLine(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile(
            $this->session('EUR'),
            $this->expected('EUR', selectedOptionId: null, withShippingLine: false),
        );
    }

    /**
     * The same omission by a shop plugin that did record which option was chosen. The symptom is
     * identical and so is the fix, so both arrive at the same named check.
     */
    public function testItRefusesAnExpectationThatRecordedTheOptionButOmittedItsLine(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile(
            $this->session('EUR'),
            $this->expected('EUR', withShippingLine: false),
        );
    }

    /**
     * The omission is reported as itself rather than as the amount difference it causes. A shop
     * plugin reading 'grandTotal' would go looking for a pricing bug; reading 'shippingLine' tells
     * it to add a line for the option the session names.
     */
    public function testTheRefusalNamesTheShippingLineCheckAndTheSelectedOption(): void
    {
        try {
            $this->service->reconcile(
                $this->session('EUR'),
                $this->expected('EUR', withShippingLine: false),
            );
            $this->fail('Reconciliation accepted an expectation with no shipping line.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('shippingLine', $exception->check);
            $this->assertSame('no shipping line in the rebuilt expectation', $exception->expected);
            $this->assertStringContainsString("'standard'", $exception->actual);
        }
    }

    /**
     * A checkout with no delivery in play has nothing to account for. Requiring a shipping line
     * unconditionally would break every digital-goods cart, so the check is driven by what the
     * session reports rather than by an assumption that every order ships.
     */
    public function testItAcceptsACheckoutWithNoShippingOptionAtAll(): void
    {
        $this->expectNotToPerformAssertions();

        $this->service->reconcile(
            $this->session('EUR', selectedOptionId: null),
            $this->expected('EUR', selectedOptionId: null, withShippingLine: false),
        );
    }

    // ---------------------------------------------------------------------
    // The selected delivery option
    // ---------------------------------------------------------------------

    /**
     * The approval race in its most literal form: the shop rebuilt a correct expectation for the
     * option it last saw, and the customer changed to another one in the wallet before approving.
     */
    public function testItRefusesAnExpectationBuiltForAnotherDeliveryOption(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile(
            $this->session('EUR', 'express'),
            $this->expected('EUR', 'standard'),
        );
    }

    /**
     * The same mismatch the other way round — the shop believes a delivery option applies while
     * the session reports none chosen. Checking only one direction would let this through.
     */
    public function testItRefusesAnExpectationNamingAnOptionTheSessionDoesNotReport(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile(
            $this->session('EUR', selectedOptionId: null),
            $this->expected('EUR', 'standard'),
        );
    }

    public function testTheRefusalNamesTheOptionCheckAndBothIdentifiers(): void
    {
        try {
            $this->service->reconcile(
                $this->session('EUR', 'express'),
                $this->expected('EUR', 'standard'),
            );
            $this->fail('Reconciliation accepted an expectation built for another option.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('selectedShippingOption', $exception->check);
            $this->assertSame('standard', $exception->expected);
            $this->assertSame('express', $exception->actual);
        }
    }

    /**
     * A missing option is rendered as something readable rather than as an empty string, so a
     * shop can tell "none was chosen" from "the identifier was blank".
     */
    public function testAMissingOptionIsRenderedReadablyInTheRefusal(): void
    {
        try {
            $this->service->reconcile(
                $this->session('EUR', selectedOptionId: null),
                $this->expected('EUR', 'standard'),
            );
            $this->fail('Reconciliation accepted an expectation naming an unreported option.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('standard', $exception->expected);
            $this->assertSame('none', $exception->actual);
        }
    }

    /**
     * Option identifiers are opaque strings the shop defines, so 'DHL' and 'dhl' may be two
     * different methods at two different prices. This is the opposite call from the currency
     * comparison, which does fold case, and the contrast is deliberate.
     */
    public function testOptionIdentifiersAreComparedCaseSensitively(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile(
            $this->session('EUR', 'DHL'),
            $this->expected('EUR', 'dhl'),
        );
    }

    /**
     * Ordering, asserted rather than assumed. A naive replay of the original cart fails both this
     * check and the shipping-line one, and it must keep reporting the shipping line: that is the
     * diagnosis that names the shop plugin's actual mistake instead of a consequence of it.
     */
    public function testTheShippingLineOmissionIsReportedAheadOfTheOptionMismatch(): void
    {
        try {
            $this->service->reconcile(
                $this->session('EUR'),
                $this->expected('EUR', selectedOptionId: null, withShippingLine: false),
            );
            $this->fail('Reconciliation accepted an expectation with no shipping line.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('shippingLine', $exception->check);
        }
    }

    // ---------------------------------------------------------------------
    // The grand total
    // ---------------------------------------------------------------------

    public function testItRefusesASessionCostingMoreThanTheShopExpects(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile(
            $this->sessionCosting('EUR', 24.99),
            $this->expectationCosting('EUR', 20.0, 20.0),
        );
    }

    /**
     * The other direction matters just as much. A session short of the expectation means the shop
     * is about to hand over goods it is not being paid for in full.
     */
    public function testItRefusesASessionCostingLessThanTheShopExpects(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile(
            $this->sessionCosting('EUR', 20.0),
            $this->expectationCosting('EUR', 24.99, 24.99),
        );
    }

    public function testTheRefusalNamesTheTotalCheckAndBothAmounts(): void
    {
        try {
            $this->service->reconcile(
                $this->sessionCosting('EUR', 24.99),
                $this->expectationCosting('EUR', 20.0, 20.0),
            );
            $this->fail('Reconciliation accepted a session costing more than expected.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('grandTotal', $exception->check);
            $this->assertSame('20.00', $exception->expected);
            $this->assertSame('24.99', $exception->actual);
        }
    }

    /**
     * The expectation reaches this service as the result of ordinary arithmetic in the shop plugin,
     * so the same money can differ in its last bits. Comparing with `==` would reject a correct
     * checkout over binary representation, which is why the comparison goes through the rounding
     * service instead.
     */
    public function testFloatingPointNoiseIsNotAMismatch(): void
    {
        $this->expectNotToPerformAssertions();

        // 0.1 + 0.2 is 0.30000000000000004 in binary floating point.
        $this->service->reconcile(
            $this->sessionCosting('EUR', 0.1, 0.2),
            $this->expectationCosting('EUR', 0.3, 0.1, 0.2),
        );
    }

    /**
     * JPY has no minor unit. Rounding it to two decimals would compare fractions of a Yen that do
     * not exist, so the precision has to come from the currency rather than from a constant.
     */
    public function testAZeroDecimalCurrencyIsComparedWithoutMinorUnits(): void
    {
        try {
            $this->service->reconcile(
                $this->sessionCosting('JPY', 2001.0),
                $this->expectationCosting('JPY', 2000.0, 2000.0),
            );
            $this->fail('Reconciliation accepted a JPY session costing more than expected.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('2000', $exception->expected);
            $this->assertSame('2001', $exception->actual);
        }
    }

    /**
     * The sharp end of currency-aware precision: these two amounts are the same money in EUR and
     * different money in KWD, which has three decimals. A hard-coded two would silently discard a
     * valid third digit and let a real mismatch through.
     */
    public function testAThreeDecimalCurrencyIsComparedOnItsThirdDecimal(): void
    {
        $this->expectException(ReconciliationFailedException::class);

        $this->service->reconcile(
            $this->sessionCosting('KWD', 20.123),
            $this->expectationCosting('KWD', 20.124, 20.124),
        );
    }

    public function testTheSameAmountsAgreeInACurrencyThatCannotSeeTheDifference(): void
    {
        $this->expectNotToPerformAssertions();

        $this->service->reconcile(
            $this->sessionCosting('EUR', 20.123),
            $this->expectationCosting('EUR', 20.124, 20.124),
        );
    }

    /**
     * Ordering again: an amount difference is the symptom of a missing shipping line, and the
     * cause has to be what gets reported.
     */
    public function testTheShippingLineOmissionIsReportedAheadOfTheAmountDifferenceItCauses(): void
    {
        try {
            $this->service->reconcile(
                $this->session('EUR'),
                $this->expected('EUR', withShippingLine: false),
            );
            $this->fail('Reconciliation accepted an expectation with no shipping line.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('shippingLine', $exception->check);
        }
    }

    // ---------------------------------------------------------------------
    // The defence cannot be switched off
    // ---------------------------------------------------------------------

    /**
     * The mandate stated structurally, so it cannot be undone by wiring.
     *
     * Reconciliation is the only protection against a stale total being approved, and skipping it
     * fails silently — every call returns success while the wrong amount is authorised. A setting
     * that reaches this service is therefore a setting that can disable it, which is why the
     * constructor takes a logger and nothing else. Its sibling
     * {@see \Wallee\PluginCore\LineItem\LineItemConsistencyService} does take
     * settings and does carry an enable flag; this service deliberately cannot.
     */
    public function testTheServiceCannotBeGivenAnythingThatCouldTurnItOff(): void
    {
        $constructor = (new \ReflectionClass(ReconciliationService::class))->getConstructor();

        $this->assertNotNull($constructor);

        $parameterTypes = array_map(
            static fn (\ReflectionParameter $parameter): string => (string)$parameter->getType(),
            $constructor->getParameters(),
        );

        $this->assertSame([LoggerInterface::class], $parameterTypes);
    }

    /**
     * The same constraint on the call itself: no caller can ask for the comparison to be skipped,
     * because there is no argument with which to ask.
     */
    public function testReconcileAcceptsNoFlagThatCouldSkipTheComparison(): void
    {
        $method = new \ReflectionMethod(ReconciliationService::class, 'reconcile');

        $parameterTypes = array_map(
            static fn (\ReflectionParameter $parameter): string => (string)$parameter->getType(),
            $method->getParameters(),
        );

        $this->assertSame([ExpressCheckoutSession::class, ExpectedContext::class], $parameterTypes);
    }

    /**
     * Returning nothing is part of the same mandate. A boolean result could be ignored at the call
     * site, and an ignored result is indistinguishable from no check at all.
     */
    public function testReconcileReturnsNothingThatACallerCouldIgnore(): void
    {
        $method = new \ReflectionMethod(ReconciliationService::class, 'reconcile');

        $this->assertSame('void', (string)$method->getReturnType());
    }

    /**
     * The last way out, closed. Without `final` a shop plugin could extend the service and override
     * the comparison with an empty method, then hand that in where the real one is expected —
     * taking the defence off while every signature still type-checks.
     */
    public function testTheServiceCannotBeSubclassedToNeuterTheComparison(): void
    {
        $this->assertTrue((new \ReflectionClass(ReconciliationService::class))->isFinal());
    }

    // ---------------------------------------------------------------------
    // Fixtures
    // ---------------------------------------------------------------------

    /**
     * An approved session carrying a product line and, by default, the delivery option the
     * customer chose — which the Portal has already turned into a shipping line on the session.
     *
     * Pass a null option for a checkout with no delivery in play: the session then has neither a
     * quoted option nor a shipping line, exactly as a digital-goods cart leaves it.
     */
    private function session(string $currencyCode, ?string $selectedOptionId = 'standard'): ExpressCheckoutSession
    {
        // The Portal's amount covers the cart and, once an option is chosen, its shipping line.
        $authorizationAmount = $selectedOptionId === null ? 20.0 : 20.0 + self::SHIPPING_COST;

        $shippingOptions = $selectedOptionId === null
            ? new ShippingOptionCollection()
            : new ShippingOptionCollection(
                new ShippingOption($selectedOptionId, 'Standard', self::SHIPPING_COST, new CurrencyCode($currencyCode), selected: true),
            );

        return new ExpressCheckoutSession(
            self::SESSION_ID,
            self::SPACE_ID,
            State::APPROVED,
            new CurrencyCode($currencyCode),
            $authorizationAmount,
            $shippingOptions,
        );
    }

    /**
     * By default the expectation a correct shop plugin rebuilds: a line for the option chosen in
     * the wallet, and a total that accounts for it.
     *
     * Drop the shipping line to reproduce the trap — an expectation rebuilt from the original cart.
     * The total follows the lines, so the fixture is never silently inconsistent with itself.
     */
    private function expected(
        string $currencyCode,
        ?string $selectedOptionId = 'standard',
        bool $withShippingLine = true,
    ): ExpectedContext {
        $lineItems = [$this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT)];

        if ($withShippingLine) {
            $lineItems[] = $this->lineItem('shipping', self::SHIPPING_COST, LineItem::TYPE_SHIPPING);
        }

        return new ExpectedContext(
            new CurrencyCode($currencyCode),
            new LineItemCollection(...$lineItems),
            $withShippingLine ? 20.0 + self::SHIPPING_COST : 20.0,
            $selectedOptionId,
        );
    }

    /**
     * A session whose cost is exactly the given product lines, with no delivery in play.
     *
     * The amount checks use this rather than the fixtures above so that the arithmetic under test
     * is the only thing varying: a shipping line would contribute to every total and make it
     * harder to see which amount a failure is actually about.
     */
    private function sessionCosting(string $currencyCode, float ...$lineAmounts): ExpressCheckoutSession
    {
        // Summed in plain floating point, as the Portal's amount would be for these lines.
        $authorizationAmount = 0.0;

        foreach ($lineAmounts as $amount) {
            $authorizationAmount += $amount;
        }

        return new ExpressCheckoutSession(
            self::SESSION_ID,
            self::SPACE_ID,
            State::APPROVED,
            new CurrencyCode($currencyCode),
            $authorizationAmount,
            new ShippingOptionCollection(),
        );
    }

    /**
     * The matching expectation, with its grand total stated separately from its lines so a test
     * can make the two disagree on purpose.
     */
    private function expectationCosting(
        string $currencyCode,
        float $expectedGrandTotal,
        float ...$lineAmounts,
    ): ExpectedContext {
        $lineItems = [];

        foreach ($lineAmounts as $index => $amount) {
            $lineItems[] = $this->lineItem('sku-' . $index, $amount, LineItem::TYPE_PRODUCT);
        }

        return new ExpectedContext(
            new CurrencyCode($currencyCode),
            new LineItemCollection(...$lineItems),
            $expectedGrandTotal,
        );
    }

    private function lineItem(string $sku, float $amountIncludingTax, string $type): LineItem
    {
        $lineItem = new LineItem();
        $lineItem->uniqueId = $sku;
        $lineItem->sku = $sku;
        $lineItem->name = $sku;
        $lineItem->quantity = 1.0;
        $lineItem->amountIncludingTax = $amountIncludingTax;
        $lineItem->unitPriceIncludingTax = $amountIncludingTax;
        $lineItem->type = $type;

        return $lineItem;
    }
}
