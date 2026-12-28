<?php

declare(strict_types=1);

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * A one-product shop running the whole Express Checkout flow against the Wallee
 * Portal, with a log on every page that shows what happens at each step.
 *
 * Start it with run.sh in this folder, never directly: run.sh checks the environment, starts PHP's
 * built-in server with this file as its router, and opens the tunnel the Portal needs to reach it.
 *
 * Routes:
 *
 *   GET  /                              the product page; the widget is in place but hidden (Action 1)
 *   POST /session                       creates the session once the widget is visible (Action 2)
 *   POST /shipping?sessionUuid=...      the Portal asks for delivery options for an address
 *   GET  /return?sessionUuid=...        the customer is back from the wallet (Action 3)
 *   GET  /checkout/order/{ref}/success  the order's result pages, handed to processing
 *   GET  /checkout/order/{ref}/failure
 *   GET  /log                           the log lines every page polls
 *   POST /client-log                    what the page's own script reports
 *
 * Everything runs in the TEST authorization environment of the space in PLUGINCORE_DEMO_SPACE_ID,
 * so nothing real is charged. The shop's adapters are the three examples next to this folder.
 */

if (PHP_SAPI !== 'cli-server') {
    fwrite(STDERR, "Start the live shop with run.sh in this folder.\n");
    exit(1);
}

// A failure must never reach the browser: an error page can dump the SDK configuration, API key
// included. Errors go to the terminal running the server only.
ini_set('display_errors', '0');
ini_set('html_errors', '0');
ini_set('log_errors', '1');

// Whatever the shared example helpers echo is captured and moved into the log; see respond().
ob_start();

require __DIR__ . '/../../../Common/bootstrap.php';
require_once __DIR__ . '/../ExampleSessionPersistenceAdapter.php';
require_once __DIR__ . '/../ExampleShippingOptionsProvider.php';
require_once __DIR__ . '/../ExamplePlatformOrderProvisioner.php';
require_once __DIR__ . '/LiveShopLog.php';

use Wallee\PluginCore\Examples\Common\EnvSettingsProvider;
use Wallee\PluginCore\Examples\ExpressCheckout\ExamplePlatformOrderProvisioner;
use Wallee\PluginCore\Examples\ExpressCheckout\ExampleSessionPersistenceAdapter;
use Wallee\PluginCore\Examples\ExpressCheckout\ExampleShippingOptionsProvider;
use Wallee\PluginCore\Examples\ExpressCheckout\LiveShop\LiveShopLog;
use Wallee\PluginCore\Examples\ExpressCheckout\LiveShop\PluginCoreLogBridge;
use Wallee\PluginCore\ExpressCheckout\AuthorizationEnvironment;
use Wallee\PluginCore\ExpressCheckout\Exception\ExpressCheckoutException;
use Wallee\PluginCore\ExpressCheckout\Exception\InvalidShippingCallbackException;
use Wallee\PluginCore\ExpressCheckout\Exception\ReconciliationFailedException;
use Wallee\PluginCore\ExpressCheckout\Exception\SessionNotFoundException;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutContext;
use Wallee\PluginCore\ExpressCheckout\ExpressCheckoutService;
use Wallee\PluginCore\ExpressCheckout\ReconciliationService;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\ExpressCheckout\ShippingCallbackHandler;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\Http\Request;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Render\ExpressCheckoutRenderOptions;
use Wallee\PluginCore\Render\ExpressCheckoutRenderService;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\ExpressCheckoutGateway;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;
use Wallee\PluginCore\Tax\Tax;

const LIVE_SHOP_FORM_KEY_COOKIE = 'live_shop_form_key';

/**
 * The quantity chosen on the product page. The page writes it; the session endpoint and the order
 * rebuild after approval read it, so both see the same cart.
 */
const LIVE_SHOP_QUANTITY_COOKIE = 'live_shop_quantity';

/**
 * Every page: the log panel, polling the run's log once a second from its first line.
 */
