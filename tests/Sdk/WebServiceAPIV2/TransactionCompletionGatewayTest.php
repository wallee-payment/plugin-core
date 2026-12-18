<?php

declare(strict_types=1);

namespace Wallee\PluginCore\Tests\Sdk\WebServiceAPIV2;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Wallee\PluginCore\LineItem\LineItem;
use Wallee\PluginCore\LineItem\LineItemCollection;
use Wallee\PluginCore\Log\LoggerInterface;
use Wallee\PluginCore\Sdk\SdkProvider;
use Wallee\PluginCore\Sdk\WebServiceAPIV2\TransactionCompletionGateway;
use Wallee\PluginCore\Transaction\Completion\CaptureRequest;
use Wallee\PluginCore\Transaction\Completion\Exception\CompletionException;
use Wallee\PluginCore\Transaction\Completion\State;
use Wallee\PluginCore\Transaction\Completion\TransactionCompletion;
use Wallee\PluginCore\Transaction\Void\State as VoidState;
use Wallee\PluginCore\Transaction\Void\TransactionVoid;
use Wallee\Sdk\Model\FailureReason as SdkFailureReason;
use Wallee\Sdk\Model\Label as SdkLabel;
use Wallee\Sdk\Model\LabelDescriptor as SdkLabelDescriptor;
use Wallee\Sdk\Model\LineItem as SdkLineItem;
use Wallee\Sdk\Model\LineItemType as SdkLineItemType;
use Wallee\Sdk\Model\TransactionCompletion as SdkTransactionCompletion;
use Wallee\Sdk\Model\TransactionCompletionDetails as SdkTransactionCompletionDetails;
use Wallee\Sdk\Model\CompletionSearchResponse as SdkCompletionSearchResponse;
use Wallee\Sdk\Model\TransactionCompletionState as SdkTransactionCompletionState;
use Wallee\Sdk\Model\TransactionVoid as SdkTransactionVoid;
use Wallee\Sdk\Model\TransactionVoidSearchResponse as SdkTransactionVoidSearchResponse;
use Wallee\Sdk\Model\TransactionVoidState as SdkTransactionVoidState;
use Wallee\Sdk\Service\TransactionCompletionsService as SdkTransactionCompletionsService;
use Wallee\Sdk\Service\TransactionsService as SdkTransactionsService;
use Wallee\Sdk\Service\TransactionVoidsService as SdkTransactionVoidsService;

/**
 * Tests the SDK v2 implementation of the transaction completion gateway.
 *
 * Verifies that SDK response structures (completions, voids, and their failure reasons)
 * are properly mapped to domain objects.
 */
class TransactionCompletionGatewayTest extends TestCase
{
    private TransactionCompletionGateway $gateway;
    private MockObject|SdkProvider $sdkProvider;
    private MockObject|SdkTransactionsService $transactionsService;
    private MockObject|SdkTransactionCompletionsService $transactionCompletionsService;
    private MockObject|SdkTransactionVoidsService $transactionVoidsService;

    protected function setUp(): void
    {
        $this->sdkProvider = $this->createMock(SdkProvider::class);
        $this->transactionsService = $this->createMock(SdkTransactionsService::class);
        $this->transactionCompletionsService = $this->createMock(SdkTransactionCompletionsService::class);
        $this->transactionVoidsService = $this->createMock(SdkTransactionVoidsService::class);

        $this->sdkProvider->method('getService')->willReturnMap([
            [SdkTransactionsService::class, $this->transactionsService],
            [SdkTransactionCompletionsService::class, $this->transactionCompletionsService],
            [SdkTransactionVoidsService::class, $this->transactionVoidsService],
        ]);

        $this->gateway = new TransactionCompletionGateway($this->sdkProvider, $this->createMock(LoggerInterface::class));
    }

    /**
     * Verifies that capture maps an SDK TransactionCompletion to the domain entity when successful.
     */
    public function testCaptureReturnsCompletion(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(10);
        $sdkCompletion->setLinkedTransaction($transactionId);
        $sdkCompletion->setState(SdkTransactionCompletionState::SUCCESSFUL);
        $sdkCompletion->setExternalId('shipment-1');

        $this->transactionsService->expects($this->once())
            ->method('postPaymentTransactionsIdCompleteOnline')
            ->with($transactionId, $spaceId, ['labels', 'lineItems'])
            ->willReturn($sdkCompletion);

        $result = $this->gateway->capture($spaceId, $transactionId);

        $this->assertInstanceOf(TransactionCompletion::class, $result);
        $this->assertEquals(10, $result->id);
        $this->assertEquals($transactionId, $result->linkedTransactionId);
        $this->assertEquals(State::SUCCESSFUL, $result->state);
        $this->assertSame('shipment-1', $result->externalId);
        $this->assertNull($result->failureReason);
    }

