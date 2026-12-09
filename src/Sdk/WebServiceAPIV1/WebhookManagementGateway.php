<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk\WebServiceAPIV1;

use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\DomainLoggerTrait;
use Wallee\PluginCore\Log\LogContext;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\StateMapperTrait;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Webhook\Enum\WebhookListener as WebhookListenerEnum;
use Wallee\PluginCore\Webhook\Exception\WebhookManagementException;
use Wallee\PluginCore\Webhook\State;
use Wallee\PluginCore\Webhook\WebhookListener;
use Wallee\PluginCore\Webhook\WebhookListenerCollection;
use Wallee\PluginCore\Webhook\WebhookManagementGatewayInterface;
use Wallee\PluginCore\Webhook\WebhookUrl;
use Wallee\PluginCore\Webhook\WebhookUrlCollection;
use Wallee\Sdk\Model\CreationEntityState as SdkCreationEntityState;
use Wallee\Sdk\Model\EntityQuery as SdkEntityQuery;
use Wallee\Sdk\Model\WebhookListener as SdkWebhookListener;
use Wallee\Sdk\Model\WebhookListenerCreate as SdkWebhookListenerCreate;
use Wallee\Sdk\Model\WebhookListenerUpdate as SdkWebhookListenerUpdate;
use Wallee\Sdk\Model\WebhookUrl as SdkWebhookUrl;
use Wallee\Sdk\Model\WebhookUrlCreate as SdkWebhookUrlCreate;
use Wallee\Sdk\Model\WebhookUrlUpdate as SdkWebhookUrlUpdate;
use Wallee\Sdk\Service\WebhookListenerService as SdkWebhookListenerService;
use Wallee\Sdk\Service\WebhookUrlService as SdkWebhookUrlService;

/**
 * SDK v1 implementation of the WebhookManagementGatewayInterface.
 *
 * Adapts the new interface signatures (enums, typed DTOs) to SDK v1's
 * integer-based entity IDs and raw model objects.
 */
#[LogContext(domain: 'webhook')]
class WebhookManagementGateway implements WebhookManagementGatewayInterface
{
    use DomainLoggerTrait;
    use StateMapperTrait;

    /**
     * The most pages read for one list: 100,000 records. A list that does not end by then is
     * refused rather than returned incomplete.
     */
    private const MAX_PAGES = 1000;

    /**
     * The most records the API returns per call.
     */
    private const PAGE_SIZE = 100;

    private SdkWebhookListenerService $webhookListenerService;
    private SdkWebhookUrlService $webhookUrlService;

    /**
     * @param SdkProvider $sdkProvider
     * @param LoggerInterface $logger
     */
    public function __construct(
        private readonly SdkProvider $sdkProvider,
        LoggerInterface $logger,
    ) {
        $this->initializeLogger($logger);
        $this->webhookUrlService = $this->sdkProvider->getService(SdkWebhookUrlService::class);
        $this->webhookListenerService = $this->sdkProvider->getService(SdkWebhookListenerService::class);
    }

