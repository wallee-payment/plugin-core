<?php

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../../../vendor/autoload.php';
// Loaded explicitly because docs/ is not in composer's autoload map, and the
// LoggerInterface must be in place before SimpleLogger implements it.
require_once __DIR__ . '/../../../../src/Log/LoggerInterface.php';
require_once __DIR__ . '/../../Common/SimpleLogger.php';
require_once __DIR__ . '/ExampleSessionPersistenceAdapter.php';
require_once __DIR__ . '/ExamplePlatformOrderProvisioner.php';

use Wallee\PluginCore\Address\Address;
use Wallee\PluginCore\Examples\Common\SimpleLogger;
use Wallee\PluginCore\Examples\ExpressCheckout\ExamplePlatformOrderProvisioner;
use Wallee\PluginCore\Examples\ExpressCheckout\ExampleSessionPersistenceAdapter;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutSession;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\ReconciliationFailedException;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutGatewayInterface;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutService;
use Wallee\PluginCore\ExpressCheckout\ReconciliationService;
use Wallee\PluginCore\ExpressCheckout\SessionCreation;
use Wallee\PluginCore\ExpressCheckout\SessionToken;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\SharedKernel\RequestHeaderAwareTrait;
use Wallee\PluginCore\Shipping\ShippingOption;
use Wallee\PluginCore\Shipping\ShippingOptionCollection;
use Wallee\PluginCore\ExpressCheckout\State;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Render\ExpressCheckoutRenderOptions;
use Wallee\PluginCore\Render\ExpressCheckoutRenderService;
use Wallee\PluginCore\Settings\DefaultSettingsProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * The three controller actions an Express Checkout integration needs, and how the service is wired
 * into them.
 *
 *     php express_checkout_controller.php
 *
 * The shapes here are a shop's: a page renders the wallet widget, an endpoint creates the session
 * once the widget scrolls into view, and a route receives the customer after they approve. What goes in them is almost nothing — which is the point. The orderings that
 * make the flow safe live inside ExpressCheckoutService, not in this file, and a controller cannot
 * get them wrong because it cannot reach them.
 *
 * Two notes on what this script stands in for:
 *
 * - **The Portal.** A stand-in appears near the top of this file so the approval half can be
 *   walked end to end without credentials or a wallet; in production the gateway is the real one,
 *   built from SdkProvider.
 * - **The framework.** `handlePageRender()`, `handleSessionRequest()` and `handleApprovalReturn()` are plain functions
 *   taking plain arrays. In a shop they are controller actions taking a request object, and the
 *   `return` values below are what each one renders or redirects to.
 */

// ---------------------------------------------------------------------------
// Stand-ins
// ---------------------------------------------------------------------------

/**
 * The Portal's half of the conversation.
 *
 * **Not something a shop plugin implements.** `ExpressCheckoutGatewayInterface` is implemented inside
 * PluginCore by `ExpressCheckoutGateway`, which owns the SDK; this stand-in plays the
 * Wallee Portal so the whole approval can run without credentials or a wallet.
 */
class ExamplePortalGateway implements ExpressCheckoutGatewayInterface
{
    // withHeader() returns a copy. The real gateway's copy sends the header; this stand-in has no
    // API to send it to.
    use RequestHeaderAwareTrait;

    public static ?SessionUuid $lastSessionUuid = null;

    private bool $processed = false;

    public function createSession(ExpressCheckoutContext $context, SessionUuid $sessionUuid): SessionCreation
    {
        // Note what arrives: the URLs already carry the UUID. Decorating them is the service's job.
        echo sprintf("  callback url the Portal was given: %s\n", $context->shippingCallbackBaseUrl);

        self::$lastSessionUuid = $sessionUuid;

        return new SessionCreation(884422, $sessionUuid, new SessionToken('tok_demo_9f3b'));
    }

    public function readSession(int $sessionId): ExpressCheckoutSession
    {
        $address = new Address();
        $address->country = 'DE';
        $address->postcode = '10115';

        // Selecting a delivery option in the wallet adds a SHIPPING line the original cart never
        // had, and the amount the session charges includes it. An expectation rebuilt without it
        // fails reconciliation — which is why the provisioner adds one.
        return new ExpressCheckoutSession(
            $sessionId,
            405,
            $this->processed ? State::AUTHORIZED : State::APPROVED,
            new CurrencyCode('EUR'),
            24.99,
            new ShippingOptionCollection(
                new ShippingOption('standard', 'Standard delivery', 4.99, new CurrencyCode('EUR'), selected: true),
            ),
            shippingAddress: $address,
            transactionId: $this->processed ? 773311 : null,
        );
    }

    public function processSession(int $sessionId, string $merchantReference, Url $successUrl, Url $failureUrl): Url
    {
        // The reference and both result pages arrive exactly as the provisioner returned them. The
        // transaction carries the reference onward, and the transaction webhook is how the shop
        // finds its order again.
        echo sprintf("  charged, carrying merchant reference %s\n", $merchantReference);
        echo sprintf("  success page %s, failure page %s\n", $successUrl, $failureUrl);

        $this->processed = true;

        return new Url('https://portal.example/3ds/challenge/' . $sessionId);
    }
}