const LOG_SCRIPT = <<<'HTML'
    <script>
    (function () {
      var list = document.getElementById("log");
      var next = 0;
      function poll() {
        fetch("/log?from=" + next, { cache: "no-store" })
          .then(function (response) { return response.json(); })
          .then(function (data) {
            next = data.next;
            data.lines.forEach(function (line) {
              var item = document.createElement("li");
              item.className = line.source + " " + line.level;
              item.innerHTML = '<span class="time"></span><span class="source"></span><span class="message"></span>';
              item.querySelector(".time").textContent = line.time;
              item.querySelector(".source").textContent = line.source;
              item.querySelector(".message").textContent = line.message;
              if (line.context) {
                var context = document.createElement("span");
                context.className = "context";
                Object.keys(line.context).forEach(function (key) {
                  var value = String(line.context[key]);
                  var part = document.createElement(value.indexOf("https://") === 0 ? "a" : "span");
                  part.textContent = key + ": " + value + "  ";
                  if (part.tagName === "A") { part.href = value; part.target = "_blank"; }
                  context.appendChild(part);
                });
                item.appendChild(context);
              }
              list.appendChild(item);
              item.scrollIntoView({ block: "end" });
            });
          })
          .catch(function () {})
          .finally(function () { setTimeout(poll, 1000); });
      }
      poll();
    })();
    </script>
    HTML;

/**
 * The product page: the reveal button, and copying the widget's console reports into the log.
 */
const REVEAL_SCRIPT = <<<'HTML'
    <script>
    (function () {
      function report(level, message) {
        fetch("/client-log", { method: "POST", headers: { "Content-Type": "application/json" }, body: JSON.stringify({ level: level, message: message }) });
      }

      // The session keeps the cart it was created with, so a new quantity needs a new session.
      document.getElementById("quantity").addEventListener("change", function (event) {
        document.cookie = "live_shop_quantity=" + event.target.value + "; path=/; secure; samesite=lax";
        report("info", "Quantity changed to " + event.target.value + ": reloading Express Checkout with a new session.");
        window.ExpressCheckoutWidget.reload("express-checkout-container");
      });

      var reveal = document.getElementById("reveal");
      reveal.addEventListener("click", function () {
        report("info", "Express Checkout shown on the product page.");
        document.getElementById("express-checkout").hidden = false;
        reveal.disabled = true;
      });

      // The widget script reports a failure or a cancelled wallet on the console.
      ["error", "info"].forEach(function (level) {
        var original = console[level].bind(console);
        console[level] = function () {
          original.apply(null, arguments);
          var text = Array.prototype.map.call(arguments, function (part) {
            return part instanceof Error ? part.message : (typeof part === "object" ? JSON.stringify(part) : String(part));
          }).join(" ");
          if (text.indexOf("Express Checkout") === 0) {
            report(level, text);
          }
        };
      });
    })();
    </script>
    HTML;

/**
 * The one product this shop sells, in the quantity chosen on the page. It is shipped, so the wallet
 * asks the shop for delivery options.
 */
function liveShopProduct(): LineItem
{
    $quantity = max(1, min(3, (int) ($_COOKIE[LIVE_SHOP_QUANTITY_COOKIE] ?? 1)));

    $item = new LineItem();
    $item->uniqueId = 'trail-shoes';
    $item->sku = 'TRAIL-SHOES-42';
    $item->name = 'Trail running shoes';
    $item->quantity = (float) $quantity;
    $item->amountIncludingTax = 119.90 * $quantity;
    $item->unitPriceIncludingTax = 119.90;
    $item->type = LineItem::TYPE_PRODUCT;
    $item->shippingRequired = true;
    $item->addTax(new Tax('VAT', 19.0));

    return $item;
}

// ---------------------------------------------------------------------------
// Wiring: in a shop plugin, container configuration
// ---------------------------------------------------------------------------

// Set by run.sh, which empties it on every start.
$runDirectory = getenv('PLUGINCORE_DEMO_LIVE_SHOP_RUN_DIR') ?: sys_get_temp_dir() . '/plugincore-live-shop';
@mkdir($runDirectory, 0700, true);

$log = new LiveShopLog($runDirectory . '/log.jsonl');

$publicUrl = rtrim((string) getenv('PLUGINCORE_DEMO_PUBLIC_URL'), '/');

