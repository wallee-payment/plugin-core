<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Settings;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Settings\SettingsProviderInterface;

class SettingsTest extends TestCase
{
    private SettingsProviderInterface $providerMock;
    private Settings $settings;

    protected function setUp(): void
    {
        $this->providerMock = $this->createMock(SettingsProviderInterface::class);
        $this->settings = new Settings($this->providerMock);
    }

    public function testGetSpaceIdReturnsValueFromProvider(): void
    {
        $expectedId = 12345;
        $this->providerMock->method('getSpaceId')->willReturn($expectedId);
        $this->assertSame($expectedId, $this->settings->getSpaceId());
    }

    public function testGetSpaceIdThrowsExceptionWhenProviderReturnsNull(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->providerMock->method('getSpaceId')->willReturn(null);
        $this->settings->getSpaceId();
    }

    public function testGetSpaceIdThrowsExceptionWhenProviderReturnsZero(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->providerMock->method('getSpaceId')->willReturn(0);
        $this->settings->getSpaceId();
    }

    public function testGetUserIdReturnsValueFromProvider(): void
    {
        $expectedId = 67890;
        $this->providerMock->method('getUserId')->willReturn($expectedId);
        $this->assertSame($expectedId, $this->settings->getUserId());
    }

    public function testGetUserIdThrowsExceptionWhenProviderReturnsNull(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->providerMock->method('getUserId')->willReturn(null);
        $this->settings->getUserId();
    }

    public function testGetApiKeyReturnsValueFromProvider(): void
    {
        $expectedKey = 'test-api-key';
        $this->providerMock->method('getApiKey')->willReturn($expectedKey);
        $this->assertSame($expectedKey, $this->settings->getApiKey());
    }

    public function testGetApiKeyThrowsExceptionWhenProviderReturnsNull(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->providerMock->method('getApiKey')->willReturn(null);
        $this->settings->getApiKey();
    }

    public function testGetApiKeyThrowsExceptionWhenProviderReturnsEmptyString(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->providerMock->method('getApiKey')->willReturn('');
        $this->settings->getApiKey();
    }

    public function testIsExpressCheckoutEnabledDefaultsToFalseWhenProviderReturnsNull(): void
    {
        $this->providerMock->method('isExpressCheckoutEnabled')->willReturn(null);
        $this->assertFalse($this->settings->isExpressCheckoutEnabled());
    }

    public function testIsExpressCheckoutEnabledReturnsTrueWhenProviderEnablesIt(): void
    {
        $this->providerMock->method('isExpressCheckoutEnabled')->willReturn(true);
        $this->assertTrue($this->settings->isExpressCheckoutEnabled());
    }

    public function testIsExpressCheckoutEnabledReturnsFalseWhenProviderDisablesIt(): void
    {
        $this->providerMock->method('isExpressCheckoutEnabled')->willReturn(false);
        $this->assertFalse($this->settings->isExpressCheckoutEnabled());
    }

    /**
     * @return array<string, array{string|null, string}>
     */
    public static function portalOriginProvider(): array
    {
        return [
            'production default' => [null, 'https://app-wallee.com'],
            'staging without scheme' => ['staging-wallee.com', 'https://staging-wallee.com'],
            'staging with trailing slash' => ['https://staging-wallee.com/', 'https://staging-wallee.com'],
            'api path is stripped' => ['https://staging-wallee.com/api/v2.0', 'https://staging-wallee.com'],
            'port survives' => ['http://localhost:8080/api/v2.0', 'http://localhost:8080'],
        ];
    }

    #[DataProvider('portalOriginProvider')]
    public function testGetPortalOriginKeepsSchemeHostAndPortOnly(?string $configured, string $expected): void
    {
        $this->providerMock->method('getBaseUrl')->willReturn($configured);
        $this->assertSame($expected, (string) $this->settings->getPortalOrigin());
    }

    public function testGetPortalOriginRejectsBaseUrlWithoutHost(): void
    {
        $this->providerMock->method('getBaseUrl')->willReturn('https:///api/v2.0');
        $this->expectException(\InvalidArgumentException::class);
        $this->settings->getPortalOrigin();
    }

    public function testLineItemConsistencyCapDefaultsToTenMinorUnits(): void
    {
        $this->providerMock->method('getLineItemConsistencyMaxMinorUnits')->willReturn(null);

        $this->assertSame(10, $this->settings->getLineItemConsistencyMaxMinorUnits());
    }

    public function testLineItemConsistencyCapRejectsANegativeValue(): void
    {
        $this->providerMock->method('getLineItemConsistencyMaxMinorUnits')->willReturn(-5);

        $this->expectException(\InvalidArgumentException::class);

        $this->settings->getLineItemConsistencyMaxMinorUnits();
    }

    public function testLineItemConsistencyCapReturnsTheConfiguredValue(): void
    {
        $this->providerMock->method('getLineItemConsistencyMaxMinorUnits')->willReturn(0);

        $this->assertSame(0, $this->settings->getLineItemConsistencyMaxMinorUnits());
    }

    public function testPrivacyModeIsOffByDefault(): void
    {
        $this->providerMock->method('getPrivacyModeEnabled')->willReturn(null);

        $this->assertFalse($this->settings->isPrivacyModeEnabled());
    }

    public function testPrivacyModeReturnsTheConfiguredValue(): void
    {
        $this->providerMock->method('getPrivacyModeEnabled')->willReturn(true);

        $this->assertTrue($this->settings->isPrivacyModeEnabled());
    }
}
