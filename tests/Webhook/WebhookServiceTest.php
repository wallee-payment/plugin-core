<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Webhook;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Transaction\State as TransactionState;
use Wallee\PluginCore\Webhook\Enum\WebhookListener;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerInterface;
use Wallee\PluginCore\Webhook\Listener\WebhookListenerRegistry;
use Wallee\PluginCore\Webhook\State;
use Wallee\PluginCore\Webhook\WebhookConfig;
use Wallee\PluginCore\Webhook\WebhookListener as WebhookListenerDto;
use Wallee\PluginCore\Webhook\WebhookListenerCollection;
use Wallee\PluginCore\Webhook\WebhookManagementGatewayInterface;
use Wallee\PluginCore\Webhook\WebhookService;
use Wallee\PluginCore\Webhook\WebhookUrl;
use Wallee\PluginCore\Webhook\WebhookUrlCollection;

/**
 * Class WebhookServiceTest
 *
 * Tests the WebhookService logic.
 */
class WebhookServiceTest extends TestCase
{
    private const NEW_ADDRESS = 'https://new.shop.test/webhook';

    private LoggerInterface|MockObject $logger;
    private WebhookManagementGatewayInterface|MockObject $managementGateway;
    private WebhookService $service;

    /**
     * Expects the "Webhook sync completed." entry with the given counts and signature choice.
     */
    private function expectSyncSummary(int $created, int $recreated, int $skipped, bool $payloadSignatureEnabled): void
    {
        $this->logger->expects($this->once())
            ->method('info')
            ->with($this->stringContains('Webhook sync completed.'), $this->callback(
                function (array $context) use ($created, $recreated, $skipped, $payloadSignatureEnabled): bool {
                    $this->assertSame($created, $context['created']);
                    $this->assertSame($recreated, $context['recreated']);
                    $this->assertSame($skipped, $context['skipped']);
                    $this->assertSame($payloadSignatureEnabled, $context['payloadSignatureEnabled']);

                    return true;
                },
            ));
    }

    /**
     * The given URLs are the space's active ones; only active URLs may be asked for.
     */
    private function givenActiveUrls(WebhookUrl ...$urls): void
    {
        $this->managementGateway->expects($this->once())->method('getWebhookUrls')
            ->with(123, 'ACTIVE')
            ->willReturn(new WebhookUrlCollection(...$urls));
    }

    /**
     * The URL already exists, with a signed transaction listener and an unsigned refund listener.
     */
    private function givenExistingListeners(): void
    {
        $this->managementGateway->method('getWebhookUrls')
            ->willReturn(new WebhookUrlCollection(new WebhookUrl(99, 'Shop', 'https://shop.test/webhook', State::ACTIVE)));
        $this->managementGateway->method('getWebhookListeners')->with(123, 99)->willReturn(new WebhookListenerCollection(
            new WebhookListenerDto(10, 'Shop TRANSACTION', WebhookListener::TRANSACTION->value, ['AUTHORIZED'], payloadSignatureEnabled: true),
            new WebhookListenerDto(11, 'Shop REFUND', WebhookListener::REFUND->value, ['SUCCESSFUL']),
        ));
    }

    /**
     * The URL already has a transaction and a refund listener.
     */
    private function givenListenersOn(int $urlId): void
    {
        $this->managementGateway->method('getWebhookListeners')->with(123, $urlId)->willReturn(new WebhookListenerCollection(
            new WebhookListenerDto(10, 'Store 7 Transaction', WebhookListener::TRANSACTION->value, ['AUTHORIZED']),
            new WebhookListenerDto(11, 'Store 7 Refund', WebhookListener::REFUND->value, ['SUCCESSFUL']),
        ));
    }

