<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\AuthorizationEnvironment;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\ExpressCheckout\State;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemAttribute;
use Wallee\PluginCore\LineItem\LineItemAttributeCollection;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\ExpressCheckoutGateway;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Tax\Tax;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Model\Address as SdkAddress;
use Wallee\Sdk\Model\ChargeAttemptEnvironment as SdkChargeAttemptEnvironment;
use Wallee\Sdk\Model\ExpressCheckoutSession as SdkExpressCheckoutSession;
use Wallee\Sdk\Model\ExpressCheckoutSessionCreate as SdkExpressCheckoutSessionCreate;
use Wallee\Sdk\Model\ExpressCheckoutSessionCreateResponse as SdkExpressCheckoutSessionCreateResponse;
use Wallee\Sdk\Model\ExpressCheckoutSessionProcessDetails as SdkExpressCheckoutSessionProcessDetails;
use Wallee\Sdk\Model\ExpressCheckoutSessionProcessResponse as SdkExpressCheckoutSessionProcessResponse;
use Wallee\Sdk\Model\ExpressCheckoutShippingOption as SdkExpressCheckoutShippingOption;
use Wallee\Sdk\Model\LineItem as SdkLineItem;
use Wallee\Sdk\Model\LineItemType as SdkLineItemType;
use Wallee\Sdk\Model\RestApiErrorResponse as SdkRestApiErrorResponse;
use Wallee\Sdk\Service\ExpressCheckoutSessionService as SdkExpressCheckoutSessionService;

/**
 * The gateway's behaviour, with the SDK mocked throughout.
 *
 * The SDK is mocked rather than exercised on purpose: what is under test is the translation at
 * this boundary — a cart becoming a create payload, a response becoming domain values, and every
 * failure becoming an {@see ExpressCheckoutException} — not whether the API answers.
 */
class ExpressCheckoutGatewayTest extends TestCase
{
    private const CURRENCY_CODE = 'EUR';
    private const FAILURE_URL = 'https://shop.example.com/order/ORDER-2026-0042/failure';
    private const MERCHANT_REFERENCE = 'ORDER-2026-0042';
    private const REDIRECT_URL = 'https://shop.example.com/express/return';
    private const PORTAL_REDIRECT_URL = 'https://portal.example.com/3ds/challenge/abc';
    private const SESSION_ID = 1234;
    private const SESSION_TOKEN = 'tok_live_9f3b';
    private const SHIPPING_CALLBACK_URL = 'https://shop.example.com/express/shipping';
    private const SPACE_ID = 42;
    private const SUCCESS_URL = 'https://shop.example.com/order/ORDER-2026-0042/success';
    private const TRANSACTION_ID = 777;

    private ExpressCheckoutGateway $gateway;
    private MockObject|LoggerInterface $logger;
    private MockObject|SdkExpressCheckoutSessionService $service;
    private MockObject|SdkProvider $sdkProvider;

    protected function setUp(): void
    {
        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->service = $this->createMock(SdkExpressCheckoutSessionService::class);

        $this->sdkProvider->method('getService')
            ->with(SdkExpressCheckoutSessionService::class)
            ->willReturn($this->service);

        // No operation takes a space ID: the configured provider is the single source.
        $this->sdkProvider->method('getSpaceId')->willReturn(self::SPACE_ID);

        $this->gateway = new ExpressCheckoutGateway(
            $this->sdkProvider,
            $this->logger,
        );
    }

    // ---------------------------------------------------------------------
    // Creating a session
    // ---------------------------------------------------------------------

    public function testCreateSessionSendsTheSpaceFromTheProviderAndThePayloadFromTheCart(): void
    {
        $this->service->expects($this->once())
            ->method('postExpressCheckoutSessions')
            ->with(
                self::SPACE_ID,
                $this->callback(function (SdkExpressCheckoutSessionCreate $payload): bool {
                    $this->assertSame(self::CURRENCY_CODE, $payload->getCurrency());
                    // Already decorated with the session UUID by the calling service.
                    $this->assertSame(self::SHIPPING_CALLBACK_URL, $payload->getMerchantShippingCallbackUrl());
                    $this->assertCount(1, $payload->getLineItems() ?? []);
                    // Already decorated with the session UUID by the calling service.
                    $this->assertSame(self::REDIRECT_URL, $payload->getMerchantRedirectUrl());
                    $this->assertSame(SdkChargeAttemptEnvironment::PRODUCTION, $payload->getAuthorizationEnvironment());

                    return true;
                }),
            )
            ->willReturn($this->makeCreateResponse());

        $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
    }

