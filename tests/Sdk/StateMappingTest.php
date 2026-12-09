<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\PaymentMethod\PaymentMethod;
use Wallee\PluginCore\PaymentMethod\State as PaymentMethodState;
use Wallee\PluginCore\Refund\State as RefundState;
use Wallee\PluginCore\Sdk\InvoiceMapperTrait;
use Wallee\PluginCore\Sdk\PaymentMethodMapperTrait;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\TokenMapperTrait;
use Wallee\PluginCore\Sdk\TransactionMapperTrait;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\PaymentMethodGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RefundGateway;
use Wallee\PluginCore\Token\State as TokenState;
use Wallee\PluginCore\Transaction\Invoice\Invoice;
use Wallee\PluginCore\Transaction\Invoice\State as InvoiceState;
use Wallee\PluginCore\Transaction\State as TransactionState;
use Wallee\PluginCore\Transaction\Transaction;
use Wallee\Sdk\Model\CreationEntityState as SdkCreationEntityState;
use Wallee\Sdk\Model\PaymentMethodConfiguration as SdkPaymentMethodConfiguration;
use Wallee\Sdk\Model\PaymentMethodConfigurationSearchResponse as SdkPaymentMethodConfigurationSearchResponse;
use Wallee\Sdk\Model\Refund as SdkRefund;
use Wallee\Sdk\Model\RefundState as SdkRefundState;
use Wallee\Sdk\Model\Token as SdkToken;
use Wallee\Sdk\Model\Transaction as SdkTransaction;
use Wallee\Sdk\Model\TransactionInvoice as SdkTransactionInvoice;
use Wallee\Sdk\Model\TransactionInvoiceState as SdkTransactionInvoiceState;
use Wallee\Sdk\Model\TransactionState as SdkTransactionState;
use Wallee\Sdk\Service\PaymentMethodConfigurationsService as SdkPaymentMethodConfigurationService;
use Wallee\Sdk\Service\RefundsService as SdkRefundService;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\WebhookManagementGateway;
use Wallee\PluginCore\Webhook\State as WebhookUrlState;
use Wallee\Sdk\Model\WebhookUrl as SdkWebhookUrl;
use Wallee\Sdk\Model\WebhookURLSearchResponse as SdkWebhookUrlSearchResponse;
use Wallee\Sdk\Service\WebhookListenersService as SdkWebhookListenerService;
use Wallee\Sdk\Service\WebhookURLsService as SdkWebhookUrlService;

/**
 * Every state the API reports maps to the domain case of the same name, and a
 * state the domain does not know maps to the fallback that cannot trigger money
 * movement or fulfilment, with a warning carrying the raw value.
 *
 * The data providers iterate the SDK's allowable values, so a state added to the
 * API fails here until the domain enum models it.
 */
class StateMappingTest extends TestCase
{
    private const UNKNOWN = 'SOMETHING_NEW';

    private MockObject|LoggerInterface $logger;

