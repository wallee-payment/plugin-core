<?php

namespace Wallee\PluginCore\Examples\Common;

use Wallee\PluginCore\Settings\DefaultSettingsProvider;
use Wallee\PluginCore\Settings\IntegrationMode;

// 📖 Concept documentation: See docs/examples/Common/README.md

class EnvSettingsProvider extends DefaultSettingsProvider
{
    // We ONLY implement the required credentials
    public function getSpaceId(): ?int
    {
        $val = getenv('PLUGINCORE_DEMO_SPACE_ID');
        return $val ? (int)$val : null;
    }

    public function getUserId(): ?int
    {
        $val = getenv('PLUGINCORE_DEMO_USER_ID');
        return $val ? (int)$val : null;
    }

    public function getApiKey(): ?string
    {
        $val = getenv('PLUGINCORE_DEMO_API_SECRET');
        return $val ?: null;
    }

    // We override ONLY what we want to change for the Demo

    public function getIntegrationMode(): IntegrationMode
    {
        $mode = getenv('PLUGINCORE_DEMO_INTEGRATION_MODE');

        return match ($mode) {
            'iframe' => IntegrationMode::IFRAME,
            'lightbox' => IntegrationMode::LIGHTBOX,
            default => IntegrationMode::PAYMENT_PAGE,
        };
    }

    public function isExpressCheckoutEnabled(): ?bool
    {
        // Opt in for the demo with PLUGINCORE_DEMO_EXPRESS_CHECKOUT=1; anything else leaves the default (off).
        return getenv('PLUGINCORE_DEMO_EXPRESS_CHECKOUT') === '1' ? true : null;
    }
}