    public function testCreateSessionMapsTheCartOntoSdkLineItems(): void
    {
        $this->service->method('postExpressCheckoutSessions')
            ->willReturnCallback(function (int $spaceId, SdkExpressCheckoutSessionCreate $payload) {
                $lineItems = $payload->getLineItems() ?? [];
                $lineItem = $lineItems[0] ?? null;

                $this->assertInstanceOf(SdkLineItem::class, $lineItem);
                $this->assertSame('item-1', $lineItem->getUniqueId());
                $this->assertSame('SKU-1', $lineItem->getSku());
                $this->assertSame('Boots', $lineItem->getName());
                $this->assertSame(2.0, $lineItem->getQuantity());
                $this->assertSame(119.9, $lineItem->getAmountIncludingTax());
                $this->assertSame(SdkLineItemType::PRODUCT, $lineItem->getType());
                $this->assertSame(10.0, $lineItem->getDiscountIncludingTax());
                $this->assertTrue($lineItem->getShippingRequired());

                $taxes = $lineItem->getTaxes() ?? [];
                $this->assertCount(1, $taxes);
                $this->assertSame('VAT', $taxes[0]->getTitle());
                $this->assertSame(21.0, $taxes[0]->getRate());

                $attributes = $lineItem->getAttributes() ?? [];
                // Keyed by the shop's own attribute ID, because the API models these as a map.
                $this->assertArrayHasKey('color', $attributes);
                $this->assertSame('Colour', $attributes['color']->getLabel());
                $this->assertSame('black', $attributes['color']->getValue());

                return $this->makeCreateResponse();
            });

        $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
    }

    public function testCreateSessionReturnsTheWidgetCredentials(): void
    {
        $this->service->method('postExpressCheckoutSessions')
            ->willReturn($this->makeCreateResponse());

        $creation = $this->gateway->createSession(self::makeContext(), SessionUuid::generate());

        $this->assertSame(self::SESSION_ID, $creation->sessionId);
        $this->assertSame(self::SESSION_TOKEN, $creation->sessionToken->value);
    }

    public function testCreateSessionSendsATestEnvironmentWhenTheShopAsksForOne(): void
    {
        $context = self::makeContext();
        $context->authorizationEnvironment = AuthorizationEnvironment::TEST;

        $this->service->expects($this->once())
            ->method('postExpressCheckoutSessions')
            ->with(
                self::SPACE_ID,
                $this->callback(function (SdkExpressCheckoutSessionCreate $payload): bool {
                    $this->assertSame(SdkChargeAttemptEnvironment::TEST, $payload->getAuthorizationEnvironment());

                    return true;
                }),
            )
            ->willReturn($this->makeCreateResponse());

        $this->gateway->createSession($context, SessionUuid::generate());
    }

    public function testCreateSessionReturnsTheUuidItWasGiven(): void
    {
        $sessionUuid = SessionUuid::generate();

        $this->service->method('postExpressCheckoutSessions')
            ->willReturn($this->makeCreateResponse());

        $creation = $this->gateway->createSession(self::makeContext(), $sessionUuid);

        // The response carries no UUID. Returning anything else here would break the correlation
        // the caller already persisted and already wrote into its callback URLs.
        $this->assertTrue($creation->sessionUuid->equals($sessionUuid));
    }

    // ---------------------------------------------------------------------
    // The cart travels as the shop sent it
    // ---------------------------------------------------------------------