if ($publicUrl === '') {
    respond(500, "PLUGINCORE_DEMO_PUBLIC_URL is not set. Start the live shop with run.sh.\n", ['Content-Type' => 'text/plain']);
}

$spaceId = (int) getenv('PLUGINCORE_DEMO_SPACE_ID');
$settings = new Settings(new class () extends EnvSettingsProvider {
    // Showing the widget is the whole point of this shop, whatever PLUGINCORE_DEMO_EXPRESS_CHECKOUT says.
    public function isExpressCheckoutEnabled(): ?bool
    {
        return true;
    }
});
$portalUrl = $settings->getBaseUrl();
$logger = new PluginCoreLogBridge($log);
$persistence = new ExampleSessionPersistenceAdapter($runDirectory . '/sessions.json');
$shippingRates = new ExampleShippingOptionsProvider();

$service = new ExpressCheckoutService(
    new ExpressCheckoutGateway(new SdkProvider($settings), $logger),
    new ReconciliationService($logger),
    $persistence,
    // Rebuilds the order from this shop's cart, and prices the chosen delivery with the same rates
    // the shipping callback quoted from.
    new ExamplePlatformOrderProvisioner($shippingRates, [liveShopProduct()], $publicUrl),
    $logger,
);
$shippingCallbackHandler = new ShippingCallbackHandler($service, $shippingRates, $logger);
$renderService = new ExpressCheckoutRenderService($settings, $logger);

// ---------------------------------------------------------------------------
// Routing
// ---------------------------------------------------------------------------

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

match (true) {
    $path === '/' && $method === 'GET' => showProductPage($renderService, $publicUrl, $spaceId),
    $path === '/session' && $method === 'POST' => createSession($service, $renderService, $log, $publicUrl, $spaceId, $portalUrl),
    $path === '/shipping' && $method === 'POST' => answerShippingCallback($shippingCallbackHandler, $log),
    $path === '/return' && $method === 'GET' => completeApproval($service, $log),
    preg_match('#^/checkout/order/([A-Za-z0-9_-]+)/(success|failure)$#', $path, $order) === 1
        => showOrderPage($order[1], $order[2] === 'success', $runDirectory, $spaceId, $portalUrl),
    $path === '/log' && $method === 'GET' => respond(200, (string) json_encode($log->readFrom((int) ($_GET['from'] ?? 0))), ['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']),
    $path === '/client-log' && $method === 'POST' => recordClientEvent($log),
    default => respond(404, "Not found\n", ['Content-Type' => 'text/plain']),
};

// ---------------------------------------------------------------------------
// Action 1 — GET /
// ---------------------------------------------------------------------------

function showProductPage(ExpressCheckoutRenderService $renderService, string $publicUrl, int $spaceId): never
{
    $requestedHost = $_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? '';
    $publicHost = (string) parse_url($publicUrl, PHP_URL_HOST);

    // Opened on localhost, the session endpoint below would be cross-origin and the Portal's
    // redirect would leave this browser's cookies behind.
    if (strcasecmp((string) preg_replace('/:\d+$/', '', $requestedHost), $publicHost) !== 0) {
        $link = htmlspecialchars($publicUrl . '/');
        respond(200, page('Open the public URL', "<h1>Open the shop at its public URL</h1><p>This page was opened at <code>" . htmlspecialchars($requestedHost) . "</code>. Open <a href=\"{$link}\">{$link}</a> instead: the Wallee Portal sends the customer back there.</p>"));
    }

    $formKey = bin2hex(random_bytes(16));
    setcookie(LIVE_SHOP_FORM_KEY_COOKIE, $formKey, ['path' => '/', 'secure' => true, 'httponly' => true, 'samesite' => 'Lax']);
    // Every visit starts at one pair, matching the selector below.
    setcookie(LIVE_SHOP_QUANTITY_COOKIE, '1', ['path' => '/', 'secure' => true, 'samesite' => 'Lax']);
    unset($_COOKIE[LIVE_SHOP_QUANTITY_COOKIE]);

    $product = liveShopProduct();
    $price = number_format($product->unitPriceIncludingTax, 2);
    $name = htmlspecialchars((string) $product->name);

    // The real widget markup, unchanged. Its script creates the session only once the container is
    // visible, so keeping it hidden until the button is pressed is all the "showing up" there is.
    $widget = $renderService->renderHtml(
        new Url($publicUrl . '/session?form_key=' . $formKey),
        new ExpressCheckoutRenderOptions(maxColumns: 1),
    );

    $content = <<<HTML
        <section class="product">
          <div class="picture" aria-hidden="true">👟</div>
          <div>
            <h1>{$name}</h1>
            <p class="price">EUR {$price}</p>
            <p class="note">VAT included, plus delivery: Germany from EUR 4.99; Austria, Switzerland and France from EUR 9.99; nowhere else. Space {$spaceId}, test environment: nothing is charged.</p>
            <label>Quantity
              <select id="quantity"><option>1</option><option>2</option><option>3</option></select>
            </label>
            <button type="button" class="primary" disabled>Add to cart</button>
            <button type="button" id="reveal">Show Express Checkout</button>
            <div id="express-checkout" hidden>
              <h2>Express Checkout</h2>
              {$widget}
            </div>
          </div>
        </section>
        HTML;

    respond(200, page('Live shop', $content, REVEAL_SCRIPT));
}

