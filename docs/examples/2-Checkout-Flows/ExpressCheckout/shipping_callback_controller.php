<?php

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../../../vendor/autoload.php';
// Loaded explicitly because docs/ is not in composer's autoload map, and the
// LoggerInterface must be in place before SimpleLogger implements it.
require_once __DIR__ . '/../../../../src/Log/LoggerInterface.php';
require_once __DIR__ . '/../../Common/SimpleLogger.php';
require_once __DIR__ . '/ExampleSessionPersistenceAdapter.php';
require_once __DIR__ . '/ExampleShippingOptionsProvider.php';
require_once __DIR__ . '/ExamplePlatformOrderProvisioner.php';

use Wallee\PluginCore\Examples\Common\SimpleLogger;
use Wallee\PluginCore\Examples\ExpressCheckout\ExamplePlatformOrderProvisioner;
use Wallee\PluginCore\Examples\ExpressCheckout\ExampleSessionPersistenceAdapter;
use Wallee\PluginCore\Examples\ExpressCheckout\ExampleShippingOptionsProvider;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\InvalidShippingCallbackException;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutGatewayInterface;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutService;
use Wallee\PluginCore\ExpressCheckout\ReconciliationService;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\ExpressCheckout\ShippingCallbackHandler;
use Wallee\PluginCore\Http\Request;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\SharedKernel\Url;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * The shipping callback route: what the controller does, and the one thing it decides.
 *
 *     php shipping_callback_controller.php
 *
 * While the customer edits their address inside the wallet, the Wallee Portal POSTs to
 * this route — the session UUID in the URL, the partial address in the body — and waits for delivery
 * options. The controller below is almost nothing, which is the point: it throttles, it parses the
 * UUID, it hands the request to ShippingCallbackHandler, and it picks an HTTP status. Everything
 * protective — resolving the UUID before any quoting, keeping order data out of the answer — happens
 * inside the handler, where a controller cannot skip it.
 *
 * The one decision a controller owns is the status line, and it has to get this split right:
 *
 *   - options offered ............ 200 with the options
 *   - business decline ........... 200 with the decline          ← not an error
 *   - malformed UUID ............. 400
 *   - UUID this shop never issued  404                             ← not a 500
 *   - anything else .............. 500
 *
 * A decline is a *successful* callback carrying "we do not ship there"; the wallet renders it as a
 * graceful message. A 5xx instead breaks the wallet sheet. And an unknown UUID is bot traffic on a
 * public route, not an outage: a 500 there pages whoever is on call for nothing.
 *
 * Two notes on what this script stands in for:
 *
 * - **The framework.** `handleShippingCallback()` is a plain function taking plain arrays. In a shop
 *   it is a controller action, the UUID comes from the router and the body from the request object,
 *   wrapped through `Request::fromSymfonyRequest()`, `Request::fromMagentoRequest()` or
 *   `Request::fromWordPress()`.
 * - **The Portal.** Nothing on this route ever calls the Portal — the handler reads the shop's own
 *   storage and asks the shop's own shipping engine. The gateway stand-in at the bottom exists only
 *   so ExpressCheckoutService can be constructed without credentials; in a shop the container injects
 *   the real one, and it is never reached from here.
 */

// ---------------------------------------------------------------------------
// Stand-ins
// ---------------------------------------------------------------------------

/**
 * Where the shop plugin attaches throttling.
 *
 * A fixed window per caller, in memory, which is enough to show the shape. A real shop uses the
 * platform's rate limiter or the web server's — the point is *where* it sits (first, before the
 * UUID is parsed) and *what* it keys on (the caller, and ideally the payload), not how it counts.
 */
class ExampleRateLimiter
{
    /** @var array<string, int> */
    private array $seen = [];

    public function __construct(private readonly int $limit)
    {
    }

    public function allow(string $clientIp): bool
    {
        $this->seen[$clientIp] = ($this->seen[$clientIp] ?? 0) + 1;

        return $this->seen[$clientIp] <= $this->limit;
    }
}