    /**
     * The ordinary checkout reconciles a cart against the shop's grand total and appends a
     * rounding adjustment when the two disagree. Express Checkout must not: the moment the
     * session exists the Portal owns the line items and adds a shipping line of its own once the
     * customer picks a delivery option, so a locally computed adjustment would be measured
     * against a cart the Portal has already moved past — and it would land after the customer had
     * approved the payment.
     */
    public function testCreateSessionSendsLineItemsThatDoNotAddUpUntouched(): void
    {
        $context = self::makeContext();
        // Three lines whose sum carries the classic rounding remainder a shop would reconcile.
        $context->lineItems = new LineItemCollection(
            self::makeLineItem('item-1', 10.01),
            self::makeLineItem('item-2', 10.01),
            self::makeLineItem('item-3', 10.01),
        );

        $this->service->method('postExpressCheckoutSessions')
            ->willReturnCallback(function (int $spaceId, SdkExpressCheckoutSessionCreate $payload) {
                $lineItems = $payload->getLineItems() ?? [];

                $this->assertCount(3, $lineItems);
                $this->assertSame(
                    ['item-1', 'item-2', 'item-3'],
                    array_map(static fn (SdkLineItem $item): ?string => $item->getUniqueId(), $lineItems),
                );
                // The remainder stays the shop's and the Portal's to settle, unrounded here.
                $this->assertSame([10.01, 10.01, 10.01], array_map(
                    static fn (SdkLineItem $item): ?float => $item->getAmountIncludingTax(),
                    $lineItems,
                ));

                return $this->makeCreateResponse();
            });

        $this->gateway->createSession($context, SessionUuid::generate());
    }

    public function testCreateSessionInventsNoAdjustmentShippingOrFeeLine(): void
    {
        $context = self::makeContext();
        $context->lineItems = new LineItemCollection(
            self::makeLineItem('item-1', 10.01),
            self::makeLineItem('item-2', 10.01),
        );

        $this->service->method('postExpressCheckoutSessions')
            ->willReturnCallback(function (int $spaceId, SdkExpressCheckoutSessionCreate $payload) {
                foreach ($payload->getLineItems() ?? [] as $lineItem) {
                    // Only what the cart held: every product line, and nothing of another type.
                    $this->assertSame(SdkLineItemType::PRODUCT, $lineItem->getType());
                    $this->assertNotSame(SdkLineItemType::SHIPPING, $lineItem->getType());
                    $this->assertNotSame(SdkLineItemType::FEE, $lineItem->getType());
                    $this->assertStringNotContainsStringIgnoringCase(
                        'adjustment',
                        (string)$lineItem->getName(),
                    );
                    $this->assertStringNotContainsStringIgnoringCase(
                        'adjustment',
                        (string)$lineItem->getSku(),
                    );
                }

                return $this->makeCreateResponse();
            });

        $this->gateway->createSession($context, SessionUuid::generate());
    }

    /**
     * The constraint stated structurally, so it cannot be reintroduced by wiring: the gateway
     * takes the SDK provider and a logger, and there is nowhere to hand it a reconciler.
     */
    public function testTheGatewayCannotBeGivenALineItemConsistencyService(): void
    {
        $constructor = (new \ReflectionClass(ExpressCheckoutGateway::class))->getConstructor();

        $this->assertNotNull($constructor);

        $parameterTypes = array_map(
            static fn (\ReflectionParameter $parameter): string => (string)$parameter->getType(),
            $constructor->getParameters(),
        );

        $this->assertSame(
            [SdkProvider::class, LoggerInterface::class],
            $parameterTypes,
        );
    }

    // ---------------------------------------------------------------------
    // Nothing from the SDK escapes
    // ---------------------------------------------------------------------

    public function testCreateSessionTranslatesARawSdkFailure(): void
    {
        $apiException = new ApiException('Unauthorized', 401);

        $this->service->method('postExpressCheckoutSessions')->willThrowException($apiException);

        try {
            $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
            $this->fail('Expected an ExpressCheckoutException.');
        } catch (ExpressCheckoutException $e) {
            // The SDK's own exception is kept as the cause — reachable for a log, but no longer
            // the type the domain has to catch.
            $this->assertSame($apiException, $e->getPrevious());
            $this->assertStringContainsString('postExpressCheckoutSessions', $e->getMessage());
        }
    }

    public function testCreateSessionRejectsAnErrorResponseInsteadOfReadingIt(): void
    {
        // This SDK answers some non-2xx replies with an error model instead of throwing.
        $this->service->method('postExpressCheckoutSessions')
            ->willReturn(new SdkRestApiErrorResponse());

        $this->expectException(ExpressCheckoutException::class);

        $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
    }

    public function testCreateSessionRejectsASessionItCannotUse(): void
    {
        // A session the Portal reports without a token renders a widget that can never load.
        $this->service->method('postExpressCheckoutSessions')
            ->willReturn($this->makeCreateResponse(['session_token' => null]));

        $this->expectException(ExpressCheckoutException::class);

        $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
    }

