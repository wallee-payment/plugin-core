<?php

namespace MyPlugin\ExampleCheckCredentialsImplementation;

/**
 * Check Credentials Example
 *
 * This script demonstrates how to check API credentials and a space ID before saving
 * them, as a shop's settings page would. It checks three sets of values: the ones from
 * your environment variables, a wrong API secret, and a space that is not accessible.
 *
 * USAGE:
 * php check_credentials.php
 */

use Wallee\PluginCore\Sdk\ConnectionStatus;
use Wallee\PluginCore\Sdk\Exception\ConnectionCheckException;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Settings\DefaultSettingsProvider;
use Wallee\PluginCore\Settings\Settings;

// 📖 Concept documentation: See docs/1-Getting-Started/Installation.md

error_reporting(E_ALL & ~E_DEPRECATED);

/** @var array $common */
$common = require __DIR__ . '/../Common/bootstrap.php';

/**
 * Provides the values the merchant typed into the settings form, before they are saved.
 */
final class FormSettingsProvider extends DefaultSettingsProvider
{
    public function __construct(
        private readonly int $spaceId,
        private readonly int $userId,
        private readonly string $apiKey,
    ) {
    }

    public function getSpaceId(): ?int
    {
        return $this->spaceId;
    }

    public function getUserId(): ?int
    {
        return $this->userId;
    }

    public function getApiKey(): ?string
    {
        return $this->apiKey;
    }
}

function checkCredentials(FormSettingsProvider $form): string
{
    $sdkProvider = new SdkProvider(new Settings($form));

    try {
        return match ($sdkProvider->checkConnection()) {
            ConnectionStatus::CONNECTED => 'The connection works.',
            ConnectionStatus::INVALID_CREDENTIALS => 'The user ID or the API secret is wrong.',
            ConnectionStatus::SPACE_NOT_ACCESSIBLE => 'The space does not exist, or the user has no access to it.',
        };
    } catch (ConnectionCheckException $e) {
        // Says nothing about the credentials: the API could not be asked.
        return 'The connection could not be checked: ' . $e->getMessage();
    }
}

$settings = $common['settings'];
$spaceId = $settings->getSpaceId();
$userId = $settings->getUserId();
$apiKey = $settings->getApiKey();

$forms = [
    'Your credentials' => new FormSettingsProvider($spaceId, $userId, $apiKey),
    'Wrong API secret' => new FormSettingsProvider($spaceId, $userId, base64_encode(random_bytes(32))),
    'Unknown space' => new FormSettingsProvider(999999999, $userId, $apiKey),
];

foreach ($forms as $name => $form) {
    echo "$name: " . checkCredentials($form) . PHP_EOL;
}
