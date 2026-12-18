<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV1;

use PHPUnit\Framework\Constraint\Callback;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV1\TransactionCompletionGateway;
use Wallee\PluginCore\Transaction\Completion\Exception\CompletionException;
use Wallee\PluginCore\Transaction\Completion\State;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletion;
use Wallee\PluginCore\Transaction\Void\State as VoidState;
use Wallee\PluginCore\Transaction\Void\TransactionVoid;
use Wallee\Sdk\Model\EntityQuery as SdkEntityQuery;
use Wallee\Sdk\Model\EntityQueryOrderByType as SdkEntityQueryOrderByType;
use Wallee\Sdk\Model\FailureReason as SdkFailureReason;
use Wallee\Sdk\Model\Label as SdkLabel;
use Wallee\Sdk\Model\LabelDescriptor as SdkLabelDescriptor;
use Wallee\Sdk\Model\LineItem as SdkLineItem;
use Wallee\Sdk\Model\LineItemType as SdkLineItemType;
use Wallee\Sdk\Model\TransactionCompletion as SdkTransactionCompletion;
use Wallee\Sdk\Model\TransactionCompletionState;
use Wallee\Sdk\Model\TransactionVoid as SdkTransactionVoid;
use Wallee\Sdk\Model\TransactionVoidState;
use Wallee\Sdk\Service\TransactionCompletionService as SdkTransactionCompletionService;
use Wallee\Sdk\Service\TransactionVoidService as SdkTransactionVoidService;

class TransactionCompletionGatewayTest extends TestCase
{
    private MockObject|SdkTransactionCompletionService $completionService;
    private TransactionCompletionGateway $gateway;
    private MockObject|SdkProvider $sdkProvider;
    private MockObject|SdkTransactionVoidService $voidService;

    private function makeSdkLabel(): SdkLabel
    {
        $descriptor = new SdkLabelDescriptor();
        $descriptor->setId(1001);
        $sdkLabel = new SdkLabel();
        $sdkLabel->setDescriptor($descriptor);
        $sdkLabel->setContentAsString('VISA');

        return $sdkLabel;
    }

    /**
     * Matches a search filtered on the given field and sorted by ID, oldest first.
     *
     * @return Callback<SdkEntityQuery>
     */
    private function queryFor(string $field, int $transactionId): Callback
    {
        return $this->callback(
            static fn (SdkEntityQuery $query): bool => $query->getFilter()->getFieldName() === $field
                && (int)$query->getFilter()->getValue() === $transactionId
                && $query->getOrderBys()[0]->getFieldName() === 'id'
                && $query->getOrderBys()[0]->getSorting() === SdkEntityQueryOrderByType::ASC,
        );
    }

    protected function setUp(): void
    {
        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->completionService = $this->createMock(SdkTransactionCompletionService::class);
        $this->voidService = $this->createMock(SdkTransactionVoidService::class);

        $this->sdkProvider->method('getService')
            ->willReturnMap([
                [SdkTransactionCompletionService::class, $this->completionService],
                [SdkTransactionVoidService::class, $this->voidService],
            ]);

        $this->gateway = new TransactionCompletionGateway($this->sdkProvider, $this->createMock(LoggerInterface::class));
    }

    public function testCaptureMapsFailureReason(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $failureReason = new SdkFailureReason();
        $failureReason->setDescription(['en-US' => 'Insufficient funds']);

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(10);
        $sdkCompletion->setLinkedTransaction($transactionId);
        $sdkCompletion->setState(TransactionCompletionState::FAILED);
        $sdkCompletion->setFailureReason($failureReason);

        $this->completionService->expects($this->once())
            ->method('completeOnline')
            ->with($spaceId, $transactionId)
            ->willReturn($sdkCompletion);

        $result = $this->gateway->capture($spaceId, $transactionId);

        $this->assertNotNull($result->failureReason);
        $this->assertEquals('Insufficient funds', $result->failureReason->localize('en-US'));
    }

    public function testCaptureReturnsCompletion(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(10);
        $sdkCompletion->setLinkedTransaction($transactionId);
        $sdkCompletion->setState(TransactionCompletionState::SUCCESSFUL);
        $sdkCompletion->setExternalId('shipment-1');

        $this->completionService->expects($this->once())
            ->method('completeOnline')
            ->with($spaceId, $transactionId)
            ->willReturn($sdkCompletion);

        $result = $this->gateway->capture($spaceId, $transactionId);

        $this->assertInstanceOf(TransactionCompletion::class, $result);
        $this->assertEquals(10, $result->id);
        $this->assertEquals($transactionId, $result->linkedTransactionId);
        $this->assertEquals(State::SUCCESSFUL, $result->state);
        $this->assertSame('shipment-1', $result->externalId);
        $this->assertNull($result->failureReason);
    }

    public function testCaptureReturnsTheCapturedLineItems(): void
    {
        $sdkLineItem = new SdkLineItem();
        $sdkLineItem->setUniqueId('shirt');
        $sdkLineItem->setName('T-shirt');
        $sdkLineItem->setQuantity(1);
        $sdkLineItem->setAmountIncludingTax(30.0);
        $sdkLineItem->setUnitPriceIncludingTax(30.0);
        $sdkLineItem->setDiscountIncludingTax(5.0);
        $sdkLineItem->setType(SdkLineItemType::PRODUCT);

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(10);
        $sdkCompletion->setLinkedTransaction(2);
        $sdkCompletion->setState(TransactionCompletionState::SUCCESSFUL);
        $sdkCompletion->setLineItems([$sdkLineItem]);
        $this->completionService->method('completeOnline')->willReturn($sdkCompletion);

        $result = $this->gateway->capture(1, 2);

        $this->assertNotNull($result->lineItems);
        $this->assertCount(1, $result->lineItems);
        $this->assertSame('shirt', $result->lineItems[0]->uniqueId);
        $this->assertSame(5.0, $result->lineItems[0]->discountIncludingTax);
        $this->assertSame('', $result->lineItems[0]->sku, 'An item without an SKU must not fail a capture that went through.');
    }