    public function testCreateSessionTranslatesAFailureTheSdkDidNotRaise(): void
    {
        // Not every failure on the way out is an ApiException: a misconfigured HTTP client or a
        // serializer can throw anything at all, and the domain must still only see its own type.
        $failure = new \RuntimeException('Stream could not be opened.');

        $this->service->method('postExpressCheckoutSessions')->willThrowException($failure);

        try {
            $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
            $this->fail('Expected an ExpressCheckoutException.');
        } catch (ExpressCheckoutException $e) {
            $this->assertSame($failure, $e->getPrevious());
        }
    }

    public function testCreateSessionRejectsASessionWithoutAnId(): void
    {
        // Without the ID there is nothing to correlate the wallet's later callbacks with.
        $this->service->method('postExpressCheckoutSessions')
            ->willReturn($this->makeCreateResponse(['session_id' => null]));

        $this->expectException(ExpressCheckoutException::class);

        $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
    }

    public function testCreateSessionRejectsABlankSessionToken(): void
    {
        // A present-but-empty token is as unusable as an absent one, and the API can send either.
        $this->service->method('postExpressCheckoutSessions')
            ->willReturn($this->makeCreateResponse(['session_token' => '   ']));

        $this->expectException(ExpressCheckoutException::class);

        $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
    }

    // ---------------------------------------------------------------------
    // Reading a session
    // ---------------------------------------------------------------------

    public function testReadSessionAsksForTheSessionInTheConfiguredSpace(): void
    {
        $this->service->expects($this->once())
            ->method('getExpressCheckoutSessionsId')
            ->with(self::SESSION_ID, self::SPACE_ID)
            ->willReturn($this->makeSession());

        $this->gateway->readSession(self::SESSION_ID);
    }

    public function testReadSessionMapsWhatTheReconciliationAndTheOrderNeed(): void
    {
        $this->service->method('getExpressCheckoutSessionsId')->willReturn($this->makeSession());

        $session = $this->gateway->readSession(self::SESSION_ID);

        $this->assertSame(self::SESSION_ID, $session->sessionId);
        $this->assertSame(self::SPACE_ID, $session->spaceId);
        $this->assertSame(State::APPROVED, $session->state);
        $this->assertSame(self::CURRENCY_CODE, $session->currencyCode->value);
        $this->assertSame(132.4, $session->authorizationAmount);
        $this->assertSame(self::TRANSACTION_ID, $session->transactionId);
        $this->assertSame('Zurich', $session->shippingAddress?->city);
        $this->assertSame('CH', $session->billingAddress?->country);
    }

    /**
     * A guest order needs a name and an email address. The Portal reports them on each address,
     * so they are read for both, and kept apart: the delivery may go to someone other than the
     * person who pays.
     */
    public function testReadSessionMapsThePersonAndCompanyOfBothAddresses(): void
    {
        $this->service->method('getExpressCheckoutSessionsId')->willReturn($this->makeSession([
            'shipping_address' => new SdkAddress([
                'city' => 'Zurich',
                'country' => 'CH',
                'given_name' => 'Anna',
                'family_name' => 'Muster',
                'email_address' => 'anna@example.com',
                'organization_name' => 'Muster AG',
            ]),
            'billing_address' => new SdkAddress([
                'city' => 'Bern',
                'country' => 'CH',
                'given_name' => 'Beat',
                'family_name' => 'Beispiel',
                'email_address' => 'beat@example.com',
                'organization_name' => 'Beispiel GmbH',
                'sales_tax_number' => 'CHE-123.456.789',
            ]),
        ]));

        $session = $this->gateway->readSession(self::SESSION_ID);

        $this->assertNotNull($session->shippingPersonalDetails);
        $this->assertNotNull($session->shippingCompanyDetails);
        $this->assertNotNull($session->billingPersonalDetails);
        $this->assertNotNull($session->billingCompanyDetails);

        $this->assertSame('Anna', $session->shippingPersonalDetails->givenName);
        $this->assertSame('Muster', $session->shippingPersonalDetails->familyName);
        $this->assertSame('anna@example.com', $session->shippingPersonalDetails->emailAddress);
        $this->assertSame('Muster AG', $session->shippingCompanyDetails->organizationName);

        $this->assertSame('Beat', $session->billingPersonalDetails->givenName);
        $this->assertSame('Beispiel', $session->billingPersonalDetails->familyName);
        $this->assertSame('beat@example.com', $session->billingPersonalDetails->emailAddress);
        $this->assertSame('Beispiel GmbH', $session->billingCompanyDetails->organizationName);
        $this->assertSame('CHE-123.456.789', $session->billingCompanyDetails->salesTaxNumber);
    }