// ---------------------------------------------------------------------------
// Action 2 — POST /session?form_key=...
// ---------------------------------------------------------------------------

function createSession(
    ExpressCheckoutService $service,
    ExpressCheckoutRenderService $renderService,
    LiveShopLog $log,
    string $publicUrl,
    int $spaceId,
    string $portalUrl,
): never {
    $expected = $_COOKIE[LIVE_SHOP_FORM_KEY_COOKIE] ?? '';
    $given = $_GET['form_key'] ?? '';

    if ($expected === '' || !is_string($given) || !hash_equals($expected, $given)) {
        $log->write(LiveShopLog::SOURCE_SHOP, 'Session request refused: the form key does not match this browser.', level: 'warning');
        respond(403);
    }

    $log->write(LiveShopLog::SOURCE_BROWSER, 'The widget became visible and asks the shop for a session.');

    $product = liveShopProduct();
    $context = new ExpressCheckoutContext();
    $context->spaceId = $spaceId;
    $context->currencyCode = new CurrencyCode('EUR');
    $context->authorizationEnvironment = AuthorizationEnvironment::TEST;
    // The shop's own routes, without any session identifier: PluginCore appends it.
    $context->merchantRedirectBaseUrl = new Url($publicUrl . '/return');
    $context->shippingCallbackBaseUrl = new Url($publicUrl . '/shipping');
    // No shipping line: the customer has not chosen an address yet, and the Portal adds one for
    // the option they choose.
    $context->lineItems = new LineItemCollection($product);

    $log->write(LiveShopLog::SOURCE_SHOP, sprintf(
        'Cart: %d × %s, EUR %s. Asking PluginCore for a session.',
        $product->quantity,
        $product->name,
        number_format($product->amountIncludingTax, 2),
    ));

    try {
        $creation = $service->createSession($context);
    } catch (ExpressCheckoutException $e) {
        $log->write(LiveShopLog::SOURCE_SHOP, 'No session: ' . $e->getMessage() . ' The widget hides itself; standard checkout stays.', level: 'error');
        respond(503);
    }

    moveEchoedOutputToLog($log);
    $log->write(LiveShopLog::SOURCE_SHOP, "Session {$creation->sessionId} created. Only its token goes back to the browser.", [
        'session' => portalLink($portalUrl, $spaceId, 'express-checkout-session', $creation->sessionId),
    ]);

    respond(200, $renderService->renderSessionResponse($creation->sessionToken), ['Content-Type' => 'application/json']);
}

// ---------------------------------------------------------------------------
// The shipping callback — POST /shipping?sessionUuid=...
// ---------------------------------------------------------------------------

/**
 * Answers the Portal's request for delivery options, every time the customer picks an address.
 *
 * The status split is the one shipping_callback_controller.php explains. A shop plugin also
 * throttles this route per caller before anything else; this local shop leaves that out.
 */
