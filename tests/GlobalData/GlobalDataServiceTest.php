<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\GlobalData;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\GlobalData\Currency\Currency;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCode;
use Wallee\PluginCore\GlobalData\Currency\CurrencyCollection;
use Wallee\PluginCore\GlobalData\Exception\GlobalDataException;
use Wallee\PluginCore\GlobalData\GlobalDataGatewayInterface;
use Wallee\PluginCore\GlobalData\GlobalDataService;
use Wallee\PluginCore\GlobalData\LabelDescriptor\LabelDescriptor;
use Wallee\PluginCore\GlobalData\LabelDescriptor\LabelDescriptorCollection;
use Wallee\PluginCore\GlobalData\LabelDescriptorGroup\LabelDescriptorGroup;
use Wallee\PluginCore\GlobalData\LabelDescriptorGroup\LabelDescriptorGroupCollection;
use Wallee\PluginCore\GlobalData\Language\Language;
use Wallee\PluginCore\GlobalData\Language\LanguageCollection;
use Wallee\PluginCore\GlobalData\PaymentConnector\PaymentConnector;
use Wallee\PluginCore\GlobalData\PaymentConnector\PaymentConnectorCollection;
use Wallee\PluginCore\Localization\LocalizedString;
use Wallee\PluginCore\Log\LoggerInterface;

class GlobalDataServiceTest extends TestCase
{
    private MockObject|GlobalDataGatewayInterface $gateway;
    private MockObject|LoggerInterface $logger;
    private GlobalDataService $service;

    /**
     * The gateway already produces a domain exception; the service must not re-wrap it.
     *
     * @return list<array{0: string}>
     */
    public static function methodProvider(): array
    {
        return [
            ['getCurrencies'],
            ['getLanguages'],
            ['getPaymentConnectors'],
            ['getLabelDescriptors'],
            ['getLabelDescriptorGroups'],
        ];
    }

    protected function setUp(): void
    {
        $this->gateway = $this->createMock(GlobalDataGatewayInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->service = new GlobalDataService($this->gateway, $this->logger);
    }

    public function testClearLabelDescriptorGroupsCacheDelegatesToTheGateway(): void
    {
        $this->gateway->expects($this->once())->method('clearLabelDescriptorGroupsCache');

        $this->service->clearLabelDescriptorGroupsCache();
    }

    public function testClearLabelDescriptorsCacheDelegatesToTheGateway(): void
    {
        $this->gateway->expects($this->once())->method('clearLabelDescriptorsCache');

        $this->service->clearLabelDescriptorsCache();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('methodProvider')]
    public function testEveryMethodPassesTheGatewayFailureThrough(string $method): void
    {
        $gatewayException = new GlobalDataException(
            sprintf('Global data operation %s failed: boom', $method),
        );

        $this->gateway->expects($this->once())
            ->method($method)
            ->willThrowException($gatewayException);

        try {
            $this->service->{$method}();
            $this->fail('Expected GlobalDataException to be thrown.');
        } catch (GlobalDataException $e) {
            $this->assertSame($gatewayException, $e);
        }
    }

    public function testGetCurrenciesDelegatesToTheGateway(): void
    {
        $collection = new CurrencyCollection(new Currency(new CurrencyCode('CHF'), 2, 'Swiss Franc', 756));

        $this->gateway->expects($this->once())
            ->method('getCurrencies')
            ->willReturn($collection);

        $this->assertSame($collection, $this->service->getCurrencies());
    }

    public function testGetLabelDescriptorGroupsDelegatesToTheGateway(): void
    {
        $collection = new LabelDescriptorGroupCollection(
            new LabelDescriptorGroup(4, new LocalizedString('Card'), 10),
        );

        $this->gateway->expects($this->once())
            ->method('getLabelDescriptorGroups')
            ->willReturn($collection);

        $this->assertSame($collection, $this->service->getLabelDescriptorGroups());
    }

    public function testGetLabelDescriptorsDelegatesToTheGateway(): void
    {
        $collection = new LabelDescriptorCollection(new LabelDescriptor(1001, new LocalizedString('Card Brand')));

        $this->gateway->expects($this->once())
            ->method('getLabelDescriptors')
            ->willReturn($collection);

        $this->assertSame($collection, $this->service->getLabelDescriptors());
    }

    public function testGetLanguagesDelegatesToTheGateway(): void
    {
        $collection = new LanguageCollection(new Language('en', 'en-US', 'eng', 'English'));

        $this->gateway->expects($this->once())
            ->method('getLanguages')
            ->willReturn($collection);

        $this->assertSame($collection, $this->service->getLanguages());
    }

    public function testGetPaymentConnectorsDelegatesToTheGateway(): void
    {
        $collection = new PaymentConnectorCollection(new PaymentConnector(31, new LocalizedString('Visa Acquiring')));

        $this->gateway->expects($this->once())
            ->method('getPaymentConnectors')
            ->willReturn($collection);

        $this->assertSame($collection, $this->service->getPaymentConnectors());
    }

    /**
     * Caching itself happens on the gateway (see GlobalDataGatewayTest); the
     * service is a pure passthrough for the two controls, so these tests only
     * check the forwarding, not the caching behavior those controls trigger.
     */
    public function testSetCacheTtlDelegatesToTheGateway(): void
    {
        $this->gateway->expects($this->once())->method('setCacheTtl')->with(60);

        $this->service->setCacheTtl(60);
    }

    public function testSetForceRefreshDefaultsToEnablingItAndDelegatesToTheGateway(): void
    {
        $this->gateway->expects($this->once())->method('setForceRefresh')->with(true);

        $this->service->setForceRefresh();
    }

    public function testSetForceRefreshFalseDelegatesToTheGateway(): void
    {
        $this->gateway->expects($this->once())->method('setForceRefresh')->with(false);

        $this->service->setForceRefresh(false);
    }

    public function testTheConstructorNeverCallsSetCacheTtlWhenNoDefaultIsGiven(): void
    {
        $this->gateway->expects($this->never())->method('setCacheTtl');

        new GlobalDataService($this->gateway, $this->logger);
    }

    public function testTheConstructorsDefaultCacheTtlIsForwardedToTheGatewayOnce(): void
    {
        $this->gateway->expects($this->once())->method('setCacheTtl')->with(3600);

        new GlobalDataService($this->gateway, $this->logger, 3600);
    }
}