    /**
     * Wallets share what the customer allows. A field that was not shared is null, and the details
     * object still exists, because the address it belongs to does.
     */
    public function testReadSessionLeavesAFieldTheWalletDidNotShareNull(): void
    {
        $this->service->method('getExpressCheckoutSessionsId')->willReturn($this->makeSession([
            'shipping_address' => new SdkAddress(['country' => 'CH', 'given_name' => 'Anna']),
        ]));

        $session = $this->gateway->readSession(self::SESSION_ID);

        $this->assertNotNull($session->shippingPersonalDetails);
        $this->assertSame('Anna', $session->shippingPersonalDetails->givenName);
        $this->assertNull($session->shippingPersonalDetails->emailAddress);
        $this->assertNull($session->shippingPersonalDetails->familyName);
        $this->assertNotNull($session->shippingCompanyDetails);
        $this->assertNull($session->shippingCompanyDetails->organizationName);
    }

    public function testReadSessionReportsNoPersonOrCompanyWithoutAddresses(): void
    {
        $this->service->method('getExpressCheckoutSessionsId')->willReturn($this->makeSession([
            'shipping_address' => null,
            'billing_address' => null,
        ]));

        $session = $this->gateway->readSession(self::SESSION_ID);

        $this->assertNull($session->shippingPersonalDetails);
        $this->assertNull($session->shippingCompanyDetails);
        $this->assertNull($session->billingPersonalDetails);
        $this->assertNull($session->billingCompanyDetails);
    }

    public function testReadSessionMarksTheOptionTheCustomerChose(): void
    {
        $this->service->method('getExpressCheckoutSessionsId')->willReturn($this->makeSession());

        $session = $this->gateway->readSession(self::SESSION_ID);

        $this->assertCount(2, $session->shippingOptions);
        $this->assertSame('express', $session->getSelectedShippingOptionId());
        $express = $session->shippingOptions->findSelected();
        $this->assertNotNull($express);
        $this->assertSame('Express', $express->label);
        $this->assertSame(12.5, $express->amountIncludingTax);
        $this->assertSame(self::CURRENCY_CODE, $express->currencyCode->value);
    }

    public function testReadSessionReadsAnOptionWithoutACurrencyInTheSessionCurrency(): void
    {
        $option = new SdkExpressCheckoutShippingOption(['id' => 'standard', 'label' => 'Standard', 'amount_including_tax' => 4.9]);
        $this->service->method('getExpressCheckoutSessionsId')
            ->willReturn($this->makeSession(['shipping_options' => [$option]]));

        $session = $this->gateway->readSession(self::SESSION_ID);

        $this->assertSame(self::CURRENCY_CODE, $session->shippingOptions->all()[0]->currencyCode->value);
        $this->assertNull($session->getSelectedShippingOptionId());
    }

    public function testReadSessionReportsNoTransactionBeforeProcessing(): void
    {
        $this->service->method('getExpressCheckoutSessionsId')
            ->willReturn($this->makeSession(['linked_transaction' => null, 'state' => 'PENDING']));

        $session = $this->gateway->readSession(self::SESSION_ID);

        $this->assertNull($session->transactionId);
        $this->assertSame(State::PENDING, $session->state);
    }