function answerShippingCallback(ShippingCallbackHandler $handler, LiveShopLog $log): never
{
    $rawBody = (string) file_get_contents('php://input');
    $body = json_decode($rawBody, true);
    $body = is_array($body) ? $body : [];

    $where = implode(' ', array_filter([
        $body[ShippingCallbackHandler::FIELD_POSTAL_CODE] ?? null,
        $body[ShippingCallbackHandler::FIELD_CITY] ?? null,
        $body[ShippingCallbackHandler::FIELD_COUNTRY_CODE] ?? null,
    ], static fn ($part): bool => is_string($part) && $part !== ''));
    $log->write(LiveShopLog::SOURCE_PORTAL, 'The customer chose an address in the wallet: ' . ($where === '' ? '(none given)' : $where) . '. Which delivery options are there?');

    try {
        $sessionUuid = SessionUuid::fromString(is_string($_GET[ExpressCheckoutService::SESSION_UUID_PARAMETER] ?? null) ? $_GET[ExpressCheckoutService::SESSION_UUID_PARAMETER] : '');
    } catch (\InvalidArgumentException) {
        $log->write(LiveShopLog::SOURCE_SHOP, 'Refused: the URL carries no valid session UUID (400).', level: 'warning');
        respond(400, '{}', ['Content-Type' => 'application/json']);
    }

    $headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];

    try {
        $answer = $handler->handle($sessionUuid, Request::create($headers, $body, $rawBody));
    } catch (SessionNotFoundException) {
        $log->write(LiveShopLog::SOURCE_SHOP, 'Refused: this shop never issued that session UUID (404).', level: 'warning');
        respond(404, '{}', ['Content-Type' => 'application/json']);
    } catch (InvalidShippingCallbackException $e) {
        $log->write(LiveShopLog::SOURCE_SHOP, 'Refused: ' . $e->getMessage() . ' (400)', level: 'warning');
        respond(400, '{}', ['Content-Type' => 'application/json']);
    } catch (ExpressCheckoutException $e) {
        $log->write(LiveShopLog::SOURCE_SHOP, 'The shop could not answer: ' . $e->getMessage() . ' (500)', level: 'error');
        respond(500, '{}', ['Content-Type' => 'application/json']);
    }

    moveEchoedOutputToLog($log);
    $log->write(LiveShopLog::SOURCE_SHOP, describeShippingAnswer($answer));

    // HTTP 200 for options and for a decline alike: a decline is an answer the wallet shows.
    respond(200, $answer, ['Content-Type' => 'application/json']);
}

function describeShippingAnswer(string $answer): string
{
    $decoded = json_decode($answer, true);

    if (!is_array($decoded)) {
        return 'Answered.';
    }

    if (is_array($decoded['error'] ?? null)) {
        return sprintf('Declined, shown in the wallet: "%s" (%s).', $decoded['error']['message'] ?? '', $decoded['error']['error'] ?? '');
    }

    $offered = array_map(
        static fn (array $option): string => sprintf('%s EUR %s', $option['label'] ?? $option['id'] ?? '?', number_format((float) ($option['amountIncludingTax'] ?? 0), 2)),
        array_filter($decoded['shippingOptions'] ?? [], 'is_array'),
    );

    return 'Offered: ' . implode(', ', $offered) . '.';
}

// ---------------------------------------------------------------------------
// Action 3 — GET /return?sessionUuid=...
// ---------------------------------------------------------------------------

/**
 * Completes the purchase once the customer approved in the wallet.
 *
 * processApproval() is the whole of it: resolve the UUID, read the session, provision the order,
 * reconcile, process, link the transaction. A shop plugin also checks first whether this UUID
 * already produced an order, because a refreshed page is otherwise a second charge.
 */
