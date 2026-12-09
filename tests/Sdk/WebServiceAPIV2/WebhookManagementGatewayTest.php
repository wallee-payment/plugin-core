<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV2;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Webhook\Exception\WebhookManagementException;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\WebhookManagementGateway;
use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use Wallee\PluginCore\Webhook\WebhookListener;
use Wallee\PluginCore\Webhook\State;
use Wallee\PluginCore\Webhook\WebhookUrl;
use Wallee\Sdk\Model\CreationEntityState as SdkCreationEntityState;
use Wallee\Sdk\Model\WebhookListener as SdkWebhookListener;
use Wallee\Sdk\Model\WebhookListenerCreate as SdkWebhookListenerCreate;
use Wallee\Sdk\Model\WebhookListenerSearchResponse as SdkWebhookListenerSearchResponse;
use Wallee\Sdk\Model\WebhookListenerUpdate as SdkWebhookListenerUpdate;
use Wallee\Sdk\Model\WebhookUrl as SdkWebhookUrl;
use Wallee\Sdk\Model\WebhookUrlCreate as SdkWebhookUrlCreate;
use Wallee\Sdk\Model\WebhookURLSearchResponse as SdkWebhookUrlSearchResponse;
use Wallee\Sdk\Model\WebhookUrlUpdate as SdkWebhookUrlUpdate;
use Wallee\Sdk\Service\WebhookListenersService as SdkWebhookListenersService;
use Wallee\Sdk\Service\WebhookURLsService as SdkWebhookURLsService;

class WebhookManagementGatewayTest extends TestCase
{
    private WebhookManagementGateway $gateway;
    private MockObject|SdkProvider $sdkProvider;
    private MockObject|LoggerInterface $logger;
    private MockObject|SdkWebhookURLsService $urlService;
    private MockObject|SdkWebhookListenersService $listenerService;

    /** @var list<int> The offset of every page served by servePages(). */
    private array $servedOffsets = [];

    /** @var list<string> The query of every page served by servePages(). */
    private array $servedQueries = [];

    protected function setUp(): void
    {
        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->urlService = $this->createMock(SdkWebhookURLsService::class);
        $this->listenerService = $this->createMock(SdkWebhookListenersService::class);

        $this->sdkProvider->method('getService')
            ->willReturnMap([
                [SdkWebhookURLsService::class, $this->urlService],
                [SdkWebhookListenersService::class, $this->listenerService],
            ]);

        $this->gateway = new WebhookManagementGateway($this->sdkProvider, $this->logger);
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
        $sdkUrl->setState(SdkCreationEntityState::ACTIVE);

        // V2: postWebhooksUrls($space, $create)
        $this->urlService->expects($this->once())
            ->method('postWebhooksUrls')
            ->with($this->equalTo($spaceId), $this->callback(function (SdkWebhookUrlCreate $create) use ($url, $name) {
                return $create->getUrl() === $url &&
                    $create->getName() === $name &&
                    $create->getState() === SdkCreationEntityState::ACTIVE;
            }))
            ->willReturn($sdkUrl);

        $result = $this->gateway->createUrl($spaceId, $url, $name);

        $this->assertInstanceOf(WebhookUrl::class, $result);
        $this->assertSame(100, $result->id);
        $this->assertSame($name, $result->name);
        $this->assertSame($url, $result->url);
        $this->assertSame(State::ACTIVE, $result->state);
    }