    /**
     * An unknown state must never read as approved: pending is the state processing refuses.
     */
    public function testReadSessionReadsAnUnknownStateAsPendingAndLogsIt(): void
    {
        $this->service->method('getExpressCheckoutSessionsId')
            ->willReturn($this->makeSession(['state' => 'SOMETHING_NEW']));

        $this->logger->expects($this->once())->method('warning');

        $this->assertSame(State::PENDING, $this->gateway->readSession(self::SESSION_ID)->state);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function requiredSessionFieldProvider(): array
    {
        return [
            'id' => ['id'],
            'state' => ['state'],
            'currency' => ['currency'],
            'authorization amount' => ['authorization_amount'],
        ];
    }

    #[DataProvider('requiredSessionFieldProvider')]
    public function testReadSessionRejectsASessionWithoutARequiredField(string $field): void
    {
        $this->service->method('getExpressCheckoutSessionsId')
            ->willReturn($this->makeSession([$field => null]));

        $this->expectException(ExpressCheckoutException::class);

        $this->gateway->readSession(self::SESSION_ID);
    }

    public function testReadSessionRejectsAnErrorResponse(): void
    {
        $this->service->method('getExpressCheckoutSessionsId')->willReturn(new SdkRestApiErrorResponse());

        $this->expectException(ExpressCheckoutException::class);

        $this->gateway->readSession(self::SESSION_ID);
    }

    public function testReadSessionTranslatesASdkFailure(): void
    {
        $apiException = new ApiException('Not Found', 404);
        $this->service->method('getExpressCheckoutSessionsId')->willThrowException($apiException);

        try {
            $this->gateway->readSession(self::SESSION_ID);
            $this->fail('Expected an ExpressCheckoutException.');
        } catch (ExpressCheckoutException $e) {
            $this->assertSame($apiException, $e->getPrevious());
            $this->assertStringContainsString('getExpressCheckoutSessionsId', $e->getMessage());
        }
    }

    /**
     * The SDK service is taken from the gateway's own provider on every call. A gateway that kept
     * the service it was built with would send a copy's calls without the copy's header.
     */
    public function testAHeaderCopyCallsTheApiThroughItsOwnProvider(): void
    {
        $serviceCopy = $this->createMock(SdkExpressCheckoutSessionService::class);
        $serviceCopy->expects($this->once())
            ->method('getExpressCheckoutSessionsId')
            ->with(self::SESSION_ID, self::SPACE_ID)
            ->willReturn($this->makeSession());
        $providerCopy = $this->createMock(SdkProvider::class);
        $providerCopy->method('getService')->with(SdkExpressCheckoutSessionService::class)->willReturn($serviceCopy);
        $providerCopy->method('getSpaceId')->willReturn(self::SPACE_ID);
        $this->sdkProvider->expects($this->once())
            ->method('withHeader')
            ->with('x-checkout-type', 'express')
            ->willReturn($providerCopy);
        $this->service->expects($this->never())->method('getExpressCheckoutSessionsId');

        $this->gateway->withHeader('x-checkout-type', 'express')->readSession(self::SESSION_ID);
    }

    // ---------------------------------------------------------------------
    // Processing a session
    // ---------------------------------------------------------------------

    /**
     * The session ID goes in the request path, so the body carries only the reference and the two
     * result URLs.
     */
    public function testProcessSessionSendsTheSessionInThePathAndTheReferenceAndBothResultUrls(): void
    {
        $this->service->expects($this->once())
            ->method('postExpressCheckoutSessionsIdProcess')
            ->with(
                self::SESSION_ID,
                self::SPACE_ID,
                $this->callback(function (SdkExpressCheckoutSessionProcessDetails $request): bool {
                    $this->assertSame(self::MERCHANT_REFERENCE, $request->getMerchantReference());
                    $this->assertSame(self::SUCCESS_URL, $request->getSuccessUrl());
                    $this->assertSame(self::FAILURE_URL, $request->getFailureUrl());

                    return true;
                }),
            )
            ->willReturn(new SdkExpressCheckoutSessionProcessResponse(['redirect_url' => self::PORTAL_REDIRECT_URL]));

        $redirect = $this->processSession();

        $this->assertSame(self::PORTAL_REDIRECT_URL, $redirect->value);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function unusableProcessResponseProvider(): array
    {
        return [
            'error model' => [new SdkRestApiErrorResponse()],
            'no redirect' => [new SdkExpressCheckoutSessionProcessResponse([])],
            'blank redirect' => [new SdkExpressCheckoutSessionProcessResponse(['redirect_url' => '  '])],
            'not a URL' => [new SdkExpressCheckoutSessionProcessResponse(['redirect_url' => 'next?step=3ds'])],
        ];
    }

    /**
     * Without a redirect the browser has nowhere to go, so the response is refused rather than
     * answered with a URL this gateway made up.
     */
    #[DataProvider('unusableProcessResponseProvider')]
    public function testProcessSessionRejectsAResponseWithoutAUsableRedirect(mixed $response): void
    {
        $this->service->method('postExpressCheckoutSessionsIdProcess')->willReturn($response);

        $this->expectException(ExpressCheckoutException::class);

        $this->processSession();
    }

    public function testProcessSessionTranslatesASdkFailure(): void
    {
        $apiException = new ApiException('Session already processed', 409);
        $this->service->method('postExpressCheckoutSessionsIdProcess')->willThrowException($apiException);

        try {
            $this->processSession();
            $this->fail('Expected an ExpressCheckoutException.');
        } catch (ExpressCheckoutException $e) {
            $this->assertSame($apiException, $e->getPrevious());
            $this->assertStringContainsString('postExpressCheckoutSessionsIdProcess', $e->getMessage());
        }
    }

    public function testAProcessFailureIsLoggedWithTheSessionAndTheReference(): void
    {
        $this->service->method('postExpressCheckoutSessionsIdProcess')
            ->willThrowException(new ApiException('Unauthorized', 401));

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('Express Checkout operation failed.'),
                $this->callback(function (array $context): bool {
                    $this->assertSame('postExpressCheckoutSessionsIdProcess', $context['operation']);
                    $this->assertSame(self::SESSION_ID, $context['sessionId']);
                    $this->assertSame(self::MERCHANT_REFERENCE, $context['merchantReference']);

                    return true;
                }),
            );

        $this->expectException(ExpressCheckoutException::class);

        $this->processSession();
    }

    // ---------------------------------------------------------------------
    // What the caller is told
    // ---------------------------------------------------------------------

    public function testAnUnreachablePortalIsReportedAsRetryable(): void
    {
        // Code 0 on an ApiException means no response ever arrived, so the request was never
        // processed and replaying it is safe. Classified centrally, asserted here.
        $this->service->method('postExpressCheckoutSessions')
            ->willThrowException(new ApiException('Connection timed out', 0));

        try {
            $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
            $this->fail('Expected an ExpressCheckoutException.');
        } catch (ExpressCheckoutException $e) {
            $this->assertTrue($e->isRetryable());
        }
    }

    public function testARejectedRequestIsNotReportedAsRetryable(): void
    {
        $this->service->method('postExpressCheckoutSessions')
            ->willThrowException(new ApiException('Unauthorized', 401));

        try {
            $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
            $this->fail('Expected an ExpressCheckoutException.');
        } catch (ExpressCheckoutException $e) {
            // Retrying a rejected request only repeats the rejection.
            $this->assertFalse($e->isRetryable());
        }
    }

    public function testACreateFailureCarriesACustomerSafeMessage(): void
    {
        $this->service->method('postExpressCheckoutSessions')
            ->willThrowException(new ApiException('Space 42 is not configured for wallets', 409));

        try {
            $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
            $this->fail('Expected an ExpressCheckoutException.');
        } catch (ExpressCheckoutException $e) {
            $localized = $e->getLocalizedMessage()->getDefault();

            $this->assertStringContainsString('regular checkout', $localized);
            // Nothing the customer reads names an operation, a space or the Portal's own wording.
            $this->assertStringNotContainsString('postExpressCheckoutSessions', $localized);
            $this->assertStringNotContainsString('not configured for wallets', $localized);
        }
    }

    public function testACreateFailureIsLoggedWithTheExceptionInTheContext(): void
    {
        $apiException = new ApiException('Unauthorized', 401);

        $this->service->method('postExpressCheckoutSessions')->willThrowException($apiException);

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                // The message stays static so the records group; everything variable is context.
                $this->stringContains('Express Checkout operation failed.'),
                $this->callback(function (array $context) use ($apiException): bool {
                    $this->assertSame('postExpressCheckoutSessions', $context['operation']);
                    $this->assertSame(self::SPACE_ID, $context['spaceId']);
                    // The session UUID stays out of the records: it identifies a shopper's
                    // checkout, and the space plus the operation are enough to find the call.
                    $this->assertArrayNotHasKey('sessionUuid', $context);
                    $this->assertSame($apiException, $context['exception']);

                    return true;
                }),
            );

        $this->expectException(ExpressCheckoutException::class);

        $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
    }

