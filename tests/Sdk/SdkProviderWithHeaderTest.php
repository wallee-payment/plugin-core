<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\Sdk\Http\HttpRequest;
use Wallee\Sdk\Service\TransactionService as SdkTransactionService;

/**
 * SdkProvider::withHeader() returns a copy whose API calls carry the header, and leaves
 * the provider it is called on unchanged. The tests read the header lines a request would
 * send, built from a client's default headers the way the SDK builds them.
 */
class SdkProviderWithHeaderTest extends TestCase
{
    private SdkProvider $sdkProvider;

    /**
     * @return array<string, array{0: string}>
     */
    public static function invalidNames(): array
    {
        return [
            'no x- prefix' => ['checkout-type'],
            'standard header' => ['authorization'],
            'space' => ['x-checkout type'],
            'colon' => ['x-checkout:type'],
            'empty' => [''],
        ];
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function reservedHeaders(): array
    {
        return [
            'authentication' => ['x-mac-value'],
            'authentication user' => ['X-Mac-UserId'],
            'SDK language' => ['x-meta-sdk-language-version'],
            'plugin version' => ['x-meta-plugin-version'],
            'shop system' => ['x-meta-shop-system'],
            'shop system version' => ['x-meta-shop-system-version'],
            'shop system and version' => ['x-meta-shop-system-and-version'],
        ];
    }

    /**
     * Returns the header lines the next API call through the provider would send.
     *
     * @return list<string>
     */
    private static function sentHeaderLines(SdkProvider $sdkProvider): array
    {
        $apiClient = $sdkProvider->getApiClient();
        $request = new HttpRequest($apiClient->getSerializer(), 'https://example.test/api/transaction/read', 'GET', 'token', 10);
        $request->addHeaders($apiClient->getDefaultHeaders());
        $request->setBody('');

        return array_values($request->getHeaders());
    }

    protected function setUp(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('getUserId')->willReturn(123);
        $settings->method('getApiKey')->willReturn('test-key');
        $settings->method('getBaseUrl')->willReturn('https://example.test');
        $this->sdkProvider = new SdkProvider($settings);
    }

    public function testChainedCopiesAddUpAndLeaveEarlierCopiesUnchanged(): void
    {
        $first = $this->sdkProvider->withHeader('x-checkout-type', 'blocks');

        $second = $first->withHeader('x-shop-run', 'cron');

        $this->assertContains('x-checkout-type: blocks', self::sentHeaderLines($second));
        $this->assertContains('x-shop-run: cron', self::sentHeaderLines($second));
        $this->assertNotContains('x-shop-run: cron', self::sentHeaderLines($first));
    }

    #[DataProvider('invalidNames')]
    public function testInvalidNamesAreRefused(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $refused = $this->sdkProvider->withHeader($name, 'value');

        $this->fail('Refused header was accepted: ' . $refused::class);
    }

    #[DataProvider('reservedHeaders')]
    public function testReservedHeadersAreRefused(string $name): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('is not allowed');

        $refused = $this->sdkProvider->withHeader($name, 'value');

        $this->fail('Refused header was accepted: ' . $refused::class);
    }

    public function testTheCopyKeepsTheClientSettings(): void
    {
        $copy = $this->sdkProvider->withHeader('x-checkout-type', 'blocks');

        $this->assertSame($this->sdkProvider->getApiClient()->getBasePath(), $copy->getApiClient()->getBasePath());
        $this->assertSame([], array_diff(self::sentHeaderLines($this->sdkProvider), self::sentHeaderLines($copy)));
    }

    public function testTheCopySendsTheHeaderAndTheOriginalDoesNot(): void
    {
        $copy = $this->sdkProvider->withHeader('X-Checkout-Type', 'blocks');

        $this->assertContains('x-checkout-type: blocks', self::sentHeaderLines($copy));
        $this->assertSame([], preg_grep('/^x-checkout-type:/i', self::sentHeaderLines($this->sdkProvider)));
    }

    public function testTheCopysSdkServicesUseItsOwnClient(): void
    {
        $original = $this->sdkProvider->getService(SdkTransactionService::class);

        $copy = $this->sdkProvider->withHeader('x-checkout-type', 'blocks');

        $this->assertSame($copy->getApiClient(), $copy->getService(SdkTransactionService::class)->getApiClient());
        $this->assertSame($this->sdkProvider->getApiClient(), $original->getApiClient());
        $this->assertNotSame($original, $copy->getService(SdkTransactionService::class));
    }

    public function testValuesOnSeveralLinesAreRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('single line');

        $refused = $this->sdkProvider->withHeader('x-checkout-type', "blocks\r\nx-mac-value: forged");

        $this->fail('Refused value was accepted: ' . $refused::class);
    }
}
