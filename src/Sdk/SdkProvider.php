<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Sdk;

use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\AbstractDomainException;
use Wallee\PluginCore\SharedKernel\CacheInterface;
use Wallee\Sdk\ApiClient;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Http\ConnectionException;

class SdkProvider
{
    /** HTTP status code for a Bad Gateway response. */
    private const HTTP_STATUS_BAD_GATEWAY = 502;

    /** HTTP status code for a Gateway Timeout response. */
    private const HTTP_STATUS_GATEWAY_TIMEOUT = 504;

    /** HTTP status code for a Service Unavailable response. */
    private const HTTP_STATUS_SERVICE_UNAVAILABLE = 503;

    /**
     * HTTP status codes that indicate a gateway/infrastructure failure rather than a
     * rejection of the request itself — the request reached some server, but not the
     * Wallee Portal application, so nothing was processed and replaying
     * it is expected to succeed once the outage clears (e.g. a brief load balancer or
     * CDN hiccup in front of the Portal).
     */
    private const RETRYABLE_HTTP_STATUS_CODES = [
        self::HTTP_STATUS_BAD_GATEWAY,
        self::HTTP_STATUS_SERVICE_UNAVAILABLE,
        self::HTTP_STATUS_GATEWAY_TIMEOUT,
    ];

    private ApiClient $apiClient;
    /** @var array<class-string, object> */
    private array $serviceInstances = [];

    /**
     * Initializes the SDK Provider with the given settings.
     *
     * It sets up the API Client, including authentication credentials and
     * the "Smart URL" logic for the API host.
     *
     * @param Settings $settings
     * @param ClientMetadataProviderInterface|null $clientMetadataProvider Identifies the
     *        shop system and plugin to the Wallee Portal. Optional: without one, calls carry no
     *        identification headers and work exactly as before.
     * @param CacheInterface|null $cache A PSR-16 cache a client may supply to enable
     *        caching for whichever gateways opt into it (see
     *        {@see \Wallee\PluginCore\SharedKernel\CacheAwareTrait}). Entirely
     *        optional: without one, every gateway falls through to an uncached call and
     *        behaves exactly as before this parameter existed.
     */
    public function __construct(
        private readonly Settings $settings,
        ?ClientMetadataProviderInterface $clientMetadataProvider = null,
        private readonly ?CacheInterface $cache = null,
    ) {
        // Use the getter methods to retrieve the values
        $this->apiClient = new ApiClient($settings->getUserId(), $settings->getApiKey());

        $clientMetadata = $clientMetadataProvider?->getClientMetadata();
        if ($clientMetadata !== null) {
            // This SDK registers defaults one at a time, leaving its own headers intact.
            foreach ($clientMetadata->toHeaders() as $name => $value) {
                $this->apiClient->addDefaultHeader($name, $value);
            }
        }

        $baseUrl = $settings->getBaseUrl();
        if (!empty($baseUrl)) {
            $host = $baseUrl;
            // Ensure protocol is present
            if (!str_starts_with($host, 'http://') && !str_starts_with($host, 'https://')) {
                $host = 'https://' . $host;
            }
            // Smart URL Logic: Check for path (URI), append /api if missing
            $parts = parse_url($host);
            if (!isset($parts['path']) || $parts['path'] === '' || $parts['path'] === '/') {
                $host = rtrim($host, '/') . '/api';
            }
            $this->apiClient->setBasePath($host);
        }
    }

    /**
     * Extracts the API's own explanation from a response body.
     *
     * The body is the raw JSON text or an already decoded object or array; the
     * explanation is its `message` field.
     *
     * @return string|null The message, or null when the body carries none.
     */
    private static function apiMessage(mixed $body): ?string
    {
        if (is_string($body)) {
            $body = json_decode($body, true);
        }

        if (is_object($body)) {
            $message = method_exists($body, 'getMessage') ? $body->getMessage() : ($body->message ?? null);
        } else {
            $message = is_array($body) ? ($body['message'] ?? null) : null;
        }

        return is_string($message) && trim($message) !== '' ? trim($message) : null;
    }

    /**
     * Renders identifying context as a readable `key=value` list for an exception message.
     *
     * Only scalars are rendered; anything else has no useful short form and would make
     * the message harder to read rather than easier.
     *
     * @param array<string, mixed> $context Identifying context.
     * @return string A description such as `spaceId=42, transactionId=1234`.
     */
    private static function describeContext(array $context): string
    {
        $parts = [];

        foreach ($context as $key => $value) {
            if (is_scalar($value)) {
                $parts[] = $key . '=' . (string)$value;
            }
        }

        return implode(', ', $parts);
    }

    /**
     * Describes a failure for an exception message.
     *
     * For an API rejection, the API's own message with the HTTP status, e.g.
     * `[422] Only transactions in states ... are allowed to be refunded.`: the HTTP
     * client's message cuts the response body short, often before that explanation.
     * Any other failure keeps its own message.
     */
    private static function describeFailure(\Throwable $exception): string
    {
        if ($exception instanceof ApiException) {
            $apiMessage = self::apiMessage($exception->getResponseBody());
            if ($apiMessage !== null) {
                return sprintf('[%d] %s', $exception->getCode(), $apiMessage);
            }
        }

        return $exception->getMessage();
    }

    /**
     * Returns the API client.
     *
     * This allows consumer applications to reuse the same configured client instance
     * and avoid duplicating the host URL formatting logic.
     *
     * @return ApiClient
     */
    public function getApiClient(): ApiClient
    {
        return $this->apiClient;
    }

