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
use Wallee\Sdk\Service\DeliveryIndicationService;
use Wallee\Sdk\Service\ManualTaskService;
use Wallee\Sdk\Service\PaymentMethodConfigurationService;
use Wallee\Sdk\Service\RefundService;
use Wallee\Sdk\Service\TokenService;
use Wallee\Sdk\Service\TokenVersionService;
use Wallee\Sdk\Service\TransactionCompletionService;
use Wallee\Sdk\Service\TransactionInvoiceService;
use Wallee\Sdk\Service\TransactionService;
use Wallee\Sdk\Service\TransactionVoidService;

/**
 * Unit tests for the DefaultStateFetcher class.
 */
class DefaultStateFetcherTest extends TestCase
{
    private DefaultStateFetcher $fetcher;

    private SdkProvider $sdkProviderMock;

    /**
     * Registry of service class name to its mock instance.
     *
     * @var array<string, object>
     */
    private array $services = [];

    private Settings $settingsMock;
    private WebhookSignatureGatewayInterface $signatureGatewayMock;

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
     * Data provider for supported entity types and their corresponding SDK service classes.
     *
     * @return array<string, array{0: string, 1: string, 2: string}> The dataset.
     */
    public static function supportedEntitiesProvider(): array
    {
        return [
            'DeliveryIndication' => [
                'DeliveryIndication',
                DeliveryIndicationService::class,
                'PENDING',
            ],
            'ManualTask' => [
                'ManualTask',
                ManualTaskService::class,
                'DONE',
            ],
            'PaymentMethodConfiguration' => [
                'PaymentMethodConfiguration',
                PaymentMethodConfigurationService::class,
                'ACTIVE',
            ],
            'Refund' => [
                'Refund',
                RefundService::class,
                'SUCCESSFUL',
            ],
            'Token' => [
                'Token',
                TokenService::class,
                'ACTIVE',
            ],
            'TokenVersion' => [
                'TokenVersion',
                TokenVersionService::class,
                'ACTIVE',
            ],
            'Transaction' => [
                'Transaction',
                TransactionService::class,
                'CONFIRMED',
            ],
            'TransactionCompletion' => [
                'TransactionCompletion',
                TransactionCompletionService::class,
                'SUCCESSFUL',
            ],
            'TransactionInvoice' => [
                'TransactionInvoice',
                TransactionInvoiceService::class,
                'PAID',
            ],
            'TransactionVoid' => [
                'TransactionVoid',
                TransactionVoidService::class,
                'SUCCESSFUL',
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
        $service = $this->createMock(TransactionService::class);
        $service->expects($this->once())->method('read')->with(5678, 567)->willReturn($entity);
        $this->services[TransactionService::class] = $service;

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
     * Verifies that the correct service is invoked to fetch state for all supported entities.
     *
     * @dataProvider supportedEntitiesProvider
     *
     * @param string $technicalName The technical name of the entity.
     * @param class-string $serviceClass The SDK service class name.
     * @param string $expectedState The expected return state value.
     */
    public function testFetchStateCallsCorrectServiceForSupportedEntities(
        string $technicalName,
        string $serviceClass,
        string $expectedState,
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
        $serviceMock->expects($this->once(), )
            ->method('read', )
            ->with(1234, 567, )
            ->willReturn($mockEntity, );

        $this->services[$serviceClass] = $serviceMock;

        // --- Act ---
        $state = $this->fetcher->fetchState($request, 567, );

        // --- Assert ---
        $this->assertSame($expectedState, $state, );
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
