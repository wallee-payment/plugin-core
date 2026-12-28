<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\ExpressCheckout;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\InvalidShippingCallbackException;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Shipping\ErrorCode;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionsProviderInterface;
use Wallee\PluginCore\Shipping\ShippingOptionsRequest;
use Wallee\PluginCore\Shipping\ShippingOptionsResult;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutGatewayInterface;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutService;
use Wallee\PluginCore\ExpressCheckout\OrderProvisioningProviderInterface;
use Wallee\PluginCore\ExpressCheckout\ReconciliationService;
use Wallee\PluginCore\ExpressCheckout\SessionPersistenceInterface;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\ExpressCheckout\ShippingCallbackHandler;
use Wallee\PluginCore\Http\Request;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Shipping\Exception\ShippingException;
use Wallee\PluginCore\Tax\Tax;

class ShippingCallbackHandlerTest extends TestCase
{
    private const SESSION_ID = 4242;
    private const REQUEST_ID = 'req-7f3a';

    private MockObject|SessionPersistenceInterface $persistence;
    private MockObject|ShippingOptionsProviderInterface $provider;
    private MockObject|LoggerInterface $logger;
    private MockObject|LoggerInterface $serviceLogger;
    private ShippingCallbackHandler $handler;
    private SessionUuid $uuid;

    /**
     * Every call the handler makes to a port, in the order it made it.
     *
     * The ordering is the protection: a handler that asked the provider and then checked the UUID
     * would still make both calls. Counting them cannot tell the two apart; this can.
     *
     * @var list<string>
     */
    private array $calls = [];

    /**
     * Body overrides an outcome arrangement may set before the call.
     *
     * @var array<string, mixed>
     */
    public array $body = [];

    protected function setUp(): void
    {
        $this->persistence = $this->createMock(SessionPersistenceInterface::class);
        $this->provider = $this->createMock(ShippingOptionsProviderInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->serviceLogger = $this->createMock(LoggerInterface::class);
        $this->uuid = SessionUuid::generate();
        $this->calls = [];
        $this->body = [];

        // The real service resolves the UUID: that conversion is shared with the redirect route,
        // and the handler is tested as the shop plugin would run it. Nothing on the callback path
        // reaches the gateway, which a mock that is never configured will prove by failing if it
        // does.
        $gateway = $this->createMock(ExpressCheckoutGatewayInterface::class);
        $gateway->expects($this->never())->method($this->anything());

        $this->handler = new ShippingCallbackHandler(
            new ExpressCheckoutService(
                $gateway,
                new ReconciliationService($this->createMock(LoggerInterface::class)),
                $this->persistence,
                $this->createMock(OrderProvisioningProviderInterface::class),
                $this->serviceLogger,
            ),
            $this->provider,
            $this->logger,
        );
    }

    // ---------------------------------------------------------------------
    // Resolving the session
    // ---------------------------------------------------------------------

    public function testItResolvesTheUuidBeforeAnyShippingLogicRuns(): void
    {
        $this->persistenceKnowsTheUuid();
        $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request());

        $this->assertSame(['findSessionId', 'provide'], $this->calls);
    }

    public function testAnUnknownUuidIsRefusedBeforeTheProviderIsAsked(): void
    {
        $this->persistence->method('findSessionId')->willReturn(null);
        $this->provider->expects($this->never())->method('provide');

        try {
            $this->handler->handle($this->uuid, $this->request());
            $this->fail('An unknown session UUID was answered.');
        } catch (SessionNotFoundException $exception) {
            $this->assertTrue($exception->sessionUuid->equals($this->uuid));
        }
    }

    /**
     * A shop plugin catches `ExpressCheckoutException` once, around the whole route. The 4xx case
     * must be reachable through that catch, or an integration written to the guide answers a bot
     * with a 500.
     */
    public function testTheRefusalIsStillADomainExceptionAShopPluginAlreadyCatches(): void
    {
        $this->persistence->method('findSessionId')->willReturn(null);

        $this->expectException(ExpressCheckoutException::class);

        $this->handler->handle($this->uuid, $this->request());
    }