    public function testAnUnusableResponseIsLoggedWithTheShapeItCameBackIn(): void
    {
        $this->service->method('postExpressCheckoutSessions')
            ->willReturn(new SdkRestApiErrorResponse());

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('Express Checkout operation returned an unexpected response.'),
                $this->callback(function (array $context): bool {
                    // The type is what a developer needs to see first: it says whether the Portal
                    // answered with an error model or the SDK's contract moved underneath us.
                    // Matched on the short name: the suite aliases the SDK namespace, so the
                    // runtime class the logger reports is the aliased one, not this file's.
                    $this->assertStringContainsString('RestApiErrorResponse', $context['responseType']);
                    // Nothing threw, so there is no cause to attach.
                    $this->assertArrayNotHasKey('exception', $context);

                    return true;
                }),
            );

        $this->expectException(ExpressCheckoutException::class);

        $this->gateway->createSession(self::makeContext(), SessionUuid::generate());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Static because the data provider's closures build one too, and providers run before the
     * test instance exists.
     */
    private static function makeContext(): ExpressCheckoutContext
    {
        $context = new ExpressCheckoutContext();
        $context->spaceId = self::SPACE_ID;
        $context->currencyCode = new CurrencyCode(self::CURRENCY_CODE);
        $context->merchantRedirectBaseUrl = new Url(self::REDIRECT_URL);
        $context->shippingCallbackBaseUrl = new Url(self::SHIPPING_CALLBACK_URL);
        $context->lineItems = new LineItemCollection(self::makeLineItem());

        return $context;
    }