function completeApproval(ExpressCheckoutService $service, LiveShopLog $log): never
{
    $log->write(LiveShopLog::SOURCE_PORTAL, 'The customer approved in the wallet and is sent back to the shop.');

    try {
        $sessionUuid = SessionUuid::fromString(is_string($_GET[ExpressCheckoutService::SESSION_UUID_PARAMETER] ?? null) ? $_GET[ExpressCheckoutService::SESSION_UUID_PARAMETER] : '');
    } catch (\InvalidArgumentException) {
        $log->write(LiveShopLog::SOURCE_SHOP, 'Refused: the URL carries no valid session UUID.', level: 'warning');
        redirect($log, '/?error=invalid-session');
    }

    $log->write(LiveShopLog::SOURCE_SHOP, 'Handing the approval to PluginCore: read, provision, reconcile, process, link.');

    try {
        $result = $service->processApproval($sessionUuid);
    } catch (SessionNotFoundException) {
        $log->write(LiveShopLog::SOURCE_SHOP, 'Refused: this shop never issued that session UUID.', level: 'warning');
        redirect($log, '/?error=unknown-session');
    } catch (ReconciliationFailedException $e) {
        moveEchoedOutputToLog($log);
        $log->write(LiveShopLog::SOURCE_SHOP, "Reconciliation failed on \"{$e->check}\": nothing was charged. " . $e->getMessage(), level: 'error');
        redirect($log, '/?error=' . urlencode($e->check));
    } catch (ExpressCheckoutException $e) {
        moveEchoedOutputToLog($log);
        $log->write(LiveShopLog::SOURCE_SHOP, 'Checkout failed: ' . $e->getMessage() . ' If it failed once processing had started, the customer may have been charged: a shop plugin leaves the order pending and lets the transaction webhook decide.', level: 'error');
        redirect($log, '/?error=checkout-failed');
    }

    moveEchoedOutputToLog($log);

    // Unchanged: it may be a 3-D Secure challenge rather than the success page.
    redirect($log, $result->redirectUrl->value);
}

// ---------------------------------------------------------------------------
// The order's result pages
// ---------------------------------------------------------------------------

function showOrderPage(string $reference, bool $success, string $runDirectory, int $spaceId, string $portalUrl): never
{
    // The example provisioner's reference is "EC-" and the session ID.
    $sessionId = (int) preg_replace('/^EC-/', '', $reference);
    $transactionId = null;
    $stored = is_file($runDirectory . '/sessions.json') ? json_decode((string) file_get_contents($runDirectory . '/sessions.json'), true) : [];

    foreach (is_array($stored) ? $stored : [] as $row) {
        if (($row['sessionId'] ?? null) === $sessionId) {
            $transactionId = $row['transactionId'] ?? null;
        }
    }

    $reference = htmlspecialchars($reference);
    $heading = $success ? 'Thank you for your order' : 'The payment did not go through';
    $sessionLink = htmlspecialchars(portalLink($portalUrl, $spaceId, 'express-checkout-session', $sessionId));
    $transactionRow = $transactionId === null
        ? '<tr><td>Transaction</td><td>not linked yet</td></tr>'
        : sprintf('<tr><td>Transaction</td><td><a href="%s" target="_blank">%d</a></td></tr>', htmlspecialchars(portalLink($portalUrl, $spaceId, 'transaction', (int) $transactionId)), (int) $transactionId);

    $content = <<<HTML
        <h1>{$heading}</h1>
        <table class="order">
          <tr><td>Order</td><td>{$reference}</td></tr>
          <tr><td>Express Checkout session</td><td><a href="{$sessionLink}" target="_blank">{$sessionId}</a></td></tr>
          {$transactionRow}
        </table>
        <p class="note">What the transaction finally does arrives as a webhook, which this shop does not receive.</p>
        <p><a href="/">Back to the shop</a></p>
        HTML;

    respond(200, page($heading, $content));
}

function portalLink(string $portalUrl, int $spaceId, string $entity, int $id): string
{
    return sprintf('%s/s/%d/payment/%s/view/%d', $portalUrl, $spaceId, $entity, $id);
}

// ---------------------------------------------------------------------------
// The log
// ---------------------------------------------------------------------------

/**
 * Records what the page's script saw: the widget shown, a widget that hid itself, a cancelled wallet.
 */
function recordClientEvent(LiveShopLog $log): never
{
    $event = json_decode((string) file_get_contents('php://input'), true);
    $message = is_array($event) && is_string($event['message'] ?? null) ? $event['message'] : '';
    $level = is_array($event) && ($event['level'] ?? '') === 'error' ? 'error' : 'info';

    if ($message !== '') {
        $log->write(LiveShopLog::SOURCE_BROWSER, mb_substr($message, 0, 500), level: $level);
    }

    respond(204);
}