    /**
     * Verifies that a failure reason is properly extracted from the SDK completion response
     * and mapped to a localized string on the domain entity.
     */
    public function testCaptureMapsFailureReason(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $failureReason = new SdkFailureReason();
        $failureReason->setDescription(['en-US' => 'Insufficient funds']);

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(10);
        $sdkCompletion->setLinkedTransaction($transactionId);
        $sdkCompletion->setState(SdkTransactionCompletionState::FAILED);
        $sdkCompletion->setFailureReason($failureReason);

        $this->transactionsService->expects($this->once())
            ->method('postPaymentTransactionsIdCompleteOnline')
            ->with($transactionId, $spaceId, ['labels', 'lineItems'])
            ->willReturn($sdkCompletion);

        $result = $this->gateway->capture($spaceId, $transactionId);

        $this->assertNotNull($result->failureReason);
        $this->assertEquals('Insufficient funds', $result->failureReason->localize('en-US'));
    }

    public function testPartialCaptureReturnsTheCapturedLineItems(): void
    {
        $sdkLineItem = new SdkLineItem();
        $sdkLineItem->setUniqueId('shirt');
        $sdkLineItem->setName('T-shirt');
        $sdkLineItem->setQuantity(1);
        $sdkLineItem->setAmountIncludingTax(30.0);
        $sdkLineItem->setUnitPriceIncludingTax(30.0);
        $sdkLineItem->setType(SdkLineItemType::PRODUCT);

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(10);
        $sdkCompletion->setLinkedTransaction(2);
        $sdkCompletion->setState(SdkTransactionCompletionState::SUCCESSFUL);
        $sdkCompletion->setLineItems([$sdkLineItem]);

        $this->transactionsService->expects($this->once())
            ->method('postPaymentTransactionsIdCompletePartiallyOnline')
            ->with(2, 1, $this->isInstanceOf(SdkTransactionCompletionDetails::class), ['labels', 'lineItems'])
            ->willReturn($sdkCompletion);

        $shirt = new LineItem();
        $shirt->uniqueId = 'shirt';
        $shirt->quantity = 1;
        $shirt->amountIncludingTax = 30.0;

        $result = $this->gateway->capture(1, 2, new CaptureRequest(new LineItemCollection($shirt), false, 'capture-1'));

        $this->assertNotNull($result->lineItems);
        $this->assertCount(1, $result->lineItems);
        $this->assertSame('shirt', $result->lineItems[0]->uniqueId);
        $this->assertSame('', $result->lineItems[0]->sku, 'An item without an SKU must not fail a capture that went through.');
    }

    /**
     * Verifies that a completion's line items are mapped to domain LineItems, not
     * handed back as SDK models.
     */
    public function testGetMapsLineItemsToDomainLineItems(): void
    {
        $sdkItem = new SdkLineItem();
        $sdkItem->setUniqueId('discount-1');
        $sdkItem->setSku('SUMMER-SALE');
        $sdkItem->setName('Summer sale');
        $sdkItem->setQuantity(1.0);
        $sdkItem->setAmountIncludingTax(-5.0);
        $sdkItem->setUnitPriceIncludingTax(-5.0);
        $sdkItem->setType(SdkLineItemType::DISCOUNT);

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(10);
        $sdkCompletion->setLinkedTransaction(2);
        $sdkCompletion->setState(SdkTransactionCompletionState::SUCCESSFUL);
        $sdkCompletion->setLineItems([$sdkItem]);

        $this->transactionCompletionsService->method('getPaymentTransactionsCompletionsId')->willReturn($sdkCompletion);

        $result = $this->gateway->get(1, 10);

        $this->assertCount(1, $result->lineItems);
        $this->assertInstanceOf(LineItem::class, $result->lineItems[0]);
        $this->assertSame('discount-1', $result->lineItems[0]->uniqueId);
        $this->assertSame(LineItem::TYPE_DISCOUNT, $result->lineItems[0]->type);
    }