/**
 * A gateway that is never reached.
 *
 * **Not something a shop plugin implements.** `ExpressCheckoutGatewayInterface` is implemented inside
 * PluginCore by `ExpressCheckoutGateway`, which owns the SDK. This stand-in exists only so the
 * service can be built without credentials — and it throws on every method, which is the proof that
 * nothing on the shipping callback route talks to the Portal.
 */
class ExampleUnreachedGateway implements ExpressCheckoutGatewayInterface
{
    use RequestHeaderAwareTrait;

    public function createSession(ExpressCheckoutContext $context, SessionUuid $sessionUuid): never
    {
        throw new ExpressCheckoutException('The shipping callback route never creates a session.', new LocalizedString('Unavailable.'));
    }

    public function readSession(int $sessionId): never
    {
        throw new ExpressCheckoutException('The shipping callback route never reads a session.', new LocalizedString('Unavailable.'));
    }

    public function processSession(int $sessionId, string $merchantReference, Url $successUrl, Url $failureUrl): never
    {
        throw new ExpressCheckoutException('The shipping callback route never processes a session.', new LocalizedString('Unavailable.'));
    }
}

// ---------------------------------------------------------------------------
// Wiring
// ---------------------------------------------------------------------------

// In a shop this is container configuration, done once, and the same service serves every route.
// The handler takes the service (which owns the UUID resolution both inbound routes share), the
// shop's shipping provider, and a logger.
$logger = new SimpleLogger();
$persistence = new ExampleSessionPersistenceAdapter(sys_get_temp_dir() . '/express-checkout-callback-demo.json');

$service = new ExpressCheckoutService(
    new ExampleUnreachedGateway(),
    new ReconciliationService($logger),
    $persistence,
    new ExamplePlatformOrderProvisioner(), // never reached on this route
    $logger,
);

$handler = new ShippingCallbackHandler($service, new ExampleShippingOptionsProvider(), $logger);

$throttle = new ExampleRateLimiter(limit: 6);

// ---------------------------------------------------------------------------
// The action — POST /express-checkout/shipping?sessionUuid=...
// ---------------------------------------------------------------------------

/**
 * Answers one shipping callback.
 *
 * @param array<string, string> $query The inbound query parameters: the router's view of the URL.
 * @param array<string, mixed> $body The decoded JSON body.
 * @param string $clientIp Who is calling, for the throttle.
 * @return array{status: int, body: string} The status to answer with, and the JSON to answer it with.
 */
function handleShippingCallback(
    ShippingCallbackHandler $handler,
    ExampleRateLimiter $throttle,
    array $query,
    array $body,
    string $clientIp,
): array {
    // 1. Throttle FIRST — before the UUID is parsed, before storage is touched. This route is
    //    public and unauthenticated; the UUID makes it hard to find and does nothing to limit how
    //    often a found route is called. Unthrottled, it is a pricing oracle anyone can enumerate
    //    addresses against, and a way to exhaust the shipping engine. Key the limit on the caller
    //    (IP) and, if your platform can, on the payload. This is a shop plugin obligation, not a hardening
    //    step for later.
    if (!$throttle->allow($clientIp)) {
        return ['status' => 429, 'body' => '{}'];
    }

    // 2. Reject anything malformed before it reaches storage. SessionUuid has no public
    //    constructor, so this is the only way an inbound value becomes one.
    try {
        $sessionUuid = SessionUuid::fromString($query[ExpressCheckoutService::SESSION_UUID_PARAMETER] ?? '');
    } catch (\InvalidArgumentException) {
        return ['status' => 400, 'body' => '{}'];
    }

    // 3. Wrap the framework request. Headers, body and raw body — the UUID is not in here, it
    //    came from the URL, which is why the handler takes it separately.
    $request = Request::create(['Content-Type' => 'application/json'], $body, (string)json_encode($body));

    // 4. Delegate. The handler resolves the UUID, checks the body against it, translates the
    //    address and asks the provider — in that order, and the controller cannot reorder it.
    try {
        $responseBody = $handler->handle($sessionUuid, $request);
    } catch (SessionNotFoundException) {
        // 4xx, never 5xx. Unrecognised traffic is the expected shape of a public route.
        return ['status' => 404, 'body' => '{}'];
    } catch (InvalidShippingCallbackException) {
        // 4xx: the request is wrong — no country, no currency, or the body names another session.
        return ['status' => 400, 'body' => '{}'];
    } catch (ExpressCheckoutException) {
        // The shop could not answer: storage down or shipping engine crashed. This is the only
        // path that is allowed to be a 5xx. Say nothing in the body —
        // the handler already logged the cause, with the exception, and the wallet cannot act on it.
        return ['status' => 500, 'body' => '{}'];
    }

    // 5. HTTP 200 — for BOTH outcomes. A decline is an answer the wallet renders, not an error.
    //    Emit the body exactly as the handler returned it; do not rebuild it by hand, because the
    //    result type behind it is what keeps order and customer data out of the answer.
    return ['status' => 200, 'body' => $responseBody];
}

