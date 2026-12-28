<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\ReconciliationFailedException;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutGatewayInterface;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutService;
use Wallee\PluginCore\ExpressCheckout\ExpectedContext;
use Wallee\PluginCore\ExpressCheckout\OrderProvisioningProviderInterface;
use Wallee\PluginCore\ExpressCheckout\ProcessResult;
use Wallee\PluginCore\ExpressCheckout\ProvisioningResult;
use Wallee\PluginCore\ExpressCheckout\ReconciliationService;
use Wallee\PluginCore\ExpressCheckout\SessionCreation;
use Wallee\PluginCore\ExpressCheckout\SessionPersistenceInterface;
use Wallee\PluginCore\ExpressCheckout\SessionToken;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\Exception\MissingUniqueIdException;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionCollection;
use Wallee\PluginCore\ExpressCheckout\State;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\SharedKernel\Url;

class ExpressCheckoutServiceTest extends TestCase
{
    private const SPACE_ID = 99;
    private const SESSION_ID = 4242;
    private const REDIRECT_BASE = 'https://shop.example/express/return';
    private const CALLBACK_BASE = 'https://shop.example/express/shipping';
    private const SHIPPING_COST = 4.99;
    private const TRANSACTION_ID = 777;
    private const MERCHANT_REFERENCE = 'ORDER-2026-0042';
    private const SESSION_UUID = '3f2504e0-4f89-41d3-9a0c-0305e82c3301';
    private const REDIRECT_URL = 'https://portal.example/3ds/challenge/abc';
    private const SUCCESS_URL = 'https://shop.example/order/ORDER-2026-0042/success';
    private const FAILURE_URL = 'https://shop.example/order/ORDER-2026-0042/failure';

    private MockObject|ExpressCheckoutGatewayInterface $gateway;
    private MockObject|SessionPersistenceInterface $persistence;
    private MockObject|OrderProvisioningProviderInterface $provisioner;
    private MockObject|LoggerInterface $logger;
    private MockObject|LoggerInterface $reconciliationLogger;
    private ExpressCheckoutService $service;

    /**
     * Every call the service makes to a port, in the order it made it.
     *
     * The orderings are the feature here, so the mocks append to this instead of only counting
     * invocations: a test that asserts both calls happened cannot tell a correct flow from one
     * that persisted the correlation after handing the widget back.
     *
     * @var list<string>
     */
    private array $calls = [];

    /**
     * The merchant reference the gateway was asked to process with, as it arrived.
     */
    private ?string $sentMerchantReference = null;

    /** @var array{0: string, 1: string}|null */
    private ?array $sentResultUrls = null;

    /**
     * Whether persistence has been told to resolve the returning UUID, so that a test approving
     * twice does not stub the lookup twice.
     */
    private bool $resolvesTheUuid = false;

    protected function setUp(): void
    {
        $this->gateway = $this->createMock(ExpressCheckoutGatewayInterface::class);
        $this->persistence = $this->createMock(SessionPersistenceInterface::class);
        $this->provisioner = $this->createMock(OrderProvisioningProviderInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        // ReconciliationService is final — deliberately, so that nothing can replace the
        // comparison with a no-op — so the real one runs here and its own logger is what reports
        // where in the sequence it got to. Its success line is written only once all four checks
        // have agreed, which makes it a reliable marker for "reconciliation completed".
        $this->reconciliationLogger = $this->createMock(LoggerInterface::class);
        $this->service = new ExpressCheckoutService(
            $this->gateway,
            new ReconciliationService($this->reconciliationLogger),
            $this->persistence,
            $this->provisioner,
            $this->logger,
        );

        $this->calls = [];
        $this->sentMerchantReference = null;
        $this->sentResultUrls = null;
        $this->resolvesTheUuid = false;
    }

    // ---------------------------------------------------------------------
    // Creation
    // ---------------------------------------------------------------------

    public function testItReturnsWhatTheGatewayReportedForTheCreatedSession(): void
    {
        $creation = $this->creation();
        $this->gatewayReturns($creation);

        $result = $this->service->createSession($this->context());

        $this->assertSame($creation, $result);
        $this->assertSame(self::SESSION_ID, $result->sessionId);
    }

    public function testItMintsASessionUuidAndHandsTheSameOneToTheGateway(): void
    {
        $passed = null;
        $this->gateway->method('createSession')
            ->willReturnCallback(function (ExpressCheckoutContext $context, SessionUuid $uuid) use (&$passed) {
                $passed = $uuid;

                return $this->creation($uuid);
            });

        $result = $this->service->createSession($this->context());

        $this->assertInstanceOf(SessionUuid::class, $passed);
        $this->assertTrue($result->sessionUuid->equals($passed));
    }

    // ---------------------------------------------------------------------
    // URL decoration
    // ---------------------------------------------------------------------

    public function testItDecoratesBothBaseUrlsWithTheMintedUuid(): void
    {
        $decorated = null;
        $this->gateway->method('createSession')
            ->willReturnCallback(function (ExpressCheckoutContext $context, SessionUuid $uuid) use (&$decorated) {
                $decorated = $context;

                return $this->creation($uuid);
            });

        $result = $this->service->createSession($this->context());
        $uuid = $result->sessionUuid->value;

        $this->assertInstanceOf(ExpressCheckoutContext::class, $decorated);
        $this->assertSame(
            self::REDIRECT_BASE . '?sessionUuid=' . $uuid,
            $decorated->merchantRedirectBaseUrl->value,
        );
        $this->assertSame(
            self::CALLBACK_BASE . '?sessionUuid=' . $uuid,
            $decorated->shippingCallbackBaseUrl->value,
        );
    }

    /**
     * Shops route through query strings of their own — a store ID, a language, a cart token — and a
     * second `?` produces a URL whose parameters are silently unreadable.
     */
    public function testItAppendsToABaseUrlThatAlreadyCarriesAQueryString(): void
    {
        $context = $this->context();
        $context->merchantRedirectBaseUrl = new Url(self::REDIRECT_BASE . '?store=3');

        $decorated = $this->captureDecoratedContext();

        $result = $this->service->createSession($context);

        $this->assertSame(
            self::REDIRECT_BASE . '?store=3&sessionUuid=' . $result->sessionUuid->value,
            $decorated()->merchantRedirectBaseUrl->value,
        );
    }

    /**
     * A fragment is never sent to the server, so a UUID appended behind one would reach no route at
     * all — and the failure would surface much later, as a callback for an unknown session.
     */
    public function testItKeepsAFragmentLastSoTheUuidStillReachesTheRoute(): void
    {
        $context = $this->context();
        $context->merchantRedirectBaseUrl = new Url(self::REDIRECT_BASE . '#step=done');

        $decorated = $this->captureDecoratedContext();

        $result = $this->service->createSession($context);

        $this->assertSame(
            self::REDIRECT_BASE . '?sessionUuid=' . $result->sessionUuid->value . '#step=done',
            $decorated()->merchantRedirectBaseUrl->value,
        );
    }

    /**
     * The shop plugin keeps its context; a shop that creates a second session from the same object
     * must not get a URL carrying two UUIDs, the second of which no route reads.
     */
    public function testItLeavesTheCallersContextUntouched(): void
    {
        $context = $this->context();
        $this->gatewayReturns($this->creation());

        $this->service->createSession($context);

        $this->assertSame(self::REDIRECT_BASE, $context->merchantRedirectBaseUrl->value);
        $this->assertSame(self::CALLBACK_BASE, $context->shippingCallbackBaseUrl->value);
    }

    // ---------------------------------------------------------------------
    // Correlation
    // ---------------------------------------------------------------------

    public function testItPersistsTheCorrelationUnderTheUuidEmbeddedInTheUrls(): void
    {
        $decorated = $this->captureDecoratedContext();

        $persisted = null;
        $this->persistence->expects($this->once())
            ->method('persist')
            ->willReturnCallback(function (SessionUuid $uuid, int $sessionId) use (&$persisted): void {
                $persisted = $uuid;
                $this->assertSame(self::SESSION_ID, $sessionId);
            });

        $this->service->createSession($this->context());

        $this->assertInstanceOf(SessionUuid::class, $persisted);
        $this->assertStringContainsString(
            'sessionUuid=' . $persisted->value,
            $decorated()->merchantRedirectBaseUrl->value,
        );
    }

    /**
     * The widget can fire a shipping callback the moment it loads, so the lookup it depends on has
     * to exist before the shop plugin is holding anything it could render.
     */
    public function testItPersistsTheCorrelationBeforeReturning(): void
    {
        $this->recordCalls();

        $this->service->createSession($this->context());

        $this->assertSame(['gateway.createSession', 'persistence.persist'], $this->calls);
    }

    // ---------------------------------------------------------------------
    // Failure
    // ---------------------------------------------------------------------

    public function testItPersistsNothingWhenTheSessionCannotBeCreated(): void
    {
        $this->gateway->method('createSession')
            ->willThrowException(new ExpressCheckoutException('Portal refused the session.'));

        $this->persistence->expects($this->never())->method('persist');

        $this->expectException(ExpressCheckoutException::class);

        $this->service->createSession($this->context());
    }

    /**
     * The Portal adds its own shipping line for the option picked in the wallet as soon as an item
     * requires shipping, and leaves the shop's in place: the customer would pay delivery twice.
     */
    public function testACartChargingItsOwnDeliveryForShippedItemsIsRefusedBeforeAnythingIsCreated(): void
    {
        $context = $this->context();
        $context->lineItems = new LineItemCollection(
            $this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT),
            $this->lineItem('shipping', self::SHIPPING_COST, LineItem::TYPE_SHIPPING),
        );

        $this->gateway->expects($this->never())->method('createSession');
        $this->persistence->expects($this->never())->method('persist');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must not carry a shipping line while an item requires shipping');

        $this->service->createSession($context);
    }

