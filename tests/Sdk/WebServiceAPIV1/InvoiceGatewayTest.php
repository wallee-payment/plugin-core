<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV1;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\InvoiceGateway;
use Wallee\PluginCore\SharedKernel\SearchFilter;
use Wallee\PluginCore\SharedKernel\SearchOperator;
use Wallee\PluginCore\Transaction\Invoice\Exception\InvoiceException;
use Wallee\PluginCore\Transaction\Invoice\InvoiceSearchCriteria;
use Wallee\Sdk\ApiException;
use Wallee\Sdk\Model\CriteriaOperator as SdkCriteriaOperator;
use Wallee\Sdk\Model\EntityQuery as SdkEntityQuery;
use Wallee\Sdk\Model\EntityQueryFilterType as SdkEntityQueryFilterType;
use Wallee\Sdk\Model\LineItem as SdkLineItem;
use Wallee\Sdk\Model\TransactionInvoice as SdkTransactionInvoice;
use Wallee\Sdk\Service\TransactionInvoiceService as SdkTransactionInvoiceService;

class InvoiceGatewayTest extends TestCase
{
    private InvoiceGateway $gateway;
    private MockObject|SdkTransactionInvoiceService $invoiceService;

    private function sdkInvoice(int $id): SdkTransactionInvoice
    {
        $item = new SdkLineItem();
        $item->setUniqueId('product-1');
        $item->setSku('product-1');
        $item->setName('Product 1');
        $item->setQuantity(1.0);
        $item->setAmountIncludingTax(40.0);
        $item->setUnitPriceIncludingTax(40.0);

        $invoice = new SdkTransactionInvoice();
        $invoice->setId($id);
        $invoice->setLineItems([$item]);

        return $invoice;
    }

    protected function setUp(): void
    {
        $sdkProvider = $this->createMock(SdkProvider::class);
        $this->invoiceService = $this->createMock(SdkTransactionInvoiceService::class);
        $sdkProvider->method('getService')
            ->with(SdkTransactionInvoiceService::class)
            ->willReturn($this->invoiceService);

        $this->gateway = new InvoiceGateway($sdkProvider, $this->createMock(LoggerInterface::class));
    }

    public function testFindMapsAnExistingInvoice(): void
    {
        $this->invoiceService->method('read')->with(1, 7)->willReturn($this->sdkInvoice(7));

        $invoice = $this->gateway->find(1, 7);

        $this->assertSame(7, $invoice->id);
        $this->assertCount(1, $invoice->lineItems);
    }

    public function testFindReturnsNullOnNotFound(): void
    {
        $this->invoiceService->method('read')->willThrowException(new ApiException('Not Found', 404));

        $this->assertNull($this->gateway->find(1, 999));
    }

    /**
     * The V1 API answers a read of an unknown ID with an empty model, not a 404.
     */
    public function testFindReturnsNullWhenTheApiReturnsAnEmptyModel(): void
    {
        $this->invoiceService->method('read')->with(1, 999)->willReturn(new SdkTransactionInvoice());

        $this->assertNull($this->gateway->find(1, 999));
    }

    public function testGetMapsAnExistingInvoice(): void
    {
        $this->invoiceService->method('read')->with(1, 7)->willReturn($this->sdkInvoice(7));

        $this->assertSame(7, $this->gateway->get(1, 7)->id);
    }

    public function testGetThrowsWhenTheApiReturnsAnEmptyModel(): void
    {
        $this->invoiceService->method('read')->with(1, 999)->willReturn(new SdkTransactionInvoice());

        $this->expectException(InvoiceException::class);
        $this->expectExceptionMessage('Transaction invoice 999 not found in space 1.');

        $this->gateway->get(1, 999);
    }

    public function testSearchForInvoicesOfATransactionThatAreNotCanceled(): void
    {
        $captured = null;
        $this->invoiceService->expects($this->once())->method('search')
            ->willReturnCallback(function (int $spaceId, SdkEntityQuery $query) use (&$captured): array {
                $captured = $query;
                return [$this->sdkInvoice(7)];
            });

        $result = $this->gateway->search(1, new InvoiceSearchCriteria(filters: [
            'completion.lineItemVersion.transaction.id' => 1234,
            new SearchFilter('state', SearchOperator::NOT_EQUALS, 'CANCELED'),
        ]));

        $this->assertCount(1, $result);
        $this->assertSame(SdkEntityQueryFilterType::_AND, $captured->getFilter()->getType());
        [$transaction, $state] = $captured->getFilter()->getChildren();
        $this->assertSame(SdkCriteriaOperator::EQUALS, $transaction->getOperator());
        $this->assertSame(1234, $transaction->getValue());
        $this->assertSame('state', $state->getFieldName());
        $this->assertSame(SdkCriteriaOperator::NOT_EQUALS, $state->getOperator());
        $this->assertSame('CANCELED', $state->getValue());
    }
}