    public function testCreateListener(): void
    {
        $spaceId = 1;
        $urlId = 100;
        $entityId = 1472041843695; // PaymentConnectorConfiguration
        $entityEnum = WebhookListenerEnum::PAYMENT_CONNECTOR_CONFIGURATION;
        $stateId = 'SUCCESSFUL';
        $name = 'Listener';

        $sdkListener = new SdkWebhookListener();
        $sdkListener->setId(200);
        $sdkListener->setName($name);
        $sdkListener->setEntity($entityId);
        $sdkListener->setEntityStates([$stateId]);

        // V2: postWebhooksListeners($space, $create)
        $this->listenerService->expects($this->once())
            ->method('postWebhooksListeners')
            ->with($this->equalTo($spaceId), $this->callback(function (SdkWebhookListenerCreate $create) use ($urlId, $entityId, $stateId, $name) {
                return $create->getUrl() === $urlId &&
                    $create->getEntity() === $entityId &&
                    $create->getEntityStates() === [$stateId] &&
                    $create->getName() === $name;
            }))
            ->willReturn($sdkListener);

        $result = $this->gateway->createListener($spaceId, $urlId, $entityEnum, [$stateId], $name);

        $this->assertInstanceOf(WebhookListener::class, $result);
        $this->assertSame(200, $result->id);
        $this->assertSame($name, $result->name);
        $this->assertSame([$stateId], $result->entityStates);
    }

    public function testUpdateUrl(): void
    {
        $spaceId = 1;
        $id = 100;
        $newUrl = 'http://updated.com';

        $currentUrl = new SdkWebhookUrl();
        $currentUrl->setId($id);
        $currentUrl->setVersion(1);
        $currentUrl->setName('Test Webhook');
        $currentUrl->setState(SdkCreationEntityState::ACTIVE);

        $updatedUrl = new SdkWebhookUrl();
        $updatedUrl->setId($id);
        $updatedUrl->setName('Test Webhook');
        $updatedUrl->setUrl($newUrl);
        $updatedUrl->setState(SdkCreationEntityState::ACTIVE);

        // V2: getWebhooksUrlsId
        $this->urlService->expects($this->once())->method('getWebhooksUrlsId')->with($id, $spaceId)->willReturn($currentUrl);

        // V2: patchWebhooksUrlsId
        $this->urlService->expects($this->once())
            ->method('patchWebhooksUrlsId')
            ->with($this->equalTo($id), $this->equalTo($spaceId), $this->callback(function (SdkWebhookUrlUpdate $update) use ($id, $newUrl) {
                return $update->getName() === 'Test Webhook' &&
                    $update->getUrl() === $newUrl &&
                    $update->getVersion() === 1 &&
                    $update->getState() === SdkCreationEntityState::ACTIVE;
            }))
            ->willReturn($updatedUrl);

        $result = $this->gateway->updateUrl($spaceId, $id, $newUrl);

        $this->assertInstanceOf(WebhookUrl::class, $result);
        $this->assertSame($id, $result->id);
        $this->assertSame($newUrl, $result->url);
    }

    public function testUpdateListener(): void
    {
        $spaceId = 1;
        $id = 200;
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

        // V2: getWebhooksListenersId
        $this->listenerService->expects($this->once())->method('getWebhooksListenersId')->with($id, $spaceId)->willReturn($currentListener);

        // V2: patchWebhooksListenersId
        $this->listenerService->expects($this->once())
            ->method('patchWebhooksListenersId')
            ->with($this->equalTo($id), $this->equalTo($spaceId), $this->callback(function (SdkWebhookListenerUpdate $update) use ($id, $newState) {
                return $update->getEntityStates() === [$newState] &&
                    $update->getVersion() === 20;
            }))
            ->willReturn($updatedListener);

        $result = $this->gateway->updateListener($spaceId, $id, $entityEnum, [$newState]);

        $this->assertInstanceOf(WebhookListener::class, $result);
        $this->assertSame($id, $result->id);
        $this->assertSame([$newState], $result->entityStates);
    }

    public function testDeleteUrl(): void
    {
        // V2: deleteWebhooksUrlsId($id, $space)
        $this->urlService->expects($this->once())->method('deleteWebhooksUrlsId')->with(100, 1);
        $this->gateway->deleteUrl(1, 100);
    }

    public function testDeleteListener(): void
    {
        // V2: deleteWebhooksListenersId($id, $space)
        $this->listenerService->expects($this->once())->method('deleteWebhooksListenersId')->with(200, 1);
        $this->gateway->deleteListener(1, 200);
    }