/**
 * The shop's configuration, reduced to what this script reads. In a shop this is the settings
 * provider the plugin already has; the one addition Express Checkout asks of it is the toggle.
 */
class ExampleSettingsProvider extends DefaultSettingsProvider
{
    public function getSpaceId(): ?int
    {
        return 405;
    }

    public function getUserId(): ?int
    {
        return 1;
    }

    public function getApiKey(): ?string
    {
        return 'not-used-by-this-script';
    }

    public function isExpressCheckoutEnabled(): ?bool
    {
        // Read from the merchant's configuration in a shop. Null means off.
        return true;
    }
}

// ---------------------------------------------------------------------------
// Wiring
// ---------------------------------------------------------------------------

// In a shop this is container configuration, done once. Note what the service needs: the gateway,
// the reconciliation defence, the shop's two adapters, and a logger. All of them are constructor
// dependencies, so no route can reach processing without reconciliation or without the shop's
// own storage.
$logger = new SimpleLogger();

$service = new ExpressCheckoutService(
    // Production: new ExpressCheckoutGateway($sdkProvider, $logger)
    new ExamplePortalGateway(),
    new ReconciliationService($logger),
    new ExampleSessionPersistenceAdapter(sys_get_temp_dir() . '/express-checkout-controller-demo.json'),
    new ExamplePlatformOrderProvisioner(),
    $logger,
);

// The render service owns the settings toggle and the script host. The session endpoint asks it
// before creating a session at all, and uses it to answer with the token.
$renderService = new ExpressCheckoutRenderService(new Settings(new ExampleSettingsProvider()), $logger);

@unlink(sys_get_temp_dir() . '/express-checkout-controller-demo.json');

// ---------------------------------------------------------------------------
// Action 1 — GET /cart (or any page that shows the widget)
// ---------------------------------------------------------------------------

/**
 * Places the wallet widget on a page. Creates nothing.
 *
 * The rendered script waits until the container scrolls into view and only then asks the session
 * endpoint (Action 2) for a session. A visitor who never reaches the widget creates no session on
 * the Wallee Portal.
 *
 * @param string $formKey The shop's protection against cross-site requests, carried in the endpoint URL.
 * @param string|null $cspNonce The nonce of the page's Content-Security-Policy header, when it sends one.
 * @return string The markup to place on the page — empty when Express Checkout is off.
 */
function handlePageRender(ExpressCheckoutRenderService $renderService, string $formKey, ?string $cspNonce = null): string
{
    $sessionEndpoint = new Url('https://shop.example/express-checkout/session?form_key=' . urlencode($formKey));
    $options = new ExpressCheckoutRenderOptions(maxColumns: 3, nonce: $cspNonce);

    return $renderService->renderHtml($sessionEndpoint, $options);
}

// ---------------------------------------------------------------------------
// Action 2 — POST /express-checkout/session?form_key=...
// ---------------------------------------------------------------------------

/**
 * Creates the session for the current cart once the widget is visible, and answers with its token.
 *
 * A public route that creates something on the Wallee Portal, so the shop guards it
 * like any other POST route: the form key, and a rate limit per client in front of it (see the
 * throttle in shipping_callback_controller.php).
 *
 * Everything protective happens inside the one call: the session UUID is minted from a CSPRNG, the
 * shop's base URLs are decorated with it, and the correlation is stored before the call returns —
 * so the widget cannot fire a shipping callback the shop is unable to resolve.
 *
 * @return array{status: int, body: string} What the endpoint answers.
 */
function handleSessionRequest(
    ExpressCheckoutService $service,
    ExpressCheckoutRenderService $renderService,
    string $expectedFormKey,
    string $formKey,
): array {
    if (!hash_equals($expectedFormKey, $formKey)) {
        return ['status' => 403, 'body' => ''];
    }

    // The page rendered no widget when the feature is off, but the route is public.
    if (!$renderService->isEnabled()) {
        return ['status' => 404, 'body' => ''];
    }

    $context = new ExpressCheckoutContext();
    $context->spaceId = 405;
    $context->currencyCode = new CurrencyCode('EUR');

    // The shop's own routes, WITHOUT any session identifier. PluginCore appends it.
    $context->merchantRedirectBaseUrl = new Url('https://shop.example/express-checkout/return');
    $context->shippingCallbackBaseUrl = new Url('https://shop.example/express-checkout/shipping');

    // The cart as it is now, from the customer's own session. No delivery line: the customer has
    // not chosen an address yet.
    $context->lineItems = new LineItemCollection(exampleLineItem('sku-1', 20.0, LineItem::TYPE_PRODUCT));

    try {
        // withHeader() returns a copy of the service whose API calls carry the header; $service
        // itself sends no extra header. Use it for a value your plugin reports for one call only.
        $creation = $service
            ->withHeader('x-example-header', 'example-value')
            ->createSession($context);
    } catch (ExpressCheckoutException) {
        // The script hides the widget on any non-2xx answer and standard checkout stays. Nothing
        // was charged — a session only costs money once it is processed.
        return ['status' => 503, 'body' => ''];
    }

    // Only the token reaches the browser. The sessionUuid is server-side: it identifies the session
    // on the shop's own unauthenticated routes. The response method takes the token, not the session.
    return ['status' => 200, 'body' => $renderService->renderSessionResponse($creation->sessionToken)];
}