    /**
     * Creates a webhook listener using the new enum-based interface.
     *
     * SDK v1 expects integer entity IDs and string state IDs, so we
     * extract $entity->value (the int ID) and pass $eventStates directly
     * because SDK v1's setEntityStates() already accepts an array of strings.
     *
     * @inheritDoc
     */
    public function createListener(int $spaceId, int $webhookUrlId, WebhookListenerEnum $entity, array $eventStates, string $name, bool $notifyEveryChange = false, bool $payloadSignatureEnabled = true): WebhookListener
    {
        $this->logger->debug("Creating Webhook Listener.", [
            'spaceId' => $spaceId,
            'webhookUrlId' => $webhookUrlId,
            'entity' => $entity->name,
            'eventStates' => $eventStates,
            'name' => $name,
            'payloadSignatureEnabled' => $payloadSignatureEnabled,
        ]);

        try {
            $listenerCreate = new SdkWebhookListenerCreate();
            $listenerCreate->setName($name);
            $listenerCreate->setUrl($webhookUrlId);

            // SDK v1 expects the entity ID as an integer — use the enum's backing value
            $listenerCreate->setEntity($entity->value);
            // SDK v1's setEntityStates already accepts an array of state strings
            $listenerCreate->setEntityStates($eventStates);
            $listenerCreate->setState(SdkCreationEntityState::ACTIVE);
            $listenerCreate->setNotifyEveryChange($notifyEveryChange);
            $listenerCreate->setEnablePayloadSignatureAndState($payloadSignatureEnabled);

            // The SDK create call returns the fully hydrated listener entity.
            $result = $this->webhookListenerService->create($spaceId, $listenerCreate);
            return $this->mapToWebhookListener($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to create the webhook listener.', ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'createListener',
                ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId],
                'Failed to create the webhook listener.',
            );
        }
    }

    /**
     * @inheritDoc
     */
    public function createUrl(int $spaceId, string $url, string $name): WebhookUrl
    {
        $this->logger->debug("Creating Webhook URL config.", [
            'spaceId' => $spaceId,
            'name' => $name,
            'url' => $url,
        ]);

        try {
            $entity = new SdkWebhookUrlCreate();
            $entity->setUrl($url);
            $entity->setName($name);
            $entity->setState(SdkCreationEntityState::ACTIVE);

            // The SDK create call returns the fully hydrated URL entity.
            $result = $this->webhookUrlService->create($spaceId, $entity);
            return $this->mapToWebhookUrl($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to create the webhook URL.', ['spaceId' => $spaceId, 'url' => $url, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'createUrl',
                ['spaceId' => $spaceId, 'url' => $url],
                'Failed to create the webhook URL.',
            );
        }
    }

    /**
     * @inheritDoc
     */
    public function deleteListener(int $spaceId, int $listenerId): void
    {
        $this->logger->debug("Deleting Webhook Listener.", [
            'listenerId' => $listenerId,
            'spaceId' => $spaceId,
        ]);

        try {
            $this->webhookListenerService->delete($spaceId, $listenerId);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to delete the webhook listener.', ['spaceId' => $spaceId, 'listenerId' => $listenerId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'deleteListener',
                ['spaceId' => $spaceId, 'listenerId' => $listenerId],
                'Failed to delete the webhook listener.',
            );
        }
    }

    /**
     * @inheritDoc
     */
    public function deleteUrl(int $spaceId, int $webhookUrlId): void
    {
        $this->logger->debug("Deleting Webhook URL.", [
            'webhookUrlId' => $webhookUrlId,
            'spaceId' => $spaceId,
        ]);

        try {
            $this->webhookUrlService->delete($spaceId, $webhookUrlId);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to delete the webhook URL.', ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'deleteUrl',
                ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId],
                'Failed to delete the webhook URL.',
            );
        }
    }

    /**
     * Reads every page of a search, in ID order, until a page comes back short.
     *
     * @template T
     * @param callable(SdkEntityQuery): array<T> $search Runs the search for one page.
     * @param array<array-key, string|int|float|bool|SearchFilter|null> $filters The conditions, AND-ed.
     * @param string $operation The operation name, for the error.
     * @param array<string, mixed> $context Identifies the list, for logs and the error.
     * @return list<T> The records of all pages.
     * @throws WebhookManagementException If the list does not end within the page cap.
     */
    private function fetchAllPages(callable $search, array $filters, string $operation, array $context): array
    {
        $records = [];

        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            $query = EntityQueryBuilder::build(self::PAGE_SIZE, 'id', 'ASC', $filters);
            $query->setStartingEntity(count($records));
            $data = array_values($search($query));
            array_push($records, ...$data);

            // The API reports no "has more": a page short of the page size is the last one.
            if (count($data) < self::PAGE_SIZE) {
                $this->logger->debug("Read every page of the list.", $context + [
                    'operation' => $operation,
                    'pages' => $page,
                    'records' => count($records),
                ]);

                return $records;
            }
        }

        $this->logger->error("List still continues after the page cap: refused rather than returned incomplete.", $context + [
            'operation' => $operation,
            'maxPages' => self::MAX_PAGES,
            'records' => count($records),
        ]);

        throw new WebhookManagementException(
            sprintf('Operation %s stopped after %d pages of %d records: the list did not end.', $operation, self::MAX_PAGES, self::PAGE_SIZE),
            new LocalizedString('The webhook configuration could not be read completely.'),
        );
    }

    /**
     * Gets listeners filtered by URL ID, returning typed WebhookListener DTOs.
     *
     * @inheritDoc
     * @return WebhookListenerCollection
     */
    public function getWebhookListeners(int $spaceId, int $urlId): WebhookListenerCollection
    {
        $this->logger->debug("Getting Webhook Listeners for URL.", [
            'urlId' => $urlId,
            'spaceId' => $spaceId,
        ]);

        try {
            $sdkListeners = $this->fetchAllPages(
                fn (SdkEntityQuery $query): array => $this->webhookListenerService->search($spaceId, $query),
                ['url.id' => $urlId, ...self::notDeletedFilters()],
                'getWebhookListeners',
                ['spaceId' => $spaceId, 'urlId' => $urlId],
            );

            return new WebhookListenerCollection(...array_map([$this, 'mapToWebhookListener'], $sdkListeners));
        } catch (WebhookManagementException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to fetch the webhook listeners.', ['spaceId' => $spaceId, 'urlId' => $urlId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'getWebhookListeners',
                ['spaceId' => $spaceId, 'urlId' => $urlId],
                'Failed to fetch the webhook listeners.',
            );
        }
    }

    /**
     * @inheritDoc
     * @return WebhookUrlCollection
     */
    public function getWebhookUrls(int $spaceId, ?string $state = 'ACTIVE'): WebhookUrlCollection
    {
        $this->logger->debug("Getting Webhook URLs.", [
            'spaceId' => $spaceId,
            'state' => $state,
        ]);

        try {
            $sdkUrls = $this->fetchAllPages(
                fn (SdkEntityQuery $query): array => $this->webhookUrlService->search($spaceId, $query),
                $state !== null ? ['state' => $state] : self::notDeletedFilters(),
                'getWebhookUrls',
                ['spaceId' => $spaceId, 'state' => $state],
            );

            return new WebhookUrlCollection(...array_map([$this, 'mapToWebhookUrl'], $sdkUrls));
        } catch (WebhookManagementException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to fetch the webhook URLs.', ['spaceId' => $spaceId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'getWebhookUrls',
                ['spaceId' => $spaceId],
                'Failed to fetch the webhook URLs.',
            );
        }
    }

    /**
     * Lists webhook listeners and maps each SDK object to a WebhookListener DTO.
     *
     * @inheritDoc
     * @return WebhookListenerCollection
     */
    public function listListeners(int $spaceId): WebhookListenerCollection
    {
        $this->logger->debug("Listing Webhook Listeners.", ['spaceId' => $spaceId]);

        try {
            $sdkListeners = $this->fetchAllPages(
                fn (SdkEntityQuery $query): array => $this->webhookListenerService->search($spaceId, $query),
                self::notDeletedFilters(),
                'listListeners',
                ['spaceId' => $spaceId],
            );

            return new WebhookListenerCollection(...array_map([$this, 'mapToWebhookListener'], $sdkListeners));
        } catch (WebhookManagementException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to list the webhook listeners.', ['spaceId' => $spaceId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'listListeners',
                ['spaceId' => $spaceId],
                'Failed to list the webhook listeners.',
            );
        }
    }

    /**
     * Maps an SDK WebhookListener object to the domain WebhookListener DTO.
     *
     * Ensures that SDK objects never leak outside the gateway layer.
     *
     * @param SdkWebhookListener $sdkListener The SDK webhook listener object.
     * @return WebhookListener The domain DTO.
     */
    private function mapToWebhookListener(SdkWebhookListener $sdkListener): WebhookListener
    {
        return new WebhookListener(
            id: (int)$sdkListener->getId(),
            name: (string)$sdkListener->getName(),
            entityId: (int)$sdkListener->getEntity(),
            entityStates: $sdkListener->getEntityStates() ?? [],
            payloadSignatureEnabled: $sdkListener->getEnablePayloadSignatureAndState() === true,
        );
    }

    /**
     * Maps an SDK WebhookUrl object to the domain WebhookUrl DTO.
     *
     * Ensures that SDK objects never leak outside the gateway layer.
     *
     * @param SdkWebhookUrl $sdkUrl The SDK webhook URL object.
     * @return WebhookUrl The domain DTO.
     */
    private function mapToWebhookUrl(SdkWebhookUrl $sdkUrl): WebhookUrl
    {
        return new WebhookUrl(
            id: (int)$sdkUrl->getId(),
            name: (string)$sdkUrl->getName(),
            url: (string)$sdkUrl->getUrl(),
            // Unknown: INACTIVE, so the URL is neither reused nor taken for deleted.
            state: $this->mapApiState(State::class, $sdkUrl->getState(), State::INACTIVE, 'webhook URL', ['webhookUrlId' => $sdkUrl->getId()]),
        );
    }

    /**
     * The conditions that leave out records that are deleted or being deleted.
     *
     * @return list<SearchFilter>
     */
    private static function notDeletedFilters(): array
    {
        return [
            new SearchFilter('state', SearchOperator::NOT_EQUALS, State::DELETING->value),
            new SearchFilter('state', SearchOperator::NOT_EQUALS, State::DELETED->value),
        ];
    }

    /**
     * @inheritDoc
     */
    public function setListenerPayloadSignature(int $spaceId, int $listenerId, bool $enabled): WebhookListener
    {
        $this->logger->debug("Setting Webhook Listener payload signature.", [
            'listenerId' => $listenerId,
            'spaceId' => $spaceId,
            'enabled' => $enabled,
        ]);

        try {
            // Read the existing listener to retrieve the current version for optimistic locking.
            $currentListener = $this->webhookListenerService->read($spaceId, $listenerId);

            $update = new SdkWebhookListenerUpdate();
            $update->setId($listenerId);
            $update->setVersion($currentListener->getVersion());
            $update->setEnablePayloadSignatureAndState($enabled);

            $result = $this->webhookListenerService->update($spaceId, $update);

            return $this->mapToWebhookListener($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to set the webhook listener payload signature.', ['spaceId' => $spaceId, 'listenerId' => $listenerId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'setListenerPayloadSignature',
                ['spaceId' => $spaceId, 'listenerId' => $listenerId],
                'Failed to set the webhook listener payload signature.',
            );
        }
    }

    /**
     * Updates an existing webhook listener using the new enum-based interface.
     *
     * Same adapter pattern as createListener: the enum's backing int value
     * is not needed for the update SDK call (entity cannot be changed),
     * but event states are forwarded as-is to SDK v1.
     *
     * @inheritDoc
     */
    public function updateListener(int $spaceId, int $listenerId, WebhookListenerEnum $entity, array $eventStates): WebhookListener
    {
        $this->logger->debug("Updating Webhook Listener.", [
            'listenerId' => $listenerId,
            'spaceId' => $spaceId,
            'entity' => $entity->name,
            'eventStates' => $eventStates,
        ]);

        try {
            // Read the existing listener to retrieve the current version for optimistic locking.
            $currentListener = $this->webhookListenerService->read($spaceId, $listenerId);

            // Prepare the update — SDK v1 does not allow changing the entity on update,
            // so we only forward the event states.
            $update = new SdkWebhookListenerUpdate();
            $update->setId($listenerId);
            $update->setVersion($currentListener->getVersion());
            $update->setEntityStates($eventStates);

            // Execute the update via the SDK service, which returns the updated entity.
            $result = $this->webhookListenerService->update($spaceId, $update);

            return $this->mapToWebhookListener($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to update the webhook listener.', ['spaceId' => $spaceId, 'listenerId' => $listenerId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'updateListener',
                ['spaceId' => $spaceId, 'listenerId' => $listenerId],
                'Failed to update the webhook listener.',
            );
        }
    }

    /**
     * @inheritDoc
     */
    public function updateUrl(int $spaceId, int $webhookUrlId, string $newUrl): WebhookUrl
    {
        $this->logger->debug("Updating Webhook URL.", [
            'webhookUrlId' => $webhookUrlId,
            'spaceId' => $spaceId,
            'newUrl' => $newUrl,
        ]);

        try {
            // Read the existing URL config to get the version for optimistic locking.
            $currentUrl = $this->webhookUrlService->read($spaceId, $webhookUrlId);

            // Prepare the update payload.
            $update = new SdkWebhookUrlUpdate();
            $update->setId($webhookUrlId);
            $update->setVersion($currentUrl->getVersion());
            $update->setUrl($newUrl);

            // Execute the update operation via the SDK, which returns the updated entity.
            $result = $this->webhookUrlService->update($spaceId, $update);

            return $this->mapToWebhookUrl($result);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to update the webhook URL.', ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId, 'exception' => $e]);

            throw SdkProvider::wrapException(
                $e,
                WebhookManagementException::class,
                'updateUrl',
                ['spaceId' => $spaceId, 'webhookUrlId' => $webhookUrlId],
                'Failed to update the webhook URL.',
            );
        }
    }

}