    /**
     * @param string $uniqueId The line's own identity, so a cart can hold more than one.
     * @param float $amountIncludingTax The line total, for carts that deliberately do not add up.
     */
    private static function makeLineItem(string $uniqueId = 'item-1', float $amountIncludingTax = 119.9): LineItem
    {
        $lineItem = new LineItem();
        $lineItem->uniqueId = $uniqueId;
        $lineItem->sku = 'SKU-1';
        $lineItem->name = 'Boots';
        $lineItem->quantity = 2.0;
        $lineItem->amountIncludingTax = $amountIncludingTax;
        $lineItem->unitPriceIncludingTax = 59.95;
        $lineItem->type = LineItem::TYPE_PRODUCT;
        $lineItem->discountIncludingTax = 10.0;
        $lineItem->attributes = new LineItemAttributeCollection(
            new LineItemAttribute('color', 'Colour', 'black'),
        );
        $lineItem->addTax(new Tax('VAT', 21.0));

        return $lineItem;
    }

    /**
     * Builds a create response, optionally with a field missing.
     *
     * Built through the constructor rather than the setters because the setters refuse null
     * outright, while the API itself is free to omit any field — which is exactly the case the
     * gateway has to survive.
     *
     * @param array<string, mixed> $data Fields to override, including with null.
     */
    private function makeCreateResponse(array $data = []): SdkExpressCheckoutSessionCreateResponse
    {
        return new SdkExpressCheckoutSessionCreateResponse($data + [
            'session_id' => self::SESSION_ID,
            'session_token' => self::SESSION_TOKEN,
        ]);
    }

    /**
     * Builds an approved session with a wallet-chosen option, as the Wallee Portal
     * reports it after the customer approved.
     *
     * @param array<string, mixed> $data Fields to override, including with null.
     */
    private function makeSession(array $data = []): SdkExpressCheckoutSession
    {
        return new SdkExpressCheckoutSession($data + [
            'id' => self::SESSION_ID,
            'state' => 'APPROVED',
            'currency' => self::CURRENCY_CODE,
            // The cart plus the shipping line the Portal added for the chosen option. The session
            // read carries no line items: the Portal does not return them.
            'authorization_amount' => 132.4,
            'shipping_options' => [
                new SdkExpressCheckoutShippingOption([
                    'id' => 'standard',
                    'label' => 'Standard',
                    'amount_including_tax' => 4.9,
                    'currency' => self::CURRENCY_CODE,
                    'selected' => false,
                ]),
                new SdkExpressCheckoutShippingOption([
                    'id' => 'express',
                    'label' => 'Express',
                    'amount_including_tax' => 12.5,
                    'currency' => self::CURRENCY_CODE,
                    'selected' => true,
                ]),
            ],
            'shipping_address' => new SdkAddress(['city' => 'Zurich', 'country' => 'CH']),
            'billing_address' => new SdkAddress(['city' => 'Bern', 'country' => 'CH']),
            'linked_transaction' => self::TRANSACTION_ID,
        ]);
    }

    private function processSession(): Url
    {
        return $this->gateway->processSession(
            self::SESSION_ID,
            self::MERCHANT_REFERENCE,
            new Url(self::SUCCESS_URL),
            new Url(self::FAILURE_URL),
        );
    }
}