// ---------------------------------------------------------------------------
// Walking the route
// ---------------------------------------------------------------------------

// The session was created earlier: ExpressCheckoutService::createSession() minted this UUID and
// stored the correlation before the widget could load. Here that is stood in for with a direct
// persist().
$issued = SessionUuid::generate();
$persistence->persist($issued, 42);

$walk = static function (string $title, array $query, array $body, string $ip = '203.0.113.7') use ($handler, $throttle): void {
    echo "\n=== {$title} ===\n";
    $answer = handleShippingCallback($handler, $throttle, $query, $body, $ip);
    echo sprintf("  %d %s\n", $answer['status'], $answer['body']);
};

$walk('A German address: options offered', [
    'sessionUuid' => $issued->value,
], [
    'expressCheckoutId' => 42,
    'requestId' => 'req-0001',
    'countryCode' => 'DE',
    'currency' => 'EUR',
    'language' => 'de',
    'postalCode' => '10117',
    'city' => 'Berlin',
]);

$walk('The customer switches to Australia: a decline, still 200', [
    'sessionUuid' => $issued->value,
], [
    'expressCheckoutId' => 42,
    'requestId' => 'req-0002',
    'countryCode' => 'AU',
    'currency' => 'EUR',
    'language' => 'en',
]);

$walk('A UUID this shop never issued: 404, nothing quoted', [
    'sessionUuid' => SessionUuid::generate()->value,
], [
    'requestId' => 'req-0003',
    'countryCode' => 'DE',
    'currency' => 'EUR',
    'language' => 'de',
]);

$walk('Not a UUID at all: 400, storage never consulted', [
    'sessionUuid' => '42',
], [
    'requestId' => 'req-0004',
    'countryCode' => 'DE',
    'currency' => 'EUR',
    'language' => 'de',
]);

$walk('The body names another session: 400, nothing quoted', [
    'sessionUuid' => $issued->value,
], [
    'expressCheckoutId' => 43,
    'requestId' => 'req-0005',
    'countryCode' => 'DE',
    'currency' => 'EUR',
    'language' => 'de',
]);

$walk('No currency in the body: 400, nothing quoted', [
    'sessionUuid' => $issued->value,
], [
    'expressCheckoutId' => 42,
    'requestId' => 'req-0006',
    'countryCode' => 'DE',
]);

// The limiter allowed six calls from this address and this is the seventh: a throttled caller is
// stopped before the UUID is even parsed, let alone storage consulted.
$walk('The same caller, once too often: 429 before anything runs', [
    'sessionUuid' => $issued->value,
], [
    'expressCheckoutId' => 42,
    'requestId' => 'req-0007',
    'countryCode' => 'DE',
    'currency' => 'EUR',
    'language' => 'de',
]);

echo "\n";
