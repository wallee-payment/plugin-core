<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Http\Request;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Webhook\DefaultStateFetcher;
use Wallee\PluginCore\Webhook\Exception\CommandException;
use Wallee\PluginCore\Webhook\Exception\WebhookSignatureValidationException;
use Wallee\PluginCore\Webhook\WebhookSignatureGatewayInterface;
use Wallee\Sdk\Service\DeliveryIndicationsService;
use Wallee\Sdk\Service\ManualTasksService;
use Wallee\Sdk\Service\PaymentMethodConfigurationsService;
use Wallee\Sdk\Service\RefundsService;
use Wallee\Sdk\Service\TokensService;
use Wallee\Sdk\Service\TokenVersionsService;
use Wallee\Sdk\Service\TransactionCompletionsService;
use Wallee\Sdk\Service\TransactionInvoicesService;
use Wallee\Sdk\Service\TransactionsService;
use Wallee\Sdk\Service\TransactionVoidsService;

/**
 * Unit tests for the DefaultStateFetcher class.
 */
class DefaultStateFetcherTest extends TestCase
{
    private WebhookSignatureGatewayInterface $signatureGatewayMock;

    private DefaultStateFetcher $fetcher;

    private SdkProvider $sdkProviderMock;

    /**
     * Registry of service class name to its mock instance.
     *
     * @var array<string, object>
     */
    private array $services = [];

    private Settings $settingsMock;

    /**
     * Helper method to create Request instances for tests using reflection.
     *
     * @param array<string, string> $headers The request headers.
     * @param array<string, mixed> $body The request body data.
     * @param string $rawBody The raw request body.
     * @return Request The created Request instance.
     */
    private function createRequest(array $headers, array $body, string $rawBody): Request
    {
        $reflection = new \ReflectionClass(Request::class, );
        $constructor = $reflection->getConstructor();
        $constructor->setAccessible(true, );
        $request = $reflection->newInstanceWithoutConstructor();
        $constructor->invoke($request, $headers, $body, $rawBody, );
        return $request;
    }

    /**
     * @return array<string, array{array<string, string>, array<string, mixed>}> The headers and the body.
     */
    public static function foreignWebhooks(): array
    {
        return [
            'signed' => [['x-signature' => 'a-valid-signature-header'], ['state' => 'FULFILL', 'spaceId' => 999]],
            'unsigned' => [[], ['listenerEntityTechnicalName' => 'Transaction', 'spaceId' => 999]],
            'without a space' => [['x-signature' => 'a-valid-signature-header'], ['state' => 'FULFILL']],
        ];
    }

    /**
     * Set up the test fixtures.
     */
    protected function setUp(): void
    {
        $this->sdkProviderMock = $this->createMock(SdkProvider::class, );
        $this->settingsMock = $this->createMock(Settings::class, );
        $this->signatureGatewayMock = $this->createMock(WebhookSignatureGatewayInterface::class, );

        $this->services = [];

        // Route all SDK provider service fetches through the internal services registry.
        $this->sdkProviderMock->method('getService', )
            ->willReturnCallback(function (string $serviceClass): object {
                if (isset($this->services[$serviceClass])) {
                    return $this->services[$serviceClass];
                }
                throw new \InvalidArgumentException("Service not mocked: " . $serviceClass, );
            }, );

        $this->settingsMock->method('getSpaceId', )->willReturn(1234, );

        $this->fetcher = new DefaultStateFetcher(
            $this->sdkProviderMock,
            $this->settingsMock,
            $this->signatureGatewayMock,
        );
    }

    /**
     * Data provider for supported entity types, their SDK service classes and the read operation
     * each service exposes.
     *
     * The operation name is part of the dataset rather than assumed, because this API version has
     * no uniform `read()` method: every service names its own, and the fetcher carries a mapping
     * that has to stay in step with the SDK. Naming them here is what makes a drifted mapping fail
     * a test instead of failing a webhook.
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: string}> The dataset.
     */
    public static function supportedEntitiesProvider(): array
    {
        return [
            'DeliveryIndication' => [
                'DeliveryIndication',
                DeliveryIndicationsService::class,
                'PENDING',
                'getPaymentDeliveryIndicationsId',
            ],
            'ManualTask' => [
                'ManualTask',
                ManualTasksService::class,
                'DONE',
                'getManualTasksId',
            ],
            'Refund' => [
                'Refund',
                RefundsService::class,
                'SUCCESSFUL',
                'getPaymentRefundsId',
            ],
            'Token' => [
                'Token',
                TokensService::class,
                'ACTIVE',
                'getPaymentTokensId',
            ],
            'Transaction' => [
                'Transaction',
                TransactionsService::class,
                'CONFIRMED',
                'getPaymentTransactionsId',
            ],
            'TransactionCompletion' => [
                'TransactionCompletion',
                TransactionCompletionsService::class,
                'SUCCESSFUL',
                'getPaymentTransactionsCompletionsId',
            ],
            'TransactionInvoice' => [
                'TransactionInvoice',
                TransactionInvoicesService::class,
                'PAID',
                'getPaymentTransactionsInvoicesId',
            ],
            'TransactionVoid' => [
                'TransactionVoid',
                TransactionVoidsService::class,
                'SUCCESSFUL',
                'getPaymentTransactionsVoidsId',
            ],
        ];
    }