    /**
     * Returns the client-supplied cache, or null when none was configured.
     *
     * Nullable by design: a gateway using {@see \Wallee\PluginCore\SharedKernel\CacheAwareTrait}
     * checks this and falls through to an uncached call when it is null, so
     * caching stays strictly opt-in from the client's side.
     *
     * @return CacheInterface|null The configured cache, or null.
     */
    public function getCache(): ?CacheInterface
    {
        return $this->cache;
    }


    /**
     * Gets or creates an instance of the requested SDK service.
     * @template T of object
     * @param class-string<T> $serviceClass
     * @return T
     */
    public function getService(string $serviceClass): object
    {
        if (!isset($this->serviceInstances[$serviceClass])) {
            if (!class_exists($serviceClass) || !method_exists($serviceClass, '__construct')) {
                throw new \InvalidArgumentException("Invalid SDK service class provided: {$serviceClass}");
            }
            $this->serviceInstances[$serviceClass] = new $serviceClass($this->apiClient);
        }
        return $this->serviceInstances[$serviceClass];
    }

    /**
     * Gets the configured Space ID.
     *
     * Resolved on demand rather than in the constructor, so a consumer that only
     * reads non-space-scoped data — the Wallee Portal's global reference data, say — can
     * build a provider without configuring a space at all. A missing or invalid
     * Space ID therefore surfaces here, when something actually asks for one.
     *
     * @return int The configured Space ID.
     * @throws \InvalidArgumentException If no valid Space ID is configured.
     */
    public function getSpaceId(): int
    {
        return $this->settings->getSpaceId();
    }

    /**
     * Whether an SDK failure is retryable, so retrying the same request may succeed.
     *
     * A connection error means the request never reached the Wallee
     * Wallee Portal: nothing was processed, so replaying it is safe and is expected to
     * succeed once the network recovers. A 502/503/504 ApiException means a response
     * did come back, but from infrastructure in front of the Portal rather than the
     * Portal itself — the same "nothing was processed" reasoning applies. Everything
     * else is treated as terminal, which is the safe default — retrying a rejected
     * request only repeats the rejection.
     *
     * @param \Throwable $exception The SDK failure to classify.
     * @return bool True when the failure is retryable.
     */
    private static function isRetryable(\Throwable $exception): bool
    {
        return $exception instanceof ConnectionException
            || ($exception instanceof ApiException && in_array($exception->getCode(), self::RETRYABLE_HTTP_STATUS_CODES, true));
    }

    /**
     * Builds the domain exception for a raw SDK response the gateway cannot interpret.
     *
     * Complements {@see wrapException()}: that one wraps a thrown failure, this one
     * covers the case where the SDK call itself succeeded but returned a shape the
     * gateway does not recognise. Nothing threw, so there is no previous throwable —
     * the failure originates in the response itself, not in an exception from the SDK.
     *
     * @template T of AbstractDomainException
     * @param class-string<T> $exceptionClass The domain exception to instantiate.
     * @param string $operation The SDK operation name, for the message.
     * @param array<string, mixed> $context Identifying context, e.g. spaceId and transactionId.
     * @param string $clientMessage The user-facing message, wrapped in a LocalizedString.
     * @return T The domain exception, ready for the caller to throw.
     */
    public static function unexpectedResponseException(
        string $exceptionClass,
        string $operation,
        array $context,
        string $clientMessage,
    ): AbstractDomainException {
        $contextString = self::describeContext($context);

        $message = $contextString === ''
            ? sprintf('Unexpected response for operation %s', $operation)
            : sprintf('Unexpected response for operation %s [%s]', $operation, $contextString);

        return new $exceptionClass($message, new LocalizedString($clientMessage));
    }

    /**
     * Wraps a raw SDK failure in a typed domain exception.
     *
     * Every gateway turns transport-level failures into its own domain exception, and
     * they were all building the same message by hand. Composing it here keeps that
     * format in one place; the gateway still owns the decision of *which* exception
     * type to raise, and its own logging.
     *
     * Static because it reads no instance state — it only formats. That also keeps it
     * out of reach of a mocked SdkProvider, so a gateway test asserting on a domain
     * exception exercises the real formatter instead of a stub.
     *
     * Constrained to {@see AbstractDomainException} rather than plain \Exception: the
     * constructor called below takes a LocalizedString where \Exception takes an int
     * code, so a looser bound would let a class through that cannot be built this way.
     *
     * @template T of AbstractDomainException
     * @param \Throwable $exception The SDK failure to wrap, kept as the previous throwable.
     * @param class-string<T> $exceptionClass The domain exception to instantiate.
     * @param string $operation The SDK operation name, for the message.
     * @param array<string, mixed> $context Identifying context, e.g. spaceId and transactionId.
     * @param string $clientMessage The user-facing message, wrapped in a LocalizedString.
     * @return T The domain exception, ready for the caller to throw.
     */
    public static function wrapException(
        \Throwable $exception,
        string $exceptionClass,
        string $operation,
        array $context,
        string $clientMessage,
    ): AbstractDomainException {
        $contextString = self::describeContext($context);
        $failure = self::describeFailure($exception);

        $message = $contextString === ''
            ? sprintf('Operation %s failed: %s', $operation, $failure)
            : sprintf('Operation %s failed for [%s]: %s', $operation, $contextString, $failure);

        $domainException = new $exceptionClass(
            $message,
            new LocalizedString($clientMessage),
            $exception,
        );

        // Classified here rather than in each gateway so that every domain reports a
        // retryable failure the same way. A gateway can still add causes only it can
        // recognise — a version conflict, say — by calling withRetryable() itself.
        if (self::isRetryable($exception)) {
            $domainException->withRetryable(true);
        }

        return $domainException;
    }
}
