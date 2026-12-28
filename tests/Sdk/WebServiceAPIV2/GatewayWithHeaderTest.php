<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV2;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\ExpressCheckoutGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\InvoiceGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RecurringTransactionGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\RefundGateway;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionGateway;
use Wallee\PluginCore\Settings\Settings;

/**
 * A gateway copy made by withHeader() calls the API through a provider whose configuration sends
 * the header, and the gateway it was made from keeps calling through the original one.
 */
class GatewayWithHeaderTest extends TestCase
{
    /**
     * The gateways that offer withHeader().
     *
     * @return array<string, array{0: class-string}>
     */
    public static function gateways(): array
    {
        return [
            'express checkout' => [ExpressCheckoutGateway::class],
            'invoice' => [InvoiceGateway::class],
            'recurring transaction' => [RecurringTransactionGateway::class],
            'refund' => [RefundGateway::class],
            'transaction' => [TransactionGateway::class],
        ];
    }

    /**
     * Returns the default headers of the configuration the gateway calls the API through.
     *
     * @return array<string, mixed>
     */
    private static function sentHeaders(object $gateway): array
    {
        $sdkProvider = (new \ReflectionProperty($gateway, 'sdkProvider'))->getValue($gateway);

        return $sdkProvider->getConfiguration()->getDefaultHeaders();
    }

    /**
     * @param class-string $gatewayClass
     */
    #[DataProvider('gateways')]
    public function testTheCopyCallsThroughAClientSendingTheHeader(string $gatewayClass): void
    {
        $settings = $this->createMock(Settings::class);
        $settings->method('getUserId')->willReturn(123);
        $settings->method('getApiKey')->willReturn('test-key');
        $sdkProvider = new SdkProvider($settings);
        $gateway = $gatewayClass === TransactionGateway::class
            ? new TransactionGateway($sdkProvider, $this->createMock(LoggerInterface::class), $settings)
            : new $gatewayClass($sdkProvider, $this->createMock(LoggerInterface::class));

        $copy = $gateway->withHeader('x-checkout-type', 'blocks');

        $this->assertInstanceOf($gatewayClass, $copy);
        $this->assertSame('blocks', self::sentHeaders($copy)['x-checkout-type'] ?? null);
        $this->assertArrayNotHasKey('x-checkout-type', self::sentHeaders($gateway));
    }
}