    /**
     * A shop with several spaces accepts each of them, and the state is read from the webhook's own space.
     */
    public function testAShopCanAcceptSeveralSpaces(): void
    {
        $fetcher = new class ($this->sdkProviderMock, $this->settingsMock, $this->signatureGatewayMock) extends DefaultStateFetcher {
            protected function isConfiguredSpace(int $spaceId): bool
            {
                return in_array($spaceId, [1234, 5678], true);
            }
        };
        $entity = $this->createMock(DefaultStateFetcherTestMockEntity::class);
        $entity->method('getState')->willReturn('FULFILL');
        $service = $this->createMock(TransactionsService::class);
        $service->expects($this->once())->method('getPaymentTransactionsId')->with(567, 5678)->willReturn($entity);
        $this->services[TransactionsService::class] = $service;

        $request = $this->createRequest([], ['listenerEntityTechnicalName' => 'Transaction', 'spaceId' => 5678], '');

        $this->assertSame('FULFILL', $fetcher->fetchState($request, 567));
    }

    /**
     * Another space's webhooks are correctly signed too, so a valid signature is not enough.
     *
     * @param array<string, string> $headers
     * @param array<string, mixed> $body
     */
    #[DataProvider('foreignWebhooks')]
    public function testAWebhookFromAnotherSpaceIsRejected(array $headers, array $body): void
    {
        $this->signatureGatewayMock->method('validate')->willReturn(true);
        $this->sdkProviderMock->expects($this->never())->method('getService');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('which this shop does not use');

        $this->fetcher->fetchState($this->createRequest($headers, $body, 'raw-body-content'), 567);
    }

    /**
     * Verifies that the correct service and read operation are invoked for all supported entities.
     *
     * The service is mocked as it actually is, rather than with an invented `read()` method. That
     * distinction decides which branch of the fetcher runs: adding a method the real class does not
     * have would make its `method_exists()` check pass and exercise a path this API version never
     * takes, leaving the operation-name mapping — the part that actually runs in production —
     * untested.
     *
     * @param string $technicalName The technical name of the entity.
     * @param class-string $serviceClass The SDK service class name.
     * @param string $expectedState The expected return state value.
     * @param string $readOperation The read operation this service exposes.
     */
    #[DataProvider('supportedEntitiesProvider')]
    public function testFetchStateCallsCorrectServiceForSupportedEntities(
        string $technicalName,
        string $serviceClass,
        string $expectedState,
        string $readOperation,
    ): void {
        // --- Arrange ---
        $request = $this->createRequest(
            [],
            ['listenerEntityTechnicalName' => $technicalName, 'spaceId' => 1234,],
            '',
        );

        $mockEntity = $this->createMock(DefaultStateFetcherTestMockEntity::class, );
        $mockEntity->expects($this->once(), )
            ->method('getState', )
            ->willReturn($expectedState, );

        $serviceMock = $this->createMock($serviceClass, );

        // This API takes the entity ID first and the space ID second.
        $serviceMock->expects($this->once(), )
            ->method($readOperation, )
            ->with(567, 1234, )
            ->willReturn($mockEntity, );

        $this->services[$serviceClass] = $serviceMock;

        // --- Act ---
        $state = $this->fetcher->fetchState($request, 567, );

        // --- Assert ---
        $this->assertSame($expectedState, $state, );
    }

    /**
     * @return array<string, array{0: string, 1: class-string, 2: string}>
     */
    public static function sdkReadMethods(): array
    {
        return [
            'PaymentMethodConfiguration' => [
                'PaymentMethodConfiguration',
                PaymentMethodConfigurationsService::class,
                'getPaymentMethodConfigurationsId',
            ],
            'TokenVersion' => [
                'TokenVersion',
                TokenVersionsService::class,
                'getPaymentTokenVersionsId',
            ],
        ];
    }

