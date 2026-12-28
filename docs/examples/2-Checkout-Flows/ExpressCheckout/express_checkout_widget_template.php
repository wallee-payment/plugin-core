<?php

error_reporting(E_ALL & ~E_DEPRECATED);

require_once __DIR__ . '/../../../../vendor/autoload.php';
require_once __DIR__ . '/../../../../src/Log/LoggerInterface.php';
require_once __DIR__ . '/../../Common/SimpleLogger.php';

use Wallee\PluginCore\Examples\Common\SimpleLogger;
use Wallee\PluginCore\Render\ExpressCheckoutRenderOptions;
use Wallee\PluginCore\Render\ExpressCheckoutRenderService;
use Wallee\PluginCore\Settings\DefaultSettingsProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\SharedKernel\Url;

// 📖 Concept documentation: See docs/2-Checkout-Flows/ExpressCheckout/ExpressCheckout.md

/**
 * Where the wallet widget goes on a cart page, and what the page looks like when it is not offered.
 *
 *     php express_checkout_widget_template.php
 *
 * The shop plugin's template is `resources/express_checkout_cart_page.html`: a cart summary, a placeholder
 * where the widget belongs, and the standard checkout button beneath it. This script fills the
 * placeholder twice — once with Express Checkout switched on, once with it switched off — and
 * writes both pages to the system temp directory so they can be opened and compared.
 *
 * No credentials and no API call. Rendering the page creates no session: the markup carries the
 * shop's session endpoint, and the script asks it for a session once the widget scrolls into view.
 * That endpoint is Action 2 in express_checkout_controller.php.
 *
 * The session keeps the cart as it was then. A page on which the cart can change calls
 * `window.ExpressCheckoutWidget.reload(containerId)` after each change, which requests a new
 * session; the template's comment above the placeholder shows the call.
 *
 * The rendered widget will not load wallets from a file:// page, because the endpoint below does
 * not exist; the script hides the container and logs why to the console. The point of opening the
 * output is to see where the markup lands and what the fallback looks like.
 */

/**
 * The settings a shop would read from its configuration. Only the toggle matters to this script.
 */
final class ExampleWidgetSettingsProvider extends DefaultSettingsProvider
{
    public function __construct(
        private readonly bool $expressCheckoutEnabled,
    ) {
    }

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
        return $this->expressCheckoutEnabled;
    }
}

$template = file_get_contents(__DIR__ . '/resources/express_checkout_cart_page.html');
if ($template === false) {
    exit("Shop plugin template not found.\n");
}

// The shop's session endpoint. The rendered script POSTs to it once the widget scrolls into view;
// the page itself carries no session value.
$sessionEndpoint = new Url('https://shop.example/express-checkout/session?form_key=demo');

// Presentation choices. A CSP nonce is passed when the page sends a Content-Security-Policy
// header; both script tags carry it. Leave maxColumns / maxRows null to let the widget decide.
$options = new ExpressCheckoutRenderOptions(
    maxColumns: 3,
    nonce: bin2hex(random_bytes(16)),
);

foreach (['enabled' => true, 'disabled' => false] as $label => $enabled) {
    $renderService = new ExpressCheckoutRenderService(new Settings(new ExampleWidgetSettingsProvider($enabled)), new SimpleLogger());

    // One call, one string. Empty when the feature is off — no container, no scripts, no request
    // to the Wallee Portal — so the template needs no conditional of its own.
    $widgetHtml = $renderService->renderHtml($sessionEndpoint, $options);

    $outputFile = sys_get_temp_dir() . "/express_checkout_simulation_{$label}.html";
    file_put_contents($outputFile, str_replace('{{express_checkout}}', $widgetHtml, $template));

    echo sprintf(
        "Express Checkout %s: %s (%d bytes of widget markup)\n",
        $label,
        $outputFile,
        strlen($widgetHtml),
    );
}

echo "\nWhat was injected with Express Checkout enabled:\n\n";
echo (new ExpressCheckoutRenderService(new Settings(new ExampleWidgetSettingsProvider(true)), new SimpleLogger()))
    ->renderHtml($sessionEndpoint, $options);
echo "\n";