    /**
     * Verifies that a completion without line items reports null, as documented.
     */
    public function testGetLeavesLineItemsNullWhenThePayloadCarriesNone(): void
    {
        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(10);
        $sdkCompletion->setLinkedTransaction(2);
        $sdkCompletion->setState(SdkTransactionCompletionState::SUCCESSFUL);

        $this->transactionCompletionsService->method('getPaymentTransactionsCompletionsId')->willReturn($sdkCompletion);

        $this->assertNull($this->gateway->get(1, 10)->lineItems);
    }

    /**
     * Verifies that reading a completion by ID requests and maps its labels.
     */
    public function testGetRequestsAndMapsLabels(): void
    {
        $spaceId = 1;
        $completionId = 10;

        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId($completionId);
        $sdkCompletion->setLinkedTransaction(2);
        $sdkCompletion->setState(SdkTransactionCompletionState::SUCCESSFUL);
        $sdkCompletion->setLabels([$this->makeSdkLabel()]);

        $this->transactionCompletionsService->expects($this->once())
            ->method('getPaymentTransactionsCompletionsId')
            ->with($completionId, $spaceId, ['labels', 'lineItems'])
            ->willReturn($sdkCompletion);

        $result = $this->gateway->get($spaceId, $completionId);

        $this->assertCount(1, $result->labels);
        $this->assertSame(1001, $result->labels[0]->descriptorId);
        $this->assertSame('VISA', $result->labels[0]->content);
    }

    /**
     * Verifies that void operation maps the SDK TransactionVoid response to a TransactionVoid domain entity on success.
     */
    public function testVoidReturnsTransactionVoid(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $sdkVoid = new SdkTransactionVoid();
        $sdkVoid->setId(20);
        $sdkVoid->setLinkedTransaction($transactionId);
        $sdkVoid->setState(SdkTransactionVoidState::SUCCESSFUL);

        $this->transactionsService->expects($this->once())
            ->method('postPaymentTransactionsIdVoidOnline')
            ->with($transactionId, $spaceId, ['labels'])
            ->willReturn($sdkVoid);

        $result = $this->gateway->void($spaceId, $transactionId);

        $this->assertInstanceOf(TransactionVoid::class, $result);
        $this->assertSame(20, $result->id);
        $this->assertSame($transactionId, $result->linkedTransactionId);
        $this->assertEquals(VoidState::SUCCESSFUL, $result->state);
        $this->assertNull($result->failureReason);
    }

    /**
     * Verifies that a void failure reason from the SDK is correctly mapped to the domain
     * void object as a localized string.
     */
    public function testVoidMapsFailureReason(): void
    {
        $spaceId = 1;
        $transactionId = 2;

        $failureReason = new SdkFailureReason();
        $failureReason->setDescription(['en-US' => 'Void rejected by gateway']);

        $sdkVoid = new SdkTransactionVoid();
        $sdkVoid->setId(20);
        $sdkVoid->setLinkedTransaction($transactionId);
        $sdkVoid->setState(SdkTransactionVoidState::FAILED);
        $sdkVoid->setFailureReason($failureReason);

        $this->transactionsService->expects($this->once())
            ->method('postPaymentTransactionsIdVoidOnline')
            ->with($transactionId, $spaceId, ['labels'])
            ->willReturn($sdkVoid);

        $result = $this->gateway->void($spaceId, $transactionId);

        $this->assertInstanceOf(TransactionVoid::class, $result);
        $this->assertEquals(VoidState::FAILED, $result->state);
        $this->assertNotNull($result->failureReason);
        $this->assertEquals('Void rejected by gateway', $result->failureReason->localize('en-US'));
    }

    public function testFindExpandsLabelsAndLineItems(): void
    {
        $sdkCompletion = new SdkTransactionCompletion();
        $sdkCompletion->setId(5);
        $sdkCompletion->setLinkedTransaction(2);
        $sdkCompletion->setState(SdkTransactionCompletionState::SUCCESSFUL);

        $this->transactionCompletionsService->expects($this->once())
            ->method('getPaymentTransactionsCompletionsId')
            ->with(5, 1, ['labels', 'lineItems'])
            ->willReturn($sdkCompletion);

        $this->assertNotNull($this->gateway->find(1, 5));
    }