// ---------------------------------------------------------------------------
// Action 3 — GET /express-checkout/return?sessionUuid=...
// ---------------------------------------------------------------------------

/**
 * Receives the customer back from the wallet and completes the purchase.
 *
 * The whole approval — resolve, read, provision, reconcile, process, read, link — is one call. A
 * controller does not sequence those steps and cannot reorder them; it parses the UUID, calls the
 * service, and redirects to whatever it is handed.
 *
 * @param array<string, string> $query The inbound query parameters.
 * @return array{redirectTo: string, status: int} Where to send the browser, and the status to answer with.
 */
function handleApprovalReturn(ExpressCheckoutService $service, array $query): array
{
    // Reject anything malformed before it reaches storage. SessionUuid has no public constructor,
    // so this is the only way an inbound value becomes one.
    try {
        $sessionUuid = SessionUuid::fromString($query['sessionUuid'] ?? '');
    } catch (\InvalidArgumentException) {
        return ['redirectTo' => '/cart?error=invalid-session', 'status' => 400];
    }

    try {
        // A real shop checks here whether this UUID already produced an order, and if so redirects
        // to it instead of continuing. Browsers refresh and go back, and past this point a second
        // call is a second charge.

        $result = $service->processApproval($sessionUuid);
    } catch (SessionNotFoundException) {
        // 4xx, never 5xx. This route is public, and unrecognised traffic is mostly bots: a 500
        // would tell the Portal the shop is broken and wake up whoever is on call.
        return ['redirectTo' => '/cart?error=unknown-session', 'status' => 404];
    } catch (ReconciliationFailedException $e) {
        // Nothing has been charged. Abandon the local order, restore the cart, and say which check
        // disagreed — "delivery cost changed" and "currency mismatch" need different messages.
        return ['redirectTo' => '/cart?error=' . urlencode($e->check), 'status' => 302];
    } catch (ExpressCheckoutException) {
        // Ambiguous failures land here too, so do NOT roll the order back: the wallet may already
        // have been charged. Leave it pending and let the transaction webhook decide.
        return ['redirectTo' => '/cart?error=checkout-failed', 'status' => 302];
    }

    // Redirect to this unchanged. It may be a 3-D Secure challenge rather than a success page, and
    // a declined card arrives here as an ordinary redirect — never as an exception. What actually
    // happened arrives later, as a transaction webhook.
    return ['redirectTo' => $result->redirectUrl->value, 'status' => 302];
}

// ---------------------------------------------------------------------------
// Walking both actions
// ---------------------------------------------------------------------------

echo "\n=== Action 1: rendering the page ===\n";

$formKey = bin2hex(random_bytes(8));
$pageHtml = handlePageRender($renderService, $formKey, cspNonce: bin2hex(random_bytes(16)));

echo sprintf(
    "  %d bytes of widget markup, no session yet (Portal asked to create: %s)\n",
    strlen($pageHtml),
    ExamplePortalGateway::$lastSessionUuid === null ? 'no' : 'yes',
);

echo "\n=== Action 2: the widget scrolled into view ===\n";

$session = handleSessionRequest($service, $renderService, $formKey, $formKey);
echo sprintf("  %d %s\n", $session['status'], $session['body']);

echo "\n=== Action 2 again, without the form key ===\n";

$forged = handleSessionRequest($service, $renderService, $formKey, 'forged');
echo sprintf("  %d\n", $forged['status']);

echo "\n=== Action 3: the customer approved and came back ===\n";

$answer = handleApprovalReturn($service, [
    'sessionUuid' => (string)ExamplePortalGateway::$lastSessionUuid,
]);

echo sprintf("  %d → %s\n", $answer['status'], $answer['redirectTo']);

echo "\n=== Action 3 again, with a UUID this shop never issued ===\n";

$rejected = handleApprovalReturn($service, [
    'sessionUuid' => (string)SessionUuid::generate(),
]);

echo sprintf("  %d → %s\n", $rejected['status'], $rejected['redirectTo']);
echo "\n";

function exampleLineItem(string $sku, float $amount, string $type): LineItem
{
    $lineItem = new LineItem();
    $lineItem->uniqueId = $sku;
    $lineItem->sku = $sku;
    $lineItem->name = $sku;
    $lineItem->quantity = 1.0;
    $lineItem->amountIncludingTax = $amount;
    $lineItem->unitPriceIncludingTax = $amount;
    $lineItem->type = $type;

    return $lineItem;
}