    /**
     * Verifies that the state of an unsigned webhook is read through the method the SDK service offers.
     *
     * @dataProvider sdkReadMethods
     *
     * @param string $technicalName The technical name of the entity.
     * @param class-string $serviceClass The SDK service class name.
     * @param string $methodName The SDK method that reads the entity.
     */
    public function testFetchStateReadsTheEntityWithTheSdkMethod(
        string $technicalName,
        string $serviceClass,
        string $methodName,
    ): void {
        $entity = $this->createMock(DefaultStateFetcherTestMockEntity::class);
        $entity->method('getState')->willReturn('ACTIVE');

        $service = $this->createMock($serviceClass);
        $service->expects($this->once())->method($methodName)->with(567, 1234)->willReturn($entity);
        $this->services[$serviceClass] = $service;

        $request = $this->createRequest([], ['listenerEntityTechnicalName' => $technicalName, 'spaceId' => 1234], '');

        $this->assertSame('ACTIVE', $this->fetcher->fetchState($request, 567));
    }

    /**
     * Verifies that the signed state is returned when a valid signature exists.
     */
    public function testFetchStateReturnsStateFromSignedPayloadWhenSignatureIsValid(): void
    {
        // --- Arrange ---
        $request = $this->createRequest(
            ['x-signature' => 'a-valid-signature-header',],
            ['state' => 'COMPLETED', 'spaceId' => 1234,],
            'raw-body-content',
        );

        $this->signatureGatewayMock
            ->expects($this->once(), )
            ->method('validate', )
            ->with('a-valid-signature-header', 'raw-body-content', )
            ->willReturn(true, );

        // --- Act ---
        $state = $this->fetcher->fetchState($request, 567, );

        // --- Assert ---
        $this->assertSame('COMPLETED', $state, );
    }

    /**
     * Verifies that an exception is thrown when signature validation fails.
     */
    public function testFetchStateThrowsExceptionWhenSignatureIsInvalid(): void
    {
        // --- Assert ---
        $this->expectException(CommandException::class, );
        $this->expectExceptionMessage('Invalid webhook signature: validation check failed.', );

        // --- Arrange ---
        $request = $this->createRequest(
            ['x-signature' => 'an-invalid-signature-header',],
            ['spaceId' => 1234,],
            'raw-body-content',
        );

        $this->signatureGatewayMock->method('validate', )->willReturn(false, );

        // --- Act ---
        $this->fetcher->fetchState($request, 567, );
    }

    /**
     * Verifies that a correctly signed payload without a state is rejected.
     */
    public function testFetchStateThrowsWhenSignedPayloadHasNoState(): void
    {
        $this->signatureGatewayMock->method('validate', )->willReturn(true, );
        $request = $this->createRequest(['x-signature' => 'a-valid-signature-header',], ['spaceId' => 1234,], 'raw-body-content', );

        $this->expectException(CommandException::class, );
        $this->expectExceptionMessage("Webhook payload is signed but missing 'state' field.", );
        $this->fetcher->fetchState($request, 567, );
    }

    /**
     * Verifies that a gateway failure (e.g. the signing key cannot be fetched) reaches the caller.
     */
    public function testFetchStatePropagatesGatewayFailure(): void
    {
        $failure = new WebhookSignatureValidationException('Webhook signature validation failed.', );
        $this->signatureGatewayMock->method('validate', )->willThrowException($failure, );
        $request = $this->createRequest(['x-signature' => 'a-signature-header',], ['state' => 'COMPLETED', 'spaceId' => 1234,], 'raw-body-content', );

        $this->expectExceptionObject($failure, );
        $this->fetcher->fetchState($request, 567, );
    }

    /**
     * Verifies that an exception is thrown when the technical name is unsupported.
     */
    public function testFetchStateThrowsExceptionWhenTechnicalNameIsUnsupported(): void
    {
        // --- Assert ---
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('Legacy state fetching not supported for entity: UnsupportedEntity');

        // --- Arrange ---
        $request = $this->createRequest(
            [],
            ['listenerEntityTechnicalName' => 'UnsupportedEntity', 'spaceId' => 1234,],
            '',
        );

        // --- Act ---
        $this->fetcher->fetchState($request, 567, );
    }
}

/**
 * Helper interface to represent an SDK entity for mocking state retrieval.
 */
interface DefaultStateFetcherTestMockEntity
{
    /**
     * Retrieves the state of the mocked entity.
     *
     * @return string The state of the entity.
     */
    public function getState(): string;
}