    public function testFindByTransactionReturnsEveryCompletionAcrossPages(): void
    {
        $failed = new SdkTransactionCompletion();
        $failed->setId(10);
        $failed->setLinkedTransaction(2);
        $failed->setState(SdkTransactionCompletionState::FAILED);

        $successful = new SdkTransactionCompletion();
        $successful->setId(11);
        $successful->setLinkedTransaction(2);
        $successful->setState(SdkTransactionCompletionState::SUCCESSFUL);
        $successful->setLabels([$this->makeSdkLabel()]);

        $firstPage = new SdkCompletionSearchResponse();
        $firstPage->setData([$failed]);
        $firstPage->setHasMore(true);
        $lastPage = new SdkCompletionSearchResponse();
        $lastPage->setData([$successful]);
        $lastPage->setHasMore(false);

        $query = 'lineItemVersion.transaction.id:2';
        $this->transactionCompletionsService->expects($this->exactly(2))
            ->method('getPaymentTransactionsCompletionsSearch')
            ->willReturnMap([
                [1, ['labels', 'lineItems'], SdkProvider::MAX_PAGE_SIZE, 0, 'id', $query, $firstPage],
                [1, ['labels', 'lineItems'], SdkProvider::MAX_PAGE_SIZE, 1, 'id', $query, $lastPage],
            ]);

        $completions = $this->gateway->findByTransaction(1, 2)->all();

        $this->assertSame([10, 11], array_column($completions, 'id'));
        $this->assertSame([State::FAILED, State::SUCCESSFUL], array_column($completions, 'state'));
        $this->assertSame('VISA', $completions[1]->labels[0]->content);
    }

    public function testFindByTransactionWrapsApiErrors(): void
    {
        $this->transactionCompletionsService->method('getPaymentTransactionsCompletionsSearch')
            ->willThrowException(new \RuntimeException('API down'));

        $this->expectException(CompletionException::class);
        $this->gateway->findByTransaction(1, 2);
    }

    public function testFindVoidsByTransactionReturnsEmptyCollectionWhenThereAreNone(): void
    {
        $response = new SdkTransactionVoidSearchResponse();
        $response->setData([]);
        $response->setHasMore(false);
        $this->transactionVoidsService->method('getPaymentTransactionsVoidsSearch')->willReturn($response);

        $this->assertTrue($this->gateway->findVoidsByTransaction(1, 2)->isEmpty());
    }

    public function testFindVoidsByTransactionReturnsEveryVoid(): void
    {
        $sdkVoid = new SdkTransactionVoid();
        $sdkVoid->setId(20);
        $sdkVoid->setLinkedTransaction(2);
        $sdkVoid->setState(SdkTransactionVoidState::SUCCESSFUL);
        $sdkVoid->setLabels([$this->makeSdkLabel()]);

        $response = new SdkTransactionVoidSearchResponse();
        $response->setData([$sdkVoid]);
        $response->setHasMore(false);

        $this->transactionVoidsService->expects($this->once())
            ->method('getPaymentTransactionsVoidsSearch')
            ->with(1, ['labels'], SdkProvider::MAX_PAGE_SIZE, 0, 'id', 'transaction.id:2')
            ->willReturn($response);

        $void = $this->gateway->findVoidsByTransaction(1, 2)->first();

        $this->assertSame(20, $void?->id);
        $this->assertSame(2, $void->linkedTransactionId);
        $this->assertSame(VoidState::SUCCESSFUL, $void->state);
        $this->assertSame('VISA', $void->labels[0]->content);
    }

    public function testFindVoidsByTransactionWrapsApiErrors(): void
    {
        $this->transactionVoidsService->method('getPaymentTransactionsVoidsSearch')
            ->willThrowException(new \RuntimeException('API down'));

        $this->expectException(CompletionException::class);
        $this->gateway->findVoidsByTransaction(1, 2);
    }

    private function makeSdkLabel(): SdkLabel
    {
        $descriptor = new SdkLabelDescriptor();
        $descriptor->setId(1001);
        $sdkLabel = new SdkLabel();
        $sdkLabel->setDescriptor($descriptor);
        $sdkLabel->setContentAsString('VISA');

        return $sdkLabel;
    }
}
