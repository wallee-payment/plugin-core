<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV1;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\WebhookManagementGateway;
use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use Wallee\PluginCore\Webhook\Exception\WebhookManagementException;
use Wallee\PluginCore\Webhook\State;
use Wallee\PluginCore\Webhook\WebhookListener;
use Wallee\PluginCore\Webhook\WebhookUrl;
use Wallee\Sdk\Model\CreationEntityState;
use Wallee\Sdk\Model\EntityQuery;
use Wallee\Sdk\Model\EntityQueryFilter;
use Wallee\Sdk\Model\WebhookListener as SdkWebhookListener;
use Wallee\Sdk\Model\WebhookListenerCreate as SdkWebhookListenerCreate;
use Wallee\Sdk\Model\WebhookListenerUpdate;
use Wallee\Sdk\Model\WebhookUrl as SdkWebhookUrl;
use Wallee\Sdk\Model\WebhookUrlCreate as SdkWebhookUrlCreate;
use Wallee\Sdk\Model\WebhookUrlUpdate;
use Wallee\Sdk\Service\WebhookListenerService as SdkWebhookListenerService;
use Wallee\Sdk\Service\WebhookUrlService as SdkWebhookUrlService;

class WebhookManagementGatewayTest extends TestCase
{
    private WebhookManagementGateway $gateway;
    private MockObject|SdkWebhookListenerService $listenerService;
    private MockObject|LoggerInterface $logger;
    private MockObject|SdkProvider $sdkProvider;

    /** @var list<string> The filter of every page served by servePages(), as text. */
    private array $servedFilters = [];

    /** @var list<int> The starting entity of every page served by servePages(). */
    private array $servedOffsets = [];
    private MockObject|SdkWebhookUrlService $urlService;

