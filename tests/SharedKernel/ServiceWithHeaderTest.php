<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\SharedKernel;

use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\LineItem\LineItemConsistencyService;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Refund\RefundCollection;
use Wallee\PluginCore\Refund\RefundGatewayInterface;
use Wallee\PluginCore\Refund\RefundService;
use Wallee\PluginCore\Settings\Settings;
use Wallee\PluginCore\Transaction\Invoice\Invoice;
use Wallee\PluginCore\Transaction\Invoice\InvoiceGatewayInterface;
use Wallee\PluginCore\Transaction\Invoice\InvoiceService;
use Wallee\PluginCore\Transaction\RecurringTransactionGatewayInterface;
use Wallee\PluginCore\Transaction\RecurringTransactionService;
use Wallee\PluginCore\Transaction\TransactionGatewayInterface;
use Wallee\PluginCore\Transaction\TransactionService;

/**
 * withHeader() on a service returns a copy whose operations call the API through
 * dependencies that carry the header, and leaves the service it is called on unchanged.
 */
class ServiceWithHeaderTest extends TestCase
{
    /**
     * Builds a dependency mock that hands out the given copy for the header.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param T $copy
     * @return T
     */
    private function dependencyCopiedTo(string $class, object $copy): object
    {
        $dependency = $this->createMock($class);
        $dependency->expects($this->once())
            ->method('withHeader')
            ->with('x-checkout-type', 'blocks')
            ->willReturn($copy);

        return $dependency;
    }

    public function testInvoiceServiceCopyCallsTheGatewayCopy(): void
    {
        $gatewayCopy = $this->createMock(InvoiceGatewayInterface::class);
        $gatewayCopy->expects($this->once())->method('get')->with(1, 2)->willReturn(new Invoice());
        $gateway = $this->dependencyCopiedTo(InvoiceGatewayInterface::class, $gatewayCopy);
        $gateway->expects($this->never())->method('get');
        $service = new InvoiceService($gateway, $this->createMock(LoggerInterface::class));

        $service->withHeader('x-checkout-type', 'blocks')->get(1, 2);
    }

    public function testRecurringTransactionServiceCopyCarriesTheHeaderToBothDependencies(): void
    {
        $service = new RecurringTransactionService(
            $this->dependencyCopiedTo(TransactionService::class, $this->createMock(TransactionService::class)),
            $this->dependencyCopiedTo(RecurringTransactionGatewayInterface::class, $this->createMock(RecurringTransactionGatewayInterface::class)),
            $this->createMock(LoggerInterface::class),
        );

        $copy = $service->withHeader('x-checkout-type', 'blocks');

        $this->assertNotSame($service, $copy);
    }

    public function testRefundServiceCopyCallsTheGatewayCopy(): void
    {
        $gatewayCopy = $this->createMock(RefundGatewayInterface::class);
        $gatewayCopy->expects($this->once())->method('findByTransaction')->with(1, 2)->willReturn(new RefundCollection());
        $gateway = $this->dependencyCopiedTo(RefundGatewayInterface::class, $gatewayCopy);
        $gateway->expects($this->never())->method('findByTransaction');
        $service = new RefundService(
            $gateway,
            $this->dependencyCopiedTo(TransactionService::class, $this->createMock(TransactionService::class)),
            $this->dependencyCopiedTo(InvoiceService::class, $this->createMock(InvoiceService::class)),
            $this->createMock(LoggerInterface::class),
        );

        $service->withHeader('x-checkout-type', 'blocks')->getRefunds(1, 2);
    }

    public function testTheOriginalServiceKeepsItsGateway(): void
    {
        $gateway = $this->createMock(TransactionGatewayInterface::class);
        $gateway->method('withHeader')->willReturn($this->createMock(TransactionGatewayInterface::class));
        $gateway->expects($this->once())->method('find')->with(1, 2)->willReturn(null);
        $service = new TransactionService($gateway, $this->createMock(LineItemConsistencyService::class), $this->createMock(Settings::class), $this->createMock(LoggerInterface::class));

        $copy = $service->withHeader('x-checkout-type', 'blocks');
        $service->findTransaction(1, 2);

        $this->assertNotSame($service, $copy);
    }

    public function testTransactionServiceCopyCallsTheGatewayCopy(): void
    {
        $gatewayCopy = $this->createMock(TransactionGatewayInterface::class);
        $gatewayCopy->expects($this->once())->method('find')->with(1, 2)->willReturn(null);
        $gateway = $this->dependencyCopiedTo(TransactionGatewayInterface::class, $gatewayCopy);
        $gateway->expects($this->never())->method('find');
        $service = new TransactionService($gateway, $this->createMock(LineItemConsistencyService::class), $this->createMock(Settings::class), $this->createMock(LoggerInterface::class));

        $service->withHeader('x-checkout-type', 'blocks')->findTransaction(1, 2);
    }
}