    public function testGetWebhookListeners(): void
    {
        $spaceId = 1;
        $urlId = 100;

        $listener = new SdkWebhookListener();
        $listener->setId(200);
        $listener->setName('Test Listener'); // Set name to avoid TypeError

        // V2: getWebhooksListenersSearch with query "url.id:$urlId"
        $this->listenerService->expects($this->once())
            ->method('getWebhooksListenersSearch')
            ->with($spaceId, null, 100, 0, 'id', "url.id:$urlId")
            ->willReturn($this->listenerPage([$listener], false));

        $results = $this->gateway->getWebhookListeners($spaceId, $urlId, );

        $this->assertCount(1, $results, );
        $this->assertEquals(200, $results->first()->id, ); // Access property directly on DTO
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

        $this->listenerService->method('getWebhooksListenersSearch')->willReturn($this->listenerPage([$signed, $unsigned], false));

        [$first, $second] = $this->gateway->getWebhookListeners(1, 100)->all();

        $this->assertTrue($first->payloadSignatureEnabled);
        $this->assertFalse($second->payloadSignatureEnabled);
    }

    public function testAnSdkFailureIsLoggedAndWrappedInTheDomainException(): void
    {
        // The error path was previously funnelled through a wrapSdkCall() closure and
        // had no coverage at all. It is now an explicit catch in each method, so this
        // pins that a raw SDK failure still surfaces as the domain exception with the
        // original throwable kept as previous.
        $sdkFailure = new \Exception('SDK unavailable');
        $this->listenerService->method('deleteWebhooksListenersId')->willThrowException($sdkFailure);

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

    public function testGetWebhookListenersLeavesOutDeletedListeners(): void
    {
        $this->listenerService->method('getWebhooksListenersSearch')->willReturnCallback($this->servePages(
            $this->listenerPage(...),
            [
                $this->sdkListener(1, SdkCreationEntityState::ACTIVE),
                $this->sdkListener(2, SdkCreationEntityState::DELETED),
                $this->sdkListener(3, SdkCreationEntityState::DELETING),
                $this->sdkListener(4, SdkCreationEntityState::INACTIVE),
            ],
        ));

        $ids = array_map(static fn (WebhookListener $listener): int => $listener->id, $this->gateway->getWebhookListeners(1, 100)->all());

        $this->assertSame([1, 4], $ids);
    }

    public function testGetWebhookListenersReadsEveryPageForOneUrl(): void
    {
        $listeners = array_map(fn (int $id): SdkWebhookListener => $this->sdkListener($id), range(1, 250));
        $this->listenerService->expects($this->exactly(3))->method('getWebhooksListenersSearch')
            ->willReturnCallback($this->servePages($this->listenerPage(...), $listeners));

        $result = $this->gateway->getWebhookListeners(1, 100);

        $this->assertCount(250, $result);
        $this->assertSame(250, $result->all()[249]->id);
        $this->assertSame(['url.id:100'], array_values(array_unique($this->servedQueries)));
    }

    public function testGetWebhookUrlsFindsAUrlBeyondTheFirstPage(): void
    {
        $urls = array_map(fn (int $id): SdkWebhookUrl => $this->sdkUrl($id, "https://shop.test/old-$id"), range(1, 342));
        $urls[] = $this->sdkUrl(343, 'https://shop.test/webhook');
        $this->urlService->expects($this->exactly(4))->method('getWebhooksUrlsSearch')
            ->willReturnCallback($this->servePages($this->urlPage(...), $urls));

        $found = array_values(array_filter(
            $this->gateway->getWebhookUrls(1)->all(),
            static fn (WebhookUrl $url): bool => $url->url === 'https://shop.test/webhook',
        ));

        $this->assertSame([0, 100, 200, 300], $this->servedOffsets);
        $this->assertCount(1, $found);
        $this->assertSame(343, $found[0]->id);
        $this->assertSame(['state:ACTIVE'], array_values(array_unique($this->servedQueries)));
    }

    public function testGetWebhookUrlsMapsTheState(): void
    {
        $this->urlService->method('getWebhooksUrlsSearch')->willReturnCallback($this->servePages(
            $this->urlPage(...),
            [$this->sdkUrl(1, 'https://a.test', SdkCreationEntityState::INACTIVE)],
        ));

        $this->assertSame(State::INACTIVE, $this->gateway->getWebhookUrls(1, 'INACTIVE')->first()?->state);
    }

    public function testGetWebhookUrlsReturnsAnEmptyCollectionWhenThereAreNone(): void
    {
        $this->urlService->expects($this->once())->method('getWebhooksUrlsSearch')
            ->willReturnCallback($this->servePages($this->urlPage(...), []));

        $this->assertCount(0, $this->gateway->getWebhookUrls(1));
    }

    public function testGetWebhookUrlsStopsAtThePageCapInsteadOfReturningAPartialList(): void
    {
        $calls = 0;
        $this->urlService->method('getWebhooksUrlsSearch')
            ->willReturnCallback(function () use (&$calls): SdkWebhookUrlSearchResponse {
                $calls++;

                return $this->urlPage([$this->sdkUrl($calls, 'https://shop.test/' . $calls)], true);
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
        $this->urlService->method('getWebhooksUrlsSearch')
            ->willReturnCallback($this->servePages($this->urlPage(...), [$this->sdkUrl(1, 'https://a.test')]));

        $this->gateway->getWebhookUrls(1, null);

        $this->assertSame(['state:CREATE OR state:ACTIVE OR state:INACTIVE'], $this->servedQueries);
    }

    public function testGetWebhookUrlsWrapsAnApiFailure(): void
    {
        $failure = new \Exception('Service unavailable');
        $this->urlService->method('getWebhooksUrlsSearch')->willThrowException($failure);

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
        $this->listenerService->expects($this->exactly(2))->method('getWebhooksListenersSearch')
            ->willReturnCallback($this->servePages($this->listenerPage(...), $listeners));

        $this->assertCount(101, $this->gateway->listListeners(1));
        $this->assertSame(['state:CREATE OR state:ACTIVE OR state:INACTIVE'], array_values(array_unique($this->servedQueries)));
    }

    /**
     * @param list<SdkWebhookListener> $data
     */
    private function listenerPage(array $data, bool $hasMore): SdkWebhookListenerSearchResponse
    {
        return new SdkWebhookListenerSearchResponse(['data' => $data, 'has_more' => $hasMore]);
    }

    /**
     * Answers a search the way the API does: at most $limit records from $offset on, with
     * has_more telling whether any follow. Records the query and offset of every call.
     *
     * @param callable(list<mixed>, bool): object $page Builds the response.
     * @param list<mixed> $records Every record the search matches.
     */
    private function servePages(callable $page, array $records): \Closure
    {
        return function (int $space, $expand, int $limit, int $offset, string $order, string $query) use ($page, $records): object {
            $this->assertSame(100, $limit);
            $this->assertSame('id', $order);
            $this->servedQueries[] = $query;
            $this->servedOffsets[] = $offset;

            return $page(array_slice($records, $offset, $limit), $offset + $limit < count($records));
        };
    }

    private function sdkListener(int $id, string $state = SdkCreationEntityState::ACTIVE): SdkWebhookListener
    {
        $listener = new SdkWebhookListener();
        $listener->setId($id);
        $listener->setName("Listener $id");
        $listener->setState($state);

        return $listener;
    }

    private function sdkUrl(int $id, string $url, string $state = SdkCreationEntityState::ACTIVE): SdkWebhookUrl
    {
        $sdkUrl = new SdkWebhookUrl();
        $sdkUrl->setId($id);
        $sdkUrl->setName("URL $id");
        $sdkUrl->setUrl($url);
        $sdkUrl->setState($state);

        return $sdkUrl;
    }

    /**
     * @param list<SdkWebhookUrl> $data
     */
    private function urlPage(array $data, bool $hasMore): SdkWebhookUrlSearchResponse
    {
        return new SdkWebhookUrlSearchResponse(['data' => $data, 'has_more' => $hasMore]);
    }
}
