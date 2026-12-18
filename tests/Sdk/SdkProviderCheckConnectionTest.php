<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Sdk\ConnectionStatus;
use Wallee\PluginCore\Sdk\Exception\ConnectionCheckException;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Settings\Settings;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Model\Space as SdkSpace;
use Wallee\Sdk\Service\SpaceService as SdkSpaceService;

class SdkProviderCheckConnectionTest extends TestCase
{
    private const SPACE_ID = 42;

    private SdkProvider $sdkProvider;
    private MockObject|SdkSpaceService $spaceService;

    protected function setUp(): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('getUserId')->willReturn(123);
        $settings->method('getApiKey')->willReturn('test-key');
        $settings->method('getSpaceId')->willReturn(self::SPACE_ID);

        $this->spaceService = $this->createMock(SdkSpaceService::class);
        $this->sdkProvider = $this->getMockBuilder(SdkProvider::class)
            ->setConstructorArgs([$settings])
            ->onlyMethods(['getService'])
            ->getMock();
        $this->sdkProvider->method('getService')->with(SdkSpaceService::class)->willReturn($this->spaceService);
    }

    public function testAFailedAuthenticationMeansInvalidCredentials(): void
    {
        $this->spaceService->method('read')->willThrowException(new ApiException('Unauthorized', 401));

        $this->assertSame(ConnectionStatus::INVALID_CREDENTIALS, $this->sdkProvider->checkConnection());
    }

    public function testAnEmptySpaceMeansTheSpaceIsNotAccessible(): void
    {
        $this->spaceService->method('read')->willReturn(new SdkSpace());

        $this->assertSame(ConnectionStatus::SPACE_NOT_ACCESSIBLE, $this->sdkProvider->checkConnection());
    }

    public function testAnyOtherFailureIsNotReportedAsWrongCredentials(): void
    {
        $this->spaceService->method('read')->willThrowException(new ApiException('Service Unavailable', 503));

        try {
            $this->sdkProvider->checkConnection();
            $this->fail('A ConnectionCheckException was expected.');
        } catch (ConnectionCheckException $e) {
            $this->assertTrue($e->isRetryable());
        }
    }

    public function testIsConnectedWhenTheConfiguredSpaceIsReturned(): void
    {
        $space = new SdkSpace();
        $space->setId(self::SPACE_ID);
        $this->spaceService->expects($this->once())->method('read')->with(self::SPACE_ID)->willReturn($space);

        $this->assertSame(ConnectionStatus::CONNECTED, $this->sdkProvider->checkConnection());
    }
}