    public function testFindByTransactionReturnsEveryCompletionOldestFirst(): void
    {
        $failed = new SdkTransactionCompletion();
        $failed->setId(10);
        $failed->setLinkedTransaction(2);
        $failed->setState(TransactionCompletionState::FAILED);

        $successful = new SdkTransactionCompletion();
        $successful->setId(11);
        $successful->setLinkedTransaction(2);
        $successful->setState(TransactionCompletionState::SUCCESSFUL);
        $successful->setLabels([$this->makeSdkLabel()]);

        $this->completionService->expects($this->once())
            ->method('search')
            ->with(1, $this->queryFor('lineItemVersion.transaction.id', 2))
            ->willReturn([$failed, $successful]);

        $completions = $this->gateway->findByTransaction(1, 2)->all();

        $this->assertSame([10, 11], array_column($completions, 'id'));
        $this->assertSame([State::FAILED, State::SUCCESSFUL], array_column($completions, 'state'));
        $this->assertSame('VISA', $completions[1]->labels[0]->content);
    }

    public function testFindByTransactionWrapsApiErrors(): void
    {
        $this->completionService->method('search')->willThrowException(new \RuntimeException('API down'));

        $this->expectException(CompletionException::class);
        $this->gateway->findByTransaction(1, 2);
    }

    public function testFindVoidsByTransactionReturnsEmptyCollectionWhenThereAreNone(): void
    {
        $this->voidService->method('search')->willReturn([]);

        $this->assertTrue($this->gateway->findVoidsByTransaction(1, 2)->isEmpty());
    }

    public function testFindVoidsByTransactionReturnsEveryVoid(): void
    {
        $sdkVoid = new SdkTransactionVoid();
        $sdkVoid->setId(20);
        $sdkVoid->setLinkedTransaction(2);
        $sdkVoid->setState(TransactionVoidState::SUCCESSFUL);
        $sdkVoid->setLabels([$this->makeSdkLabel()]);

        $this->voidService->expects($this->once())
            ->method('search')
            ->with(1, $this->queryFor('transaction.id', 2))
            ->willReturn([$sdkVoid]);

        $void = $this->gateway->findVoidsByTransaction(1, 2)->first();

        $this->assertSame(20, $void?->id);
        $this->assertSame(2, $void->linkedTransactionId);
        $this->assertSame(VoidState::SUCCESSFUL, $void->state);
        $this->assertSame('VISA', $void->labels[0]->content);
    }

    public function testFindVoidsByTransactionWrapsApiErrors(): void
    {
        $this->voidService->method('search')->willThrowException(new \RuntimeException('API down'));

        $this->expectException(CompletionException::class);
        $this->gateway->findVoidsByTransaction(1, 2);
    }

    /**
     * Verifies that reading a completion by ID maps its labels.
     */
    public function testGetMapsLabels(): void
    {
        $spaceId = 1;
        $completionId = 10;

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId($completionId);
        $sdkCompletion->setLinkedTransaction(2);
        $sdkCompletion->setState(TransactionCompletionState::SUCCESSFUL);
        $sdkCompletion->setLabels([$this->makeSdkLabel()]);

        $this->completionService->expects($this->once())
            ->method('read')
            ->with($spaceId, $completionId)
            ->willReturn($sdkCompletion);

        $result = $this->gateway->get($spaceId, $completionId);

        $this->assertCount(1, $result->labels);
        $this->assertSame(1001, $result->labels[0]->descriptorId);
        $this->assertSame('VISA', $result->labels[0]->content);
    }

    public function testVoidMapsFailureReason(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $failureReason = new SdkFailureReason();
        $failureReason->setDescription(['en-US' => 'Void rejected by gateway']);

        $sdkVoid = new SdkTransactionVoid();
        $sdkVoid->setId(20);
        $sdkVoid->setLinkedTransaction($transactionId);
        $sdkVoid->setState(TransactionVoidState::FAILED);
        $sdkVoid->setFailureReason($failureReason);

        $this->voidService->expects($this->once())
            ->method('voidOnline')
            ->with($spaceId, $transactionId)
            ->willReturn($sdkVoid);

        $result = $this->gateway->void($spaceId, $transactionId);

        $this->assertInstanceOf(TransactionVoid::class, $result);
        $this->assertEquals(VoidState::FAILED, $result->state);
        $this->assertNotNull($result->failureReason);
        $this->assertEquals('Void rejected by gateway', $result->failureReason->localize('en-US'));
    }

    public function testVoidReturnsTransactionVoid(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $sdkVoid = new SdkTransactionVoid();
        $sdkVoid->setId(20);
        $sdkVoid->setLinkedTransaction($transactionId);
        $sdkVoid->setState(TransactionVoidState::SUCCESSFUL);

        $this->voidService->expects($this->once())
            ->method('voidOnline')
            ->with($spaceId, $transactionId)
            ->willReturn($sdkVoid);

        $result = $this->gateway->void($spaceId, $transactionId);

        $this->assertInstanceOf(TransactionVoid::class, $result);
        $this->assertSame(20, $result->id);
        $this->assertSame($transactionId, $result->linkedTransactionId);
        $this->assertEquals(VoidState::SUCCESSFUL, $result->state);
        $this->assertNull($result->failureReason);
    }
}