    /**
     * A flat delivery fee as the shop's own line is fine when no item asks the Portal for delivery
     * options: then the Portal adds nothing.
     */
    public function testAShopsOwnDeliveryLineIsAcceptedWhenNoItemRequiresShipping(): void
    {
        $product = $this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT);
        $product->shippingRequired = false;
        $context = $this->context();
        $context->lineItems = new LineItemCollection(
            $product,
            $this->lineItem('shipping', self::SHIPPING_COST, LineItem::TYPE_SHIPPING),
        );
        $this->gatewayReturns($this->creation());

        $this->assertSame(self::SESSION_ID, $this->service->createSession($context)->sessionId);
    }

    public function testShippedItemsWithoutADeliveryLineAreAccepted(): void
    {
        $context = $this->context();
        $context->lineItems = new LineItemCollection($this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT));
        $this->gatewayReturns($this->creation());

        $this->assertSame(self::SESSION_ID, $this->service->createSession($context)->sessionId);
    }

    /**
     * The API rejects an amount with more decimals than the currency has, so the cart is sent
     * rounded to the currency's precision, amounts and discounts alike.
     *
     * @param list<array{float, float}> $amounts Each line's amount and the amount the API gets.
     */
    #[DataProvider('unroundedCarts')]
    public function testItSendsTheCartRoundedToTheCurrency(string $currency, array $amounts): void
    {
        $context = $this->context();
        $context->currencyCode = new CurrencyCode($currency);
        $lines = [];
        foreach ($amounts as $index => [$amount]) {
            $lines[] = $this->lineItem('sku-' . $index, $amount, LineItem::TYPE_PRODUCT);
        }
        $context->lineItems = new LineItemCollection(...$lines);

        $decorated = $this->captureDecoratedContext();

        $this->service->createSession($context);

        $sent = array_map(static fn (LineItem $line): float => $line->amountIncludingTax, $decorated()->lineItems->all());
        $this->assertSame(array_column($amounts, 1), $sent);
    }

    /**
     * @return iterable<string, array{string, list<array{float, float}>}>
     */
    public static function unroundedCarts(): iterable
    {
        yield 'two decimals' => ['CHF', [[10.005, 10.01], [19.994, 19.99], [4.5, 4.5]]];
        yield 'no minor unit' => ['JPY', [[1500.4, 1500.0], [299.5, 300.0]]];
        yield 'three decimals' => ['KWD', [[1.2345, 1.235], [0.1, 0.1]]];
    }

    public function testItSendsTheDiscountRoundedToTheCurrency(): void
    {
        $line = $this->lineItem('sku-1', 17.995, LineItem::TYPE_PRODUCT);
        $line->discountIncludingTax = 2.005;
        $context = $this->context();
        $context->lineItems = new LineItemCollection($line);

        $decorated = $this->captureDecoratedContext();

        $this->service->createSession($context);

        $sent = $decorated()->lineItems->first();
        $this->assertNotNull($sent);
        $this->assertSame(18.0, $sent->amountIncludingTax);
        $this->assertSame(2.01, $sent->discountIncludingTax);
    }

    /**
     * Rounding works on copies. The shop's cart is its own, and a shop that reads it after
     * creating the session must find the amounts it set.
     */
    public function testItLeavesTheCallersLineItemsUnrounded(): void
    {
        $line = $this->lineItem('sku-1', 10.005, LineItem::TYPE_PRODUCT);
        $context = $this->context();
        $context->lineItems = new LineItemCollection($line);
        $this->gatewayReturns($this->creation());

        $this->service->createSession($context);

        $this->assertSame(10.005, $line->amountIncludingTax);
        $this->assertSame($line, $context->lineItems->first());
    }

    /**
     * The API identifies every line by its unique ID. A repeated one, such as the ID
     * spreadDiscount() gives all its lines, is sent with a suffix rather than refused.
     */
    public function testItSendsRepeatedLineItemIdsWithASuffix(): void
    {
        $context = $this->context();
        $context->lineItems = new LineItemCollection(
            $this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT),
            $this->lineItem('coupon', -2.0, LineItem::TYPE_DISCOUNT),
            $this->lineItem('coupon', -1.0, LineItem::TYPE_DISCOUNT),
        );

        $decorated = $this->captureDecoratedContext();

        $this->service->createSession($context);

        $sent = array_map(static fn (LineItem $line): string => $line->uniqueId, $decorated()->lineItems->all());
        $this->assertSame(['sku-1', 'coupon', 'coupon-2'], $sent);
        $this->assertSame('coupon', $context->lineItems->all()[2]->uniqueId);
    }

    /**
     * A line without an ID is the shop's mistake, refused before anything exists on the Portal,
     * and reported as the one exception type a shop plugin already catches around this call.
     */
    public function testALineItemWithoutAnIdIsRefusedBeforeAnythingIsCreated(): void
    {
        $unnamed = $this->lineItem('sku-2', 5.0, LineItem::TYPE_PRODUCT);
        $unnamed->uniqueId = ' ';
        $context = $this->context();
        $context->lineItems = new LineItemCollection($this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT), $unnamed);

        $this->gateway->expects($this->never())->method('createSession');
        $this->persistence->expects($this->never())->method('persist');

        try {
            $this->service->createSession($context);
            $this->fail('A line item without a unique ID was accepted.');
        } catch (ExpressCheckoutException $e) {
            $this->assertInstanceOf(MissingUniqueIdException::class, $e->getPrevious());
            $this->assertStringContainsString("Line item 2 ('sku-2') has no unique ID.", $e->getMessage());
        }
    }

    /**
     * A copy made by withHeader() creates the session through a gateway copy carrying the header,
     * and the service it was made from keeps its own gateway.
     */
    public function testAHeaderCopyCreatesTheSessionThroughTheGatewayCopy(): void
    {
        $gatewayCopy = $this->createMock(ExpressCheckoutGatewayInterface::class);
        $gatewayCopy->expects($this->once())
            ->method('createSession')
            ->willReturnCallback(fn (ExpressCheckoutContext $context, SessionUuid $uuid): SessionCreation => $this->creation($uuid));
        $this->gateway->expects($this->once())
            ->method('withHeader')
            ->with('x-checkout-type', 'express')
            ->willReturn($gatewayCopy);
        $this->gateway->expects($this->never())->method('createSession');

        $copy = $this->service->withHeader('x-checkout-type', 'express');
        $copy->createSession($this->context());

        $this->assertNotSame($this->service, $copy);
    }

    /**
     * Every API call of an approval goes through the copy: the read before processing, the
     * processing itself and the read that links the transaction.
     */
    public function testAHeaderCopyProcessesTheApprovalThroughTheGatewayCopy(): void
    {
        $gatewayCopy = $this->createMock(ExpressCheckoutGatewayInterface::class);
        $gatewayCopy->expects($this->exactly(2))
            ->method('readSession')
            ->willReturnOnConsecutiveCalls($this->session(), $this->session(self::TRANSACTION_ID));
        $gatewayCopy->expects($this->once())
            ->method('processSession')
            ->willReturn(new Url(self::REDIRECT_URL));
        $this->gateway->method('withHeader')->willReturn($gatewayCopy);
        $this->gateway->expects($this->never())->method('readSession');
        $this->gateway->expects($this->never())->method('processSession');
        $this->persistence->method('findSessionId')->willReturn(self::SESSION_ID);
        $this->provisioner->method('provision')->willReturn($this->provisioningExpecting('EUR'));

        $this->service->withHeader('x-checkout-type', 'express')
            ->processApproval(SessionUuid::fromString(self::SESSION_UUID));
    }

    public function testItSurfacesAFailureToStoreTheCorrelation(): void
    {
        $this->gatewayReturns($this->creation());
        $this->persistence->method('persist')
            ->willThrowException(new ExpressCheckoutException('Storage unreachable.'));

        $this->expectException(ExpressCheckoutException::class);
        $this->expectExceptionMessage('Storage unreachable.');

        $this->service->createSession($this->context());
    }

    /**
     * A shop plugin catches one exception type from this domain. An unexpected failure that escaped
     * as itself would pass straight through the handler the integration guide tells shops to write.
     */
    public function testItTranslatesAnUnexpectedFailureIntoADomainException(): void
    {
        $this->gateway->method('createSession')
            ->willThrowException(new \RuntimeException('Connection reset by peer.'));

        try {
            $this->service->createSession($this->context());
            $this->fail('Session creation accepted a transport failure.');
        } catch (ExpressCheckoutException $exception) {
            $this->assertStringContainsString('Connection reset by peer.', $exception->getMessage());
            $this->assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
        }
    }

    /**
     * The UUID identifies an unauthenticated route, so it does not belong in a log line —
     * logs are copied into tickets, aggregators and screenshots.
     */
    public function testItKeepsTheSessionUuidOutOfTheLogContext(): void
    {
        $contexts = [];
        $this->logger->method('debug')
            ->willReturnCallback(function (string $message, array $context = []) use (&$contexts): void {
                $contexts[] = $context;
            });
        $this->gatewayReturns($this->creation());

        $this->service->createSession($this->context());

        foreach ($contexts as $context) {
            $this->assertArrayNotHasKey('sessionUuid', $context);
            $this->assertStringNotContainsString('sessionUuid', json_encode($context, JSON_THROW_ON_ERROR));
        }
    }

    // ---------------------------------------------------------------------
    // Resolving an inbound UUID
    // ---------------------------------------------------------------------

    public function testItResolvesAnIssuedUuidToItsSessionId(): void
    {
        $uuid = SessionUuid::generate();
        $this->persistence->method('findSessionId')->with($uuid)->willReturn(self::SESSION_ID);

        $this->assertSame(self::SESSION_ID, $this->service->resolveSessionId($uuid));
    }

    /**
     * The conversion the persistence port leaves to PluginCore. A shop plugin's controller answers
     * this with a 4xx, so the distinct type is what makes that possible.
     */
    public function testItRefusesAUuidThisShopNeverIssued(): void
    {
        $uuid = SessionUuid::generate();
        $this->persistence->method('findSessionId')->willReturn(null);

        try {
            $this->service->resolveSessionId($uuid);
            $this->fail('An unknown session UUID resolved to something.');
        } catch (SessionNotFoundException $exception) {
            $this->assertTrue($exception->sessionUuid->equals($uuid));
        }
    }

    /**
     * A shop plugin catches `ExpressCheckoutException` once, around the whole flow. The 4xx case
     * has to be reachable through that catch as well, or an integration written to the guide would
     * let it escape as an unhandled error — and answer a bot with a 500.
     */
    public function testTheRefusalIsStillADomainExceptionAShopPluginAlreadyCatches(): void
    {
        $this->persistence->method('findSessionId')->willReturn(null);

        $this->expectException(ExpressCheckoutException::class);

        $this->service->resolveSessionId(SessionUuid::generate());
    }

    /**
     * The two failures must not merge. "Never issued" is a 4xx and is expected traffic; "storage
     * unreachable" is a 5xx the Portal should retry. Reporting the second as the first would answer
     * a real outage with a 4xx and lose the retry.
     */
    public function testItDoesNotReportAFailedLookupAsAnUnknownSession(): void
    {
        $this->persistence->method('findSessionId')
            ->willThrowException(new ExpressCheckoutException('Storage unreachable.'));

        try {
            $this->service->resolveSessionId(SessionUuid::generate());
            $this->fail('A failed lookup was accepted.');
        } catch (ExpressCheckoutException $exception) {
            $this->assertNotInstanceOf(SessionNotFoundException::class, $exception);
            $this->assertSame('Storage unreachable.', $exception->getMessage());
        }
    }

    // ---------------------------------------------------------------------
    // Processing an approval
    // ---------------------------------------------------------------------

    /**
     * The sequence, asserted as a sequence.
     *
     * This is the acceptance criterion of the whole service: every step is individually harmless
     * and the order is the only thing standing between a correct checkout and a charge for the
     * wrong amount that reports success at every call. Counting invocations would pass for a flow
     * that reconciled after processing, so the calls are recorded and compared as a list.
     */
    public function testItPerformsTheApprovalStepsInExactlyOneOrder(): void
    {
        $this->recordApprovalCalls();

        $this->approve();

        $this->assertSame([
            'gateway.readSession',
            'provisioner.provision',
            'reconciliation.reconcile',
            'gateway.processSession',
            'gateway.readSession',
            'persistence.linkTransaction',
        ], $this->calls);
    }

    public function testItReturnsTheRedirectTheGatewayGaveAndNothingElse(): void
    {
        $this->recordApprovalCalls();

        $result = $this->approve();

        $this->assertSame(self::REDIRECT_URL, $result->redirectUrl->value);
    }

    /**
     * The second read is the only source for the transaction, so the link has to come from it and
     * not from anything the first read or the process response carried.
     */
    public function testItLinksTheTransactionReportedByTheSecondRead(): void
    {
        $this->recordApprovalCalls();

        $linked = null;
        $this->persistence->method('linkTransaction')
            ->willReturnCallback(function (int $sessionId, int $transactionId) use (&$linked): void {
                $this->calls[] = 'persistence.linkTransaction';
                $linked = [$sessionId, $transactionId];
            });

        $this->approve();

        $this->assertSame([self::SESSION_ID, self::TRANSACTION_ID], $linked);
    }

    /**
     * Provisioning is handed the session the Portal just reported, because the wallet's address is
     * the one thing the order cannot be created without — and it exists nowhere else.
     */
    public function testItProvisionsFromTheSessionItJustRead(): void
    {
        $read = $this->session();
        $this->gateway->method('readSession')->willReturn($read);
        $this->gateway->method('processSession')->willReturn(new Url(self::REDIRECT_URL));

        $provisionedFrom = null;
        $this->provisioner->method('provision')
            ->willReturnCallback(function (ExpressCheckoutSession $session) use (&$provisionedFrom) {
                $provisionedFrom = $session;

                return $this->provisioning();
            });

        $this->approve();

        $this->assertSame($read, $provisionedFrom);
    }

    // ---------------------------------------------------------------------
    // The read before processing cannot be bypassed
    // ---------------------------------------------------------------------

    /**
     * The mandate stated structurally: there is no argument through which a caller could hand in a
     * session it read earlier.
     *
     * A shop plugin that could supply one would supply the read it already performed on arrival —
     * which is exactly the stale snapshot the defence exists to reject. The window the architecture
     * describes is small, and a session read even a moment before an address callback settled
     * carries a delivery cost that is no longer true.
     */
    public function testProcessApprovalAcceptsNoSessionACallerCouldSupplyInstead(): void
    {
        $method = new \ReflectionMethod(ExpressCheckoutService::class, 'processApproval');

        $parameterTypes = array_map(
            static fn (\ReflectionParameter $parameter): string => (string)$parameter->getType(),
            $method->getParameters(),
        );

        $this->assertNotContains(ExpressCheckoutSession::class, $parameterTypes);
        $this->assertSame([SessionUuid::class], $parameterTypes);
    }

    /**
     * The same constraint against future drift. A second entry point taking a session — added later
     * in good faith, to save a call on a path that already read one — would reopen the bypass
     * without changing anything asserted above, so the public surface itself is pinned.
     */
    public function testTheServiceOffersNoOtherWayIntoProcessing(): void
    {
        $surface = array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            (new \ReflectionClass(ExpressCheckoutService::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );

        sort($surface);

        $this->assertSame([
            '__construct',
            'createSession',
            'processApproval',
            'resolveSessionId',
            'withHeader',
        ], $surface);
    }

    /**
     * The browser returns with nothing but a UUID. PluginCore resolves it, so a shop plugin cannot
     * process a session the UUID was not issued for; an unknown one never reaches the Portal.
     */
    public function testAnUnknownReturningUuidIsRefusedBeforeAnythingHappens(): void
    {
        $this->persistence->method('findSessionId')->willReturn(null);
        $this->gateway->expects($this->never())->method($this->anything());
        $this->provisioner->expects($this->never())->method('provision');
        $this->logger->expects($this->never())->method('error');

        $this->expectException(SessionNotFoundException::class);

        $this->service->processApproval(SessionUuid::fromString(self::SESSION_UUID));
    }

    public function testItProcessesTheSessionTheReturningUuidResolvesTo(): void
    {
        $this->persistence->expects($this->once())
            ->method('findSessionId')
            ->with($this->callback(static fn (SessionUuid $uuid): bool => $uuid->value === self::SESSION_UUID))
            ->willReturn(self::SESSION_ID);
        $this->resolvesTheUuid = true;
        $this->recordApprovalCalls();

        $this->approve();

        $this->assertSame('gateway.readSession', $this->calls[0]);
    }

    /**
     * The read is first, and nothing the shop plugin does can move it. Provisioning runs against
     * the session, so a flow that provisioned first would have nothing to provision from.
     */
    public function testItReadsTheSessionBeforeAnythingElseHappens(): void
    {
        $this->recordApprovalCalls(
            provisionThrows: new ExpressCheckoutException('Stock disappeared.'),
        );

        try {
            $this->approve();
            $this->fail('Provisioning failed without aborting the approval.');
        } catch (ExpressCheckoutException) {
            $this->assertSame(['gateway.readSession', 'provisioner.provision'], $this->calls);
        }
    }

    /**
     * No read, no processing. A gateway that cannot report the session leaves the flow with nothing
     * to reconcile against, and processing blind is the precise failure the read exists to prevent.
     */
    public function testItProcessesNothingWhenTheSessionCannotBeRead(): void
    {
        $this->gateway->method('readSession')
            ->willThrowException(new ExpressCheckoutException('No read operation exists yet.'));

        $this->gateway->expects($this->never())->method('processSession');
        $this->provisioner->expects($this->never())->method('provision');

        $this->expectException(ExpressCheckoutException::class);

        $this->approve();
    }

    /**
     * Each approval reads for itself. A session cached between calls would be a stale snapshot by
     * any other name, and the second customer through would be reconciled against the first one's
     * delivery cost.
     */
    public function testItReadsAgainForEveryApprovalRatherThanReusingASnapshot(): void
    {
        $this->recordApprovalCalls();

        $this->approve();
        $this->approve();

        $reads = array_filter($this->calls, static fn (string $call): bool => $call === 'gateway.readSession');

        $this->assertCount(4, $reads);
    }

    // ---------------------------------------------------------------------
    // Reconciliation sits between provisioning and dispatch
    // ---------------------------------------------------------------------

    /**
     * The defence cannot be swapped out at the wiring stage.
     *
     * The dependency is typed as the concrete, final {@see ReconciliationService} rather than an
     * interface, so there is no stub to inject in its place. An interface here would make the
     * comparison a thing a shop plugin configures, and a comparison a shop plugin can configure is
     * one a shop plugin can configure away — silently, since skipping it still returns success at
     * every call.
     */
    public function testTheReconciliationItRunsCannotBeSubstituted(): void
    {
        $constructor = (new \ReflectionClass(ExpressCheckoutService::class))->getConstructor();

        $this->assertNotNull($constructor);

        $parameterTypes = array_map(
            static fn (\ReflectionParameter $parameter): string => (string)$parameter->getType(),
            $constructor->getParameters(),
        );

        $this->assertSame([
            ExpressCheckoutGatewayInterface::class,
            ReconciliationService::class,
            SessionPersistenceInterface::class,
            OrderProvisioningProviderInterface::class,
            LoggerInterface::class,
        ], $parameterTypes);
        $this->assertTrue((new \ReflectionClass(ReconciliationService::class))->isFinal());
    }

    /**
     * And it cannot be defeated at the call either. The expectation is whatever provisioning
     * returned, so a caller cannot hand in a lenient one — there is no parameter for it.
     *
     * This is why {@see ProvisioningResult} carries the expectation rather than the service taking
     * it: the object that creates the order is the object that states what the order should cost,
     * and the two cannot drift apart between the two calls.
     */
    public function testProcessApprovalAcceptsNoExpectationACallerCouldSoften(): void
    {
        $method = new \ReflectionMethod(ExpressCheckoutService::class, 'processApproval');

        $parameterTypes = array_map(
            static fn (\ReflectionParameter $parameter): string => (string)$parameter->getType(),
            $method->getParameters(),
        );

        $this->assertNotContains(ExpectedContext::class, $parameterTypes);
    }

    /**
     * The expectation provisioning returned is the one actually compared — asserted by making it
     * disagree and watching the real comparison refuse. A flow that accepted it and reconciled
     * against something else would pass every structural test above.
     */
    public function testItReconcilesTheExpectationProvisioningReturned(): void
    {
        $this->recordApprovalCalls($this->provisioningExpecting('CHF'));

        try {
            $this->approve();
            $this->fail('An expectation in the wrong currency was accepted.');
        } catch (ReconciliationFailedException $exception) {
            $this->assertSame('currency', $exception->check);
        }
    }

    /**
     * Not before provisioning: there is nothing to compare against until the shop plugin has
     * rebuilt what it expects the order to cost for the wallet's address.
     */
    public function testItReconcilesOnlyOnceTheOrderExists(): void
    {
        $this->recordApprovalCalls(
            provisionThrows: new ExpressCheckoutException('Stock disappeared.'),
        );

        $this->reconciliationLogger->expects($this->never())->method('debug');

        $this->expectException(ExpressCheckoutException::class);

        $this->approve();
    }

    /**
     * And never after dispatch, which is the half that matters. Reconciling a charge that already
     * happened reports a problem nobody can act on: the money has moved, and the comparison the
     * architecture put here to prevent that has become a log line about it.
     */
    public function testAMismatchAbortsBeforeAnythingIsCharged(): void
    {
        $this->recordApprovalCalls($this->provisioningExpecting('CHF'));

        try {
            $this->approve();
            $this->fail('A mismatched approval was dispatched for processing.');
        } catch (ReconciliationFailedException) {
            $this->assertSame(['gateway.readSession', 'provisioner.provision'], $this->calls);
            $this->assertNotContains('gateway.processSession', $this->calls);
        }
    }

    // ---------------------------------------------------------------------
    // Every abort path fails toward "no charge"
    // ---------------------------------------------------------------------

    /**
     * The blanket rule, enumerated rather than sampled.
     *
     * Each step before dispatch can fail, and none of them may leave a charge behind. Enumerating
     * them is the point: the individual cases are covered above for their own reasons, but "no charge" is a
     * claim about *all* of them, and a step added later that aborted after dispatching would
     * satisfy every other test in this file.
     *
     * @param string $step Where it goes wrong.
     * @param \Throwable|null $failure What goes wrong, or null where the real comparison supplies
     *        the refusal itself.
     */
    #[DataProvider('abortPathProvider')]
    public function testNoAbortPathLeavesTheSessionCharged(string $step, ?\Throwable $failure): void
    {
        $this->recordApprovalCalls(
            provisioning: $step === 'reconcile' ? $this->provisioningExpecting('CHF') : null,
            provisionThrows: $step === 'provision' ? $failure : null,
            readThrows: $step === 'read' ? $failure : null,
        );

        try {
            $this->approve();
            $this->fail("A failure at the {$step} step did not abort the approval.");
        } catch (ExpressCheckoutException) {
            $this->assertNotContains('gateway.processSession', $this->calls);
            $this->assertNotContains('persistence.linkTransaction', $this->calls);
        }
    }

    /**
     * @return array<string, array{string, \Throwable|null}>
     */
    public static function abortPathProvider(): array
    {
        return [
            'the session cannot be read' => ['read', new ExpressCheckoutException('Unreadable.')],
            'the read fails unexpectedly' => ['read', new \RuntimeException('Connection reset.')],
            'the order cannot be provisioned' => ['provision', new ExpressCheckoutException('Stock gone.')],
            'provisioning fails unexpectedly' => ['provision', new \LogicException('Cart in a bad state.')],
            'the expectation does not match' => ['reconcile', null],
        ];
    }

    /**
     * A rejected dispatch is the one failure that happened *at* the line, so nothing is linked and
     * nothing is read back — but note what this test does not assert: that nothing was charged. A
     * refusal here may be definitive or ambiguous, and the service deliberately does not guess
     * which. The shop plugin leaves the order pending and lets the webhook decide.
     */
    public function testARejectedDispatchLinksNothing(): void
    {
        $this->recordApprovalCalls(
            processThrows: new ExpressCheckoutException('Session expired.'),
        );

        $this->persistence->expects($this->never())->method('linkTransaction');

        try {
            $this->approve();
            $this->fail('A rejected dispatch was treated as a completed approval.');
        } catch (ExpressCheckoutException) {
            $this->assertSame([
                'gateway.readSession',
                'provisioner.provision',
                'reconciliation.reconcile',
                'gateway.processSession',
            ], $this->calls);
        }
    }

    /**
     * The other half of "never auto-charge": no other entry point can get there either. Creating a
     * session and resolving a UUID are the calls a shop plugin makes before approval, and a flow
     * that charged from either would charge a customer who has not approved anything.
     */
    public function testNothingButProcessingAnApprovalEverCharges(): void
    {
        $this->gateway->expects($this->never())->method('processSession');
        $this->gatewayReturns($this->creation());
        $this->gateway->method('readSession')->willReturn($this->session());
        $this->persistence->method('findSessionId')->willReturn(self::SESSION_ID);

        $this->service->createSession($this->context());
        $this->service->resolveSessionId(SessionUuid::generate());
    }

    // ---------------------------------------------------------------------
    // The merchant reference is the shop's, unmodified
    // ---------------------------------------------------------------------

    /**
     * Exactly what provisioning returned reaches the Portal.
     *
     * The transaction carries this value onward, and the transaction webhook has nothing else the
     * shop can resolve an order by. A prefix added for tidiness, or a trim applied defensively,
     * produces a transaction whose reference matches no order — and the mismatch surfaces only
     * later, when the webhook arrives and the lookup comes back empty.
     */
    public function testItSendsTheMerchantReferenceProvisioningReturned(): void
    {
        $this->recordApprovalCalls();

        $this->approve();

        $this->assertSame(self::MERCHANT_REFERENCE, $this->sentMerchantReference);
    }

    /**
     * Including a reference that looks like it wants normalizing. Shops derive these from their own
     * order numbering, which is theirs to shape — slashes, spaces and leading zeros included.
     */
    /**
     * The result pages come from provisioning, the moment the order exists, and reach the
     * processing call as the two separate URLs the shop stated.
     */
    public function testItSendsTheSuccessAndFailureUrlsProvisioningReturned(): void
    {
        $this->recordApprovalCalls();

        $this->approve();

        $this->assertSame([self::SUCCESS_URL, self::FAILURE_URL], $this->sentResultUrls);
    }

    public function testItSendsAnAwkwardMerchantReferenceUntouched(): void
    {
        $awkward = ' order/0042#b ';
        $this->recordApprovalCalls($this->provisioning($awkward));

        $this->approve();

        $this->assertSame($awkward, $this->sentMerchantReference);
    }

    /**
     * The one thing PluginCore does check. A blank reference produces a transaction nothing can be
     * matched back to, and the value object refuses it at the point the shop plugin builds it
     * rather than letting it travel to the API and fail silently much later.
     */
    public function testABlankMerchantReferenceCannotBeProvisionedAtAll(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ProvisioningResult(
            '   ',
            $this->provisioning()->expectedContext,
            new Url(self::SUCCESS_URL),
            new Url(self::FAILURE_URL),
        );
    }

    // ---------------------------------------------------------------------
    // After the charge, nothing may abort the checkout
    // ---------------------------------------------------------------------

    /**
     * The transaction may not be visible on the session yet. That is a slow path, not a fault, and
     * the correlation heals when the webhook arrives carrying the merchant reference — so the
     * customer is redirected either way.
     */
    public function testItStillRedirectsWhenTheProcessedSessionReportsNoTransaction(): void
    {
        $this->recordApprovalCalls(transactionId: null);

        $this->persistence->expects($this->never())->method('linkTransaction');

        $result = $this->approve();

        $this->assertSame(self::REDIRECT_URL, $result->redirectUrl->value);
    }

    /**
     * The link is a convenience for support, not the mechanism the order depends on. Throwing here
     * would strand a customer who has already been charged behind an error page, and leave the shop
     * with a paid order it never redirected anyone to.
     */
    public function testItStillRedirectsWhenTheTransactionLinkCannotBeStored(): void
    {
        $this->recordApprovalCalls(
            linkThrows: new ExpressCheckoutException('Storage unreachable.'),
        );

        $result = $this->approve();

        $this->assertSame(self::REDIRECT_URL, $result->redirectUrl->value);
    }

    /**
     * Same for the read that was supposed to supply the transaction. The charge has happened; the
     * only question left is where to send the browser, and that answer is already in hand.
     */
    public function testItStillRedirectsWhenTheSecondReadFails(): void
    {
        $this->recordApprovalCalls(
            secondReadThrows: new ExpressCheckoutException('Unreadable.'),
        );

        $this->persistence->expects($this->never())->method('linkTransaction');

        $result = $this->approve();

        $this->assertSame(self::REDIRECT_URL, $result->redirectUrl->value);
    }

    /**
     * And it is reported rather than swallowed, because an operator chasing an unlinked order needs
     * to know the link was attempted and failed.
     */
    public function testAFailedLinkIsReportedAsAWarning(): void
    {
        $warnings = [];
        $this->logger->method('warning')
            ->willReturnCallback(function (string $message) use (&$warnings): void {
                $warnings[] = $message;
            });

        $this->recordApprovalCalls(
            linkThrows: new ExpressCheckoutException('Storage unreachable.'),
        );

        $this->approve();

        $this->assertNotEmpty($warnings);
    }

    // ---------------------------------------------------------------------
    // Generation cannot be delegated to the shop plugin
    // ---------------------------------------------------------------------

    /**
     * The mandate stated structurally: there is no argument with which to supply a UUID.
     *
     * A shop plugin that could pass one would eventually pass its order ID, because that is the
     * value it already has — and order IDs are sequential. The shipping callback carries no
     * signature and no HMAC, so an enumerable UUID removes the only protection it has, while every
     * signature still type-checks and every call still returns success.
     */
    public function testCreateSessionAcceptsNoSessionUuidAShopPluginCouldSupply(): void
    {
        $method = new \ReflectionMethod(ExpressCheckoutService::class, 'createSession');

        $parameterTypes = array_map(
            static fn (\ReflectionParameter $parameter): string => (string)$parameter->getType(),
            $method->getParameters(),
        );

        $this->assertSame([ExpressCheckoutContext::class], $parameterTypes);
    }

    /**
     * The same constraint on the way in. The context is the one object a shop plugin fills itself,
     * so a field here would be a second route to the same mistake — one that no signature would
     * reveal.
     */
    public function testTheContextCarriesNoFieldAShopPluginCouldSmuggleAUuidIn(): void
    {
        $properties = (new \ReflectionClass(ExpressCheckoutContext::class))->getProperties();

        foreach ($properties as $property) {
            $this->assertNotSame(SessionUuid::class, (string)$property->getType());
            $this->assertStringNotContainsStringIgnoringCase('uuid', $property->getName());
        }
    }

    /**
     * And the value object itself closes the last door: even a shop plugin determined to supply one
     * has nothing to construct it with. {@see SessionUuid::generate()} draws from a CSPRNG and
     * {@see SessionUuid::fromString()} only rebuilds a UUID that already exists.
     */
    public function testASessionUuidCannotBeConstructedOutsideItsOwnFactories(): void
    {
        $constructor = (new \ReflectionClass(SessionUuid::class))->getConstructor();

        $this->assertNotNull($constructor);
        $this->assertTrue($constructor->isPrivate());
    }

    /**
     * The last way out, closed. Without `final` a shop plugin could extend the service, override
     * minting with a method returning a UUID derived from the order, and hand that subclass in
     * where the real service is expected.
     */
    public function testTheServiceCannotBeSubclassedToOverrideGeneration(): void
    {
        $this->assertTrue((new \ReflectionClass(ExpressCheckoutService::class))->isFinal());
    }

    /**
     * `final` is only half of it: a seam a shop plugin could reach is a seam, and the point of
     * asserting this is that adding a `protected` helper later would quietly re-open the one above.
     */
    public function testTheServiceExposesNoProtectedSeamAtAll(): void
    {
        $seams = array_map(
            static fn (\ReflectionMethod $method): string => $method->getName(),
            (new \ReflectionClass(ExpressCheckoutService::class))->getMethods(\ReflectionMethod::IS_PROTECTED),
        );

        // initializeLogger() comes from DomainLoggerTrait and every service in PluginCore has it.
        $this->assertSame(['initializeLogger'], $seams);
    }

    /**
     * Freshness, from the outside. Two sessions built from one context must not agree: a UUID
     * derived from anything the shop plugin supplied would, and that is exactly the enumerable
     * case.
     */
    public function testEachSessionGetsItsOwnUuidEvenFromTheSameContext(): void
    {
        $context = $this->context();
        $minted = $this->captureMintedUuids();

        $this->service->createSession($context);
        $this->service->createSession($context);

        $this->assertCount(2, $minted());
        $this->assertNotSame($minted()[0]->value, $minted()[1]->value);
    }

    /**
     * And freshness in the right shape. A sequence, a timestamp or a `uniqid()` would all satisfy
     * the test above while remaining guessable; only the version and variant nibbles distinguish a
     * random UUID from a value that merely looks like one.
     */
    public function testTheMintedUuidIsARandomVersionFourUuid(): void
    {
        $minted = $this->captureMintedUuids();

        $this->service->createSession($this->context());

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $minted()[0]->value,
        );
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Processes the approval the way the redirect route does: with the UUID the browser returned
     * with, which persistence resolves to {@see self::SESSION_ID}.
     */
    private function approve(): ProcessResult
    {
        if (!$this->resolvesTheUuid) {
            $this->persistence->method('findSessionId')->willReturn(self::SESSION_ID);
            $this->resolvesTheUuid = true;
        }

        return $this->service->processApproval(SessionUuid::fromString(self::SESSION_UUID));
    }

    private function context(): ExpressCheckoutContext
    {
        $context = new ExpressCheckoutContext();
        $context->spaceId = self::SPACE_ID;
        $context->currencyCode = new CurrencyCode('EUR');
        $context->merchantRedirectBaseUrl = new Url(self::REDIRECT_BASE);
        $context->shippingCallbackBaseUrl = new Url(self::CALLBACK_BASE);

        return $context;
    }

    /**
     * An approved session as the Portal would report it: the wallet's chosen option, and an
     * amount that includes the delivery line selecting it added.
     *
     * @param int|null $transactionId The transaction the session has produced, if any. Null is the
     *        pre-processing shape, which is what the first read of an approval sees.
     */
    private function session(?int $transactionId = null, State $state = State::APPROVED): ExpressCheckoutSession
    {
        return new ExpressCheckoutSession(
            self::SESSION_ID,
            self::SPACE_ID,
            $state,
            new CurrencyCode('EUR'),
            20.0 + self::SHIPPING_COST,
            new ShippingOptionCollection(
                new ShippingOption('standard', 'Standard', self::SHIPPING_COST, new CurrencyCode('EUR'), selected: true),
            ),
            transactionId: $transactionId,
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

    private function creation(?SessionUuid $sessionUuid = null): SessionCreation
    {
        return new SessionCreation(
            self::SESSION_ID,
            $sessionUuid ?? SessionUuid::generate(),
            new SessionToken('widget-token'),
        );
    }

    private function gatewayReturns(SessionCreation $creation): void
    {
        $this->gateway->method('createSession')->willReturn($creation);
    }

    /**
     * Captures the context the gateway was handed, and returns a reader for it.
     *
     * The decorated URLs can only be inspected from inside the gateway call, and the UUID they
     * carry is only known from the return value, so the two have to be read in that order.
     *
     * @return callable(): ExpressCheckoutContext
     */
    private function captureDecoratedContext(): callable
    {
        $captured = null;
        $this->gateway->method('createSession')
            ->willReturnCallback(function (ExpressCheckoutContext $context, SessionUuid $uuid) use (&$captured) {
                $captured = $context;

                return $this->creation($uuid);
            });

        return function () use (&$captured): ExpressCheckoutContext {
            $this->assertInstanceOf(ExpressCheckoutContext::class, $captured);

            return $captured;
        };
    }

    /**
     * Captures every UUID the service minted, and returns a reader for them.
     *
     * Read through the gateway rather than the return value, because that is the value the
     * decorated URLs and the stored correlation were built from.
     *
     * @return callable(): list<SessionUuid>
     */
    private function captureMintedUuids(): callable
    {
        $minted = [];
        $this->gateway->method('createSession')
            ->willReturnCallback(function (ExpressCheckoutContext $context, SessionUuid $uuid) use (&$minted) {
                $minted[] = $uuid;

                return $this->creation($uuid);
            });

        return static function () use (&$minted): array {
            return $minted;
        };
    }

    /**
     * The expectation a correct shop plugin rebuilds: a line for the option chosen in the wallet,
     * and a total that accounts for it. Reconciliation runs for real against {@see session()}, so
     * this has to agree with it.
     */
    private function provisioning(string $merchantReference = self::MERCHANT_REFERENCE): ProvisioningResult
    {
        return new ProvisioningResult(
            $merchantReference,
            new ExpectedContext(
                new CurrencyCode('EUR'),
                new LineItemCollection(
                    $this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT),
                    $this->lineItem('shipping', self::SHIPPING_COST, LineItem::TYPE_SHIPPING),
                ),
                20.0 + self::SHIPPING_COST,
                'standard',
            ),
            new Url(self::SUCCESS_URL),
            new Url(self::FAILURE_URL),
        );
    }

    /**
     * The same provisioning result, but stating a currency the session is not denominated in — the
     * simplest expectation the real comparison refuses, and the first check in its fixed order.
     */
    private function provisioningExpecting(string $currencyCode): ProvisioningResult
    {
        return new ProvisioningResult(
            self::MERCHANT_REFERENCE,
            new ExpectedContext(
                new CurrencyCode($currencyCode),
                new LineItemCollection(
                    $this->lineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT),
                    $this->lineItem('shipping', self::SHIPPING_COST, LineItem::TYPE_SHIPPING),
                ),
                20.0 + self::SHIPPING_COST,
                'standard',
            ),
            new Url(self::SUCCESS_URL),
            new Url(self::FAILURE_URL),
        );
    }

    /**
     * Wires the happy path of an approval and records every port call in order.
     *
     * The two reads are deliberately different objects: the first is the pre-processing shape with
     * no transaction, the second is what the session looks like once one exists. A single fixture
     * for both would hide a flow that read the transaction before processing could have minted it.
     */
    private function recordApprovalCalls(
        ?ProvisioningResult $provisioning = null,
        ?\Throwable $provisionThrows = null,
        ?\Throwable $processThrows = null,
        ?\Throwable $readThrows = null,
        ?\Throwable $secondReadThrows = null,
        ?\Throwable $linkThrows = null,
        ?int $transactionId = self::TRANSACTION_ID,
    ): void {
        $reads = 0;
        $this->gateway->method('readSession')
            ->willReturnCallback(
                function () use (&$reads, $readThrows, $secondReadThrows, $transactionId): ExpressCheckoutSession {
                    $this->calls[] = 'gateway.readSession';
                    ++$reads;

                    if ($readThrows !== null) {
                        throw $readThrows;
                    }

                    if ($reads === 1) {
                        return $this->session();
                    }

                    if ($secondReadThrows !== null) {
                        throw $secondReadThrows;
                    }

                    return $this->session($transactionId, State::AUTHORIZED);
                },
            );

        $this->provisioner->method('provision')
            ->willReturnCallback(function () use ($provisioning, $provisionThrows): ProvisioningResult {
                $this->calls[] = 'provisioner.provision';

                if ($provisionThrows !== null) {
                    throw $provisionThrows;
                }

                return $provisioning ?? $this->provisioning();
            });

        $this->reconciliationLogger->method('debug')
            ->willReturnCallback(function (): void {
                $this->calls[] = 'reconciliation.reconcile';
            });

        $this->gateway->method('processSession')
            ->willReturnCallback(function (
                int $sessionId,
                string $merchantReference,
                Url $successUrl,
                Url $failureUrl,
            ) use ($processThrows): Url {
                $this->calls[] = 'gateway.processSession';
                $this->sentMerchantReference = $merchantReference;
                $this->sentResultUrls = [$successUrl->value, $failureUrl->value];

                if ($processThrows !== null) {
                    throw $processThrows;
                }

                return new Url(self::REDIRECT_URL);
            });

        $this->persistence->method('linkTransaction')
            ->willReturnCallback(function () use ($linkThrows): void {
                $this->calls[] = 'persistence.linkTransaction';

                if ($linkThrows !== null) {
                    throw $linkThrows;
                }
            });
    }

    private function recordCalls(): void
    {
        $this->gateway->method('createSession')
            ->willReturnCallback(function (ExpressCheckoutContext $context, SessionUuid $uuid) {
                $this->calls[] = 'gateway.createSession';

                return $this->creation($uuid);
            });

        $this->persistence->method('persist')
            ->willReturnCallback(function (): void {
                $this->calls[] = 'persistence.persist';
            });
    }
}