/**
 * Logs what the shared example adapters echoed so far, in the order it happened.
 */
function moveEchoedOutputToLog(LiveShopLog $log): void
{
    $echoed = trim((string) ob_get_contents());
    ob_clean();

    if ($echoed === '') {
        return;
    }

    foreach (explode("\n", $echoed) as $line) {
        $log->write(LiveShopLog::SOURCE_SHOP, (string) preg_replace('/^\[[A-Z]+\]\s*/', '', $line));
    }
}

// ---------------------------------------------------------------------------
// Responses
// ---------------------------------------------------------------------------

function redirect(LiveShopLog $log, string $location): never
{
    $log->write(LiveShopLog::SOURCE_SHOP, 'Redirecting the browser to ' . $location);
    respond(302, '', ['Location' => $location]);
}

/**
 * @param array<string, string> $headers
 */
function respond(int $status, string $body = '', array $headers = []): never
{
    global $log;

    // Anything the shared helpers echoed belongs to the log, not to the response.
    if ($log instanceof LiveShopLog) {
        moveEchoedOutputToLog($log);
    }

    ob_end_clean();
    http_response_code($status);

    foreach ($headers + ['Content-Type' => 'text/html; charset=utf-8'] as $name => $value) {
        header($name . ': ' . $value);
    }

    echo $body;
    exit;
}

/**
 * A page of the shop: its content on the left, the log on the right.
 */
function page(string $title, string $content, string $script = ''): string
{
    $title = htmlspecialchars($title);
    $error = is_string($_GET['error'] ?? null)
        ? '<p class="error">The checkout stopped: ' . htmlspecialchars($_GET['error']) . '. See the log for why.</p>'
        : '';
    $logScript = LOG_SCRIPT;

    return <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <title>{$title}</title>
        <style>
          body { margin: 0; font-family: system-ui, sans-serif; color: #1d1d1f; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); min-height: 100vh; }
          main { padding: 2.5rem; }
          aside { background: #111; color: #ddd; padding: 1.5rem; font: 13px/1.5 ui-monospace, monospace; overflow-y: auto; max-height: 100vh; box-sizing: border-box; position: sticky; top: 0; }
          aside h2 { font: 600 14px system-ui, sans-serif; color: #fff; margin-top: 0; }
          .product { display: grid; grid-template-columns: 8rem 1fr; gap: 1.5rem; }
          .picture { font-size: 6rem; text-align: center; }
          .price { font-size: 1.4rem; font-weight: 600; }
          .note { color: #666; font-size: .9rem; }
          .error { background: #fde8e8; color: #8a1c1c; padding: .7rem 1rem; }
          table.order td { padding: .4rem 1.5rem .4rem 0; }
          button { padding: .7rem 1.2rem; margin: .5rem .5rem 0 0; font-size: 1rem; cursor: pointer; }
          button.primary { background: #1d1d1f; color: #fff; border: 0; }
          button:disabled { opacity: .4; cursor: default; }
          #express-checkout { margin-top: 1.5rem; }
          #log { list-style: none; padding: 0; margin: 0; }
          #log li { padding: .2rem 0; border-bottom: 1px solid #222; word-break: break-word; }
          #log .time { color: #777; margin-right: .5rem; }
          #log .source { display: inline-block; min-width: 6.5rem; font-weight: 600; }
          #log .browser .source { color: #7cc4ff; }
          #log .shop .source { color: #9be28f; }
          #log .PluginCore .source { color: #ffd479; }
          #log .Portal .source { color: #ff9f8f; }
          #log .error, #log .warning { color: #ff8080; }
          #log .context { color: #888; display: block; padding-left: 7rem; }
          #log a { color: #7cc4ff; }
        </style>
        </head>
        <body>
        <main>{$error}{$content}</main>
        <aside><h2>What is happening</h2><ol id="log"></ol></aside>
        {$logScript}
        {$script}
        </body>
        </html>
        HTML;
}