    private function listenerDto(int $id): WebhookListenerDto
    {
        return new WebhookListenerDto($id, 'Store 7 listener', WebhookListener::DELIVERY_INDICATION->value, ['MANUAL_CHECK_REQUIRED']);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function payloadSignatureProvider(): array
    {
        return ['switch on' => [true], 'switch off' => [false]];
    }

    /**
     * Registry with listeners for transactions, refunds and delivery indications.
     */
    private function registry(): WebhookListenerRegistry
    {
        $registry = new WebhookListenerRegistry();
        $listener = $this->createMock(WebhookListenerInterface::class);
        $registry->addListener(WebhookListener::TRANSACTION, 'AUTHORIZED', $listener);
        $registry->addListener(WebhookListener::REFUND, 'SUCCESSFUL', $listener);
        $registry->addListener(WebhookListener::DELIVERY_INDICATION, 'MANUAL_CHECK_REQUIRED', $listener);

        return $registry;
    }

    protected function setUp(): void
    {
        $this->managementGateway = $this->createMock(WebhookManagementGatewayInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);

        $this->service = new WebhookService(
            $this->managementGateway,
            $this->logger,
        );
    }

    /**
     * Test createWebhookListener delegation.
     */
    public function testCreateWebhookListener(): void
    {
        $spaceId = 123;
        $urlId = 99;
        $entityEnum = WebhookListener::TRANSACTION;
        $eventStates = ['active'];
        $name = 'Listener';
        $expectedListener = new WebhookListenerDto(100, $name, $entityEnum->value, $eventStates);

        $this->managementGateway->expects($this->once())
            ->method('createListener')
            ->with($spaceId, $urlId, $entityEnum, $eventStates, $name)
            ->willReturn($expectedListener);

        $result = $this->service->createWebhookListener($spaceId, $urlId, $entityEnum, $eventStates, $name);
        $this->assertSame($expectedListener, $result);
    }

    public function testCreateWebhookListenerIsSignedByDefault(): void
    {
        $this->managementGateway->expects($this->once())
            ->method('createListener')
            ->with(123, 99, WebhookListener::TRANSACTION, ['AUTHORIZED'], 'Listener', false, true)
            ->willReturn(new WebhookListenerDto(100, 'Listener', WebhookListener::TRANSACTION->value, ['AUTHORIZED'], payloadSignatureEnabled: true));

        $this->service->createWebhookListener(123, 99, WebhookListener::TRANSACTION, ['AUTHORIZED'], 'Listener');
    }

    /**
     * Test createWebhookUrl delegation.
     */
    public function testCreateWebhookUrl(): void
    {
        $spaceId = 123;
        $url = 'https://example.com/webhook';
        $name = 'Test Webhook';
        $expectedUrl = new WebhookUrl(99, $name, $url, State::ACTIVE);

        $this->managementGateway->expects($this->once())
            ->method('createUrl')
            ->with($spaceId, $url, $name)
            ->willReturn($expectedUrl);

        $result = $this->service->createWebhookUrl($spaceId, $url, $name);
        $this->assertSame($expectedUrl, $result);
    }

    /**
     * Test deleteWebhookListener delegation.
     */
    public function testDeleteWebhookListener(): void
    {
        $spaceId = 123;
        $listenerId = 100;

        $this->managementGateway->expects($this->once())
            ->method('deleteListener')
            ->with($spaceId, $listenerId);

        $this->service->deleteWebhookListener($spaceId, $listenerId);
    }

    /**
     * Test deleteWebhookUrl delegation.
     */
    public function testDeleteWebhookUrl(): void
    {
        $spaceId = 123;
        $urlId = 99;

        $this->managementGateway->expects($this->once())
            ->method('deleteUrl')
            ->with($spaceId, $urlId);

        $this->service->deleteWebhookUrl($spaceId, $urlId);
    }

    /**
     * Test cascade deletion logic in deleteWebhookUrl.
     */
    public function testDeleteWebhookUrlWithCascade(): void
    {
        $spaceId = 123;
        $urlId = 99;

        // Use proper DTOs for the return value
        $listener1 = new WebhookListenerDto(101, 'L1', 1, [], );
        $listener2 = new WebhookListenerDto(102, 'L2', 1, [], );
        $expectedCollection = new WebhookListenerCollection($listener1, $listener2, );

        $this->managementGateway->expects($this->once())
            ->method('getWebhookListeners')
            ->with($spaceId, $urlId, )
            ->willReturn($expectedCollection);

        // Expect deleteListener to be called twice with specific IDs
        $this->managementGateway->expects($this->exactly(2))
            ->method('deleteListener')
            ->willReturnCallback(function (int $sId, int $lId) use ($spaceId): void {
                static $index = 0;
                $expectedIds = [101, 102];
                $this->assertEquals($spaceId, $sId);
                $this->assertEquals($expectedIds[$index], $lId);
                $index++;
            });

        // Expect deleteUrl to be called once
        $this->managementGateway->expects($this->once())
            ->method('deleteUrl')
            ->with($spaceId, $urlId);

        $result = $this->service->deleteWebhookUrl($spaceId, $urlId, true);
        $this->assertEquals(2, $result);
    }

    /**
     * Test getWebhookUrls delegates to gateway with provided state.
     */
    public function testGetWebhookUrls(): void
    {
        $spaceId = 123;
        $state = 'INACTIVE';
        $expectedUrls = [new WebhookUrl(1, 'Test', 'url', State::ACTIVE),];
        $expectedCollection = new WebhookUrlCollection(...$expectedUrls, );

        $this->managementGateway->expects($this->once())
            ->method('getWebhookUrls')
            ->with($spaceId, $state, )
            ->willReturn($expectedCollection);

        $result = $this->service->getWebhookUrls($spaceId, $state, );
        $this->assertSame($expectedCollection, $result, );
    }

    /**
     * Test successful installation flow.
     */
    public function testInstallWebhook(): void
    {
        $spaceId = 123;
        $config = new WebhookConfig(
            'https://example.com/webhook',
            'Test Webhook',
            WebhookListener::TRANSACTION,
            [TransactionState::AUTHORIZED->value],
        );

        $this->managementGateway->expects($this->once())
            ->method('createUrl')
            ->with($spaceId, $config->url, $config->name)
            ->willReturn(new WebhookUrl(99, $config->name, $config->url, State::ACTIVE));

        // Updated expectation: pass enum object and array
        $this->managementGateway->expects($this->once())
            ->method('createListener')
            ->with($spaceId, 99, $config->entity, $config->eventStates, $config->name, false, true)
            ->willReturn(new WebhookListenerDto(100, $config->name, $config->entity->value, $config->eventStates));

        $this->logger->expects($this->atLeastOnce())
            ->method('debug');

        $result = $this->service->installWebhook($spaceId, $config);

        $this->assertSame(99, $result->id);
        $this->assertSame($config->url, $result->url);
    }

    public function testInstallWebhookAppliesTheConfigsSignatureChoice(): void
    {
        $config = new WebhookConfig('https://shop.test/webhook', 'Shop', WebhookListener::TRANSACTION, ['AUTHORIZED'], payloadSignatureEnabled: false);

        $this->managementGateway->method('createUrl')->willReturn(new WebhookUrl(99, 'Shop', 'https://shop.test/webhook', State::ACTIVE));
        $this->managementGateway->expects($this->once())
            ->method('createListener')
            ->with(123, 99, WebhookListener::TRANSACTION, ['AUTHORIZED'], 'Shop', false, false)
            ->willReturn(new WebhookListenerDto(100, 'Shop', WebhookListener::TRANSACTION->value, ['AUTHORIZED']));

        $this->service->installWebhook(123, $config);
    }

    #[DataProvider('payloadSignatureProvider')]
    public function testSetWebhookListenerPayloadSignatureDelegatesToTheGateway(bool $enabled): void
    {
        $expected = new WebhookListenerDto(11, 'Shop REFUND', WebhookListener::REFUND->value, ['SUCCESSFUL'], payloadSignatureEnabled: $enabled);

        $this->managementGateway->expects($this->once())
            ->method('setListenerPayloadSignature')
            ->with(123, 11, $enabled)
            ->willReturn($expected);

        $this->assertSame($expected, $this->service->setWebhookListenerPayloadSignature(123, 11, $enabled));
    }

    public function testSynchronizeWebhooksAppliesTheSignatureChoiceToCreatedAndRecreatedListeners(): void
    {
        $this->givenExistingListeners();

        $this->managementGateway->expects($this->exactly(2))->method('deleteListener');
        $this->managementGateway->expects($this->exactly(3))
            ->method('createListener')
            ->willReturnCallback(function (int $spaceId, int $urlId, WebhookListener $entity, array $states, string $name, bool $notifyEveryChange, bool $payloadSignatureEnabled): WebhookListenerDto {
                $this->assertFalse($payloadSignatureEnabled);

                return new WebhookListenerDto(50, $name, $entity->value, $states);
            });
        $this->managementGateway->expects($this->never())->method('setListenerPayloadSignature');

        $this->expectSyncSummary(created: 1, recreated: 2, skipped: 0, payloadSignatureEnabled: false);

        $this->service->synchronizeWebhooks(123, 'https://shop.test/webhook', 'Shop', $this->registry(), force: true, payloadSignatureEnabled: false);
    }

    public function testSynchronizeWebhooksCreatesSignedListenersByDefaultAndLeavesKeptOnesUntouched(): void
    {
        $this->givenExistingListeners();

        // Only the missing delivery indication listener is created, signed. The kept ones,
        // signed or not, are neither updated nor recreated.
        $this->managementGateway->expects($this->once())
            ->method('createListener')
            ->with(123, 99, WebhookListener::DELIVERY_INDICATION, ['MANUAL_CHECK_REQUIRED'], 'Shop DeliveryIndication', false, true)
            ->willReturn(new WebhookListenerDto(50, 'Shop DeliveryIndication', WebhookListener::DELIVERY_INDICATION->value, ['MANUAL_CHECK_REQUIRED'], payloadSignatureEnabled: true));
        $this->managementGateway->expects($this->never())->method('setListenerPayloadSignature');
        $this->managementGateway->expects($this->never())->method('updateListener');
        $this->managementGateway->expects($this->never())->method('deleteListener');

        $this->expectSyncSummary(created: 1, recreated: 0, skipped: 2, payloadSignatureEnabled: true);

        $this->service->synchronizeWebhooks(123, 'https://shop.test/webhook', 'Shop', $this->registry());
    }

    public function testSynchronizeWebhooksLeavesOutTheCreateState(): void
    {
        $registry = new WebhookListenerRegistry();
        $listener = $this->createMock(WebhookListenerInterface::class);
        foreach (['CREATE', 'PENDING', 'AUTHORIZED'] as $state) {
            $registry->addListener(WebhookListener::TRANSACTION, $state, $listener);
        }
        // Registered only for CREATE: the processor can record it, but there is nothing to subscribe to.
        $registry->addListener(WebhookListener::REFUND, 'CREATE', $listener);

        $this->managementGateway->method('getWebhookUrls')
            ->willReturn(new WebhookUrlCollection(new WebhookUrl(99, 'Shop', 'https://shop.test/webhook', State::ACTIVE)));
        $this->managementGateway->method('getWebhookListeners')->willReturn(new WebhookListenerCollection());

        $this->managementGateway->expects($this->once())
            ->method('createListener')
            ->with(123, 99, WebhookListener::TRANSACTION, ['PENDING', 'AUTHORIZED'])
            ->willReturn(new WebhookListenerDto(50, 'Shop Transaction', WebhookListener::TRANSACTION->value, ['PENDING', 'AUTHORIZED']));

        $this->service->synchronizeWebhooks(123, 'https://shop.test/webhook', 'Shop', $registry);
    }

    public function testSyncMatchingByNameChangesNoneOfSeveralUrlsWithThatNameAndCreatesANewOne(): void
    {
        $this->givenActiveUrls(
            new WebhookUrl(97, 'Store 7', 'https://a.shop.test/webhook', State::ACTIVE),
            new WebhookUrl(98, 'Store 7', 'https://b.shop.test/webhook', State::ACTIVE),
        );
        $this->managementGateway->method('getWebhookListeners')->with(123, 200)->willReturn(new WebhookListenerCollection());

        $this->managementGateway->expects($this->never())->method('updateUrl');
        $this->managementGateway->expects($this->once())->method('createUrl')
            ->with(123, self::NEW_ADDRESS, 'Store 7')
            ->willReturn(new WebhookUrl(200, 'Store 7', self::NEW_ADDRESS, State::ACTIVE));
        $this->managementGateway->expects($this->exactly(3))->method('createListener')
            ->with(123, 200)
            ->willReturn($this->listenerDto(50));
        $this->logger->expects($this->once())->method('warning')
            ->with($this->stringContains('Several active webhook URLs share this name'), $this->callback(
                fn (array $context): bool => $context['webhookUrlIds'] === [97, 98],
            ));

        $this->service->synchronizeWebhooks(123, self::NEW_ADDRESS, 'Store 7', $this->registry(), matchUrlByName: true);
    }

    public function testSyncMatchingByNameCreatesANewUrlWhenNothingMatches(): void
    {
        $this->givenActiveUrls(new WebhookUrl(98, 'Store 8', 'https://other.shop.test/webhook', State::ACTIVE));
        $this->managementGateway->method('getWebhookListeners')->with(123, 200)->willReturn(new WebhookListenerCollection());

        $this->managementGateway->expects($this->never())->method('updateUrl');
        $this->managementGateway->expects($this->once())->method('createUrl')
            ->with(123, self::NEW_ADDRESS, 'Store 7')
            ->willReturn(new WebhookUrl(200, 'Store 7', self::NEW_ADDRESS, State::ACTIVE));
        $this->managementGateway->method('createListener')->willReturn($this->listenerDto(50));
        $this->logger->expects($this->never())->method('warning');

        $this->service->synchronizeWebhooks(123, self::NEW_ADDRESS, 'Store 7', $this->registry(), matchUrlByName: true);
    }

    public function testSyncMatchingByNameMovesTheUrlToTheNewAddressAndKeepsItsListeners(): void
    {
        $this->givenActiveUrls(new WebhookUrl(98, 'Store 7', 'https://old.shop.test/webhook', State::ACTIVE));
        $this->givenListenersOn(98);

        $this->managementGateway->expects($this->once())->method('updateUrl')
            ->with(123, 98, self::NEW_ADDRESS)
            ->willReturn(new WebhookUrl(98, 'Store 7', self::NEW_ADDRESS, State::ACTIVE));
        $this->managementGateway->expects($this->never())->method('createUrl');
        // The transaction and refund listeners are kept; only the missing one is created, on the moved URL.
        $this->managementGateway->expects($this->never())->method('deleteListener');
        $this->managementGateway->expects($this->once())->method('createListener')
            ->with(123, 98, WebhookListener::DELIVERY_INDICATION)
            ->willReturn($this->listenerDto(50));

        $infos = [];
        $this->logger->method('info')->willReturnCallback(function (string $message, array $context) use (&$infos): void {
            $infos[] = [$message, $context];
        });

        $this->service->synchronizeWebhooks(123, self::NEW_ADDRESS, 'Store 7', $this->registry(), matchUrlByName: true);

        $this->assertStringContainsString('Webhook URL address changed', $infos[0][0]);
        $this->assertSame('https://old.shop.test/webhook', $infos[0][1]['oldUrl']);
        $this->assertSame(self::NEW_ADDRESS, $infos[0][1]['newUrl']);
        $this->assertSame(2, $infos[1][1]['skipped']);
    }

    public function testSyncMatchingByNameRecreatesTheMovedUrlsListenersOnlyWhenForced(): void
    {
        $this->givenActiveUrls(new WebhookUrl(98, 'Store 7', 'https://old.shop.test/webhook', State::ACTIVE));
        $this->givenListenersOn(98);

        $this->managementGateway->expects($this->once())->method('updateUrl')
            ->willReturn(new WebhookUrl(98, 'Store 7', self::NEW_ADDRESS, State::ACTIVE));
        $this->managementGateway->expects($this->exactly(2))->method('deleteListener');
        $this->managementGateway->expects($this->exactly(3))->method('createListener')
            ->with(123, 98)
            ->willReturn($this->listenerDto(50));

        $this->service->synchronizeWebhooks(123, self::NEW_ADDRESS, 'Store 7', $this->registry(), force: true, matchUrlByName: true);
    }

    public function testSyncMatchingByNameReusesAUrlWithTheSameAddressWithoutUpdatingIt(): void
    {
        $this->givenActiveUrls(
            new WebhookUrl(98, 'Store 7', 'https://old.shop.test/webhook', State::ACTIVE),
            new WebhookUrl(99, 'Other name', self::NEW_ADDRESS, State::ACTIVE),
        );
        $this->givenListenersOn(99);

        $this->managementGateway->expects($this->never())->method('updateUrl');
        $this->managementGateway->expects($this->never())->method('createUrl');
        $this->managementGateway->expects($this->once())->method('createListener')
            ->with(123, 99, WebhookListener::DELIVERY_INDICATION)
            ->willReturn($this->listenerDto(50));

        $this->service->synchronizeWebhooks(123, self::NEW_ADDRESS, 'Store 7', $this->registry(), matchUrlByName: true);
    }

    public function testSyncWithoutMatchingByNameIgnoresAUrlWithTheSameNameAndCreatesANewOne(): void
    {
        $this->givenActiveUrls(new WebhookUrl(98, 'Store 7', 'https://old.shop.test/webhook', State::ACTIVE));
        $this->managementGateway->method('getWebhookListeners')->with(123, 200)->willReturn(new WebhookListenerCollection());

        $this->managementGateway->expects($this->never())->method('updateUrl');
        $this->managementGateway->expects($this->once())->method('createUrl')
            ->with(123, self::NEW_ADDRESS, 'Store 7')
            ->willReturn(new WebhookUrl(200, 'Store 7', self::NEW_ADDRESS, State::ACTIVE));
        $this->managementGateway->method('createListener')->willReturn($this->listenerDto(50));
        $this->logger->expects($this->never())->method('warning');

        $this->service->synchronizeWebhooks(123, self::NEW_ADDRESS, 'Store 7', $this->registry());
    }

    /**
     * Test successful uninstallation flow.
     */
    public function testUninstallWebhook(): void
    {
        $spaceId = 123;
        $urlId = 99;
        $listenerId = 100;

        $this->managementGateway->expects($this->once())
            ->method('deleteListener')
            ->with($spaceId, $listenerId);

        $this->managementGateway->expects($this->once())
            ->method('deleteUrl')
            ->with($spaceId, $urlId);

        $this->service->uninstallWebhook($spaceId, $urlId, $listenerId);
    }

    /**
     * Test uninstallation flow when listener deletion fails propagates the exception.
     */
    public function testUninstallWebhookListenerFailurePropagatesException(): void
    {
        $spaceId = 123;
        $urlId = 99;
        $listenerId = 100;

        $this->managementGateway->expects($this->once())
            ->method('deleteListener')
            ->willThrowException(new \Exception("Delete listener failed"));

        // The URL must never be deleted because the exception is thrown before reaching that step.
        $this->managementGateway->expects($this->never())
            ->method('deleteUrl');

        $this->expectException(\Exception::class);

        $this->service->uninstallWebhook($spaceId, $urlId, $listenerId);
    }

    /**
     * Test updateWebhookListener delegation.
     */
    public function testUpdateWebhookListener(): void
    {
        $spaceId = 123;
        $listenerId = 100;
        $entityEnum = WebhookListener::TRANSACTION;
        $eventStates = ['active'];

        $expectedListener = new WebhookListenerDto($listenerId, 'Demo Listener', $entityEnum->value, $eventStates);

        $this->managementGateway->expects($this->once())
            ->method('updateListener')
            ->with($spaceId, $listenerId, $entityEnum, $eventStates)
            ->willReturn($expectedListener);

        $result = $this->service->updateWebhookListener($spaceId, $listenerId, $entityEnum, $eventStates);

        $this->assertSame($expectedListener, $result);
    }

    /**
     * Test successful update flow.
     */
    public function testUpdateWebhookUrl(): void
    {
        $spaceId = 123;
        $urlId = 99;
        $newUrl = 'https://example.com/new-url';

        $expectedUrl = new WebhookUrl($urlId, 'Demo Webhook', $newUrl, State::ACTIVE);

        $this->managementGateway->expects($this->once())
            ->method('updateUrl')
            ->with($spaceId, $urlId, $newUrl)
            ->willReturn($expectedUrl);

        $result = $this->service->updateWebhookUrl($spaceId, $urlId, $newUrl);

        $this->assertSame($expectedUrl, $result);
    }


}