    private function expectUnknownStateWarning(string $entity, string $idKey, int $id): void
    {
        $this->logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains("Unknown {$entity} state"),
                $this->callback(function (array $context) use ($idKey, $id): bool {
                    $this->assertSame(self::UNKNOWN, $context['state']);
                    $this->assertSame($id, $context[$idKey]);

                    return true;
                }),
            );
    }

    private function mapInvoice(string $state): Invoice
    {
        $sdkInvoice = new SdkTransactionInvoice();
        $sdkInvoice->setId(7);
        $sdkInvoice->setLinkedSpaceId(1);
        $sdkInvoice->setState($state);

        $mapper = new class ($this->logger) {
            use DomainLoggerTrait;
            use InvoiceMapperTrait;

            public function __construct(LoggerInterface $logger)
            {
                $this->initializeLogger($logger);
            }

            public function map(SdkTransactionInvoice $sdkInvoice): Invoice
            {
                return $this->mapToInvoice($sdkInvoice);
            }
        };

        return $mapper->map($sdkInvoice);
    }

    private function mapTransaction(string $state): Transaction
    {
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId(7);
        $sdkTransaction->setLinkedSpaceId(1);
        $sdkTransaction->setState($state);

        $mapper = new class ($this->logger) {
            use DomainLoggerTrait;
            use TransactionMapperTrait;

            public function __construct(LoggerInterface $logger)
            {
                $this->initializeLogger($logger);
            }

            public function map(SdkTransaction $sdkTransaction): Transaction
            {
                return $this->mapToTransaction($sdkTransaction);
            }
        };

        return $mapper->map($sdkTransaction);
    }

    /**
     * @param array<mixed> $values
     * @return array<string, array{0: string}>
     */
    private static function named(array $values): array
    {
        $named = [];
        foreach ($values as $value) {
            $named[(string) $value] = [(string) $value];
        }

        return $named;
    }

    private function paymentMethodMapper(): object
    {
        return new class ($this->logger) {
            use DomainLoggerTrait;
            use PaymentMethodMapperTrait;

            public function __construct(LoggerInterface $logger)
            {
                $this->initializeLogger($logger);
            }

            public function map(SdkPaymentMethodConfiguration $config): PaymentMethod
            {
                return $this->mapToPaymentMethod($config);
            }
        };
    }

    private function readRefund(string $state): RefundState
    {
        $sdkRefund = new SdkRefund();
        $sdkRefund->setId(7);
        $sdkRefund->setAmount(10.0);
        $sdkRefund->setExternalId('ext-7');
        $sdkRefund->setState($state);
        $sdkTransaction = new SdkTransaction();
        $sdkTransaction->setId(2);
        $sdkRefund->setTransaction($sdkTransaction);

        $refundService = $this->createMock(SdkRefundService::class);
        $refundService->method('getPaymentRefundsId')->willReturn($sdkRefund);
        $sdkProvider = $this->createMock(SdkProvider::class);
        $sdkProvider->method('getService')->willReturn($refundService);

        return (new RefundGateway($sdkProvider, $this->logger))->findById(1, 7)->state;
    }

    private function readWebhookUrlState(string $state): WebhookUrlState
    {
        $sdkUrl = new SdkWebhookUrl();
        $sdkUrl->setId(7);
        $sdkUrl->setName('URL 7');
        $sdkUrl->setUrl('https://shop.test/webhook');
        $sdkUrl->setState($state);

        $urlService = $this->createMock(SdkWebhookUrlService::class);
        $urlService->method('getWebhooksUrlsSearch')->willReturn(new SdkWebhookUrlSearchResponse(['data' => [$sdkUrl], 'has_more' => false]));
        $sdkProvider = $this->createMock(SdkProvider::class);
        $sdkProvider->method('getService')->willReturnMap([
            [SdkWebhookUrlService::class, $urlService],
            [SdkWebhookListenerService::class, $this->createMock(SdkWebhookListenerService::class)],
        ]);

        $webhookUrl = (new WebhookManagementGateway($sdkProvider, $this->logger))->getWebhookUrls(1, $state)->first();
        $this->assertNotNull($webhookUrl);

        return $webhookUrl->state;
    }

    private function sdkConfiguration(int $id, string $state): SdkPaymentMethodConfiguration
    {
        $config = new SdkPaymentMethodConfiguration();
        $config->setId($id);
        $config->setLinkedSpaceId(1);
        $config->setState($state);
        $config->setResolvedTitle(['en-US' => "Method {$id}"]);
        $config->setSortOrder($id);

        return $config;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sdkCreationEntityStates(): array
    {
        return self::named(SdkCreationEntityState::getAllowableEnumValues());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sdkInvoiceStates(): array
    {
        return self::named(SdkTransactionInvoiceState::getAllowableEnumValues());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sdkRefundStates(): array
    {
        return self::named(SdkRefundState::getAllowableEnumValues());
    }

    private function sdkToken(string $state): SdkToken
    {
        $sdkToken = new SdkToken();
        $sdkToken->setId(7);
        $sdkToken->setLinkedSpaceId(1);
        $sdkToken->setState($state);

        return $sdkToken;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sdkTransactionStates(): array
    {
        return self::named(SdkTransactionState::getAllowableEnumValues());
    }

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    #[DataProvider('sdkInvoiceStates')]
    public function testEveryInvoiceStateMapsToTheSameName(string $sdkState): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->assertSame($sdkState, $this->mapInvoice($sdkState)->state->value);
    }

    #[DataProvider('sdkCreationEntityStates')]
    public function testEveryPaymentMethodStateMapsToTheSameName(string $sdkState): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->assertSame($sdkState, $this->paymentMethodMapper()->map($this->sdkConfiguration(7, $sdkState))->state->value);
    }

    #[DataProvider('sdkRefundStates')]
    public function testEveryRefundStateMapsToTheSameName(string $sdkState): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->assertSame($sdkState, $this->readRefund($sdkState)->value);
    }

    #[DataProvider('sdkCreationEntityStates')]
    public function testEveryTokenStateMapsToTheSameName(string $sdkState): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->assertSame($sdkState, $this->tokenMapper()->map($this->sdkToken($sdkState))->state->value);
    }

    #[DataProvider('sdkTransactionStates')]
    public function testEveryTransactionStateMapsToTheSameName(string $sdkState): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->assertSame($sdkState, $this->mapTransaction($sdkState)->state->value);
    }

    #[DataProvider('sdkCreationEntityStates')]
    public function testEveryWebhookUrlStateMapsToTheSameName(string $sdkState): void
    {
        $this->logger->expects($this->never())->method('warning');

        $this->assertSame($sdkState, $this->readWebhookUrlState($sdkState)->value);
    }

    public function testPaymentMethodListKeepsTheOthersWhenOneStateIsUnknown(): void
    {
        $service = $this->createMock(SdkPaymentMethodConfigurationService::class);
        $response = new SdkPaymentMethodConfigurationSearchResponse();
        $response->setData([
            $this->sdkConfiguration(1, SdkCreationEntityState::ACTIVE),
            $this->sdkConfiguration(2, self::UNKNOWN),
            $this->sdkConfiguration(3, SdkCreationEntityState::ACTIVE),
        ]);
        $response->setHasMore(false);
        $service->method('getPaymentMethodConfigurationsSearch')->willReturn($response);
        $sdkProvider = $this->createMock(SdkProvider::class);
        $sdkProvider->method('getService')->willReturn($service);
        $this->expectUnknownStateWarning('payment method configuration', 'paymentMethodId', 2);

        $methods = (new PaymentMethodGateway($sdkProvider, $this->logger))->fetchBySpaceId(1);

        $this->assertSame(
            [1 => 'ACTIVE', 2 => 'INACTIVE', 3 => 'ACTIVE'],
            array_combine(
                array_map(static fn (PaymentMethod $method): int => $method->id, $methods->all()),
                array_map(static fn (PaymentMethod $method): string => $method->state->value, $methods->all()),
            ),
        );
    }

    public function testTransactionInCreateIsReportedAsCreate(): void
    {
        $this->assertSame(TransactionState::CREATE, $this->mapTransaction(SdkTransactionState::CREATE)->state);
    }

    public function testUnknownInvoiceStateIsCreateAndLogged(): void
    {
        $this->expectUnknownStateWarning('invoice', 'invoiceId', 7);

        $this->assertSame(InvoiceState::CREATE, $this->mapInvoice(self::UNKNOWN)->state);
    }

    public function testUnknownPaymentMethodStateIsInactiveAndLogged(): void
    {
        $this->expectUnknownStateWarning('payment method configuration', 'paymentMethodId', 7);

        $paymentMethod = $this->paymentMethodMapper()->map($this->sdkConfiguration(7, self::UNKNOWN));

        $this->assertSame(PaymentMethodState::INACTIVE, $paymentMethod->state);
    }

    public function testUnknownRefundStateIsPendingAndLogged(): void
    {
        $this->expectUnknownStateWarning('refund', 'refundId', 7);

        $this->assertSame(RefundState::PENDING, $this->readRefund(self::UNKNOWN));
    }

    public function testUnknownTokenStateIsInactiveAndLogged(): void
    {
        $this->expectUnknownStateWarning('token', 'tokenId', 7);

        $token = $this->tokenMapper()->map($this->sdkToken(self::UNKNOWN));

        $this->assertSame(TokenState::INACTIVE, $token->state);
        $this->assertFalse($token->isChargeable());
    }

    public function testUnknownTransactionStateIsPendingAndLogged(): void
    {
        $this->expectUnknownStateWarning('transaction', 'transactionId', 7);

        $this->assertSame(TransactionState::PENDING, $this->mapTransaction(self::UNKNOWN)->state);
    }

    public function testUnknownWebhookUrlStateIsInactiveAndLogged(): void
    {
        $this->expectUnknownStateWarning('webhook URL', 'webhookUrlId', 7);

        $this->assertSame(WebhookUrlState::INACTIVE, $this->readWebhookUrlState(self::UNKNOWN));
    }

    private function tokenMapper(): object
    {
        return new class ($this->logger) {
            use DomainLoggerTrait;
            use TokenMapperTrait;

            public function __construct(LoggerInterface $logger)
            {
                $this->initializeLogger($logger);
            }

            public function map(SdkToken $sdkToken): \Wallee\PluginCore\Token\Token
            {
                return $this->mapToToken($sdkToken);
            }
        };
    }
}