    /**
     * The query's filter as text: "field OPERATOR value" leaves, joined by their AND or OR.
     */
    private function describeFilter(?EntityQueryFilter $filter): string
    {
        if ($filter === null) {
            return '';
        }
        // The SDK declares the type and operator as enum model classes; the values are their strings.
        $type = (string) $filter->getType();
        if ($type === 'LEAF') {
            return $filter->getFieldName() . ' ' . (string) $filter->getOperator() . ' ' . $filter->getValue();
        }

        return implode(' ' . $type . ' ', array_map([$this, 'describeFilter'], $filter->getChildren() ?? []));
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function payloadSignatureProvider(): array
    {
        return ['switch on' => [true], 'switch off' => [false]];
    }

    private function sdkListener(int $id): SdkWebhookListener
    {
        $listener = new SdkWebhookListener();
        $listener->setId($id);
        $listener->setName("Listener $id");
        $listener->setState(CreationEntityState::ACTIVE);

        return $listener;
    }

    private function sdkUrl(int $id, string $url, string $state = CreationEntityState::ACTIVE): SdkWebhookUrl
    {
        $sdkUrl = new SdkWebhookUrl();
        $sdkUrl->setId($id);
        $sdkUrl->setName("URL $id");
        $sdkUrl->setUrl($url);
        $sdkUrl->setState($state);

        return $sdkUrl;
    }

    /**
     * Answers a search the way the API does: at most numberOfEntities records from the starting
     * entity on, in ID order. Records the filter and starting entity of every call.
     *
     * @param list<mixed> $records Every record the search matches.
     */
    private function servePages(array $records): \Closure
    {
        return function (int $spaceId, EntityQuery $query) use ($records): array {
            $this->assertSame(100, $query->getNumberOfEntities());
            $this->assertSame('id', $query->getOrderBys()[0]->getFieldName());
            $this->servedFilters[] = $this->describeFilter($query->getFilter());
            $this->servedOffsets[] = (int) $query->getStartingEntity();

            return array_slice($records, (int) $query->getStartingEntity(), $query->getNumberOfEntities());
        };
    }

    protected function setUp(): void
    {
        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->urlService = $this->createMock(SdkWebhookUrlService::class);
        $this->listenerService = $this->createMock(SdkWebhookListenerService::class);

        $this->sdkProvider->method('getService')
            ->willReturnMap([
                [SdkWebhookUrlService::class, $this->urlService],
                [SdkWebhookListenerService::class, $this->listenerService],
            ]);

        $this->gateway = new WebhookManagementGateway($this->sdkProvider, $this->logger);
    }

    public function testAnSdkFailureIsLoggedAndWrappedInTheDomainException(): void
    {
        // The error path was previously funnelled through a wrapSdkCall() closure and
        // had no coverage at all. It is now an explicit catch in each method, so this
        // pins that a raw SDK failure still surfaces as the domain exception with the
        // original throwable kept as previous.
        $sdkFailure = new \Exception('SDK unavailable');
        $this->listenerService->method('delete')->willThrowException($sdkFailure);

        $this->logger->expects($this->once())
            ->method('error')
            ->with(
                $this->stringContains('Failed to delete the webhook listener'),
                $this->callback(function (array $context) use ($sdkFailure): bool {
                    $this->assertSame($sdkFailure, $context['exception']);
                    $this->assertSame(1, $context['spaceId']);
                    $this->assertSame(200, $context['listenerId']);

                    return true;
                }),
            );

        try {
            $this->gateway->deleteListener(1, 200);
            $this->fail('Expected a WebhookManagementException.');
        } catch (WebhookManagementException $e) {
            $this->assertSame($sdkFailure, $e->getPrevious());
            // Identifying context survives into the centralized message.
            $this->assertStringContainsString('listenerId=200', $e->getMessage());
        }
    }

    /**
     * Tests that createListener accepts WebhookListenerEnum and array of states,
     * and correctly maps the enum's int value to SDK v1's setEntity().
     */
    public function testCreateListenerIsSignedByDefault(): void
    {
        $spaceId = 1;
        $urlId = 100;
        // Use the enum — its backing int value is the entity ID for SDK v1
        $entityEnum = WebhookListenerEnum::PAYMENT_CONNECTOR_CONFIGURATION;
        $entityId = $entityEnum->value; // 1472041843695
        $stateId = 'SUCCESSFUL';
        $name = 'Listener';

        $sdkListener = new SdkWebhookListener();
        $sdkListener->setId(200);
        $sdkListener->setName($name);
        $sdkListener->setEntity($entityId);
        $sdkListener->setEntityStates([$stateId]);

        $this->listenerService->expects($this->once())
            ->method('create')
            ->with($this->equalTo($spaceId), $this->callback(function (SdkWebhookListenerCreate $create) use ($urlId, $entityId, $stateId, $name) {
                return $create->getUrl() === $urlId &&
                    $create->getEntity() === $entityId &&
                    $create->getEntityStates() === [$stateId] &&
                    $create->getName() === $name &&
                    $create->getEnablePayloadSignatureAndState() === true;
            }))
            ->willReturn($sdkListener);

        // Call with enum + array (new interface signature)
        $result = $this->gateway->createListener($spaceId, $urlId, $entityEnum, [$stateId], $name);

        $this->assertInstanceOf(WebhookListener::class, $result);
        $this->assertSame(200, $result->id);
        $this->assertSame($name, $result->name);
        $this->assertSame([$stateId], $result->entityStates);
    }

    public function testCreateListenerIsUnsignedWhenAsked(): void
    {
        $sdkListener = new SdkWebhookListener();
        $sdkListener->setId(200);
        $sdkListener->setEnablePayloadSignatureAndState(false);

        $this->listenerService->expects($this->once())
            ->method('create')
            ->with($this->anything(), $this->callback(
                static fn (SdkWebhookListenerCreate $create): bool => $create->getEnablePayloadSignatureAndState() === false,
            ))
            ->willReturn($sdkListener);

        $result = $this->gateway->createListener(1, 100, WebhookListenerEnum::TRANSACTION, ['AUTHORIZED'], 'Listener', payloadSignatureEnabled: false);

        $this->assertFalse($result->payloadSignatureEnabled);
    }

    public function testCreateUrl(): void
    {
        $spaceId = 1;
        $url = 'http://test.com';
        $name = 'Test URL';

        $sdkUrl = new SdkWebhookUrl();
        $sdkUrl->setId(100);
        $sdkUrl->setName($name);
        $sdkUrl->setUrl($url);
        $sdkUrl->setState(CreationEntityState::ACTIVE);

        $this->urlService->expects($this->once())
            ->method('create')
            ->with($this->equalTo($spaceId), $this->callback(function (SdkWebhookUrlCreate $create) use ($url, $name) {
                return $create->getUrl() === $url &&
                    $create->getName() === $name &&
                    $create->getState() === CreationEntityState::ACTIVE;
            }))
            ->willReturn($sdkUrl);

        $result = $this->gateway->createUrl($spaceId, $url, $name);

        $this->assertInstanceOf(WebhookUrl::class, $result);
        $this->assertSame(100, $result->id);
        $this->assertSame($name, $result->name);
        $this->assertSame($url, $result->url);
    }

    public function testDeleteListener(): void
    {
        $this->listenerService->expects($this->once())->method('delete')->with(1, 200);
        $this->gateway->deleteListener(1, 200);
    }

    public function testDeleteUrl(): void
    {
        $this->urlService->expects($this->once())->method('delete')->with(1, 100);
        $this->gateway->deleteUrl(1, 100);
    }

    public function testGetWebhookListenersLeavesOutDeletedListenersInTheQuery(): void
    {
        $this->listenerService->method('search')->willReturnCallback($this->servePages([$this->sdkListener(1)]));

        $this->gateway->getWebhookListeners(1, 100);

        $this->assertSame(['url.id EQUALS 100 AND state NOT_EQUALS DELETING AND state NOT_EQUALS DELETED'], $this->servedFilters);
    }

    public function testGetWebhookListenersMapsThePayloadSignatureFlag(): void
    {
        $signed = new SdkWebhookListener();
        $signed->setId(200);
        $signed->setName('Signed');
        $signed->setEnablePayloadSignatureAndState(true);

        $unsigned = new SdkWebhookListener();
        $unsigned->setId(201);
        $unsigned->setName('Unsigned');

        $this->listenerService->method('search')->willReturn([$signed, $unsigned]);

        [$first, $second] = $this->gateway->getWebhookListeners(1, 100)->all();

        $this->assertTrue($first->payloadSignatureEnabled);
        $this->assertFalse($second->payloadSignatureEnabled);
    }

    public function testGetWebhookListenersReadsEveryPageForOneUrl(): void
    {
        $listeners = array_map(fn (int $id): SdkWebhookListener => $this->sdkListener($id), range(1, 250));
        $this->listenerService->expects($this->exactly(3))->method('search')
            ->willReturnCallback($this->servePages($listeners));

        $result = $this->gateway->getWebhookListeners(1, 100);

        $this->assertCount(250, $result);
        $this->assertSame(250, $result->all()[249]->id);
        $this->assertSame([0, 100, 200], $this->servedOffsets);
    }

    public function testGetWebhookUrlsFindsAUrlBeyondTheFirstPage(): void
    {
        $urls = array_map(fn (int $id): SdkWebhookUrl => $this->sdkUrl($id, "https://shop.test/old-$id"), range(1, 342));
        $urls[] = $this->sdkUrl(343, 'https://shop.test/webhook');
        $this->urlService->expects($this->exactly(4))->method('search')
            ->willReturnCallback($this->servePages($urls));

        $found = array_values(array_filter(
            $this->gateway->getWebhookUrls(1)->all(),
            static fn (WebhookUrl $url): bool => $url->url === 'https://shop.test/webhook',
        ));

        $this->assertSame([0, 100, 200, 300], $this->servedOffsets);
        $this->assertCount(1, $found);
        $this->assertSame(343, $found[0]->id);
        $this->assertSame(['state EQUALS ACTIVE'], array_values(array_unique($this->servedFilters)));
    }

    public function testGetWebhookUrlsMapsTheState(): void
    {
        $this->urlService->method('search')->willReturnCallback($this->servePages([
            $this->sdkUrl(1, 'https://a.test', CreationEntityState::INACTIVE),
        ]));

        $this->assertSame(State::INACTIVE, $this->gateway->getWebhookUrls(1, 'INACTIVE')->first()?->state);
    }

    public function testGetWebhookUrlsReadsAnotherPageAfterAFullOne(): void
    {
        $urls = array_map(fn (int $id): SdkWebhookUrl => $this->sdkUrl($id, "https://shop.test/$id"), range(1, 100));
        $this->urlService->expects($this->exactly(2))->method('search')->willReturnCallback($this->servePages($urls));

        $this->assertCount(100, $this->gateway->getWebhookUrls(1));
    }

    public function testGetWebhookUrlsReturnsAnEmptyCollectionWhenThereAreNone(): void
    {
        $this->urlService->expects($this->once())->method('search')->willReturnCallback($this->servePages([]));

        $this->assertCount(0, $this->gateway->getWebhookUrls(1));
    }

    public function testGetWebhookUrlsStopsAtThePageCapInsteadOfReturningAPartialList(): void
    {
        $calls = 0;
        $fullPage = array_map(fn (int $id): SdkWebhookUrl => $this->sdkUrl($id, "https://shop.test/$id"), range(1, 100));
        $this->urlService->method('search')
            ->willReturnCallback(function () use (&$calls, $fullPage): array {
                $calls++;

                return $fullPage;
            });

        try {
            $this->gateway->getWebhookUrls(1);
            $this->fail('A list that never ends must throw.');
        } catch (WebhookManagementException $e) {
            $this->assertStringContainsString('1000 pages', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }
        $this->assertSame(1000, $calls);
    }

    public function testGetWebhookUrlsWithoutAStateLeavesOutDeletedUrls(): void
    {
        $this->urlService->method('search')->willReturnCallback($this->servePages([$this->sdkUrl(1, 'https://a.test')]));

        $this->gateway->getWebhookUrls(1, null);

        $this->assertSame(['state NOT_EQUALS DELETING AND state NOT_EQUALS DELETED'], $this->servedFilters);
    }

    /**
     * Tests that getWebhookUrls applies the specified state filter.
     */
    public function testGetWebhookUrlsWithStateFilter(): void
    {
        $spaceId = 1;
        $state = 'ACTIVE';
        $sdkUrl = new SdkWebhookUrl();
        $sdkUrl->setId(100);

        $this->urlService->expects($this->once())
            ->method('search')
            ->with($this->equalTo($spaceId), $this->callback(function ($query) use ($state) {
                $filter = $query->getFilter();
                return $filter instanceof EntityQueryFilter &&
                    $filter->getFieldName() === 'state' &&
                    $filter->getValue() === $state;
            }))
            ->willReturn([$sdkUrl]);

        $results = $this->gateway->getWebhookUrls($spaceId, $state, );

        $this->assertCount(1, $results, );
        $this->assertInstanceOf(WebhookUrl::class, $results->first(), );
        $this->assertEquals(100, $results->first()->id, );
    }

    public function testGetWebhookUrlsWrapsAnApiFailure(): void
    {
        $failure = new \Exception('Service unavailable');
        $this->urlService->method('search')->willThrowException($failure);

        try {
            $this->gateway->getWebhookUrls(1);
            $this->fail('An API failure must throw.');
        } catch (WebhookManagementException $e) {
            $this->assertSame($failure, $e->getPrevious());
        }
    }

    public function testListListenersReadsEveryPageAndLeavesOutDeletedListeners(): void
    {
        $listeners = array_map(fn (int $id): SdkWebhookListener => $this->sdkListener($id), range(1, 101));
        $this->listenerService->expects($this->exactly(2))->method('search')
            ->willReturnCallback($this->servePages($listeners));

        $this->assertCount(101, $this->gateway->listListeners(1));
        $this->assertSame(['state NOT_EQUALS DELETING AND state NOT_EQUALS DELETED'], array_values(array_unique($this->servedFilters)));
    }

    #[DataProvider('payloadSignatureProvider')]
    public function testSetListenerPayloadSignatureUpdatesOnlyTheFlagAtTheCurrentVersion(bool $enabled): void
    {
        $spaceId = 1;
        $id = 200;

        $currentListener = new SdkWebhookListener();
        $currentListener->setId($id);
        $currentListener->setVersion(7);

        $updatedListener = new SdkWebhookListener();
        $updatedListener->setId($id);
        $updatedListener->setName('Listener');
        $updatedListener->setEnablePayloadSignatureAndState($enabled);

        $this->listenerService->expects($this->once())->method('read')->with($spaceId, $id)->willReturn($currentListener);
        $this->listenerService->expects($this->never())->method('delete');
        $this->listenerService->expects($this->never())->method('create');
        $this->listenerService->expects($this->once())
            ->method('update')
            ->with($this->equalTo($spaceId), $this->callback(function (WebhookListenerUpdate $update) use ($id, $enabled): bool {
                return $update->getId() === $id
                    && $update->getVersion() === 7
                    && $update->getEnablePayloadSignatureAndState() === $enabled
                    && $update->getEntityStates() === null;
            }))
            ->willReturn($updatedListener);

        $result = $this->gateway->setListenerPayloadSignature($spaceId, $id, $enabled);

        $this->assertSame($id, $result->id);
        $this->assertSame($enabled, $result->payloadSignatureEnabled);
    }

    public function testSetListenerPayloadSignatureWrapsAnSdkFailure(): void
    {
        $this->listenerService->method('read')->willThrowException(new \Exception('Version conflict'));

        $this->expectException(WebhookManagementException::class);
        $this->gateway->setListenerPayloadSignature(1, 200, true);
    }

    /**
     * Tests that updateListener accepts WebhookListenerEnum and array of states,
     * and correctly passes the event states to SDK v1.
     */
    public function testUpdateListener(): void
    {
        $spaceId = 1;
        $id = 200;
        // Use the enum — SDK v1 update does not change the entity, but the
        // interface still requires it for consistency with v2
        $entityEnum = WebhookListenerEnum::PAYMENT_CONNECTOR_CONFIGURATION;
        $newState = 'FAILED';

        $currentListener = new SdkWebhookListener();
        $currentListener->setId($id);
        $currentListener->setVersion(20);

        $updatedListener = new SdkWebhookListener();
        $updatedListener->setId($id);
        $updatedListener->setName('Updated Listener');
        $updatedListener->setEntity($entityEnum->value);
        $updatedListener->setEntityStates([$newState]);

        $this->listenerService->expects($this->once())->method('read')->with($spaceId, $id)->willReturn($currentListener);

        $this->listenerService->expects($this->once())
            ->method('update')
            ->with($this->equalTo($spaceId), $this->callback(function (WebhookListenerUpdate $update) use ($id, $newState) {
                return $update->getId() === $id &&
                    $update->getEntityStates() === [$newState] &&
                    $update->getVersion() === 20;
            }))
            ->willReturn($updatedListener);

        // Call with enum + array (new interface signature)
        $result = $this->gateway->updateListener($spaceId, $id, $entityEnum, [$newState]);

        $this->assertInstanceOf(WebhookListener::class, $result);
        $this->assertSame($id, $result->id);
        $this->assertSame([$newState], $result->entityStates);
    }

    public function testUpdateUrl(): void
    {
        $spaceId = 1;
        $id = 100;
        $newUrl = 'http://updated.com';

        $currentUrl = new SdkWebhookUrl();
        $currentUrl->setId($id);
        $currentUrl->setVersion(10);

        $updatedUrl = new SdkWebhookUrl();
        $updatedUrl->setId($id);
        $updatedUrl->setName('Updated URL');
        $updatedUrl->setUrl($newUrl);
        $updatedUrl->setState(CreationEntityState::ACTIVE);

        $this->urlService->expects($this->once())->method('read')->with($spaceId, $id)->willReturn($currentUrl);

        $this->urlService->expects($this->once())
            ->method('update')
            ->with($this->equalTo($spaceId), $this->callback(function (WebhookUrlUpdate $update) use ($id, $newUrl) {
                return $update->getId() === $id &&
                    $update->getUrl() === $newUrl &&
                    $update->getVersion() === 10;
            }))
            ->willReturn($updatedUrl);

        $result = $this->gateway->updateUrl($spaceId, $id, $newUrl);

        $this->assertInstanceOf(WebhookUrl::class, $result);
        $this->assertSame($id, $result->id);
        $this->assertSame($newUrl, $result->url);
    }
}
