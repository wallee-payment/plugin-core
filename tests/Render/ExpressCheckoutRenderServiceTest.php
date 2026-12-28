<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Render;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\ExpressCheckout\SessionCreation;
use Wallee\PluginCore\ExpressCheckout\SessionToken;
use Wallee\PluginCore\ExpressCheckout\SessionUuid;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Render\ExpressCheckoutRenderOptions;
use Wallee\PluginCore\Render\ExpressCheckoutRenderService;
use Wallee\PluginCore\Render\ExpressCheckoutWidgetData;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Settings\SettingsProviderInterface;
use Wallee\PluginCore\SharedKernel\Url;

/**
 * The render service is the last PluginCore code before the browser, so these tests pin what
 * leaves it: nothing when the feature is off, and when it is on, markup that requests the session
 * once the widget is visible and carries the nonce and the layout — and no session value.
 */
class ExpressCheckoutRenderServiceTest extends TestCase
{
    private const PRODUCTION_SCRIPT = 'https://app-wallee.com/assets/payment/express-checkout-handler.js';
    private const ENDPOINT = 'https://shop.example.com/express-checkout/session?form_key=k3y';

    private MockObject|LoggerInterface $logger;

    protected function setUp(): void
    {
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function createService(bool $enabled, ?string $baseUrl = null): ExpressCheckoutRenderService
    {
        $provider = $this->createMock(SettingsProviderInterface::class);
        $provider->method('isExpressCheckoutEnabled')->willReturn($enabled);
        $provider->method('getBaseUrl')->willReturn($baseUrl);

        return new ExpressCheckoutRenderService(new Settings($provider), $this->logger);
    }

    private static function endpoint(): Url
    {
        return new Url(self::ENDPOINT);
    }

    // -- Disabled -----------------------------------------------------------------------------

    public function testIsEnabledFollowsTheSetting(): void
    {
        $this->assertFalse($this->createService(false)->isEnabled());
        $this->assertTrue($this->createService(true)->isEnabled());
    }

    public function testRendersNothingWhenExpressCheckoutIsDisabled(): void
    {
        $service = $this->createService(false);
        $options = new ExpressCheckoutRenderOptions(maxColumns: 3, nonce: 'n0nce');

        $this->assertSame('', $service->renderHtml(self::endpoint()));
        $this->assertSame('', $service->renderJs(self::endpoint()));
        $this->assertSame('', $service->renderHtml(self::endpoint(), $options));
        $this->assertSame('', $service->renderJs(self::endpoint(), $options));
        $this->assertNull($service->getMetadata(self::endpoint()));
        $this->assertNull($service->getMetadata(self::endpoint(), $options));
    }

    /**
     * A merchant asking "why is there no wallet button?" finds the answer in the debug log.
     */
    public function testEachSuppressedOutputIsLoggedAtDebugLevel(): void
    {
        $this->logger->expects($this->exactly(3))
            ->method('debug')
            ->with($this->stringContains('the feature is disabled'));

        $service = $this->createService(false);
        $service->renderHtml(self::endpoint());
        $service->renderJs(self::endpoint());
        $service->getMetadata(self::endpoint());
    }

    public function testNothingIsLoggedWhenTheWidgetIsRendered(): void
    {
        $this->logger->expects($this->never())->method('debug');

        $this->createService(true)->renderHtml(self::endpoint());
    }

    // -- Markup -------------------------------------------------------------------------------

    public function testRenderHtmlEmitsTheContainerFollowedByTheScripts(): void
    {
        $service = $this->createService(true);

        $html = $service->renderHtml(self::endpoint());

        $this->assertStringStartsWith('<div id="express-checkout-container"></div>' . "\n", $html);
        $this->assertStringEndsWith($service->renderJs(self::endpoint()), $html);
    }

    public function testRenderJsLoadsTheHandlerFromTheProductionPortalByDefault(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('<script src="' . self::PRODUCTION_SCRIPT . '"></script>', $js);
    }

    /**
     * Rendering creates nothing: the session is requested only once the container comes near the
     * viewport, and only once.
     */
    public function testTheSessionIsRequestedWhenTheContainerScrollsIntoView(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('new IntersectionObserver(', $js);
        $this->assertStringContainsString('observer.observe(container);', $js);
        $this->assertStringContainsString('if (entries[i].isIntersecting) {', $js);
        $this->assertStringContainsString('observer.disconnect();', $js);
        $this->assertStringContainsString('{ rootMargin: "' . ExpressCheckoutRenderService::PRELOAD_MARGIN . ' 0px" }', $js);
        $this->assertStringContainsString('if (started) {', $js);
    }

    public function testABrowserWithoutIntersectionObserverRequestsTheSessionAtOnce(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString("if (!(\"IntersectionObserver\" in window)) {\n            start();", $js);
    }

    public function testTheSessionIsRequestedFromTheShopsEndpointWithItsCookies(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('fetch("' . self::ENDPOINT . '", {', $js);
        $this->assertStringContainsString('method: "POST",', $js);
        $this->assertStringContainsString('credentials: "same-origin",', $js);
    }

    public function testTheHandlerIsBootedWithTheTokenTheEndpointReturned(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('var containerId = "express-checkout-container";', $js);
        $this->assertStringContainsString('window.ExpressCheckoutHandler.load(containerId, data.sessionToken, {', $js);
        $this->assertStringContainsString('onError: hide,', $js);
    }

    public function testWidgetFailureHidesTheContainerAndLogsToTheConsole(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('container.style.display = "none";', $js);
        $this->assertStringContainsString('console.error("Express Checkout widget unavailable", error);', $js);
        $this->assertStringContainsString('if (!window.ExpressCheckoutHandler)', $js);
        $this->assertStringNotContainsString('alert(', $js);
    }

    /**
     * A missing container means the shop plugin placed the script without its element. Nothing can
     * be hidden, but the console says why there is no widget, and no session is requested.
     */
    public function testAMissingContainerIsReportedToTheConsoleBeforeAnySessionIsRequested(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $missing = strpos($js, 'console.error("Express Checkout widget unavailable", "no element with ID " + containerId);');
        $this->assertNotFalse($missing);
        $this->assertLessThan(strpos($js, 'fetch('), $missing);
    }

    /**
     * A failed or empty session endpoint is a widget failure like any other: hidden, logged, and
     * standard checkout stays.
     */
    public function testAFailedSessionRequestHidesTheContainer(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('throw new Error("session endpoint answered " + response.status);', $js);
        $this->assertStringContainsString('throw new Error("session endpoint returned no session token");', $js);
        $this->assertStringContainsString("}).catch(function (error) {\n                if (current === attempt) {\n                    hide(error);", $js);
    }

    /**
     * A session keeps the cart it was created with, so a shop plugin whose cart changes on the page
     * asks for a new one. The function is registered per container on one shared object, so two
     * widgets on a page reload separately.
     */
    public function testTheShopPluginCanReloadTheWidgetWithANewSession(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('var widgets = window.ExpressCheckoutWidget = window.ExpressCheckoutWidget || {', $js);
        $this->assertStringContainsString('reload: function (id) {', $js);
        $this->assertStringContainsString('widgets.reloaders[containerId] = function () {', $js);
        $this->assertStringContainsString("started = false;\n            container.innerHTML = \"\";\n            container.style.display = \"\";\n            start();", $js);
    }

    /**
     * Before the widget has scrolled into view no session exists, and the first one will be built
     * from the cart as it is then, so a reload has nothing to replace.
     */
    public function testAReloadBeforeTheFirstSessionRequestDoesNothing(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $reloader = substr($js, (int) strpos($js, 'widgets.reloaders[containerId] = function () {'));
        $this->assertStringStartsWith("widgets.reloaders[containerId] = function () {\n            if (!started) {\n                return;\n            }", $reloader);
    }

    /**
     * After a reload, an answer to the earlier request may still arrive. It must not load its
     * token, the old cart's, or hide the new widget when it failed.
     */
    public function testAnAnswerToARequestMadeBeforeAReloadIsIgnored(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('var current = ++attempt;', $js);
        $this->assertStringContainsString("if (current !== attempt) {\n                    return;\n                }", $js);
        $this->assertLessThan(
            strpos($js, 'window.ExpressCheckoutHandler.load('),
            strpos($js, 'if (current !== attempt) {'),
        );
    }

    /**
     * A reload for a container that has no widget is the shop plugin's mistake; the console says so.
     */
    public function testAReloadForAnUnknownContainerIsReportedToTheConsole(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('console.error("Express Checkout widget unavailable", "no widget rendered in " + id);', $js);
    }

    /**
     * Without an onCancel the handler shows its own inline message. A cancellation is the
     * customer's choice, so it is logged and the buttons stay for another try.
     */
    public function testACancellationIsLoggedQuietlyAndKeepsTheButtons(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringContainsString('onCancel: function (cancellation) {', $js);
        $this->assertStringContainsString('console.info("Express Checkout cancelled", cancellation);', $js);
        $this->assertStringNotContainsString('onCancel: hide', $js);
    }

    public function testRenderJsOmitsTheNonceAttributeWhenNoneIsGiven(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringNotContainsString('nonce', $js);
    }

    public function testRenderJsAppliesTheNonceToBothScriptTags(): void
    {
        $options = new ExpressCheckoutRenderOptions(nonce: 'r4nd0m');

        $js = $this->createService(true)->renderJs(self::endpoint(), $options);

        $this->assertSame(2, substr_count($js, '<script'));
        $this->assertSame(2, substr_count($js, ' nonce="r4nd0m"'));
        $this->assertStringContainsString('<script src="' . self::PRODUCTION_SCRIPT . '" nonce="r4nd0m"></script>', $js);
        $this->assertStringContainsString("\n<script nonce=\"r4nd0m\">", $js);
    }

    public function testNonceIsHtmlEscaped(): void
    {
        $options = new ExpressCheckoutRenderOptions(nonce: 'a"b<c>');

        $js = $this->createService(true)->renderJs(self::endpoint(), $options);

        $this->assertStringContainsString('nonce="a&quot;b&lt;c&gt;"', $js);
        $this->assertStringNotContainsString('nonce="a"b', $js);
    }

    // -- Layout -------------------------------------------------------------------------------

    public function testLayoutBoundsAreOmittedWhenLeftToTheHandler(): void
    {
        $js = $this->createService(true)->renderJs(self::endpoint());

        $this->assertStringNotContainsString('maxColumns', $js);
        $this->assertStringNotContainsString('maxRows', $js);
    }

    public function testLayoutBoundsAreRenderedWhenGiven(): void
    {
        $options = new ExpressCheckoutRenderOptions(maxColumns: 3, maxRows: 2);

        $js = $this->createService(true)->renderJs(self::endpoint(), $options);

        $this->assertStringContainsString("maxColumns: 3,\n", $js);
        $this->assertStringContainsString("maxRows: 2,\n", $js);
    }

    public function testCustomContainerIdIsUsedInBothTheMarkupAndTheScript(): void
    {
        $options = new ExpressCheckoutRenderOptions(containerId: 'wallet-buttons');

        $html = $this->createService(true)->renderHtml(self::endpoint(), $options);

        $this->assertStringContainsString('<div id="wallet-buttons"></div>', $html);
        $this->assertStringContainsString('var containerId = "wallet-buttons";', $html);
        $this->assertStringNotContainsString('express-checkout-container', $html);
    }

    // -- Script host --------------------------------------------------------------------------

    public function testScriptFollowsTheConfiguredStagingHost(): void
    {
        $service = $this->createService(true, 'https://staging-wallee.com/api/v2.0');

        $js = $service->renderJs(self::endpoint());
        $data = $service->getMetadata(self::endpoint());

        $expected = 'https://staging-wallee.com' . ExpressCheckoutRenderService::SCRIPT_PATH;
        $this->assertStringContainsString('<script src="' . $expected . '"', $js);
        $this->assertStringNotContainsString('app-wallee.com', $js);
        $this->assertStringNotContainsString('/api/v2.0', $js);
        $this->assertInstanceOf(ExpressCheckoutWidgetData::class, $data);
        $this->assertSame($expected, (string) $data->scriptUrl);
    }

    // -- Escaping -----------------------------------------------------------------------------

    /**
     * The endpoint is the shop's own URL, but it is still written into an inline script, so a
     * value that would close the literal or the element is escaped rather than trusted.
     */
    public function testTheEndpointCannotBreakOutOfTheScript(): void
    {
        $hostile = new Url('https://shop.example.com/session?x=");alert(1);("</script><script>alert(2)</script>');

        $js = $this->createService(true)->renderJs($hostile);

        $this->assertStringNotContainsString('</script><script>alert', $js);
        $this->assertStringNotContainsString('");alert(1)', $js);
        $this->assertSame(2, substr_count($js, '<script'), 'the endpoint must not open a third script element');
        $this->assertSame(2, substr_count($js, '</script>'), 'the endpoint must not close the inline script early');
    }

    // -- Session endpoint response ------------------------------------------------------------

    public function testTheSessionResponseCarriesTheTokenAndNothingElse(): void
    {
        $body = $this->createService(true)->renderSessionResponse(new SessionToken('tok_9f3b'));

        $this->assertSame('{"sessionToken":"tok_9f3b"}', $body);
    }

    // -- Metadata -----------------------------------------------------------------------------

    public function testGetMetadataCarriesTheScriptUrlTheEndpointAndTheLayout(): void
    {
        $options = new ExpressCheckoutRenderOptions(containerId: 'wallet-buttons', maxColumns: 4, maxRows: 1, nonce: 'n');

        $data = $this->createService(true)->getMetadata(self::endpoint(), $options);

        $this->assertInstanceOf(ExpressCheckoutWidgetData::class, $data);
        $this->assertSame(self::PRODUCTION_SCRIPT, (string) $data->scriptUrl);
        $this->assertSame(self::ENDPOINT, (string) $data->sessionEndpointUrl);
        $this->assertSame('wallet-buttons', $data->containerId);
        $this->assertSame(4, $data->maxColumns);
        $this->assertSame(1, $data->maxRows);
    }

    public function testGetMetadataUsesTheDefaultOptionsWhenNoneAreGiven(): void
    {
        $data = $this->createService(true)->getMetadata(self::endpoint());

        $this->assertInstanceOf(ExpressCheckoutWidgetData::class, $data);
        $this->assertSame('express-checkout-container', $data->containerId);
        $this->assertNull($data->maxColumns);
        $this->assertNull($data->maxRows);
    }

    // -- Privacy ------------------------------------------------------------------------------

    /**
     * The page carries no session value at all, because no session exists when it is rendered.
     * The token reaches the browser only through the session response, and only the token does.
     */
    public function testOnlyTheTokenOfACreatedSessionReachesTheBrowser(): void
    {
        $creation = new SessionCreation(884422, SessionUuid::generate(), new SessionToken('tok_9f3b'));
        $service = $this->createService(true);

        $page = $service->renderHtml(self::endpoint(), new ExpressCheckoutRenderOptions(nonce: 'n'))
            . (string) $service->getMetadata(self::endpoint());
        $response = $service->renderSessionResponse($creation->sessionToken);

        $this->assertStringNotContainsString('tok_9f3b', $page);
        $this->assertStringContainsString('tok_9f3b', $response);
        foreach ([$page, $response] as $output) {
            $this->assertStringNotContainsString((string) $creation->sessionUuid, $output);
            $this->assertStringNotContainsString('884422', $output);
        }
    }
}