    /**
     * Unrecognised traffic on a public route is the expected shape of that route, and the service
     * already reports it at warning level. A second line at error level would page someone for bots.
     */
    public function testAnUnknownUuidIsNotLoggedAsAnError(): void
    {
        $this->persistence->method('findSessionId')->willReturn(null);
        $this->logger->expects($this->never())->method('error');

        $this->expectException(SessionNotFoundException::class);

        $this->handler->handle($this->uuid, $this->request());
    }

    /**
     * "Never issued" and "storage unreachable" must not merge: the first is a 4xx, the second a
     * 5xx the Wallee Portal should retry.
     */
    public function testAFailedLookupIsNotReportedAsAnUnknownSession(): void
    {
        $this->persistence->method('findSessionId')->willThrowException(new \RuntimeException('Storage unreachable.'));
        $this->provider->expects($this->never())->method('provide');

        try {
            $this->handler->handle($this->uuid, $this->request());
            $this->fail('A failed lookup was answered.');
        } catch (ExpressCheckoutException $exception) {
            $this->assertNotInstanceOf(SessionNotFoundException::class, $exception);
            $this->assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
        }
    }

    // ---------------------------------------------------------------------
    // The body's session ID
    // ---------------------------------------------------------------------

    public function testABodyWithoutASessionIdIsAnsweredOnTheResolvedOne(): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request(['countryCode' => 'DE']));

        $this->assertSame($this->uuid->value, $received()->checkoutReference);
    }

    #[DataProvider('agreeingSessionIds')]
    public function testABodySessionIdThatAgreesIsAccepted(int|string $declared): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request(['expressCheckoutId' => $declared]));

        $this->assertSame($this->uuid->value, $received()->checkoutReference);
    }

    /**
     * @return iterable<string, array{int|string}>
     */
    public static function agreeingSessionIds(): iterable
    {
        yield 'as an integer' => [self::SESSION_ID];
        yield 'as a decimal string' => [(string)self::SESSION_ID];
    }

    /**
     * The UUID is the credential; the body is a cross-check. A body naming another session is
     * either misrouted or tampered with, and quoting for it would answer a request the UUID never
     * authorised. It is a bad request, not an unknown session: the UUID *was* recognised.
     */
    #[DataProvider('disagreeingSessionIds')]
    public function testABodyNamingAnotherSessionIsRefusedBeforeTheProviderIsAsked(mixed $declared): void
    {
        $this->persistenceKnowsTheUuid();
        $this->provider->expects($this->never())->method('provide');

        try {
            $this->handler->handle($this->uuid, $this->request(['expressCheckoutId' => $declared]));
            $this->fail('A body naming another session was answered.');
        } catch (InvalidShippingCallbackException $exception) {
            $this->assertStringContainsString((string)self::SESSION_ID, $exception->getMessage());
        }
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function disagreeingSessionIds(): iterable
    {
        yield 'another integer' => [self::SESSION_ID + 1];
        yield 'another decimal string' => [(string)(self::SESSION_ID + 1)];
        yield 'a float that would truncate to the right one' => [self::SESSION_ID + 0.5];
        yield 'a padded string that would cast to the right one' => [' ' . self::SESSION_ID];
        yield 'a signed string that would cast to the right one' => ['+' . self::SESSION_ID];
        yield 'an array' => [[self::SESSION_ID]];
    }

    // ---------------------------------------------------------------------
    // Translating the body
    // ---------------------------------------------------------------------

    public function testItHandsTheProviderTheUuidAsTheCheckoutReference(): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request());

        $this->assertSame($this->uuid->value, $received()->checkoutReference);
    }

    public function testItHandsTheProviderTheCurrencyAndTheLanguage(): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request(['currency' => 'CHF', 'language' => 'fr']));

        $this->assertSame('CHF', $received()->currencyCode->value);
        $this->assertSame('fr', $received()->language);
    }

    public function testAMissingLanguageReachesTheProviderAsNull(): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request(['language' => null]));

        $this->assertNull($received()->language);
    }

    public function testItMapsEveryDocumentedAddressFieldOntoTheDomainAddress(): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request([
            'countryCode' => 'US',
            'postalCode' => '94103',
            'city' => 'San Francisco',
            'street' => '1 Market St',
            'state' => 'US-CA',
        ]));

        $address = $received()->shippingAddress;
        $this->assertNotNull($address);
        $this->assertSame('US', $address->country);
        $this->assertSame('94103', $address->postcode);
        $this->assertSame('San Francisco', $address->city);
        $this->assertSame('1 Market St', $address->street);
        $this->assertSame('US-CA', $address->postalState);
        $this->assertNull($received()->billingAddress);
    }

    /**
     * Wallets withhold street and name until payment is approved. A country alone is the normal
     * case, and it must arrive as an address with a country, not as no address.
     */
    public function testAPartialAddressIsStillAnAddress(): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request(['countryCode' => 'CH']));

        $address = $received()->shippingAddress;
        $this->assertNotNull($address);
        $this->assertSame('CH', $address->country);
        $this->assertNull($address->postcode);
        $this->assertNull($address->city);
        $this->assertNull($address->street);
    }

    /**
     * Nothing can be quoted without a country or a currency, and the documentation marks both as
     * always sent. A request without them is malformed: a 4xx, and the provider is never asked.
     */
    #[DataProvider('requiredFields')]
    public function testABodyWithoutARequiredFieldIsRefusedBeforeTheProviderIsAsked(string $field): void
    {
        $this->persistenceKnowsTheUuid();
        $this->provider->expects($this->never())->method('provide');
        $this->logger->expects($this->never())->method('error');

        $this->expectException(InvalidShippingCallbackException::class);

        $this->handler->handle($this->uuid, $this->request([$field => null]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function requiredFields(): iterable
    {
        yield 'country' => ['countryCode'];
        yield 'currency' => ['currency'];
    }

    /**
     * A currency that is not an ISO 4217 code cannot be quoted in either. It is refused as a
     * malformed request, a 4xx, and the provider is never asked.
     */
    #[DataProvider('invalidCurrencies')]
    public function testACurrencyThatIsNotACodeIsRefusedBeforeTheProviderIsAsked(string $currency): void
    {
        $this->persistenceKnowsTheUuid();
        $this->provider->expects($this->never())->method('provide');
        $this->logger->expects($this->never())->method('error');

        $this->expectException(InvalidShippingCallbackException::class);

        $this->handler->handle($this->uuid, $this->request(['currency' => $currency]));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCurrencies(): iterable
    {
        yield 'too short' => ['EU'];
        yield 'digits' => ['978'];
        yield 'a symbol' => ['€'];
    }

    /**
     * An unknown UUID is checked first: a request that is both malformed and unknown is unknown.
     */
    public function testAnUnknownUuidIsReportedBeforeAMissingField(): void
    {
        $this->persistence->method('findSessionId')->willReturn(null);

        $this->expectException(SessionNotFoundException::class);

        $this->handler->handle($this->uuid, $this->request(['countryCode' => null]));
    }

    #[DataProvider('valuesThatAreNotAddressFields')]
    public function testAValueThatIsNotAStringIsTreatedAsNotSent(mixed $value): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request(['countryCode' => 'DE', 'city' => $value]));

        $this->assertNull($received()->shippingAddress?->city);
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function valuesThatAreNotAddressFields(): iterable
    {
        yield 'blank' => [''];
        yield 'whitespace' => ["  \t "];
        yield 'an array' => [['Berlin']];
        yield 'an object' => [(object)['name' => 'Berlin']];
    }

    public function testItSanitizesTheAddressBeforeTheProviderSeesIt(): void
    {
        $this->persistenceKnowsTheUuid();
        $received = $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request([
            'countryCode' => 'DE',
            'street' => "Unter den Linden 1\r\nHinterhaus",
            'city' => '  Berlin  ',
        ]));

        $address = $received()->shippingAddress;
        $this->assertNotNull($address);
        $this->assertStringNotContainsString("\n", (string)$address->street);
        $this->assertStringNotContainsString("\r", (string)$address->street);
        $this->assertSame('Berlin', $address->city);
    }

    // ---------------------------------------------------------------------
    // The answer
    // ---------------------------------------------------------------------

    /**
     * The controller emits the string unchanged, so it is the provider's result serialized and
     * nothing else.
     */
    public function testItReturnsTheProvidersResultAsTheResponseBody(): void
    {
        $this->persistenceKnowsTheUuid();
        $result = ShippingOptionsResult::withOptions(self::option('standard', 4.99));
        $this->provider->method('provide')->willReturn($result);

        $this->assertSame(json_encode($result), $this->handler->handle($this->uuid, $this->request()));
    }

    /**
     * The structure the controller emits with HTTP 200 and the wallet renders.
     */
    public function testOfferedOptionsSerializeToTheDocumentedShape(): void
    {
        $this->persistenceKnowsTheUuid();
        $this->provider->method('provide')->willReturn(ShippingOptionsResult::withOptions(
            self::option('standard', 4.99, 'Two to four working days', 19.0),
            self::option('express', 12.50),
        ));

        $result = $this->handler->handle($this->uuid, $this->request());

        $this->assertSame([
            'shippingOptions' => [
                [
                    'id' => 'standard',
                    'label' => 'standard',
                    'description' => 'Two to four working days',
                    'amountIncludingTax' => 4.99,
                    'taxes' => [['title' => 'VAT', 'rate' => 19]],
                    'currency' => 'EUR',
                ],
                [
                    'id' => 'express',
                    'label' => 'express',
                    'amountIncludingTax' => 12.5,
                    'taxes' => [],
                    'currency' => 'EUR',
                ],
            ],
            'error' => null,
        ], self::decode($result));
    }

    /**
     * A business decline is an answer, not a failure. It comes back as a value — the controller
     * emits it with HTTP 200 — and never as an exception, which would be a 5xx that breaks the
     * wallet sheet instead of declining inside it.
     */
    public function testADeclineIsReturnedNotThrown(): void
    {
        $this->persistenceKnowsTheUuid();
        $this->provider->method('provide')->willReturn(
            ShippingOptionsResult::declined(ErrorCode::COUNTRY_UNAVAILABLE, 'We do not ship there.'),
        );

        $result = $this->handler->handle($this->uuid, $this->request(['countryCode' => 'AU']));

        $this->assertSame([
            'shippingOptions' => [],
            'error' => [
                'error' => 'COUNTRY_UNAVAILABLE',
                'message' => 'We do not ship there.',
            ],
        ], self::decode($result));
    }

    /**
     * The response is relayed into a wallet sheet on the customer's device, so it is effectively
     * public. Whatever the body carried, and whatever the shop knows about the session, the answer
     * is shipping options and nothing else. Asserted on the serialized form, because that is what
     * leaves the shop.
     */
    public function testTheAnswerCarriesNothingButShippingOptions(): void
    {
        $this->persistenceKnowsTheUuid();
        $this->provider->method('provide')->willReturn(ShippingOptionsResult::withOptions(self::option('standard', 4.99)));

        $leakable = [
            'expressCheckoutId' => self::SESSION_ID,
            'requestId' => self::REQUEST_ID,
            'spaceId' => 31337,
            'currency' => 'EUR',
            'language' => 'de-DE',
            'countryCode' => 'DE',
            'postalCode' => '10117',
            'city' => 'Berlin',
            'street' => 'Unter den Linden 1',
            'state' => 'DE-BE',
            'email' => 'customer@example.test',
            'customerName' => 'Erika Mustermann',
            'orderId' => 'ORDER-2026-0042',
            'cartTotal' => 1234.56,
        ];

        $result = $this->handler->handle($this->uuid, $this->request($leakable));

        $payload = self::decode($result);
        $json = $result;

        $this->assertSame(['shippingOptions', 'error'], array_keys($payload));
        $this->assertSame(
            ['id', 'label', 'amountIncludingTax', 'taxes', 'currency'],
            array_keys($payload['shippingOptions'][0]),
        );

        foreach ($leakable as $field => $value) {
            if ($field === 'currency') {
                continue; // The option's own currency is legitimately 'EUR'.
            }
            $this->assertStringNotContainsString((string)$value, $json, "The answer leaked the body's {$field}.");
        }
        $this->assertStringNotContainsString($this->uuid->value, $json);
    }

    /**
     * The result type is the privacy boundary: the endpoint cannot leak what the type cannot
     * carry. This pins the type's shape so a convenient extra field cannot be added unnoticed.
     */
    public function testTheResultTypeHasNoRoomForOrderOrCustomerData(): void
    {
        $properties = array_map(
            static fn (\ReflectionProperty $property): string => $property->getName(),
            (new \ReflectionClass(ShippingOptionsResult::class))->getProperties(),
        );

        $this->assertSame(['shippingOptions', 'error'], $properties);
    }

    // ---------------------------------------------------------------------
    // Failures
    // ---------------------------------------------------------------------

    public function testItTranslatesAProviderCrashIntoADomainException(): void
    {
        $this->persistenceKnowsTheUuid();
        $this->provider->method('provide')->willThrowException(new \RuntimeException('Rates engine down.'));

        try {
            $this->handler->handle($this->uuid, $this->request());
            $this->fail('A crashed provider was answered.');
        } catch (ExpressCheckoutException $exception) {
            $this->assertNotInstanceOf(SessionNotFoundException::class, $exception);
            $this->assertStringContainsString((string)self::SESSION_ID, $exception->getMessage());
            $this->assertStringContainsString('Rates engine down.', $exception->getMessage());
            $this->assertInstanceOf(\RuntimeException::class, $exception->getPrevious());
        }
    }

    public function testItSurfacesAProvidersDomainExceptionUnchanged(): void
    {
        $this->persistenceKnowsTheUuid();
        $failure = new ExpressCheckoutException('Rates engine down.');
        $this->provider->method('provide')->willThrowException($failure);

        try {
            $this->handler->handle($this->uuid, $this->request());
            $this->fail('A crashed provider was answered.');
        } catch (ExpressCheckoutException $exception) {
            $this->assertSame($failure, $exception);
        }
    }

    /**
     * The shipping domain knows nothing of Express Checkout. Its own failure is translated into
     * this domain's, with the same customer message as any other provider failure.
     */
    public function testItWrapsAProvidersShippingException(): void
    {
        $this->persistenceKnowsTheUuid();
        $failure = new ShippingException('Rates engine down.');
        $this->provider->method('provide')->willThrowException($failure);

        try {
            $this->handler->handle($this->uuid, $this->request());
            $this->fail('A failed provider was answered.');
        } catch (ExpressCheckoutException $exception) {
            $this->assertSame($failure, $exception->getPrevious());
            $this->assertStringContainsString((string)self::SESSION_ID, $exception->getMessage());
            $this->assertSame(
                'Delivery options could not be determined.',
                $exception->getLocalizedMessage()->getDefault(),
            );
        }
    }

    /**
     * The customer-facing message is rendered by a wallet or a shop page. It must not name the
     * component that failed, and it must not carry the UUID that protects the route.
     */
    public function testTheLocalizedFailureMessageStaysInBusinessLanguage(): void
    {
        $this->persistenceKnowsTheUuid();
        $this->provider->method('provide')->willThrowException(new \RuntimeException('Rates engine down.'));

        try {
            $this->handler->handle($this->uuid, $this->request());
            $this->fail('A crashed provider was answered.');
        } catch (ExpressCheckoutException $exception) {
            $localized = $exception->getLocalizedMessage()->getDefault();

            $this->assertSame('Delivery options could not be determined.', $localized);
            $this->assertStringNotContainsString($this->uuid->value, $localized);
        }
    }

    public function testAFailureIsLoggedWithTheExceptionAndTheRequestId(): void
    {
        $this->persistenceKnowsTheUuid();
        $failure = new \RuntimeException('Rates engine down.');
        $this->provider->method('provide')->willThrowException($failure);

        $logged = null;
        $this->logger->method('error')
            ->willReturnCallback(function (string $message, array $context = []) use (&$logged): void {
                $logged = $context;
            });

        try {
            $this->handler->handle($this->uuid, $this->request());
        } catch (ExpressCheckoutException) {
        }

        $this->assertIsArray($logged);
        $this->assertSame($failure, $logged['exception']);
        $this->assertSame(self::REQUEST_ID, $logged['requestId']);
        $this->assertSame(self::SESSION_ID, $logged['sessionId']);
    }

    // ---------------------------------------------------------------------
    // Side effects
    // ---------------------------------------------------------------------

    /**
     * The callback fires many times per checkout. The handler reads the correlation and never
     * writes it — across every outcome, including the ones that fail.
     */
    #[DataProvider('outcomes')]
    public function testItNeverWritesToPersistence(callable $arrange): void
    {
        $arrange($this);
        $this->persistence->expects($this->never())->method('persist');
        $this->persistence->expects($this->never())->method('linkTransaction');

        try {
            $this->handler->handle($this->uuid, $this->request($this->body));
        } catch (ExpressCheckoutException) {
        }
    }

    /**
     * @return iterable<string, array{callable(self): void}>
     */
    public static function outcomes(): iterable
    {
        yield 'options offered' => [static function (self $test): void {
            $test->persistenceKnowsTheUuid();
            $test->providerOffers();
        }];
        yield 'declined' => [static function (self $test): void {
            $test->persistenceKnowsTheUuid();
            $test->provider->method('provide')->willReturn(
                ShippingOptionsResult::declined(ErrorCode::POSTCODE_UNAVAILABLE, 'We do not deliver to this postcode.'),
            );
        }];
        yield 'malformed request' => [static function (self $test): void {
            $test->persistenceKnowsTheUuid();
            $test->body = ['currency' => null];
        }];
        yield 'unknown session' => [static function (self $test): void {
            $test->persistence->method('findSessionId')->willReturn(null);
        }];
        yield 'provider crashed' => [static function (self $test): void {
            $test->persistenceKnowsTheUuid();
            $test->provider->method('provide')->willThrowException(new \RuntimeException('Rates engine down.'));
        }];
    }

    public function testRepeatedCallbacksForTheSameSessionAreAnsweredIdentically(): void
    {
        $this->persistenceKnowsTheUuid();
        $requests = [];
        $this->provider->method('provide')
            ->willReturnCallback(function (ShippingOptionsRequest $request) use (&$requests): ShippingOptionsResult {
                $requests[] = $request;

                return ShippingOptionsResult::withOptions(self::option('standard', 4.99));
            });

        $first = $this->handler->handle($this->uuid, $this->request(['countryCode' => 'DE']));
        $second = $this->handler->handle($this->uuid, $this->request(['countryCode' => 'DE']));

        $this->assertSame($first, $second);
        $this->assertCount(2, $requests);
        $this->assertEquals($requests[0], $requests[1]);
    }

    // ---------------------------------------------------------------------
    // Logging
    // ---------------------------------------------------------------------

    /**
     * The UUID identifies an unauthenticated route, so it does not belong in a log line —
     * logs are copied into tickets, aggregators and screenshots.
     */
    public function testItKeepsTheSessionUuidOutOfTheLogContext(): void
    {
        $contexts = [];
        $capture = function (string $message, array $context = []) use (&$contexts): void {
            $contexts[] = $context;
        };
        $this->logger->method('debug')->willReturnCallback($capture);
        $this->logger->method('warning')->willReturnCallback($capture);
        $this->logger->method('error')->willReturnCallback($capture);

        $this->persistenceKnowsTheUuid();
        $this->provider->method('provide')->willThrowException(new \RuntimeException('Rates engine down.'));

        try {
            $this->handler->handle($this->uuid, $this->request(['expressCheckoutId' => self::SESSION_ID]));
        } catch (ExpressCheckoutException) {
        }

        $this->assertNotEmpty($contexts);
        foreach ($contexts as $context) {
            $this->assertArrayNotHasKey('sessionUuid', $context);
            $this->assertStringNotContainsString($this->uuid->value, json_encode($context, JSON_THROW_ON_ERROR));
        }
    }

    /**
     * The Wallee Portal's `requestId` is the correlation ID for a callback that may
     * fire many times. It is what lets support line a wallet-side report up with the shop's answer.
     */
    public function testItLogsTheRequestIdOnTheAnswer(): void
    {
        $contexts = [];
        $this->logger->method('debug')
            ->willReturnCallback(function (string $message, array $context = []) use (&$contexts): void {
                $contexts[] = $context;
            });
        $this->persistenceKnowsTheUuid();
        $this->providerOffers();

        $this->handler->handle($this->uuid, $this->request());

        $this->assertNotEmpty($contexts);
        foreach ($contexts as $context) {
            $this->assertSame(self::REQUEST_ID, $context['requestId']);
            $this->assertSame(self::SESSION_ID, $context['sessionId']);
        }
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    private function persistenceKnowsTheUuid(): void
    {
        $this->persistence->method('findSessionId')
            ->willReturnCallback(function (SessionUuid $uuid): ?int {
                $this->calls[] = 'findSessionId';

                return $uuid->equals($this->uuid) ? self::SESSION_ID : null;
            });
    }

    /**
     * Makes the provider offer one option, and returns an accessor for the request it was given.
     *
     * @return callable(): ShippingOptionsRequest
     */
    private function providerOffers(): callable
    {
        $received = null;
        $this->provider->method('provide')
            ->willReturnCallback(function (ShippingOptionsRequest $request) use (&$received): ShippingOptionsResult {
                $this->calls[] = 'provide';
                $received = $request;

                return ShippingOptionsResult::withOptions(self::option('standard', 4.99));
            });

        return static function () use (&$received): ShippingOptionsRequest {
            if ($received === null) {
                throw new \LogicException('The provider was never asked.');
            }

            return $received;
        };
    }

    /**
     * Builds a valid callback, with the given fields overridden. Overriding a field with null
     * leaves it out.
     *
     * @param array<string, mixed> $body
     */
    private function request(array $body = []): Request
    {
        $body += [
            'requestId' => self::REQUEST_ID,
            'countryCode' => 'DE',
            'currency' => 'EUR',
            'language' => 'de',
        ];
        $body = array_filter($body, static fn (mixed $value): bool => $value !== null);

        return Request::create(['Content-Type' => 'application/json'], $body, (string)json_encode($body));
    }

    private static function option(string $id, float $amount, ?string $description = null, ?float $vatRate = null): ShippingOption
    {
        return new ShippingOption($id, $id, $amount, new CurrencyCode('EUR'), $description, $vatRate === null ? [] : [new Tax('VAT', $vatRate)]);
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $body): array
    {
        return json_decode($body, true, 512, JSON_THROW_ON_ERROR);
    }
}
